<?php

declare(strict_types=1);

namespace Noiz\Relical\Tests;

use InvalidArgumentException;
use Noiz\Relical\DomainSettings;
use Noiz\Relical\EffectiveSettings;
use Noiz\Relical\Settings;
use Noiz\Relical\SubscriptionSettings;
use PHPUnit\Framework\TestCase;

/**
 * Design 4.6, the resolution: settings per subscription (client, else
 * administrator, else global; a client value outside the limits ignored,
 * never clamped) and the per-domain table, row by row.
 */
final class EffectiveSettingsTest extends TestCase
{
    private const ACCOUNT = '5';

    /** @param array<string, string> $global stored pm_Settings */
    private static function effective(array $global = []): EffectiveSettings
    {
        return EffectiveSettings::fromSettings(new Settings(static fn (string $name, ?string $default): ?string => $global[$name] ?? $default));
    }

    /**
     * @param array<string, mixed> $admin
     * @param array<string, mixed> $client
     * @return array<string, mixed>
     */
    private static function doc(array $admin = [], array $client = []): array
    {
        $doc = SubscriptionSettings::blank('17');
        $doc['admin'] = array_replace($doc['admin'], $admin);
        $doc['client'] = array_replace($doc['client'], $client);

        return $doc;
    }

    private static function ack(): array
    {
        return ['at' => '2026-11-05T09:12:00Z', 'by' => 'cust1'];
    }

    // ----- settings -----

    public function testNothingSetGivesTheGlobalDefaults(): void
    {
        $s = self::effective()->subscription(self::doc());

        self::assertSame(['value' => 'copy', 'source' => 'global', 'ignored' => null], $s['mode']);
        self::assertSame(['value' => 365, 'source' => 'global', 'ignored' => null], $s['age_days']);
        self::assertSame(['value' => 24, 'source' => 'global', 'ignored' => null], $s['interval_hours']);
        self::assertSame(['value' => true, 'source' => 'global', 'ignored' => null], $s['keep_flagged']);
        self::assertSame(['value' => null, 'source' => 'global', 'ignored' => null], $s['retention']);
        self::assertFalse($s['single_copy_ack']);
        self::assertSame($s, self::effective()->withoutOwnSettings());
    }

    public function testTheGlobalDefaultsComeFromTheSettings(): void
    {
        $s = self::effective([
            'archive_interval_hours' => '6', 'archive_mode' => 'copy-delete', 'archive_age_days' => '400', 'archive_keep_flagged' => '0',
        ])->withoutOwnSettings();

        self::assertSame(['copy-delete', 400, 6, false], [$s['mode']['value'], $s['age_days']['value'], $s['interval_hours']['value'], $s['keep_flagged']['value']]);
    }

