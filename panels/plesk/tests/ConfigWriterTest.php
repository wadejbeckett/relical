<?php

declare(strict_types=1);

namespace Noiz\Relical\Tests;

use InvalidArgumentException;
use Noiz\Relical\BackupJobRules;
use Noiz\Relical\ConfigWriter;
use Noiz\Relical\DestinationRecord;
use Noiz\Relical\Paths;
use Noiz\Relical\Settings;
use PHPUnit\Framework\TestCase;

final class ConfigWriterTest extends TestCase
{
    /** @return array<string, mixed> */
    private static function input(array $override = []): array
    {
        return array_merge([
            'sftp_host' => 'u000000-sub1.your-storagebox.example',
            'sftp_port' => 23,
            'sftp_user' => 'u000000-sub1',
            'sftp_path' => 'relical',
            'retention' => ['daily' => 14, 'weekly' => 8, 'monthly' => 12],
            'backup_time' => '02:30',
            'limit_upload_kib' => 20480,
        ], $override);
    }

    private static function render(array $override = []): array
    {
        return ConfigWriter::render(ConfigWriter::input(self::input($override), [], []), 'plesk.example.test');
    }

    public function testRendersTheVersion2Configuration(): void
    {
        $config = self::render();

        self::assertSame(2, $config['version']);
        self::assertSame('plesk.example.test', $config['server_id']);
        self::assertSame('/usr/local/lib/relical/restic', $config['restic_bin']);
        self::assertSame('/var/lib/relical', $config['state_dir']);
        self::assertSame('/etc/relical/keys', $config['keys_dir']);
        self::assertSame('INBOX.', $config['mail_folder_prefix']);
        self::assertSame(['defaults_file' => '/etc/relical/mysql.cnf'], $config['mysql']);
        self::assertSame(
            Paths::inventoryCommand(),
            $config['inventory_command']
        );
        self::assertSame('storagebox', $config['default_destination']);
        self::assertSame(['daily' => 14, 'weekly' => 8, 'monthly' => 12, 'last' => 0], $config['retention']);
        self::assertSame(20480, $config['limit_upload_kib']);
        self::assertTrue($config['low_priority']);
        self::assertArrayNotHasKey('subscriptions', $config, 'the inventory comes from inventory_command only');

        $destination = $config['destinations']['storagebox'];
        self::assertSame('sftp:u000000-sub1@u000000-sub1.your-storagebox.example:relical/{subscription}', $destination['repository']);
        self::assertSame('local', $destination['prune']);
    }

    public function testRepositoryHasSubscriptionPlaceholderOnceAndNoDomain(): void
    {
        $json = ConfigWriter::toJson(self::render(['sftp_path' => '/home/relical/']));

        self::assertSame(1, substr_count($json, '{subscription}'));
        self::assertStringNotContainsString('{domain}"', str_replace('/var/qmail/mailnames/{domain}/{mailbox}', '', $json));
        self::assertStringContainsString('"repository": "sftp:u000000-sub1@u000000-sub1.your-storagebox.example:/home/relical/{subscription}"', $json);
        self::assertStringContainsString('"env": {}', $json, 'env encodes as an object, not a list');
    }

    public function testSftpArgsPinTheHostKey(): void
    {
        self::assertSame(
            '-F /dev/null -p 2222 -i /etc/relical/ssh/id_ed25519 -o IdentitiesOnly=yes -o UserKnownHostsFile=/etc/relical/ssh/known_hosts -o StrictHostKeyChecking=yes'
            . ' -o ConnectTimeout=30 -o ServerAliveInterval=30 -o ServerAliveCountMax=4 -o BatchMode=yes',
            self::render(['sftp_port' => 2222])['destinations']['storagebox']['sftp_args']
        );
    }

    /**
     * The contract's config fixture is a whole rendered 0.3.0 config; the
     * core's contract test loads the same file through config.Load, so
     * what the extension writes is what the core accepts.
     */
    public function testRendersTheContractConfigFixture(): void
    {
        $fixture = json_decode((string) file_get_contents(__DIR__ . '/fixtures/contract/config.json'), true, 32, JSON_THROW_ON_ERROR);
        $config = ConfigWriter::render(ConfigWriter::input(self::input([
            'limit_upload_kib' => 0,
            'retention' => ['daily' => 14, 'weekly' => 8, 'monthly' => 12, 'last' => 0],
            'archive_hold_days' => 365,
            'archive_auto_purge' => false,
            'escrow_recipients' => $fixture['escrow']['recipients'],
        ]), [], []), 'host.example.test');

        self::assertSame($fixture, json_decode(ConfigWriter::toJson($config), true, 32, JSON_THROW_ON_ERROR));
    }

