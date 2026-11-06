<?php

declare(strict_types=1);

namespace Noiz\Relical\Tests;

use InvalidArgumentException;
use Noiz\Relical\AdminSubscriptionView;
use Noiz\Relical\ArchiveJob;
use Noiz\Relical\DomainSettings;
use Noiz\Relical\EffectiveSettings;
use Noiz\Relical\Report;
use Noiz\Relical\Settings;
use Noiz\Relical\SubscriptionSettings;
use PHPUnit\Framework\TestCase;

/**
 * The administrator's subscription page (design 8.2), as a view model:
 * the domains table with its switches, sources, results and conflicts
 * (one case per row of the 4.6 precedence table), the settings table with
 * locks and overrides, the archive facts from archive-status, which
 * actions are offered, and the payloads the page's POSTs send.
 */
final class AdminSubscriptionViewTest extends TestCase
{
    private const MAIN = '6f1c2d3e-4b5a-4c6d-8e7f-9a0b1c2d3e4f';
    private const SHOP = '0a1b2c3d-4e5f-4a6b-8c7d-9e0f1a2b3c4d';
    private const ACCOUNT = '5';
    private const ARCHIVE = 'a3f9c2e17b4d5a608';
    private const ALARM = 'al3f9c2e17b4d5';

    /** @param array<string, string> $global stored pm_Settings */
    private static function settings(array $global = []): Settings
    {
        return new Settings(static fn (string $name, ?string $default): ?string => $global[$name] ?? $default);
    }

    /** @param array<string, mixed> $over */
    private static function facts(array $over = [], array $shop = []): array
    {
        return array_replace([
            'id' => '17',
            'name' => 'example.test',
            'account' => ['id' => self::ACCOUNT, 'login' => 'cust1'],
            'webspace_suspended' => false,
            'plan_item' => true,
            'domains' => [
                ['id' => '17', 'guid' => self::MAIN, 'name' => 'example.test', 'main' => true, 'mail' => true, 'suspended' => false],
                array_replace(['id' => '23', 'guid' => self::SHOP, 'name' => 'shop.example.test', 'main' => false, 'mail' => true, 'suspended' => false], $shop),
                ['id' => '24', 'guid' => '1b2c3d4e-5f6a-4b7c-8d9e-0f1a2b3c4d5e', 'name' => 'www-only.example.test', 'main' => false, 'mail' => false, 'suspended' => false],
            ],
        ], $over);
    }

    /** @param array<string, mixed> $admin @param array<string, mixed> $client */
    private static function doc(array $admin = [], array $client = [], int $rev = 3): array
    {
        $doc = SubscriptionSettings::blank('17');
        $doc['admin'] = array_replace($doc['admin'], $admin);
        $doc['client'] = array_replace($doc['client'], $client);
        $doc['rev'] = $rev;

        return $doc;
    }

    /** A written record of the shop domain under $account. */
    private static function record(string $admin = 'auto', bool $clientOff = false, string $api = 'none', bool $apiFrozen = false, string $account = self::ACCOUNT, string $guid = self::SHOP): array
    {
        $record = DomainSettings::blank($guid);

        return array_replace($record, [
            'domain_id' => '23', 'name_at_write' => 'shop.example.test', 'subscription_id_at_write' => '17', 'account_id' => $account, 'rev' => 4,
            'admin' => ['archive' => $admin],
            'client' => ['off' => $clientOff],
            'api' => ['archive' => $api, 'frozen' => $apiFrozen, 'since' => $api === 'none' ? null : '2026-11-05T08:00:00Z', 'last_request' => $api === 'none' ? null : 'billing-55-x'],
            'updated' => '2026-11-05T08:00:00Z', 'updated_by' => 'admin',
        ]);
    }

    /**
     * @param array<string, array<string, mixed>> $records guid => record
     * @param array<string, array{data: ?array<mixed>, error: string}> $statuses
     */
    private static function view(?array $facts = null, ?array $doc = null, array $records = [], array $statuses = [], array $global = [], ?array $report = null): array
    {
        $facts ??= self::facts();
        $out = [];
        foreach ($facts['domains'] as $domain) {
            $out[$domain['guid']] = ['record' => $records[$domain['guid']] ?? DomainSettings::blank($domain['guid']), 'error' => ''];
        }
        $settings = self::settings($global);

        return AdminSubscriptionView::build($facts, $doc ?? self::doc(), $out, EffectiveSettings::fromSettings($settings), $settings->clientLimits(), $statuses, $report ?? self::report());
    }

    /** The last report as the page reads it (Report::fromCli of the contract's report.json). */
    private static function report(): array
    {
        return Report::fromCli(0, (string) file_get_contents(__DIR__ . '/fixtures/contract/report.json'), '');
    }

    private static function row(array $view, string $name): array
    {
        foreach ($view['domains'] as $row) {
            if ($row['name'] === $name) {
                return $row;
            }
        }
        self::fail('no row for ' . $name);
    }