    /**
     * Every setting through its three levels and each limit case.
     *
     * @return iterable<string, array{array<string, string>, array<string, mixed>, array<string, mixed>, string, mixed, string, ?string}>
     *   global, admin, client, key, value in force, its source, a phrase of why the client's value is ignored (null: none ignored)
     */
    public static function settingRows(): iterable
    {
        // mode
        yield 'mode: client copy' => [[], [], ['mode' => 'copy'], 'mode', 'copy', 'client', null];
        yield 'mode: client copy-delete with the tick' => [[], [], ['mode' => 'copy-delete', 'single_copy_ack' => self::ack()], 'mode', 'copy-delete', 'client', null];
        yield 'mode: client copy-delete without the tick' => [[], [], ['mode' => 'copy-delete'], 'mode', 'copy', 'global', 'tick'];
        yield 'mode: client copy-delete without the tick, admin set' => [[], ['mode' => 'copy'], ['mode' => 'copy-delete'], 'mode', 'copy', 'admin', 'tick'];
        yield 'mode: locked' => [[], ['locks' => ['mode'], 'mode' => 'copy'], ['mode' => 'copy-delete', 'single_copy_ack' => self::ack()], 'mode', 'copy', 'admin', 'locked by the administrator'];
        yield 'mode: not in client_may' => [['client_may' => 'interval,copies'], [], ['mode' => 'copy-delete', 'single_copy_ack' => self::ack()], 'mode', 'copy', 'global', 'clients may not choose'];
        yield 'mode: age locked does not lock the mode' => [[], ['locks' => ['age']], ['mode' => 'copy-delete', 'single_copy_ack' => self::ack()], 'mode', 'copy-delete', 'client', null];
        yield 'mode: admin over global' => [['archive_mode' => 'copy-delete'], ['mode' => 'copy'], [], 'mode', 'copy', 'admin', null];
        // age: allowed with `mode`, locked separately
        yield 'age: client honoured with mode allowed' => [[], [], ['age_days' => 730], 'age_days', 730, 'client', null];
        yield 'age: client honoured with mode locked but age not' => [[], ['locks' => ['mode']], ['age_days' => 730], 'age_days', 730, 'client', null];
        yield 'age: ignored when age is locked' => [[], ['locks' => ['age'], 'age_days' => 500], ['age_days' => 730], 'age_days', 500, 'admin', 'locked by the administrator'];
        yield 'age: ignored when age is locked, no override' => [[], ['locks' => ['age']], ['age_days' => 730], 'age_days', 365, 'global', 'locked'];
        yield 'age: ignored without mode in client_may' => [['client_may' => 'interval,copies,domain_off'], [], ['age_days' => 730], 'age_days', 365, 'global', 'clients may not choose'];
        yield 'age: ignored below client_min_age_days, not clamped' => [['client_min_age_days' => '180'], [], ['age_days' => 90], 'age_days', 365, 'global', 'below the 180 days'];
        yield 'age: exactly client_min_age_days' => [['client_min_age_days' => '180'], [], ['age_days' => 180], 'age_days', 180, 'client', null];
        yield 'age: below the minimum falls to the admin' => [['client_min_age_days' => '180'], ['age_days' => 1000], ['age_days' => 179], 'age_days', 1000, 'admin', 'below'];
        yield 'age: admin below the client minimum still applies' => [['client_min_age_days' => '180'], ['age_days' => 60], [], 'age_days', 60, 'admin', null];
        // interval
        yield 'interval: client' => [[], [], ['interval_hours' => 12], 'interval_hours', 12, 'client', null];
        yield 'interval: not among client_intervals' => [['client_intervals' => '24,12'], [], ['interval_hours' => 6], 'interval_hours', 24, 'global', 'not among the intervals'];
        yield 'interval: locked' => [[], ['locks' => ['interval'], 'interval_hours' => 6], ['interval_hours' => 12], 'interval_hours', 6, 'admin', 'locked'];
        yield 'interval: not in client_may' => [['client_may' => 'mode'], [], ['interval_hours' => 12], 'interval_hours', 24, 'global', 'clients may not choose'];
        yield 'interval: no interval offered' => [['client_intervals' => ''], [], ['interval_hours' => 12], 'interval_hours', 24, 'global', 'not among'];
        // copies
        yield 'copies: client' => [[], [], ['backup_last' => 40], 'retention', ['daily' => 0, 'weekly' => 0, 'monthly' => 0, 'last' => 40], 'client', null];
        yield 'copies: exactly backup_last_max' => [['backup_last_max' => '40'], [], ['backup_last' => 40], 'retention', ['daily' => 0, 'weekly' => 0, 'monthly' => 0, 'last' => 40], 'client', null];
        yield 'copies: above backup_last_max, not clamped' => [['backup_last_max' => '20'], [], ['backup_last' => 21], 'retention', null, 'global', 'more than the 20'];
        yield 'copies: none is not a choice' => [[], [], ['backup_last' => 0], 'retention', null, 'global', 'no backup copy'];
        yield 'copies: locked, admin retention' => [[], ['locks' => ['copies'], 'backup_retention' => ['daily' => 7, 'weekly' => 4, 'monthly' => 0, 'last' => 0]], ['backup_last' => 40], 'retention', ['daily' => 7, 'weekly' => 4, 'monthly' => 0, 'last' => 0], 'admin', 'locked'];
        yield 'copies: not in client_may' => [['client_may' => 'mode'], [], ['backup_last' => 40], 'retention', null, 'global', 'clients may not choose'];
        yield 'copies: clients may keep none' => [['backup_last_max' => '0'], [], ['backup_last' => 1], 'retention', null, 'global', 'more than the 0'];
        // keep_flagged is the administrator's only
        yield 'keep_flagged: admin' => [[], ['keep_flagged' => false], [], 'keep_flagged', false, 'admin', null];
        yield 'keep_flagged: global' => [['archive_keep_flagged' => '0'], [], [], 'keep_flagged', false, 'global', null];
    }

