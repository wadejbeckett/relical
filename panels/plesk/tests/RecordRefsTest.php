<?php

declare(strict_types=1);

namespace Noiz\Relical\Tests;

use Noiz\Relical\HeldItem;
use Noiz\Relical\OwnSchedule;
use Noiz\Relical\RecordRefs;
use Noiz\Relical\RecoveryRecord;
use Noiz\Relical\ServerSettingsRecord;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * RecordRefs::usersOf: which jobs, held items, server copy and own
 * schedules use a destination, read once from the records (a later
 * Remove and the Held list ask it; nothing calls it in this slice).
 */
final class RecordRefsTest extends TestCase
{
    private const FIXTURES = __DIR__ . '/fixtures/contract/';
    private const OWN_GUID = 'c1d2e3f4-0b1c-4d2e-8f3a-4b5c6d7e8f90';
    private const OTHER_GUID = '0b1c2d3e-4f5a-4b6c-8d7e-9f0a1b2c3d4e';

    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/relical-refs-' . bin2hex(random_bytes(6));
        mkdir($this->dir, 0700);
    }

    protected function tearDown(): void
    {
        self::rmTree($this->dir);
    }

    private static function rmTree(string $path): void
    {
        if (is_dir($path) && !is_link($path)) {
            foreach (scandir($path) ?: [] as $entry) {
                if ($entry !== '.' && $entry !== '..') {
                    self::rmTree($path . '/' . $entry);
                }
            }
            rmdir($path);
            return;
        }
        unlink($path);
    }

    /** @param array<string, mixed> $changes */
    private static function json(string $fixture, array $changes = []): string
    {
        $doc = json_decode((string) file_get_contents(self::FIXTURES . $fixture), true, 32, JSON_THROW_ON_ERROR);

        return json_encode($changes + $doc, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
    }

    /** @return array<string, mixed> */
    private static function job(string $id, string $destination): array
    {
        return ['id' => $id, 'name' => 'Job ' . $id, 'destination' => $destination];
    }

    /** @return array<string, mixed> */
    private static function held(string $id, string $destination): array
    {
        return HeldItem::decode(self::json('record-held.json', ['id' => $id, 'destination' => $destination]), $id);
    }

    /** @return list<array<string, mixed>> */
    private static function own(): array
    {
        return [
            OwnSchedule::decode(self::json('record-own-schedule.json'), self::OWN_GUID),
            OwnSchedule::decode(self::json('record-own-schedule.json', ['subscription' => self::OTHER_GUID, 'enabled' => false]), self::OTHER_GUID),
        ];
    }

    /** @return array<string, mixed> */
    private static function recovery(): array
    {
        return RecoveryRecord::decode(self::json('record-recovery.json', ['server_copy' => ['at' => '01:30', 'destinations' => ['d1', 'd3']]])) + ['saved' => true];
    }

    /** @return array<string, mixed> */
    private static function settings(string $own): array
    {
        return ServerSettingsRecord::decode(self::json('record-settings.json', ['own_schedule_destination' => $own])) + ['saved' => true];
    }

    public function testUsersOfNamesEveryRecordThatUsesTheDestination(): void
    {
        $jobs = [self::job('j10', 'd1'), self::job('j2', 'd2'), self::job('j1', 'd1')];
        $held = [self::held('h1', 'd1'), self::held('h2', 'd2'), self::held('h3', 'd1')];

        self::assertSame(
            ['jobs' => ['j1', 'j10'], 'held' => ['h1', 'h3'], 'server_copy' => true, 'own_schedule_store' => true, 'own_schedules' => [self::OTHER_GUID, self::OWN_GUID]],
            RecordRefs::usersOf('d1', $jobs, $held, self::recovery(), self::settings('d1'), self::own())
        );
        self::assertSame(
            ['jobs' => ['j2'], 'held' => ['h2'], 'server_copy' => false, 'own_schedule_store' => false, 'own_schedules' => []],
            RecordRefs::usersOf('d2', $jobs, $held, self::recovery(), self::settings('d1'), self::own())
        );
        self::assertSame(
            ['jobs' => [], 'held' => [], 'server_copy' => true, 'own_schedule_store' => false, 'own_schedules' => []],
            RecordRefs::usersOf('d3', $jobs, $held, self::recovery(), self::settings('d1'), self::own())
        );
    }

    public function testAnotherDestinationIsUsedByNothing(): void
    {
        $jobs = [self::job('j1', 'd1')];
        $held = [self::held('h1', 'd1')];

        self::assertSame(
            ['jobs' => [], 'held' => [], 'server_copy' => false, 'own_schedule_store' => false, 'own_schedules' => []],
            RecordRefs::usersOf('d9', $jobs, $held, self::recovery(), self::settings('d1'), self::own())
        );
    }

    public function testAnAbsentRecoveryRecordIsNoServerCopy(): void
    {
        $destinations = [['id' => 'd1', 'type' => 'sftp', 'owner' => 'provider']];
        $absent = RecoveryRecord::read($this->dir . '/recovery.json', $destinations);
        self::assertSame(['d1'], $absent['server_copy']['destinations'], 'the default ticks d1');

        $users = RecordRefs::usersOf('d1', [], [], $absent, ServerSettingsRecord::read($this->dir . '/settings.json'), []);
        self::assertSame(['jobs' => [], 'held' => [], 'server_copy' => false, 'own_schedule_store' => false, 'own_schedules' => []], $users);
    }

    public function testOwnSchedulesUseOnlyTheStoreSettingsNames(): void
    {
        self::assertSame([], RecordRefs::usersOf('d1', [], [], self::recovery(), self::settings('d2'), self::own())['own_schedules']);
        self::assertSame([self::OTHER_GUID, self::OWN_GUID], RecordRefs::usersOf('d2', [], [], self::recovery(), self::settings('d2'), self::own())['own_schedules']);
        $none = ServerSettingsRecord::read($this->dir . '/settings.json');
        self::assertSame([], RecordRefs::usersOf('d1', [], [], self::recovery(), $none, self::own())['own_schedules']);
    }

    public function testTheStoreOfOwnSchedulesIsUsedBeforeAnyIsSaved(): void
    {
        $users = RecordRefs::usersOf('d1', [], [], self::recovery(), self::settings('d1'), []);
        self::assertSame(['jobs' => [], 'held' => [], 'server_copy' => true, 'own_schedule_store' => true, 'own_schedules' => []], $users);
        self::assertFalse(RecordRefs::usersOf('d2', [], [], self::recovery(), self::settings('d1'), [])['own_schedule_store']);
    }

    public function testAPurgedHeldItemStillUsesItsDestination(): void
    {
        $purged = HeldItem::decode(self::json('record-held.json', ['purged' => ['time' => '2027-11-12T08:00:00Z', 'by' => 'admin']]), 'h1');
        self::assertNotNull($purged['purged']);
        self::assertSame(['h1'], RecordRefs::usersOf('d1', [], [$purged], self::recovery(), self::settings('d2'), [])['held']);
    }

    /** @return array<string, string> */
    private function layout(): array
    {
        $paths = [
            'jobs' => $this->dir . '/etc/jobs',
            'held' => $this->dir . '/etc/held',
            'recovery' => $this->dir . '/etc/recovery.json',
            'settings' => $this->dir . '/etc/settings.json',
            'own' => $this->dir . '/etc/own',
        ];
        mkdir($this->dir . '/etc', 0700);

        return $paths;
    }

    /** @param array<string, string> $p */
    private static function fromFiles(string $id, array $p): array
    {
        return RecordRefs::fromFiles($id, $p['jobs'], $p['held'], $p['recovery'], $p['settings'], $p['own']);
    }

    public function testFromFilesReadsEachRecordOnce(): void
    {
        $p = $this->layout();
        self::assertSame(['jobs' => [], 'held' => [], 'server_copy' => false, 'own_schedule_store' => false, 'own_schedules' => []], self::fromFiles('d1', $p), 'nothing saved');

        mkdir($p['jobs'], 0700);
        copy(__DIR__ . '/fixtures/job-record-slice-1.json', $p['jobs'] . '/j1.json');
        mkdir($p['held'], 0700);
        file_put_contents($p['held'] . '/h1.json', self::json('record-held.json'));
        file_put_contents($p['recovery'], self::json('record-recovery.json'));
        file_put_contents($p['settings'], self::json('record-settings.json'));
        mkdir($p['own'], 0700);
        file_put_contents($p['own'] . '/' . self::OWN_GUID . '.json', self::json('record-own-schedule.json'));

        self::assertSame(['jobs' => ['j1'], 'held' => ['h1'], 'server_copy' => true, 'own_schedule_store' => true, 'own_schedules' => [self::OWN_GUID]], self::fromFiles('d1', $p));
        self::assertSame(['jobs' => [], 'held' => [], 'server_copy' => false, 'own_schedule_store' => false, 'own_schedules' => []], self::fromFiles('d2', $p));
    }

    public function testFromFilesFailsWhenARecordCannotBeRead(): void
    {
        $p = $this->layout();
        mkdir($p['held'], 0700);
        file_put_contents($p['held'] . '/h1.json', '{}');
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('h1.json cannot be read');
        self::fromFiles('d1', $p);
    }
}