    /** @return array<string, mixed> */
    private static function status(string $name = 'example.test', array $over = []): array
    {
        $data = json_decode((string) file_get_contents(__DIR__ . '/fixtures/contract/cli/archive-status.json'), true);
        $data['domain']['name'] = $name;

        return array_replace($data, $over);
    }

    // ----- header and domains -----

    public function testTheHeaderAndOnlyMailDomainsAreShown(): void
    {
        $view = self::view();

        self::assertSame(['id' => '17', 'name' => 'example.test', 'account' => 'cust1 (id 5)', 'panel' => 'active'], $view['header']);
        self::assertSame(['example.test', 'shop.example.test'], array_column($view['domains'], 'name'), 'a domain without mail service is not archived and not listed');
        self::assertSame([0, 1], array_column($view['domains'], 'index'));
    }

    /**
     * One case per row of the 4.6 table: the shop domain (not the main
     * domain, so the plan item does not reach it) and the main domain.
     *
     * @return iterable<string, array{string, ?array<string, mixed>, bool, int, string, list<string>, list<string>}>
     *   domain, its record (null: none), plan item, row, result text, sources wanted, conflicts wanted
     */
    public static function precedenceRows(): iterable
    {
        yield 'row 1: the administrator switched it off, the API on' => [
            'shop.example.test', self::record('off', false, 'on'), true, 1,
            'Off (switched off by the administrator)',
            ['Billing interface: on (since 2026-11-05T08:00:00Z)'],
            ['Off by the administrator, although the billing interface would switch it on.'],
        ];
        yield 'row 1 on the main domain against the plan item' => [
            'example.test', self::record('off', false, 'none', false, self::ACCOUNT, self::MAIN), true, 1,
            'Off (switched off by the administrator)',
            ['Plan item: yes'],
            ['Off by the administrator, although the plan item would switch it on.'],
        ];
        yield 'row 2: the administrator switched it on, the client off' => [
            'shop.example.test', self::record('on', true), true, 2,
            'Active',
            ['Client: switched off'],
            ['On by the administrator, although the client switched it off.'],
        ];
        yield 'row 2 against an ended billing interface' => [
            'shop.example.test', self::record('on', false, 'ended'), true, 2,
            'Active',
            ['Billing interface: ended (since 2026-11-05T08:00:00Z)'],
            ['On by the administrator, although the billing interface ended archiving.'],
        ];
        yield 'row 2 alone' => ['shop.example.test', self::record('on'), true, 2, 'Active', ['Plan item: not the main domain'], []];
        yield 'row 3: the client switched it off, the API on' => [
            'shop.example.test', self::record('auto', true, 'on'), true, 3,
            'Off (switched off by the client)',
            ['Client: switched off'],
            ['Switched off by the client, although the billing interface would switch it on.'],
        ];
        yield 'row 4: the API ended it, the plan item on' => [
            'example.test', self::record('auto', false, 'ended', false, self::ACCOUNT, self::MAIN), true, 4,
            'Off (switched off by the billing interface)',
            ['Billing interface: ended (since 2026-11-05T08:00:00Z)', 'Plan item: yes'],
            ['The billing interface ended archiving, although the plan item would switch it on.'],
        ];
        yield 'row 5: the API switched it on' => ['shop.example.test', self::record('auto', false, 'on'), true, 5, 'Active', ['Billing interface: on (since 2026-11-05T08:00:00Z)'], []];
        yield 'row 5 frozen by the API' => [
            'shop.example.test', self::record('auto', false, 'on', true), true, 5,
            'Frozen by: the billing interface',
            ['Billing interface: on (since 2026-11-05T08:00:00Z), frozen'],
            [],
        ];
        yield 'row 6: the plan item on the main domain' => ['example.test', null, true, 6, 'Active', ['Plan item: yes', 'Billing interface: never called', 'Panel: active'], []];
        yield 'row 7: nothing switches it on' => ['example.test', null, false, 7, 'Off', ['Plan item: no'], []];
    }

    /**
     * @dataProvider precedenceRows
     * @param list<string> $sources
     * @param list<string> $conflicts
     */
    public function testSourcesResultAndConflictsPerPrecedenceRow(string $domain, ?array $record, bool $planItem, int $row, string $result, array $sources, array $conflicts): void
    {
        $records = $record === null ? [] : [$record['guid'] => $record];
        // Clients may switch domains off here, so row 3 can match.
        $view = self::view(self::facts(['plan_item' => $planItem]), null, $records, [], ['client_may' => 'interval,mode,copies,domain_off']);
        $r = self::row($view, $domain);

        self::assertSame($row, $r['row']);
        self::assertSame($result, $r['result']);
        foreach ($sources as $line) {
            self::assertContains($line, $r['sources']);
        }
        self::assertSame($conflicts, $r['conflicts']);
        self::assertFalse($r['other_account']);
    }