    /**
     * @dataProvider settingRows
     * @param array<string, string> $global
     * @param array<string, mixed>  $admin
     * @param array<string, mixed>  $client
     */
    public function testEachSettingResolvesByItsLevels(array $global, array $admin, array $client, string $key, mixed $value, string $source, ?string $why): void
    {
        $got = self::effective($global)->subscription(self::doc($admin, $client))[$key];

        self::assertSame($value, $got['value']);
        self::assertSame($source, $got['source']);
        if ($why === null) {
            self::assertNull($got['ignored']);
        } else {
            self::assertIsString($got['ignored']);
            self::assertStringContainsString($why, $got['ignored']);
        }
    }

    public function testTheTickIsReportedWhateverTheMode(): void
    {
        $e = self::effective();
        self::assertTrue($e->subscription(self::doc(['locks' => ['mode']], ['mode' => 'copy-delete', 'single_copy_ack' => self::ack()]))['single_copy_ack']);
        self::assertFalse($e->subscription(self::doc([], ['mode' => 'copy']))['single_copy_ack']);
    }

    public function testTheClientMayRule(): void
    {
        $e = self::effective(['client_may' => 'mode,domain_off']);

        self::assertTrue($e->clientMay('mode', []));
        self::assertTrue($e->clientMay('age', []), 'the age comes with the mode');
        self::assertTrue($e->clientMay('age', ['mode']), 'locking the mode leaves the age');
        self::assertFalse($e->clientMay('age', ['age']));
        self::assertFalse($e->clientMay('mode', ['mode']));
        self::assertTrue($e->clientMay('domain_off', ['mode']));
        self::assertFalse($e->clientMay('domain_off', ['domain_off']));
        self::assertFalse($e->clientMay('interval', []));
        self::assertFalse($e->clientMay('copies', []));
        self::assertFalse(self::effective(['client_may' => 'interval'])->clientMay('age', []));

        $this->expectException(InvalidArgumentException::class);
        $e->clientMay('keep_flagged', []);
    }

    public function testUnreadableGlobalLimitsAllowTheClientNothing(): void
    {
        $s = self::effective(['client_may' => 'mode,everything', 'client_min_age_days' => 'x'])
            ->subscription(self::doc([], ['mode' => 'copy-delete', 'single_copy_ack' => self::ack(), 'age_days' => 100, 'interval_hours' => 12, 'backup_last' => 3]));

        foreach (['mode', 'age_days', 'interval_hours', 'retention'] as $key) {
            self::assertNotSame('client', $s[$key]['source'], $key);
        }
    }

    // ----- the contract fixtures -----

