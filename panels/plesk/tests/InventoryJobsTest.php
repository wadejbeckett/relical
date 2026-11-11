<?php

declare(strict_types=1);

namespace Noiz\Relical\Tests;

use Noiz\Relical\ArchiveSettings;
use Noiz\Relical\DomainSettings;
use Noiz\Relical\EffectiveSettings;
use Noiz\Relical\Inventory;
use Noiz\Relical\Settings;
use PHPUnit\Framework\TestCase;

/**
 * The inventory's job lists (contract 0.4.0, "Jobs per subscription in the
 * inventory"): every subscription the job covers lists it, with or without
 * 0.3.0 settings; without them the 0.3.0 scope covers nothing, so the
 * always-enabled 0.3.0 timers back up nothing.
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

    public function testWithoutSettingsAndWithoutJobsNothingIsBackedUp(): void
    {
        $inventory = Inventory::build(self::webspaces(), 'all', [\Noiz\Relical\Paths::FILES_ROOT], null, [], false);

        self::assertSame([], $inventory['subscriptions']);
        self::assertSame([], $inventory['server']['features']);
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
     * Without 0.3.0 settings nothing archives: a domain switched on (by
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
        self::assertStringContainsString('), $jobs, ConfigWriter::hasSettings($settings->configInput()));', $script);
        self::assertStringContainsString("Inventory::failure('', 'backup jobs: the job records cannot be read: ' . \$jobsError)", $script);
    }
}
