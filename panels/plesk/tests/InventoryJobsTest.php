<?php

declare(strict_types=1);

namespace Noiz\Relical\Tests;

use Noiz\Relical\ArchiveSettings;
use Noiz\Relical\ConfigWriter;
use Noiz\Relical\DomainSettings;
use Noiz\Relical\EffectiveSettings;
use Noiz\Relical\Inventory;
use Noiz\Relical\InventoryJobs;
use Noiz\Relical\JobMembers;
use Noiz\Relical\PleskSource;
use Noiz\Relical\Settings;
use PHPUnit\Framework\TestCase;

/**
 * The inventory's job lists (contract 0.4.0, "Jobs per subscription in the
 * inventory"): every subscription the job covers lists it, with or without
 * 0.3.0 settings; without them, once a record exists, the 0.3.0 scope
 * covers nothing, so the always-enabled 0.3.0 timers back up nothing.
 * Without settings and without any record the inventory stays 0.3.0's.
 */
final class InventoryJobsTest extends TestCase
{
    /** @param array<string, mixed> $override */
    private static function webspace(array $override = []): array
    {
        $name = (string) ($override['name'] ?? 'example.test');

        return array_merge([
            'id' => 17,
            'name' => $name,
            'sys_user' => 'exampleuser',
            'uid' => 10001,
            'gid' => 1004,
            'home' => '/var/www/vhosts/' . $name,
            'mail_domains' => [$name],
            'databases' => [['type' => 'mysql', 'name' => 'db_' . substr(md5($name), 0, 8), 'local' => true]],
            'plan_items' => [],
        ], $override);
    }

    /** @return list<array<string, mixed>> two webspaces: one with the web plan item, one without */
    private static function webspaces(): array
    {
        return [
            self::webspace(['id' => 17, 'name' => 'example.test', 'plan_items' => ['relical-web']]),
            self::webspace(['id' => 18, 'name' => 'cust1.example.test', 'sys_user' => 'cust1']),
        ];
    }

    /** @return list<array<string, mixed>> */
    private static function jobs(): array
    {
        return [ConfigWriterTest::jobRecord()];
    }

    /**
     * The jobs a restore may read for a subscription (restore-read.php
     * `jobs`, restore-run.php's check as root) are those the inventory
     * lists for it, and also the jobs that are off
     * (RestoreJobPagesTest::testEveryJobThatCoversTheSubscriptionIsOfferedAndReadsOnlyItsOwnCopies).
     */
    public function testTheJobsOfASubscriptionAreTheInventorysJobsForIt(): void
    {
        $inventory = Inventory::build(self::webspaces(), 'plan-items', [\Noiz\Relical\Paths::FILES_ROOT], null, self::jobs(), false);
        foreach ($inventory['subscriptions'] as $subscription) {
            self::assertSame(
                array_column($subscription['jobs'], 'id'),
                array_column(Inventory::jobsOf(self::jobs(), $subscription['name'], JobMembers::none(), []), 'id'),
                $subscription['name']
            );
        }
        self::assertSame([['id' => 'j1', 'name' => self::jobs()[0]['name'], 'sources' => ['files', 'db'], 'left' => false]], Inventory::jobsOf(self::jobs(), 'example.test', JobMembers::none(), []));
        self::assertSame([], Inventory::jobsOf([], 'example.test', JobMembers::none(), []));

        $this->expectException(\InvalidArgumentException::class);
        Inventory::jobsOf(self::jobs(), '_server', JobMembers::none(), []);
    }

    /**
     * A whole-subscription job reaches the inventory and the restore
     * pages' job list with every part this version builds, Mail included
     * (BackupJobRules::configEntry, rule 22); an only-these-parts job
     * with Mail alone lists only Mail. Every subscription it covers keeps
     * its mail domains, which the core's job backs up.
     */
    public function testAWholeSubscriptionJobListsEveryBuiltPartAndAMailJobItsMail(): void
    {
        $whole = array_replace(ConfigWriterTest::jobRecord(), ['id' => 'j2', 'name' => 'Whole', 'whole_subscription' => true, 'sources' => ['files', 'db', 'mail']]);
        $mail = array_replace(ConfigWriterTest::jobRecord(), ['id' => 'j3', 'name' => 'Mail', 'sources' => ['mail']]);

        self::assertSame([
            // Every part this version builds, Plesk configuration with them (rule 22).
            ['id' => 'j2', 'name' => 'Whole', 'sources' => ['files', 'db', 'mail', 'panel-config'], 'left' => false],
            ['id' => 'j3', 'name' => 'Mail', 'sources' => ['mail'], 'left' => false],
        ], Inventory::jobsOf([$mail, $whole], 'example.test', JobMembers::none(), []));

        $inventory = Inventory::build(self::webspaces(), 'plan-items', [\Noiz\Relical\Paths::FILES_ROOT], null, [$whole], false);
        foreach ($inventory['subscriptions'] as $subscription) {
            self::assertSame(['j2'], array_column($subscription['jobs'], 'id'), $subscription['name']);
            self::assertSame([$subscription['name']], $subscription['mail_domains'], $subscription['name']);
        }
    }

    /**
     * A job that is off is listed like one that is on: Run now runs it
     * once (job-run.php), and the core backs up only the subscriptions
     * whose `jobs` name it, so an inventory without it would make that
     * Run now back up nothing; the report's rows of the job, which the
     * Overview's Jobs tile counts, come from the same lists. Only the
     * core's backup --due and Run all jobs now leave an off job out.
     */
    public function testAJobThatIsOffIsListedLikeOneThatIsOnSoRunNowBacksItUp(): void
    {
        $off = \Noiz\Relical\BackupJobRules::switched(ConfigWriterTest::jobRecord(), false, 'admin', '2026-11-11T13:00:00Z');
        self::assertFalse(\Noiz\Relical\BackupJobRules::configEntry($off)['enabled']);

        foreach ([true, false] as $withSettings) {
            $inventory = Inventory::build(self::webspaces(), 'plan-items', [\Noiz\Relical\Paths::FILES_ROOT], null, [$off], $withSettings);
            self::assertSame(['example.test', 'cust1.example.test'], array_column($inventory['subscriptions'], 'name'), 'the off job covers the subscription the scope leaves out');
            self::assertSame([[['id' => 'j1', 'retention' => null]], [['id' => 'j1', 'retention' => null]]], array_column($inventory['subscriptions'], 'jobs'));
            self::assertSame(
                Inventory::build(self::webspaces(), 'plan-items', [\Noiz\Relical\Paths::FILES_ROOT], null, [ConfigWriterTest::jobRecord()], $withSettings),
                $inventory,
                'on or off, the inventory is the same'
            );
        }

        // A hosted webspace whose files cannot be backed up fails for the off job's Run now too.
        $broken = Inventory::build([self::webspace(['home' => '/srv/elsewhere/example.test'])], 'all', [\Noiz\Relical\Paths::FILES_ROOT], null, [$off], false);
        self::assertCount(1, $broken['skipped']);
        self::assertStringStartsWith('website files: not backed up: ', $broken['skipped'][0]['reason']);
    }

    public function testWithoutJobsTheInventoryIs030s(): void
    {
        $inventory = Inventory::build(self::webspaces(), 'plan-items', [\Noiz\Relical\Paths::FILES_ROOT], null, [], true);

        self::assertSame(Inventory::build(self::webspaces(), 'plan-items'), $inventory);
        self::assertSame(['example.test'], array_column($inventory['subscriptions'], 'name'));
        self::assertArrayNotHasKey('jobs', $inventory['subscriptions'][0]);
    }