    public function testTheContractFixturesResolveToTheContractInventory(): void
    {
        $fixtures = __DIR__ . '/fixtures/contract/';
        $doc = SubscriptionSettings::decode((string) file_get_contents($fixtures . 'subscription-settings.json'), '17');
        $record = DomainSettings::decode((string) file_get_contents($fixtures . 'domain-settings.json'), SettingsFakes::SHOP_GUID);
        $inventory = json_decode((string) file_get_contents($fixtures . 'inventory.json'), true);
        $want = $inventory['subscriptions'][0];
        $e = self::effective();

        $archive = $e->archiveValues($doc);
        foreach (['mode', 'age_days', 'keep_flagged', 'interval_hours', 'single_copy_ack'] as $key) {
            self::assertSame($want['archive'][$key], $archive[$key], $key);
        }
        self::assertSame($want['retention'], $e->retention($doc));
        self::assertStringContainsString('locked', (string) $e->subscription($doc)['mode']['ignored']);

        $main = $e->domain($doc, null, ['account_id' => '5', 'main' => true, 'plan_item' => true, 'panel_suspended' => false]);
        $shop = $e->domain($doc, $record, ['account_id' => '5', 'main' => false, 'plan_item' => true, 'panel_suspended' => false]);
        foreach ([[$main, $want['archive']['domains'][0]], [$shop, $want['archive']['domains'][1]]] as [$got, $domain]) {
            self::assertSame($domain['state'], $got['state'], $domain['name']);
            self::assertSame($domain['enabled_by'], $got['enabled_by'], $domain['name']);
            self::assertSame($domain['frozen_by'], $got['frozen_by'], $domain['name']);
        }
    }

    // ----- domains -----

    /**
     * @param array<string, mixed> $admin  admin section
     * @param array<string, mixed> $client client section
     * @param array<string, mixed> $api    api section
     * @return array<string, mixed> a written record of account 5
     */
    private static function record(array $admin = [], array $client = [], array $api = [], string $account = self::ACCOUNT): array
    {
        $r = DomainSettings::blank(SettingsFakes::SHOP_GUID);
        $r['admin'] = array_replace($r['admin'], $admin);
        $r['client'] = array_replace($r['client'], $client);
        $r['api'] = array_replace($r['api'], $api);
        $r['rev'] = 3;
        $r['account_id'] = $account;
        $r['domain_id'] = '23';
        $r['subscription_id_at_write'] = '17';

        return $r;
    }

    /** @return array{account_id: string, main: bool, plan_item: bool, panel_suspended: bool} */
    private static function facts(bool $main = false, bool $plan = false, bool $suspended = false, string $account = self::ACCOUNT): array
    {
        return ['account_id' => $account, 'main' => $main, 'plan_item' => $plan, 'panel_suspended' => $suspended];
    }