    public function testTheSwitchShownIsTheRecordsOwn(): void
    {
        $view = self::view(null, null, [self::SHOP => self::record('off')]);

        self::assertSame('off', self::row($view, 'shop.example.test')['switch']);
        self::assertSame(4, self::row($view, 'shop.example.test')['rev']);
        self::assertSame('auto', self::row($view, 'example.test')['switch'], 'no record reads as automatic');
        self::assertSame(0, self::row($view, 'example.test')['rev']);
    }

    public function testAClientSwitchOffThatIsNotAllowedIsShownAsIgnored(): void
    {
        $view = self::view(null, null, [self::SHOP => self::record('auto', true, 'on')]);
        $r = self::row($view, 'shop.example.test');

        self::assertSame(5, $r['row'], 'clients may not switch domains off by default');
        self::assertContains('Client: switched off, but clients may not switch domains off (ignored)', $r['sources']);
        self::assertSame(['The client\'s switch-off is not in force: clients may not switch domains off.'], $r['conflicts']);

        $locked = self::view(null, self::doc(['locks' => ['domain_off']]), [self::SHOP => self::record('auto', true, 'on')], [], ['client_may' => 'interval,mode,copies,domain_off']);
        self::assertSame(['The client\'s switch-off is not in force: switching a domain off is locked for this subscription.'], self::row($locked, 'shop.example.test')['conflicts']);
    }

    public function testSwitchesSetUnderAnotherAccountAreIgnoredAndSaySo(): void
    {
        $view = self::view(null, null, [self::SHOP => self::record('on', true, 'on', true, '9')]);
        $r = self::row($view, 'shop.example.test');

        self::assertTrue($r['other_account']);
        self::assertSame(7, $r['row'], 'the domain resolves by rows 6 and 7 only');
        self::assertSame('auto', $r['switch'], 'the switch in force is automatic');
        self::assertSame('Off', $r['result']);
        self::assertContains('Switches set under another account (account 9): administrator on, client switched off, billing interface on, frozen. They are ignored; setting this switch makes the record apply to the current account again, with the client\'s and the billing interface\'s flags it holds.', $r['notes']);
        self::assertContains('Billing interface: ignored (set under another account)', $r['sources']);
    }

    public function testTheFreezeOfTheSubscriptionAndThePanelSuspension(): void
    {
        $admin = self::view(null, self::doc(['frozen' => true]));
        self::assertSame('Frozen by: the administrator', self::row($admin, 'example.test')['result']);
        self::assertSame('Off', self::row($admin, 'shop.example.test')['result'], 'a freeze never switches archiving on');
        self::assertTrue($admin['frozen']);

        $panel = self::view(self::facts(['webspace_suspended' => true]));
        self::assertSame('Frozen by: panel suspension', self::row($panel, 'example.test')['result']);
        self::assertSame('suspended', $panel['header']['panel']);
        self::assertContains('Panel: suspended', self::row($panel, 'example.test')['sources']);
    }

    /** Amendment A3: a domain suspended on its own suspends the subscription when it is archived. */
    public function testASuspendedArchivedDomainFreezesTheSubscription(): void
    {
        $on = self::view(self::facts([], ['suspended' => true]), null, [self::SHOP => self::record('on')]);
        self::assertSame('suspended', $on['header']['panel']);
        self::assertSame('Frozen by: panel suspension', self::row($on, 'example.test')['result']);
        self::assertSame('Frozen by: panel suspension', self::row($on, 'shop.example.test')['result']);

        $off = self::view(self::facts([], ['suspended' => true]));
        self::assertSame('active', $off['header']['panel'], 'not while the suspended domain is not archived');
        self::assertContains('Panel: suspended', self::row($off, 'shop.example.test')['sources']);
    }

    /** Amendment A3: the main domain suspended on its own suspends the subscription even while it is not archived. */
    public function testASuspendedMainDomainSuspendsTheSubscriptionAlthoughItIsOff(): void
    {
        $facts = self::facts(['plan_item' => false]);
        $facts['domains'][0]['suspended'] = true;
        $view = self::view($facts, null, [self::SHOP => self::record('on')]);

        self::assertSame('Off', self::row($view, 'example.test')['result'], 'the main domain is not archived');
        self::assertSame('suspended', $view['header']['panel']);
        self::assertSame('Frozen by: panel suspension', self::row($view, 'shop.example.test')['result'], 'the archived add-on domain is frozen by the panel');
    }

    public function testRepairIsOfferedOnlyForAnIntegrityAlarm(): void
    {
        $status = self::status('example.test', ['alarms' => [['id' => self::ALARM, 'kind' => 'index-behind', 'raised' => '2026-11-06T04:00:00Z', 'detail' => 'snapshots of this server that the index does not know']]]);
        $row = self::row(self::view(null, null, [], ['example.test' => ['data' => $status, 'error' => '']]), 'example.test');

        self::assertSame(['archive', 'removal-dry-run', 'rebuild-dry-run'], array_keys($row['actions']));
        self::assertSame('index-behind', $row['archive']['alarms'][0]['kind'], 'the alarm is shown, with its acknowledgement');
    }