    public function testWithSettingsTheScopeKeepsItsFeaturesAndEverySubscriptionListsTheJob(): void
    {
        $inventory = Inventory::build(self::webspaces(), 'plan-items', [\Noiz\Relical\Paths::FILES_ROOT], null, self::jobs(), true);

        self::assertSame(['example.test', 'cust1.example.test'], array_column($inventory['subscriptions'], 'name'), 'the job covers the subscription the scope leaves out');
        self::assertSame([['files', 'db'], []], array_column($inventory['subscriptions'], 'features'));
        self::assertSame([[['id' => 'j1', 'retention' => null]], [['id' => 'j1', 'retention' => null]]], array_column($inventory['subscriptions'], 'jobs'));
        self::assertSame(['panel-config'], $inventory['server']['features']);
        self::assertSame(['/var/www/vhosts/cust1.example.test'], $inventory['subscriptions'][1]['files']);
        self::assertSame('', $inventory['subscriptions'][1]['destination']);

        // The rest of each entry is the 0.3.0 entry.
        $old = Inventory::build(self::webspaces(), 'plan-items')['subscriptions'][0];
        $new = $inventory['subscriptions'][0];
        unset($new['jobs']);
        self::assertSame($old, $new);
    }

    public function testWithoutSettingsEverySubscriptionAndTheServerGetNoFeaturesAndOnlyTheJob(): void
    {
        $inventory = Inventory::build(self::webspaces(), 'all', [\Noiz\Relical\Paths::FILES_ROOT], null, self::jobs(), false);

        self::assertSame(['example.test', 'cust1.example.test'], array_column($inventory['subscriptions'], 'name'));
        self::assertSame([[], []], array_column($inventory['subscriptions'], 'features'));
        self::assertSame([[['id' => 'j1', 'retention' => null]], [['id' => 'j1', 'retention' => null]]], array_column($inventory['subscriptions'], 'jobs'));
        self::assertSame([], $inventory['server']['features'], 'the nightly 0.3.0 run backs up no Plesk configuration either');
        self::assertSame([['type' => 'mysql', 'name' => 'db_' . substr(md5('example.test'), 0, 8)]], $inventory['subscriptions'][0]['databases']);
    }

    public function testWithoutSettingsWithADestinationRecordAndNoJobNothingIsBackedUp(): void
    {
        $withSettings = ConfigWriter::usesSettingsScope([], [ConfigWriterTest::destinationRecord()], []);
        self::assertFalse($withSettings, 'the records give the configuration, which has no storagebox');
        $inventory = Inventory::build(self::webspaces(), 'all', [\Noiz\Relical\Paths::FILES_ROOT], null, [], $withSettings);

        self::assertSame([], $inventory['subscriptions']);
        self::assertSame([], $inventory['server']['features']);
    }

    /**
     * No 0.3.0 settings in Plesk and no record at all (the extension was
     * installed again and its settings mirror is missing): the config.json
     * in force is still the 0.3.0 one, so the inventory stays 0.3.0's and
     * the nightly run keeps backing up and archiving as before.
     */
    public function testWithoutSettingsAndWithoutAnyRecordTheInventoryIs030s(): void
    {
        $withSettings = ConfigWriter::usesSettingsScope(['sftp_host' => ''], [], []);
        self::assertTrue($withSettings);

        $inventory = Inventory::build(self::webspaces(), 'all', [\Noiz\Relical\Paths::FILES_ROOT], null, [], $withSettings);
        self::assertSame(Inventory::build(self::webspaces(), 'all'), $inventory);
        self::assertSame(['example.test', 'cust1.example.test'], array_column($inventory['subscriptions'], 'name'));
        self::assertNotSame([], $inventory['subscriptions'][0]['features']);
        self::assertSame(['panel-config'], $inventory['server']['features']);
    }

    public function testTheScopeSettingFollowsTheSettingsAndTheRecords(): void
    {
        $settings = ['sftp_host' => 'u000000.example.test'];
        $destination = [ConfigWriterTest::destinationRecord()];
        $job = [ConfigWriterTest::jobRecord()];

        self::assertTrue(ConfigWriter::usesSettingsScope($settings, $destination, $job), 'saved settings always count');
        self::assertTrue(ConfigWriter::usesSettingsScope($settings, null, null), 'saved settings count when the records cannot be read');
        self::assertTrue(ConfigWriter::usesSettingsScope([], [], []), 'no settings and no record: 0.3.0');
        self::assertFalse(ConfigWriter::usesSettingsScope([], $destination, []));
        self::assertFalse(ConfigWriter::usesSettingsScope([], [], $job));
        self::assertFalse(ConfigWriter::usesSettingsScope([], $destination, $job));
        self::assertFalse(ConfigWriter::usesSettingsScope([], null, []), 'destination records that cannot be read may exist');
        self::assertFalse(ConfigWriter::usesSettingsScope([], [], null), 'job records that cannot be read may exist');
    }

    public function testArchivingWithoutSettingsAndWithoutAnyRecordIs030s(): void
    {
        $guid = '6f1c2d3e-4b5a-4c6d-8e7f-9a0b1c2d3e4f';
        $webspace = self::webspace([
            'guid' => $guid,
            'status' => 0,
            'owner' => ['id' => '5', 'login' => 'cust1', 'type' => 'customer'],
            'owner_error' => '',
            'domains' => [['id' => 17, 'name' => 'example.test', 'guid' => $guid, 'status' => 0, 'main' => true, 'mail' => true]],
        ]);
        $record = DomainSettings::blank($guid);
        $record['rev'] = 1;
        $record['account_id'] = '5';
        $record['admin']['archive'] = 'on';
        $archive = new ArchiveSettings(EffectiveSettings::fromSettings(new Settings(static fn (string $name, ?string $default): ?string => $default)), [], [], null, [$guid => $record]);

        $inventory = Inventory::build([$webspace], 'all', [\Noiz\Relical\Paths::FILES_ROOT], $archive, [], ConfigWriter::usesSettingsScope([], [], []));
        self::assertNotNull($inventory['subscriptions'][0]['archive'], 'the domain is archived as in 0.3.0');
        self::assertSame([], $inventory['domains_off']);
    }

    public function testASubscriptionWithoutHostingIsListedForTheJob(): void
    {
        $noHosting = self::webspace(['id' => 19, 'name' => 'mail.example.test', 'sys_user' => '', 'uid' => null, 'gid' => null, 'home' => '', 'databases' => []]);
        $inventory = Inventory::build([$noHosting], 'all', [\Noiz\Relical\Paths::FILES_ROOT], null, self::jobs(), false);

        self::assertCount(1, $inventory['subscriptions']);
        self::assertSame([], $inventory['subscriptions'][0]['files']);
        self::assertSame([['id' => 'j1', 'retention' => null]], $inventory['subscriptions'][0]['jobs']);
        self::assertSame([], $inventory['skipped'], 'no hosting is normal');
    }

    public function testAHostedWebspaceWhoseFilesCannotBeBackedUpFailsForTheJob(): void
    {
        $broken = self::webspace(['home' => '/srv/elsewhere/example.test']);
        $inventory = Inventory::build([$broken], 'all', [\Noiz\Relical\Paths::FILES_ROOT], null, self::jobs(), false);

        self::assertSame([], $inventory['subscriptions'][0]['files']);
        self::assertCount(1, $inventory['skipped']);
        self::assertTrue($inventory['skipped'][0]['invalid']);
        self::assertStringStartsWith('website files: not backed up: ', $inventory['skipped'][0]['reason']);
    }

    /**
     * A hosted subscription the 0.3.0 scope leaves out, whose files cannot
     * be backed up (a home outside the files root, or a web_error from
     * Plesk), fails only for a job that covers it and ticks Website files:
     * with no job it is not listed at all, as in 0.3.0, and with a job that
     * ticks only Databases it is listed for that job without a failure.
     *
     * @return iterable<string, array{array<string, mixed>}>
     */
    public static function brokenOutsideTheScope(): iterable
    {
        yield 'home outside the files root' => [['home' => '/srv/cust1']];
        yield 'web_error from Plesk' => [['web_error' => 'the system user is missing']];
    }

