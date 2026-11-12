<?php

declare(strict_types=1);

namespace Noiz\Relical\Tests;

use InvalidArgumentException;
use Noiz\Relical\Units;
use PHPUnit\Framework\TestCase;

final class UnitsTest extends TestCase
{
    private const TEMPLATES = __DIR__ . '/../plib/resources/systemd';

    /** @return array<string, string> */
    private static function rendered(string $time = '01:00'): array
    {
        return Units::renderAll(Units::loadTemplates(self::TEMPLATES), $time);
    }

    public function testRendersAllUnitsWithNoPlaceholderLeft(): void
    {
        $units = self::rendered('03:15');

        self::assertSame(array_merge(Units::ALL, Units::JOBS), array_keys($units));
        foreach ($units as $name => $unit) {
            self::assertDoesNotMatchRegularExpression('/\{[a-z_]+\}/', $unit, $name);
        }
        self::assertStringContainsString("OnCalendar=*-*-* 03:15:00\n", $units[Units::BACKUP_TIMER]);
        self::assertStringContainsString("OnCalendar=Sun *-*-* 15:15:00\n", $units[Units::CHECK_TIMER]);
    }

    public function testTimersAreRandomisedAndPersistent(): void
    {
        $delays = [Units::BACKUP_TIMER => '30min', Units::CHECK_TIMER => '30min', Units::ARCHIVE_TIMER => '5min', Units::ESCROW_TIMER => '15min'];
        self::assertSame(Units::TIMERS, array_keys($delays));
        foreach (Units::TIMERS as $name) {
            $unit = self::rendered()[$name];
            self::assertStringContainsString("\nRandomizedDelaySec={$delays[$name]}\n", $unit, $name);
            self::assertStringContainsString("Persistent=true\n", $unit, $name);
            self::assertStringContainsString("WantedBy=timers.target\n", $unit, $name);
        }
    }

    public function testServicesRunTheInstalledBinaryByAbsolutePath(): void
    {
        $units = self::rendered();
        $backup = $units[Units::BACKUP_SERVICE];
        $check = $units[Units::CHECK_SERVICE];

        self::assertStringContainsString("ExecStart=/usr/local/lib/relical/relical -config /etc/relical/config.json backup --all\n", $backup);
        self::assertStringContainsString("ExecStart=/usr/local/lib/relical/relical -config /etc/relical/config.json check --all --read-data-subset 5%%\n", $check);
        foreach ($units as $name => $unit) {
            self::assertStringNotContainsString('/usr/local/bin/relical', $unit, $name);
            preg_match_all('/^Exec[A-Za-z]*=(.*)$/m', $unit, $m);
            foreach ($m[1] as $command) {
                self::assertStringStartsWith('/', $command, $name);
            }
        }
        foreach (Units::SERVICES as $name) {
            self::assertStringContainsString("ConditionPathExists=/etc/relical/config.json\n", $units[$name], $name);
        }
    }

    public function testRetentionRunsInsideTheBackupAndStopsAreBounded(): void
    {
        $units = self::rendered();

        self::assertStringNotContainsString('ExecStopPost', $units[Units::BACKUP_SERVICE], 'a stop or reboot must not start a prune');
        self::assertDoesNotMatchRegularExpression('/^Exec.*forget/m', $units[Units::BACKUP_SERVICE]);
        $start = [Units::BACKUP_SERVICE => '20h', Units::CHECK_SERVICE => '20h', Units::ARCHIVE_SERVICE => '21h', Units::ESCROW_SERVICE => '2h'];
        self::assertSame(Units::SERVICES, array_keys($start));
        foreach (Units::SERVICES as $name) {
            self::assertStringNotContainsString('TimeoutStopSec=infinity', $units[$name], $name);
            self::assertStringContainsString("\nTimeoutStopSec=15min\n", $units[$name], $name);
            self::assertStringContainsString("\nTimeoutStartSec={$start[$name]}\n", $units[$name], $name);
            self::assertDoesNotMatchRegularExpression('/^RuntimeMaxSec=/m', $units[$name], 'no effect on Type=oneshot');
        }
    }

