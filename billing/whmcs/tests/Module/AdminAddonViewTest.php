<?php

declare(strict_types=1);

namespace Relical\Whmcs\Tests\Module;

use Illuminate\Database\Connection;
use Relical\Whmcs\Tests\Stubs\ActivityLog;
use Relical\Whmcs\Tests\Stubs\LocalApi;
use Relical\Whmcs\Tests\Stubs\ModuleCallLog;
use Relical\Whmcs\Tests\Support\FakeRelicalPlesk;
use Relical\Whmcs\Tests\Support\SqliteCapsule;
use Relical\Whmcs\Tests\Support\UsageEstate;
use Relical\Whmcs\Tests\Support\WhmcsTables;
use WHMCS\Module\Server\Relical\Admin\AddonFacts;
use WHMCS\Module\Server\Relical\Admin\StateSnapshots;
use WHMCS\Module\Server\Relical\Api\Credentials;
use WHMCS\Module\Server\Relical\Api\Exception\TransportException;
use WHMCS\Module\Server\Relical\Api\HttpTransportInterface;
use WHMCS\Module\Server\Relical\Billing\ReadingStore;
use WHMCS\Module\Server\Relical\Support\Factory;
use WHMCS\Module\Server\Relical\Whmcs\BindingRow;
use WHMCS\Module\Server\Relical\Whmcs\CapsuleRepository;
use WHMCS\Module\Server\Relical\Whmcs\Schema;

/**
 * The administrator's view of one archiving addon (plan W20, D6): the
 * custom buttons "Check state" (archive-get) and "Read usage now", and the
 * fields of the addon's admin tab, through the real entry points of
 * relical.php against the fake Relical for Plesk on the contract's sample
 * server. Neither button changes billing: Check state writes only the
 * state it was answered, Read usage now only the day's reading by the
 * cron's own rules, and nothing ever reaches the addon's admin notes.
 */
final class AdminAddonViewTest extends ModuleTestCase
{
    private const ZONE = 'Europe/Berlin';

    private const NOTES = 'Notes the administrator wrote.';

    /** Billing tables neither button may touch. */
    private const BILLING_TABLES = [
        'mod_relical_slots', 'mod_relical_charges', 'mod_relical_rebills', 'mod_relical_intents', 'mod_relical_recoveries',
        'tblinvoices', 'tblinvoiceitems', 'tblbillableitems',
    ];

    private Connection $db;

    private string $previousZone;

    private \DateTimeImmutable $now;

    private FakeRelicalPlesk $fake;

    private UsageEstate $estate;

    private int $server;

    private int $addon;

    private bool $unreachable = false;

    /** The transport fails with a message that carries the server key. */
    private bool $leakKey = false;

    protected function setUp(): void
    {
        parent::setUp();
        $this->previousZone = date_default_timezone_get();
        date_default_timezone_set(self::ZONE);
        $this->db = SqliteCapsule::connection();
        Schema::install($this->db);
        $this->estate = new UsageEstate($this->db);
        $this->server = $this->estate->server(UsageEstate::freshHost());
        $this->addon = $this->estate->addon($this->server, UsageEstate::GUID_EXAMPLE);
        $this->db->table('tblhostingaddons')->where('id', $this->addon)->update(['notes' => self::NOTES]);
        LocalApi::answer('DecryptPassword', ['result' => 'success', 'password' => FakeRelicalPlesk::ADMIN_KEY]);
        $this->fake = FakeRelicalPlesk::sampleServer();
        $test = $this;
        Factory::$transportFactory = static fn (): HttpTransportInterface => new class ($test) implements HttpTransportInterface {
            public function __construct(private readonly AdminAddonViewTest $test)
            {
            }

            public function post(Credentials $credentials, string $packet): string
            {
                return $this->test->exchange($credentials, $packet);
            }
        };
        $this->now = new \DateTimeImmutable('2026-11-06 13:00', new \DateTimeZone(self::ZONE));
        Factory::$clock = fn (): \DateTimeImmutable => $this->now;
    }