    /**
     * @dataProvider brokenOutsideTheScope
     * @param array<string, mixed> $broken
     */
    public function testAFilesFailureOutsideTheScopeIsWrittenOnlyForAJobThatCoversItAndTicksFiles(array $broken): void
    {
        $webspaces = [
            self::webspace(['id' => 17, 'name' => 'example.test', 'plan_items' => ['relical-web']]),
            self::webspace(['id' => 18, 'name' => 'cust1.example.test', 'sys_user' => 'cust1'] + $broken),
        ];
        $failures = static function (array $inventory): array {
            return array_values(array_filter($inventory['skipped'], static fn (array $line): bool => $line['name'] === 'cust1.example.test' && str_starts_with($line['reason'], 'website files: not backed up: ')));
        };

        $none = Inventory::build($webspaces, 'plan-items', [\Noiz\Relical\Paths::FILES_ROOT], null, [], true);
        self::assertSame(['example.test'], array_column($none['subscriptions'], 'name'));
        self::assertSame([], $none['skipped'], 'with no job the inventory is 0.3.0\'s: the subscription is not listed');

        $dbOnly = ConfigWriterTest::jobRecord();
        $dbOnly['sources'] = ['db'];
        $withDb = Inventory::build($webspaces, 'plan-items', [\Noiz\Relical\Paths::FILES_ROOT], null, [$dbOnly], true);
        self::assertSame(['example.test', 'cust1.example.test'], array_column($withDb['subscriptions'], 'name'));
        self::assertSame([], $failures($withDb), 'a job that ticks only Databases does not want the files');
        self::assertSame([], $withDb['skipped']);
        self::assertSame([[], []], [$withDb['subscriptions'][1]['features'], $withDb['subscriptions'][1]['files']]);

        $withFiles = Inventory::build($webspaces, 'plan-items', [\Noiz\Relical\Paths::FILES_ROOT], null, self::jobs(), true);
        self::assertSame(['example.test', 'cust1.example.test'], array_column($withFiles['subscriptions'], 'name'));
        self::assertCount(1, $failures($withFiles), 'the job that covers it ticks Website files');
        self::assertTrue($failures($withFiles)[0]['invalid']);
        self::assertSame([[], []], [$withFiles['subscriptions'][1]['features'], $withFiles['subscriptions'][1]['files']]);
    }

    /**
     * The contract states KEEP_EVERYTHING as the constant is: its jobs
     * example is the constant, and the forget arguments a job's forget gets
     * from it are the ones the core builds from its counts (--keep-hourly
     * only when hourly is above 0).
     */
    public function testTheContractStatesKeepEverythingAsTheConstantIs(): void
    {
        $doc = (string) file_get_contents(dirname(__DIR__, 3) . '/docs/contract/0.4.0.md');
        $r = Inventory::KEEP_EVERYTHING;
        $example = json_encode([['id' => 'j1', 'retention' => $r]], JSON_THROW_ON_ERROR);
        self::assertStringContainsString('"jobs": ' . str_replace([',"', '":'], [', "', '": '], $example), $doc);

        $args = [];
        if (($r['hourly'] ?? 0) > 0) {
            $args[] = '--keep-hourly ' . $r['hourly'];
        }
        foreach (['daily', 'weekly', 'monthly'] as $k) {
            $args[] = '--keep-' . $k . ' ' . ($r[$k] ?? 0);
        }
        if (($r['last'] ?? 0) > 0) {
            $args[] = '--keep-last ' . $r['last'];
        }
        $said = '`' . implode(' ', $args) . '`' . (($r['hourly'] ?? 0) > 0 ? '' : ' and no `--keep-hourly`');
        self::assertStringContainsString("`Inventory::KEEP_EVERYTHING`, 10,000 each of `daily`, `weekly`, `monthly` and `last` and no `hourly`, passes as it is: " . $said, $doc);
        self::assertSame(['daily' => 10000, 'weekly' => 10000, 'monthly' => 10000, 'last' => 10000], $r);
    }

    /**
     * While a subscription's settings file cannot be read, its 0.3.0
     * backups and each of its jobs keep every copy (KEEP_EVERYTHING).
     */
    public function testAnUnreadableSettingsFileKeepsEveryCopyOfItsJobsToo(): void
    {
        $effective = EffectiveSettings::fromSettings(new Settings(static fn (string $name, ?string $default): ?string => $default));
        $inventory = Inventory::build(self::webspaces(), 'all', [\Noiz\Relical\Paths::FILES_ROOT], null, self::jobs(), false);
        $inventory = Inventory::withSettings($inventory, [], ['18' => 'not JSON'], null, $effective);

        self::assertSame([['id' => 'j1', 'retention' => null]], $inventory['subscriptions'][0]['jobs']);
        self::assertSame([['id' => 'j1', 'retention' => Inventory::KEEP_EVERYTHING]], $inventory['subscriptions'][1]['jobs']);
        self::assertSame(Inventory::KEEP_EVERYTHING, $inventory['subscriptions'][1]['retention']);

        $all = Inventory::withSettings(Inventory::build(self::webspaces(), 'all', [\Noiz\Relical\Paths::FILES_ROOT], null, self::jobs(), false), [], [], 'the directory cannot be read', $effective);
        self::assertSame([[['id' => 'j1', 'retention' => Inventory::KEEP_EVERYTHING]], [['id' => 'j1', 'retention' => Inventory::KEEP_EVERYTHING]]], array_column($all['subscriptions'], 'jobs'));
    }

    /**
     * Without 0.3.0 settings, once a record exists, nothing archives: a domain switched on (by
     * the administrator or through the control interface) gets no archive
     * object, so no mail is archived to the job's destination and none is
     * removed from a mailbox; the domain is listed in domains_off with no
     * source, as every live domain is while archiving is off for it. With
     * 0.3.0 settings the same domain is archived, as in 0.3.0.
     */
    public function testWithoutSettingsASwitchedOnDomainIsNotArchived(): void
    {
        $guid = '6f1c2d3e-4b5a-4c6d-8e7f-9a0b1c2d3e4f';
        $webspace = self::webspace([
            'guid' => $guid,
            'status' => 0,
            'owner' => ['id' => '5', 'login' => 'cust1', 'type' => 'customer'],
            'owner_error' => '',
            'domains' => [['id' => 17, 'name' => 'example.test', 'guid' => $guid, 'status' => 0, 'main' => true, 'mail' => true]],
        ]);
        $record = DomainSettings::blank($guid);
        $record['rev'] = 1;
        $record['account_id'] = '5';
        foreach (['admin', 'api'] as $source) {
            $on = $record;
            $on[$source]['archive'] = 'on';
            $archive = new ArchiveSettings(EffectiveSettings::fromSettings(new Settings(static fn (string $name, ?string $default): ?string => $default)), [], [], null, [$guid => $on]);

            $with = Inventory::build([$webspace], 'all', [\Noiz\Relical\Paths::FILES_ROOT], $archive, self::jobs(), true);
            self::assertNotNull($with['subscriptions'][0]['archive'], $source . ': with 0.3.0 settings the domain is archived');

            foreach ([self::jobs(), []] as $jobs) {
                $without = Inventory::build([$webspace], 'all', [\Noiz\Relical\Paths::FILES_ROOT], $archive, $jobs, false);
                self::assertSame([['guid' => $guid, 'name' => 'example.test', 'off_by' => []]], $without['domains_off'], $source);
                self::assertSame([], $without['skipped'], $source);
                if ($jobs === []) {
                    self::assertSame([], $without['subscriptions'], $source . ': nothing to back up and nothing archived');
                    continue;
                }
                self::assertCount(1, $without['subscriptions']);
                self::assertNull($without['subscriptions'][0]['archive'], $source);
                self::assertSame([], $without['subscriptions'][0]['features'], $source);
                self::assertSame([['id' => 'j1', 'retention' => null]], $without['subscriptions'][0]['jobs'], $source);
                self::assertSame('active', $without['subscriptions'][0]['panel_status'], $source);
            }
        }
    }

