<?php

declare(strict_types=1);

namespace Noiz\Relical\Tests;

use Noiz\Relical\ArchiveSettings;
use Noiz\Relical\DomainSettings;
use Noiz\Relical\EffectiveSettings;
use Noiz\Relical\Inventory;
use Noiz\Relical\Paths;
use Noiz\Relical\Settings;
use Noiz\Relical\SubscriptionSettings;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * The email archiving part of the inventory (design 8.1 step 6, contract
 * 4.2 and 4.6): the archive object per subscription, panel_status, owner,
 * the skipped lines of domains that resolve on but are not archived, and
 * domains_off.
 */
final class InventoryArchiveTest extends TestCase
{
    private const G_MAIN = '6f1c2d3e-4b5a-4c6d-8e7f-9a0b1c2d3e4f';
    private const G_SHOP = '0a1b2c3d-4e5f-4a6b-8c7d-9e0f1a2b3c4d';
    private const G_MAILONLY = '3c4d5e6f-7a8b-4c9d-8e0f-1a2b3c4d5e6f';
    private const G_NOHOST = '7d8e9f0a-1b2c-4d3e-8f4a-5b6c7d8e9f0a';
    private const G_TWIN = '4d5e6f7a-8b9c-4d0e-9f1a-2b3c4d5e6f7a';
    private const G_OLD = '5e6f7a8b-9c0d-4e1f-8a2b-3c4d5e6f7a8b';
    private const G_BROKEN = '8e9f0a1b-2c3d-4e4f-9a5b-6c7d8e9f0a1b';
    private const G_OTHER = '9f0a1b2c-3d4e-4f5a-8b6c-7d8e9f0a1b2c';

    private const FIXTURES = __DIR__ . '/fixtures/contract/';

    /** @param array<string, string> $global stored pm_Settings */
    private static function effective(array $global = []): EffectiveSettings
    {
        return EffectiveSettings::fromSettings(new Settings(static fn (string $name, ?string $default): ?string => $global[$name] ?? $default));
    }

    /**
     * @param array<string, mixed> $override
     * @return array<string, mixed> a webspace without hosting, owned by cust1, with its main domain only
     */
    private static function ws(int $id, string $name, string $guid, array $override = []): array
    {
        return array_merge([
            'id' => $id,
            'name' => $name,
            'sys_user' => '',
            'uid' => null,
            'gid' => null,
            'home' => '',
            'mail_domains' => [$name],
            'databases' => [],
            'plan_items' => ['relical-mail'],
            'guid' => $guid,
            'status' => 0,
            'owner' => ['id' => '5', 'login' => 'cust1', 'type' => 'customer'],
            'owner_error' => '',
            'domains' => [['id' => $id, 'name' => $name, 'guid' => $guid, 'status' => 0, 'main' => true, 'mail' => true]],
        ], $override);
    }

    /**
     * @param array<string, mixed> $values
     * @return array<string, mixed> a domain record written under account 5
     */
    private static function record(string $guid, array $values, string $account = '5'): array
    {
        $r = DomainSettings::blank($guid);
        $r['rev'] = 1;
        $r['account_id'] = $account;
        foreach ($values as $section => $set) {
            $r[$section] = array_replace($r[$section], $set);
        }

        return $r;
    }

    /**
     * @param array<string, array<string, mixed>> $records
     * @param array<string, array<string, mixed>> $docs
     */
    private static function settings(array $records = [], array $docs = [], array $global = []): ArchiveSettings
    {
        return new ArchiveSettings(self::effective($global), $docs, [], null, $records);
    }

    /** @return array<string, mixed> */
    private static function fixture(string $file): array
    {
        return json_decode((string) file_get_contents(self::FIXTURES . $file), true, 512, JSON_THROW_ON_ERROR);
    }

