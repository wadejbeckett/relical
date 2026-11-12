<?php

declare(strict_types=1);

namespace Noiz\Relical\Tests;

use InvalidArgumentException;
use Noiz\Relical\Notify;
use Noiz\Relical\Units;
use PHPUnit\Framework\TestCase;
use SimpleXMLElement;

final class NotifyTest extends TestCase
{
    private const NOW = 1793235600; // 2026-10-29T01:00:00Z

    private ?string $dir = null;

    protected function tearDown(): void
    {
        if ($this->dir !== null) {
            foreach ((array) scandir($this->dir) as $name) {
                if ($name !== '.' && $name !== '..') {
                    @unlink($this->dir . '/' . $name);
                }
            }
            @rmdir($this->dir);
            $this->dir = null;
        }
    }

    private function dir(): string
    {
        if ($this->dir === null) {
            $this->dir = sys_get_temp_dir() . '/relical-notify-' . bin2hex(random_bytes(6));
            mkdir($this->dir, 0700);
        }

        return $this->dir;
    }

    private function sentPath(): string
    {
        return $this->dir() . '/notify-sent.json';
    }

    public function testOnlyTheFourServicesAndTheJobsServiceAreReported(): void
    {
        self::assertSame([...Units::SERVICES, Units::JOBS_SERVICE], Notify::UNITS);
        foreach (['relical-backup.service', 'relical-check.service', 'relical-archive.service', 'relical-escrow.service'] as $unit) {
            self::assertSame($unit, Notify::unit($unit));
        }
        // A backup job's Run now unit (Units::jobService) is reported too.
        self::assertSame('relical-job-j1.service', Notify::unit('relical-job-j1.service'));
        self::assertSame(['unit' => 'relical-job-j1.service', 'time' => '2026-11-11T02:00:00+00:00'], Notify::parseRecord(['unit' => 'relical-job-j1.service', 'time' => '2026-11-11T02:00:00+00:00']));
        $fingerprint = str_repeat('a', 64);
        self::assertSame(['relical-job-j1.service' => [$fingerprint => '2026-11-11T02:00:00+00:00']], Notify::parseSent(['relical-job-j1.service' => [$fingerprint => '2026-11-11T02:00:00+00:00']]));
        self::assertStringStartsWith('Backup job j1 (relical-job-j1.service) failed on h.test', Notify::message('relical-job-j1.service', 'h.test', 1762826400, [])['body']);
        foreach (['', 'relical-notify@x.service', 'relical-archive.timer', 'sshd.service', '../x', 'relical-backup.service; id', 'relical-job-J1.service', 'relical-job-.service'] as $bad) {
            try {
                Notify::unit($bad);
                self::fail($bad . ' was accepted');
            } catch (InvalidArgumentException $e) {
                self::assertStringContainsString('notify.php takes', $e->getMessage());
            }
        }
    }

    /**
     * A failed relical-jobs.service (the jobs timer's `backup --due`) is
     * logged, kept for the Overview and mailed under its own label.
     */
    public function testAFailedJobsServiceIsReportedAndMailed(): void
    {
        $unit = 'relical-jobs.service';
        self::assertSame($unit, Notify::unit($unit));
        self::assertSame(
            "2026-10-29T01:00:00+00:00 relical-notify: relical-jobs.service failed; see journalctl -u relical-jobs.service\n",
            Notify::logLine($unit, self::NOW)
        );
        $record = Notify::record($unit, self::NOW);
        self::assertSame($record, Notify::parseRecord(json_decode((string) json_encode($record), true)));

        $mail = Notify::message($unit, 'h.test', self::NOW, ['line 1'], ['job j1 failed']);
        self::assertSame('Relical: the scheduled backup jobs failed on h.test', $mail['subject']);
        self::assertStringStartsWith('The scheduled backup jobs (relical-jobs.service) failed on h.test at 2026-10-29 01:00 UTC.', $mail['body']);
        self::assertStringContainsString('journalctl -u relical-jobs.service', $mail['body']);

        $calls = 0;
        $send = static function () use (&$calls): bool {
            $calls++;

            return true;
        };
        $set = Notify::failures(self::report(), 'exit-code')['set'];
        self::assertSame(['mailed' => true, 'repeat' => false, 'problems' => []], Notify::decideAndRecord($this->sentPath(), $unit, $set, self::NOW, $send));
        self::assertSame(1, $calls);
        self::assertArrayHasKey($unit, Notify::parseSent(json_decode((string) file_get_contents($this->sentPath()), true)));
        self::assertNotContains('relical-jobs.timer', Notify::UNITS);
        foreach (['relical-jobs.timer', 'relical-jobs@.service', 'relical-jobs.service.service'] as $bad) {
            try {
                Notify::unit($bad);
                self::fail($bad . ' was accepted');
            } catch (InvalidArgumentException $e) {
                self::assertStringContainsString('notify.php takes', $e->getMessage());
            }
        }
    }