    /**
     * Every row of the 4.6 table, and what each row wins over.
     *
     * @return iterable<string, array{array<string, mixed>, ?array<string, mixed>, array<string, mixed>, array<string, string>, int, bool, list<string>, list<string>}>
     *   subscription admin section, record, facts, global, row, on, enabled_by, off_by
     */
    public static function domainRows(): iterable
    {
        $mainPlan = self::facts(true, true);
        $offAll = ['client_may' => 'interval,mode,copies,domain_off'];

        yield 'row 1: admin off' => [[], self::record(['archive' => 'off']), self::facts(), [], 1, false, [], ['admin']];
        yield 'row 1: admin off wins over the plan' => [[], self::record(['archive' => 'off']), $mainPlan, [], 1, false, [], ['admin']];
        yield 'row 1: admin off wins over the api' => [[], self::record(['archive' => 'off'], [], ['archive' => 'on']), $mainPlan, [], 1, false, [], ['admin']];
        yield 'row 1: every source that switched it off' => [[], self::record(['archive' => 'off'], ['off' => true], ['archive' => 'ended']), $mainPlan, $offAll, 1, false, [], ['admin', 'api', 'client']];
        yield 'row 2: admin on' => [[], self::record(['archive' => 'on']), self::facts(), [], 2, true, ['admin'], []];
        yield 'row 2: admin on wins over the api ended' => [[], self::record(['archive' => 'on'], [], ['archive' => 'ended']), $mainPlan, [], 2, true, ['admin'], []];
        yield 'row 2: admin on wins over the client off' => [[], self::record(['archive' => 'on'], ['off' => true]), self::facts(), $offAll, 2, true, ['admin'], []];
        yield 'row 2: admin on with the plan' => [[], self::record(['archive' => 'on']), $mainPlan, [], 2, true, ['admin', 'plan'], []];
        yield 'row 2: admin on with the api and the plan' => [[], self::record(['archive' => 'on'], [], ['archive' => 'on']), $mainPlan, [], 2, true, ['admin', 'api', 'plan'], []];
        yield 'row 3: client off where allowed' => [[], self::record([], ['off' => true]), $mainPlan, $offAll, 3, false, [], ['client']];
        yield 'row 3: client off wins over the api on' => [[], self::record([], ['off' => true], ['archive' => 'on']), $mainPlan, $offAll, 3, false, [], ['client']];
        yield 'row 3: client off and api ended' => [[], self::record([], ['off' => true], ['archive' => 'ended']), $mainPlan, $offAll, 3, false, [], ['api', 'client']];
        yield 'row 3 skipped: domain_off not in client_may' => [[], self::record([], ['off' => true]), $mainPlan, [], 6, true, ['plan'], []];
        yield 'row 3 skipped: domain_off locked' => [['locks' => ['domain_off']], self::record([], ['off' => true]), $mainPlan, $offAll, 6, true, ['plan'], []];
        yield 'row 4: api ended' => [[], self::record([], [], ['archive' => 'ended']), self::facts(), [], 4, false, [], ['api']];
        yield 'row 4: api ended wins over the plan' => [[], self::record([], [], ['archive' => 'ended']), $mainPlan, [], 4, false, [], ['api']];
        yield 'row 5: api on' => [[], self::record([], [], ['archive' => 'on']), self::facts(), [], 5, true, ['api'], []];
        yield 'row 5: api on with the plan' => [[], self::record([], [], ['archive' => 'on']), $mainPlan, [], 5, true, ['api', 'plan'], []];
        yield 'row 5: api on, plan item on a domain that is not the main one' => [[], self::record([], [], ['archive' => 'on']), self::facts(false, true), [], 5, true, ['api'], []];
        yield 'row 6: main domain with the plan item, no record' => [[], null, $mainPlan, [], 6, true, ['plan'], []];
        yield 'row 6: main domain with the plan item, automatic record' => [[], self::record(), $mainPlan, [], 6, true, ['plan'], []];
        yield 'row 7: main domain without the plan item' => [[], null, self::facts(true, false), [], 7, false, [], []];
        yield 'row 7: another domain with the plan item' => [[], null, self::facts(false, true), [], 7, false, [], []];
        yield 'row 7: api none, admin auto' => [[], self::record(), self::facts(), [], 7, false, [], []];
    }

    /**
     * @dataProvider domainRows
     * @param array<string, mixed>  $admin
     * @param ?array<string, mixed> $record
     * @param array<string, mixed>  $facts
     * @param array<string, string> $global
     * @param list<string>          $enabled
     * @param list<string>          $off
     */
    public function testEachRowOfTheDomainTable(array $admin, ?array $record, array $facts, array $global, int $row, bool $on, array $enabled, array $off): void
    {
        $got = self::effective($global)->domain(self::doc($admin), $record, $facts);

        self::assertSame($row, $got['row']);
        self::assertSame($on, $got['on']);
        self::assertSame($on ? 'active' : 'off', $got['state']);
        self::assertSame($enabled, $got['enabled_by']);
        self::assertSame($off, $got['off_by']);
        self::assertSame([], $got['frozen_by']);
        self::assertSame($record !== null, $got['record_applies']);
        self::assertFalse($got['other_account']);
    }

