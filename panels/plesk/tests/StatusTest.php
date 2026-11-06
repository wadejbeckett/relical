<?php

declare(strict_types=1);

namespace Noiz\Relical\Tests;

use DateTimeZone;
use Noiz\Relical\Report;
use Noiz\Relical\Status;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class StatusTest extends TestCase
{
    /** `relical status` output in the core's shape: subscription -> unit -> action -> result. */
    private const SAMPLE = <<<'JSON'
{
  "example.test": {
    "mail": {"backup": {"subscription": "example.test", "unit": "mail", "action": "backup", "time": "2026-10-28T01:05:00.123456789Z", "ok": true, "snapshot": "abcdef12"}},
    "files": {"backup": {"subscription": "example.test", "unit": "files", "action": "backup", "time": "2026-10-28T01:20:00Z", "ok": true}},
    "db:example_wp": {"backup": {"subscription": "example.test", "unit": "db", "database": "example_wp", "action": "backup", "time": "2026-10-28T01:21:00Z", "ok": false, "error": "mysqldump: exit 2"}},
    "repository": {
      "forget": {"subscription": "example.test", "action": "forget", "time": "2026-10-28T01:22:00Z", "ok": true},
      "stats": {"subscription": "example.test", "action": "stats", "time": "2026-10-28T01:23:00Z", "ok": true, "stored_bytes": 1610612736}
    }
  },
  "_server": {
    "panel-config": {"backup": {"subscription": "_server", "unit": "panel-config", "action": "backup", "time": "2026-10-28T02:00:00Z", "ok": true}}
  },
  "another.example.test": {
    "mail": {"backup": {"subscription": "another.example.test", "unit": "mail", "action": "backup", "time": "2026-10-27T01:00:00Z", "ok": false, "error": "repository locked"}},
    "repository": {"check": {"subscription": "another.example.test", "action": "check", "time": "2026-10-28T13:00:00Z", "ok": false, "error": "pack damaged"}}
  }
}
JSON;

    public function testRowsFromSampleStatus(): void
    {
        $rows = Status::rows(Status::parse(self::SAMPLE), new DateTimeZone('UTC'));

        self::assertSame(['another.example.test', 'example.test', '_server'], array_column($rows, 'subscription'));

        $example = $rows[1];
        self::assertSame([
            ['unit' => 'mail', 'ok' => true, 'time' => '2026-10-28 01:05'],
            ['unit' => 'files', 'ok' => true, 'time' => '2026-10-28 01:20'],
            ['unit' => 'db:example_wp', 'ok' => false, 'time' => '2026-10-28 01:21'],
        ], $example['units']);
        self::assertSame('2026-10-28 01:20', $example['last_success']);
        self::assertSame('db:example_wp backup: mysqldump: exit 2 (2026-10-28 01:21)', $example['last_error']);
        self::assertSame(1610612736, $example['stored_bytes']);

        $another = $rows[0];
        self::assertSame('', $another['last_success']);
        self::assertSame('check: pack damaged (2026-10-28 13:00); mail backup: repository locked (2026-10-27 01:00)', $another['last_error']);
        self::assertNull($another['stored_bytes']);

        self::assertSame([['unit' => 'panel-config', 'ok' => true, 'time' => '2026-10-28 02:00']], $rows[2]['units']);
    }

    public function testTimesAreShownInTheServerZone(): void
    {
        $rows = Status::rows(Status::parse(self::SAMPLE), new DateTimeZone('Africa/Johannesburg'));

        self::assertSame('2026-10-28 03:20', $rows[1]['last_success']);
    }

    public function testNoRunsYetIsAnEmptyTable(): void
    {
        self::assertSame([], Status::rows(Status::parse("{}\n")));
    }

    public function testTheCoresErrorIsRaised(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('config: open /etc/relical/config.json: no such file or directory');
        Status::parse('{"error": "config: open /etc/relical/config.json: no such file or directory"}');
    }

    public function testOutputThatIsNotJsonIsRefused(): void
    {
        $this->expectException(RuntimeException::class);
        Status::parse('usage: relical ...');
    }

    public function testEntriesOfTheWrongShapeAreDropped(): void
    {
        $state = Status::parse('{"example.test": {"mail": "x", "files": {"backup": 1, "check": {"ok": true}}}, "x": 3}');

        self::assertSame(['example.test' => ['files' => ['check' => ['ok' => true]]]], $state);
    }

    public function testBytes(): void
    {
        self::assertSame('', Status::bytes(null));
        self::assertSame('0 B', Status::bytes(0));
        self::assertSame('1023 B', Status::bytes(1023));
        self::assertSame('1.5 KiB', Status::bytes(1536));
        self::assertSame('1.5 GiB', Status::bytes(1610612736));
    }

    public function testLockHeldReadsProcLocks(): void
    {
        $locks = "1: POSIX  ADVISORY  WRITE 812 00:1a:131074 0 EOF\n"
            . "2: FLOCK  ADVISORY  WRITE 4242 08:01:524301 0 EOF\n"
            . "2: -> FLOCK  ADVISORY  WRITE 4250 08:01:524302 0 EOF\n";

        $sda1 = 0x0801; // stat() dev of 08:01
        self::assertTrue(Status::lockHeld($locks, $sda1, 524301));
        self::assertTrue(Status::lockHeld($locks, $sda1, 524302), 'a waiter also means a run is there');
        self::assertFalse(Status::lockHeld($locks, 0x001a, 131074), 'a POSIX lock is not the run lock');
        self::assertFalse(Status::lockHeld($locks, $sda1, 52430));
        self::assertFalse(Status::lockHeld('', $sda1, 524301));
    }

    public function testLockHoldersNamesTheProcessesThatHoldTheLock(): void
    {
        $locks = "1: POSIX  ADVISORY  WRITE 812 08:01:524301 0 EOF\n"
            . "2: FLOCK  ADVISORY  WRITE 4242 08:01:524301 0 EOF\n"
            . "2: -> FLOCK  ADVISORY  WRITE 4250 08:01:524301 0 EOF\n"
            . "3: FLOCK  ADVISORY  WRITE 4300 08:02:524301 0 EOF\n"
            . "4: FLOCK  ADVISORY  READ 4301 08:01:524301 0 EOF\n";

        self::assertSame([4242, 4301], Status::lockHolders($locks, 0x0801, 524301), 'not the POSIX lock, not the waiter, not another device');
        self::assertSame([], Status::lockHolders($locks, 0x0801, 524302));
        self::assertSame([], Status::lockHolders('', 0x0801, 524301));
    }

    public function testLockHeldComparesTheDevice(): void
    {
        $locks = "2: FLOCK  ADVISORY  WRITE 4242 fd:01:131074 0 EOF\n";

        self::assertTrue(Status::lockHeld($locks, 0xfd01, 131074));
        self::assertFalse(Status::lockHeld($locks, 0x0801, 131074), 'the same inode on another filesystem');
        self::assertFalse(Status::lockHeld($locks, 0xfd02, 131074));
    }

    public function testLockHeldSeesARealFlock(): void
    {
        if (!is_readable('/proc/locks')) {
            self::markTestSkipped('needs Linux /proc/locks');
        }
        $file = (string) tempnam(sys_get_temp_dir(), 'relical-lock-');
        $handle = fopen($file, 'c');
        self::assertIsResource($handle);
        try {
            $stat = (array) stat($file);
            self::assertFalse(Status::lockHeld((string) file_get_contents('/proc/locks'), (int) $stat['dev'], (int) $stat['ino']));
            flock($handle, LOCK_EX);
            self::assertTrue(Status::lockHeld((string) file_get_contents('/proc/locks'), (int) $stat['dev'], (int) $stat['ino']));
        } finally {
            fclose($handle);
            unlink($file);
        }
    }

    public function testDeviceNumbersFollowGlibcsEncoding(): void
    {
        self::assertSame([8, 1], Status::deviceNumbers(0x0801));
        self::assertSame([0xfd, 1], Status::deviceNumbers(0xfd01));
        // major 259, minor 300: minor's high bits sit above bit 20
        self::assertSame([259, 300], Status::deviceNumbers((259 << 8) | (300 & 0xff) | ((300 & ~0xff) << 12)));
    }

    /**
     * The state of the contract's sample server after the 06:00 report
     * (docs/contract/0.3.0.md): backup units, archive results under
     * `archive:<domain>` and the escrow upload under `_server`.
     */
    private static function archiveState(): array
    {
        $archive = (string) file_get_contents(__DIR__ . '/fixtures/contract/cli/archive.json');
        $stopped = (string) file_get_contents(__DIR__ . '/fixtures/contract/cli/archive-stopped.json');
        $escrow = (string) file_get_contents(__DIR__ . '/fixtures/contract/cli/escrow.json');

        return Status::parse((string) json_encode([
            'example.test' => [
                'files' => ['backup' => ['subscription' => 'example.test', 'unit' => 'files', 'action' => 'backup', 'time' => '2026-11-06T02:08:40Z', 'ok' => true]],
                'archive:example.test' => ['archive' => json_decode($archive, true)[0]],
                'archive:shop.example.test' => ['archive' => ['subscription' => 'example.test', 'unit' => 'archive', 'action' => 'archive', 'time' => '2026-11-05T07:30:00Z', 'ok' => true]],
            ],
            'mailonly.example.test' => [
                'archive:mailonly.example.test' => ['archive' => json_decode($stopped, true)[0]],
            ],
            '_server' => [
                'panel-config' => ['backup' => ['subscription' => '_server', 'unit' => 'panel-config', 'action' => 'backup', 'time' => '2026-11-06T01:30:00Z', 'ok' => true]],
                'escrow' => ['escrow' => json_decode($escrow, true)[0]],
            ],
        ]));
    }

    private static function contractArchives(): array
    {
        return Report::fromCli(0, (string) file_get_contents(__DIR__ . '/fixtures/contract/report.json'), '')['archives'];
    }

    /** @return array<string, array<string, mixed>> the rows by subscription */
    private static function bySubscription(array $rows): array
    {
        return array_combine(array_column($rows, 'subscription'), $rows);
    }

    public function testArchiveAndEscrowKeysAreNotBackupUnits(): void
    {
        $rows = self::bySubscription(Status::rows(self::archiveState(), new DateTimeZone('UTC'), self::contractArchives()));

        self::assertSame([['unit' => 'files', 'ok' => true, 'time' => '2026-11-06 02:08']], $rows['example.test']['units']);
        self::assertSame([], $rows['mailonly.example.test']['units']);
        self::assertSame([['unit' => 'panel-config', 'ok' => true, 'time' => '2026-11-06 01:30']], $rows['_server']['units']);
        self::assertSame('2026-11-06 02:08', $rows['example.test']['last_success'], 'an archive run is not a backup');
        self::assertSame('', $rows['mailonly.example.test']['last_success']);
        self::assertSame('2026-11-06 01:30', $rows['_server']['last_success']);
    }

    public function testTheArchiveColumnFromTheContractReport(): void
    {
        $rows = self::bySubscription(Status::rows(self::archiveState(), new DateTimeZone('UTC'), self::contractArchives()));

        self::assertSame(
            ['example.test', 'mailonly.example.test', 'old.example.test', 'twin.example.test', '_server'],
            array_keys($rows),
            'a subscription with archives and no backup still has a row',
        );

        $example = $rows['example.test']['archive'];
        self::assertSame(2, $example['domains']);
        self::assertSame([
            ['label' => 'Active', 'count' => 1, 'bad' => false],
            ['label' => 'Frozen', 'count' => 1, 'bad' => false],
            ['label' => 'Behind', 'count' => 1, 'bad' => false],
        ], $example['states']);
        self::assertSame([], $example['errors']);

        $old = $rows['old.example.test']['archive'];
        self::assertSame(1, $old['domains'], 'a held archive is no longer an archived domain');
        self::assertSame([
            ['label' => 'Active', 'count' => 1, 'bad' => false],
            ['label' => 'Held', 'count' => 1, 'bad' => false],
        ], $old['states']);
        self::assertSame(['old.example.test: held since 2025-10-20T02:00:00Z (off); purge due since 2026-10-20T02:00:00Z'], $old['warnings']);

        $twin = $rows['twin.example.test'];
        self::assertSame([], $twin['units']);
        self::assertSame('', $twin['last_error'], 'an archive failure is not a backup failure');
        self::assertSame(1, $twin['archive']['domains']);
        self::assertSame([
            ['label' => 'Blocked', 'count' => 1, 'bad' => true],
            ['label' => 'Failed', 'count' => 1, 'bad' => true],
        ], $twin['archive']['states']);
        self::assertSame(['twin.example.test: archives a0c1d2e3f4a5b6c7d and a0c2d3e4f5a6b7c8e carry the same binding; nothing is archived until an administrator resolves it'], $twin['archive']['errors']);
        self::assertFalse($twin['needs_adopt']);

        self::assertNull($rows['example.test']['archive']['escrow']);
        self::assertSame(['ok' => true, 'time' => '2026-11-06 05:30', 'error' => ''], $rows['_server']['archive']['escrow']);
        self::assertSame(0, $rows['_server']['archive']['domains']);
    }

    public function testAFailedArchiveRunIsShownInTheArchiveColumnOnly(): void
    {
        $state = Status::parse((string) json_encode([
            'example.test' => [
                'mail' => ['backup' => ['ok' => true, 'time' => '2026-11-06T02:00:00Z']],
                'archive:example.test' => ['archive' => ['ok' => false, 'time' => '2026-11-06T04:05:00Z', 'error' => 'destination unreachable']],
                'archive:shop.example.test' => ['archive' => ['ok' => true, 'time' => '2026-11-06T04:06:00Z', 'archive' => ['behind_bytes' => 1024]]],
            ],
            '_server' => [
                'escrow' => ['escrow' => ['ok' => false, 'time' => '2026-11-06T05:30:00Z', 'error' => 'upload refused']],
            ],
        ]));
        $rows = self::bySubscription(Status::rows($state, new DateTimeZone('UTC')));

        $example = $rows['example.test'];
        self::assertSame([['unit' => 'mail', 'ok' => true, 'time' => '2026-11-06 02:00']], $example['units']);
        self::assertSame('', $example['last_error']);
        self::assertSame(2, $example['archive']['domains'], 'without a report the state keys name the domains');
        self::assertSame([
            ['label' => 'Behind', 'count' => 1, 'bad' => false],
            ['label' => 'Failed', 'count' => 1, 'bad' => true],
        ], $example['archive']['states']);
        self::assertSame(['example.test: destination unreachable (2026-11-06 04:05)'], $example['archive']['errors']);

        self::assertSame('', $rows['_server']['last_error']);
        self::assertSame(['ok' => false, 'time' => '2026-11-06 05:30', 'error' => 'upload refused'], $rows['_server']['archive']['escrow']);
    }

    public function testAFailedStateResultAndAReportErrorForOneDomainCountOnce(): void
    {
        $state = Status::parse((string) json_encode([
            'a.example.test' => ['archive:a.example.test' => ['archive' => ['ok' => false, 'time' => '2026-11-06T04:05:00Z', 'error' => 'integrity alarm']]],
        ]));
        $archives = [[
            'domain' => 'a.example.test', 'subscription' => 'a.example.test', 'archive' => 'a0000000000000001', 'state' => 'active', 'ok' => false,
            'last_run' => null, 'last_success' => null, 'messages' => null, 'stored_bytes' => null, 'behind_bytes' => null, 'removed_24h' => null,
            'warning' => '', 'error' => 'integrity alarm',
        ]];
        $row = Status::rows($state, new DateTimeZone('UTC'), $archives)[0];

        self::assertSame([
            ['label' => 'Active', 'count' => 1, 'bad' => false],
            ['label' => 'Failed', 'count' => 1, 'bad' => true],
        ], $row['archive']['states']);
        self::assertSame(['a.example.test: integrity alarm (2026-11-06 04:05)'], $row['archive']['errors']);
    }

    public function testAnArchiveStateTheExtensionDoesNotKnowIsStillCounted(): void
    {
        $archives = [[
            'domain' => 'a.example.test', 'subscription' => 'a.example.test', 'archive' => 'a0000000000000001', 'state' => 'moving', 'ok' => true,
            'last_run' => null, 'last_success' => null, 'messages' => null, 'stored_bytes' => null, 'behind_bytes' => null, 'removed_24h' => null,
            'warning' => '', 'error' => '',
        ]];
        $row = Status::rows([], new DateTimeZone('UTC'), $archives)[0];

        self::assertSame([['label' => 'Moving', 'count' => 1, 'bad' => false]], $row['archive']['states']);
        self::assertSame(1, $row['archive']['domains']);
    }

    /** One report entry, with every key the contract gives it. */
    private static function entry(string $domain, string $subscription, string $state, string $warning = ''): array
    {
        return [
            'domain' => $domain, 'subscription' => $subscription, 'archive' => 'a0000000000000001', 'state' => $state, 'ok' => true,
            'last_run' => null, 'last_success' => null, 'messages' => null, 'stored_bytes' => null, 'behind_bytes' => 0, 'removed_24h' => null,
            'warning' => $warning, 'error' => '',
        ];
    }

    public function testADomainWithOnlyAHeldArchiveIsNotArchived(): void
    {
        $rows = self::bySubscription(Status::rows([], new DateTimeZone('UTC'), [
            self::entry('gone.example.test', 'gone.example.test', 'held', 'held since 2026-10-01T02:00:00Z (off)'),
            self::entry('a.example.test', 'two.example.test', 'active'),
            self::entry('b.example.test', 'two.example.test', 'held'),
        ]));

        $gone = $rows['gone.example.test']['archive'];
        self::assertSame(0, $gone['domains'], 'a held archive is no longer an archived domain');
        self::assertSame([['label' => 'Held', 'count' => 1, 'bad' => false]], $gone['states']);
        self::assertSame(['gone.example.test: held since 2026-10-01T02:00:00Z (off)'], $gone['warnings']);

        $two = $rows['two.example.test']['archive'];
        self::assertSame(1, $two['domains'], 'the held domain does not count next to the active one');
        self::assertSame([
            ['label' => 'Active', 'count' => 1, 'bad' => false],
            ['label' => 'Held', 'count' => 1, 'bad' => false],
        ], $two['states']);
    }

    public function testTheNewestEscrowResultIsShown(): void
    {
        $state = Status::parse((string) json_encode([
            '_server' => ['escrow' => [
                'retry' => ['ok' => false, 'time' => '2026-11-05T05:30:00Z', 'error' => 'upload refused'],
                'escrow' => ['ok' => true, 'time' => '2026-11-06T05:30:00Z'],
                'manual' => ['ok' => false, 'time' => '2026-11-04T05:30:00Z', 'error' => 'destination unreachable'],
            ]],
        ]));
        $row = Status::rows($state, new DateTimeZone('UTC'))[0];

        self::assertSame(['ok' => true, 'time' => '2026-11-06 05:30', 'error' => ''], $row['archive']['escrow']);
    }

    public function testOnlyARowWithBackupResultsOffersABackup(): void
    {
        $rows = self::bySubscription(Status::rows(self::archiveState(), new DateTimeZone('UTC'), self::contractArchives()));

        self::assertTrue($rows['example.test']['can_back_up']);
        self::assertFalse($rows['mailonly.example.test']['can_back_up'], 'its state holds archive results only');
        self::assertFalse($rows['twin.example.test']['can_back_up'], 'it is named only in the report\'s archives');
        self::assertFalse($rows['old.example.test']['can_back_up'], 'it is named only in the report\'s archives');
        self::assertFalse($rows['_server']['can_back_up'], 'the server backup runs with the whole run');
    }

    public function testASubscriptionWithoutArchivesHasAnEmptyColumn(): void
    {
        $row = Status::rows(Status::parse(self::SAMPLE), new DateTimeZone('UTC'))[1];

        self::assertSame(['domains' => 0, 'states' => [], 'errors' => [], 'warnings' => [], 'escrow' => null], $row['archive']);
    }

    public function testARowAsksForAdoptOnlyOnTheCoresAdoptRefusal(): void
    {
        $state = Status::parse((string) json_encode([
            'example.test' => ['mail' => ['backup' => ['ok' => false, 'time' => '2026-10-29T01:00:00Z', 'error' => 'repository key /etc/relical/keys/example.test.key has no recorded owner; if it is this subscription\'s (id "17"), run relical adopt --subscription example.test once to record the id']]],
            'other.example.test' => ['mail' => ['backup' => ['ok' => false, 'time' => '2026-10-29T01:00:00Z', 'error' => 'doveadm failed']]],
        ]));
        $rows = Status::rows($state);

        self::assertSame([true, false], array_column($rows, 'needs_adopt'));
    }
    // ----- the key escrow on the settings page -----

    public function testTheEscrowSummaryShowsTheLastVerifiedUploadAndTheLastRun(): void
    {
        $note = 'relical/_escrow/host.example.test/relical-keys-host.example.test-20261106T053012Z.tar.age, 214 files, 2 recipients, verified; rotated 1';
        $state = Status::parse((string) json_encode([
            '_server' => ['escrow' => ['escrow' => ['ok' => true, 'time' => '2026-11-06T05:30:12Z', 'note' => $note]]],
        ]));
        $record = ['name' => 'relical-keys-host.example.test-20261106T053012Z.tar.age', 'time' => '2026-11-06T05:30:12Z'];

        self::assertSame([
            'last_verified' => ['time' => '2026-11-06 05:30', 'name' => 'relical-keys-host.example.test-20261106T053012Z.tar.age'],
            'last' => ['ok' => true, 'time' => '2026-11-06 05:30', 'error' => '', 'note' => $note],
        ], Status::escrow($state, $record, new DateTimeZone('UTC')));
    }

    public function testAFailedRunKeepsTheLastVerifiedUploadInView(): void
    {
        $state = Status::parse((string) json_encode([
            '_server' => ['escrow' => ['escrow' => ['ok' => false, 'time' => '2026-11-07T05:30:00Z', 'error' => 'the escrow destination: connection refused']]],
        ]));
        $record = ['name' => 'relical-keys-host.example.test-20261106T053012Z.tar.age', 'time' => '2026-11-06T05:30:12Z'];

        $summary = Status::escrow($state, $record, new DateTimeZone('Africa/Johannesburg'));
        self::assertSame(['time' => '2026-11-06 07:30', 'name' => 'relical-keys-host.example.test-20261106T053012Z.tar.age'], $summary['last_verified']);
        self::assertSame(['ok' => false, 'time' => '2026-11-07 07:30', 'error' => 'the escrow destination: connection refused', 'note' => ''], $summary['last']);
    }

    public function testWithoutARecordAnOkRunIsTheLastVerifiedUpload(): void
    {
        $state = Status::parse((string) json_encode([
            '_server' => ['escrow' => [
                'escrow' => ['ok' => true, 'time' => '2026-11-06T05:30:12Z', 'note' => 'verified'],
                'older' => ['ok' => false, 'time' => '2026-11-05T05:30:00Z', 'error' => 'refused'],
            ]],
        ]));
        $summary = Status::escrow($state, null, new DateTimeZone('UTC'));
        self::assertSame(['time' => '2026-11-06 05:30', 'name' => ''], $summary['last_verified']);
        self::assertTrue($summary['last']['ok']);

        // Nothing run yet, and nothing for the server at all.
        self::assertSame(['last_verified' => null, 'last' => null], Status::escrow([], null, new DateTimeZone('UTC')));
        self::assertSame(['last_verified' => null, 'last' => null], Status::escrow(Status::parse(self::SAMPLE), null, new DateTimeZone('UTC')));

        // A failure without a record has no verified upload.
        $failed = Status::parse((string) json_encode([
            '_server' => ['escrow' => ['escrow' => ['ok' => false, 'time' => '2026-11-06T05:30:00Z', 'error' => 'key escrow is not configured']]],
        ]));
        $summary = Status::escrow($failed, null, new DateTimeZone('UTC'));
        self::assertNull($summary['last_verified']);
        self::assertSame('key escrow is not configured', $summary['last']['error']);
    }
}