    public function testLogLineAndRecord(): void
    {
        self::assertSame(
            "2026-10-29T01:00:00+00:00 relical-notify: relical-backup.service failed; see journalctl -u relical-backup.service\n",
            Notify::logLine('relical-backup.service', self::NOW)
        );
        $record = Notify::record('relical-check.service', self::NOW);
        self::assertSame(['unit' => 'relical-check.service', 'time' => '2026-10-29T01:00:00+00:00'], $record);
        self::assertSame($record, Notify::parseRecord(json_decode((string) json_encode($record), true)));
    }

    public function testMalformedRecordsReadAsNone(): void
    {
        foreach ([null, 'x', [], ['unit' => 'sshd.service', 'time' => '2026-10-29T01:00:00Z'], ['unit' => 'relical-backup.service', 'time' => 'never'], ['unit' => 'relical-backup.service']] as $bad) {
            self::assertNull(Notify::parseRecord($bad));
        }
    }

    public function testMessageNamesTheRunTheHostAndTheLogTail(): void
    {
        $tail = array_map(static fn (int $i): string => 'line ' . $i, range(1, 40));
        $mail = Notify::message('relical-backup.service', "host.example.test\nBcc: x@y", self::NOW, $tail);

        self::assertSame('Relical: the nightly backup failed on host.example.testBccxy', $mail['subject']);
        self::assertStringNotContainsString("\n", $mail['subject']);
        self::assertStringContainsString('relical-backup.service', $mail['body']);
        self::assertStringContainsString('2026-10-29 01:00 UTC', $mail['body']);
        self::assertStringContainsString('journalctl -u relical-backup.service', $mail['body']);
        self::assertStringContainsString("line 40\n", $mail['body']);
        self::assertStringNotContainsString("line 10\n", $mail['body'], 'only the last 30 lines');
        self::assertStringContainsString('The run log is empty.', Notify::message('relical-check.service', 'h.test', self::NOW, [])['body']);
        self::assertStringNotContainsString('What the last report shows', $mail['body'], 'no failure list when there is none');
    }

    /** @return iterable<string, array{string, string}> */
    public static function labels(): iterable
    {
        yield 'backup' => ['relical-backup.service', 'Relical: the nightly backup failed on h.test'];
        yield 'check' => ['relical-check.service', 'Relical: the weekly check failed on h.test'];
        yield 'archive' => ['relical-archive.service', 'Relical: an email archive run failed on h.test'];
        yield 'escrow' => ['relical-escrow.service', 'Relical: the key escrow upload failed on h.test'];
        yield 'jobs' => ['relical-jobs.service', 'Relical: the scheduled backup jobs failed on h.test'];
    }