    /**
     * Every control-interface fixture that answers an archive, with the
     * `sources` it reports.
     *
     * @return iterable<string, array{array<string, mixed>, string}>
     */
    public static function apiArchiveFixtures(): iterable
    {
        $files = glob(__DIR__ . '/fixtures/contract/api/*.json');
        self::assertNotFalse($files);
        $found = 0;
        foreach ($files as $file) {
            $fixture = json_decode((string) file_get_contents($file), true, 512, JSON_THROW_ON_ERROR);
            if (!isset($fixture['response']['archive']['sources'])) {
                continue;
            }
            ++$found;
            yield basename($file) => [$fixture['response'], basename($file)];
        }
        self::assertGreaterThanOrEqual(8, $found);
    }

    /**
     * The answers of the control interface are built from domain(): fed
     * each fixture's `sources`, it gives the fixture's `on`, `state`,
     * `enabled_by` and `frozen_by` exactly, order included.
     *
     * @param array<string, mixed> $response
     * @dataProvider apiArchiveFixtures
     */
    public function testEachControlFixtureResolvesFromItsSources(array $response, string $name): void
    {
        $archive = $response['archive'];
        $sources = $archive['sources'];
        $doc = self::doc(['frozen' => $sources['admin_frozen']]);
        $record = self::record(
            ['archive' => $sources['admin_switch']],
            ['off' => $sources['client_off']],
            ['archive' => $sources['api'], 'frozen' => $sources['api_frozen']],
        );
        $facts = self::facts(
            $sources['plan_item'],
            $sources['plan_item'],
            $response['subscription']['panel_status'] !== 'active',
        );

        $got = self::effective(['client_may' => 'interval,mode,copies,domain_off'])->domain($doc, $record, $facts);

        self::assertSame($archive['on'], $got['on'], $name);
        self::assertSame($archive['state'], $got['state'], $name);
        self::assertSame($archive['enabled_by'], $got['enabled_by'], $name);
        self::assertSame($archive['frozen_by'], $got['frozen_by'], $name);
    }

    /** @return iterable<string, array{array<string, mixed>, array<string, mixed>, bool, list<string>}> */
    public static function freezes(): iterable
    {
        yield 'panel' => [[], [], true, ['panel']];
        yield 'admin' => [['frozen' => true], [], false, ['admin']];
        yield 'api' => [[], ['frozen' => true], false, ['api']];
        yield 'all three' => [['frozen' => true], ['frozen' => true], true, ['panel', 'admin', 'api']];
    }

    /**
     * @dataProvider freezes
     * @param array<string, mixed> $admin
     * @param array<string, mixed> $api
     * @param list<string>         $frozenBy
     */
    public function testAFreezeFreezesOnlyWhatIsOn(array $admin, array $api, bool $suspended, array $frozenBy): void
    {
        $e = self::effective();
        $on = $e->domain(self::doc($admin), self::record([], [], ['archive' => 'on'] + $api), self::facts(true, false, $suspended));
        self::assertTrue($on['on']);
        self::assertSame('frozen', $on['state']);
        self::assertSame($frozenBy, $on['frozen_by']);
        self::assertSame(['api'], $on['enabled_by']);

        // A freeze never turns archiving on: the same freezes on a domain nothing switched on.
        foreach ([self::record([], [], $api), self::record(['archive' => 'off'], [], ['archive' => 'on'] + $api), self::record([], [], ['archive' => 'ended'] + $api)] as $record) {
            $off = $e->domain(self::doc($admin), $record, self::facts(true, false, $suspended));
            self::assertFalse($off['on']);
            self::assertSame('off', $off['state']);
            self::assertSame([], $off['frozen_by']);
            self::assertSame([], $off['enabled_by']);
        }
    }