    public function testEveryServiceReportsItsFailure(): void
    {
        $units = Units::renderAll(Units::loadTemplates(self::TEMPLATES), '01:00', '/usr/local/psa/admin/sbin/modules/relical/relical-root');

        foreach (Units::SERVICES as $name) {
            $unitSection = substr($units[$name], 0, (int) strpos($units[$name], "[Service]\n"));
            self::assertStringContainsString("\nOnFailure=relical-notify@%n.service\n", $unitSection, $name);
        }
        $notify = $units[Units::NOTIFY_SERVICE];
        self::assertStringContainsString("\nType=oneshot\n", $notify);
        self::assertStringContainsString("\nExecStart=/usr/local/psa/admin/sbin/modules/relical/relical-root notify.php %i\n", $notify);
        self::assertDoesNotMatchRegularExpression('/^OnFailure=/m', $notify, 'a failing notice must not notify itself');
        self::assertSame(Units::NOTIFY_SERVICE, 'relical-notify@.service');
    }

    public function testADeliberateStopIsNotAFailure(): void
    {
        $units = self::rendered();

        foreach (Units::SERVICES as $name) {
            $service = substr($units[$name], (int) strpos($units[$name], "[Service]\n"));
            self::assertStringContainsString("\nSuccessExitStatus=4\n", $service, $name . ': exit 4 (interrupted) is a clean stop');
            self::assertDoesNotMatchRegularExpression('/^SuccessExitStatus=.*\b(1|SIGTERM|SIGINT)\b/m', $service, $name . ': a failed run or a kill must stay a failure');
        }
        self::assertDoesNotMatchRegularExpression('/^SuccessExitStatus=/m', $units[Units::NOTIFY_SERVICE]);
    }

    /**
     * Units::ALL is what install writes and uninstall removes, so a
     * template left out of it would stay behind on the server.
     */
    public function testAllIsExactlyTheTemplatesOnDisk(): void
    {
        $onDisk = array_map('basename', glob(self::TEMPLATES . '/*') ?: []);
        $all = Units::ALL;
        sort($onDisk);
        sort($all);

        $withJobs = array_merge(Units::ALL, Units::JOBS);
        sort($withJobs);
        self::assertSame($onDisk, $withJobs, 'the templates are the 0.3.0 units and the jobs units');
        self::assertSame(count(Units::ALL), count(array_unique(Units::ALL)));
        self::assertSame([], array_intersect(Units::JOBS, Units::ALL), 'every install writes ALL; the jobs units only while a job exists');
        // Every service and timer is in ALL (so uninstall stops and removes it), and nothing else is.
        $parts = array_merge(Units::SERVICES, Units::TIMERS, [Units::NOTIFY_SERVICE]);
        sort($parts);
        self::assertSame($all, $parts);
        foreach (Units::SERVICES as $service) {
            self::assertContains(substr($service, 0, -strlen('.service')) . '.timer', Units::TIMERS, $service . ' has a timer');
        }
    }

    public function testTheArchiveRunIsHourlyAndBoundedLikeThePlanSays(): void
    {
        $units = self::rendered();
        $service = $units[Units::ARCHIVE_SERVICE];
        $timer = $units[Units::ARCHIVE_TIMER];

        self::assertStringContainsString("\nType=oneshot\n", $service);
        self::assertStringContainsString("\nExecStart=/usr/local/lib/relical/relical -config /etc/relical/config.json archive --due\n", $service);
        self::assertStringContainsString("\nOnCalendar=*-*-* *:05:00\n", $timer);
        self::assertStringContainsString("\nPersistent=true\n", $timer);
        self::assertStringContainsString("\nWantedBy=timers.target\n", $timer);

        $escrow = $units[Units::ESCROW_SERVICE];
        self::assertStringContainsString("\nType=oneshot\n", $escrow);
        self::assertStringContainsString("\nExecStart=/usr/local/lib/relical/relical -config /etc/relical/config.json escrow\n", $escrow);
        self::assertStringContainsString("\nOnCalendar=*-*-* 05:30:00\n", $units[Units::ESCROW_TIMER]);
        self::assertStringContainsString("\nWantedBy=timers.target\n", $units[Units::ESCROW_TIMER]);
    }