    /**
     * Acceptance of task E4: the contract's sample server, as PleskSource
     * reports it and with the settings files the contract shows, builds
     * into inventory.json.
     *
     * One difference is kept on purpose. inventory.json gives
     * nohost.example.test the features ["mail", "db"] and old.example.test
     * ["mail"], which only scope all gives since relical-mail stopped
     * giving mail, while example.test's ["files", "db"] and the
     * archive-only subscriptions need scope plan-items; no server has both
     * scopes. The build is made in scope plan-items, so those two
     * subscriptions come out with ["db"] and []; every other key of the
     * document is equal.
     */
    public function testTheContractInventoryIsTheBuildOfItsInput(): void
    {
        $webspaces = [
            self::ws(17, 'example.test', self::G_MAIN, [
                'sys_user' => 'u17', 'uid' => 10017, 'gid' => 1004, 'home' => '/var/www/vhosts/example.test',
                'mail_domains' => ['example.test', 'shop.example.test'],
                'databases' => [['type' => 'mysql', 'name' => 'example_wp', 'local' => true]],
                'plan_items' => ['relical-mail', 'relical-web'],
                'domains' => [
                    ['id' => 17, 'name' => 'example.test', 'guid' => self::G_MAIN, 'status' => 0, 'main' => true, 'mail' => true],
                    ['id' => 23, 'name' => 'shop.example.test', 'guid' => self::G_SHOP, 'status' => 0, 'main' => false, 'mail' => true],
                ],
            ]),
            self::ws(30, 'mailonly.example.test', self::G_MAILONLY, ['owner' => ['id' => '6', 'login' => 'cust2', 'type' => 'customer']]),
            self::ws(31, 'nohost.example.test', self::G_NOHOST, [
                'databases' => [['type' => 'mysql', 'name' => 'nohost_shop', 'local' => true]],
                'plan_items' => ['relical-mail', 'relical-web'],
                'owner' => ['id' => '8', 'login' => 'cust4', 'type' => 'customer'],
            ]),
            self::ws(34, 'twin.example.test', self::G_TWIN, ['owner' => ['id' => '6', 'login' => 'cust2', 'type' => 'customer']]),
            self::ws(41, 'old.example.test', self::G_OLD, ['owner' => ['id' => '7', 'login' => 'cust3', 'type' => 'customer']]),
        ];
        $shop = DomainSettings::decode((string) file_get_contents(self::FIXTURES . 'domain-settings.json'), self::G_SHOP);
        $records = [
            self::G_SHOP => $shop,
            self::G_NOHOST => self::record(self::G_NOHOST, ['admin' => ['archive' => 'off']], '8'),
        ];
        $mailonly = SubscriptionSettings::blank('30');
        $mailonly['admin']['mode'] = 'copy-delete';
        $docs = [
            '17' => SubscriptionSettings::decode((string) file_get_contents(self::FIXTURES . 'subscription-settings.json'), '17'),
            '30' => $mailonly,
        ];
        // What PleskSource reports for a webspace it read but whose plan
        // items it could not, with the GUIDs of its domains and their
        // names (PleskSource::domainNames()).
        $notes = [[
            'name' => 'broken.example.test',
            'reason' => 'left out of the backup: Plesk could not report its plan items (the panel did not answer)',
            'invalid' => true,
            'id' => '33',
            'guids' => [self::G_BROKEN],
        ]];

        $effective = self::effective();
        $inventory = Inventory::build($webspaces, 'plan-items', ['/var/www/vhosts'], new ArchiveSettings($effective, $docs, [], null, $records));
        $inventory = Inventory::withSettings($inventory, $docs, [], null, $effective);
        $inventory = Inventory::withNotes($inventory, $notes, [self::G_BROKEN => 'broken.example.test']);

        $want = self::fixture('inventory.json');
        $want['subscriptions'][2]['features'] = ['db'];
        $want['subscriptions'][4]['features'] = [];
        self::assertSame(['nohost.example.test', 'old.example.test'], [$want['subscriptions'][2]['name'], $want['subscriptions'][4]['name']]);
        self::assertSame(json_encode($want, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES), json_encode($inventory, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
    }

    public function testAPlanWithOnlyTheMailItemEmitsAnArchiveOnlySubscription(): void
    {
        $inventory = Inventory::build([self::ws(30, 'mailonly.example.test', self::G_MAILONLY)], 'plan-items', ['/var/www/vhosts'], self::settings());

        self::assertCount(1, $inventory['subscriptions']);
        $s = $inventory['subscriptions'][0];
        self::assertSame([], $s['features']);
        self::assertSame('active', $s['panel_status']);
        self::assertSame(['id' => '5', 'login' => 'cust1', 'type' => 'customer'], $s['owner']);
        self::assertSame(
            ['mode' => 'copy', 'age_days' => 365, 'keep_flagged' => true, 'interval_hours' => 24, 'destination' => '', 'single_copy_ack' => false],
            array_diff_key($s['archive'], ['domains' => true])
        );
        self::assertSame([['id' => '30', 'guid' => self::G_MAILONLY, 'name' => 'mailonly.example.test', 'state' => 'active', 'enabled_by' => ['plan'], 'frozen_by' => []]], $s['archive']['domains']);
        self::assertSame([], $inventory['skipped']);
        self::assertSame([], $inventory['domains_off']);
    }

    public function testTheMailItemOnlySwitchesOnTheMainDomain(): void
    {
        $w = self::ws(17, 'example.test', self::G_MAIN, [
            'mail_domains' => ['example.test', 'shop.example.test'],
            'domains' => [
                ['id' => 17, 'name' => 'example.test', 'guid' => self::G_MAIN, 'status' => 0, 'main' => true, 'mail' => true],
                ['id' => 23, 'name' => 'shop.example.test', 'guid' => self::G_SHOP, 'status' => 0, 'main' => false, 'mail' => true],
            ],
        ]);

        $inventory = Inventory::build([$w], 'plan-items', ['/var/www/vhosts'], self::settings());

        self::assertSame([self::G_MAIN], array_column($inventory['subscriptions'][0]['archive']['domains'], 'guid'));
        self::assertSame([['guid' => self::G_SHOP, 'name' => 'shop.example.test', 'off_by' => []]], $inventory['domains_off']);
    }

    /** Scope all never switches archiving on: the plan item is not read as row 6. */
    public function testScopeAllNeverArchivesByThePlan(): void
    {
        $inventory = Inventory::build([self::ws(30, 'mailonly.example.test', self::G_MAILONLY)], 'all', ['/var/www/vhosts'], self::settings());

        self::assertSame(['mail'], $inventory['subscriptions'][0]['features']);
        self::assertNull($inventory['subscriptions'][0]['archive']);
        self::assertSame([['guid' => self::G_MAILONLY, 'name' => 'mailonly.example.test', 'off_by' => []]], $inventory['domains_off']);
    }

    /** @return iterable<string, array{0: string}> */
    public static function scopes(): iterable
    {
        yield 'scope all' => ['all'];
        yield 'scope plan-items' => ['plan-items'];
    }

    /**
     * A domain the control interface switched on is archived though the
     * subscription has no web hosting and nothing to back up.
     *
     * @dataProvider scopes
     */
    public function testAnApiEnabledDomainOfASubscriptionWithoutHostingIsEmitted(string $scope): void
    {
        $w = self::ws(30, 'mailonly.example.test', self::G_MAILONLY, ['plan_items' => []]);

        $inventory = Inventory::build([$w], $scope, ['/var/www/vhosts'], self::settings([self::G_MAILONLY => self::record(self::G_MAILONLY, ['api' => ['archive' => 'on']])]));

        $s = $inventory['subscriptions'][0];
        self::assertSame($scope === 'all' ? ['mail'] : [], $s['features']);
        self::assertSame(['api'], $s['archive']['domains'][0]['enabled_by']);
    }

    public function testASubscriptionWithNothingOnIsOmitted(): void
    {
        $inventory = Inventory::build([self::ws(30, 'mailonly.example.test', self::G_MAILONLY, ['plan_items' => ['other-item']])], 'plan-items', ['/var/www/vhosts'], self::settings());

        self::assertSame([], $inventory['subscriptions']);
        self::assertSame([], $inventory['skipped']);
        self::assertSame([['guid' => self::G_MAILONLY, 'name' => 'mailonly.example.test', 'off_by' => []]], $inventory['domains_off'], 'its live domain is still listed');
    }

    /**
     * A subscription the 0.3.0 scope covers for its email archive only
     * (relical-mail, no relical-web) whose hosted webspace has a website
     * problem got no files failure under 0.3.0. A job that covers it and
     * ticks Website files gets the failure line, marked "jobs_only": true,
     * so the 0.3.0 runs, which still archive its mail, leave the line to
     * the job. When the 0.3.0 scope wants the files too (relical-web) the
     * line is 0.3.0's own and carries no mark.
     */
    public function testAFilesFailureOnlyAJobWantsIsMarkedJobsOnly(): void
    {
        $broken = ['sys_user' => 'u17', 'uid' => 10017, 'gid' => 1004, 'home' => '/home/example.test'];
        $archiveOnly = self::ws(17, 'example.test', self::G_MAIN, $broken + ['plan_items' => ['relical-mail']]);
        $files = static fn (array $inventory): array => array_values(array_filter($inventory['skipped'], static fn (array $line): bool => str_starts_with($line['reason'], 'website files: not backed up: ')));

        $none = Inventory::build([$archiveOnly], 'plan-items', ['/var/www/vhosts'], self::settings());
        self::assertSame([], $files($none), 'without a job, as in 0.3.0');

        $withJob = Inventory::build([$archiveOnly], 'plan-items', ['/var/www/vhosts'], self::settings(), [ConfigWriterTest::jobRecord()]);
        self::assertSame([], $withJob['subscriptions'][0]['features']);
        self::assertNotNull($withJob['subscriptions'][0]['archive']);
        self::assertSame([[
            'name' => 'example.test',
            'reason' => 'website files: not backed up: the home directory "/home/example.test" is not /var/www/vhosts/example.test',
            'invalid' => true,
            'jobs_only' => true,
        ]], $files($withJob));

        $web = self::ws(17, 'example.test', self::G_MAIN, $broken + ['plan_items' => ['relical-mail', 'relical-web']]);
        $own = $files(Inventory::build([$web], 'plan-items', ['/var/www/vhosts'], self::settings(), [ConfigWriterTest::jobRecord()]));
        self::assertCount(1, $own);
        self::assertArrayNotHasKey('jobs_only', $own[0], 'the 0.3.0 scope wants the files');
    }

    /**
     * A website problem drops only the website files: the archive of a
     * hosted subscription whose home is wrong is kept.
     */
    public function testAWebsiteProblemNeverDropsTheArchive(): void
    {
        $w = self::ws(17, 'example.test', self::G_MAIN, ['sys_user' => 'u17', 'uid' => 10017, 'gid' => 1004, 'home' => '/home/example.test', 'plan_items' => ['relical-mail', 'relical-web']]);

        $inventory = Inventory::build([$w], 'plan-items', ['/var/www/vhosts'], self::settings());

        $s = $inventory['subscriptions'][0];
        self::assertSame([], $s['features']);
        self::assertSame([self::G_MAIN], array_column($s['archive']['domains'], 'guid'));
        self::assertSame('website files: not backed up: the home directory "/home/example.test" is not /var/www/vhosts/example.test', $inventory['skipped'][0]['reason']);
    }

    /**
     * A domain switched on without mail service is left out of the archive
     * with its own line naming its GUID (so it is not held), and the
     * subscription's other domains stay archived.
     */
    public function testASwitchedOnDomainWithoutMailServiceIsLeftOutWithItsLine(): void
    {
        $w = self::ws(17, 'example.test', self::G_MAIN, [
            'mail_domains' => ['example.test'],
            'domains' => [
                ['id' => 17, 'name' => 'example.test', 'guid' => self::G_MAIN, 'status' => 0, 'main' => true, 'mail' => true],
                ['id' => 23, 'name' => 'shop.example.test', 'guid' => self::G_SHOP, 'status' => 0, 'main' => false, 'mail' => false],
                ['id' => 24, 'name' => 'blog.example.test', 'guid' => self::G_OTHER, 'status' => 0, 'main' => false, 'mail' => null],
            ],
        ]);
        $records = [
            self::G_SHOP => self::record(self::G_SHOP, ['admin' => ['archive' => 'on']]),
            self::G_OTHER => self::record(self::G_OTHER, ['api' => ['archive' => 'on']]),
        ];

        $inventory = Inventory::build([$w], 'plan-items', ['/var/www/vhosts'], self::settings($records));

        self::assertSame([self::G_MAIN], array_column($inventory['subscriptions'][0]['archive']['domains'], 'guid'));
        self::assertSame([
            ['name' => 'shop.example.test', 'reason' => 'email archiving: not run: archiving is on but the domain has no mail service', 'id' => '17', 'guids' => [self::G_SHOP]],
            ['name' => 'blog.example.test', 'reason' => 'email archiving: not run: archiving is on but Plesk did not report whether the domain has mail service', 'invalid' => true, 'id' => '17', 'guids' => [self::G_OTHER]],
        ], $inventory['skipped']);
        self::assertSame([self::G_SHOP, self::G_OTHER], array_column($inventory['domains_off'], 'guid'));
    }

    /**
     * A mail domain the build drops (here the name of another
     * subscription) is not archived either: its line names its GUID.
     */
    public function testADroppedMailDomainIsNotArchived(): void
    {
        $a = self::ws(17, 'example.test', self::G_MAIN, [
            'mail_domains' => ['example.test', 'other.example.test'],
            'domains' => [
                ['id' => 17, 'name' => 'example.test', 'guid' => self::G_MAIN, 'status' => 0, 'main' => true, 'mail' => true],
                ['id' => 23, 'name' => 'other.example.test', 'guid' => self::G_SHOP, 'status' => 0, 'main' => false, 'mail' => true],
            ],
        ]);
        $b = self::ws(18, 'other.example.test', self::G_OTHER, ['plan_items' => ['relical-web'], 'databases' => [['type' => 'mysql', 'name' => 'o', 'local' => true]]]);

        $inventory = Inventory::build([$a, $b], 'plan-items', ['/var/www/vhosts'], self::settings([self::G_SHOP => self::record(self::G_SHOP, ['admin' => ['archive' => 'on']])]));

        self::assertSame(['example.test'], $inventory['subscriptions'][0]['mail_domains']);
        self::assertSame([self::G_MAIN], array_column($inventory['subscriptions'][0]['archive']['domains'], 'guid'));
        self::assertContains(
            ['name' => 'other.example.test', 'reason' => 'email archiving: not run: archiving is on but the domain is not one of the mail domains of example.test', 'id' => '17', 'guids' => [self::G_SHOP]],
            $inventory['skipped']
        );
    }

    public function testDomainsOffCarriesEveryLiveDomainNotArchivedWithItsSources(): void
    {
        $domains = [['id' => 17, 'name' => 'example.test', 'guid' => self::G_MAIN, 'status' => 0, 'main' => true, 'mail' => true]];
        $names = ['example.test'];
        $guids = [self::G_SHOP, self::G_OTHER, self::G_TWIN, self::G_OLD];
        foreach ($guids as $i => $guid) {
            $domains[] = ['id' => 30 + $i, 'name' => 'd' . $i . '.example.test', 'guid' => $guid, 'status' => 0, 'main' => false, 'mail' => true];
            $names[] = 'd' . $i . '.example.test';
        }
        $w = self::ws(17, 'example.test', self::G_MAIN, ['mail_domains' => $names, 'domains' => $domains, 'plan_items' => []]);
        $records = [
            self::G_SHOP => self::record(self::G_SHOP, ['admin' => ['archive' => 'off']]),
            self::G_OTHER => self::record(self::G_OTHER, ['api' => ['archive' => 'ended']]),
            self::G_TWIN => self::record(self::G_TWIN, ['client' => ['off' => true], 'api' => ['archive' => 'on']]),
            self::G_OLD => self::record(self::G_OLD, ['admin' => ['archive' => 'on']]),
        ];

        $inventory = Inventory::build([$w], 'plan-items', ['/var/www/vhosts'], self::settings($records, [], ['client_may' => 'interval,mode,copies,domain_off']));

        self::assertSame([self::G_OLD], array_column($inventory['subscriptions'][0]['archive']['domains'], 'guid'));
        self::assertSame([
            ['guid' => self::G_MAIN, 'name' => 'example.test', 'off_by' => []],
            ['guid' => self::G_SHOP, 'name' => 'd0.example.test', 'off_by' => ['admin']],
            ['guid' => self::G_OTHER, 'name' => 'd1.example.test', 'off_by' => ['api']],
            ['guid' => self::G_TWIN, 'name' => 'd2.example.test', 'off_by' => ['client']],
        ], $inventory['domains_off']);
    }

    /**
     * A domain moved to another subscription of the same account keeps its
     * GUID, so its record still applies: enabled_by stays ["api"] (F32).
     * A domain whose GUID changed is a new domain: the old record is not
     * bound to it by name.
     */
    public function testASameAccountMoveKeepsTheRecordAndANewGuidDoesNot(): void
    {
        $record = self::record(self::G_SHOP, ['api' => ['archive' => 'on']]);
        $record['subscription_id_at_write'] = '17';
        $record['name_at_write'] = 'shop.example.test';
        $moved = self::ws(40, 'second.example.test', self::G_OTHER, [
            'plan_items' => [],
            'mail_domains' => ['second.example.test', 'shop.example.test'],
            'domains' => [
                ['id' => 40, 'name' => 'second.example.test', 'guid' => self::G_OTHER, 'status' => 0, 'main' => true, 'mail' => true],
                ['id' => 23, 'name' => 'shop.example.test', 'guid' => self::G_SHOP, 'status' => 0, 'main' => false, 'mail' => true],
            ],
        ]);

        $inventory = Inventory::build([$moved], 'plan-items', ['/var/www/vhosts'], self::settings([self::G_SHOP => $record]));
        self::assertSame([['id' => '23', 'guid' => self::G_SHOP, 'name' => 'shop.example.test', 'state' => 'active', 'enabled_by' => ['api'], 'frozen_by' => []]], $inventory['subscriptions'][0]['archive']['domains']);

        $renewed = $moved;
        $renewed['domains'][1]['guid'] = self::G_TWIN;
        $inventory = Inventory::build([$renewed], 'plan-items', ['/var/www/vhosts'], self::settings([self::G_SHOP => $record]));
        self::assertSame([], $inventory['subscriptions']);
        self::assertSame([['guid' => self::G_OTHER, 'name' => 'second.example.test', 'off_by' => []], ['guid' => self::G_TWIN, 'name' => 'shop.example.test', 'off_by' => []]], $inventory['domains_off']);

        // Moved to another account, the record stops applying.
        $other = $moved;
        $other['owner'] = ['id' => '6', 'login' => 'cust2', 'type' => 'customer'];
        $inventory = Inventory::build([$other], 'plan-items', ['/var/www/vhosts'], self::settings([self::G_SHOP => $record]));
        self::assertSame([], $inventory['subscriptions']);
    }

    /**
     * A3: the webspace at 0 with its main domain at 16 is suspended, and so
     * is one whose archived subdomain is at 2; the archived domains are
     * then frozen by the panel. A status Plesk did not report counts as
     * suspended.
     */
    public function testAMainDomainOrAnArchivedDomainSuspendedAloneFreezes(): void
    {
        $main16 = self::ws(17, 'example.test', self::G_MAIN);
        $main16['domains'][0]['status'] = 16;
        $sub2 = self::ws(18, 'other.example.test', self::G_OTHER, [
            'mail_domains' => ['other.example.test', 'shop.other.example.test'],
            'domains' => [
                ['id' => 18, 'name' => 'other.example.test', 'guid' => self::G_OTHER, 'status' => 0, 'main' => true, 'mail' => true],
                ['id' => 23, 'name' => 'shop.other.example.test', 'guid' => self::G_SHOP, 'status' => 2, 'main' => false, 'mail' => true],
            ],
        ]);
        $unknown = self::ws(19, 'third.example.test', self::G_TWIN);
        $unknown['domains'][0]['status'] = null;
        $webspaceOff = self::ws(20, 'fourth.example.test', self::G_OLD, ['status' => 1]);
        $active = self::ws(21, 'fifth.example.test', self::G_MAILONLY);

        $inventory = Inventory::build([$main16, $sub2, $unknown, $webspaceOff, $active], 'plan-items', ['/var/www/vhosts'], self::settings([self::G_SHOP => self::record(self::G_SHOP, ['api' => ['archive' => 'on', 'frozen' => true]])]));

        $by = array_column($inventory['subscriptions'], null, 'name');
        foreach (['example.test', 'third.example.test', 'fourth.example.test'] as $name) {
            self::assertSame('suspended', $by[$name]['panel_status'], $name);
            self::assertSame([['frozen', ['panel']]], array_map(static fn (array $d): array => [$d['state'], $d['frozen_by']], $by[$name]['archive']['domains']), $name);
        }
        self::assertSame('suspended', $by['other.example.test']['panel_status']);
        self::assertSame([['frozen', ['panel']], ['frozen', ['panel', 'api']]], array_map(static fn (array $d): array => [$d['state'], $d['frozen_by']], $by['other.example.test']['archive']['domains']));
        self::assertSame('active', $by['fifth.example.test']['panel_status']);
        self::assertSame('active', $by['fifth.example.test']['archive']['domains'][0]['state']);
    }

    /**
     * `subscription --webspace-off` (the usual suspension of a whole
     * subscription) also switches its mail service off (pinned file, R10;
     * amendment A13). A domain whose archiving is on stays in the archive,
     * frozen by the panel, while its webspace or its own site is
     * suspended, and is kept in `mail_domains` for that; a domain whose
     * archiving is off is not added, and an active subscription's domain
     * without mail service is still left out with its line.
     */
    public function testASuspendedSubscriptionWhoseMailPleskSwitchedOffIsFrozen(): void
    {
        $off = self::ws(17, 'example.test', self::G_MAIN, [
            'status' => 1,
            'mail_domains' => [],
            'domains' => [
                ['id' => 17, 'name' => 'example.test', 'guid' => self::G_MAIN, 'status' => 2, 'main' => true, 'mail' => false],
                ['id' => 23, 'name' => 'shop.example.test', 'guid' => self::G_SHOP, 'status' => 2, 'main' => false, 'mail' => false],
                ['id' => 24, 'name' => 'blog.example.test', 'guid' => self::G_OTHER, 'status' => 2, 'main' => false, 'mail' => false],
            ],
        ]);
        $siteOff = self::ws(18, 'other.example.test', self::G_TWIN, [
            'mail_domains' => ['other.example.test'],
            'domains' => [
                ['id' => 18, 'name' => 'other.example.test', 'guid' => self::G_TWIN, 'status' => 0, 'main' => true, 'mail' => true],
                ['id' => 25, 'name' => 'shop.other.example.test', 'guid' => self::G_OLD, 'status' => 16, 'main' => false, 'mail' => false],
                ['id' => 26, 'name' => 'blog.other.example.test', 'guid' => self::G_MAILONLY, 'status' => 0, 'main' => false, 'mail' => false],
            ],
        ]);
        $records = [
            self::G_SHOP => self::record(self::G_SHOP, ['api' => ['archive' => 'on']]),
            self::G_OLD => self::record(self::G_OLD, ['api' => ['archive' => 'on']]),
            self::G_MAILONLY => self::record(self::G_MAILONLY, ['api' => ['archive' => 'on']]),
        ];

        $inventory = Inventory::build([$off, $siteOff], 'plan-items', ['/var/www/vhosts'], self::settings($records));

        $by = array_column($inventory['subscriptions'], null, 'name');
        self::assertSame('suspended', $by['example.test']['panel_status']);
        self::assertSame(['example.test', 'shop.example.test'], $by['example.test']['mail_domains']);
        self::assertSame([
            ['example.test', 'frozen', ['plan'], ['panel']],
            ['shop.example.test', 'frozen', ['api'], ['panel']],
        ], array_map(static fn (array $d): array => [$d['name'], $d['state'], $d['enabled_by'], $d['frozen_by']], $by['example.test']['archive']['domains']));
        self::assertSame('suspended', $by['other.example.test']['panel_status']);
        self::assertSame(['other.example.test', 'shop.other.example.test'], $by['other.example.test']['mail_domains']);
        self::assertSame([
            ['other.example.test', 'frozen', ['panel']],
            ['shop.other.example.test', 'frozen', ['panel']],
        ], array_map(static fn (array $d): array => [$d['name'], $d['state'], $d['frozen_by']], $by['other.example.test']['archive']['domains']));
        self::assertSame([
            ['name' => 'blog.other.example.test', 'reason' => 'email archiving: not run: archiving is on but the domain has no mail service', 'id' => '18', 'guids' => [self::G_MAILONLY]],
        ], $inventory['skipped']);
        self::assertSame([self::G_OTHER, self::G_MAILONLY], array_column($inventory['domains_off'], 'guid'));
    }

    /**
     * A3 when the main domain is not archived: its status still decides
     * panel_status, so another archived domain is frozen by the panel.
     */
    public function testTheMainDomainSuspendedAloneFreezesTheOtherDomains(): void
    {
        $w = self::ws(17, 'example.test', self::G_MAIN, [
            'plan_items' => [],
            'mail_domains' => ['example.test', 'shop.example.test'],
            'domains' => [
                ['id' => 17, 'name' => 'example.test', 'guid' => self::G_MAIN, 'status' => 16, 'main' => true, 'mail' => true],
                ['id' => 23, 'name' => 'shop.example.test', 'guid' => self::G_SHOP, 'status' => 0, 'main' => false, 'mail' => true],
            ],
        ]);
        $records = [self::G_SHOP => self::record(self::G_SHOP, ['api' => ['archive' => 'on']])];

        $inventory = Inventory::build([$w], 'plan-items', ['/var/www/vhosts'], self::settings($records));

        $s = $inventory['subscriptions'][0];
        self::assertSame('suspended', $s['panel_status']);
        self::assertSame([['shop.example.test', 'frozen', ['panel']]], array_map(static fn (array $d): array => [$d['name'], $d['state'], $d['frozen_by']], $s['archive']['domains']));

        // Without an archive object the status is still the panel's.
        $w['plan_items'] = ['relical-web'];
        $w['databases'] = [['type' => 'mysql', 'name' => 'example_wp', 'local' => true]];
        $inventory = Inventory::build([$w], 'plan-items', ['/var/www/vhosts'], self::settings());
        self::assertSame('suspended', $inventory['subscriptions'][0]['panel_status']);
        self::assertNull($inventory['subscriptions'][0]['archive']);
    }

    /**
     * A1: a subscription whose owner Plesk did not report gets no archive
     * object and a failure naming its id and GUIDs; its backups still run.
     * When nothing could switch a domain on, the owner is not needed.
     */
    public function testAnUnknownOwnerGivesNoArchiveAndAFailureWithItsGuids(): void
    {
        $w = self::ws(17, 'example.test', self::G_MAIN, ['owner' => null, 'owner_error' => 'Plesk gave neither owner-id nor owner-login', 'plan_items' => ['relical-mail', 'relical-web'], 'sys_user' => 'u17', 'uid' => 10017, 'gid' => 1004, 'home' => '/var/www/vhosts/example.test']);

        $inventory = Inventory::build([$w], 'plan-items', ['/var/www/vhosts'], self::settings());

        self::assertSame(['files', 'db'], array_values(array_intersect(['files', 'db'], $inventory['subscriptions'][0]['features'])));
        self::assertNull($inventory['subscriptions'][0]['archive']);
        self::assertNull($inventory['subscriptions'][0]['owner']);
        self::assertSame([[
            'name' => 'example.test',
            'reason' => 'email archiving: not run: Plesk did not report the owner of the subscription (Plesk gave neither owner-id nor owner-login)',
            'invalid' => true,
            'id' => '17',
            'guids' => [self::G_MAIN],
        ]], $inventory['skipped']);
        self::assertSame([['guid' => self::G_MAIN, 'name' => 'example.test', 'off_by' => []]], $inventory['domains_off']);

        // Scope all and no record: no domain can be on, so no failure.
        $inventory = Inventory::build([$w], 'all', ['/var/www/vhosts'], self::settings());
        self::assertSame([], $inventory['skipped']);
    }

    public function testUnreadableSettingsOrRecordsAreNeverReadAsNothingSet(): void
    {
        $w = self::ws(17, 'example.test', self::G_MAIN, [
            'mail_domains' => ['example.test', 'shop.example.test'],
            'domains' => [
                ['id' => 17, 'name' => 'example.test', 'guid' => self::G_MAIN, 'status' => 0, 'main' => true, 'mail' => true],
                ['id' => 23, 'name' => 'shop.example.test', 'guid' => self::G_SHOP, 'status' => 0, 'main' => false, 'mail' => true],
            ],
        ]);

        // The subscription's file.
        $inventory = Inventory::build([$w], 'plan-items', ['/var/www/vhosts'], new ArchiveSettings(self::effective(), [], ['17' => 'bad json']));
        self::assertSame([], $inventory['subscriptions']);
        self::assertSame([[
            'name' => 'example.test',
            'reason' => 'email archiving: not run: the email archiving and backup settings of example.test cannot be read: bad json',
            'invalid' => true, 'id' => '17', 'guids' => [self::G_MAIN, self::G_SHOP],
        ]], $inventory['skipped']);

        // One domain's record: that domain only.
        $inventory = Inventory::build([$w], 'plan-items', ['/var/www/vhosts'], new ArchiveSettings(self::effective(), [], [], null, [], [self::G_SHOP => 'bad json']));
        self::assertSame([self::G_MAIN], array_column($inventory['subscriptions'][0]['archive']['domains'], 'guid'));
        self::assertSame([[
            'name' => 'shop.example.test',
            'reason' => 'email archiving: the state of this domain of example.test is unknown: its record cannot be read: bad json',
            'invalid' => true, 'id' => '17', 'guids' => [self::G_SHOP],
        ]], $inventory['skipped']);

        // The domain directory: nothing is archived, domains_off is absent,
        // and the failure names no domain, so every hold waits.
        $inventory = Inventory::build([$w], 'plan-items', ['/var/www/vhosts'], new ArchiveSettings(self::effective(), [], [], null, [], [], 'could not read the directory /etc/relical/domains'));
        self::assertSame([], $inventory['subscriptions']);
        self::assertArrayNotHasKey('domains_off', $inventory);
        self::assertSame([['name' => '', 'reason' => 'email archiving: not run for any subscription: the domain records cannot be read: could not read the directory /etc/relical/domains', 'invalid' => true]], $inventory['skipped']);
    }

    /** A domain without a usable GUID cannot be resolved: its line names no GUID and no subscription, so every hold waits. */
    public function testADomainWithoutAUsableGuidBlocksEveryHold(): void
    {
        $w = self::ws(17, 'example.test', self::G_MAIN, [
            'mail_domains' => ['example.test', 'shop.example.test'],
            'domains' => [
                ['id' => 17, 'name' => 'example.test', 'guid' => self::G_MAIN, 'status' => 0, 'main' => true, 'mail' => true],
                ['id' => 23, 'name' => 'shop.example.test', 'guid' => 'NOT-A-GUID', 'status' => 0, 'main' => false, 'mail' => true],
            ],
        ]);

        $inventory = Inventory::build([$w], 'plan-items', ['/var/www/vhosts'], self::settings());

        self::assertSame([self::G_MAIN], array_column($inventory['subscriptions'][0]['archive']['domains'], 'guid'));
        self::assertSame([['name' => '', 'reason' => 'email archiving: the state of the domain shop.example.test of example.test is unknown: Plesk reported no usable GUID for it', 'invalid' => true]], $inventory['skipped']);
    }

    /**
     * An archived domain whose Plesk id is not valid cannot be archived,
     * and that is a failure, not the plain note of a domain without mail.
     */
    public function testAnArchivedDomainWithAnInvalidPleskIdIsAFailure(): void
    {
        $w = self::ws(17, 'example.test', self::G_MAIN, [
            'domains' => [['id' => 0, 'name' => 'example.test', 'guid' => self::G_MAIN, 'status' => 0, 'main' => true, 'mail' => true]],
        ]);

        $inventory = Inventory::build([$w], 'plan-items', ['/var/www/vhosts'], self::settings());

        self::assertSame([], array_column($inventory['subscriptions'], 'archive'));
        self::assertSame([[
            'name' => 'example.test',
            'reason' => 'email archiving: not run: archiving is on but its Plesk id "0" is not valid',
            'invalid' => true,
            'id' => '17',
            'guids' => [self::G_MAIN],
        ]], $inventory['skipped']);
    }

    /**
     * A subscription whose plan carries relical-mail only has no features;
     * when its main domain has no usable GUID it is still kept for the
     * archive pass, so the line that blocks every hold is given.
     */
    public function testAnArchiveOnlySubscriptionWithoutAUsableMainGuidBlocksEveryHold(): void
    {
        $inventory = Inventory::build([self::ws(30, 'mailonly.example.test', '')], 'plan-items', ['/var/www/vhosts'], self::settings());

        self::assertSame([['name' => '', 'reason' => 'email archiving: the state of the domain mailonly.example.test of mailonly.example.test is unknown: Plesk reported no usable GUID for it', 'invalid' => true]], $inventory['skipped']);
    }

    /** @return iterable<string, array{0: string}> */
    public static function unusableGuids(): iterable
    {
        yield 'empty' => [''];
        yield 'malformed' => ['NOT-A-GUID'];
    }

    /**
     * The main domain's GUID is the webspace's gen_info/guid. When Plesk
     * gives none that is usable, the main domain's line must still block
     * every hold: its name is the subscription's, which the inventory
     * lists, so the line names no subscription at all. The core reads the
     * same document (fixtures/inventory-unusable-main-guid.json) in
     * core/internal/inventory/archive_test.go.
     *
     * @dataProvider unusableGuids
     */
    public function testAMainDomainWithoutAUsableGuidBlocksEveryHold(string $guid): void
    {
        $w = self::ws(17, 'example.test', $guid, [
            'sys_user' => 'u17', 'uid' => 10017, 'gid' => 1004, 'home' => '/var/www/vhosts/example.test',
            'mail_domains' => ['example.test', 'shop.example.test'],
            'plan_items' => ['relical-mail', 'relical-web'],
            'domains' => [
                ['id' => 17, 'name' => 'example.test', 'guid' => $guid, 'status' => 0, 'main' => true, 'mail' => true],
                ['id' => 23, 'name' => 'shop.example.test', 'guid' => self::G_SHOP, 'status' => 0, 'main' => false, 'mail' => true],
            ],
        ]);

        $inventory = Inventory::build([$w], 'plan-items', ['/var/www/vhosts'], self::settings());

        self::assertSame(['example.test'], array_column($inventory['subscriptions'], 'name'));
        self::assertNull($inventory['subscriptions'][0]['archive']);
        self::assertSame([['name' => '', 'reason' => 'email archiving: the state of the domain example.test of example.test is unknown: Plesk reported no usable GUID for it', 'invalid' => true]], $inventory['skipped']);
        self::assertSame([['guid' => self::G_SHOP, 'name' => 'shop.example.test', 'off_by' => []]], $inventory['domains_off']);
        if ($guid === '') {
            // The fixture is 0.3.0's and stays as it was: the server key
            // added in 0.4.0 for a job's configuration part is checked
            // here and set aside before the comparison.
            self::assertSame(Paths::subscriptionConfigCommand(), $inventory['server']['subscription_config_command']);
            unset($inventory['server']['subscription_config_command']);
            self::assertSame(self::fixture('../inventory-unusable-main-guid.json'), $inventory);
        }
    }

    /**
     * A subscription that cannot be resolved and none of whose domains has
     * a usable GUID: its line has no guids, so it must not name the listed
     * subscription either.
     */
    public function testAProblemLineWithoutGuidsNamesNoSubscription(): void
    {
        $w = self::ws(17, 'example.test', '', [
            'owner' => null, 'owner_error' => 'Plesk gave neither owner-id nor owner-login',
            'sys_user' => 'u17', 'uid' => 10017, 'gid' => 1004, 'home' => '/var/www/vhosts/example.test',
            'plan_items' => ['relical-mail', 'relical-web'],
            'domains' => [['id' => 17, 'name' => 'example.test', 'guid' => '', 'status' => 0, 'main' => true, 'mail' => true]],
        ]);

        $inventory = Inventory::build([$w], 'plan-items', ['/var/www/vhosts'], self::settings());

        self::assertSame(['example.test'], array_column($inventory['subscriptions'], 'name'));
        self::assertSame([
            ['name' => '', 'reason' => 'email archiving: the state of the domain example.test of example.test is unknown: Plesk reported no usable GUID for it', 'invalid' => true],
            ['name' => '', 'reason' => 'email archiving: not run for example.test: Plesk did not report the owner of the subscription (Plesk gave neither owner-id nor owner-login)', 'invalid' => true],
        ], $inventory['skipped']);
    }

    /**
     * A3's safety rule: a status Plesk did not report counts as suspended,
     * for the webspace and for a main domain that is not archived itself.
     */
    public function testAStatusPleskDidNotReportCountsAsSuspended(): void
    {
        $webspace = self::ws(17, 'example.test', self::G_MAIN, ['status' => null]);
        $main = self::ws(18, 'other.example.test', self::G_OTHER, [
            'plan_items' => [],
            'mail_domains' => ['other.example.test', 'shop.other.example.test'],
            'domains' => [
                ['id' => 18, 'name' => 'other.example.test', 'guid' => self::G_OTHER, 'status' => null, 'main' => true, 'mail' => true],
                ['id' => 23, 'name' => 'shop.other.example.test', 'guid' => self::G_SHOP, 'status' => 0, 'main' => false, 'mail' => true],
            ],
        ]);
        $records = [self::G_SHOP => self::record(self::G_SHOP, ['api' => ['archive' => 'on']])];

        $inventory = Inventory::build([$webspace, $main], 'plan-items', ['/var/www/vhosts'], self::settings($records));

        $by = array_column($inventory['subscriptions'], null, 'name');
        self::assertSame('suspended', $by['example.test']['panel_status']);
        self::assertSame([['example.test', 'frozen', ['panel']]], array_map(static fn (array $d): array => [$d['name'], $d['state'], $d['frozen_by']], $by['example.test']['archive']['domains']));
        self::assertSame('suspended', $by['other.example.test']['panel_status']);
        self::assertSame([['shop.other.example.test', 'frozen', ['panel']]], array_map(static fn (array $d): array => [$d['name'], $d['state'], $d['frozen_by']], $by['other.example.test']['archive']['domains']));
    }

    /**
     * A webspace the build leaves out whose domains are not all usable:
     * its line names the GUIDs it can, and a second line that names no
     * subscription blocks every hold for the domain it cannot.
     */
    public function testALeftOutWebspaceWithADomainWithoutAUsableGuidBlocksEveryHold(): void
    {
        $w = self::ws(17, 'Example.test', self::G_MAIN, [
            'domains' => [
                ['id' => 17, 'name' => 'Example.test', 'guid' => self::G_MAIN, 'status' => 0, 'main' => true, 'mail' => true],
                ['id' => 23, 'name' => 'shop.example.test', 'guid' => '', 'status' => 0, 'main' => false, 'mail' => true],
            ],
        ]);

        $inventory = Inventory::build([$w], 'plan-items', ['/var/www/vhosts'], self::settings());

        self::assertSame([
            ['name' => 'Example.test', 'reason' => 'the subscription name is not a lower-case (punycode) domain name', 'id' => '17', 'guids' => [self::G_MAIN]],
            ['name' => '', 'reason' => 'email archiving: the state of the domain shop.example.test of Example.test is unknown: Plesk reported no usable GUID for it', 'invalid' => true],
        ], $inventory['skipped']);
    }

    /** A webspace the build leaves out keeps its id and GUIDs in its line, so none of its domains is held. */
    public function testALeftOutWebspaceNamesItsGuids(): void
    {
        $inventory = Inventory::build([self::ws(17, 'Example.test', self::G_MAIN)], 'plan-items', ['/var/www/vhosts'], self::settings());

        self::assertSame([['name' => 'Example.test', 'reason' => 'the subscription name is not a lower-case (punycode) domain name', 'id' => '17', 'guids' => [self::G_MAIN]]], $inventory['skipped']);
        self::assertSame([['guid' => self::G_MAIN, 'name' => 'Example.test', 'off_by' => []]], $inventory['domains_off']);
    }

    public function testWithoutArchiveSettingsTheInventoryHasNoArchivingKeys(): void
    {
        $inventory = Inventory::build([self::ws(30, 'mailonly.example.test', self::G_MAILONLY)], 'all');

        self::assertArrayNotHasKey('domains_off', $inventory);
        self::assertArrayNotHasKey('archive', $inventory['subscriptions'][0]);
        self::assertArrayNotHasKey('panel_status', $inventory['subscriptions'][0]);
    }

    public function testNotesAddTheirGuidsToDomainsOffOnce(): void
    {
        $inventory = Inventory::build([self::ws(30, 'mailonly.example.test', self::G_MAILONLY)], 'plan-items', ['/var/www/vhosts'], self::settings());
        $notes = [
            ['name' => 'broken.example.test', 'reason' => 'x', 'invalid' => true, 'id' => '33', 'guids' => [self::G_BROKEN, self::G_MAILONLY]],
            ['name' => 'b2.example.test', 'reason' => 'y', 'invalid' => true, 'id' => '34', 'guids' => [self::G_BROKEN]],
            ['name' => 'b3.example.test', 'reason' => 'z', 'invalid' => true, 'id' => '35'],
        ];

        $inventory = Inventory::withNotes($inventory, $notes);

        self::assertSame($notes, $inventory['skipped']);
        self::assertSame([['guid' => self::G_BROKEN, 'off_by' => []]], $inventory['domains_off'], 'an archived GUID is not added, a GUID only once');

        $named = Inventory::withNotes(Inventory::build([self::ws(30, 'mailonly.example.test', self::G_MAILONLY)], 'plan-items', ['/var/www/vhosts'], self::settings()), $notes, [self::G_BROKEN => 'broken.example.test']);
        self::assertSame([['guid' => self::G_BROKEN, 'name' => 'broken.example.test', 'off_by' => []]], $named['domains_off'], 'with the name PleskSource gives');
    }

    public function testTheInventoryTimesItself(): void
    {
        $inventory = ['skipped' => []];

        self::assertSame($inventory, Inventory::timed($inventory, 29.9));
        self::assertSame([['name' => '_inventory', 'reason' => 'took 31 s']], Inventory::timed($inventory, 30.4)['skipped']);
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('reading Plesk took 51 s, more than the 50 s the inventory may take');
        Inventory::timed($inventory, 50.2);
    }

    public function testTheInventoryScriptTimesItselfAndReadsBothDirectories(): void
    {
        $source = (string) file_get_contents(__DIR__ . '/../plib/scripts/inventory.php');

        self::assertStringContainsString('$started = microtime(true);', $source);
        self::assertStringContainsString('Inventory::timed($inventory, microtime(true) - $started)', $source);
        self::assertStringContainsString('SettingsFiles::domains(Paths::DOMAIN_SETTINGS_DIR)', $source);
        self::assertStringContainsString('Inventory::withNotes($inventory, $source->notes(), $source->domainNames())', $source);
        self::assertLessThan(strpos($source, 'echo json_encode($inventory'), strpos($source, 'Inventory::timed('));
        self::assertLessThan(strpos($source, 'Inventory::withSettings('), strpos($source, 'Inventory::build('));
    }
}