    public function testTheArchiveRepositorySitsBelowTheBackupBase(): void
    {
        $destination = self::render(['sftp_path' => '/home/relical/'])['destinations']['storagebox'];

        self::assertSame('sftp:u000000-sub1@u000000-sub1.your-storagebox.example:/home/relical/{subscription}', $destination['repository']);
        self::assertSame('sftp:u000000-sub1@u000000-sub1.your-storagebox.example:/home/relical/_archive/{archive}', $destination['archive_repository']);
        self::assertSame('provider', $destination['owner']);
    }

    public function testArchiveAndEscrowTakeTheirDefaultsWhenNotGiven(): void
    {
        $config = self::render();

        self::assertSame(['daily' => 14, 'weekly' => 8, 'monthly' => 12, 'last' => 0], $config['retention']);
        self::assertSame('/var/qmail/mailnames/.relical-archive', $config['archive']['stage_dir']);
        self::assertSame(365, $config['archive']['hold_days']);
        self::assertFalse($config['archive']['auto_purge']);
        self::assertSame(['recipients' => [], 'destination' => '', 'keep_daily' => 30, 'keep_monthly' => 12], $config['escrow']);
        self::assertStringContainsString('"recipients": []', ConfigWriter::toJson($config), 'recipients encode as a list');
    }

    public function testRendersTheAdministratorsArchiveAndEscrowSettings(): void
    {
        $recipients = ['age1qyqszqgpqyqszqgpqyqszqgpqyqszqgpqyqszqgpqyqszqgpqyqs3290gq'];
        $config = self::render([
            'retention' => ['daily' => 0, 'weekly' => 0, 'monthly' => 0, 'last' => 40],
            'archive_hold_days' => 3650,
            'archive_auto_purge' => true,
            'escrow_recipients' => $recipients,
        ]);

        self::assertSame(['daily' => 0, 'weekly' => 0, 'monthly' => 0, 'last' => 40], $config['retention']);
        self::assertSame(3650, $config['archive']['hold_days']);
        self::assertTrue($config['archive']['auto_purge']);
        self::assertSame($recipients, $config['escrow']['recipients']);
        self::assertSame(30, self::render(['archive_hold_days' => 30])['archive']['hold_days']);
    }

    public function testConfigurationHoldsNoSecrets(): void
    {
        $json = ConfigWriter::toJson(self::render());

        self::assertStringNotContainsStringIgnoringCase('password', $json);
        self::assertStringNotContainsString('.psa.shadow', $json);
    }