    /** @dataProvider labels */
    public function testEachServiceIsNamedByItsOwnLabel(string $unit, string $subject): void
    {
        $mail = Notify::message($unit, 'h.test', self::NOW, []);

        self::assertSame($subject, $mail['subject']);
        self::assertStringStartsWith(ucfirst(Units::label($unit)) . ' (' . $unit . ') failed on h.test', $mail['body']);
    }

    public function testTheMailListsWhatTheReportShows(): void
    {
        $failures = Notify::failures(self::report(), 'exit-code');
        $mail = Notify::message('relical-archive.service', 'h.test', self::NOW, [], $failures['lines']);

        self::assertStringContainsString("What the last report shows:\n\n- example.test mail: restic exited 1\n", $mail['body']);
        self::assertStringContainsString("- archive of shop.example.test: the destination could not be reached\n", $mail['body']);
        self::assertStringContainsString("- critical: integrity alarm al3f9c2e17b4d5 on example.test\n", $mail['body']);
    }

    /** @return array<string, mixed> a `relical report` with one failed row, two failed archives and a critical entry */
    private static function report(array $override = []): array
    {
        return array_merge([
            'rows' => [
                ['subscription' => 'example.test', 'unit' => 'mail', 'ok' => false, 'time' => '2026-10-29T00:59:00Z', 'error' => 'restic exited 1'],
                ['subscription' => 'example.test', 'unit' => 'files', 'ok' => true, 'time' => '2026-10-29T00:59:00Z', 'error' => ''],
            ],
            'archives' => [
                ['domain' => 'example.test', 'archive' => 'a3f9c2e17b4d5a608', 'ok' => true, 'error' => ''],
                ['domain' => 'shop.example.test', 'archive' => 'a5d07c3e9b1f24861', 'ok' => false, 'error' => 'the destination could not be reached'],
            ],
            'critical' => ['integrity alarm al3f9c2e17b4d5 on example.test'],
        ], $override);
    }

    public function testTheFailureSetNamesWhatFailedNotHowItWasWorded(): void
    {
        $set = Notify::failures(self::report(), 'exit-code')['set'];

        self::assertSame([
            'archive shop.example.test a5d07c3e9b1f24861',
            'critical integrity alarm al3f9c2e17b4d5 on example.test',
            'result exit-code',
            'row example.test mail',
        ], $set);

        // A new wording or time of the same failures is the same set.
        $reworded = self::report();
        $reworded['rows'][0]['error'] = 'restic exited 1 after 3 retries';
        $reworded['rows'][0]['time'] = '2026-10-29T01:59:00Z';
        $reworded['archives'][1]['error'] = 'timed out after 30 s';
        self::assertSame($set, Notify::failures($reworded, 'exit-code')['set']);

        self::assertSame(['report unavailable', 'result timeout'], Notify::failures(null, 'timeout')['set']);
        self::assertSame(['report unavailable'], Notify::failures(null, '')['set']);
        self::assertSame(['report unavailable'], Notify::failures(null, "exit-code\nBcc: x")['set'], 'an odd result is left out');
        self::assertSame(['The report could not be read.'], Notify::failures(null, '')['lines']);
        self::assertSame([], Notify::failures(['rows' => [], 'archives' => [], 'critical' => []], '')['set']);
    }

    public function testAnInvalidInventoryEntryIsInTheSet(): void
    {
        // 0.2.1: the nightly unit fails for an adapter entry marked "invalid": true,
        // which the report shows as a failed row of unit inventory.
        $report = self::report(['rows' => [['subscription' => 'broken.example.test', 'unit' => 'inventory', 'ok' => false, 'time' => '', 'error' => 'Plesk could not report it']]]);
        $failures = Notify::failures($report, 'exit-code');

        self::assertContains('row broken.example.test inventory', $failures['set']);
        self::assertContains('broken.example.test inventory: Plesk could not report it', $failures['lines']);
    }