    protected function tearDown(): void
    {
        date_default_timezone_set($this->previousZone);
        parent::tearDown();
    }

    public function exchange(Credentials $credentials, string $packet): string
    {
        if ($this->unreachable) {
            throw new TransportException('Plesk at ' . $credentials->serverKey() . ' could not be reached: timed out');
        }
        if ($this->leakKey) {
            throw new TransportException('Plesk refused the key ' . FakeRelicalPlesk::ADMIN_KEY . ' at ' . $credentials->serverKey());
        }

        return $this->fake->post($credentials, $packet);
    }

    // ---- helpers ---------------------------------------------------------

    /** @return array<string, mixed> $params of a module call for the addon */
    private function params(?int $addonId = null): array
    {
        return $this->addonParams([
            'addonId' => $addonId ?? $this->addon,
            'serverid' => $this->server,
            'serverpassword' => FakeRelicalPlesk::ADMIN_KEY,
        ]);
    }

    /** @return array<string, string> */
    private function fields(?int $addonId = null): array
    {
        $fields = relical_AdminServicesTabFields($this->params($addonId));
        $this->assertNoKeyLeaked(implode("\n", $fields));

        return $fields;
    }

    /** @phpstan-impure */
    private function button(string $function, ?int $addonId = null): string
    {
        $result = ('relical_' . $function)($this->params($addonId));
        self::assertIsString($result);
        $this->assertNoKeyLeaked($result);

        return $result;
    }

    private function assertNoKeyLeaked(string $text): void
    {
        self::assertStringNotContainsString(FakeRelicalPlesk::ADMIN_KEY, $text);
        foreach (ActivityLog::messages() as $line) {
            self::assertStringNotContainsString(FakeRelicalPlesk::ADMIN_KEY, $line);
        }
        foreach (array_keys(ModuleCallLog::entries()) as $index) {
            self::assertStringNotContainsString(FakeRelicalPlesk::ADMIN_KEY, ModuleCallLog::masked($index));
        }
    }

    /** @return list<string> the operations that reached the fake, in order */
    private function operations(): array
    {
        return array_column($this->fake->calls(), 'operation');
    }

    /** @return array<string, list<string>> every row of the billing tables and of WHMCS's addon table, sorted */
    private function billing(): array
    {
        $out = [];
        foreach ([...self::BILLING_TABLES, 'tblhostingaddons'] as $table) {
            $rows = array_map(static fn (object $row): string => json_encode((array) $row, JSON_THROW_ON_ERROR), $this->db->table($table)->get()->all());
            sort($rows);
            $out[$table] = $rows;
        }

        return $out;
    }

    /** @return array<string, array{int, string}> day => [bytes, source] */
    private function readings(int $addonId): array
    {
        $out = [];
        foreach ((new ReadingStore($this->db, new \DateTimeZone(self::ZONE)))->series($addonId)->all() as $reading) {
            $out[$reading->day()] = [$reading->billedBytes(), $reading->source()];
        }

        return $out;
    }

    private function setting(string $name, string $value): void
    {
        $this->db->table('tbladdonmodules')->where('module', 'relicalbilling')->where('setting', $name)->delete();
        WhmcsTables::insert($this->db, 'tbladdonmodules', ['module' => 'relicalbilling', 'setting' => $name, 'value' => $value]);
    }

    private function slot(string $start, string $end, int $charged): void
    {
        $this->db->table('mod_relical_slots')->insert([
            'addon_id' => $this->addon, 'slot_start' => $start, 'slot_end' => $end, 'terms_id' => 1, 'currency_code' => 'ZAR',
            'block_cents' => 1000, 'block_bytes' => 100_000_000_000, 'floor_blocks' => 1, 'charged_blocks' => $charged,
            'shortfall_since' => null, 'version' => 1,
        ]);
    }