    /** @return iterable<string, array{0: array<string, mixed>}> */
    public static function badInputs(): iterable
    {
        yield 'host with upper case' => [['sftp_host' => 'Box.example.test']];
        yield 'host with a space' => [['sftp_host' => 'box.example.test -oProxyCommand=x']];
        yield 'host starting with a dash' => [['sftp_host' => '-oProxyCommand=x']];
        yield 'empty host' => [['sftp_host' => '']];
        yield 'host with @' => [['sftp_host' => 'a@b.example.test']];
        yield 'user with @' => [['sftp_user' => 'u0@x']];
        yield 'user with upper case' => [['sftp_user' => 'U000000']];
        yield 'user starting with a dash' => [['sftp_user' => '-u']];
        yield 'empty user' => [['sftp_user' => '']];
        yield 'path with ..' => [['sftp_path' => 'relical/../etc']];
        yield 'path that is ..' => [['sftp_path' => '..']];
        yield 'path with a space' => [['sftp_path' => 'my backups']];
        yield 'path with a brace' => [['sftp_path' => 'x/{subscription}']];
        yield 'path with a colon' => [['sftp_path' => 'a:b']];
        yield 'empty path' => [['sftp_path' => '']];
        yield 'port 0' => [['sftp_port' => 0]];
        yield 'port 65536' => [['sftp_port' => 65536]];
        yield 'port as a string' => [['sftp_port' => '23']];
        yield 'port -1 (unparseable setting)' => [['sftp_port' => -1]];
        yield 'retention keeps nothing' => [['retention' => ['daily' => 0, 'weekly' => 0, 'monthly' => 0]]];
        yield 'retention negative' => [['retention' => ['daily' => -1, 'weekly' => 8, 'monthly' => 12]]];
        yield 'retention missing' => [['retention' => null]];
        yield 'backup time 24:00' => [['backup_time' => '24:00']];
        yield 'backup time free text' => [['backup_time' => 'tonight']];
        yield 'upload limit negative' => [['limit_upload_kib' => -1]];
        // The core's sftp host rule (4.1), which 0.2.1 did not mirror.
        yield 'host with a trailing dot' => [['sftp_host' => 'box.example.test.']];
        yield 'host with a label ending in -' => [['sftp_host' => 'box-.example.test']];
        yield 'host with an inner label ending in -' => [['sftp_host' => 'box.example-.test']];
        yield 'host with an underscore' => [['sftp_host' => 'box_1.example.test']];
        // The core's repository path rule (4.1).
        yield 'path with an _archive component' => [['sftp_path' => 'relical/_archive']];
        yield 'path that is _archive' => [['sftp_path' => '_archive']];
        yield 'path with an _escrow component' => [['sftp_path' => '_escrow/x']];
        yield 'path with an empty component' => [['sftp_path' => 'a//b']];
        yield 'path with a . component' => [['sftp_path' => 'a/./b']];
        yield 'path that is .' => [['sftp_path' => '.']];
        yield 'path that is /' => [['sftp_path' => '/']];
        yield 'retention last negative' => [['retention' => ['daily' => 14, 'weekly' => 8, 'monthly' => 12, 'last' => -1]]];
        yield 'retention last too high' => [['retention' => ['daily' => 14, 'weekly' => 8, 'monthly' => 12, 'last' => 10001]]];
        yield 'retention last as a string' => [['retention' => ['daily' => 14, 'weekly' => 8, 'monthly' => 12, 'last' => '5']]];
        yield 'retention keeps nothing with last 0' => [['retention' => ['daily' => 0, 'weekly' => 0, 'monthly' => 0, 'last' => 0]]];
        yield 'hold days below 30' => [['archive_hold_days' => 29]];
        yield 'hold days above 3650' => [['archive_hold_days' => 3651]];
        yield 'hold days as a string' => [['archive_hold_days' => '365']];
        yield 'auto purge as a string' => [['archive_auto_purge' => '1']];
        yield 'escrow recipients not a list' => [['escrow_recipients' => 'age1qyqszqgpqyqszqgpqyqszqgpqyqszqgpqyqszqgpqyqszqgpqyqs3290gq']];
        yield 'escrow recipient with a bad checksum' => [['escrow_recipients' => ['age1qyqszqgpqyqszqgpqyqszqgpqyqszqgpqyqszqgpqyqszqgpqyqs3290gp']]];
        yield 'escrow recipient that is a secret key' => [['escrow_recipients' => ['AGE-SECRET-KEY-1QYQSZQGPQYQSZQGPQYQSZQGPQYQSZQGPQYQSZQGPQYQSZQGPQYQSZQGPQY']]];
        yield 'escrow recipient twice' => [['escrow_recipients' => ['age1qyqszqgpqyqszqgpqyqszqgpqyqszqgpqyqszqgpqyqszqgpqyqs3290gq', 'age1qyqszqgpqyqszqgpqyqszqgpqyqszqgpqyqszqgpqyqszqgpqyqs3290gq']]];
        yield 'eleven escrow recipients' => [['escrow_recipients' => array_fill(0, 11, 'age1qyqszqgpqyqszqgpqyqszqgpqyqszqgpqyqszqgpqyqszqgpqyqs3290gq')]];
    }

    /**
     * @dataProvider badInputs
     * @param array<string, mixed> $override
     */
    public function testRefusesBadValues(array $override): void
    {
        $this->expectException(InvalidArgumentException::class);
        self::render($override);
    }

    public function testPortBoundsAreAccepted(): void
    {
        self::assertStringStartsWith('-F /dev/null -p 1 ', self::render(['sftp_port' => 1])['destinations']['storagebox']['sftp_args']);
        self::assertStringStartsWith('-F /dev/null -p 65535 ', self::render(['sftp_port' => 65535])['destinations']['storagebox']['sftp_args']);
    }

    public function testTheHostRuleIsTheCoresAndKeepsAPlainAddress(): void
    {
        foreach (['a', 'localhost', '192.0.2.10', 'xn--bcher-kva.example.test', 'u000000-sub1.your-storagebox.example'] as $host) {
            self::assertSame($host, ConfigWriter::host($host));
        }
        foreach (['box.example.test.', 'box-.example.test', '-box.example.test', 'box..example.test'] as $host) {
            try {
                ConfigWriter::host($host);
                self::fail($host . ' was accepted');
            } catch (InvalidArgumentException $e) {
                self::assertStringContainsString('host', $e->getMessage());
            }
        }
    }

    public function testRefusesABadServerName(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('server name');
        ConfigWriter::render(ConfigWriter::input(self::input(), [], []), 'bad host name');
    }

    // ----- one input: the 0.3.0 settings with the destination and job records -----

