<?php

declare(strict_types=1);

namespace Noiz\Relical\Tests;

use InvalidArgumentException;
use Noiz\Relical\HeldItem;
use Noiz\Relical\OwnSchedule;
use Noiz\Relical\Paths;
use Noiz\Relical\RecoveryRecord;
use Noiz\Relical\RunRecord;
use Noiz\Relical\ServerSettingsRecord;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * The strict readers of the records later slices write (contract 0.4.0,
 * "0.4.0, slice 3: records declared ahead"; WORKING-MODEL 4.3 to 4.7):
 * each fixture decodes, an absent file reads as the defaults of
 * WORKING-MODEL 3.3 and 3.4 or as no records, and an unknown key, a
 * missing key, a wrong type and a value out of range each fail naming the
 * field. A held item, an own schedule or a run line that cannot be read
 * fails the whole read, as job records do (contract 4.6b).
 */
final class RecordReadersTest extends TestCase
{
    private const FIXTURES = __DIR__ . '/fixtures/contract/';
    private const OWN_GUID = 'c1d2e3f4-0b1c-4d2e-8f3a-4b5c6d7e8f90';

    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/relical-records-' . bin2hex(random_bytes(6));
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
            @chmod($path, 0700);
            rmdir($path);
            return;
        }
        unlink($path);
    }

    private static function fixture(string $name): string
    {
        return (string) file_get_contents(self::FIXTURES . $name);
    }

    /** @return array<string, mixed> */
    private static function fixtureArray(string $name): array
    {
        $v = json_decode(self::fixture($name), true, 32, JSON_THROW_ON_ERROR);
        self::assertIsArray($v);

        return $v;
    }

    /**
     * The fixture with one change: a path set to a value, or with
     * `unset` the key removed.
     *
     * @param array<string, mixed> $doc
     */
    private static function changed(array $doc, string $path, mixed $value, bool $unset = false): string
    {
        $parts = explode('.', $path);
        $ref = &$doc;
        foreach (array_slice($parts, 0, -1) as $part) {
            $ref = &$ref[ctype_digit($part) ? (int) $part : $part];
        }
        $last = end($parts);
        $key = ctype_digit($last) ? (int) $last : $last;
        if ($unset) {
            unset($ref[$key]);
        } else {
            $ref[$key] = $value;
        }
        unset($ref);

        return json_encode($doc, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
    }

    private static function assertRefused(callable $decode, string $json, string $field): void
    {
        try {
            $decode($json);
        } catch (InvalidArgumentException $e) {
            self::assertStringContainsString($field, $e->getMessage(), $json);
            return;
        }
        self::fail('accepted: ' . $json);
    }

    /** @return array<string, mixed> a destination record as DestinationStore::all() gives it */
    private static function destination(string $id, string $type = 'sftp', string $owner = 'provider'): array
    {
        return ['id' => $id, 'rev' => 1, 'name' => 'Backup ' . $id, 'type' => $type, 'owner' => $owner];
    }

    // ----- the paths -----

    public function testThePathsOfTheRecordsDeclaredAhead(): void
    {
        self::assertSame('/etc/relical/recovery.json', Paths::RECOVERY);
        self::assertSame('/etc/relical/settings.json', Paths::SERVER_SETTINGS);
        self::assertSame('/etc/relical/held', Paths::HELD_DIR);
        self::assertSame('/etc/relical/own', Paths::OWN_DIR);
        self::assertSame('/var/lib/relical/runs.jsonl', Paths::RUNS);
    }

    // ----- recovery.json -----

    public function testTheRecoveryFixtureDecodes(): void
    {
        $record = RecoveryRecord::decode(self::fixture('record-recovery.json'));
        self::assertSame(self::fixtureArray('record-recovery.json'), $record);
    }

    public function testAnAbsentRecoveryRecordReadsAsTheDefaultsOfWorkingModel33(): void
    {
        $destinations = [
            self::destination('d2'),
            self::destination('d1'),
            self::destination('d3', 'folder'),
            self::destination('d4', 'sftp', 'client'),
            self::destination('d5') + ['restore_only' => true],
        ];
        $read = RecoveryRecord::read($this->dir . '/recovery.json', $destinations);
        self::assertSame([
            'key_notes' => [],
            'server_id' => null,
            'server_copy' => ['at' => '01:30', 'destinations' => ['d2', 'd1']],
            'extra_folders' => [],
            'rev' => 0,
            'created' => null,
            'changed' => null,
            'changed_by' => null,
            'saved' => false,
        ], $read);
        self::assertSame([], RecoveryRecord::read($this->dir . '/recovery.json', [])['server_copy']['destinations']);
    }

    public function testASavedRecoveryRecordReadsAsSaved(): void
    {
        file_put_contents($this->dir . '/recovery.json', self::fixture('record-recovery.json'));
        $read = RecoveryRecord::read($this->dir . '/recovery.json', [self::destination('d7')]);
        self::assertTrue($read['saved']);
        unset($read['saved']);
        self::assertSame(self::fixtureArray('record-recovery.json'), $read);
    }

    /** @return iterable<string, array{string, mixed, string, bool}> */
    public static function recoveryRefused(): iterable
    {
        yield 'unknown key' => ['keys', 1, 'keys', false];
        yield 'missing key' => ['extra_folders', null, 'extra_folders', true];
        yield 'missing nested key' => ['server_copy.at', null, 'at', true];
        yield 'unknown nested key' => ['key_notes.0.label', 'x', 'label', false];
        yield 'wrong type' => ['server_id', 7, 'server_id', false];
        yield 'bad key' => ['key_notes.0.key', 'age1nope', 'key_notes', false];
        yield 'bad how' => ['key_notes.0.how', 'typed', 'how', false];
        yield 'bad added' => ['key_notes.0.added', '2026-13-01T00:00:00Z', 'added', false];
        yield 'a key noted twice' => ['key_notes.1.key', 'age1qyqszqgpqyqszqgpqyqszqgpqyqszqgpqyqszqgpqyqszqgpqyqs3290gq', 'key_notes', false];
        yield 'time out of range' => ['server_copy.at', '24:00', 'server_copy.at', false];
        yield 'not a destination id' => ['server_copy.destinations', ['storagebox'], 'server_copy.destinations', false];
        yield 'a destination twice' => ['server_copy.destinations', ['d1', 'd1'], 'server_copy.destinations', false];
        yield 'a relative folder' => ['extra_folders', ['srv/data'], 'extra_folders', false];
        yield 'the root folder' => ['extra_folders', ['/'], 'extra_folders', false];
        yield 'an unclean folder' => ['extra_folders', ['/srv/../etc'], 'extra_folders', false];
        yield 'bad server id' => ['server_id', '-host', 'server_id', false];
        yield 'rev out of range' => ['rev', 0, 'rev', false];
        yield 'bad changed_by' => ['changed_by', 'a b', 'changed_by', false];
        yield 'bad created' => ['created', 'yesterday', 'created', false];
    }

    /** @dataProvider recoveryRefused */
    public function testARecoveryRecordIsReadStrictly(string $path, mixed $value, string $field, bool $unset): void
    {
        self::assertRefused(
            static fn (string $json): array => RecoveryRecord::decode($json),
            self::changed(self::fixtureArray('record-recovery.json'), $path, $value, $unset),
            $field
        );
    }

    public function testARecoveryRecordThatCannotBeReadFailsTheRead(): void
    {
        file_put_contents($this->dir . '/recovery.json', '{"rev": 1}');
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('recovery.json cannot be read');
        RecoveryRecord::read($this->dir . '/recovery.json', []);
    }

    // ----- settings.json -----

    public function testTheSettingsFixtureDecodes(): void
    {
        self::assertSame(self::fixtureArray('record-settings.json'), ServerSettingsRecord::decode(self::fixture('record-settings.json')));
    }

    public function testAnAbsentSettingsRecordReadsAsTheDefaultsOfWorkingModel34(): void
    {
        self::assertSame([
            'jobs_at_once' => 2,
            'low_priority' => true,
            'notify' => '',
            'download_days' => 3,
            'customer_restores_a_day' => 3,
            'customer_backup_now_a_day' => 1,
            'backup_now_most' => 10,
            'own_schedule_destination' => null,
            'own_schedule_most' => 60,
            'held_hold_days' => 365,
            'rev' => 0,
            'created' => null,
            'changed' => null,
            'changed_by' => null,
            'saved' => false,
        ], ServerSettingsRecord::read($this->dir . '/settings.json'));
    }

    public function testASavedSettingsRecordReadsAsSaved(): void
    {
        file_put_contents($this->dir . '/settings.json', self::fixture('record-settings.json'));
        self::assertSame(self::fixtureArray('record-settings.json') + ['saved' => true], ServerSettingsRecord::read($this->dir . '/settings.json'));
    }

    /** @return iterable<string, array{string, mixed, string, bool}> */
    public static function settingsRefused(): iterable
    {
        yield 'unknown key' => ['limit_upload_kib', 20480, 'limit_upload_kib', false];
        yield 'missing key' => ['held_hold_days', null, 'held_hold_days', true];
        yield 'wrong type' => ['low_priority', 1, 'low_priority', false];
        yield 'a number as text' => ['jobs_at_once', '2', 'jobs_at_once', false];
        yield 'jobs at once 0' => ['jobs_at_once', 0, 'jobs_at_once', false];
        yield 'jobs at once 17' => ['jobs_at_once', 17, 'jobs_at_once', false];
        yield 'download days 31' => ['download_days', 31, 'download_days', false];
        yield 'download days 0' => ['download_days', 0, 'download_days', false];
        yield 'restores 21' => ['customer_restores_a_day', 21, 'customer_restores_a_day', false];
        yield 'restores -1' => ['customer_restores_a_day', -1, 'customer_restores_a_day', false];
        yield 'back up now 11' => ['customer_backup_now_a_day', 11, 'customer_backup_now_a_day', false];
        yield 'most 0' => ['backup_now_most', 0, 'backup_now_most', false];
        yield 'most 1000' => ['backup_now_most', 1000, 'backup_now_most', false];
        yield 'own most 1000' => ['own_schedule_most', 1000, 'own_schedule_most', false];
        yield 'hold 29' => ['held_hold_days', 29, 'held_hold_days', false];
        yield 'hold 3651' => ['held_hold_days', 3651, 'held_hold_days', false];
        yield 'not a destination id' => ['own_schedule_destination', 'storagebox', 'own_schedule_destination', false];
        yield 'two addresses' => ['notify', 'a@example.test, b@example.test', 'notify', false];
        yield 'not an address' => ['notify', 'admin', 'notify', false];
        yield 'rev 0' => ['rev', 0, 'rev', false];
    }

    /** @dataProvider settingsRefused */
    public function testASettingsRecordIsReadStrictly(string $path, mixed $value, string $field, bool $unset): void
    {
        self::assertRefused(
            static fn (string $json): array => ServerSettingsRecord::decode($json),
            self::changed(self::fixtureArray('record-settings.json'), $path, $value, $unset),
            $field
        );
    }

    public function testTheSettingsEdgeValuesAreRead(): void
    {
        $doc = self::fixtureArray('record-settings.json');
        $doc = ['jobs_at_once' => 16, 'download_days' => 30, 'customer_restores_a_day' => 0, 'customer_backup_now_a_day' => 10,
            'backup_now_most' => 999, 'own_schedule_destination' => null, 'own_schedule_most' => 1, 'held_hold_days' => 3650,
            'notify' => '', 'low_priority' => false] + $doc;
        $read = ServerSettingsRecord::decode(json_encode($doc, JSON_THROW_ON_ERROR));
        self::assertSame(16, $read['jobs_at_once']);
        self::assertNull($read['own_schedule_destination']);
        self::assertSame('', $read['notify']);
        self::assertSame(array_keys(self::fixtureArray('record-settings.json')), array_keys($read));
    }

    public function testASettingsRecordThatCannotBeReadFailsTheRead(): void
    {
        file_put_contents($this->dir . '/settings.json', 'not json');
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('settings.json cannot be read');
        ServerSettingsRecord::read($this->dir . '/settings.json');
    }

    // ----- held items -----

    public function testTheHeldFixtureDecodes(): void
    {
        self::assertSame(self::fixtureArray('record-held.json'), HeldItem::decode(self::fixture('record-held.json'), 'h1'));
    }

    public function testAHeldItemWithoutAJobAndPurgedIsRead(): void
    {
        $doc = ['what' => 'pre-upgrade-backups', 'job' => null, 'job_name_at_hold' => null, 'reason' => 'made-before-upgrade',
            'purged' => ['time' => '2027-11-12T08:00:00Z', 'by' => 'admin']] + self::fixtureArray('record-held.json');
        $read = HeldItem::decode(json_encode($doc, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES), 'h1');
        self::assertNull($read['job']);
        self::assertSame(['time' => '2027-11-12T08:00:00Z', 'by' => 'admin'], $read['purged']);
        self::assertSame(array_keys(self::fixtureArray('record-held.json')), array_keys($read));
    }

    /** @return iterable<string, array{string, mixed, string, bool}> */
    public static function heldRefused(): iterable
    {
        yield 'unknown key' => ['note', 'x', 'note', false];
        yield 'missing key' => ['purge_from', null, 'purge_from', true];
        yield 'wrong type' => ['snapshots', 'one', 'snapshots', false];
        yield 'bad what' => ['what', 'backups', 'what', false];
        yield 'bad reason' => ['reason', 'moved', 'reason', false];
        yield 'bad job' => ['job', 'J1', 'job', false];
        yield 'a job without its name' => ['job_name_at_hold', null, 'job_name_at_hold', false];
        yield 'job backups without a job' => ['job', null, 'job', false];
        yield 'bad subscription' => ['subscription', 'Not-A-Guid', 'subscription', false];
        yield 'bad name' => ['name_at_hold', 'not a name', 'name_at_hold', false];
        yield 'bad part' => ['parts', ['files', 'website'], 'parts', false];
        yield 'no part' => ['parts', [], 'parts', false];
        yield 'a part twice' => ['parts', ['files', 'files'], 'parts', false];
        yield 'bad destination' => ['destination', 'storagebox', 'destination', false];
        yield 'empty repository' => ['repository', '', 'repository', false];
        yield 'short snapshot id' => ['snapshots', ['34ee8239'], 'snapshots', false];
        yield 'a snapshot twice' => ['snapshots', ['34ee82392c182b7b4961e0f82d4c7573c659345cc29476830e2b14d5da661b5c', '34ee82392c182b7b4961e0f82d4c7573c659345cc29476830e2b14d5da661b5c'], 'snapshots', false];
        yield 'bad held_since' => ['held_since', '2026-11-11', 'held_since', false];
        yield 'purged without by' => ['purged', ['time' => '2027-11-12T08:00:00Z'], 'by', false];
        yield 'purged as true' => ['purged', true, 'purged', false];
    }

    /** @dataProvider heldRefused */
    public function testAHeldItemIsReadStrictly(string $path, mixed $value, string $field, bool $unset): void
    {
        self::assertRefused(
            static fn (string $json): array => HeldItem::decode($json, 'h1'),
            self::changed(self::fixtureArray('record-held.json'), $path, $value, $unset),
            $field
        );
    }

    public function testAHeldItemIsTheRecordOfItsFileName(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('h2');
        HeldItem::decode(self::fixture('record-held.json'), 'h2');
    }

    public function testAnAbsentHeldFolderReadsAsNoItems(): void
    {
        self::assertSame([], HeldItem::readAll($this->dir . '/held'));
        mkdir($this->dir . '/held', 0700);
        self::assertSame([], HeldItem::readAll($this->dir . '/held'));
    }

    public function testTheHeldFolderIsReadInTheOrderOfTheIds(): void
    {
        mkdir($this->dir . '/held', 0700);
        $doc = self::fixtureArray('record-held.json');
        foreach (['h10', 'h2', 'h1'] as $id) {
            file_put_contents($this->dir . "/held/$id.json", self::changed($doc, 'id', $id));
        }
        file_put_contents($this->dir . '/held/notes.txt', 'not a record');
        self::assertSame(['h1', 'h2', 'h10'], array_column(HeldItem::readAll($this->dir . '/held'), 'id'));
    }

    public function testAHeldItemThatCannotBeReadFailsTheWholeRead(): void
    {
        mkdir($this->dir . '/held', 0700);
        file_put_contents($this->dir . '/held/h1.json', self::fixture('record-held.json'));
        file_put_contents($this->dir . '/held/h2.json', self::changed(self::fixtureArray('record-held.json'), 'id', 'h2') . 'x');
        try {
            HeldItem::readAll($this->dir . '/held');
            self::fail('read');
        } catch (RuntimeException $e) {
            self::assertStringContainsString('h2.json cannot be read', $e->getMessage());
        }
    }

    public function testAHeldFolderThatIsALinkFailsTheRead(): void
    {
        mkdir($this->dir . '/elsewhere', 0700);
        symlink($this->dir . '/elsewhere', $this->dir . '/held');
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('symbolic link');
        HeldItem::readAll($this->dir . '/held');
    }

    // ----- own schedules -----

    public function testTheOwnScheduleFixtureDecodes(): void
    {
        self::assertSame(self::fixtureArray('record-own-schedule.json'), OwnSchedule::decode(self::fixture('record-own-schedule.json'), self::OWN_GUID));
    }

    /** @return iterable<string, array{string, mixed, string, bool}> */
    public static function ownRefused(): iterable
    {
        yield 'unknown key' => ['destination', 'd1', 'destination', false];
        yield 'missing key' => ['job_id', null, 'job_id', true];
        yield 'missing keep row' => ['keep.yearly', null, 'yearly', true];
        yield 'wrong type' => ['enabled', 'yes', 'enabled', false];
        yield 'bad name' => ['name_at_save', '', 'name_at_save', false];
        yield 'bad source' => ['sources', ['files', 'server-settings'], 'sources', false];
        yield 'no source' => ['sources', [], 'sources', false];
        yield 'runs null' => ['runs', null, 'runs', false];
        yield 'runs no form offers' => ['runs.at', '25:00', 'runs at', false];
        yield 'runs every 5 hours' => ['runs', ['every' => 'hours', 'hours' => 5, 'minute' => 0, 'at' => '', 'weekday' => '', 'month_day' => ''], 'runs hours', false];
        yield 'bad runs_since' => ['runs_since', null, 'runs_since', false];
        yield 'keep everything' => ['keep.everything', true, 'keep.everything', false];
        yield 'keep out of range' => ['keep.daily', 1000, 'keep.daily', false];
        yield 'keep nothing' => ['keep', ['hourly' => 0, 'daily' => 0, 'weekly' => 0, 'monthly' => 0, 'yearly' => 0, 'last' => 0, 'everything' => false], 'keep', false];
        yield 'bad job id' => ['job_id', 'own1', 'job_id', false];
        yield 'rev 0' => ['rev', 0, 'rev', false];
        yield 'bad changed_by' => ['changed_by', '', 'changed_by', false];
    }

    /** @dataProvider ownRefused */
    public function testAnOwnScheduleIsReadStrictly(string $path, mixed $value, string $field, bool $unset): void
    {
        self::assertRefused(
            static fn (string $json): array => OwnSchedule::decode($json, self::OWN_GUID),
            self::changed(self::fixtureArray('record-own-schedule.json'), $path, $value, $unset),
            $field
        );
    }

    public function testAnOwnScheduleIsTheRecordOfItsFileName(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('subscription');
        OwnSchedule::decode(self::fixture('record-own-schedule.json'), '0b1c2d3e-4f5a-4b6c-8d7e-9f0a1b2c3d4e');
    }

    public function testAnAbsentOwnFolderReadsAsNoSchedules(): void
    {
        self::assertSame([], OwnSchedule::readAll($this->dir . '/own'));
    }

    public function testTheOwnFolderIsReadByGuidAndOneBadFileFailsTheWholeRead(): void
    {
        mkdir($this->dir . '/own', 0700);
        $doc = self::fixtureArray('record-own-schedule.json');
        $other = '0b1c2d3e-4f5a-4b6c-8d7e-9f0a1b2c3d4e';
        file_put_contents($this->dir . '/own/' . self::OWN_GUID . '.json', self::fixture('record-own-schedule.json'));
        file_put_contents($this->dir . "/own/$other.json", self::changed($doc, 'subscription', $other));
        file_put_contents($this->dir . '/own/README', 'not a record');
        self::assertSame([$other, self::OWN_GUID], array_column(OwnSchedule::readAll($this->dir . '/own'), 'subscription'));

        file_put_contents($this->dir . "/own/$other.json", self::changed($doc, 'keep.everything', true));
        try {
            OwnSchedule::readAll($this->dir . '/own');
            self::fail('read');
        } catch (RuntimeException $e) {
            self::assertStringContainsString("$other.json cannot be read", $e->getMessage());
        }
    }

    // ----- the run record -----

    public function testTheRunFixtureDecodes(): void
    {
        self::assertSame(self::fixtureArray('record-run.json'), RunRecord::decodeLine(self::fixture('record-run.json')));
    }

    public function testAServerCopyRunAndAFailedPartAreRead(): void
    {
        $doc = ['job' => null, 'trigger' => 'server-copy', 'by' => null,
            'results' => [['subscription' => '_server', 'part' => 'escrow', 'ok' => false, 'snapshot' => null, 'added_bytes' => 0, 'error' => 'upload failed']],
            'forget' => [['subscription' => '_server', 'removed' => null, 'note' => 'keeps every backup']],
            'warnings' => ['d2 could not be reached']] + self::fixtureArray('record-run.json');
        $read = RunRecord::decodeLine(json_encode($doc, JSON_THROW_ON_ERROR));
        self::assertNull($read['job']);
        self::assertSame(array_keys(self::fixtureArray('record-run.json')), array_keys($read));
    }

    /** @return iterable<string, array{string, mixed, string, bool}> */
    public static function runRefused(): iterable
    {
        yield 'unknown key' => ['host', 'host.example.test', 'host', false];
        yield 'missing key' => ['warnings', null, 'warnings', true];
        yield 'missing result key' => ['results.0.added_bytes', null, 'added_bytes', true];
        yield 'wrong type' => ['results', 'none', 'results', false];
        yield 'bad run id' => ['run', 'j1-2026-11-11T02:00:00Z', 'run', false];
        yield 'bad job' => ['job', 'J1', 'job', false];
        yield 'a job run without a job' => ['job', null, 'job', false];
        yield 'bad trigger' => ['trigger', 'cron', 'trigger', false];
        yield 'bad by' => ['by', 'a b', 'by', false];
        yield 'bad started' => ['started', 1762826400, 'started', false];
        yield 'bad subscription' => ['results.0.subscription', 'Example Test', 'subscription', false];
        yield 'bad part' => ['results.0.part', 'website', 'part', false];
        yield 'bad snapshot' => ['results.0.snapshot', 'latest', 'snapshot', false];
        yield 'negative bytes' => ['results.0.added_bytes', -1, 'added_bytes', false];
        yield 'ok with an error' => ['results.0.error', 'boom', 'error', false];
        yield 'failed without an error' => ['results.0.ok', false, 'error', false];
        yield 'bad removed' => ['forget.0.removed', ['f718'], 'removed', false];
        yield 'nothing removed and no note' => ['forget.0.removed', null, 'note', false];
        yield 'a warning not text' => ['warnings', [3], 'warnings', false];
    }

    /** @dataProvider runRefused */
    public function testARunLineIsReadStrictly(string $path, mixed $value, string $field, bool $unset): void
    {
        self::assertRefused(
            static fn (string $json): array => RunRecord::decodeLine($json),
            self::changed(self::fixtureArray('record-run.json'), $path, $value, $unset),
            $field
        );
    }

    public function testAnAbsentRunRecordReadsAsNoRuns(): void
    {
        self::assertSame([], RunRecord::read($this->dir . '/runs.jsonl'));
    }

    public function testTheRunRecordIsReadLineByLineInItsOrder(): void
    {
        $doc = self::fixtureArray('record-run.json');
        $second = self::changed($doc, 'run', 'r20261112T020000Z-0d1e2f');
        file_put_contents($this->dir . '/runs.jsonl', json_encode($doc, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES) . "\n" . $second . "\n");
        self::assertSame(['r20261111T020000Z-7c3e9a', 'r20261112T020000Z-0d1e2f'], array_column(RunRecord::read($this->dir . '/runs.jsonl'), 'run'));
    }

    public function testOneRunLineThatCannotBeReadFailsTheWholeReadNamingTheLine(): void
    {
        $line = json_encode(self::fixtureArray('record-run.json'), JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
        file_put_contents($this->dir . '/runs.jsonl', $line . "\n" . self::changed(self::fixtureArray('record-run.json'), 'trigger', 'cron') . "\n");
        try {
            RunRecord::read($this->dir . '/runs.jsonl');
            self::fail('read');
        } catch (RuntimeException $e) {
            self::assertStringContainsString('runs.jsonl cannot be read', $e->getMessage());
            self::assertStringContainsString('line 2', $e->getMessage());
            self::assertStringContainsString('trigger', $e->getMessage());
        }
        file_put_contents($this->dir . '/runs.jsonl', $line . "\n\n" . $line . "\n");
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('line 2');
        RunRecord::read($this->dir . '/runs.jsonl');
    }
}