    /** The addon bound to the sample server's shop domain (not a main domain), its binding ended. */
    private function endedShopAddon(): int
    {
        $shop = $this->estate->addon($this->server, UsageEstate::GUID_SHOP, 'shop.example.test');
        $repo = new CapsuleRepository($this->db);
        $binding = $repo->binding($shop);
        self::assertNotNull($binding);
        // The sample server's shop.example.test is domain 23 of subscription 17.
        $repo->saveBinding($binding->with(['domainId' => 23, 'state' => BindingRow::ENDED]));

        return $shop;
    }

    // ---- the buttons -----------------------------------------------------

    public function testTheTwoButtonsNameFunctionsOfTheModule(): void
    {
        $buttons = relical_AdminCustomButtonArray();

        self::assertSame(['Check state' => 'CheckState', 'Read usage now' => 'ReadUsageNow'], $buttons);
        foreach ($buttons as $function) {
            self::assertTrue(function_exists('relical_' . $function), 'relical_' . $function);
        }
    }

    public function testBeforeAnyButtonTheFieldsSayWhatIsNotKnownYet(): void
    {
        self::assertSame([
            'Archived domain' => 'example.test',
            'Binding' => 'bound',
            'Plesk server' => 'Server record #' . $this->server,
            'Plesk subscription' => 'example.test (id 17)',
            'Plesk domain' => 'id 17, GUID ' . UsageEstate::GUID_EXAMPLE,
            'Archive' => 'not created yet',
            'Archive state' => 'not checked yet: press Check state',
            'Enabled by' => 'not checked yet',
            'Frozen by' => 'not checked yet',
            'Mode' => 'not checked yet',
            'Whose storage' => 'not checked yet',
            'Last archive run' => 'not checked yet',
            'Size' => 'not read yet',
            'Billable blocks' => 'none yet',
            'Last usage read' => 'never',
            'This slot' => 'no slot stored for today yet',
            'Relical for WHMCS' => '<a href="addonmodules.php?module=relicalbilling&amp;addon=' . $this->addon . '#relical-addon-' . $this->addon . '">Open in Relical for WHMCS</a>',
        ], $this->fields());
        self::assertSame([], $this->fake->calls(), 'the fields never call Plesk');
    }

    public function testCheckStateAsksPleskAndTheFieldsShowItsAnswer(): void
    {
        $before = $this->billing();

        self::assertSame('success', $this->button('CheckState'));

        self::assertSame(['archive-get'], $this->operations());
        $fields = $this->fields();
        self::assertSame('active, checked 2026-11-06 13:00', $fields['Archive state']);
        self::assertSame('plan', $fields['Enabled by']);
        self::assertSame('nothing', $fields['Frozen by']);
        self::assertSame('copy', $fields['Mode']);
        self::assertSame('provider (our storage)', $fields['Whose storage']);
        self::assertSame('2026-11-06 04:41, last success 2026-11-06 04:41', $fields['Last archive run']);
        self::assertSame($before, $this->billing(), 'Check state changes no billing and no addon row');
        self::assertSame([], $this->readings($this->addon));
        self::assertSame(['archive-get'], $this->operations(), 'the fields never call Plesk');
        self::assertContains('Relical for WHMCS: add-on ' . $this->addon . ', example.test: state checked in Plesk: active', ActivityLog::messages());
    }

    public function testCheckStateFollowsADomainRenamedInPlesk(): void
    {
        $this->fake->renameDomain(UsageEstate::GUID_EXAMPLE, 'renamed.example.test');

        self::assertSame('success', $this->button('CheckState'));

        self::assertSame('renamed.example.test', (new CapsuleRepository($this->db))->binding($this->addon)?->domainName);
        self::assertSame('renamed.example.test', $this->fields()['Archived domain']);
    }