    /** Design 8.2: "removal in the last 24 hours", from the last report's `archives` (contract 4.4). */
    public function testRemovalInTheLast24HoursComesFromTheLastReport(): void
    {
        $view = self::view(null, null, [], ['example.test' => ['data' => self::status(), 'error' => '']]);
        self::assertSame('0', self::row($view, 'example.test')['archive']['removed_24h']);
        self::assertSame('', $view['report_message']);

        $grace = json_decode((string) file_get_contents(__DIR__ . '/fixtures/contract/cli/archive-status-grace.json'), true);
        $facts = self::facts(['id' => '30', 'name' => 'mailonly.example.test', 'account' => ['id' => '6', 'login' => 'cust2'], 'domains' => [
            ['id' => '30', 'guid' => '3c4d5e6f-7a8b-4c9d-8e0f-1a2b3c4d5e6f', 'name' => 'mailonly.example.test', 'main' => true, 'mail' => true, 'suspended' => false],
        ]]);
        $mailonly = self::view($facts, SubscriptionSettings::blank('30'), [], ['mailonly.example.test' => ['data' => $grace, 'error' => '']]);
        self::assertSame('412', self::row($mailonly, 'mailonly.example.test')['archive']['removed_24h'], 'the run of 02:00 removed 412 messages');

        // Only this archive's own entry counts: another subscription's
        // archive of the same domain name, or another archive id, is not it.
        $other = self::report();
        foreach ($other['archives'] as $i => $entry) {
            if ($entry['archive'] === self::ARCHIVE) {
                $other['archives'][$i]['subscription'] = 'other.example.test';
            }
        }
        $missing = self::view(null, null, [], ['example.test' => ['data' => self::status(), 'error' => '']], [], $other);
        self::assertSame('not in the last report', self::row($missing, 'example.test')['archive']['removed_24h']);

        $none = self::view(null, null, [], ['example.test' => ['data' => self::status(), 'error' => '']], [], Report::fromCli(1, '', 'the core did not answer'));
        self::assertSame('not known', self::row($none, 'example.test')['archive']['removed_24h']);
        self::assertSame('The report could not be read (exit 1).', $none['report_message']);
    }

    public function testAnInvalidSwitchesFormSaysNothingWasSaved(): void
    {
        $view = self::view();
        self::assertSame(
            'Switches: the form was not valid, so nothing was saved (shop.example.test: \'maybe\' was not found in the haystack). Open the page again and choose Automatic, On or Off.',
            AdminSubscriptionView::invalidSwitches($view['domains'], ['switch_1' => ['notInArray' => '\'maybe\' was not found in the haystack']])
        );
        self::assertSame(
            'Switches: the form was not valid, so nothing was saved. Open the page again and choose Automatic, On or Off.',
            AdminSubscriptionView::invalidSwitches($view['domains'], [])
        );
    }

    public function testAHeldArchiveIsShownWithItsDates(): void
    {
        $held = self::status('example.test', ['state' => 'held', 'held_since' => '2026-10-20T02:00:00Z', 'held_reason' => 'off', 'purge_due' => '2027-10-20T02:00:00Z']);
        $view = self::view(self::facts(['plan_item' => false]), null, [], ['example.test' => ['data' => $held, 'error' => '']]);

        self::assertSame('Off; archive held since 2026-10-20T02:00:00Z (purge due 2027-10-20T02:00:00Z)', self::row($view, 'example.test')['result']);
        self::assertSame([], self::row($view, 'example.test')['actions'], 'nothing runs on a held archive from here');
    }

    public function testARecordThatCannotBeReadOffersNoSwitch(): void
    {
        $facts = self::facts();
        $settings = self::settings();
        $records = [
            self::MAIN => ['record' => DomainSettings::blank(self::MAIN), 'error' => ''],
            self::SHOP => ['record' => null, 'error' => '/etc/relical/domains/x.json cannot be read'],
        ];
        $view = AdminSubscriptionView::build($facts, self::doc(), $records, EffectiveSettings::fromSettings($settings), $settings->clientLimits(), [], self::report());
        $r = self::row($view, 'shop.example.test');

        self::assertSame('/etc/relical/domains/x.json cannot be read', $r['record_error']);
        self::assertNull($r['switch']);
        self::assertSame('Unknown: the domain\'s switches cannot be read', $r['result']);
    }

    // ----- archive facts and actions -----

