<?php

declare(strict_types=1);

namespace Noiz\Relical\Tests;

use Noiz\Relical\Action;
use Noiz\Relical\Installer;
use Noiz\Relical\PanelSettingsMirror;
use Noiz\Relical\Paths;
use Noiz\Relical\Units;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class InstallerTest extends TestCase
{
    private const BIN = '/ext/plib/bin';
    private const SYSTEMCTL = '/usr/bin/systemctl';
    private const KEYGEN = '/usr/bin/ssh-keygen';

    private const CONFIG_INPUT = [
        'sftp_host' => 'u000000-sub1.your-storagebox.example',
        'sftp_port' => 23,
        'sftp_user' => 'u000000-sub1',
        'sftp_path' => 'relical',
        'retention' => ['daily' => 14, 'weekly' => 8, 'monthly' => 12],
        'backup_time' => '01:00',
        'limit_upload_kib' => 0,
        'destination_records' => [],
        'jobs' => [],
    ];

    /** @return array<string, ?string> a package with matching checksums */
    private static function package(string $relical = 'relical-binary', string $restic = 'restic-binary'): array
    {
        return [
            self::BIN . '/relical' => $relical,
            self::BIN . '/restic' => $restic,
            self::BIN . '/SHA256SUMS' => hash('sha256', $relical) . "  relical\n" . hash('sha256', $restic) . "  restic\n",
        ];
    }

    /** @return array<string, string> */
    private static function units(string $time = '01:00'): array
    {
        return Units::renderAll(Units::loadTemplates(__DIR__ . '/../plib/resources/systemd'), $time);
    }

    /** @return array<string, ?string> a server Relical was installed on, with keys */
    private static function installedServer(): array
    {
        $files = self::package() + [
            Paths::LIB_DIR => null,
            Paths::RELICAL_BIN => 'relical-binary',
            Paths::RESTIC_BIN => 'restic-binary',
            Paths::ETC_DIR => null,
            Paths::KEYS_DIR => null,
            Paths::KEYS_DIR . '/example.test' => 'repository key',
            Paths::SSH_DIR => null,
            Paths::SSH_KEY => 'private key',
            Paths::SSH_KEY . '.pub' => 'public key',
            Paths::KNOWN_HOSTS => 'pinned host key',
            Paths::CONFIG => "{\n    \"version\": 2,\n    \"archive\": {\"hold_days\": 365}\n}\n",
        ];
        $units = self::units();
        foreach (Units::ALL as $name) {
            $files[Units::SYSTEMD_DIR . '/' . $name] = $units[$name];
        }

        return $files;
    }

    /** @return array<string, ?string> installedServer() with the jobs units installed too */
    private static function serverWithTheJobsUnits(): array
    {
        $files = self::installedServer();
        foreach (Units::JOBS as $name) {
            $files[Units::SYSTEMD_DIR . '/' . $name] = self::units()[$name];
        }

        return $files;
    }

    /**
     * @param ?\Closure(): bool $hasJobRecord whether a job record is there
     *                                       (default: none, as on a 0.3.0 server)
     */
    private static function installer(FakeProbe $probe, ?\Closure $hasJobRecord = null): Installer
    {
        return new Installer(self::BIN, $probe, self::SYSTEMCTL, self::KEYGEN, $hasJobRecord ?? static fn (): bool => false);
    }

    private static function withAJob(): \Closure
    {
        return static fn (): bool => true;
    }

    private static function unreadableJobStore(): \Closure
    {
        return static function (): bool {
            throw new RuntimeException('could not list /etc/relical/jobs');
        };
    }

    /**
     * @param list<Action> $plan
     * @return list<string> one line per step: type and path or argv
     */
    private static function summary(array $plan): array
    {
        return array_map(static function (Action $a): string {
            if ($a->type === Action::RUN) {
                return 'run ' . implode(' ', $a->params['argv']);
            }
            if ($a->type === Action::NOTE) {
                return 'note';
            }

            return $a->type . ' ' . $a->path();
        }, $plan);
    }

    public function testFreshInstallPlan(): void
    {
        $plan = self::installer(new FakeProbe(self::package()))->install(false, self::units(), self::CONFIG_INPUT, 'host.example.test');

        self::assertSame([
            'note',
            'ensure_dir /usr/local/lib/relical',
            'install_binary /usr/local/lib/relical/.relical.new',
            'install_binary /usr/local/lib/relical/.restic.new',
            'rename /usr/local/lib/relical/relical',
            'rename /usr/local/lib/relical/restic',
            'ensure_dir /etc/relical',
            'ensure_dir /etc/relical/keys',
            'ensure_dir /etc/relical/ssh',
            'ensure_dir /var/lib/relical',
            'ensure_dir /etc/relical/keys/archive',
            'ensure_dir /etc/relical/subscriptions',
            'ensure_dir /etc/relical/domains',
            'ensure_dir /var/lib/relical/archive',
            'ensure_dir /var/lib/relical/archive/exempt',
            'ensure_dir /var/lib/relical/locks',
            'ensure_dir /var/lib/relical/panel',
            'remove_file /etc/relical/ssh/.id_ed25519.new',
            'remove_file /etc/relical/ssh/.id_ed25519.new.pub',
            "run /usr/bin/ssh-keygen -q -t ed25519 -N  -C relical@host.example.test -f /etc/relical/ssh/.id_ed25519.new",
            'rename /etc/relical/ssh/id_ed25519.pub',
            'rename /etc/relical/ssh/id_ed25519',
            'write_config /etc/relical/config.json',
            'write_file /etc/systemd/system/relical-backup.service',
            'write_file /etc/systemd/system/relical-backup.timer',
            'write_file /etc/systemd/system/relical-check.service',
            'write_file /etc/systemd/system/relical-check.timer',
            'write_file /etc/systemd/system/relical-archive.service',
            'write_file /etc/systemd/system/relical-archive.timer',
            'write_file /etc/systemd/system/relical-escrow.service',
            'write_file /etc/systemd/system/relical-escrow.timer',
            'write_file /etc/systemd/system/relical-notify@.service',
            'run /usr/bin/systemctl daemon-reload',
            'run /usr/bin/systemctl enable --now relical-backup.timer relical-check.timer relical-archive.timer relical-escrow.timer',
        ], self::summary($plan));
        self::assertSame("run /usr/bin/ssh-keygen -q -t ed25519 -N '' -C relical@host.example.test -f /etc/relical/ssh/.id_ed25519.new", $plan[19]->description);

        $keygen = $plan[19]->params['argv'];
        self::assertSame(['/usr/bin/ssh-keygen', '-q', '-t', 'ed25519', '-N', '', '-C', 'relical@host.example.test', '-f', '/etc/relical/ssh/.id_ed25519.new'], $keygen);
        self::assertSame('/usr/local/lib/relical/.relical.new', $plan[4]->params['from']);
        self::assertSame('/etc/relical/ssh/.id_ed25519.new', $plan[21]->params['from']);

        foreach ($plan as $action) {
            if ($action->type === Action::ENSURE_DIR) {
                self::assertSame($action->path() === Paths::LIB_DIR ? 0755 : 0700, $action->params['mode'], (string) $action->path());
            }
            if ($action->type === Action::INSTALL_BINARY) {
                self::assertSame(0755, $action->params['mode']);
                self::assertSame(self::BIN . '/' . substr(basename((string) $action->path()), 1, -4), $action->params['from']);
            }
            if ($action->type === Action::WRITE_FILE) {
                self::assertSame(0644, $action->params['mode']);
            }
        }
    }

    public function testUpgradeOfAnUpToDateServerOnlyReloadsAndEnables(): void
    {
        $plan = self::installer(new FakeProbe(self::installedServer()))->install(true, self::units(), self::CONFIG_INPUT, 'host.example.test');

        self::assertSame([
            'note',
            'ensure_dir /usr/local/lib/relical',
            'note',
            'note',
            'ensure_dir /etc/relical',
            'ensure_dir /etc/relical/keys',
            'ensure_dir /etc/relical/ssh',
            'ensure_dir /var/lib/relical',
            'ensure_dir /etc/relical/keys/archive',
            'ensure_dir /etc/relical/subscriptions',
            'ensure_dir /etc/relical/domains',
            'ensure_dir /var/lib/relical/archive',
            'ensure_dir /var/lib/relical/archive/exempt',
            'ensure_dir /var/lib/relical/locks',
            'ensure_dir /var/lib/relical/panel',
            'note',
            'write_config /etc/relical/config.json',
            'note', 'note', 'note', 'note', 'note', 'note', 'note', 'note', 'note',
            'run /usr/bin/systemctl daemon-reload',
            'run /usr/bin/systemctl enable --now relical-backup.timer relical-check.timer relical-archive.timer relical-escrow.timer',
        ], self::summary($plan));
    }

    public function testInstallingTheSameUnitsAgainOnlyReloadsAndEnables(): void
    {
        // What a settings save without a new backup time does (Task 8 review, finding 4).
        $plan = self::installer(new FakeProbe(self::installedServer()))->unitActions(self::units());

        self::assertSame([
            'note', 'note', 'note', 'note', 'note', 'note', 'note', 'note', 'note',
            'run /usr/bin/systemctl daemon-reload',
            'run /usr/bin/systemctl enable --now relical-backup.timer relical-check.timer relical-archive.timer relical-escrow.timer',
        ], self::summary($plan));
    }

    public function testUpgradeReplacesChangedBinariesAndRestartsAChangedTimer(): void
    {
        $server = array_merge(self::installedServer(), self::package('relical-v2', 'restic-binary'));
        $plan = self::installer(new FakeProbe($server))->install(true, self::units('04:30'), self::CONFIG_INPUT, 'host.example.test');
        $summary = self::summary($plan);

        self::assertContains('install_binary /usr/local/lib/relical/.relical.new', $summary);
        self::assertContains('rename /usr/local/lib/relical/relical', $summary);
        self::assertNotContains('install_binary /usr/local/lib/relical/.restic.new', $summary);
        self::assertNotContains('rename /usr/local/lib/relical/restic', $summary);
        self::assertContains('write_file /etc/systemd/system/relical-backup.timer', $summary);
        self::assertContains('write_file /etc/systemd/system/relical-check.timer', $summary);
        self::assertNotContains('write_file /etc/systemd/system/relical-backup.service', $summary);
        self::assertSame('run /usr/bin/systemctl restart relical-backup.timer relical-check.timer', end($summary));
    }

    public function testUpgradeNeverTouchesKeysKnownHostsOrAnExistingSshKey(): void
    {
        $plan = self::installer(new FakeProbe(self::installedServer()))->install(true, self::units('05:00'), self::CONFIG_INPUT, 'host.example.test');

        foreach ($plan as $action) {
            $path = $action->path();
            if ($path !== null && !($action->type === Action::ENSURE_DIR && $path === Paths::ARCHIVE_KEYS_DIR)) {
                self::assertStringStartsNotWith(Paths::KEYS_DIR . '/', $path);
                self::assertStringStartsNotWith(Paths::SSH_DIR . '/', $path);
            }
            if ($action->type === Action::RUN) {
                self::assertNotSame(self::KEYGEN, $action->params['argv'][0], 'no new SSH key over an existing one');
                foreach ($action->params['argv'] as $arg) {
                    self::assertStringStartsNotWith(Paths::SSH_DIR . '/', $arg);
                    self::assertStringStartsNotWith(Paths::KEYS_DIR . '/', $arg);
                }
            }
        }
    }

    public function testFreshInstallWithoutADestinationWritesOnlyTheMysqlOptionFile(): void
    {
        $input = ['sftp_host' => ''] + self::CONFIG_INPUT;
        $plan = self::installer(new FakeProbe(self::package()))->install(false, self::units(), $input, 'host.example.test');

        $config = array_values(array_filter($plan, static fn (Action $a): bool => $a->type === Action::WRITE_CONFIG));
        self::assertCount(1, $config);
        self::assertFalse($config[0]->params['with_destination']);
    }

    /**
     * A destination record (or a job with it) gives a configuration
     * without 0.3.0 settings: the install writes config.json, from the
     * same input the screens use.
     */
    public function testTheInstallerWritesTheConfigurationWhenARecordExists(): void
    {
        $settings = (new \Noiz\Relical\Settings(static fn (string $name, ?string $default): ?string => $default))->configInput();
        $input = \Noiz\Relical\ConfigWriter::input($settings, [ConfigWriterTest::destinationRecord()], [ConfigWriterTest::jobRecord()]);
        $plan = self::installer(new FakeProbe(self::package()))->install(false, self::units(), $input, 'host.example.test');

        $config = array_values(array_filter($plan, static fn (Action $a): bool => $a->type === Action::WRITE_CONFIG));
        self::assertCount(1, $config);
        self::assertTrue($config[0]->params['with_destination']);
        self::assertSame($input, $config[0]->params['input']);
        self::assertSame(
            (string) file_get_contents(__DIR__ . '/fixtures/contract/config-jobs.json'),
            \Noiz\Relical\ConfigWriter::toJson(\Noiz\Relical\ConfigWriter::render($config[0]->params['input'], 'host.example.test'))
        );

        $destinationOnly = \Noiz\Relical\ConfigWriter::input($settings, [ConfigWriterTest::destinationRecord()], []);
        $plan = self::installer(new FakeProbe(self::package()))->install(false, self::units(), $destinationOnly, 'host.example.test');
        self::assertTrue(array_values(array_filter($plan, static fn (Action $a): bool => $a->type === Action::WRITE_CONFIG))[0]->params['with_destination']);
    }

    public function testARecordTheConfigurationRefusesStopsTheInstallBeforeAnythingChanges(): void
    {
        $settings = (new \Noiz\Relical\Settings(static fn (string $name, ?string $default): ?string => $default))->configInput();
        $input = \Noiz\Relical\ConfigWriter::input($settings, [ConfigWriterTest::destinationRecord()], [ConfigWriterTest::jobRecord('d2')]);

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('job j1 writes to destination d2, which is not there');
        self::installer(new FakeProbe(self::package()))->install(false, self::units(), $input, 'host.example.test');
    }

    public function testBothBinariesAreStagedBeforeEitherIsRenamedIntoPlace(): void
    {
        $plan = self::installer(new FakeProbe(self::package()))->install(false, self::units(), self::CONFIG_INPUT, 'host.example.test');
        $summary = self::summary($plan);

        $lastStage = max(array_keys(array_filter($summary, static fn (string $s): bool => str_starts_with($s, 'install_binary '))));
        $firstRename = min(array_keys(array_filter($summary, static fn (string $s): bool => str_starts_with($s, 'rename /usr/local/lib/'))));
        self::assertLessThan($firstRename, $lastStage);
        self::assertSame(Paths::LIB_DIR . '/.restic.new', Installer::stagedPath(Paths::RESTIC_BIN));
    }

    public function testInvalidSettingsStopTheInstallBeforeAnythingChanges(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Storage Box port');
        self::installer(new FakeProbe(self::package()))->install(false, self::units(), ['sftp_port' => 0] + self::CONFIG_INPUT, 'host.example.test');
    }

    /** @return iterable<string, array{array<string, ?string>, string}> */
    public static function badPackages(): iterable
    {
        $package = self::package();

        yield 'relical differs' => [[self::BIN . '/relical' => 'tampered'] + $package, 'does not match'];
        yield 'restic differs' => [[self::BIN . '/restic' => 'tampered'] + $package, 'does not match'];
        $missing = $package;
        unset($missing[self::BIN . '/restic']);
        yield 'restic missing' => [$missing, 'restic is missing'];
        $noSums = $package;
        unset($noSums[self::BIN . '/SHA256SUMS']);
        yield 'SHA256SUMS missing' => [$noSums, 'SHA256SUMS is missing'];
        yield 'no line for restic' => [[self::BIN . '/SHA256SUMS' => hash('sha256', 'relical-binary') . "  relical\n"] + $package, 'no checksum for restic'];
        yield 'malformed line' => [[self::BIN . '/SHA256SUMS' => "not a checksum\n"] + $package, 'line 1'];
        yield 'listed twice' => [[self::BIN . '/SHA256SUMS' => $package[self::BIN . '/SHA256SUMS'] . hash('sha256', 'x') . "  restic\n"] + $package, 'twice'];
    }

    /**
     * @dataProvider badPackages
     * @param array<string, ?string> $files
     */
    public function testRefusesAPackageWhoseBinariesDoNotMatch(array $files, string $message): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage($message);
        self::installer(new FakeProbe($files))->install(false, self::units(), self::CONFIG_INPUT, 'host.example.test');
    }

    public function testParsesSha256sumOutputIncludingBinaryMode(): void
    {
        $a = str_repeat('a', 64);
        $b = str_repeat('B', 64);

        self::assertSame(['relical' => $a, 'restic' => strtolower($b)], Installer::parseSums("$a  relical\n$b *restic\n\n"));
    }

    public function testKeyCommentUsesOnlySafeHostCharacters(): void
    {
        $input = ['sftp_host' => ''] + self::CONFIG_INPUT;
        $plan = self::installer(new FakeProbe(self::package()))->install(false, self::units(), $input, 'Host Name;x.Example.TEST');
        $keygen = array_values(array_filter($plan, static fn (Action $a): bool => $a->type === Action::RUN && $a->params['argv'][0] === self::KEYGEN));

        self::assertSame('relical@hostnamex.example.test', $keygen[0]->params['argv'][7]);
    }

    /** A server that has only the 0.2.x units: the archive and escrow units arrive, the rest stays. */
    private static function serverWithThe02Units(): array
    {
        $files = self::installedServer();
        foreach ([Units::ARCHIVE_SERVICE, Units::ARCHIVE_TIMER, Units::ESCROW_SERVICE, Units::ESCROW_TIMER] as $name) {
            unset($files[Units::SYSTEMD_DIR . '/' . $name]);
        }

        return $files;
    }

    public function testTheArchiveAndEscrowUnitsArriveOnAServerThatHasOnlyTheOldOnes(): void
    {
        $plan = self::installer(new FakeProbe(self::serverWithThe02Units()))->unitActions(self::units());

        self::assertSame([
            'note', 'note', 'note', 'note',
            'write_file /etc/systemd/system/relical-archive.service',
            'write_file /etc/systemd/system/relical-archive.timer',
            'write_file /etc/systemd/system/relical-escrow.service',
            'write_file /etc/systemd/system/relical-escrow.timer',
            'note',
            'run /usr/bin/systemctl daemon-reload',
            'run /usr/bin/systemctl enable --now relical-backup.timer relical-check.timer relical-archive.timer relical-escrow.timer',
        ], self::summary($plan), 'a new timer is enabled, not restarted');
    }

    public function testUninstallOfAServerWithOnlyTheOldUnitsTouchesNoOther(): void
    {
        $summary = self::summary(self::installer(new FakeProbe(self::serverWithThe02Units()))->uninstall());

        self::assertSame('run /usr/bin/systemctl disable --now relical-backup.timer relical-check.timer', $summary[0]);
        self::assertSame('run /usr/bin/systemctl stop relical-backup.service relical-check.service', $summary[1]);
        self::assertNotContains('remove_file /etc/systemd/system/relical-archive.service', $summary);
    }

    public function testUninstallRemovesUnitsAndBinariesAndKeepsEtcAndState(): void
    {
        $plan = self::installer(new FakeProbe(self::installedServer()))->uninstall();

        self::assertSame([
            'run /usr/bin/systemctl disable --now relical-backup.timer relical-check.timer relical-archive.timer relical-escrow.timer',
            'run /usr/bin/systemctl stop relical-backup.service relical-check.service relical-archive.service relical-escrow.service',
            'remove_file /etc/systemd/system/relical-backup.service',
            'remove_file /etc/systemd/system/relical-backup.timer',
            'remove_file /etc/systemd/system/relical-check.service',
            'remove_file /etc/systemd/system/relical-check.timer',
            'remove_file /etc/systemd/system/relical-archive.service',
            'remove_file /etc/systemd/system/relical-archive.timer',
            'remove_file /etc/systemd/system/relical-escrow.service',
            'remove_file /etc/systemd/system/relical-escrow.timer',
            'remove_file /etc/systemd/system/relical-notify@.service',
            'run /usr/bin/systemctl daemon-reload',
            'remove_file /usr/local/lib/relical/relical',
            'remove_file /usr/local/lib/relical/restic',
            'remove_dir /usr/local/lib/relical',
            'note',
        ], self::summary($plan));

        foreach ($plan as $action) {
            self::assertTrue($action->optional || $action->type === Action::NOTE, 'every uninstall step carries on after a failure');
            $path = (string) $action->path();
            self::assertStringStartsNotWith(Paths::ETC_DIR, $path);
            self::assertStringStartsNotWith(Paths::STATE_DIR, $path);
        }
    }

    public function testUninstallOfAPartialInstallSkipsWhatIsNotThere(): void
    {
        $plan = self::installer(new FakeProbe([Paths::LIB_DIR => null, Paths::RELICAL_BIN => 'x']))->uninstall();

        self::assertSame([
            'run /usr/bin/systemctl daemon-reload',
            'remove_file /usr/local/lib/relical/relical',
            'remove_dir /usr/local/lib/relical',
            'note',
        ], self::summary($plan));
    }

    /**
     * A server without a job record (a 0.3.0 server upgraded to this
     * package, a fresh install before its first job) gets no jobs unit,
     * and every unit it does get is the 0.3.0 one, byte for byte: the plan
     * is slice 1's.
     */
    public function testWithoutAJobRecordNoJobsUnitIsWrittenAndThe030UnitsAreUnchanged(): void
    {
        $units = self::units('02:45');
        $plans = [
            'fresh install' => self::installer(new FakeProbe(self::package()))->install(false, $units, self::CONFIG_INPUT, 'host.example.test'),
            'upgrade' => self::installer(new FakeProbe(self::installedServer()))->install(true, $units, self::CONFIG_INPUT, 'host.example.test'),
            'settings save' => self::installer(new FakeProbe(self::installedServer()))->unitActions($units),
        ];
        $templates = Units::loadTemplates(__DIR__ . '/../plib/resources/systemd');
        foreach ($plans as $what => $plan) {
            $written = [];
            foreach ($plan as $action) {
                foreach ([(string) $action->path(), ...($action->type === Action::RUN ? $action->params['argv'] : [])] as $word) {
                    self::assertStringNotContainsString('relical-jobs', $word, $what);
                }
                if ($action->type === Action::WRITE_FILE && str_starts_with((string) $action->path(), Units::SYSTEMD_DIR . '/')) {
                    $written[basename((string) $action->path())] = $action->params['content'];
                }
            }
            foreach ($written as $name => $content) {
                self::assertContains($name, Units::ALL, $what);
                self::assertSame(Units::render($templates[$name], '02:45'), $content, $what . ': ' . $name);
            }
        }
        self::assertCount(count(Units::ALL), array_filter(self::summary($plans['fresh install']), static fn (string $l): bool => str_starts_with($l, 'write_file /etc/systemd/system/')));
        self::assertStringContainsString("OnCalendar=*-*-* 02:45:00\n", self::units('02:45')[Units::BACKUP_TIMER]);
        self::assertSame(
            'run /usr/bin/systemctl enable --now relical-backup.timer relical-check.timer relical-archive.timer relical-escrow.timer',
            self::summary($plans['settings save'])[10]
        );
        self::assertSame('run /usr/bin/systemctl restart relical-backup.timer relical-check.timer', self::summary($plans['settings save'])[11]);
        self::assertCount(12, self::summary($plans['settings save']), 'seven notes, two timers written, a reload, the enable and the restart: nothing more');
    }

    /** With one job record, install and upgrade write, enable and start the jobs timer. */
    public function testWithAJobRecordInstallAndUpgradeInstallTheJobsTimer(): void
    {
        $fresh = self::summary(self::installer(new FakeProbe(self::package()), self::withAJob())->install(false, self::units(), self::CONFIG_INPUT, 'host.example.test'));
        self::assertSame([
            'write_file /etc/systemd/system/relical-notify@.service',
            'write_file /etc/systemd/system/relical-jobs.service',
            'write_file /etc/systemd/system/relical-jobs.timer',
            'run /usr/bin/systemctl daemon-reload',
            'run /usr/bin/systemctl enable --now relical-backup.timer relical-check.timer relical-archive.timer relical-escrow.timer',
            'run /usr/bin/systemctl enable --now relical-jobs.timer',
        ], array_slice($fresh, -6));

        // An upgrade of a slice 1 server, which has a job but no jobs timer.
        $upgrade = self::installer(new FakeProbe(self::installedServer()), self::withAJob())->install(true, self::units(), self::CONFIG_INPUT, 'host.example.test');
        self::assertSame([
            'note', 'note', 'note', 'note', 'note', 'note', 'note', 'note', 'note',
            'write_file /etc/systemd/system/relical-jobs.service',
            'write_file /etc/systemd/system/relical-jobs.timer',
            'run /usr/bin/systemctl daemon-reload',
            'run /usr/bin/systemctl enable --now relical-backup.timer relical-check.timer relical-archive.timer relical-escrow.timer',
            'run /usr/bin/systemctl enable --now relical-jobs.timer',
        ], array_slice(self::summary($upgrade), -14), 'a new jobs timer is enabled, not restarted, and the 0.3.0 timers are untouched');
        foreach ($upgrade as $action) {
            if ($action->type === Action::WRITE_FILE && str_contains((string) $action->path(), 'relical-jobs')) {
                self::assertSame(self::units()[basename((string) $action->path())], $action->params['content']);
                self::assertSame(0644, $action->params['mode']);
                self::assertFalse($action->optional);
            }
        }

        // Up to date: nothing is written, the timer is enabled again.
        self::assertSame([
            'note', 'note', 'note', 'note', 'note', 'note', 'note', 'note', 'note', 'note', 'note',
            'run /usr/bin/systemctl daemon-reload',
            'run /usr/bin/systemctl enable --now relical-backup.timer relical-check.timer relical-archive.timer relical-escrow.timer',
            'run /usr/bin/systemctl enable --now relical-jobs.timer',
        ], self::summary(self::installer(new FakeProbe(self::serverWithTheJobsUnits()), self::withAJob())->unitActions(self::units())));
    }

    /** A changed jobs timer is restarted, with the 0.3.0 timers that changed. */
    public function testAChangedJobsTimerIsRestarted(): void
    {
        $server = self::serverWithTheJobsUnits();
        $server[Units::SYSTEMD_DIR . '/' . Units::JOBS_TIMER] = "[Timer]\nOnCalendar=hourly\n";
        $summary = self::summary(self::installer(new FakeProbe($server), self::withAJob())->unitActions(self::units('04:30')));

        self::assertContains('write_file /etc/systemd/system/relical-jobs.timer', $summary);
        self::assertNotContains('write_file /etc/systemd/system/relical-jobs.service', $summary);
        self::assertSame('run /usr/bin/systemctl restart relical-backup.timer relical-check.timer relical-jobs.timer', end($summary));
    }

    /** A job store that cannot be read counts as a job: the timer is installed, never removed on doubt. */
    public function testAnUnreadableJobStoreCountsAsAJob(): void
    {
        $fresh = self::summary(self::installer(new FakeProbe(self::package()), self::unreadableJobStore())->install(false, self::units(), self::CONFIG_INPUT, 'host.example.test'));
        self::assertContains('write_file /etc/systemd/system/relical-jobs.timer', $fresh);
        self::assertSame('run /usr/bin/systemctl enable --now relical-jobs.timer', end($fresh));

        $installed = self::summary(self::installer(new FakeProbe(self::serverWithTheJobsUnits()), self::unreadableJobStore())->unitActions(self::units()));
        self::assertSame('run /usr/bin/systemctl enable --now relical-jobs.timer', end($installed));
        foreach ($installed as $line) {
            self::assertStringNotContainsString('disable', $line);
            self::assertStringStartsNotWith('remove_file', $line);
        }
    }

    /**
     * No job record while the jobs units are installed (only possible by
     * hand in this slice): they are disabled and removed, after the 0.3.0
     * steps, which stay slice 1's.
     */
    public function testWithoutAJobRecordInstalledJobsUnitsAreDisabledAndRemoved(): void
    {
        $settingsSave = self::summary(self::installer(new FakeProbe(self::serverWithTheJobsUnits()))->unitActions(self::units()));
        $removal = [
            'run /usr/bin/systemctl disable --now relical-jobs.timer',
            'remove_file /etc/systemd/system/relical-jobs.service',
            'remove_file /etc/systemd/system/relical-jobs.timer',
            'run /usr/bin/systemctl daemon-reload',
        ];
        self::assertSame(array_merge(self::summary(self::installer(new FakeProbe(self::installedServer()))->unitActions(self::units())), $removal), $settingsSave);

        $upgrade = self::summary(self::installer(new FakeProbe(self::serverWithTheJobsUnits()))->install(true, self::units(), self::CONFIG_INPUT, 'host.example.test'));
        self::assertSame($removal, array_slice($upgrade, -4));

        // Only the service file left: it is removed, and no timer is disabled.
        $server = self::serverWithTheJobsUnits();
        unset($server[Units::SYSTEMD_DIR . '/' . Units::JOBS_TIMER]);
        self::assertSame(
            ['remove_file /etc/systemd/system/relical-jobs.service', 'run /usr/bin/systemctl daemon-reload'],
            array_slice(self::summary(self::installer(new FakeProbe($server))->unitActions(self::units())), -2)
        );
    }

    /** install-timers.php (a 0.3.0 settings save) keeps the jobs timer while a job exists. */
    public function testASettingsSaveKeepsTheJobsTimerWhileAJobExists(): void
    {
        $summary = self::summary(self::installer(new FakeProbe(self::serverWithTheJobsUnits()), self::withAJob())->unitActions(self::units('03:00')));

        self::assertSame('run /usr/bin/systemctl enable --now relical-jobs.timer', $summary[count($summary) - 2]);
        self::assertSame('run /usr/bin/systemctl restart relical-backup.timer relical-check.timer', end($summary));
        foreach ($summary as $line) {
            self::assertStringNotContainsString('disable', $line);
            self::assertStringNotContainsString('remove_file', $line);
            self::assertStringNotContainsString('write_file /etc/systemd/system/relical-jobs', $line);
        }

        $script = (string) file_get_contents(__DIR__ . '/../plib/scripts/install-timers.php');
        self::assertStringContainsString('static fn (): bool => BackupJobStore::fromPlesk()->hasRecords()', $script);
        self::assertStringContainsString('$installer->unitActions($units)', $script);
        self::assertStringContainsString('static fn (): bool => BackupJobStore::fromPlesk()->hasRecords()', (string) file_get_contents(__DIR__ . '/../plib/scripts/post-install.php'));
    }

    /** jobs.php's step after the first add: only the jobs units, the 0.3.0 ones left as they are. */
    public function testJobsUnitActionsWriteAndStartOnlyTheJobsTimer(): void
    {
        self::assertSame([
            'write_file /etc/systemd/system/relical-jobs.service',
            'write_file /etc/systemd/system/relical-jobs.timer',
            'run /usr/bin/systemctl daemon-reload',
            'run /usr/bin/systemctl enable --now relical-jobs.timer',
        ], self::summary(self::installer(new FakeProbe(self::installedServer()), self::withAJob())->jobsUnitActions(self::units('05:00'))));

        self::assertSame(
            ['note', 'note', 'run /usr/bin/systemctl enable --now relical-jobs.timer'],
            self::summary(self::installer(new FakeProbe(self::serverWithTheJobsUnits()), self::withAJob())->jobsUnitActions(self::units()))
        );

        $server = self::serverWithTheJobsUnits();
        $server[Units::SYSTEMD_DIR . '/' . Units::JOBS_SERVICE] = 'an older unit';
        self::assertSame([
            'write_file /etc/systemd/system/relical-jobs.service',
            'note',
            'run /usr/bin/systemctl daemon-reload',
            'run /usr/bin/systemctl enable --now relical-jobs.timer',
        ], self::summary(self::installer(new FakeProbe($server), self::withAJob())->jobsUnitActions(self::units())));
    }

    /** Uninstall removes the jobs units always, whatever the job records say. */
    public function testUninstallRemovesTheJobsUnitsAlways(): void
    {
        foreach ([self::withAJob(), self::unreadableJobStore(), static fn (): bool => false] as $jobs) {
            $summary = self::summary(self::installer(new FakeProbe(self::serverWithTheJobsUnits()), $jobs)->uninstall());
            self::assertSame('run /usr/bin/systemctl disable --now relical-backup.timer relical-check.timer relical-archive.timer relical-escrow.timer relical-jobs.timer', $summary[0]);
            self::assertSame('run /usr/bin/systemctl stop relical-backup.service relical-check.service relical-archive.service relical-escrow.service relical-jobs.service', $summary[1]);
            self::assertContains('remove_file /etc/systemd/system/relical-jobs.service', $summary);
            self::assertContains('remove_file /etc/systemd/system/relical-jobs.timer', $summary);
            self::assertLessThan(array_search('run /usr/bin/systemctl daemon-reload', $summary, true), array_search('remove_file /etc/systemd/system/relical-jobs.timer', $summary, true));
        }
        self::assertStringContainsString('$installer->uninstall()', (string) file_get_contents(__DIR__ . '/../plib/scripts/pre-uninstall.php'));
    }

    public function testFindToolReturnsTheFirstThatExists(): void
    {
        $probe = new FakeProbe(['/bin/systemctl' => 'x']);

        self::assertSame('/bin/systemctl', Installer::findTool($probe, ['/usr/bin/systemctl', '/bin/systemctl']));
        $this->expectException(RuntimeException::class);
        Installer::findTool($probe, ['/usr/bin/ssh-keygen']);
    }

    /** A 0.2.x configuration: the renderer of 0.2.x never wrote `archive`. */
    private const CONFIG_02 = "{\n    \"version\": 2,\n    \"server_id\": \"host.example.test\",\n    \"retention\": {\"daily\": 14, \"weekly\": 8, \"monthly\": 12}\n}\n";

    /** A server as release 0.2.2 left it: its config, its keys and only its units. */
    private static function server02(): array
    {
        $files = self::serverWithThe02Units();
        $files[Paths::CONFIG] = self::CONFIG_02;

        return $files;
    }

    /** @return list<string> the paths every write, copy or rename of the plan touches */
    private static function writtenPaths(array $plan): array
    {
        $out = [];
        foreach ($plan as $action) {
            if (in_array($action->type, [Action::WRITE_FILE, Action::COPY_ONCE, Action::RENAME, Action::INSTALL_BINARY, Action::REMOVE_FILE, Action::WRITE_CONFIG], true)) {
                $out[] = (string) $action->path();
            }
        }

        return $out;
    }

    public function testUpgradeFromA02TreeBacksUpTheConfigOnceKeepsTheKeysAndAddsTheUnits(): void
    {
        $server = array_merge(self::server02(), self::package('relical-0.3.0', 'restic-binary'));
        $plan = self::installer(new FakeProbe($server))->install(true, self::units(), self::CONFIG_INPUT, 'host.example.test');
        $summary = self::summary($plan);

        $backup = array_search('copy_once /etc/relical/config.json.pre-0.3.0', $summary, true);
        self::assertIsInt($backup, 'the 0.2.x configuration is kept for a rollback');
        self::assertSame(Paths::CONFIG, $plan[$backup]->params['from']);
        self::assertSame(0600, $plan[$backup]->params['mode']);
        self::assertLessThan(array_search('write_config /etc/relical/config.json', $summary, true), $backup, 'kept before it is rewritten');
        self::assertLessThan(array_search('rename /usr/local/lib/relical/relical', $summary, true), $backup, 'kept before the new core is live');
        self::assertCount(1, array_filter($summary, static fn (string $s): bool => str_starts_with($s, 'copy_once ')));

        foreach ([Units::ARCHIVE_SERVICE, Units::ARCHIVE_TIMER, Units::ESCROW_SERVICE, Units::ESCROW_TIMER] as $name) {
            self::assertContains('write_file /etc/systemd/system/' . $name, $summary);
        }
        self::assertNotContains('write_file /etc/systemd/system/relical-backup.service', $summary, 'an unchanged unit is left alone');
        self::assertSame('run /usr/bin/systemctl enable --now relical-backup.timer relical-check.timer relical-archive.timer relical-escrow.timer', end($summary));

        foreach (self::writtenPaths($plan) as $path) {
            self::assertStringStartsNotWith(Paths::KEYS_DIR . '/', $path, 'no key is written');
            self::assertStringStartsNotWith(Paths::SSH_DIR . '/', $path, 'no SSH file is written');
        }
        foreach ($plan as $action) {
            if ($action->type === Action::ENSURE_DIR && str_starts_with((string) $action->path(), Paths::KEYS_DIR . '/')) {
                self::assertSame(Paths::ARCHIVE_KEYS_DIR, $action->path(), 'the only directory below keys/ is the empty archive one');
            }
        }
    }

    public function testTheConfigIsBackedUpOnlyOnce(): void
    {
        $server = self::server02() + [Paths::CONFIG_PRE_030 => 'the first backup'];
        $summary = self::summary(self::installer(new FakeProbe($server))->install(true, self::units(), self::CONFIG_INPUT, 'host.example.test'));

        self::assertSame([], array_values(array_filter($summary, static fn (string $s): bool => str_starts_with($s, 'copy_once ') || str_contains($s, 'pre-0.3.0'))));
    }

    /** @return iterable<string, array{?string}> */
    public static function configsNotBackedUp(): iterable
    {
        yield 'no config yet' => [null];
        yield 'written by 0.3.0' => ["{\n    \"version\": 2,\n    \"archive\": {\"hold_days\": 365}\n}\n"];
    }

    /** @dataProvider configsNotBackedUp */
    public function testAConfigOf030OrNoneIsNotBackedUp(?string $config): void
    {
        $server = self::installedServer();
        unset($server[Paths::CONFIG]);
        if ($config !== null) {
            $server[Paths::CONFIG] = $config;
        }
        $summary = self::summary(self::installer(new FakeProbe($server))->install(true, self::units(), self::CONFIG_INPUT, 'host.example.test'));

        self::assertNotContains('copy_once /etc/relical/config.json.pre-0.3.0', $summary);
    }

    public function testAConfigThatIsNotJsonIsBackedUpAsItIs(): void
    {
        $server = ['/etc/relical/config.json' => "not json\n"] + self::installedServer();
        $summary = self::summary(self::installer(new FakeProbe($server))->install(true, self::units(), self::CONFIG_INPUT, 'host.example.test'));

        self::assertContains('copy_once /etc/relical/config.json.pre-0.3.0', $summary, 'only a config that says it is 0.3.0 is left without a backup');
    }

    public function testTheNewDirectoriesAreRootOnly(): void
    {
        $plan = self::installer(new FakeProbe(self::server02()))->install(true, self::units(), self::CONFIG_INPUT, 'host.example.test');
        $dirs = [];
        foreach ($plan as $action) {
            if ($action->type === Action::ENSURE_DIR) {
                $dirs[(string) $action->path()] = $action->params['mode'];
            }
        }

        foreach ([
            '/etc/relical/keys/archive', '/etc/relical/subscriptions', '/etc/relical/domains',
            '/var/lib/relical/archive', '/var/lib/relical/archive/exempt', '/var/lib/relical/locks', '/var/lib/relical/panel',
        ] as $dir) {
            self::assertSame(0700, $dirs[$dir] ?? null, $dir);
        }
        self::assertLessThan(
            array_search('/var/lib/relical/archive/exempt', array_keys($dirs), true),
            array_search('/var/lib/relical/archive', array_keys($dirs), true),
            'the parent first'
        );
    }

    /** @return iterable<string, array{string}> */
    public static function hostsTheCoreRefuses(): iterable
    {
        // Release 0.2.x accepted both; the 0.3.0 core refuses them (contract 4.1).
        yield 'a trailing dot' => ['u000000-sub1.your-storagebox.example.'];
        yield 'a label ending in -' => ['u000000-sub1-.your-storagebox.example'];
    }

    /** @dataProvider hostsTheCoreRefuses */
    public function testASavedHostTheCoreWouldRefuseStopsTheUpgradeBeforeAnyChange(string $host): void
    {
        $server = array_merge(self::server02(), self::package('relical-0.3.0', 'restic-binary'));
        try {
            self::installer(new FakeProbe($server))->install(true, self::units(), ['sftp_host' => $host] + self::CONFIG_INPUT, 'host.example.test');
            self::fail('the upgrade went on with a host the core refuses');
        } catch (\InvalidArgumentException $e) {
            self::assertStringContainsString('Storage Box host', $e->getMessage(), 'the message names the field');
            self::assertStringContainsString('nothing was changed', $e->getMessage());
        }
    }

    public function testAServerHostNameTheCoreWouldRefuseStopsTheUpgradeWithItsOwnMessage(): void
    {
        // The server name comes from the host's own name, not from a setting,
        // so the message must not send the administrator to the settings page.
        $server = array_merge(self::server02(), self::package('relical-0.3.0', 'restic-binary'));
        $probe = new FakeProbe($server);
        try {
            self::installer($probe)->install(true, self::units(), self::CONFIG_INPUT, 'web_01.example.test');
            self::fail('the upgrade went on with a server name the core refuses');
        } catch (\InvalidArgumentException $e) {
            self::assertStringContainsString("this server's host name web_01.example.test cannot be used as the server name", $e->getMessage());
            self::assertStringContainsString('nothing was changed', $e->getMessage());
            self::assertStringNotContainsString('saved settings', $e->getMessage());
            self::assertStringNotContainsString('Extensions > Relical for Plesk', $e->getMessage());
        }
    }

    public function testTheMirrorOfTheSettingsIsWrittenWhenItDiffers(): void
    {
        $values = ['sftp_host' => 'u000000-sub1.your-storagebox.example', 'sftp_user' => 'u000000-sub1'];
        $plan = self::installer(new FakeProbe(self::server02()))->install(true, self::units(), self::CONFIG_INPUT, 'host.example.test', $values);
        $mirror = array_values(array_filter($plan, static fn (Action $a): bool => $a->path() === Paths::PANEL_SETTINGS));

        self::assertCount(1, $mirror);
        self::assertSame(Action::WRITE_FILE, $mirror[0]->type);
        self::assertSame(0600, $mirror[0]->params['mode']);
        self::assertSame($values, PanelSettingsMirror::decode($mirror[0]->params['content']));

        $same = self::server02() + [Paths::PANEL_SETTINGS => PanelSettingsMirror::encode($values)];
        $plan = self::installer(new FakeProbe($same))->install(true, self::units(), self::CONFIG_INPUT, 'host.example.test', $values);
        self::assertNotContains('write_file /etc/relical/panel-settings.json', self::summary($plan), 'an equal mirror is left alone');

        $plan = self::installer(new FakeProbe(self::package()))->install(false, self::units(), self::CONFIG_INPUT, 'host.example.test', []);
        self::assertNotContains('write_file /etc/relical/panel-settings.json', self::summary($plan), 'no settings, no mirror');
    }

    public function testAReinstallRestoresTheSettingsFromTheMirrorFirst(): void
    {
        $values = ['sftp_host' => 'u000000-sub1.your-storagebox.example', 'sftp_user' => 'u000000-sub1', 'backup_time' => '03:15'];
        $server = self::installedServer() + [Paths::PANEL_SETTINGS => PanelSettingsMirror::encode($values)];
        $installer = self::installer(new FakeProbe($server));

        $saved = $installer->savedSettings([]);
        self::assertSame(['values' => $values, 'restore' => true], $saved);

        $plan = $installer->install(false, self::units('03:15'), self::CONFIG_INPUT, 'host.example.test', $saved['values'], $saved['restore']);
        $restores = array_values(array_filter($plan, static fn (Action $a): bool => $a->type === Action::RESTORE_SETTINGS));
        self::assertCount(1, $restores);
        self::assertSame($values, $restores[0]->params['values']);
        $firstChange = array_values(array_filter($plan, static fn (Action $a): bool => $a->type !== Action::NOTE))[0];
        self::assertSame(Action::RESTORE_SETTINGS, $firstChange->type, 'the settings come back before anything else');
        self::assertNotContains('write_file /etc/relical/panel-settings.json', self::summary($plan), 'the mirror it came from stays as it is');
    }

    public function testSettingsThatAreThereAreNeverReplacedFromTheMirror(): void
    {
        $server = self::installedServer() + [Paths::PANEL_SETTINGS => PanelSettingsMirror::encode(['sftp_host' => 'old.example.test'])];
        $stored = ['sftp_host' => 'u000000-sub1.your-storagebox.example'];

        self::assertSame(['values' => $stored, 'restore' => false], self::installer(new FakeProbe($server))->savedSettings($stored));
        self::assertSame(['values' => [], 'restore' => false], self::installer(new FakeProbe(self::installedServer()))->savedSettings([]), 'a fresh install');
    }

    public function testAMirrorThatCannotBeReadStopsAReinstallBeforeAnyChange(): void
    {
        $server = self::installedServer() + [Paths::PANEL_SETTINGS => '{"version": 1, "settings": {"sftp_host": 5}}'];

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage(Paths::PANEL_SETTINGS);
        self::installer(new FakeProbe($server))->savedSettings([]);
    }

    public function testAMirrorThatCannotBeReadIsRewrittenWhenTheSettingsAreThere(): void
    {
        $server = self::installedServer() + [Paths::PANEL_SETTINGS => 'not json'];
        $stored = ['sftp_host' => 'u000000-sub1.your-storagebox.example'];
        $installer = self::installer(new FakeProbe($server));

        self::assertSame(['values' => $stored, 'restore' => false], $installer->savedSettings($stored));
        self::assertContains('write_file /etc/relical/panel-settings.json', self::summary($installer->install(true, self::units(), self::CONFIG_INPUT, 'host.example.test', $stored)));
    }

    public function testUninstallOfA030ServerKeepsEtcStateAndTheRollbackFiles(): void
    {
        $server = self::installedServer() + [
            Paths::CONFIG_PRE_030 => self::CONFIG_02,
            Paths::PANEL_SETTINGS => PanelSettingsMirror::encode(['sftp_host' => 'u000000-sub1.your-storagebox.example']),
            Paths::ARCHIVE_KEYS_DIR => null,
            Paths::DOMAIN_SETTINGS_DIR => null,
            Paths::EXEMPT_DIR => null,
        ];
        $plan = self::installer(new FakeProbe($server))->uninstall();

        foreach (Units::ALL as $name) {
            self::assertContains('remove_file /etc/systemd/system/' . $name, self::summary($plan));
        }
        foreach ($plan as $action) {
            self::assertStringStartsNotWith(Paths::ETC_DIR, (string) $action->path());
            self::assertStringStartsNotWith(Paths::STATE_DIR, (string) $action->path());
            if ($action->type === Action::RUN) {
                foreach ($action->params['argv'] as $arg) {
                    self::assertStringStartsNotWith(Paths::ETC_DIR, $arg);
                    self::assertStringStartsNotWith(Paths::STATE_DIR, $arg);
                }
            }
        }
    }

    /**
     * Every place the version under construction is written says 0.4.0;
     * run.sh stays the 0.3.0 regression and keeps 0.3.0 as its default.
     */
    public function testEveryVersionStringIs040(): void
    {
        $root = dirname(__DIR__, 3);
        $want = '0.4.0';
        $regression = '0.3.0';

        self::assertSame(1, preg_match('#<version>([^<]*)</version>\s*<release>([^<]*)</release>#', (string) file_get_contents($root . '/panels/plesk/meta.xml'), $m));
        self::assertSame([$want, '3'], [$m[1], $m[2]], 'meta.xml');
        self::assertSame(1, preg_match('/^VERSION \?= (\S+)$/m', (string) file_get_contents($root . '/Makefile'), $m));
        self::assertSame($want, $m[1], 'Makefile');
        self::assertSame(1, preg_match('/^var version = "([^"]+)"$/m', (string) file_get_contents($root . '/core/cmd/relical/main.go'), $m));
        self::assertSame($want . '-dev', $m[1], 'core/cmd/relical/main.go');
        self::assertStringContainsString("\n## " . $want . " (unreleased)\n", (string) file_get_contents($root . '/CHANGELOG.md'), 'CHANGELOG.md');

        $runSh = (string) file_get_contents($root . '/panels/plesk/tests/docker/run.sh');
        self::assertStringContainsString('ZIP=${ZIP:-$ROOT/dist/relical-' . $regression . '.zip}', $runSh);
        self::assertStringContainsString('(default dist/relical-' . $regression . '.zip)', $runSh);
        self::assertStringContainsString('post-install.php upgrade ' . $regression . "'", $runSh);
        // Step 9 checks the stamps of the package under test, read from its
        // own meta.xml, so run.sh passes against 0.3.0 and every slice package.
        self::assertStringContainsString('PKG_META=$(unzip -p "$ZIP" meta.xml)', $runSh);
        self::assertStringContainsString('.extension_version == "\'"$PKG_VERSION-$PKG_RELEASE"\'"', $runSh);
        self::assertStringContainsString('grep -qF "\"version\": \"$PKG_VERSION\""', $runSh);
        self::assertDoesNotMatchRegularExpression('/startswith\("[0-9]+\.[0-9]+\.[0-9]+-"\)/', $runSh, 'run.sh hard-codes the extension version step 9 expects');
        self::assertDoesNotMatchRegularExpression('/"version": "[0-9]+\.[0-9]+\.[0-9]+".*the core was not replaced/', $runSh, 'run.sh hard-codes the core version step 9 expects');
        // Step 14 compares the info envelope with its 0.3.0 fixture after
        // putting the package's own stamp in, never with the fixture as is.
        self::assertStringNotContainsString('diff "$X/relical-info-response.xml"', $runSh, 'step 14 compares the info envelope with 0.3.0-1');
        self::assertStringContainsString('\&quot;$PKG_VERSION-$PKG_RELEASE\&quot;/" "$X/relical-info-response.xml"', $runSh);
        self::assertStringContainsString('build/build-panel.sh plesk ' . $want . '   ->  dist/relical-' . $want . '.zip', (string) file_get_contents($root . '/build/build-panel.sh'));
        $readme = (string) file_get_contents($root . '/panels/plesk/README.md');
        self::assertStringContainsString('build/build-panel.sh plesk ' . $want, $readme);
        self::assertStringContainsString('`dist/relical-' . $want . '.zip`', $readme);

        foreach (['/panels/plesk/meta.xml', '/Makefile', '/core/cmd/relical/main.go', '/build/build-panel.sh'] as $file) {
            self::assertDoesNotMatchRegularExpression('/0\.2\.[0-9]/', (string) file_get_contents($root . $file), $file . ' keeps an old version');
        }
    }

    /** post-install.php installs with the settings savedSettings() chose and can put them back. */
    public function testPostInstallUsesTheSavedSettingsAndCanRestoreThem(): void
    {
        $script = (string) file_get_contents(__DIR__ . '/../plib/scripts/post-install.php');

        self::assertStringContainsString('$installer->savedSettings(PanelSettingsMirror::stored(', $script);
        self::assertStringContainsString("ConfigFiles::input(\$settings), (string) gethostname(), \$values, \$saved['restore'])", $script);
        self::assertStringContainsString('pm_Settings::set($key, $value);', $script);
        self::assertStringNotContainsString('Settings::fromPlesk()', $script, 'the configuration comes from the values the plan mirrors or restores');
    }
}