    public function testCheckStateWithPleskUnreachableIsAnErrorAndKeepsTheLastAnswer(): void
    {
        self::assertSame('success', $this->button('CheckState'));
        $this->estate->newProcess();
        $this->now = $this->now->modify('+1 hour');
        $this->unreachable = true;

        $result = $this->button('CheckState');

        self::assertStringStartsWith('Relical for WHMCS could not check the state of add-on ' . $this->addon . ':', $result);
        self::assertStringContainsString('could not be reached', $result);
        self::assertSame('active, checked 2026-11-06 13:00', $this->fields()['Archive state']);
    }

    public function testCheckStateOfAnAddonWithoutADomainIsAnErrorAndCallsNothing(): void
    {
        $other = WhmcsTables::insert($this->db, 'tblhostingaddons', [
            'hostingid' => 1, 'addonid' => 1, 'userid' => 301, 'server' => $this->server, 'billingcycle' => 'Monthly',
            'status' => 'Pending', 'paymentmethod' => 'banktransfer',
        ]);

        self::assertSame('Add-on ' . $other . ' archives no domain yet: there is nothing to check in Plesk', $this->button('CheckState', $other));
        self::assertSame([], $this->fake->calls());
        self::assertSame('none chosen yet', $this->fields($other)['Archived domain']);
    }

    public function testCheckStateOfAnEndedArchiveAsksPleskWithoutChangingTheBinding(): void
    {
        $repo = new CapsuleRepository($this->db);
        $binding = $repo->binding($this->addon);
        self::assertNotNull($binding);
        $repo->saveBinding($binding->with(['state' => BindingRow::ENDED]));

        self::assertSame('success', $this->button('CheckState'));

        self::assertSame(['archive-get'], $this->operations());
        self::assertSame(BindingRow::ENDED, $repo->binding($this->addon)?->state);
        self::assertSame('ended', $this->fields()['Binding']);
    }

    public function testCheckStateOfAnEndedArchiveRemovedInPleskIsAnErrorAndTheBindingStaysEnded(): void
    {
        $shop = $this->endedShopAddon();
        $this->fake->removeDomain(UsageEstate::GUID_SHOP);

        $result = $this->button('CheckState', $shop);

        self::assertStringStartsWith('Relical for WHMCS could not check the state of add-on ' . $shop . ':', $result);
        self::assertSame(['archive-get'], $this->operations());
        self::assertSame(BindingRow::ENDED, (new CapsuleRepository($this->db))->binding($shop)?->state);
    }

    public function testCheckStateOfAnEndedArchiveMovedToAnotherAccountIsAnErrorAndTheBindingStaysEnded(): void
    {
        $shop = $this->endedShopAddon();
        $this->fake->addAccount('90', 'bob');
        $this->fake->addSubscription('90', 'other.example.test', '90', '1e2f3a4b-5c6d-4e7f-8a9b-0c1d2e3f4a5b');
        $this->fake->moveDomain(UsageEstate::GUID_SHOP, '90');

        $result = $this->button('CheckState', $shop);

        self::assertStringStartsWith('Relical for WHMCS could not check the state of add-on ' . $shop . ':', $result);
        self::assertSame(['archive-get'], $this->operations());
        self::assertSame(BindingRow::ENDED, (new CapsuleRepository($this->db))->binding($shop)?->state);
    }

    public function testCheckStateMasksTheServerKeyInItsError(): void
    {
        $this->leakKey = true;

        $result = $this->button('CheckState');

        self::assertStringStartsWith('Relical for WHMCS could not check the state of add-on ' . $this->addon . ':', $result);
        self::assertStringContainsString('Plesk refused the key *** at', $result);
    }

    public function testReadUsageNowMasksTheServerKeyInItsError(): void
    {
        $this->leakKey = true;

        $result = $this->button('ReadUsageNow');

        self::assertStringStartsWith('Relical for WHMCS could not read the usage of add-on ' . $this->addon . ':', $result);
        self::assertStringContainsString('Plesk refused the key *** at', $result);
    }