    public function testTheArchiveFactsComeFromArchiveStatus(): void
    {
        $view = self::view(null, null, [], ['example.test' => ['data' => self::status(), 'error' => '']]);
        $a = self::row($view, 'example.test')['archive'];

        self::assertSame(self::ARCHIVE, $a['id']);
        self::assertSame('1532001', $a['messages']);
        self::assertSame('153.7 GiB', $a['archived']);
        self::assertSame('132.0 GiB', $a['stored']);
        self::assertSame('100.0 %', $a['confirmed']);
        self::assertSame('first archive in progress: 153.7 GiB of 246.1 GiB, continues each hour', $a['progress']);
        self::assertSame(['2009-03-01T08:00:00Z', '2026-11-06T03:30:00Z'], [$a['oldest'], $a['newest']]);
        self::assertSame(['2026-11-06T03:41:12Z', '2026-11-06T15:05:12Z'], [$a['last_run'], $a['next_due']]);
        self::assertSame([['id' => self::ALARM, 'kind' => 'integrity', 'raised' => '2026-11-06T04:00:00Z', 'detail' => '3 contents failed read-back']], $a['alarms']);
        self::assertSame('alice@example.test', $a['mailboxes'][0]['logins']);
        self::assertSame(['1211', '14', 'yes'], [$a['mailboxes'][0]['removed'], $a['mailboxes'][0]['folders'], $a['mailboxes'][0]['live']]);
        self::assertNull($a['grace']);
    }

    public function testActionsFollowTheArchive(): void
    {
        $with = self::row(self::view(null, null, [], ['example.test' => ['data' => self::status(), 'error' => '']]), 'example.test');
        self::assertSame(['archive', 'removal-dry-run', 'rebuild-dry-run', 'repair-dry-run'], array_keys($with['actions']), 'repair only with an integrity alarm');
        self::assertSame('Archive now', $with['actions']['archive']);

        $clean = self::row(self::view(null, null, [], ['example.test' => ['data' => self::status('example.test', ['alarms' => []]), 'error' => '']]), 'example.test');
        self::assertSame(['archive', 'removal-dry-run', 'rebuild-dry-run'], array_keys($clean['actions']));

        $first = self::row(self::view(null, null, [], ['example.test' => ['data' => null, 'error' => 'no archive for example.test']]), 'example.test');
        self::assertSame(['archive'], array_keys($first['actions']), 'before its first run a domain has no archive to rebuild');
        self::assertSame('no archive for example.test', $first['archive_error']);

        $frozen = self::row(self::view(null, self::doc(['frozen' => true]), [], ['example.test' => ['data' => self::status(), 'error' => '']]), 'example.test');
        self::assertSame(['rebuild-dry-run', 'repair-dry-run'], array_keys($frozen['actions']), 'a frozen archive copies and removes nothing');

        $off = self::row(self::view(self::facts(['plan_item' => false]), null, [], ['example.test' => ['data' => self::status(), 'error' => '']]), 'example.test');
        self::assertSame(['rebuild-dry-run', 'repair-dry-run'], array_keys($off['actions']));
    }

    public function testAPendingGraceOffersItsCancel(): void
    {
        $grace = self::status('example.test', ['mode' => 'copy-delete', 'grace' => ['due' => '2026-11-07T14:05:00Z', 'messages' => 9046, 'bytes' => 812646400]]);
        $view = self::view(null, self::doc(['mode' => 'copy-delete']), [], ['example.test' => ['data' => $grace, 'error' => '']], ['escrow_recipients' => 'age1x']);
        $a = self::row($view, 'example.test')['archive'];

        self::assertSame('On 2026-11-07T14:05:00Z, 9046 messages (775.0 MiB) older than 365 days will be removed from the mailboxes.', $a['grace']);
        self::assertTrue($view['grace_cancel']);
    }

    // ----- settings table -----

    public function testTheSettingsTableShowsValueSourceLockAndOverride(): void
    {
        $doc = self::doc(['mode' => 'copy-delete', 'locks' => ['age', 'copies'], 'backup_retention' => ['daily' => 7, 'weekly' => 4, 'monthly' => 0, 'last' => 0]], ['age_days' => 30, 'interval_hours' => 12, 'backup_last' => 40]);
        $view = self::view(null, $doc);
        $rows = array_column($view['settings'], null, 'key');

        self::assertSame(['mode', 'age_days', 'interval_hours', 'keep_flagged', 'retention', 'domain_off'], array_keys($rows));
        self::assertSame(['Copy and delete', 'Administrator (this subscription)', 'mode', false, 'copy-delete'], [$rows['mode']['value'], $rows['mode']['source'], $rows['mode']['lock'], $rows['mode']['locked'], $rows['mode']['override']]);
        self::assertSame('365 days', $rows['age_days']['value']);
        self::assertSame('Global default', $rows['age_days']['source']);
        self::assertTrue($rows['age_days']['locked']);
        self::assertSame('Client chose 30 days: the age from which mail is removed is locked by the administrator for this subscription', $rows['age_days']['ignored']);
        self::assertSame(['every 12 hours', 'Client'], [$rows['interval_hours']['value'], $rows['interval_hours']['source']]);
        self::assertSame(['kept', null], [$rows['keep_flagged']['value'], $rows['keep_flagged']['lock']]);
        self::assertSame('7 daily, 4 weekly, 0 monthly, 0 latest', $rows['retention']['value']);
        self::assertSame('Client chose 40: the number of backup copies is locked by the administrator for this subscription', $rows['retention']['ignored']);
        self::assertSame(['not allowed', 'domain_off'], [$rows['domain_off']['value'], $rows['domain_off']['lock']]);
        self::assertSame(3, $view['rev']);
        self::assertFalse($view['frozen']);
    }

