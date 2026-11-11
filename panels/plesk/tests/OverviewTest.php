<?php

declare(strict_types=1);

namespace Noiz\Relical\Tests;

use Noiz\Relical\Overview;
use PHPUnit\Framework\TestCase;

final class OverviewTest extends TestCase
{
    private const KEY = 'AAAAC3NzaC1lZDI1NTE5AAAAIAECAwQFBgcICQoLDA0ODxAREhMUFRYXGBkaGxwdHh8g';

    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/relical-overview-' . bin2hex(random_bytes(4));
        mkdir($this->dir, 0700);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->dir . '/*') ?: [] as $file) {
            unlink($file);
        }
        rmdir($this->dir);
    }

    public function testThePublicKeyIsOneValidatedLine(): void
    {
        file_put_contents($this->dir . '/id_ed25519.pub', 'ssh-ed25519 ' . self::KEY . " relical@host.example.test\n");

        self::assertSame(['key' => 'ssh-ed25519 ' . self::KEY . ' relical@host.example.test', 'error' => ''], Overview::publicKey($this->dir . '/id_ed25519.pub'));
    }

    public function testAMissingSymlinkedOrPrivateKeyIsAnError(): void
    {
        self::assertStringContainsString('is missing', Overview::publicKey($this->dir . '/none.pub')['error']);

        file_put_contents($this->dir . '/real.pub', 'ssh-ed25519 ' . self::KEY);
        symlink($this->dir . '/real.pub', $this->dir . '/link.pub');
        self::assertSame('', Overview::publicKey($this->dir . '/link.pub')['key']);

        file_put_contents($this->dir . '/private.pub', "-----BEGIN OPENSSH PRIVATE KEY-----\nb3BlbnNzaC1rZXktdjEAAAAA\n-----END OPENSSH PRIVATE KEY-----\n");
        $private = Overview::publicKey($this->dir . '/private.pub');
        self::assertSame('', $private['key']);
        self::assertNotSame('', $private['error']);
    }

    public function testParseKeepsEachPart(): void
    {
        $parts = Overview::parse([
            'public_key' => ['key' => 'ssh-ed25519 ' . self::KEY, 'error' => ''],
            'status' => ['code' => 0, 'stdout' => '{}', 'stderr' => '', 'timed_out' => false],
            'report' => ['code' => 2, 'stdout' => '', 'stderr' => 'unknown command report', 'timed_out' => false],
        ], 'unused');

        self::assertSame('ssh-ed25519 ' . self::KEY, $parts['public_key']['key']);
        self::assertSame(['code' => 0, 'stdout' => '{}', 'stderr' => '', 'timed_out' => false], $parts['status']);
        self::assertSame(2, $parts['report']['code']);
    }

    public function testAFailedCallFillsEveryPartWithTheReason(): void
    {
        $parts = Overview::parse(null, 'the server did not finish in time');

        self::assertSame(['key' => '', 'error' => 'the server did not finish in time'], $parts['public_key']);
        self::assertSame(['code' => -1, 'stdout' => '', 'stderr' => 'the server did not finish in time', 'timed_out' => false], $parts['status']);
        self::assertSame(-1, $parts['report']['code']);
    }

    public function testATimedOutCoreCallSaysSo(): void
    {
        $parts = Overview::parse(['status' => ['code' => -1, 'stdout' => '', 'stderr' => '', 'timed_out' => true]], 'x');

        self::assertTrue($parts['status']['timed_out']);
        self::assertStringContainsString('did not answer within 6 seconds', $parts['status']['stderr']);
        self::assertSame('x', $parts['report']['stderr'], 'a missing part');

        $report = Overview::parse(['report' => ['code' => -1, 'stdout' => '', 'stderr' => '', 'timed_out' => true]], 'x');
        self::assertStringContainsString('within 12 seconds', $report['report']['stderr']);
    }

    public function testThePageWaitsLongerThanBothCalls(): void
    {
        self::assertGreaterThan(Overview::timeout('status') + Overview::timeout('report'), Overview::TIMEOUT);
    }

    public function testTheLastFailureIsReadBackOrIgnored(): void
    {
        file_put_contents($this->dir . '/last-failure.json', '{"unit":"relical-backup.service","time":"2026-10-29T01:00:00+00:00"}');
        self::assertSame(['unit' => 'relical-backup.service', 'time' => '2026-10-29T01:00:00+00:00'], Overview::lastFailure($this->dir . '/last-failure.json'));
        self::assertNull(Overview::lastFailure($this->dir . '/none.json'));
        file_put_contents($this->dir . '/bad.json', '{"unit":"sshd.service","time":"2026-10-29T01:00:00+00:00"}');
        self::assertNull(Overview::lastFailure($this->dir . '/bad.json'));

        $parts = Overview::parse(['last_failure' => ['unit' => 'relical-check.service', 'time' => '2026-10-29T13:00:00+00:00']], 'x');
        self::assertSame('relical-check.service', $parts['last_failure']['unit']);
        self::assertNull(Overview::parse(null, 'x')['last_failure']);
    }

    public function testTheHeadline(): void
    {
        $rows = [['last_success' => '2026-10-28 01:10'], ['last_success' => ''], ['last_success' => '2026-10-29 01:05']];
        $report = ['available' => true, 'failed_count' => 1, 'skipped_count' => 2];
        $failure = ['unit' => 'relical-backup.service', 'time' => '2026-10-29T03:00:00+00:00'];

        self::assertSame([
            'last_success' => '2026-10-29 01:05',
            'failed' => 1,
            'skipped' => 2,
            'last_failure' => 'the nightly backup at 2026-10-29 03:00',
        ], Overview::headline($rows, $report, $failure, new \DateTimeZone('UTC')));

        self::assertSame(
            ['last_success' => '', 'failed' => null, 'skipped' => null, 'last_failure' => ''],
            Overview::headline([], ['available' => false, 'failed_count' => 0, 'skipped_count' => 0], null)
        );
    }

    /** @return iterable<string, array{string, string}> */
    public static function failedServices(): iterable
    {
        yield 'backup' => ['relical-backup.service', 'the nightly backup at 2026-10-29 03:00'];
        yield 'check' => ['relical-check.service', 'the weekly check at 2026-10-29 03:00'];
        yield 'archive' => ['relical-archive.service', 'an email archive run at 2026-10-29 03:00'];
        yield 'escrow' => ['relical-escrow.service', 'the key escrow upload at 2026-10-29 03:00'];
    }

    /** @dataProvider failedServices */
    public function testTheHeadlineNamesEachServiceByItsLabel(string $unit, string $line): void
    {
        $file = $this->dir . '/last-failure.json';
        file_put_contents($file, (string) json_encode(['unit' => $unit, 'time' => '2026-10-29T03:00:00+00:00']));
        $failure = Overview::lastFailure($file);
        self::assertNotNull($failure, 'notify.php writes a record for every service it reports');

        $headline = Overview::headline([], ['available' => false, 'failed_count' => 0, 'skipped_count' => 0], $failure, new \DateTimeZone('UTC'));
        self::assertSame($line, $headline['last_failure']);
    }

    public function testTheDestinationInForceIsReadFromConfigJson(): void
    {
        $config = \Noiz\Relical\ConfigWriter::render([
            'sftp_host' => 'u000000-sub1.your-storagebox.example', 'sftp_port' => 23, 'sftp_user' => 'u000000-sub1',
            'sftp_path' => 'relical', 'retention' => ['daily' => 14, 'weekly' => 8, 'monthly' => 12],
            'backup_time' => '01:00', 'limit_upload_kib' => 0,
            'destination_records' => [], 'jobs' => [],
        ], 'host.example.test');
        file_put_contents($this->dir . '/config.json', \Noiz\Relical\ConfigWriter::toJson($config));

        self::assertSame('u000000-sub1@u000000-sub1.your-storagebox.example:relical (port 23)', Overview::configuredDestination($this->dir . '/config.json'));
        self::assertSame('', Overview::configuredDestination($this->dir . '/none.json'));
        file_put_contents($this->dir . '/bad.json', '{"default_destination":"x","destinations":{"x":{"repository":"/srv/restic"}}}');
        self::assertSame('', Overview::configuredDestination($this->dir . '/bad.json'));
        file_put_contents($this->dir . '/garbage.json', 'not json');
        self::assertSame('', Overview::configuredDestination($this->dir . '/garbage.json'));

        // Written from a destination record and a job alone, without 0.3.0
        // settings: not a 0.3.0 configuration left from before.
        copy(__DIR__ . '/fixtures/contract/config-jobs.json', $this->dir . '/jobs.json');
        self::assertSame('', Overview::configuredDestination($this->dir . '/jobs.json'));

        self::assertSame('a@b.example:c (port 22)', Overview::parse(['config_destination' => 'a@b.example:c (port 22)'], 'x')['config_destination']);
        self::assertSame('', Overview::parse(null, 'x')['config_destination']);
    }
    public function testAnEscrowRecordOfTheReadLimitIsNotRead(): void
    {
        // A valid record padded to exactly the limit: it may have been cut, so it is not read.
        $record = (string) json_encode(['name' => 'relical-keys-host.example.test-20261106T053012Z.tar.age', 'time' => '2026-11-06T05:30:12Z']);
        $limit = 16 << 20;
        file_put_contents($this->dir . '/limit.json', $record . str_repeat(' ', $limit - strlen($record)));
        self::assertSame($limit, filesize($this->dir . '/limit.json'));
        self::assertNull(Overview::escrowRecord($this->dir . '/limit.json'));

        file_put_contents($this->dir . '/below.json', $record . str_repeat(' ', $limit - 1 - strlen($record)));
        self::assertSame(['name' => 'relical-keys-host.example.test-20261106T053012Z.tar.age', 'time' => '2026-11-06T05:30:12Z'], Overview::escrowRecord($this->dir . '/below.json'));
    }

    public function testTheLastVerifiedEscrowUploadIsReadFromItsRecord(): void
    {
        // escrow.json as the contract fixes it (json.MarshalIndent of the core's escrow.Record).
        $fixture = __DIR__ . '/fixtures/contract/escrow-record.json';
        $expected = ['name' => 'relical-keys-host.example.test-20261106T053012Z.tar.age', 'time' => '2026-11-06T05:30:12Z'];
        self::assertSame($expected, Overview::escrowRecord($fixture));

        $record = json_decode((string) file_get_contents($fixture), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame(['name', 'time', 'recipients', 'files'], array_keys($record));
        for ($i = 0; $i < 20000; $i++) {
            // Many archives: the record is larger than any other file the page reads.
            $record['files'][sprintf('archive/a%016x.key', $i)] = hash('sha256', (string) $i);
        }
        file_put_contents($this->dir . '/escrow.json', json_encode($record, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");
        self::assertGreaterThan(1 << 20, filesize($this->dir . '/escrow.json'));

        self::assertSame($expected, Overview::escrowRecord($this->dir . '/escrow.json'));
        self::assertSame($expected, Overview::parse(['escrow_record' => $expected], 'x')['escrow_record']);
        self::assertNull(Overview::parse(null, 'x')['escrow_record']);

        self::assertNull(Overview::escrowRecord($this->dir . '/none.json'));
        symlink($this->dir . '/escrow.json', $this->dir . '/link.json');
        self::assertNull(Overview::escrowRecord($this->dir . '/link.json'));
        file_put_contents($this->dir . '/garbage.json', 'not json');
        self::assertNull(Overview::escrowRecord($this->dir . '/garbage.json'));
        foreach ([
            ['name' => '../../etc/shadow', 'time' => '2026-11-06T05:30:12Z'],
            ['name' => 'relical-keys-host.example.test-20261106T053012Z.tar.age', 'time' => 'yesterday'],
            ['name' => 'relical-keys-host.example.test-20261106T053012Z.tar.age<script>', 'time' => '2026-11-06T05:30:12Z'],
            ['name' => ['x'], 'time' => '2026-11-06T05:30:12Z'],
            ['time' => '2026-11-06T05:30:12Z'],
        ] as $i => $bad) {
            file_put_contents($this->dir . "/bad$i.json", json_encode($bad));
            self::assertNull(Overview::escrowRecord($this->dir . "/bad$i.json"), (string) json_encode($bad));
            self::assertNull(Overview::parse(['escrow_record' => $bad], 'x')['escrow_record']);
        }
    }
}