    /**
     * The archive and escrow units have no placeholder, and the core's
     * packaging installs the same units: equal line for line, but for the
     * failure notice, which needs the extension's notify.php.
     */
    public function testTheArchiveAndEscrowUnitsEqualTheCorePackaging(): void
    {
        $units = Units::renderAll(Units::loadTemplates(self::TEMPLATES), '04:30', '/usr/local/psa/admin/sbin/modules/relical/relical-root');
        foreach ([Units::ARCHIVE_SERVICE, Units::ARCHIVE_TIMER, Units::ESCROW_SERVICE, Units::ESCROW_TIMER] as $name) {
            $template = (string) file_get_contents(self::TEMPLATES . '/' . $name);
            self::assertSame($template, $units[$name], $name . ' depends on no setting');
            $withoutNotice = implode("\n", array_filter(
                explode("\n", $template),
                static fn (string $line): bool => !str_starts_with($line, 'OnFailure=') && preg_match('/^# A failed .* mailed to the administrator\.$/D', $line) !== 1
            ));
            $packaging = dirname(__DIR__, 3) . '/packaging/systemd/' . $name;
            self::assertFileExists($packaging);
            self::assertSame($withoutNotice, (string) file_get_contents($packaging), $name);
            if (str_ends_with($name, '.service')) {
                self::assertNotSame($withoutNotice, $template, $name . ' names its failure notice');
            }
        }
    }

    public function testNoUnitSetsATestVariable(): void
    {
        $files = array_merge(glob(self::TEMPLATES . '/*') ?: [], glob(dirname(__DIR__, 3) . '/packaging/systemd/*') ?: []);
        self::assertGreaterThanOrEqual(count(Units::ALL) + 8, count($files));
        foreach ($files as $file) {
            $unit = (string) file_get_contents($file);
            self::assertStringNotContainsString('RELICAL_TEST', $unit, $file);
            self::assertDoesNotMatchRegularExpression('/^\s*(Environment|EnvironmentFile|PassEnvironment|UnsetEnvironment)\s*=/m', $unit, $file);
        }
        foreach (self::rendered() as $name => $unit) {
            self::assertStringNotContainsString('RELICAL_TEST', $unit, $name);
        }
    }

    public function testABackupJobsRunNowUnitIsARelicalServiceWithItsOwnLabel(): void
    {
        self::assertSame('relical-job-j1.service', Units::jobService('j1'));
        self::assertSame('relical-job-j12.service', Units::jobService('j12'));
        self::assertSame('backup job j1', Units::label('relical-job-j1.service'));
        foreach (Units::SERVICES as $service) {
            self::assertTrue(Units::isService($service), $service);
        }
        self::assertTrue(Units::isService('relical-job-j1.service'));
        foreach (['', 'relical-job-.service', 'relical-job-J1.service', 'relical-job-j1.timer', 'relical-job-j1.service.service', 'relical-job-x1.service', 'relical-job-j1; id.service', Units::NOTIFY_SERVICE, Units::BACKUP_TIMER] as $other) {
            self::assertFalse(Units::isService($other), $other);
        }
        foreach (['', '--all', 'J1', '../j1'] as $bad) {
            try {
                Units::jobService($bad);
                self::fail($bad . ' was accepted');
            } catch (InvalidArgumentException $e) {
                self::assertNotSame('', $e->getMessage());
            }
        }
        self::assertNotContains('relical-job-j1.service', Units::ALL, 'a transient unit is never installed or removed as a file');
    }

