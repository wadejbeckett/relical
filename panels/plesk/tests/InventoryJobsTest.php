<?php

declare(strict_types=1);

namespace Noiz\Relical\Tests;

use Noiz\Relical\ArchiveSettings;
use Noiz\Relical\ConfigWriter;
use Noiz\Relical\DomainSettings;
use Noiz\Relical\EffectiveSettings;
use Noiz\Relical\Inventory;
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
                array_column(Inventory::jobsOf(self::jobs(), $subscription['name']), 'id'),
                $subscription['name']
            );
        }
        self::assertSame([['id' => 'j1', 'name' => self::jobs()[0]['name'], 'sources' => ['files', 'db']]], Inventory::jobsOf(self::jobs(), 'example.test'));
        self::assertSame([], Inventory::jobsOf([], 'example.test'));

        $this->expectException(\InvalidArgumentException::class);
        Inventory::jobsOf(self::jobs(), '_server');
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
            ['id' => 'j2', 'name' => 'Whole', 'sources' => ['files', 'db', 'mail']],
            ['id' => 'j3', 'name' => 'Mail', 'sources' => ['mail']],
        ], Inventory::jobsOf([$mail, $whole], 'example.test'));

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

    public function testInventoryPhpReadsTheJobsAndWhetherThe030SettingsAreSaved(): void
    {
        $script = (string) file_get_contents(__DIR__ . '/../plib/scripts/inventory.php');

        self::assertStringContainsString('$jobs = BackupJobStore::fromPlesk()->all();', $script);
        self::assertStringContainsString('$destinations = DestinationStore::fromPlesk()->all();', $script);
        self::assertStringContainsString('), $jobs, ConfigWriter::usesSettingsScope($settings->configInput(), $destinationsError === null ? $destinations : null, $jobsError === null ? $jobs : null));', $script);
        self::assertStringContainsString("Inventory::failure('', 'destinations: the destination records cannot be read: ' . \$destinationsError)", $script);
        self::assertStringContainsString("Inventory::failure('', 'backup jobs: the job records cannot be read: ' . \$jobsError)", $script);
    }
}