    public const SERVER_JOB_PIN = __DIR__ . '/fixtures/inventory-server-job.json';

    /**
     * The webspaces of the server-job pin: GUIDs and every fact of S4-E1
     * (which build() never copies into the inventory), a subscription the
     * plan-items scope leaves out, one without hosting, one whose home is
     * outside the files root, one without a usable GUID, one with an
     * unreadable switch and a name the core refuses.
     *
     * @return list<array<string, mixed>>
     */
    public static function pinWebspaces(): array
    {
        $facts = static fn (string $guid, ?bool $switch): array => [
            'guid' => $guid, 'status' => 0,
            'owner' => ['id' => '5', 'login' => 'cust1', 'type' => 'customer'], 'owner_error' => '',
            'switch' => $switch, 'switch_error' => $switch === null ? 'the answer has no value of it' : '', 'locked' => false,
            'plan_guids' => ['7d1e0000-0000-4000-8000-000000000001'],
            'main_plan' => ['guid' => '7d1e0000-0000-4000-8000-000000000001', 'name' => 'Default Domain', 'reseller' => null], 'main_plan_error' => '',
            'owner_guid' => 'c9280000-0000-4000-8000-000000000001', 'reseller' => null, 'owner_facts_error' => '',
        ];

        return [
            self::webspace(['id' => 17, 'name' => 'example.test', 'plan_items' => ['relical-web']] + $facts('6f1c2d3e-0000-4000-8000-000000000001', true)),
            self::webspace(['id' => 18, 'name' => 'cust1.example.test', 'sys_user' => 'cust1'] + $facts('6f1c2d3e-0000-4000-8000-000000000002', false)),
            self::webspace(['id' => 19, 'name' => 'mail.example.test', 'sys_user' => '', 'uid' => null, 'gid' => null, 'home' => '', 'databases' => []] + $facts('6f1c2d3e-0000-4000-8000-000000000003', null)),
            self::webspace(['id' => 20, 'name' => 'broken.example.test', 'home' => '/srv/elsewhere/broken.example.test', 'plan_items' => ['relical-web']] + $facts('6f1c2d3e-0000-4000-8000-000000000004', true)),
            self::webspace(['id' => 21, 'name' => 'noguid.example.test'] + $facts('', true)),
            self::webspace(['id' => 22, 'name' => 'Upper.Example.test'] + $facts('6f1c2d3e-0000-4000-8000-000000000006', true)),
        ];
    }

    /**
     * Every inventory of the server-job pin: both scopes, with and without
     * the 0.3.0 settings, with one server job (ConfigWriterTest's j1).
     * $build gets (webspaces, scope, jobs, withSettings) and returns the
     * inventory.
     *
     * @param callable(list<array<string, mixed>>, string, list<array<string, mixed>>, bool): array<string, mixed> $build
     * @return array<string, array<string, mixed>>
     */
    public static function serverJobInventories(callable $build): array
    {
        $out = [];
        foreach (['all', 'plan-items'] as $scope) {
            foreach ([true, false] as $withSettings) {
                $out[$scope . ($withSettings ? ' with settings' : ' without settings')] = $build(self::pinWebspaces(), $scope, [ConfigWriterTest::jobRecord()], $withSettings);
            }
        }

        return $out;
    }