    private const NOW = '2026-11-11T09:00:00Z';

    /** The destination record of the contract fixture config-jobs.json. */
    public static function destinationRecord(string $id = 'd1', string $host = 'backup.example.test'): array
    {
        return DestinationRecord::create(
            $id,
            ['name' => 'Backup host ' . $id, 'host' => $host, 'port' => 22, 'user' => 'backup', 'path' => 'relical'],
            ['time' => self::NOW, 'ok' => true, 'message' => 'Connected.'],
            'admin',
            self::NOW
        );
    }

    /**
     * The job of the contract fixture config-jobs.json: the record slice 1
     * wrote for it (Runs null, no runs_since, no turned_off), as read now.
     */
    public static function jobRecord(string $destination = 'd1'): array
    {
        $record = BackupJobRules::decode((string) file_get_contents(BackupJobStoreTest::SLICE_1_RECORD), 'j1');

        return array_replace($record, ['destination' => $destination]);
    }

    /**
     * S4-E3b: a job record of another choice, and one with Except, renders
     * into config.json beside the fixture's job with its covers and except
     * as the record holds them, and the fixture's job is unchanged.
     */
    public function testAJobOfEveryChoiceRendersItsCoversAndExceptAsTheRecordHoldsThem(): void
    {
        $fixture = json_decode((string) file_get_contents(__DIR__ . '/fixtures/contract/config-jobs.json'), true, 32, JSON_THROW_ON_ERROR);
        foreach (['switched-on', 'plans', 'clients', 'subscriptions', 'except'] as $kind) {
            $file = (string) file_get_contents(__DIR__ . '/fixtures/job-record-' . $kind . '.json');
            $raw = json_decode($file, true, 32, JSON_THROW_ON_ERROR);
            $record = BackupJobRules::decode($file, $raw['id']);
            $config = ConfigWriter::render(ConfigWriter::input(self::unsavedSettings(), [self::destinationRecord()], [self::jobRecord(), $record]), 'host.example.test');

            self::assertSame($fixture['jobs'][0], $config['jobs'][0], $kind);
            self::assertSame([$raw['covers'], $raw['except']], [$config['jobs'][1]['covers'], $config['jobs'][1]['except']], $kind);
        }
    }

    /**
     * S4-E5a (rule 22): a whole-subscription record written by release 4
     * (sources Website files, Databases and Mail) renders into config.json
     * with Plesk configuration as well, the fixture's job beside it is
     * unchanged, and the record's text is left as it was.
     */
    public function testAReleaseFourWholeSubscriptionRecordRendersPleskConfiguration(): void
    {
        $fixture = json_decode((string) file_get_contents(__DIR__ . '/fixtures/contract/config-jobs.json'), true, 32, JSON_THROW_ON_ERROR);
        $path = __DIR__ . '/fixtures/job-record-release-4-whole.json';
        $before = hash_file('sha256', $path);
        $file = (string) file_get_contents($path);
        $record = BackupJobRules::decode($file, 'j4');
        $config = ConfigWriter::render(ConfigWriter::input(self::unsavedSettings(), [self::destinationRecord()], [self::jobRecord(), $record]), 'host.example.test');

        self::assertSame($fixture['jobs'][0], $config['jobs'][0]);
        self::assertSame('j4', $config['jobs'][1]['id']);
        self::assertSame(['files', 'db', 'mail', 'panel-config'], $config['jobs'][1]['sources']);
        self::assertSame(['files', 'db', 'mail'], json_decode($file, true, 32, JSON_THROW_ON_ERROR)['sources']);
        self::assertSame($file, BackupJobRules::encode($record));
        self::assertSame($before, hash_file('sha256', $path));
    }

    /**
     * The three jobs of the contract fixture config-jobs-runs.json, as the
     * Add job form and Turn off save them on 1 November 2026: Hourly sites
     * (every hour at minute 15, Keep 24 hourly and 7 daily), Weekly sites
     * (Website files, Sundays at 03:00, the default Keep table, turned
     * off) and Site archive (daily at 01:00, Keep everything).
     *
     * @return list<array<string, mixed>>
     */
    public static function runsJobRecords(): array
    {
        $since = '2026-11-01T00:00:00Z';
        $form = BackupJobStoreTest::FORM;
        $hourly = BackupJobRules::create('j1', BackupJobRules::values([
            'name' => 'Hourly sites',
            'runs' => ['every' => 'hours', 'hours' => 1, 'minute' => 15, 'at' => '', 'weekday' => '', 'month_day' => ''],
            'keep' => ['hourly' => '24', 'daily' => '7', 'weekly' => '0', 'monthly' => '0', 'last' => '0', 'everything' => false],
        ] + $form, ['d1']), 'admin', $since);
        $weekly = BackupJobRules::create('j2', BackupJobRules::values([
            'name' => 'Weekly sites',
            'sources' => ['files'],
            'runs' => ['every' => 'weekly', 'hours' => 0, 'minute' => 0, 'at' => '03:00', 'weekday' => 'sunday', 'month_day' => ''],
        ] + $form, ['d1']), 'admin', $since);
        $archive = BackupJobRules::create('j3', BackupJobRules::values([
            'name' => 'Site archive',
            'keep' => ['hourly' => 0, 'daily' => 14, 'weekly' => 8, 'monthly' => 12, 'last' => 0, 'everything' => true],
        ] + $form, ['d1']), 'admin', $since);

        return [$hourly, BackupJobRules::switched($weekly, false, 'admin', '2026-11-02T08:00:00Z'), $archive];
    }