    // ----- payloads -----

    public function testTheSettingsFormBuildsTheAdministratorsSection(): void
    {
        $doc = self::doc();
        $post = [
            'override_mode' => 'copy-delete', 'override_age_days' => '400', 'override_interval_hours' => '', 'override_keep_flagged' => '0',
            'retention_daily' => '7', 'retention_weekly' => '', 'retention_monthly' => '', 'retention_last' => '',
            'locks' => ['mode', 'age'], 'frozen' => '1', 'rev' => '3',
        ];
        $out = AdminSubscriptionView::adminPayload($doc, $post, true);

        self::assertSame([], $out['errors']);
        self::assertSame([
            'rev' => 3,
            'admin' => [
                'mode' => 'copy-delete', 'age_days' => 400, 'keep_flagged' => false, 'interval_hours' => null,
                'backup_retention' => ['daily' => 7, 'weekly' => 0, 'monthly' => 0, 'last' => 0], 'locks' => ['mode', 'age'], 'frozen' => true,
            ],
        ], $out['payload']);
        self::assertSame($out['payload'], SubscriptionSettings::adminPayload((string) json_encode($out['payload'])), 'the root script reads it back the same');

        $blank = AdminSubscriptionView::adminPayload($doc, ['rev' => '3'], true);
        self::assertSame(['mode' => null, 'age_days' => null, 'keep_flagged' => null, 'interval_hours' => null, 'backup_retention' => null, 'locks' => [], 'frozen' => false], $blank['payload']['admin']);
    }

    public function testTheSettingsFormRefusesWhatTheFileWouldRefuse(): void
    {
        $doc = self::doc();
        $errors = AdminSubscriptionView::adminPayload($doc, ['override_age_days' => '10', 'override_interval_hours' => '8', 'retention_daily' => 'x', 'locks' => ['everything'], 'rev' => '3'], true)['errors'];
        self::assertSame(['override_age_days', 'override_interval_hours', 'retention_daily', 'locks'], array_keys($errors));

        $zero = AdminSubscriptionView::adminPayload($doc, ['retention_daily' => '0', 'rev' => '3'], true)['errors'];
        self::assertSame(['retention_daily' => 'keep at least one backup copy'], $zero);

        $escrow = AdminSubscriptionView::adminPayload($doc, ['override_mode' => 'copy-delete', 'rev' => '3'], false)['errors'];
        self::assertSame(['override_mode' => 'copy and delete needs at least one escrow recipient in the global email archiving settings'], $escrow);

        self::assertSame(['rev' => 'the page is out of date; open it again'], AdminSubscriptionView::adminPayload($doc, ['rev' => 'x'], true)['errors']);
    }

    public function testTheSwitchesFormWritesOnlyWhatChanged(): void
    {
        $view = self::view(null, null, [self::SHOP => self::record('off')]);
        $post = [
            'guid_0' => self::MAIN, 'rev_0' => '0', 'switch_0' => 'on',
            'guid_1' => self::SHOP, 'rev_1' => '4', 'switch_1' => 'off',
        ];
        $changes = AdminSubscriptionView::switchChanges($view['domains'], $post);

        self::assertSame([['guid' => self::MAIN, 'name' => 'example.test', 'payload' => '{"rev":0,"admin":{"archive":"on"}}']], $changes);
        self::assertSame(['rev' => 0, 'admin' => ['archive' => 'on']], DomainSettings::adminPayload($changes[0]['payload']));
    }

    public function testTheSwitchesFormRefusesAPageBuiltForOtherDomains(): void
    {
        $view = self::view();
        foreach ([
            'another GUID' => ['guid_0' => self::SHOP, 'rev_0' => '0', 'switch_0' => 'on'],
            'no GUID' => ['rev_0' => '0', 'switch_0' => 'on'],
            'a bad switch' => ['guid_0' => self::MAIN, 'rev_0' => '0', 'switch_0' => 'maybe'],
            'a bad rev' => ['guid_0' => self::MAIN, 'rev_0' => '-1', 'switch_0' => 'on'],
            'a domain beyond the page' => ['guid_0' => self::MAIN, 'rev_0' => '0', 'switch_0' => 'auto', 'guid_2' => self::SHOP, 'rev_2' => '0', 'switch_2' => 'on'],
        ] as $case => $post) {
            try {
                AdminSubscriptionView::switchChanges($view['domains'], $post);
                self::fail('accepted: ' . $case);
            } catch (InvalidArgumentException $e) {
                self::assertStringContainsString('open the page again', $e->getMessage(), $case);
            }
        }
    }