    public function testIdenticalFailuresAreMailedAtMostOnceInSixHours(): void
    {
        $set = Notify::failures(self::report(), 'exit-code')['set'];
        $unit = 'relical-archive.service';

        self::assertTrue(Notify::shouldMail([], $unit, $set, self::NOW), 'the first failure is mailed');
        $sent = Notify::markSent([], $unit, $set, self::NOW);
        self::assertFalse(Notify::shouldMail($sent, $unit, $set, self::NOW + 3600), 'the next hourly run with the same failures is not');
        self::assertFalse(Notify::shouldMail($sent, $unit, $set, self::NOW + 6 * 3600 - 1));
        self::assertTrue(Notify::shouldMail($sent, $unit, $set, self::NOW + 6 * 3600), 'six hours later it is mailed again');
        self::assertTrue(Notify::shouldMail($sent, $unit, $set, self::NOW - 60), 'a clock that went back does not silence it');

        // Per unit: another service with the same set is mailed.
        self::assertTrue(Notify::shouldMail($sent, 'relical-backup.service', $set, self::NOW + 60));
        // A different set is mailed at once.
        $other = Notify::failures(self::report(['critical' => []]), 'exit-code')['set'];
        self::assertTrue(Notify::shouldMail($sent, $unit, $other, self::NOW + 60));
    }

    public function testANewCriticalEntryIsAlwaysMailed(): void
    {
        $unit = 'relical-archive.service';
        $set = Notify::failures(self::report(), 'exit-code')['set'];
        $sent = Notify::markSent([], $unit, $set, self::NOW);

        $more = Notify::failures(self::report(['critical' => ['integrity alarm al3f9c2e17b4d5 on example.test', 'lost mail in mailonly.example.test']]), 'exit-code')['set'];
        self::assertTrue(Notify::shouldMail($sent, $unit, $more, self::NOW + 60));
    }

    public function testTheSentRecordRoundTripsAndMalformedRecordsAreIgnored(): void
    {
        $set = Notify::failures(self::report(), 'exit-code')['set'];
        $sent = Notify::markSent([], 'relical-archive.service', $set, self::NOW);
        $sent = Notify::markSent($sent, 'relical-backup.service', [], self::NOW + 10);

        $back = Notify::parseSent(json_decode((string) json_encode($sent), true));
        self::assertSame($sent, $back);
        self::assertCount(1, $back['relical-archive.service']);
        $fingerprint = (string) array_key_first($back['relical-archive.service']);
        self::assertMatchesRegularExpression('/^[0-9a-f]{64}$/D', $fingerprint);
        self::assertSame('2026-10-29T01:00:00+00:00', $back['relical-archive.service'][$fingerprint]);
        self::assertFalse(Notify::shouldMail($back, 'relical-archive.service', $set, self::NOW + 60));

        $good = str_repeat('a', 64);
        foreach ([null, 'x', [], ['sshd.service' => [$good => '2026-10-29T01:00:00Z']],
            ['relical-archive.service' => [$good => 'never']],
            ['relical-archive.service' => ['short' => '2026-10-29T01:00:00Z']],
            ['relical-archive.service' => [$good => 7]],
            ['relical-archive.service' => ['time' => '2026-10-29T01:00:00Z', 'set' => $good]],
            ['relical-archive.service' => 'x']] as $bad) {
            self::assertSame([], Notify::parseSent($bad), json_encode($bad));
        }
    }