    public function testEveryServiceHasALabelAndNothingElseDoes(): void
    {
        self::assertSame([...Units::SERVICES, Units::JOBS_SERVICE], array_keys(Units::LABELS));
        self::assertSame('the nightly backup', Units::label(Units::BACKUP_SERVICE));
        self::assertSame('the scheduled backup jobs', Units::label(Units::JOBS_SERVICE));
        self::assertSame('the weekly check', Units::label(Units::CHECK_SERVICE));
        self::assertSame('an email archive run', Units::label(Units::ARCHIVE_SERVICE));
        self::assertSame('the key escrow upload', Units::label(Units::ESCROW_SERVICE));
        self::assertSame(count(Units::LABELS), count(array_unique(Units::LABELS)));
        foreach ([Units::ARCHIVE_TIMER, Units::JOBS_TIMER, Units::NOTIFY_SERVICE, 'sshd.service', ''] as $other) {
            try {
                Units::label($other);
                self::fail($other . ' has a label');
            } catch (InvalidArgumentException $e) {
                self::assertStringContainsString('not a Relical service', $e->getMessage());
            }
        }
    }

    /**
     * The [Service] lines of relical-jobs.service as the contract's "Jobs
     * at once" subsection (task S2-C4) gives them, in their order.
     *
     * @return list<string>
     */
    private static function contractJobsServiceLines(): array
    {
        $contract = (string) file_get_contents(dirname(__DIR__, 3) . '/docs/contract/0.4.0.md');
        $start = strpos($contract, "\n### Jobs at once\n");
        self::assertNotFalse($start, 'the contract has the "Jobs at once" subsection');
        $end = strpos($contract, "\n### ", $start + 1);
        $section = substr($contract, $start, $end === false ? null : $end - $start);
        $unit = strpos($section, '**The jobs unit.**');
        self::assertNotFalse($unit, '"Jobs at once" names the jobs unit');
        self::assertSame(1, preg_match('/```ini\n(.*?)\n```/s', substr($section, $unit), $m), 'the jobs unit\'s lines are an ini block');

        return explode("\n", $m[1]);
    }

    /** @return list<string> the lines of $unit's [Service] section, comments and blank lines left out */
    private static function serviceSection(string $unit): array
    {
        $lines = [];
        $in = false;
        foreach (explode("\n", $unit) as $line) {
            if (preg_match('/^\[[A-Za-z]+\]$/D', $line) === 1) {
                $in = $line === '[Service]';
            }
            if ($in && $line !== '' && !str_starts_with($line, '#')) {
                $lines[] = $line;
            }
        }

        return $lines;
    }

    /**
     * relical-jobs.service runs `backup --due` with exactly the [Service]
     * lines the contract gives, line for line, read from the contract
     * itself: a start timeout would kill a pass whose runs overlap, so the
     * nightly unit's TimeoutStartSec=20h is not copied.
     */
    public function testTheJobsServiceHasExactlyTheContractsServiceLines(): void
    {
        $want = self::contractJobsServiceLines();
        self::assertSame('[Service]', $want[0]);
        self::assertContains('ExecStart=/usr/local/lib/relical/relical -config /etc/relical/config.json backup --due', $want);
        self::assertContains('TimeoutStartSec=infinity', $want);

        $service = self::rendered()[Units::JOBS_SERVICE];
        self::assertSame($want, self::serviceSection($service));
        self::assertStringNotContainsString('TimeoutStartSec=20h', $service);
        self::assertDoesNotMatchRegularExpression('/^RuntimeMaxSec=/m', $service);

        $unitSection = substr($service, 0, (int) strpos($service, "[Service]\n"));
        self::assertStringContainsString("\n[Unit]\n", "\n" . $unitSection);
        self::assertStringContainsString("\nConditionPathExists=/etc/relical/config.json\n", $unitSection);
        self::assertStringContainsString("\nOnFailure=relical-notify@%n.service\n", $unitSection);
        self::assertSame((string) file_get_contents(self::TEMPLATES . '/' . Units::JOBS_SERVICE), $service, 'the jobs units depend on no setting');
    }