    public function testADomainRecordFollowsTheDomainToAnotherSubscriptionOfTheSameAccount(): void
    {
        // Written while the domain was in subscription 17; Plesk now lists it in 19 of the same account.
        $record = self::record(['archive' => 'auto'], ['off' => true], ['archive' => 'on', 'frozen' => true]);
        self::assertSame('17', $record['subscription_id_at_write']);
        $e = self::effective(['client_may' => 'interval,mode,copies,domain_off']);
        $in19 = SubscriptionSettings::blank('19');

        $got = $e->domain($in19, $record, self::facts());
        self::assertTrue($got['record_applies']);
        self::assertFalse($got['other_account']);
        self::assertSame(3, $got['row'], 'the client switch-off travelled with the domain');

        // The new subscription's own levels apply: it locks domain_off, so the switch-off no longer counts.
        $in19['admin']['locks'] = ['domain_off'];
        $got = $e->domain($in19, $record, self::facts());
        self::assertSame(5, $got['row']);
        self::assertSame(['api'], $got['enabled_by']);
        self::assertSame(['api'], $got['frozen_by'], 'the API freeze travelled too');
        $in19['admin']['frozen'] = true;
        self::assertSame(['admin', 'api'], $e->domain($in19, $record, self::facts())['frozen_by']);
    }

    public function testADomainRecordOfAnotherAccountIsIgnored(): void
    {
        $e = self::effective(['client_may' => 'interval,mode,copies,domain_off']);
        $records = [
            'admin on' => self::record(['archive' => 'on']),
            'admin off' => self::record(['archive' => 'off']),
            'client off' => self::record([], ['off' => true]),
            'api on, frozen' => self::record([], [], ['archive' => 'on', 'frozen' => true]),
            'api ended' => self::record([], [], ['archive' => 'ended']),
        ];
        foreach ($records as $what => $record) {
            foreach ([[self::facts(true, true, false, '6'), 6, true, ['plan']], [self::facts(false, false, false, '6'), 7, false, []]] as [$facts, $row, $on, $enabled]) {
                $got = $e->domain(self::doc(), $record, $facts);
                self::assertSame($row, $got['row'], $what);
                self::assertSame($on, $got['on'], $what);
                self::assertSame($enabled, $got['enabled_by'], $what);
                self::assertSame([], $got['off_by'], $what);
                self::assertSame([], $got['frozen_by'], $what);
                self::assertFalse($got['record_applies'], $what);
                self::assertTrue($got['other_account'], $what);
            }
        }
    }

    public function testARecordWithNoAccountYetIsAutomatic(): void
    {
        // The blank record (rev 0) of a domain that has none applies under any account and changes nothing.
        $got = self::effective()->domain(self::doc(), DomainSettings::blank(SettingsFakes::SHOP_GUID), self::facts(true, true, false, '6'));

        self::assertSame(6, $got['row']);
        self::assertTrue($got['record_applies']);
        self::assertFalse($got['other_account']);
    }

    public function testTheOneResolutionIsUsedByTheScreensTheRootScriptAndTheInventory(): void
    {
        $root = dirname(__DIR__) . '/plib/';
        foreach ([
            'controllers/IndexController.php' => 'EffectiveSettings::fromSettings(',
            'library/Relical/SettingsStore.php' => 'EffectiveSettings::fromSettings(',
            'library/Relical/SubscriptionSettings.php' => '$effective->clientMay(',
            'scripts/inventory.php' => 'EffectiveSettings::fromSettings(',
        ] as $file => $call) {
            self::assertStringContainsString($call, (string) file_get_contents($root . $file), $file);
        }
        // Nothing else reads what clients may change: the rule lives in clientMay() only.
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS)) as $file) {
            $name = $file->getFilename();
            if (!$file->isFile() || in_array($name, ['EffectiveSettings.php', 'Settings.php', 'IndexController.php'], true)) {
                continue;
            }
            self::assertDoesNotMatchRegularExpression("/\\['client_may'\\]/", (string) file_get_contents($file->getPathname()), $file->getPathname());
        }
    }
}