    /** What Settings::configInput() gives on a server where no 0.3.0 setting was ever saved. */
    public static function unsavedSettings(): array
    {
        return (new Settings(static fn (string $name, ?string $default): ?string => $default))->configInput();
    }

    public function testRenderTakesOnlyTheOneInput(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('ConfigWriter::input()');
        ConfigWriter::render(self::input(), 'plesk.example.test');
    }

    /**
     * With no records the configuration is today's, byte for byte:
     * fixtures/config-written-by-0.3.0.json is the text the 0.3.0
     * ConfigWriter (3d96470) wrote for these settings, and it is the
     * contract's 0.3.0 config fixture.
     */
    public function testWithoutRecordsTheConfigurationIs030sByteForByte(): void
    {
        $written = (string) file_get_contents(__DIR__ . '/fixtures/config-written-by-0.3.0.json');
        $fixture = json_decode((string) file_get_contents(__DIR__ . '/fixtures/contract/config.json'), true, 32, JSON_THROW_ON_ERROR);
        self::assertSame($fixture, json_decode($written, true, 32, JSON_THROW_ON_ERROR));
        $input = ConfigWriter::input(self::input([
            'limit_upload_kib' => 0,
            'retention' => ['daily' => 14, 'weekly' => 8, 'monthly' => 12, 'last' => 0],
            'archive_hold_days' => 365,
            'archive_auto_purge' => false,
            'escrow_recipients' => $fixture['escrow']['recipients'],
        ]), [], []);

        self::assertSame($written, ConfigWriter::toJson(ConfigWriter::render($input, 'host.example.test')));
        self::assertArrayNotHasKey('jobs', ConfigWriter::render($input, 'host.example.test'));
        self::assertTrue(ConfigWriter::writesConfig($input));
    }

    /**
     * A fresh install with one destination and one job and no 0.3.0
     * settings renders the contract fixture config-jobs.json, which the
     * core's contract test loads through config.Load.
     */
    public function testAFreshInstallWithOneDestinationAndOneJobRendersTheJobsFixture(): void
    {
        $input = ConfigWriter::input(self::unsavedSettings(), [self::destinationRecord()], [self::jobRecord()]);
        $config = ConfigWriter::render($input, 'host.example.test');

        self::assertSame((string) file_get_contents(__DIR__ . '/fixtures/contract/config-jobs.json'), ConfigWriter::toJson($config));
        self::assertSame('d1', $config['default_destination'], 'the core requires the default destination to exist');
        self::assertSame(['d1'], array_keys($config['destinations']), 'no 0.3.0 destination without 0.3.0 settings');
        self::assertSame(0, $config['limit_upload_kib'], 'nothing on a screen sets a limit without 0.3.0 settings');
        self::assertSame(20480, self::unsavedSettings()['limit_upload_kib']);
    }

    /** The folder record of the contract fixture config-folder.json. */
    public static function folderRecord(string $id = 'd1', string $path = '/var/backups/relical'): array
    {
        return DestinationRecord::create(
            $id,
            ['name' => 'Local disk ' . $id, 'path' => $path],
            ['time' => self::NOW, 'ok' => true, 'message' => 'Written and read back.'],
            'admin',
            self::NOW,
            DestinationRecord::TYPE_FOLDER
        );
    }