    public function testAlternatingFailureSetsAreEachMailedAtMostOnceInSixHours(): void
    {
        // The hourly archive run fails with archive X, then Y, then X again.
        $unit = 'relical-archive.service';
        $x = Notify::failures(self::report(['archives' => [['domain' => 'x.example.test', 'archive' => 'arx', 'ok' => false, 'error' => 'e']]]), 'exit-code')['set'];
        $y = Notify::failures(self::report(['archives' => [['domain' => 'y.example.test', 'archive' => 'ary', 'ok' => false, 'error' => 'e']]]), 'exit-code')['set'];
        self::assertNotSame($x, $y);

        self::assertTrue(Notify::shouldMail([], $unit, $x, self::NOW));
        $sent = Notify::markSent([], $unit, $x, self::NOW);
        self::assertTrue(Notify::shouldMail($sent, $unit, $y, self::NOW + 3600), 'a different set is mailed at once');
        $sent = Notify::markSent($sent, $unit, $y, self::NOW + 3600);
        self::assertFalse(Notify::shouldMail($sent, $unit, $x, self::NOW + 7200), 'X was mailed two hours ago');
        self::assertFalse(Notify::shouldMail($sent, $unit, $y, self::NOW + 7200), 'Y was mailed an hour ago');
        self::assertTrue(Notify::shouldMail($sent, $unit, $x, self::NOW + 6 * 3600), 'X six hours after it was mailed');
        self::assertFalse(Notify::shouldMail($sent, $unit, $y, self::NOW + 6 * 3600), 'Y only five hours after');
    }

    public function testExpiredEntriesAreDroppedWhenAMailIsRecorded(): void
    {
        $unit = 'relical-archive.service';
        $sent = [];
        for ($i = 0; $i < 10; $i++) {
            $set = ['critical entry ' . $i];
            $sent = Notify::markSent($sent, $unit, $set, self::NOW + $i * 3600);
        }
        // At NOW + 9 h, the entries of NOW .. NOW + 3 h are six hours old or more.
        self::assertCount(6, $sent[$unit]);
        self::assertTrue(Notify::shouldMail($sent, $unit, ['critical entry 3'], self::NOW + 9 * 3600));
        self::assertFalse(Notify::shouldMail($sent, $unit, ['critical entry 4'], self::NOW + 9 * 3600));
    }

    public function testASecondIdenticalFailureIsNotMailedAgain(): void
    {
        $path = $this->sentPath();
        $set = Notify::failures(self::report(), 'exit-code')['set'];
        $calls = 0;
        $send = static function () use (&$calls): bool {
            $calls++;

            return true;
        };

        $first = Notify::decideAndRecord($path, 'relical-archive.service', $set, self::NOW, $send);
        self::assertSame(['mailed' => true, 'repeat' => false, 'problems' => []], $first);
        self::assertFileExists($path);

        $second = Notify::decideAndRecord($path, 'relical-archive.service', $set, self::NOW + 3600, $send);
        self::assertFalse($second['mailed']);
        self::assertTrue($second['repeat']);
        self::assertStringContainsString('2026-10-29T01:00:00+00:00', $second['problems'][0]);
        self::assertSame(1, $calls, 'the repeat is not sent');

        $later = Notify::decideAndRecord($path, 'relical-archive.service', $set, self::NOW + 6 * 3600, $send);
        self::assertTrue($later['mailed']);
        self::assertSame(2, $calls, 'six hours later it is sent again');
    }

    public function testAFailedSendWritesNoRecord(): void
    {
        $path = $this->sentPath();
        $set = Notify::failures(self::report(), 'exit-code')['set'];
        $calls = 0;
        $fails = static function () use (&$calls): bool {
            $calls++;

            return false;
        };

        $out = Notify::decideAndRecord($path, 'relical-archive.service', $set, self::NOW, $fails);
        self::assertSame(['mailed' => false, 'repeat' => false, 'problems' => []], $out);
        self::assertFileDoesNotExist($path);

        $again = Notify::decideAndRecord($path, 'relical-archive.service', $set, self::NOW + 3600, $fails);
        self::assertFalse($again['repeat'], 'a mail that did not go out is tried again');
        self::assertSame(2, $calls);
    }