    public function testTheCheckedStateIsShownForItsKeepingDaysAndThenNoMore(): void
    {
        self::assertSame('success', $this->button('CheckState'));
        $checked = $this->now;

        $this->now = $checked->modify('+' . StateSnapshots::KEEP_DAYS . ' days')->modify('-1 minute');
        self::assertSame('active, checked 2026-11-06 13:00', $this->fields()['Archive state']);

        $this->now = $checked->modify('+' . StateSnapshots::KEEP_DAYS . ' days')->modify('+1 minute');
        self::assertSame('not checked yet: press Check state', $this->fields()['Archive state']);
        self::assertSame('not checked yet', $this->fields()['Mode']);
    }

    public function testACallForAProductIsRefused(): void
    {
        $params = $this->params();
        unset($params['addonId']);

        self::assertSame('Relical for WHMCS runs on product addons only: this call names no addon', relical_CheckState($params));
        self::assertSame('Relical for WHMCS runs on product addons only: this call names no addon', relical_ReadUsageNow($params));
        self::assertSame(['Relical for WHMCS' => 'Relical for WHMCS runs on product addons only: this call names no addon'], relical_AdminServicesTabFields($params));
        self::assertSame([], $this->fake->calls());
    }

    public function testReadUsageNowRecordsTheDaysReadingAsTheCronDoes(): void
    {
        $before = $this->billing();

        self::assertSame('success', $this->button('ReadUsageNow'));

        self::assertSame(['usage'], $this->operations());
        self::assertSame(['2026-11-06' => [141_733_920_768, 'read']], $this->readings($this->addon));
        self::assertSame('a3f9c2e17b4d5a608', (new CapsuleRepository($this->db))->binding($this->addon)?->archiveId);
        $after = $this->billing();
        self::assertSame($before, $after, 'Read usage now raises no charge and changes no addon row');
        $fields = $this->fields();
        self::assertSame('a3f9c2e17b4d5a608', $fields['Archive']);
        self::assertSame('141.7 GB on our storage, measured 2026-11-06 04:41', $fields['Size']);
        self::assertSame('2 of 100 GB', $fields['Billable blocks']);
        self::assertSame('2026-11-06 13:00 (measured)', $fields['Last usage read']);
        self::assertContains('Relical for WHMCS: add-on ' . $this->addon . ', example.test: usage read from Plesk', ActivityLog::messages());
    }

    public function testReadUsageNowReadsOnlyThisAddon(): void
    {
        $shop = $this->estate->addon($this->server, UsageEstate::GUID_SHOP, 'shop.example.test');

        self::assertSame('success', $this->button('ReadUsageNow'));

        self::assertSame([], $this->readings($shop));
        self::assertCount(1, $this->readings($this->addon));
    }

    public function testReadUsageNowNeverLowersTheDaysFigure(): void
    {
        self::assertSame('success', $this->button('ReadUsageNow'));
        $this->fake->setSizes(UsageEstate::GUID_EXAMPLE, 1_000, 1_000, '2026-11-06T10:00:00Z');
        $this->estate->newProcess();

        self::assertSame('success', $this->button('ReadUsageNow'));

        self::assertSame(['2026-11-06' => [141_733_920_768, 'read']], $this->readings($this->addon));
    }

    public function testReadUsageNowWithPleskUnreachableIsAnErrorAndCarriesTheLastFigure(): void
    {
        self::assertSame('success', $this->button('ReadUsageNow'));
        $this->estate->newProcess();
        $this->now = $this->now->modify('+1 day');
        $this->unreachable = true;

        $result = $this->button('ReadUsageNow');

        self::assertStringStartsWith('Relical for WHMCS could not read the usage of add-on ' . $this->addon . ':', $result);
        self::assertStringContainsString('could not be reached', $result);
        self::assertSame([
            '2026-11-06' => [141_733_920_768, 'read'],
            '2026-11-07' => [141_733_920_768, 'carried'],
        ], $this->readings($this->addon));
    }