    /**
     * A folder on this server renders its repositories below its path,
     * with no ssh options (the core refuses sftp_args on a repository that
     * is not sftp:); one folder record and no 0.3.0 settings and no job
     * render the contract fixture config-folder.json, which the core loads
     * through config.Load.
     */
    public function testAFolderOnThisServerRendersTheFolderFixture(): void
    {
        $input = ConfigWriter::input(self::unsavedSettings(), [self::folderRecord()], []);
        $config = ConfigWriter::render($input, 'host.example.test');

        self::assertSame((string) file_get_contents(__DIR__ . '/fixtures/contract/config-folder.json'), ConfigWriter::toJson($config));
        self::assertSame(['repository', 'archive_repository', 'env', 'prune', 'owner'], array_keys($config['destinations']['d1']));
        self::assertSame('/var/backups/relical/{subscription}', $config['destinations']['d1']['repository']);
        self::assertSame('/var/backups/relical/_archive/{archive}', $config['destinations']['d1']['archive_repository']);
        self::assertEquals(new \stdClass(), $config['destinations']['d1']['env']);
        self::assertSame(['local', 'provider'], [$config['destinations']['d1']['prune'], $config['destinations']['d1']['owner']]);
        self::assertArrayNotHasKey('sftp_args', $config['destinations']['d1']);
        self::assertSame('d1', $config['default_destination']);
        self::assertArrayNotHasKey('jobs', $config);

        // Beside an SFTP record and a job, each record keeps its own entry.
        $both = ConfigWriter::render(ConfigWriter::input(self::unsavedSettings(), [self::folderRecord('d2'), self::destinationRecord()], [self::jobRecord('d2')]), 'host.example.test');
        self::assertSame(['d1', 'd2'], array_keys($both['destinations']));
        self::assertArrayHasKey('sftp_args', $both['destinations']['d1']);
        self::assertEquals($config['destinations']['d1'], $both['destinations']['d2']);
        self::assertSame('d2', $both['jobs'][0]['destination']);
    }

    /** @return iterable<string, array{array<string, mixed>, string}> */
    public static function badFolderRecords(): iterable
    {
        $folder = self::folderRecord();
        yield 'neither block' => [array_diff_key($folder, ['folder' => 1]), 'not exactly one of sftp or folder values'];
        yield 'both blocks' => [$folder + ['sftp' => self::destinationRecord()['sftp']], 'not exactly one of sftp or folder values'];
        yield 'a path inside the websites' => [array_replace($folder, ['folder' => ['path' => '/var/www/vhosts/example.test']]), '/var/www/vhosts/example.test is inside /var/www/vhosts'];
        yield 'a path inside a system folder' => [array_replace($folder, ['folder' => ['path' => '/etc/backups']]), '/etc/backups is inside /etc, which the system manages'];
        yield 'a relative path' => [array_replace($folder, ['folder' => ['path' => 'relical']]), 'Use a full path that starts with /'];
        yield 'a path with an empty first part' => [array_replace($folder, ['folder' => ['path' => '//var/backups/relical']]), 'Path must not have an empty, "." or ".." part'];
        yield 'no path' => [array_replace($folder, ['folder' => []]), 'Path is required'];
    }