    public function testTheGraceCancelSetsTheModeBackToCopy(): void
    {
        $settings = self::settings(['client_may' => 'interval,mode,copies']);
        $effective = EffectiveSettings::fromSettings($settings);
        $client = self::doc(['locks' => ['age']], ['mode' => 'copy-delete', 'single_copy_ack' => ['at' => '2026-11-05T09:12:00Z', 'by' => 'cust1']]);

        $payload = AdminSubscriptionView::graceCancelPayload($client, $effective);
        self::assertSame('copy', $payload['admin']['mode']);
        self::assertSame(['mode', 'age'], $payload['admin']['locks'], 'the client\'s copy and delete is locked out (in the order of the file)');
        self::assertSame(3, $payload['rev']);
        $after = $client;
        $after['admin'] = $payload['admin'];
        self::assertSame('copy', $effective->subscription($after)['mode']['value']);

        $admin = self::doc(['mode' => 'copy-delete']);
        $payload = AdminSubscriptionView::graceCancelPayload($admin, $effective);
        self::assertSame(['copy', []], [$payload['admin']['mode'], $payload['admin']['locks']], 'nothing is locked when the client did not choose it');
    }

    // ----- jobs -----

    public function testAJobIsStartedOnlyForAnActionThePageOffers(): void
    {
        $view = self::view(null, null, [], ['example.test' => ['data' => self::status(), 'error' => '']]);
        $row = self::row($view, 'example.test');

        self::assertSame(['--domain', 'example.test'], AdminSubscriptionView::jobFlags($row, 'archive', [], null));
        self::assertSame(['--domain', 'example.test'], AdminSubscriptionView::jobFlags($row, 'removal-dry-run', [], null));
        self::assertSame(['--archive', self::ARCHIVE], AdminSubscriptionView::jobFlags($row, 'repair-dry-run', [], null));
        self::assertSame(['--archive', self::ARCHIVE, '--alarm', self::ALARM, '--reason', '"read-back checked by hand"'], AdminSubscriptionView::jobFlags($row, 'ack', ['alarm' => self::ALARM, 'reason' => 'read-back checked by hand'], null));

        foreach ([
            'an action not offered' => ['purge', []],
            'a clean-up (its own page)' => ['cleanup', []],
            'an alarm the archive does not have' => ['ack', ['alarm' => 'al000000000000', 'reason' => 'x']],
            'an acknowledgement without a reason' => ['ack', ['alarm' => self::ALARM, 'reason' => '  ']],
            'a rebuild without its dry run' => ['rebuild', []],
            'a repair without its dry run' => ['repair', []],
        ] as $case => [$kind, $params]) {
            try {
                AdminSubscriptionView::jobFlags($row, $kind, $params, null);
                self::fail('accepted: ' . $case);
            } catch (InvalidArgumentException $e) {
                self::assertNotSame('', $e->getMessage(), $case);
            }
        }
    }

    public function testARebuildOrRepairFollowsItsOwnDryRun(): void
    {
        $row = self::row(self::view(null, null, [], ['example.test' => ['data' => self::status(), 'error' => '']]), 'example.test');
        $dry = static fn (string $kind, array $over = []): array => array_replace([
            'id' => 'j20261106T091200Z-3fa8c2', 'kind' => $kind, 'subscription' => 'example.test', 'domain' => $kind === 'rebuild-dry-run' ? 'example.test' : null,
            'archive' => self::ARCHIVE, 'state' => 'done', 'result' => [],
        ], $over);

        self::assertSame(['--domain', 'example.test'], AdminSubscriptionView::jobFlags($row, 'rebuild', [], $dry('rebuild-dry-run')));
        self::assertSame(['--archive', self::ARCHIVE], AdminSubscriptionView::jobFlags($row, 'repair', [], $dry('repair-dry-run')));

        foreach ([
            'a failed dry run' => ['rebuild', $dry('rebuild-dry-run', ['state' => 'failed'])],
            'a dry run still running' => ['rebuild', $dry('rebuild-dry-run', ['state' => 'running'])],
            'the dry run of another kind' => ['repair', $dry('rebuild-dry-run')],
            'the dry run of another domain' => ['rebuild', $dry('rebuild-dry-run', ['domain' => 'shop.example.test'])],
            'the dry run of another archive' => ['repair', $dry('repair-dry-run', ['archive' => 'a0000000000000001'])],
            'the dry run of another subscription' => ['repair', $dry('repair-dry-run', ['subscription' => 'other.example.test'])],
        ] as $case => [$kind, $record]) {
            try {
                AdminSubscriptionView::jobFlags($row, $kind, [], $record);
                self::fail('accepted: ' . $case);
            } catch (InvalidArgumentException $e) {
                self::assertStringContainsString('dry run', $e->getMessage(), $case);
            }
        }
    }