    public function testReadUsageNowBeforeAnyFigureWithPleskUnreachableWritesNothing(): void
    {
        $this->unreachable = true;

        self::assertStringContainsString('could not be reached', $this->button('ReadUsageNow'));

        self::assertSame([], $this->readings($this->addon));
        self::assertSame('not read yet', $this->fields()['Size']);
    }

    public function testReadUsageNowOfADomainMissingFromPleskIsAnError(): void
    {
        $this->fake->removeSubscription('17');
        $this->fake->coreRun('2026-11-06T11:00:00Z');

        self::assertSame(
            'Relical for WHMCS could not read the usage of add-on ' . $this->addon . ': Plesk lists no archive for example.test; its last size is carried',
            $this->button('ReadUsageNow')
        );
        self::assertSame([], $this->readings($this->addon));
    }

    public function testReadUsageNowOfABlockedArchiveIsAnErrorThatCarriesTheLastFigure(): void
    {
        $twin = $this->estate->addon($this->server, UsageEstate::GUID_TWIN, 'twin.example.test');

        self::assertSame(
            'Relical for WHMCS could not read the usage of add-on ' . $twin . ': Plesk gives no measured size for twin.example.test (its archive is blocked); its last size is carried',
            $this->button('ReadUsageNow', $twin)
        );
        self::assertSame([], $this->readings($twin));
    }

    public function testReadUsageNowOfAnUnknownDestinationOwnerIsAnErrorThatCarriesTheLastFigure(): void
    {
        self::assertSame('success', $this->button('ReadUsageNow'));
        $this->estate->newProcess();
        $this->now = $this->now->modify('+1 day');
        $this->fake->setDestinationOwner(UsageEstate::GUID_EXAMPLE, 'partner');
        $this->fake->coreRun('2026-11-07T11:00:00Z');

        self::assertSame(
            'Relical for WHMCS could not read the usage of add-on ' . $this->addon . ': Plesk gives no measured size for example.test (unknown destination owner "partner"); its last size is carried',
            $this->button('ReadUsageNow')
        );
        self::assertSame([
            '2026-11-06' => [141_733_920_768, 'read'],
            '2026-11-07' => [141_733_920_768, 'carried'],
        ], $this->readings($this->addon));
    }

    public function testReadUsageNowWithAnUnreadableBilledSizeSettingIsRefusedAndCallsNothing(): void
    {
        $this->setting('archive_billed_size', 'both');

        $result = $this->button('ReadUsageNow');

        self::assertStringStartsWith('Relical for WHMCS could not read the usage of add-on ' . $this->addon . ': no new size is recorded until the setting is corrected: ', $result);
        self::assertStringContainsString('"both"', $result);
        self::assertSame([], $this->fake->calls());
        self::assertSame([], $this->readings($this->addon));
    }

    public function testReadUsageNowWithAScopeThatCannotBeReadIsRefusedAndCallsNothing(): void
    {
        $this->setting('scope_client_ids', '301,abc');

        $result = $this->button('ReadUsageNow');

        self::assertStringStartsWith('Relical for WHMCS could not read the usage of add-on ' . $this->addon . ': no usage is read until the setting is corrected: ', $result);
        self::assertSame([], $this->fake->calls());
        self::assertSame([], $this->readings($this->addon));
    }

    public function testReadUsageNowFollowsTheScopeGuard(): void
    {
        $this->setting('scope_client_ids', '999');

        self::assertSame(
            'Relical for WHMCS could not read the usage of add-on ' . $this->addon . ': Relical for WHMCS is limited to test clients',
            $this->button('ReadUsageNow')
        );
        self::assertSame([], $this->fake->calls());
        self::assertSame([], $this->readings($this->addon));
    }