    /**
     * Check (3) of S4-E3b: with one server job the inventory is byte for
     * byte the inventory of the trunk 14c6c99 that task started from
     * (pinned in fixtures/inventory-server-job.json before the change),
     * whatever the job lists hold.
     */
    public function testWithOneServerJobTheInventoryIsTheTrunks(): void
    {
        $pinned = (string) file_get_contents(self::SERVER_JOB_PIN);
        $plain = self::serverJobInventories(static fn (array $w, string $s, array $j, bool $ws): array => Inventory::build($w, $s, [\Noiz\Relical\Paths::FILES_ROOT], null, $j, $ws));
        self::assertSame($pinned, json_encode($plain, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");

        // With the lists the inventory works out for it (every listed
        // GUID, and an empty list), and with copies of every subscription:
        // a server job takes every subscription, so nothing changes.
        $now = new \DateTimeImmutable('2026-11-16T10:00:00Z');
        $copies = ['j1' => array_fill_keys(array_column(self::pinWebspaces(), 'name'), '2026-11-16T09:00:00Z')];
        foreach ([null, ['j1' => []]] as $given) {
            $listed = self::serverJobInventories(static function (array $w, string $s, array $j, bool $ws) use ($now, $given, $copies): array {
                $lists = $given ?? JobMembers::lists(JobMembers::next(JobMembers::none(), array_map([\Noiz\Relical\BackupJobRules::class, 'configEntry'], $j), $w, [], $now));
                $inventory = Inventory::build($w, $s, [\Noiz\Relical\Paths::FILES_ROOT], null, $j, $ws, $lists, $copies);
                $inventory['skipped'] = array_merge($inventory['skipped'], InventoryJobs::unreadFacts($inventory, $w, InventoryJobs::facts($j)));

                return $inventory;
            });
            self::assertSame($pinned, json_encode($listed, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");
        }
    }

    private const G17 = '6f1c2d3e-0000-4000-8000-000000000001';
    private const G18 = '6f1c2d3e-0000-4000-8000-000000000002';
    private const G19 = '6f1c2d3e-0000-4000-8000-000000000003';

    /**
     * A job record of another choice, saved by hand as root (Add a job
     * saves only the whole server in this version).
     *
     * @param list<string> $items
     * @param list<string> $except
     * @param list<string> $sources
     * @return array<string, mixed>
     */
    private static function choiceJob(string $id, string $kind, array $items = [], array $except = [], array $sources = ['files', 'db']): array
    {
        return array_replace(ConfigWriterTest::jobRecord(), [
            'id' => $id, 'name' => 'Job ' . $id, 'sources' => $sources,
            'covers' => ['kind' => $kind, 'items' => $items], 'except' => $except,
        ]);
    }

    /**
     * Three webspaces with the switch read: example.test (17, in the
     * plan-items scope, switched on), cust1.example.test (18, outside it,
     * switched off) and other.example.test (19, outside it, switched on).
     *
     * @return list<array<string, mixed>>
     */
    private static function switchWebspaces(?bool $cust1 = false): array
    {
        $fact = static fn (string $guid, ?bool $on): array => ['guid' => $guid, 'switch' => $on, 'switch_error' => $on === null ? 'Plesk gave no value' : '', 'locked' => false];

        return [
            self::webspace(['id' => 17, 'name' => 'example.test', 'plan_items' => ['relical-web']] + $fact(self::G17, true)),
            self::webspace(['id' => 18, 'name' => 'cust1.example.test', 'sys_user' => 'cust1'] + $fact(self::G18, $cust1)),
            self::webspace(['id' => 19, 'name' => 'other.example.test', 'sys_user' => 'other'] + $fact(self::G19, true)),
        ];
    }

    /**
     * The lists one inventory works out at $now from $state.
     *
     * @param list<array<string, mixed>> $jobs
     * @param list<array<string, mixed>> $webspaces
     * @param array<string, mixed>       $state
     * @return array<string, list<string>>
     */
    private static function listsOf(array $jobs, array $webspaces, array $state = [], string $now = '2026-11-16T10:00:00Z'): array
    {
        return JobMembers::lists(JobMembers::next($state === [] ? JobMembers::none() : $state, array_map([\Noiz\Relical\BackupJobRules::class, 'configEntry'], $jobs), $webspaces, [], new \DateTimeImmutable($now)));
    }

    /**
     * Check (3): a switched-on job takes only the subscription whose switch
     * is on; one in no list and outside the 0.3.0 scope is not listed at
     * all, as with no job; a server job beside it still takes every one.
     */
    public function testAJobOfAnotherChoiceTakesOnlyTheSubscriptionsOfItsList(): void
    {
        $webspaces = array_slice(self::switchWebspaces(), 0, 2);
        $switched = self::choiceJob('j2', 'switched_on');
        $lists = self::listsOf([$switched], $webspaces);
        self::assertSame(['j2' => [self::G17]], $lists);

        foreach ([true, false] as $withSettings) {
            $inventory = Inventory::build($webspaces, 'plan-items', [\Noiz\Relical\Paths::FILES_ROOT], null, [$switched], $withSettings, $lists);
            self::assertSame(['example.test'], array_column($inventory['subscriptions'], 'name'), 'cust1.example.test is in no list and outside the scope');
            self::assertSame([['id' => 'j2', 'retention' => null]], $inventory['subscriptions'][0]['jobs']);
            self::assertSame([], $inventory['skipped']);
        }

        // In the scope, a subscription no job takes is listed with jobs [].
        $all = Inventory::build($webspaces, 'all', [\Noiz\Relical\Paths::FILES_ROOT], null, [$switched], true, $lists);
        self::assertSame(['example.test', 'cust1.example.test'], array_column($all['subscriptions'], 'name'));
        self::assertSame([[['id' => 'j2', 'retention' => null]], []], array_column($all['subscriptions'], 'jobs'));

        // With a server job beside it: every subscription has j1, only the switched-on one j2.
        $both = Inventory::build($webspaces, 'plan-items', [\Noiz\Relical\Paths::FILES_ROOT], null, [$switched, ConfigWriterTest::jobRecord()], false, $lists);
        self::assertSame([['j1', 'j2'], ['j1']], array_map(static fn (array $s): array => array_column($s['jobs'], 'id'), $both['subscriptions']));

        // Without its list (the lists of another run), a job of another choice takes nothing.
        self::assertSame([], Inventory::build($webspaces, 'plan-items', [\Noiz\Relical\Paths::FILES_ROOT], null, [$switched], false)['subscriptions']);

        // Every other choice, and Except, through the same lists.
        $plans = self::choiceJob('j3', 'subscriptions', [self::G18]);
        $except = self::choiceJob('j4', 'switched_on', [], [self::G17]);
        $lists = self::listsOf([$plans, $except], self::switchWebspaces(true));
        self::assertSame(['j3' => [self::G18], 'j4' => [self::G18, self::G19]], $lists);
        $inventory = Inventory::build(self::switchWebspaces(true), 'plan-items', [\Noiz\Relical\Paths::FILES_ROOT], null, [$plans, $except], false, $lists);
        self::assertSame(['cust1.example.test', 'other.example.test'], array_column($inventory['subscriptions'], 'name'));
        self::assertSame([['j3', 'j4'], ['j4']], array_map(static fn (array $s): array => array_column($s['jobs'], 'id'), $inventory['subscriptions']));

        // The whole server with Except: every subscription but the excepted
        // one (by its list, with the hour rule), a webspace without a
        // usable GUID included; the excepted one keeps its copies readable.
        $webspaces = self::switchWebspaces();
        $webspaces[] = self::webspace(['id' => 20, 'name' => 'noguid.example.test', 'guid' => '']);
        $server = self::choiceJob('j5', 'server', [], [self::G18]);
        $lists = self::listsOf([$server], $webspaces);
        self::assertSame(['j5' => [self::G17, self::G19]], $lists);
        $copies = ['j5' => ['cust1.example.test' => '2026-11-16T09:00:00Z']];
        $inventory = Inventory::build($webspaces, 'plan-items', [\Noiz\Relical\Paths::FILES_ROOT], null, [$server], false, $lists, $copies);
        self::assertSame(['example.test', 'cust1.example.test', 'other.example.test', 'noguid.example.test'], array_column($inventory['subscriptions'], 'name'));
        self::assertSame([['j5'], [], ['j5'], ['j5']], array_map(static fn (array $s): array => array_column($s['jobs'], 'id'), $inventory['subscriptions']));
        self::assertSame(['j5'], $inventory['subscriptions'][1]['left_jobs']);
        $members = JobMembers::next(JobMembers::none(), [\Noiz\Relical\BackupJobRules::configEntry($server)], $webspaces, [], new \DateTimeImmutable('2026-11-16T10:00:00Z'));
        self::assertSame([['id' => 'j5', 'name' => 'Job j5', 'sources' => ['files', 'db'], 'left' => true]], Inventory::jobsOf([$server], 'cust1.example.test', $members, $copies));
        self::assertSame([], Inventory::jobsOf([$server], 'cust1.example.test', $members, []));
        self::assertSame(['j5'], array_column(Inventory::jobsOf([$server], 'example.test', $members, []), 'id'));
    }

    /**
     * Check (3): the files failure line of a hosted webspace outside the
     * scope follows the sources of its own jobs: a job whose list holds it
     * and ticks Website files writes it (jobs_only); a job that ticks
     * Website files but does not take it writes none; in the scope the
     * line is the 0.3.0 line, without the mark.
     */
    public function testTheFilesFailureLineFollowsTheSourcesOfTheSubscriptionsOwnJobs(): void
    {
        $webspaces = self::switchWebspaces(false);
        $webspaces[2]['home'] = '/srv/other';
        $webspaces[1]['home'] = '/srv/cust1';
        $files = self::choiceJob('j2', 'switched_on', [], [], ['files', 'db']);
        $db = self::choiceJob('j3', 'subscriptions', [self::G18], [], ['db']);
        $jobs = [$files, $db];
        $lists = self::listsOf($jobs, $webspaces);

        $inventory = Inventory::build($webspaces, 'plan-items', [\Noiz\Relical\Paths::FILES_ROOT], null, $jobs, true, $lists);
        self::assertSame(['example.test', 'cust1.example.test', 'other.example.test'], array_column($inventory['subscriptions'], 'name'));
        self::assertSame([
            ['name' => 'other.example.test', 'reason' => 'website files: not backed up: the home directory "/srv/other" is not /var/www/vhosts/other.example.test', 'invalid' => true, 'jobs_only' => true],
        ], $inventory['skipped'], 'cust1.example.test is taken only by a Databases job');

        // In the scope the line is 0.3.0's, without the mark.
        $webspaces[0]['home'] = '/srv/example';
        $in = Inventory::build($webspaces, 'plan-items', [\Noiz\Relical\Paths::FILES_ROOT], null, $jobs, true, $lists);
        self::assertArrayNotHasKey('jobs_only', $in['skipped'][0]);
        self::assertSame('example.test', $in['skipped'][0]['name']);
    }

    /**
     * Check (7): a leaver outside the 0.3.0 scope whose copies
     * jobs-copied.json names is listed for reads with features [], jobs []
     * and left_jobs; one in the scope carries left_jobs beside its other
     * keys; a job's own members are never left, and the jobs lists are
     * the same with or without the copies file. What the 0.3.0 runs and
     * report read is unchanged: they leave out a subscription listed only
     * for its jobs (features [], archive null) and every line about it,
     * and the lines are the same.
     */
    public function testALeaverIsListedForReadsWithLeftJobsAndNeverInJobs(): void
    {
        $webspaces = self::switchWebspaces(false);
        $switched = self::choiceJob('j2', 'switched_on');
        $jobs = [$switched, ConfigWriterTest::jobRecord()];
        $lists = self::listsOf($jobs, $webspaces);
        self::assertSame([self::G17, self::G19], $lists['j2']);
        $copies = ['j2' => ['example.test' => '2026-11-16T09:00:00Z', 'cust1.example.test' => '2026-11-15T09:00:00.123456789+02:00', 'other.example.test' => '2026-11-16T09:00:00Z'], 'j7' => ['cust1.example.test' => '2026-11-01T00:00:00Z']];

        foreach (['plan-items', 'all'] as $scope) {
            $without = Inventory::build($webspaces, $scope, [\Noiz\Relical\Paths::FILES_ROOT], null, [$switched], true, $lists);
            $with = Inventory::build($webspaces, $scope, [\Noiz\Relical\Paths::FILES_ROOT], null, [$switched], true, $lists, $copies);

            $byName = array_column($with['subscriptions'], null, 'name');
            self::assertSame(['j2'], $byName['cust1.example.test']['left_jobs'], $scope . ': j7 has no record, so it means nothing');
            self::assertSame([], $byName['cust1.example.test']['jobs']);
            self::assertArrayNotHasKey('left_jobs', $byName['example.test'], 'a member is not a leaver');
            self::assertArrayNotHasKey('left_jobs', $byName['other.example.test']);
            self::assertSame($without['skipped'], $with['skipped'], $scope . ': the lines are the same');
            foreach ($without['subscriptions'] as $subscription) {
                self::assertSame($subscription['jobs'], $byName[$subscription['name']]['jobs'], $scope . ': the jobs lists are unchanged by the copies file');
            }
            // What the 0.3.0 runs read: every entry with a 0.3.0 feature, the same in both.
            $of030 = static fn (array $inventory): array => array_values(array_map(
                static fn (array $s): array => array_diff_key($s, ['left_jobs' => true]),
                array_filter($inventory['subscriptions'], static fn (array $s): bool => $s['features'] !== [] || ($s['archive'] ?? null) !== null)
            ));
            self::assertSame($of030($without), $of030($with), $scope);
        }

        // Outside the scope it is listed only for reads, with its full entry.
        $with = Inventory::build($webspaces, 'plan-items', [\Noiz\Relical\Paths::FILES_ROOT], null, [$switched], true, $lists, $copies);
        $without = Inventory::build($webspaces, 'plan-items', [\Noiz\Relical\Paths::FILES_ROOT], null, [$switched], true, $lists);
        self::assertSame(['example.test', 'other.example.test'], array_column($without['subscriptions'], 'name'));
        self::assertSame(['example.test', 'cust1.example.test', 'other.example.test'], array_column($with['subscriptions'], 'name'));
        $leaver = $with['subscriptions'][1];
        self::assertSame([[], [], ['j2']], [$leaver['features'], $leaver['jobs'], $leaver['left_jobs']]);
        self::assertSame(['/var/www/vhosts/cust1.example.test'], $leaver['files']);
        self::assertSame('cust1', $leaver['sys_user']);
        self::assertSame(['jobs', 'left_jobs'], array_slice(array_keys($leaver), -2));

        // In the scope it carries left_jobs beside its features.
        $webspaces[1]['plan_items'] = ['relical-web'];
        $in = Inventory::build($webspaces, 'plan-items', [\Noiz\Relical\Paths::FILES_ROOT], null, [$switched], true, $lists, $copies);
        self::assertSame(['files', 'db'], $in['subscriptions'][1]['features']);
        self::assertSame(['j2'], $in['subscriptions'][1]['left_jobs']);

        // A server job is never left: it takes every subscription.
        $server = Inventory::build($webspaces, 'plan-items', [\Noiz\Relical\Paths::FILES_ROOT], null, [ConfigWriterTest::jobRecord()], true, [], ['j1' => ['cust1.example.test' => '2026-11-16T09:00:00Z']]);
        foreach ($server['subscriptions'] as $subscription) {
            self::assertArrayNotHasKey('left_jobs', $subscription);
        }

        // A leaver whose website files cannot be read is still listed for reads, without a line.
        $broken = self::switchWebspaces(false);
        $broken[1]['home'] = '/srv/cust1';
        $readOnly = Inventory::build($broken, 'plan-items', [\Noiz\Relical\Paths::FILES_ROOT], null, [$switched], true, $lists, $copies);
        self::assertSame(['example.test', 'cust1.example.test', 'other.example.test'], array_column($readOnly['subscriptions'], 'name'));
        self::assertSame([], $readOnly['skipped']);
    }

    /**
     * Check (7) with the archive: a leaver outside the scope with nothing
     * to archive is listed with archive null, so the core leaves it out
     * of the 0.3.0 runs; without the copies it is not listed.
     */
    public function testALeaverWithTheArchivePassIsListedWithArchiveNull(): void
    {
        $webspaces = self::switchWebspaces(false);
        foreach ($webspaces as $i => $webspace) {
            $webspaces[$i] += ['status' => 0, 'owner' => ['id' => '5', 'login' => 'cust1', 'type' => 'customer'], 'owner_error' => '',
                'domains' => [['id' => $webspace['id'], 'name' => $webspace['name'], 'guid' => $webspace['guid'], 'status' => 0, 'main' => true, 'mail' => true]]];
        }
        $archive = new ArchiveSettings(EffectiveSettings::fromSettings(new Settings(static fn (string $name, ?string $default): ?string => $default)));
        $switched = self::choiceJob('j2', 'switched_on');
        $lists = self::listsOf([$switched], $webspaces);

        $without = Inventory::build($webspaces, 'plan-items', [\Noiz\Relical\Paths::FILES_ROOT], $archive, [$switched], true, $lists);
        $with = Inventory::build($webspaces, 'plan-items', [\Noiz\Relical\Paths::FILES_ROOT], $archive, [$switched], true, $lists, ['j2' => ['cust1.example.test' => '2026-11-16T09:00:00Z']]);
        self::assertSame(['example.test', 'other.example.test'], array_column($without['subscriptions'], 'name'));
        self::assertSame(['example.test', 'cust1.example.test', 'other.example.test'], array_column($with['subscriptions'], 'name'));
        self::assertNull($with['subscriptions'][1]['archive']);
        self::assertSame([], $with['subscriptions'][1]['features']);
        self::assertSame($without['skipped'], $with['skipped']);
        self::assertSame($without['domains_off'], $with['domains_off']);
    }

    /**
     * Check (8) and PART 2: an unread fact a job needs gives one
     * informational line per subscription and fact, marked jobs_only, only
     * for a subscription listed with a job; the 0.3.0 view is unchanged.
     */
    public function testAnUnreadFactGivesJobsOnlyLinesOnlyForASubscriptionListedWithAJob(): void
    {
        $webspaces = self::switchWebspaces(null);
        $switched = self::choiceJob('j2', 'switched_on');
        $state = ['version' => 1, 'jobs' => ['j2' => ['members' => [self::G18 => ['name' => 'cust1.example.test', 'locked' => false, 'missed' => null]]]]];
        $lists = self::listsOf([$switched], $webspaces, $state);
        self::assertSame([self::G17, self::G18, self::G19], $lists['j2'], 'unknown keeps the member');

        $facts = InventoryJobs::facts([$switched]);
        self::assertSame([PleskSource::FACT_SWITCH], $facts);
        $inventory = Inventory::build($webspaces, 'all', [\Noiz\Relical\Paths::FILES_ROOT], null, [$switched], true, $lists);
        self::assertSame([[
            'name' => 'cust1.example.test',
            'reason' => 'Backup with Relical: Plesk did not report it (Plesk gave no value); the jobs that need it keep this subscription as they had it',
            'jobs_only' => true,
        ]], InventoryJobs::unreadFacts($inventory, $webspaces, $facts));

        // Not a member: listed by the scope with no job, so no line; not listed at all, no line.
        $none = self::listsOf([$switched], $webspaces);
        self::assertSame([self::G17, self::G19], $none['j2']);
        foreach (['all', 'plan-items'] as $scope) {
            $listed = Inventory::build($webspaces, $scope, [\Noiz\Relical\Paths::FILES_ROOT], null, [$switched], true, $none);
            self::assertSame([], InventoryJobs::unreadFacts($listed, $webspaces, $facts), $scope);
        }

        // Every fact, each with its own words, in PleskSource's order.
        $all = $webspaces;
        $all[1] += ['main_plan' => null, 'main_plan_error' => 'the plan list failed', 'owner_guid' => null, 'reseller' => null, 'owner_facts_error' => 'the customer read failed'];
        $three = InventoryJobs::unreadFacts($inventory, $all, [PleskSource::FACT_SWITCH, PleskSource::FACT_PLANS, PleskSource::FACT_OWNERS]);
        self::assertSame([
            'Backup with Relical: Plesk did not report it (Plesk gave no value); the jobs that need it keep this subscription as they had it',
            'service plan: Plesk did not report it (the plan list failed); the jobs that need it keep this subscription as they had it',
            'customer or reseller: Plesk did not report it (the customer read failed); the jobs that need it keep this subscription as they had it',
        ], array_column($three, 'reason'));
        self::assertSame([], InventoryJobs::unreadFacts($inventory, $all, []), 'a fact no job needs gives no line');
    }

    /**
     * PART 2: the facts asked of Plesk are exactly what the jobs' choices
     * need, in PleskSource's order; none for server jobs or none at all,
     * so the requests stay 0.3.0's (PleskSourceTest pins the requests).
     */
    public function testTheFactsAskedArePreciselyWhatTheJobsNeed(): void
    {
        self::assertSame([], InventoryJobs::facts([]));
        self::assertSame([], InventoryJobs::facts([ConfigWriterTest::jobRecord()]));
        self::assertSame([], InventoryJobs::facts([self::choiceJob('j2', 'subscriptions', [self::G17])]), 'the GUID is always read');
        self::assertSame([], InventoryJobs::facts([self::choiceJob('j2', 'server', [], [self::G17])]), 'Except needs only the GUID');
        self::assertSame([PleskSource::FACT_SWITCH], InventoryJobs::facts([self::choiceJob('j2', 'switched_on')]));
        self::assertSame([PleskSource::FACT_PLANS], InventoryJobs::facts([self::choiceJob('j2', 'plans', [self::G17])]));
        self::assertSame([PleskSource::FACT_OWNERS], InventoryJobs::facts([self::choiceJob('j2', 'clients', [self::G17])]));
        self::assertSame(
            [PleskSource::FACT_SWITCH, PleskSource::FACT_PLANS, PleskSource::FACT_OWNERS],
            InventoryJobs::facts([self::choiceJob('j4', 'clients', [self::G17]), self::choiceJob('j3', 'plans', [self::G17]), self::choiceJob('j2', 'switched_on'), ConfigWriterTest::jobRecord()])
        );
    }

    /**
     * Check (5): jobsOf lists the server jobs, the jobs whose list holds
     * the subscription now, and the jobs it left whose copies of it
     * jobs-copied.json names, the last marked left; a job neither holds
     * is not listed. A lists file that cannot be read lists the jobs that
     * hold its copies, none marked left; a copies file that cannot be
     * read lists the jobs that take it now.
     */
    public function testJobsOfListsTheJobsThatTakeTheSubscriptionAndTheJobsItLeft(): void
    {
        $jobs = [self::choiceJob('j4', 'plans', [self::G17]), self::choiceJob('j2', 'switched_on'), ConfigWriterTest::jobRecord(), self::choiceJob('j3', 'subscriptions', [self::G19])];
        $members = ['version' => 1, 'jobs' => [
            'j2' => ['members' => [self::G17 => ['name' => 'example.test', 'locked' => false, 'missed' => '2026-11-16T09:30:00Z']]],
            'j3' => ['members' => []],
            'j4' => ['members' => []],
        ]];
        $copies = ['j2' => ['example.test' => 't'], 'j3' => ['example.test' => 't', 'cust1.example.test' => 't'], 'j9' => ['example.test' => 't']];

        $row = static fn (string $id, bool $left): array => ['id' => $id, 'name' => $id === 'j1' ? ConfigWriterTest::jobRecord()['name'] : 'Job ' . $id, 'sources' => ['files', 'db'], 'left' => $left];
        self::assertSame([$row('j1', false), $row('j2', false), $row('j3', true)], Inventory::jobsOf($jobs, 'example.test', $members, $copies));
        self::assertSame([$row('j1', false), $row('j3', true)], Inventory::jobsOf($jobs, 'cust1.example.test', $members, $copies));
        self::assertSame([$row('j1', false)], Inventory::jobsOf($jobs, 'other.example.test', $members, $copies));
        self::assertSame([$row('j1', false), $row('j2', false), $row('j3', false)], Inventory::jobsOf($jobs, 'example.test', null, $copies), 'lists unreadable: none marked left');
        self::assertSame([$row('j1', false), $row('j2', false)], Inventory::jobsOf($jobs, 'example.test', $members, null), 'copies unreadable: the jobs that take it now');
        self::assertSame([$row('j1', false)], Inventory::jobsOf($jobs, 'example.test', null, null));

        // The ids the restore pages may read are the inventory's jobs and left_jobs.
        $webspaces = self::switchWebspaces(false);
        $inventory = Inventory::build($webspaces, 'plan-items', [\Noiz\Relical\Paths::FILES_ROOT], null, $jobs, false, JobMembers::lists($members), $copies);
        foreach ($inventory['subscriptions'] as $subscription) {
            $ids = array_merge(array_column($subscription['jobs'], 'id'), $subscription['left_jobs'] ?? []);
            sort($ids);
            self::assertSame($ids, array_column(Inventory::jobsOf($jobs, $subscription['name'], $members, $copies), 'id'), $subscription['name']);
        }
    }

    private string $dir = '';

    protected function tearDown(): void
    {
        if ($this->dir === '' || !is_dir($this->dir)) {
            return;
        }
        $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->dir, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($it as $file) {
            $file->isDir() && !$file->isLink() ? rmdir($file->getPathname()) : unlink($file->getPathname());
        }
        rmdir($this->dir);
    }

    /**
     * Check (6): with no job record the inventory's job step reads, locks
     * and writes nothing and makes no folder: no job-members.json, no lock
     * file, and jobs-copied.json is not read (a broken one gives no
     * line). With a record it keeps the lists under the lock and reads
     * the copies; a broken copies file gives one informational line.
     */
    public function testWithNoJobRecordTheJobStepMakesNoFileAndNoLock(): void
    {
        $this->dir = sys_get_temp_dir() . '/relical-inventory-jobs-' . bin2hex(random_bytes(6));
        mkdir($this->dir, 0700);
        $state = $this->dir . '/state';
        $members = $state . '/job-members.json';
        $lock = $state . '/job-members.lock';
        $copies = $this->dir . '/jobs-copied.json';
        file_put_contents($copies, 'not JSON');
        $now = new \DateTimeImmutable('2026-11-16T10:00:00Z');

        self::assertSame(['lists' => [], 'copies' => [], 'skipped' => []], InventoryJobs::lists([], self::switchWebspaces(), [], $now, $members, $lock, $copies));
        self::assertFileDoesNotExist($state, 'no folder, no file, no lock');

        $out = InventoryJobs::lists([self::choiceJob('j2', 'switched_on')], self::switchWebspaces(), [], $now, $members, $lock, $copies);
        self::assertSame(['j2' => [self::G17, self::G19]], $out['lists']);
        self::assertSame([], $out['copies']);
        self::assertSame([['name' => '', 'reason' => 'backup jobs: ' . $copies . ' cannot be read (it is not valid JSON); this run lists no subscription for the copies of a job it left']], $out['skipped']);
        self::assertFileExists($members);
        self::assertFileExists($lock);
        self::assertSame(0600, fileperms($members) & 0777);

        file_put_contents($copies, '{"j2": {"cust1.example.test": "2026-11-16T09:00:00.5+02:00"}}');
        $out = InventoryJobs::lists([self::choiceJob('j2', 'switched_on')], self::switchWebspaces(), [], $now, $members, $lock, $copies);
        self::assertSame(['j2' => ['cust1.example.test' => '2026-11-16T09:00:00.5+02:00']], $out['copies']);
        self::assertSame([], $out['skipped']);

        // A broken lists file: the choices alone, the file left as it is, one line.
        file_put_contents($members, '{"version": 2}');
        $out = InventoryJobs::lists([self::choiceJob('j2', 'switched_on')], self::switchWebspaces(), [], $now, $members, $lock, $copies);
        self::assertSame(['j2' => [self::G17, self::G19]], $out['lists']);
        self::assertSame('{"version": 2}', file_get_contents($members));
        self::assertCount(1, $out['skipped']);
        self::assertArrayNotHasKey('invalid', $out['skipped'][0]);
    }

    /**
     * The restore pages' readers: a readable lists file and a readable
     * copies file come back exactly as JobMembers::read() and readCopies()
     * give them, so jobsOf marks a job left; a lists file that cannot be
     * read is null (none marked left), never an empty list, and a copies
     * file that cannot be read is null too.
     */
    public function testTheRestoreReadersGiveTheFilesAsTheyAreAndNullWhenBroken(): void
    {
        $this->dir = sys_get_temp_dir() . '/relical-inventory-jobs-' . bin2hex(random_bytes(6));
        mkdir($this->dir, 0700);
        $membersPath = $this->dir . '/job-members.json';
        $copiesPath = $this->dir . '/jobs-copied.json';
        $state = ['version' => 1, 'jobs' => [
            'j2' => ['members' => [self::G17 => ['name' => 'example.test', 'locked' => false, 'missed' => null]]],
            'j3' => ['members' => []],
        ]];
        file_put_contents($membersPath, JobMembers::encode($state));
        file_put_contents($copiesPath, '{"j2": {"example.test": "2026-11-16T09:00:00Z"}, "j3": {"example.test": "2026-11-15T09:00:00Z"}}');

        $members = InventoryJobs::readMembersForReads($membersPath);
        $copies = InventoryJobs::readCopiesForReads($copiesPath);
        self::assertSame(JobMembers::read($membersPath), $members);
        self::assertSame(self::G17, array_keys($members['jobs']['j2']['members'])[0]);
        self::assertSame([], $members['jobs']['j3']['members']);
        self::assertSame(InventoryJobs::readCopies($copiesPath), $copies);
        self::assertSame(['j2' => ['example.test' => '2026-11-16T09:00:00Z'], 'j3' => ['example.test' => '2026-11-15T09:00:00Z']], $copies);

        $jobs = [self::choiceJob('j2', 'switched_on'), self::choiceJob('j3', 'subscriptions', [self::G19])];
        $row = static fn (string $id, bool $left): array => ['id' => $id, 'name' => 'Job ' . $id, 'sources' => ['files', 'db'], 'left' => $left];
        self::assertSame([$row('j2', false), $row('j3', true)], Inventory::jobsOf($jobs, 'example.test', $members, $copies), 'j3 left example.test and holds copies of it');

        // A member with no copies yet is still offered from the job that takes it.
        self::assertSame([$row('j2', false)], Inventory::jobsOf($jobs, 'example.test', $members, []));

        file_put_contents($membersPath, '{"version": 2}');
        self::assertNull(InventoryJobs::readMembersForReads($membersPath), 'a broken lists file is null, not an empty list');
        self::assertSame([$row('j2', false), $row('j3', false)], Inventory::jobsOf($jobs, 'example.test', InventoryJobs::readMembersForReads($membersPath), $copies));

        file_put_contents($copiesPath, 'not JSON');
        self::assertNull(InventoryJobs::readCopiesForReads($copiesPath));

        self::assertSame(JobMembers::none(), InventoryJobs::readMembersForReads($this->dir . '/missing.json'));
        self::assertSame([], InventoryJobs::readCopiesForReads($this->dir . '/missing-copies.json'));
    }

    /** @return iterable<string, array{string}> */
    public static function brokenCopies(): iterable
    {
        yield 'a list' => ['[]'];
        yield 'a job that is not an object' => ['{"j1": []}'];
        yield 'a time that is not a string' => ['{"j1": {"example.test": 7}}'];
    }

    /** @dataProvider brokenCopies */
    public function testACopiesFileOfAnotherShapeIsRefused(string $text): void
    {
        $this->dir = sys_get_temp_dir() . '/relical-inventory-jobs-' . bin2hex(random_bytes(6));
        mkdir($this->dir, 0700);
        self::assertSame([], InventoryJobs::readCopies($this->dir . '/missing.json'));
        file_put_contents($this->dir . '/c.json', $text);
        self::assertNull(InventoryJobs::readCopiesForReads($this->dir . '/c.json'));
        $this->expectException(\RuntimeException::class);
        InventoryJobs::readCopies($this->dir . '/c.json');
    }

    public function testInventoryPhpReadsTheJobsAndWhetherThe030SettingsAreSaved(): void
    {
        $script = (string) file_get_contents(__DIR__ . '/../plib/scripts/inventory.php');

        self::assertStringContainsString('$jobs = BackupJobStore::fromPlesk()->all();', $script);
        self::assertStringContainsString('$destinations = DestinationStore::fromPlesk()->all();', $script);
        self::assertStringContainsString('), $jobs, ConfigWriter::usesSettingsScope($settings->configInput(), $destinationsError === null ? $destinations : null, $jobsError === null ? $jobs : null), $jobLists[\'lists\'], $jobLists[\'copies\']);', $script);

        // S4-E3b: the records are read before Plesk, which is asked only
        // the facts they need; the lists are worked out (under their lock,
        // with the clock) before build(), from the webspaces and the notes
        // of the webspace read; their lines and the unread facts' follow.
        $order = array_map(static fn (string $needle): int|false => strpos($script, $needle), [
            '$jobs = BackupJobStore::fromPlesk()->all();',
            '$facts = InventoryJobs::facts($jobs);',
            '$webspaces = $source->webspaces($scope, $facts);',
            '[$webspaces, $nextKnown] = Inventory::trackRenames($known, $webspaces);',
            "\$jobLists = InventoryJobs::lists(\$jobs, \$webspaces, \$source->notes(), new DateTimeImmutable('now', new DateTimeZone('UTC')));",
            '$inventory = Inventory::build(',
            "\$inventory['skipped'] = array_merge(\$inventory['skipped'], \$jobLists['skipped'], InventoryJobs::unreadFacts(\$inventory, \$webspaces, \$facts));",
            '$inventory = Inventory::withSettings(',
        ]);
        foreach ($order as $i => $at) {
            self::assertIsInt($at, 'line ' . $i);
            if ($i > 0) {
                self::assertGreaterThan($order[$i - 1], $at, 'line ' . $i);
            }
        }
        self::assertSame(1, substr_count($script, '->webspaces('));
        self::assertSame(1, substr_count($script, '= InventoryJobs::lists('));
        self::assertStringContainsString("Inventory::failure('', 'destinations: the destination records cannot be read: ' . \$destinationsError)", $script);
        self::assertStringContainsString("Inventory::failure('', 'backup jobs: the job records cannot be read: ' . \$jobsError)", $script);
    }
}