    public function testEveryOfferedKindIsAJobKind(): void
    {
        foreach (AdminSubscriptionView::JOB_LABELS as $kind => $label) {
            self::assertArrayHasKey($kind, ArchiveJob::KINDS, $kind);
            self::assertNotSame('', $label);
        }
        self::assertArrayNotHasKey('cleanup', AdminSubscriptionView::JOB_LABELS);
        self::assertArrayNotHasKey('purge', AdminSubscriptionView::JOB_LABELS);
        self::assertArrayNotHasKey('adopt', AdminSubscriptionView::JOB_LABELS);
    }

    /** Design 8.2: the rebuild's comparison and the repair's dry run, in plain lines for the page that confirms the real run. */
    public function testTheDryRunsOfRebuildAndRepairAreSummed(): void
    {
        $cli = __DIR__ . '/fixtures/contract/cli/';
        $rebuild = AdminSubscriptionView::jobSummary('rebuild-dry-run', json_decode((string) file_get_contents($cli . 'archive-rebuild-dry-run.json'), true));
        self::assertSame([
            'The index of example.test was rebuilt beside the current one from a checkpoint and 4 later snapshots, and compared with it. Nothing was changed.',
            'The rebuilt index agrees with the current one: 8801 messages still in the mailboxes, 39512 contents, 31422 removed.',
        ], $rebuild['lines']);
        self::assertSame(['Mailbox', 'Still in the mailbox (now / rebuilt)', 'Contents (now / rebuilt)', 'Removed (now / rebuilt)', 'Agrees'], $rebuild['table']['head']);
        self::assertSame([['alice@example.test', '8801 / 8801', '39512 / 39512', '31422 / 31422', 'yes']], $rebuild['table']['rows']);

        $differs = json_decode((string) file_get_contents($cli . 'archive-rebuild-dry-run.json'), true);
        $differs['mailboxes'][0]['rebuilt']['removed'] = 31400;
        $differs['total']['rebuilt']['removed'] = 31400;
        $d = AdminSubscriptionView::jobSummary('rebuild-dry-run', $differs);
        self::assertSame('The rebuilt index differs from the current one for 1 mailbox: now 8801 messages still in the mailboxes, 39512 contents, 31422 removed; rebuilt 8801, 39512, 31400.', $d['lines'][1]);
        self::assertSame('no', $d['table']['rows'][0][4]);

        $repair = AdminSubscriptionView::jobSummary('repair-dry-run', json_decode((string) file_get_contents($cli . 'archive-repair-dry-run.json'), true));
        self::assertSame([
            'The damaged packs of the archive of example.test hold 3 archived contents. Nothing was changed.',
            '2 are still in the mailboxes and are archived again by the next run after the repair.',
            '1 is no longer in any mailbox: its archived copy is the only one, and it is lost unless the repair can salvage it:',
            'alice@example.test, INBOX.Work, received 2019-05-14T09:30:00Z, deleted from the mailbox (content 688fdb422d5c65da55cbf8950a2e2530179f03a942f2ab5e11889c007ad9a732)',
        ], $repair['lines']);
        self::assertSame([['alice@example.test', '2', '1']], $repair['table']['rows']);
        self::assertSame(['Mailbox', 'Still in the mailbox', 'Lost'], $repair['table']['head']);
    }

    public function testAJobsResultIsSummed(): void
    {
        $cli = __DIR__ . '/fixtures/contract/cli/';
        $dry = AdminSubscriptionView::jobSummary('removal-dry-run', json_decode((string) file_get_contents($cli . 'archive-dry-run.json'), true));
        self::assertSame(['Mail received before 2024-11-06 would be removed from the mailboxes now: 30211 messages (2.7 GiB). Nothing was removed.'], $dry['lines']);
        self::assertSame([['alice@example.test', '30211', '2.7 GiB', '77', '12', '1']], $dry['table']['rows']);

        $run = AdminSubscriptionView::jobSummary('archive', json_decode((string) file_get_contents($cli . 'archive-grace.json'), true));
        self::assertSame(['mailonly.example.test: 37 messages archived; removal waits for its grace period until 2026-11-07T14:05:00Z.', 'Removal: waits for its grace period until 2026-11-07T14:05:00Z.'], $run['lines']);
        $stopped = AdminSubscriptionView::jobSummary('archive', json_decode((string) file_get_contents($cli . 'archive-stopped.json'), true));
        self::assertSame('Removal: stopped after 412 messages (the inventory could not be reloaded between folders (the panel did not answer)).', $stopped['lines'][1]);

        $other = AdminSubscriptionView::jobSummary('ack', ['archive' => self::ARCHIVE, 'note' => '<b>x</b>']);
        self::assertSame([], $other['lines']);
        self::assertStringContainsString('"archive": "' . self::ARCHIVE . '"', $other['json']);
        self::assertSame(['lines' => [], 'table' => null, 'json' => ''], AdminSubscriptionView::jobSummary('archive', null));
    }
}