    public function testAMalformedRecordMails(): void
    {
        $path = $this->sentPath();
        $set = Notify::failures(self::report(), 'exit-code')['set'];
        $sent = Notify::markSent([], 'relical-archive.service', $set, self::NOW);
        foreach (['not json', '[]', '{"relical-archive.service":{"short":"2026-10-29T01:00:00Z"}}', substr((string) json_encode($sent), 0, -2)] as $bad) {
            file_put_contents($path, $bad);
            $calls = 0;
            $out = Notify::decideAndRecord($path, 'relical-archive.service', $set, self::NOW + 60, static function () use (&$calls): bool {
                $calls++;

                return true;
            });
            self::assertTrue($out['mailed'], $bad);
            self::assertSame(1, $calls, $bad);
            self::assertSame(Notify::markSent([], 'relical-archive.service', $set, self::NOW + 60), Notify::parseSent(json_decode((string) file_get_contents($path), true)), 'the record is written anew');
        }
    }

    public function testTwoUnitsDoNotShareARecord(): void
    {
        $path = $this->sentPath();
        $set = Notify::failures(self::report(), 'exit-code')['set'];
        $send = static fn (): bool => true;

        self::assertTrue(Notify::decideAndRecord($path, 'relical-archive.service', $set, self::NOW, $send)['mailed']);
        self::assertTrue(Notify::decideAndRecord($path, 'relical-backup.service', $set, self::NOW + 60, $send)['mailed'], 'the same set of another unit is mailed');
        self::assertTrue(Notify::decideAndRecord($path, 'relical-archive.service', $set, self::NOW + 120, $send)['repeat'], 'the archive unit keeps its own record');
        self::assertTrue(Notify::decideAndRecord($path, 'relical-backup.service', $set, self::NOW + 180, $send)['repeat']);

        $record = Notify::parseSent(json_decode((string) file_get_contents($path), true));
        self::assertSame(['relical-archive.service', 'relical-backup.service'], array_keys($record));
    }

    public function testWithoutTheLockTheFailureIsMailedAndNotRecorded(): void
    {
        $path = $this->dir() . '/missing/notify-sent.json';
        $set = Notify::failures(self::report(), 'exit-code')['set'];
        $calls = 0;
        $send = static function () use (&$calls): bool {
            $calls++;

            return true;
        };

        $out = Notify::decideAndRecord($path, 'relical-archive.service', $set, self::NOW, $send);
        self::assertTrue($out['mailed']);
        self::assertSame(1, $calls);
        self::assertStringContainsString('mailed without the repeat check', $out['problems'][0]);
        self::assertFileDoesNotExist($path);
    }

    public function testASymbolicLinkRecordIsNotFollowed(): void
    {
        $path = $this->sentPath();
        $target = $this->dir() . '/elsewhere.json';
        file_put_contents($target, 'keep');
        symlink($target, $path);
        $set = Notify::failures(self::report(), 'exit-code')['set'];

        $out = Notify::decideAndRecord($path, 'relical-archive.service', $set, self::NOW, static fn (): bool => true);
        self::assertTrue($out['mailed']);
        self::assertStringContainsString('symbolic link', $out['problems'][0]);
        self::assertSame('keep', file_get_contents($target));
        self::assertTrue(is_link($path));
    }

    public function testTheAdministratorAddressComesFromApiRpc(): void
    {
        $ok = new SimpleXMLElement('<packet><server><get><result><status>ok</status><admin><admin_cname>Example</admin_cname><admin_email>admin@example.test</admin_email></admin></result></get></server></packet>');
        self::assertSame('admin@example.test', Notify::adminEmail($ok));

        $none = new SimpleXMLElement('<packet><server><get><result><status>error</status></result></get></server></packet>');
        self::assertSame('', Notify::adminEmail($none));
        self::assertSame('', Notify::adminEmail(null));
    }

    public function testOnlyOnePlainAddressIsAccepted(): void
    {
        self::assertSame('a@example.test', Notify::validEmail(' a@example.test '));
        foreach (['', 'nobody', "a@example.test\nBcc: b@example.test", 'a@example.test, b@example.test', '<a@example.test>', 'a b@example.test'] as $bad) {
            self::assertSame('', Notify::validEmail($bad), $bad);
        }
    }
}