    /** relical-jobs.timer elapses every 15 minutes and starts relical-jobs.service. */
    public function testTheJobsTimerElapsesEveryFifteenMinutes(): void
    {
        $timer = self::rendered('04:30')[Units::JOBS_TIMER];

        self::assertSame((string) file_get_contents(self::TEMPLATES . '/' . Units::JOBS_TIMER), $timer, 'no placeholder: the backup time does not move it');
        self::assertStringContainsString("\n[Timer]\nOnCalendar=*:0/15\n", $timer);
        self::assertStringContainsString("\nPersistent=true\n", $timer);
        self::assertStringContainsString("\n[Install]\nWantedBy=timers.target\n", $timer);
        // It starts the unit of its own name, relical-jobs.service.
        self::assertDoesNotMatchRegularExpression('/^Unit=/m', $timer);
        self::assertSame('relical-jobs.timer', Units::JOBS_TIMER);
        self::assertSame('relical-jobs.service', Units::JOBS_SERVICE);
        self::assertSame([Units::JOBS_SERVICE, Units::JOBS_TIMER], Units::JOBS);
        self::assertNotContains(Units::JOBS_TIMER, Units::TIMERS);
        self::assertNotContains(Units::JOBS_SERVICE, Units::SERVICES);
    }

    /**
     * The 0.3.0 units are the templates the 0.3.0 package installed (at
     * 3d96470), byte for byte: the jobs timer changes none of them.
     */
    public function testThe030UnitTemplatesAreUnchanged(): void
    {
        $pinned = [
            'relical-backup.service' => '9cad98ed9f912ad804522a61ab877f87c708d61bdadcb2026cfe70de8c68781f',
            'relical-backup.timer' => '31b980a25f4a6ccecbdbd79a6660c75780869b9dccc4c37b8fa510a447bd0dea',
            'relical-check.service' => '85f996fd43e7b0db0777a83a454d4ce757b7f7c872c317dcbece4ad07beb913f',
            'relical-check.timer' => '5ef711a0124cebb49414d6ffd28d603efda293148cae07ea5537df208d7dd1b1',
            'relical-archive.service' => '5e6bb0eb8d9cbb4f043cfaa68a547135fd62351ac1b3f3cc81a799e2f75b0d9e',
            'relical-archive.timer' => '164752e16accb8192e41cb8312ae5373cedd0bb292f3b9aa579f5a4e44d208a4',
            'relical-escrow.service' => '35db7306ec49104501a129b1e7ac2c4e5953bd682d85b9a6705547cd49c92fcf',
            'relical-escrow.timer' => 'a9c9414ce2c3c97de537eab2a386d223f5b4119321601cd4ea580fc1481f4edf',
            'relical-notify@.service' => '5453ba4805f08c0711ddd569b2e83fe0273fcde834e0da90d5073ab836d4ca7c',
        ];
        self::assertSame(Units::ALL, array_keys($pinned));
        foreach ($pinned as $name => $sha256) {
            self::assertSame($sha256, hash_file('sha256', self::TEMPLATES . '/' . $name), $name);
        }
    }

    public function testTheJobsServiceIsAReportedRelicalService(): void
    {
        self::assertTrue(Units::isService(Units::JOBS_SERVICE));
        self::assertFalse(Units::isService(Units::JOBS_TIMER));
        self::assertNull(Units::jobOfService(Units::JOBS_SERVICE), 'not a Run now unit');
    }

    /** @return iterable<array{string}> */
    public static function badRootScripts(): iterable
    {
        foreach (['', 'relical-root', '/opt/psa/../tmp/x', '/opt/psa/x y', "/opt/psa/x\nExecStart=/bin/sh", '/opt/psa/x;id'] as $path) {
            yield [$path];
        }
    }

    /** @dataProvider badRootScripts */
    public function testRefusesARootScriptThatIsNotAPlainAbsolutePath(string $path): void
    {
        $this->expectException(InvalidArgumentException::class);
        Units::renderAll(Units::loadTemplates(self::TEMPLATES), '01:00', $path);
    }