    /**
     * @dataProvider badFolderRecords
     * @param array<string, mixed> $record
     */
    public function testAFolderRecordIsCheckedByTheLexicalPathRule(array $record, string $message): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage($message);
        ConfigWriter::render(ConfigWriter::input(self::unsavedSettings(), [$record], []), 'host.example.test');
    }

    /**
     * Three jobs with Runs, one of them off and one keeping everything,
     * render the contract fixture config-jobs-runs.json, which the core
     * loads through config.Load; the record order does not matter.
     */
    public function testThreeJobsWithRunsRenderTheRunsFixture(): void
    {
        $records = self::runsJobRecords();
        $input = ConfigWriter::input(self::unsavedSettings(), [self::destinationRecord()], array_reverse($records));
        $config = ConfigWriter::render($input, 'host.example.test');

        self::assertSame((string) file_get_contents(__DIR__ . '/fixtures/contract/config-jobs-runs.json'), ConfigWriter::toJson($config));
        self::assertSame(['hourly' => 0, 'daily' => 0, 'weekly' => 0, 'monthly' => 0, 'last' => 0, 'everything' => true], $config['jobs'][2]['keep']);
        self::assertFalse($config['jobs'][1]['enabled']);
        self::assertSame('2026-11-02T08:00:00Z', $records[1]['turned_off'], 'kept in the record only');
    }

    public function testWithoutSettingsAndWithoutRecordsThereIsNoConfiguration(): void
    {
        $input = ConfigWriter::input(self::unsavedSettings(), [], []);

        self::assertFalse(ConfigWriter::writesConfig($input));
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Storage Box host');
        ConfigWriter::render($input, 'host.example.test');
    }

    public function testADestinationWithoutAJobIsTheDefaultWithoutSettings(): void
    {
        $input = ConfigWriter::input(self::unsavedSettings(), [self::destinationRecord('d10', 'other.example.test'), self::destinationRecord('d2')], []);
        $config = ConfigWriter::render($input, 'host.example.test');

        self::assertTrue(ConfigWriter::writesConfig($input));
        self::assertSame(['d2', 'd10'], array_keys($config['destinations']), 'by the numbers of their ids');
        self::assertSame('d2', $config['default_destination']);
        self::assertArrayNotHasKey('jobs', $config);
        self::assertSame('sftp:backup@other.example.test:relical/_archive/{archive}', $config['destinations']['d10']['archive_repository']);
        self::assertStringContainsString('UserKnownHostsFile=/etc/relical/ssh/known_hosts.d10 ', $config['destinations']['d10']['sftp_args']);
    }

    /**
     * Without 0.3.0 settings the default destination is the job's, also
     * when it is not the record with the lowest id.
     */
    public function testTheJobsDestinationIsTheDefaultWithoutSettings(): void
    {
        $input = ConfigWriter::input(self::unsavedSettings(), [self::destinationRecord('d1'), self::destinationRecord('d2', 'other.example.test')], [self::jobRecord('d2')]);
        $config = ConfigWriter::render($input, 'host.example.test');

        self::assertSame(['d1', 'd2'], array_keys($config['destinations']));
        self::assertSame('d2', $config['jobs'][0]['destination']);
        self::assertSame('d2', $config['default_destination']);
    }

    public function testWithTheSettingsSavedTheRecordsAndTheJobAreAddedAndTheRestStays(): void
    {
        $settings = self::input(['limit_upload_kib' => 20480]);
        $without = ConfigWriter::render(ConfigWriter::input($settings, [], []), 'host.example.test');
        $with = ConfigWriter::render(ConfigWriter::input($settings, [self::destinationRecord()], [self::jobRecord()]), 'host.example.test');

        self::assertSame('storagebox', $with['default_destination']);
        self::assertSame(['storagebox', 'd1'], array_keys($with['destinations']));
        self::assertSame(ConfigWriter::toJson($without['destinations']['storagebox']), ConfigWriter::toJson($with['destinations']['storagebox']));
        self::assertSame(20480, $with['limit_upload_kib']);
        self::assertSame([BackupJobRules::configEntry(self::jobRecord())], $with['jobs']);
        unset($with['destinations']['d1'], $with['jobs']);
        self::assertSame(ConfigWriter::toJson($without), ConfigWriter::toJson($with));
    }

    public function testAJobWhoseDestinationIsNotThereIsRefused(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('job j1 writes to destination d2, which is not there');
        ConfigWriter::render(ConfigWriter::input(self::input(), [self::destinationRecord()], [self::jobRecord('d2')]), 'host.example.test');
    }

    public function testARecordIsCheckedByTheRulesOfItsForm(): void
    {
        $record = self::destinationRecord();
        $record['sftp']['host'] = '-oProxyCommand=id';

        $this->expectException(InvalidArgumentException::class);
        ConfigWriter::render(ConfigWriter::input(self::unsavedSettings(), [$record], []), 'host.example.test');
    }

    public function testMysqlOptionFileQuotesThePassword(): void
    {
        self::assertSame(
            "[client]\nuser=admin\npassword=\"a#b;c\\\"d\\\\e f\"\n",
            ConfigWriter::mysqlOptionFile('a#b;c"d\\e f')
        );
    }

    public function testMysqlOptionFileRefusesNewlinesAndEmpty(): void
    {
        foreach (["s3cr3tV4lue\nmore", ''] as $bad) {
            try {
                ConfigWriter::mysqlOptionFile($bad);
                self::fail('accepted ' . json_encode($bad));
            } catch (InvalidArgumentException $e) {
                self::assertStringNotContainsString('s3cr3tV4lue', $e->getMessage(), 'the message never repeats the password');
            }
        }
    }

    /** @return iterable<string, array{array<string, mixed>}> */
    public static function inputsWithJobs(): iterable
    {
        yield 'one destination and one job' => [ConfigWriter::input(self::unsavedSettings(), [self::destinationRecord()], [self::jobRecord()])];
        yield 'a folder and one job' => [ConfigWriter::input(self::unsavedSettings(), [self::folderRecord()], [self::jobRecord()])];
        yield 'three jobs with Runs' => [ConfigWriter::input(self::unsavedSettings(), [self::destinationRecord()], self::runsJobRecords())];
        yield 'the 0.3.0 settings with records and a job' => [ConfigWriter::input(self::input(['limit_upload_kib' => 20480]), [self::destinationRecord()], [self::jobRecord()])];
    }

    /**
     * Every configuration with jobs takes its inventory from
     * inventory_command and has no static subscriptions list: only under
     * inventory_command does the core refuse a key without an owner file,
     * so a job never backs up into, or thins, the repository of an earlier
     * subscription of the same name (contract, "A re-created subscription
     * in a job").
     *
     * @dataProvider inputsWithJobs
     * @param array<string, mixed> $input
     */
    public function testEveryConfigurationWithJobsTakesTheInventoryFromTheCommand(array $input): void
    {
        $config = ConfigWriter::render($input, 'host.example.test');

        self::assertArrayHasKey('jobs', $config);
        self::assertNotSame([], $config['jobs']);
        self::assertSame(Paths::inventoryCommand(), $config['inventory_command']);
        self::assertNotSame([], Paths::inventoryCommand());
        self::assertArrayNotHasKey('subscriptions', $config);
    }

    /**
     * config.json is written in one place only, ConfigFiles::write, and
     * only with ConfigWriter::render's output: every call under plib that
     * writes, renames, copies or links a file is found, and the one whose
     * target is Paths::CONFIG (or a literal config.json) is that one.
     */
    public function testOnlyConfigFilesWritesTheConfigurationAndOnlyWhatConfigWriterRenders(): void
    {
        // Function => the index of the argument that names the file written.
        $writers = [
            'file_put_contents' => 0, 'fopen' => 0, 'touch' => 0, 'tempnam' => 0, 'rename' => 1, 'copy' => 1, 'link' => 1, 'symlink' => 1,
            'RootFile::write' => 0, 'RootFile::writeNew' => 0, 'RootFile::install' => 1,
            'Action::writeFile' => 0, 'Action::rename' => 1, 'Action::copyOnce' => 1, 'Action::installBinary' => 1,
        ];
        $root = dirname(__DIR__) . '/plib';
        $found = [];
        $writes = 0;
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS));
        foreach ($files as $file) {
            if (!$file->isFile() || !in_array($file->getExtension(), ['php', 'phtml'], true)) {
                continue;
            }
            $tokens = array_values(array_filter(
                token_get_all((string) file_get_contents($file->getPathname())),
                static fn ($t): bool => !is_array($t) || !in_array($t[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)
            ));
            $text = static fn ($t): string => is_array($t) ? $t[1] : $t;
            for ($i = 0, $n = count($tokens); $i < $n; $i++) {
                $name = $text($tokens[$i]);
                if (isset($tokens[$i + 2]) && $text($tokens[$i + 1]) === '::') {
                    $name .= '::' . $text($tokens[$i + 2]);
                    $open = $i + 3;
                } else {
                    $open = $i + 1;
                    if (in_array($text($tokens[$i - 1] ?? ''), ['->', '::', 'function'], true)) {
                        continue;
                    }
                }
                if (!isset($writers[$name]) || !isset($tokens[$open]) || $text($tokens[$open]) !== '(') {
                    continue;
                }
                $writes++;
                // The arguments at depth 1.
                $args = [''];
                $depth = 0;
                for ($j = $open; $j < $n; $j++) {
                    $t = $text($tokens[$j]);
                    if ($t === '(' || $t === '[') {
                        $depth++;
                        if ($depth === 1) {
                            continue;
                        }
                    } elseif ($t === ')' || $t === ']') {
                        $depth--;
                        if ($depth === 0) {
                            break;
                        }
                    } elseif ($t === ',' && $depth === 1) {
                        $args[] = '';
                        continue;
                    }
                    $args[count($args) - 1] .= $t;
                }
                $target = $args[$writers[$name]] ?? '';
                if ($target === 'Paths::CONFIG' || str_contains($target, 'config.json')) {
                    $found[] = substr($file->getPathname(), strlen($root) + 1) . ': ' . $name . '(' . implode(', ', $args) . ')';
                }
            }
        }

        self::assertGreaterThan(10, $writes, 'the scan finds the writes under plib');
        self::assertSame(['library/Relical/ConfigFiles.php: RootFile::write(Paths::CONFIG, ConfigWriter::toJson($config))'], $found);

        $source = (string) file_get_contents($root . '/library/Relical/ConfigFiles.php');
        self::assertSame(1, preg_match('/public static function write\(array \$input, string \$serverId\): void\s*\{(.*?)\n    \}/s', $source, $m));
        self::assertSame(1, substr_count($m[1], '$config ='));
        self::assertStringContainsString('$config = ConfigWriter::render($input, $serverId);', $m[1]);
        self::assertLessThan(strpos($m[1], 'RootFile::write(Paths::CONFIG'), strpos($m[1], '$config = ConfigWriter::render('));
    }
}