    public function testReadUsageNowOfAnAddonWithoutALiveDomainIsAnError(): void
    {
        $repo = new CapsuleRepository($this->db);
        $binding = $repo->binding($this->addon);
        self::assertNotNull($binding);
        $repo->saveBinding($binding->with(['state' => BindingRow::ENDED]));

        self::assertSame(
            'Relical for WHMCS could not read the usage of add-on ' . $this->addon . ': it archives no domain any more',
            $this->button('ReadUsageNow')
        );
        self::assertSame([], $this->fake->calls());
    }

    // ---- the fields ------------------------------------------------------

    public function testTheFieldsShowThisSlotsChargedAndPeakBlocks(): void
    {
        $this->slot('2026-10-03', '2026-11-02', 4);
        $this->slot('2026-11-03', '2026-12-02', 3);

        self::assertSame('success', $this->button('ReadUsageNow'));

        self::assertSame('2026-11-03 to 2026-12-02: 3 blocks charged, peak 2 blocks', $this->fields()['This slot']);
    }

    public function testTheFieldsOfTheClientsOwnStorageShowNoSizeOnOurs(): void
    {
        $this->fake->setDestinationOwner(UsageEstate::GUID_EXAMPLE, 'client');
        $this->fake->coreRun('2026-11-06T11:00:00Z');

        self::assertSame('success', $this->button('ReadUsageNow'));
        self::assertSame('success', $this->button('CheckState'));

        $fields = $this->fields();
        self::assertSame('stored on the client&#039;s own storage', $fields['Size']);
        self::assertSame('0 (the client&#039;s own storage)', $fields['Billable blocks']);
        self::assertSame('client (the client&#039;s own storage)', $fields['Whose storage']);
    }

    public function testEveryValueIsEscaped(): void
    {
        $repo = new CapsuleRepository($this->db);
        $binding = $repo->binding($this->addon);
        self::assertNotNull($binding);
        $repo->saveBinding($binding->with(['subscriptionName' => '<b>x</b>&example.test']));

        self::assertSame('&lt;b&gt;x&lt;/b&gt;&amp;example.test (id 17)', $this->fields()['Plesk subscription']);
    }

    public function testAFaultBecomesOneFieldAndNeverStopsThePage(): void
    {
        $this->db->getSchemaBuilder()->drop('mod_relical_readings');

        $fields = $this->fields();

        self::assertSame(['Relical for WHMCS'], array_keys($fields));
        self::assertStringStartsWith('The facts of add-on ' . $this->addon . ' could not be read: ', $fields['Relical for WHMCS']);
    }

    public function testTheModulePageHasTheSameFactsAsTheFields(): void
    {
        self::assertSame('success', $this->button('CheckState'));
        self::assertSame('success', $this->button('ReadUsageNow'));

        $facts = AddonFacts::fromWhmcs()->of($this->addon);
        $fields = $this->fields();
        $link = $fields['Relical for WHMCS'];
        unset($fields['Relical for WHMCS']);

        self::assertSame(array_map(static fn (string $v): string => htmlspecialchars($v, ENT_QUOTES), $facts), $fields);
        self::assertStringContainsString(htmlspecialchars(AddonFacts::modulePage($this->addon), ENT_QUOTES), $link);
    }

    public function testNothingIsEverWrittenToTheAddonsNotes(): void
    {
        $this->button('CheckState');
        $this->button('ReadUsageNow');
        $this->fields();
        $this->unreachable = true;
        $this->estate->newProcess();
        $this->button('CheckState');
        $this->button('ReadUsageNow');

        self::assertSame(self::NOTES, $this->db->table('tblhostingaddons')->where('id', $this->addon)->value('notes'));
        self::assertSame(['DecryptPassword'], array_values(array_unique(array_column(LocalApi::calls(), 'command'))));
    }
}