    public function testServicesYieldCpuAndDiskLikeTheCoreUnits(): void
    {
        $units = self::rendered();
        foreach (Units::SERVICES as $name) {
            $service = substr($units[$name], strpos($units[$name], "[Service]\n"));
            self::assertStringContainsString("\nNice=19\n", $service, $name);
            self::assertStringContainsString("\nIOSchedulingClass=idle\n", $service, $name);
            $core = dirname(__DIR__, 3) . '/packaging/systemd/' . $name;
            if (is_file($core)) {
                self::assertStringContainsString("\nNice=19\n", (string) file_get_contents($core), $name);
                self::assertStringContainsString("\nIOSchedulingClass=idle\n", (string) file_get_contents($core), $name);
            }
        }
    }

    /** @return iterable<string, array{string, string}> */
    public static function checkTimes(): iterable
    {
        yield 'night' => ['01:00', '13:00'];
        yield 'midday wraps' => ['12:30', '00:30'];
        yield 'late evening' => ['23:59', '11:59'];
        yield 'midnight' => ['00:00', '12:00'];
    }

    /** @dataProvider checkTimes */
    public function testCheckRunsTwelveHoursAfterTheBackup(string $backup, string $check): void
    {
        self::assertSame($check, Units::checkTime($backup));
    }

    /** @return iterable<array{string}> */
    public static function badTimes(): iterable
    {
        foreach (['', '1:00', '24:00', '12:60', '01:00:00', '01:00 ', "01:00\n", 'ab:cd', '01:00; rm', '-1:00'] as $time) {
            yield [$time];
        }
    }

    /** @dataProvider badTimes */
    public function testRefusesATimeThatIsNotHhMm(string $time): void
    {
        $this->expectException(InvalidArgumentException::class);
        self::rendered($time);
    }

    public function testRefusesAnUnknownPlaceholder(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('{other}');
        Units::render("[Timer]\nOnCalendar={other}\n", '01:00');
    }

    public function testRefusesARelativeExecLine(): void
    {
        $this->expectException(InvalidArgumentException::class);
        Units::render("[Service]\nExecStopPost=relical forget --all\n", '01:00');
    }

    public function testRefusesAnIncompleteSetOfTemplates(): void
    {
        $templates = Units::loadTemplates(self::TEMPLATES);
        unset($templates[Units::CHECK_TIMER]);

        $this->expectException(InvalidArgumentException::class);
        Units::renderAll($templates, '01:00');
    }

    public function testRefusesASetOfTemplatesWithoutTheJobsUnits(): void
    {
        $templates = Units::loadTemplates(self::TEMPLATES);
        unset($templates[Units::JOBS_TIMER]);

        $this->expectException(InvalidArgumentException::class);
        Units::renderAll($templates, '01:00');
    }

    public function testRenderedUnitsPassSystemdAnalyzeWhereAvailable(): void
    {
        $analyze = '/usr/bin/systemd-analyze';
        if (!is_executable($analyze)) {
            self::markTestSkipped('systemd-analyze is not installed');
        }
        // Verify the units as written, with a stand-in binary at a temporary
        // path (verify checks that ExecStart= binaries exist).
        $dir = sys_get_temp_dir() . '/relical-units-' . bin2hex(random_bytes(6));
        mkdir($dir, 0700);
        try {
            $paths = [];
            foreach (self::rendered() as $name => $unit) {
                $unit = str_replace(['/usr/local/lib/relical/relical', Units::DEFAULT_ROOT_SCRIPT], '/bin/true', $unit);
                file_put_contents($dir . '/' . $name, $unit);
                $paths[] = $dir . '/' . $name;
            }
            $process = proc_open([$analyze, 'verify', ...$paths], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
            self::assertIsResource($process);
            $output = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
            $code = proc_close($process);
            // Only problems in our own files count; the host's units are not ours.
            $ours = array_filter(explode("\n", $output), static fn (string $l): bool => str_contains($l, $dir));
            self::assertSame([], array_values($ours), $output);
            self::assertSame(0, $code, $output);
        } finally {
            array_map('unlink', glob($dir . '/*') ?: []);
            rmdir($dir);
        }
    }
}
