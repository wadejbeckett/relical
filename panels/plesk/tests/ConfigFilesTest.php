<?php

declare(strict_types=1);

namespace Noiz\Relical\Tests;

use Noiz\Relical\BackupJobRules;
use Noiz\Relical\BackupJobStore;
use Noiz\Relical\ConfigFiles;
use Noiz\Relical\ConfigWriter;
use Noiz\Relical\DestinationRecord;
use Noiz\Relical\DestinationStore;
use Noiz\Relical\PanelAudit;
use Noiz\Relical\Settings;
use PHPUnit\Framework\TestCase;

final class ConfigFilesTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/relical-cf-' . bin2hex(random_bytes(4));
        mkdir($this->dir, 0700);
    }

    protected function tearDown(): void
    {
        foreach (['destinations', 'jobs'] as $sub) {
            foreach (glob($this->dir . '/' . $sub . '/*') ?: [] as $file) {
                unlink($file);
            }
            if (is_dir($this->dir . '/' . $sub)) {
                rmdir($this->dir . '/' . $sub);
            }
        }
        foreach (glob($this->dir . '/{,.}*', GLOB_BRACE) ?: [] as $file) {
            if (is_file($file) || is_link($file)) {
                unlink($file);
            }
        }
        rmdir($this->dir);
    }

    /** Stores holding the destination and the job of config-jobs.json, as root wrote them. */
    private function records(bool $withJob = true): array
    {
        mkdir($this->dir . '/destinations', 0700);
        mkdir($this->dir . '/jobs', 0700);
        file_put_contents($this->dir . '/destinations/d1.json', DestinationRecord::encode(ConfigWriterTest::destinationRecord()));
        if ($withJob) {
            file_put_contents($this->dir . '/jobs/j1.json', BackupJobRules::encode(ConfigWriterTest::jobRecord()));
        }
        $audit = new PanelAudit($this->dir . '/audit.jsonl');

        return [new DestinationStore($this->dir . '/destinations', $this->dir . '/ssh', $audit), new BackupJobStore($this->dir . '/jobs', $audit, null, BackupJobStore::LOCK_WAIT, null, $this->dir . '/ids.json', $this->dir . '/config.json', $this->dir . '/state')];
    }

    /** @param array<string, string> $values the saved pm_Settings */
    private static function settings(array $values): Settings
    {
        return new Settings(static fn (string $name, ?string $default): ?string => $values[$name] ?? $default);
    }

    public function testTheInputOfAFreshInstallIsItsRecordsAndRendersTheJobsFixture(): void
    {
        [$destinations, $jobs] = $this->records();
        $input = ConfigFiles::input(self::settings([]), $destinations, $jobs);

        self::assertTrue(ConfigWriter::writesConfig($input));
        self::assertSame(
            (string) file_get_contents(__DIR__ . '/fixtures/contract/config-jobs.json'),
            ConfigWriter::toJson(ConfigWriter::render($input, 'host.example.test'))
        );
    }

    /**
     * A save of the 0.3.0 settings page (write-config.php renders
     * ConfigFiles::input()) keeps the destination records and the job.
     */
    public function testASaveOfThe030SettingsKeepsTheJobs(): void
    {
        [$destinations, $jobs] = $this->records();
        $settings = self::settings([
            Settings::SFTP_HOST => 'u000000-sub1.your-storagebox.example', Settings::SFTP_USER => 'u000000-sub1',
            Settings::SFTP_PORT => '23', Settings::BACKUP_TIME => '02:30',
        ]);
        $config = ConfigWriter::render(ConfigFiles::input($settings, $destinations, $jobs), 'host.example.test');

        self::assertSame('storagebox', $config['default_destination']);
        self::assertSame(['storagebox', 'd1'], array_keys($config['destinations']));
        self::assertSame(json_decode((string) file_get_contents(__DIR__ . '/fixtures/contract/config-jobs.json'), true, 32, JSON_THROW_ON_ERROR)['jobs'], $config['jobs']);
        self::assertSame(20480, $config['limit_upload_kib'], 'the saved settings keep their limit');

        $script = (string) file_get_contents(__DIR__ . '/../plib/scripts/write-config.php');
        self::assertStringContainsString('$input = ConfigFiles::input($settings);', $script);
        self::assertStringContainsString('ConfigFiles::write($input, $serverId);', $script);
    }

    /**
     * Keep everything round-trips from add's payload, through the record
     * root wrote, to config.json: rendered as a Keep table, the job's
     * forget would thin what it was meant to keep.
     */
    public function testKeepEverythingReachesTheConfigurationFromAddsPayload(): void
    {
        [$destinations] = $this->records(false);
        $jobs = new BackupJobStore($this->dir . '/jobs', new PanelAudit($this->dir . '/audit.jsonl'), null, 1.0, static fn (): bool => true, $this->dir . '/ids.json', $this->dir . '/config.json', $this->dir . '/state');
        $payload = (string) json_encode(['name' => 'Site archive', 'keep' => ['hourly' => '24', 'daily' => '7', 'weekly' => '0', 'monthly' => '0', 'last' => '0', 'everything' => true]] + BackupJobStoreTest::FORM);
        $jobs->add('admin', BackupJobRules::addPayload($payload), ['d1']);

        $config = ConfigWriter::render(ConfigFiles::input(self::settings([]), $destinations, $jobs), 'host.example.test');
        self::assertSame(['hourly' => 0, 'daily' => 0, 'weekly' => 0, 'monthly' => 0, 'last' => 0, 'everything' => true], $config['jobs'][0]['keep']);
        self::assertSame(BackupJobRules::DEFAULT_RUNS, $config['jobs'][0]['runs']);
        self::assertMatchesRegularExpression('/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\dZ$/D', $config['jobs'][0]['runs_since'], 'the present, in UTC');
    }

    public function testADestinationWithoutAJobStillGivesAConfiguration(): void
    {
        [$destinations, $jobs] = $this->records(false);
        $config = ConfigWriter::render(ConfigFiles::input(self::settings([]), $destinations, $jobs), 'host.example.test');

        self::assertSame('d1', $config['default_destination']);
        self::assertArrayNotHasKey('jobs', $config);
    }

    public function testAJobRecordThatCannotBeReadWritesNoConfiguration(): void
    {
        [$destinations, $jobs] = $this->records();
        file_put_contents($this->dir . '/jobs/j1.json', "{}\n");

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('cannot be read');
        ConfigFiles::input(self::settings([]), $destinations, $jobs);
    }

    /**
     * Every caller of ConfigWriter::render builds its input with the one
     * function (render refuses anything else): the settings check with
     * ConfigWriter::input(), the rest through ConfigFiles::input().
     */
    public function testEveryCallerOfRenderUsesTheOneInput(): void
    {
        $root = __DIR__ . '/../plib';
        $callers = [];
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS));
        foreach ($files as $file) {
            $source = (string) file_get_contents((string) $file);
            if (str_ends_with((string) $file, '.php') && str_contains($source, 'ConfigWriter::render(')) {
                $callers[] = substr((string) $file, strlen($root) + 1);
            }
        }
        sort($callers);
        self::assertSame(['library/Relical/ConfigFiles.php', 'library/Relical/Installer.php', 'library/Relical/Settings.php', 'scripts/write-config.php'], $callers);
        self::assertStringContainsString('ConfigWriter::render(ConfigWriter::input($input, [], []), \'localhost\')', (string) file_get_contents($root . '/library/Relical/Settings.php'));
        self::assertStringContainsString('$installer->install($isUpgrade, $units, ConfigFiles::input($settings),', (string) file_get_contents($root . '/scripts/post-install.php'));
        foreach (['destinations.php', 'jobs.php'] as $script) {
            self::assertStringContainsString("[ConfigFiles::class, 'writeSaved']", (string) file_get_contents($root . '/scripts/' . $script), $script . ' writes the configuration after a save');
        }
        self::assertStringContainsString('$in = $input !== null ? $input() : self::input(Settings::fromPlesk());', (string) file_get_contents($root . '/library/Relical/ConfigFiles.php'));
    }

    /**
     * writeSaved() reads its input and writes config.json holding the
     * configuration lock, so a save that runs at the same time (another
     * record, the 0.3.0 settings page) cannot write over it with records
     * read before this save.
     */
    public function testWriteSavedReadsAndWritesUnderTheConfigurationLock(): void
    {
        $lock = $this->dir . '/config.lock';
        $held = [];
        $probe = static function () use ($lock): bool {
            $h = fopen($lock, 'c');
            $free = flock($h, LOCK_EX | LOCK_NB);
            if ($free) {
                flock($h, LOCK_UN);
            }
            fclose($h);

            return !$free;
        };
        ConfigFiles::writeSaved($lock, static function () use (&$held, $probe): array {
            $held[] = $probe();

            return ['input'];
        }, static function (array $input, string $serverId) use (&$held, $probe): void {
            self::assertSame(['input'], $input);
            $held[] = $probe();
        }, 1.0);

        self::assertSame([true, true], $held, 'the input is read and the file written under the lock');
        self::assertFalse($probe(), 'and the lock is released');
        self::assertSame(0600, fileperms($lock) & 0777);
    }

    public function testWriteSavedWaitsForTheLockAndThenGivesUp(): void
    {
        $lock = $this->dir . '/config.lock';
        $h = fopen($lock, 'c');
        self::assertTrue(flock($h, LOCK_EX));
        $read = false;
        try {
            ConfigFiles::writeSaved($lock, static function () use (&$read): array {
                $read = true;

                return [];
            }, static function (): void {
            }, 0.2);
            self::fail('written while another save held the lock');
        } catch (\Noiz\Relical\SettingsBusy $e) {
            self::assertSame('busy: the configuration is being written by another save; try again in a moment', $e->getMessage());
        } finally {
            flock($h, LOCK_UN);
            fclose($h);
        }
        self::assertFalse($read, 'nothing was read while the lock was held');
    }

    /** write-config.php (the 0.3.0 settings page) takes the same lock around its input and write. */
    public function testWriteConfigTakesTheConfigurationLock(): void
    {
        $script = (string) file_get_contents(__DIR__ . '/../plib/scripts/write-config.php');
        $locked = strpos($script, 'ConfigFiles::locked(static function (): void {');

        self::assertNotFalse($locked);
        self::assertGreaterThan($locked, strpos($script, '$input = ConfigFiles::input($settings);'));
        self::assertGreaterThan(strpos($script, 'ConfigFiles::write($input, $serverId);'), strpos($script, '    });', $locked));
    }

    public function testTheOptionFileFollowsAChangedPassword(): void
    {
        $shadow = $this->dir . '/shadow';
        $cnf = $this->dir . '/mysql.cnf';
        file_put_contents($shadow, "first-pass\n");

        self::assertTrue(ConfigFiles::refreshMysqlOptionFile($shadow, $cnf), 'missing: written');
        self::assertSame(ConfigWriter::mysqlOptionFile('first-pass'), file_get_contents($cnf));
        self::assertSame(0600, fileperms($cnf) & 0777);
        self::assertFalse(ConfigFiles::refreshMysqlOptionFile($shadow, $cnf), 'unchanged: left alone');

        file_put_contents($shadow, "second-pass\n");
        self::assertTrue(ConfigFiles::refreshMysqlOptionFile($shadow, $cnf));
        self::assertSame(ConfigWriter::mysqlOptionFile('second-pass'), file_get_contents($cnf));
    }

    public function testLoosePermissionsArePutBackWhenThePasswordIsRight(): void
    {
        $shadow = $this->dir . '/shadow';
        $cnf = $this->dir . '/mysql.cnf';
        file_put_contents($shadow, "first-pass\n");
        file_put_contents($cnf, ConfigWriter::mysqlOptionFile('first-pass'));
        chmod($cnf, 0644);

        self::assertTrue(ConfigFiles::refreshMysqlOptionFile($shadow, $cnf), 'a world-readable file is rewritten');
        clearstatcache();
        self::assertSame(0600, fileperms($cnf) & 07777);
        self::assertSame(ConfigWriter::mysqlOptionFile('first-pass'), file_get_contents($cnf));
        self::assertSame([], glob($this->dir . '/.*.tmp') ?: [], 'no temporary file is left');
        self::assertFalse(ConfigFiles::refreshMysqlOptionFile($shadow, $cnf), 'then it is left alone');
    }

    public function testAFileOwnedBySomeoneElseIsRewritten(): void
    {
        $shadow = $this->dir . '/shadow';
        $cnf = $this->dir . '/mysql.cnf';
        file_put_contents($shadow, "first-pass\n");
        self::assertTrue(ConfigFiles::refreshMysqlOptionFile($shadow, $cnf));
        $mine = (int) fileowner($cnf);

        self::assertFalse(ConfigFiles::refreshMysqlOptionFile($shadow, $cnf, $mine));
        self::assertTrue(ConfigFiles::refreshMysqlOptionFile($shadow, $cnf, $mine + 1), 'not owned by the expected user: rewritten');
    }

    public function testAnUnreadableShadowOrALinkedTargetIsAnError(): void
    {
        try {
            ConfigFiles::refreshMysqlOptionFile($this->dir . '/none', $this->dir . '/mysql.cnf');
            self::fail('a missing shadow was accepted');
        } catch (\RuntimeException $e) {
            self::assertStringContainsString('could not read', $e->getMessage());
        }
        file_put_contents($this->dir . '/shadow', 'secret-pass');
        symlink($this->dir . '/elsewhere', $this->dir . '/mysql.cnf');
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('symbolic link');
        ConfigFiles::refreshMysqlOptionFile($this->dir . '/shadow', $this->dir . '/mysql.cnf');
    }

    public function testThePasswordIsNeverInAMessage(): void
    {
        file_put_contents($this->dir . '/shadow', 'secret-pass');
        symlink($this->dir . '/elsewhere', $this->dir . '/mysql.cnf');
        try {
            ConfigFiles::refreshMysqlOptionFile($this->dir . '/shadow', $this->dir . '/mysql.cnf');
        } catch (\RuntimeException $e) {
            self::assertStringNotContainsString('secret-pass', $e->getMessage());
        }
    }

    public function testInventoryRefreshesTheOptionFileEveryRun(): void
    {
        $script = (string) file_get_contents(__DIR__ . '/../plib/scripts/inventory.php');

        self::assertStringContainsString('ConfigFiles::refreshMysqlOptionFile()', $script);
    }
}
