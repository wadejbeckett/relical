<?php

declare(strict_types=1);

namespace Relical\Whmcs\Tests\Module;

use Relical\Whmcs\Tests\Stubs\ActivityLog;
use Relical\Whmcs\Tests\Stubs\Csrf;
use Relical\Whmcs\Tests\Stubs\LocalApi;
use Relical\Whmcs\Tests\Support\FakeRelicalPlesk;
use Relical\Whmcs\Tests\Support\WhmcsTables;
use WHMCS\Module\Server\Relical\Admin\AddonFacts;
use WHMCS\Module\Server\Relical\Admin\AdminPage;
use WHMCS\Module\Server\Relical\Api\Credentials;
use WHMCS\Module\Server\Relical\Api\HttpTransportInterface;
use WHMCS\Module\Server\Relical\Lifecycle\IntentStore;
use WHMCS\Module\Server\Relical\Support\Factory;
use WHMCS\Module\Server\Relical\Whmcs\BindingRow;

/**
 * The module page, Addons > Relical for WHMCS (plan W17, D6), through the
 * real entry point relicalbilling_output() with WHMCS doubled and the fake
 * Relical for Plesk behind the transport: each tab drawn from the module's
 * tables and Plesk's answers, every action a POST that needs WHMCS's CSRF
 * token, a GET that changes nothing but the terms every load freezes, and
 * every value escaped.
 */
final class AdminPageTest extends LifecycleSceneTestCase
{
    private const LINK = 'addonmodules.php?module=relicalbilling';

    private const ADMIN = 3;

    /** The tables an action of the page may not touch unless the test says so. */
    private const STATE_TABLES = [
        'mod_relical_bindings', 'mod_relical_guid_locks', 'mod_relical_slots', 'mod_relical_charges', 'mod_relical_rebills',
        'mod_relical_intents', 'mod_relical_recoveries', 'mod_relical_readings',
        'tblhostingaddons', 'tblinvoices', 'tblinvoiceitems', 'tblbillableitems',
    ];

    protected function setUp(): void
    {
        parent::setUp();
        WhmcsTables::insert($this->db, 'tblclients', ['id' => 302, 'firstname' => 'Alice', 'lastname' => 'Example', 'companyname' => 'Example Ltd', 'currency' => 1]);
        $this->db->table('tblclients')->where('id', self::CLIENT)->update(['firstname' => 'Bob', 'lastname' => 'Example', 'companyname' => '']);
        $_SESSION['adminid'] = self::ADMIN;
    }

    protected function tearDown(): void
    {
        unset($_SESSION['adminid']);
        $_GET = [];
        $_POST = [];
        unset($_SERVER['REQUEST_METHOD']);
        parent::tearDown();
    }

    // ---- helpers ---------------------------------------------------------

    /**
     * The page as WHMCS draws it for a request.
     *
     * @param array<string, string> $get
     * @param array<string, string>|null $post null for a GET
     */
    private function page(array $get = [], ?array $post = null): string
    {
        $_GET = ['module' => 'relicalbilling'] + $get;
        $_POST = $post ?? [];
        $_SERVER['REQUEST_METHOD'] = $post === null ? 'GET' : 'POST';
        ob_start();
        try {
            relicalbilling_output(['modulelink' => self::LINK]);
        } finally {
            $html = (string) ob_get_clean();
        }
        self::assertStringNotContainsString(FakeRelicalPlesk::ADMIN_KEY, $html);
        $this->assertNoKeyLeaked();

        return $html;
    }

    /**
     * A POST of the page's form, with the token.
     *
     * @param array<string, string> $fields
     */
    private function post(string $tab, array $fields): string
    {
        return $this->page(['tab' => $tab], ['token' => Csrf::TOKEN, 'tab' => $tab] + $fields);
    }

    private function dom(string $html): \DOMXPath
    {
        $doc = new \DOMDocument();
        $previous = libxml_use_internal_errors(true);
        $doc->loadHTML('<?xml encoding="UTF-8"><html><body>' . $html . '</body></html>');
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        return new \DOMXPath($doc);
    }

    /** @return list<string> the text of every node the query finds */
    private function texts(string $html, string $query): array
    {
        $out = [];
        foreach ($this->dom($html)->query($query) ?: [] as $node) {
            $out[] = trim($node->textContent);
        }

        return $out;
    }

    /** @return array<string, string> the facts in the row of $addonId, label => text */
    private function facts(string $html, int $addonId): array
    {
        $xpath = $this->dom($html);
        $row = $xpath->query('//tr[@id="relical-addon-' . $addonId . '"]')?->item(0);
        self::assertInstanceOf(\DOMElement::class, $row);
        $cells = [];
        foreach ($xpath->query('./td[@data-fact]', $row) ?: [] as $cell) {
            self::assertInstanceOf(\DOMElement::class, $cell);
            $cells[$cell->getAttribute('data-fact')] = $cell->textContent;
        }

        return $cells;
    }

    /** @return list<string> the add-on of each row of the Archived domains tab, in order */
    private function rowOrder(string $html): array
    {
        return array_map(
            static fn (\DOMNode $n): string => $n instanceof \DOMElement ? $n->getAttribute('data-addon') : '',
            iterator_to_array($this->dom($html)->query('//tr[@data-addon]') ?: [])
        );
    }

    /** The states kept by Check state. */
    private function snapshots(): int
    {
        return $this->db->table('mod_relical_cache')->where('cache_key', 'like', 'archive-get:%')->count();
    }

    /** @return array<string, list<string>> every row of the state tables, sorted */
    private function state(): array
    {
        $out = [];
        foreach (self::STATE_TABLES as $table) {
            $rows = array_map(static fn (object $row): string => json_encode((array) $row, JSON_THROW_ON_ERROR), $this->db->table($table)->get()->all());
            sort($rows);
            $out[$table] = $rows;
        }

        return $out;
    }

    /** The fake's sample server (old.example.test held) behind the transport, in place of the scene's. */
    private function sampleServer(): void
    {
        $fake = FakeRelicalPlesk::sampleServer();
        $this->fake = $fake;
        Factory::$transportFactory = static fn (): HttpTransportInterface => new class ($fake) implements HttpTransportInterface {
            public function __construct(private readonly FakeRelicalPlesk $fake)
            {
            }

            public function post(Credentials $credentials, string $packet): string
            {
                return $this->fake->post($credentials, $packet);
            }
        };
    }

    /** AddBillableItem as WHMCS answers it: a row of tblbillableitems, invoiced on the next cron. */
    private function answerBillables(): void
    {
        LocalApi::answer('AddBillableItem', function (array $values): array {
            $id = WhmcsTables::insert($this->db, 'tblbillableitems', [
                'userid' => (int) $values['clientid'], 'description' => (string) $values['description'], 'hours' => '1.00',
                'amount' => (string) $values['amount'], 'invoiceaction' => 1, 'duedate' => '2026-11-06', 'invoicecount' => 0,
            ]);

            return ['result' => 'success', 'billableid' => (string) $id];
        });
    }

    /** @param array<string, mixed> $values */
    private function charge(array $values): int
    {
        return (int) $this->db->table('mod_relical_charges')->insertGetId(array_replace([
            'addon_id' => 201, 'slot_start' => '2026-11-06', 'delta_blocks' => 3, 'amount_cents' => 3000, 'kind' => 'advance',
            'state' => 'confirmed', 'created_at' => '2026-11-06 09:00:00',
        ], $values));
    }

    /** @param array<string, mixed> $values */
    private function difference(array $values): void
    {
        $this->db->table('mod_relical_differences')->insert(array_replace([
            'day' => '2026-11-06', 'group' => 1, 'kind' => 'unbilled-archive', 'addon_id' => null, 'domain_guid' => null,
            'detail' => 'A difference', 'amount_cents' => null, 'currency_code' => null,
        ], $values));
    }

    // ---- every load ------------------------------------------------------

    public function testEveryLoadFreezesTheSavedSettingsIntoTermsAsTheAdministrator(): void
    {
        $this->page();
        $rows = $this->db->table('mod_relical_terms')->orderBy('id')->get()->all();
        self::assertCount(1, $rows);
        self::assertSame('admin:' . self::ADMIN, $rows[0]->saved_by);

        $this->page(['tab' => AdminPage::TAB_CHARGES]);
        self::assertSame(1, $this->db->table('mod_relical_terms')->count(), 'an unchanged setting wrote terms again');

        $this->setting('archive_block_price', '12.00');
        $this->page(['tab' => AdminPage::TAB_SERVERS]);
        $latest = $this->db->table('mod_relical_terms')->orderByDesc('id')->first();
        self::assertNotNull($latest);
        self::assertSame('admin:' . self::ADMIN, $latest->saved_by);
        self::assertStringContainsString('"block_cents":1200', (string) $latest->prices);
    }

    public function testEachTabIsReachedFromTheTabs(): void
    {
        $html = $this->page();
        $links = [];
        foreach ($this->dom($html)->query('//ul[contains(@class,"nav-tabs")]/li/a') ?: [] as $a) {
            self::assertInstanceOf(\DOMElement::class, $a);
            $links[trim($a->textContent)] = $a->getAttribute('href');
        }
        $expected = [];
        foreach (AdminPage::TABS as $key => $label) {
            $expected[$label] = self::LINK . '&tab=' . $key;
        }
        self::assertSame($expected, $links);
        self::assertSame(['Archived domains'], $this->texts($html, '//ul[contains(@class,"nav-tabs")]/li[@class="active"]'));
    }

    public function testBillingPausedAndSettingProblemsAreShownAboveEveryTab(): void
    {
        $this->setting('billing_paused', 'on');
        $this->setting('archive_block_gb', '0');
        $html = $this->page(['tab' => AdminPage::TAB_DIFFERENCES]);

        self::assertStringContainsString('Billing is paused', $html);
        self::assertStringContainsString('Settings: ', $html);
    }

    // ---- Archived domains ------------------------------------------------

    public function testAnAddonsRowHoldsExactlyItsAddonFactsAndTheLinkOpensOnIt(): void
    {
        $this->created(201);
        $this->addon(202);
        $this->chosen(202, self::SHOP, 23, 'shop.example.test');

        $html = $this->page(['addon' => '201']);

        $facts = AddonFacts::fromWhmcs()->of(201);
        self::assertSame(AddonFacts::LABELS, array_keys($facts));
        $xpath = $this->dom($html);
        $row = $xpath->query('//tr[@id="relical-addon-201"]')?->item(0);
        self::assertInstanceOf(\DOMElement::class, $row);
        self::assertSame('info', $row->getAttribute('class'), 'the link did not open on the add-on\'s row');
        $cells = [];
        foreach ($xpath->query('./td[@data-fact]', $row) ?: [] as $cell) {
            self::assertInstanceOf(\DOMElement::class, $cell);
            $cells[$cell->getAttribute('data-fact')] = $cell->textContent;
        }
        self::assertSame($facts, $cells);
        self::assertSame('example.test', $cells[AddonFacts::DOMAIN]);
        self::assertStringContainsString('Bob Example', $row->textContent);
        self::assertStringContainsString('Active', $row->textContent);

        $other = $xpath->query('//tr[@id="relical-addon-202"]')?->item(0);
        self::assertInstanceOf(\DOMElement::class, $other);
        self::assertSame('', $other->getAttribute('class'));
        self::assertSame(['Archived domains'], $this->texts($html, '//ul[contains(@class,"nav-tabs")]/li[@class="active"]'));
        self::assertSame(self::LINK . '&addon=201#relical-addon-201', AddonFacts::modulePage(201), 'the tab fields link elsewhere');
    }

    public function testTheLinkFromAnAddonOpensWithItsRowFirst(): void
    {
        $this->created(201);
        $this->addon(202);
        $this->addon(203);

        self::assertSame(['201', '202', '203'], $this->rowOrder($this->page()));
        $html = $this->page(['addon' => '203']);

        self::assertSame(['203', '201', '202'], $this->rowOrder($html), 'the add-on asked for is not the first row');
        $row = $this->dom($html)->query('//tr[@id="relical-addon-203"]')?->item(0);
        self::assertInstanceOf(\DOMElement::class, $row);
        self::assertSame('info', $row->getAttribute('class'));
        self::assertStringEndsWith('#relical-addon-203', AddonFacts::modulePage(203), 'the link does not scroll to the row');
    }

    public function testCheckStateOnTheArchivedDomainsTabShowsPlesksStateWithoutTheAddonsButton(): void
    {
        $this->created(201);
        $this->addon(203);
        $this->fake->coreRun('2026-11-06T13:05:00Z');
        $before = $this->state();

        $page = $this->page(['addon' => '201']);
        self::assertSame('not checked yet: press Check state', $this->facts($page, 201)[AddonFacts::STATE]);
        $buttons = $this->texts($page, '//tr[@id="relical-addon-201"]//form[.//input[@name="action" and @value="' . AdminPage::ACTION_CHECK_STATE . '"]]//button');
        self::assertSame([AdminPage::CHECK_STATE], $buttons, 'the row offers no Check state of its own');
        $operations = count($this->operations());

        $html = $this->post(AdminPage::TAB_DOMAINS, ['action' => AdminPage::ACTION_CHECK_STATE, 'addon' => '201']);

        self::assertSame(['archive-get'], $this->operationsSince($operations));
        self::assertContains('Plesk\'s state of add-on 201 was read: active.', $this->texts($html, '//div[contains(@class,"alert-success")]'));
        $facts = $this->facts($html, 201);
        self::assertStringStartsWith('active, checked ', $facts[AddonFacts::STATE]);
        foreach ([AddonFacts::ENABLED_BY, AddonFacts::FROZEN_BY, AddonFacts::MODE, AddonFacts::OWNER, AddonFacts::LAST_RUN] as $label) {
            self::assertStringNotContainsString('not checked yet', $facts[$label], $label . ' is still not checked');
        }
        self::assertSame('provider (our storage)', $facts[AddonFacts::OWNER]);
        self::assertSame($before, $this->state(), 'Check state changed billing or a binding');
        self::assertSame(1, $this->snapshots());

        $none = $this->post(AdminPage::TAB_DOMAINS, ['action' => AdminPage::ACTION_CHECK_STATE, 'addon' => '203']);
        self::assertStringContainsString('Add-on 203 archives no domain yet: there is nothing to check in Plesk.', $none);
        $other = $this->post(AdminPage::TAB_DOMAINS, ['action' => AdminPage::ACTION_CHECK_STATE, 'addon' => '999']);
        self::assertStringContainsString('Add-on 999 is not an Email Archiving add-on', $other);
        self::assertSame(['archive-get'], $this->operationsSince($operations));
    }

    public function testACheckStateThatFailsIsShownWithoutTheKeyAndKeepsNothing(): void
    {
        $this->created(201);
        $this->newProcess();
        $this->fake->failNext(FakeRelicalPlesk::FAULT_TIMEOUT);

        $html = $this->post(AdminPage::TAB_DOMAINS, ['action' => AdminPage::ACTION_CHECK_STATE, 'addon' => '201']);

        self::assertStringContainsString('The state of add-on 201 could not be checked in Plesk', $html);
        self::assertSame(0, $this->snapshots());
        self::assertSame('not checked yet: press Check state', $this->facts($html, 201)[AddonFacts::STATE]);
    }

    public function testAnAddonOfAnotherModuleIsNamedAsSuch(): void
    {
        $this->created(201);
        $html = $this->page(['addon' => '999']);

        self::assertStringContainsString('Add-on 999 is not an Email Archiving add-on', $html);
        self::assertCount(1, $this->dom($html)->query('//tr[@data-addon]') ?: []);
    }

    public function testTheRowsAreFilteredByAGroupOfDifferences(): void
    {
        $this->created(201);
        $this->addon(202);
        $this->difference(['group' => 6, 'kind' => 'active-frozen-by-api', 'addon_id' => 202, 'detail' => 'Frozen']);
        $this->difference(['group' => 3, 'kind' => 'storage-still-adding', 'addon_id' => 201, 'detail' => 'Resolved', 'resolved_at' => '2026-11-06 10:00:00']);

        $all = $this->page();
        self::assertSame(['201', '202'], array_map(
            static fn (\DOMNode $n): string => $n instanceof \DOMElement ? $n->getAttribute('data-addon') : '',
            iterator_to_array($this->dom($all)->query('//tr[@data-addon]') ?: [])
        ));
        self::assertStringContainsString('6. ', $all);
        self::assertStringNotContainsString('3. Storage', $all, 'a resolved difference is offered as a filter');

        $six = $this->page(['tab' => AdminPage::TAB_DOMAINS, 'diff' => '6']);
        self::assertSame(['202'], array_map(
            static fn (\DOMNode $n): string => $n instanceof \DOMElement ? $n->getAttribute('data-addon') : '',
            iterator_to_array($this->dom($six)->query('//tr[@data-addon]') ?: [])
        ));
    }

    // ---- Differences -----------------------------------------------------

    public function testTheDifferencesAreListedInTheOrderOfTheMailWithTheirAmounts(): void
    {
        $this->difference(['group' => 3, 'kind' => 'storage-still-adding', 'addon_id' => 201, 'detail' => 'Third', 'amount_cents' => 100000, 'currency_code' => 'ZAR']);
        $this->difference(['group' => 1, 'detail' => 'Second', 'amount_cents' => 8500, 'currency_code' => 'ZAR', 'domain_guid' => self::SHOP]);
        $this->difference(['group' => 1, 'detail' => 'First', 'amount_cents' => 10500, 'currency_code' => 'ZAR', 'addon_id' => 201]);
        $this->difference(['group' => 14, 'kind' => 'hook-error', 'detail' => 'Last']);
        $this->difference(['group' => 1, 'detail' => 'Gone', 'resolved_at' => '2026-11-06 10:00:00']);

        $html = $this->page(['tab' => AdminPage::TAB_DIFFERENCES]);

        $rows = $this->texts($html, '//tr[@data-kind]/td[3]');
        self::assertSame(['First', 'Second', 'Third', 'Last'], $rows);
        self::assertSame(['105 ZAR', '85 ZAR', '1,000 ZAR', ''], $this->texts($html, '//tr[@data-kind]/td[4]'));
        self::assertSame('1. ' . \WHMCS\Module\Server\Relical\Text\AdminText::title(1), $this->texts($html, '//tr[@data-kind]/td[1]')[0]);
        self::assertSame(['Add-on #201', 'GUID ' . self::SHOP, 'Add-on #201', ''], $this->texts($html, '//tr[@data-kind]/td[5]'));
        self::assertSame(['not yet', 'not yet', 'not yet', 'not yet'], $this->texts($html, '//tr[@data-kind]/td[6]'));
    }

    // ---- Held archives ---------------------------------------------------

    public function testHeldArchivesAreReadFromPleskAndMatchedToWhmcsByGuid(): void
    {
        $this->created(201);
        $this->fake->coreRun('2026-11-06T13:05:00Z');
        self::assertSame('success', $this->call('TerminateAccount', 201));
        $this->fake->coreRun('2026-11-06T14:00:00Z');
        $first = $this->page(['tab' => AdminPage::TAB_HELD]);
        $archives = array_map(
            static fn (\DOMNode $n): string => $n instanceof \DOMElement ? $n->getAttribute('data-archive') : '',
            iterator_to_array($this->dom($first)->query('//tr[@data-archive]') ?: [])
        );
        self::assertCount(1, $archives);
        $archive = $archives[0];
        $this->db->table('mod_relical_recoveries')->insert([
            'archive_id' => $archive, 'domain_guid' => self::MAIN, 'domain_name' => 'example.test', 'client_id' => self::CLIENT,
            'pending_addon_id' => null, 'billable_id' => 11, 'invoice_id' => 7100, 'amount_cents' => 132000, 'currency_code' => 'ZAR',
            'raised_by' => 'admin:3', 'raised_at' => '2026-11-06 15:00:00',
        ]);
        $before = $this->state();
        $operations = count($this->operations());

        $html = $this->page(['tab' => AdminPage::TAB_HELD]);

        self::assertSame(['usage'], $this->operationsSince($operations));
        self::assertSame($before, $this->state(), 'reading the held archives wrote something');
        $row = $this->dom($html)->query('//tr[@data-archive="' . $archive . '"]')?->item(0);
        self::assertInstanceOf(\DOMElement::class, $row);
        $text = $row->textContent;
        self::assertStringContainsString('example.test (GUID ' . self::MAIN . ')', $text);
        self::assertStringContainsString('cust1', $text);
        self::assertStringContainsString('Bob Example', $text);
        self::assertStringContainsString('#201', $text);
        self::assertStringContainsString('#1 1,320 ZAR raised 2026-11-06 15:00:00 by admin:3, open', $text);
        self::assertStringContainsString('2027-11-06', $text, 'the purge date is not shown');
        self::assertStringNotContainsString('past', $text);
    }

    public function testAHeldArchivePastItsPurgeDateWithNoAddonIsShownSo(): void
    {
        $this->sampleServer();
        $html = $this->page(['tab' => AdminPage::TAB_HELD]);

        $row = $this->dom($html)->query('//tr[@data-archive="a1b2c3d4e5f607189"]')?->item(0);
        self::assertInstanceOf(\DOMElement::class, $row);
        self::assertStringContainsString('old.example.test', $row->textContent);
        self::assertStringContainsString('past: Plesk may purge it', $row->textContent);
        self::assertStringContainsString('no WHMCS add-on archived this domain', $row->textContent);
        self::assertStringContainsString('none raised', $row->textContent);
        self::assertStringContainsString('1.1 GB', $row->textContent);
    }

    public function testAServerThatCannotBeReadIsNamedAndThePageStillShows(): void
    {
        $this->fake->failNext(FakeRelicalPlesk::FAULT_TIMEOUT);
        $html = $this->page(['tab' => AdminPage::TAB_HELD]);

        self::assertStringContainsString('The held archives of this server could not be read', $html);
    }

    public function testRaiseRecoveryFeeOnAHeldArchiveRaisesOneFeeForTheClientWhoseAddonArchivedIt(): void
    {
        $this->setting('recovery_fee', '1320.00');
        $this->answerBillables();
        $this->created(201);
        $this->fake->coreRun('2026-11-06T13:05:00Z');
        self::assertSame('success', $this->call('TerminateAccount', 201));
        $this->fake->coreRun('2026-11-06T14:00:00Z');
        $html = $this->page(['tab' => AdminPage::TAB_HELD]);
        $xpath = $this->dom($html);
        $form = $xpath->query('//tr[@data-archive]//form')?->item(0);
        self::assertInstanceOf(\DOMElement::class, $form);
        $fields = [];
        foreach ($xpath->query('.//input[@type="hidden"]', $form) ?: [] as $input) {
            self::assertInstanceOf(\DOMElement::class, $input);
            $fields[$input->getAttribute('name')] = $input->getAttribute('value');
        }
        self::assertSame([AdminPage::ACTION_RAISE_RECOVERY, (string) $this->serverId, (string) self::CLIENT], [$fields['action'], $fields['server'], $fields['client']]);
        self::assertSame([AdminPage::RAISE_RECOVERY], $this->texts($html, '//tr[@data-archive]//button'));

        $after = $this->post(AdminPage::TAB_HELD, ['action' => AdminPage::ACTION_RAISE_RECOVERY, 'server' => $fields['server'], 'archive' => $fields['archive'], 'client' => $fields['client']]);

        self::assertStringContainsString('Recovery fee #1 for example.test raised: 1,320 ZAR to client Bob Example, on WHMCS&#039;s next cron invoice.', $after);
        self::assertCount(1, LocalApi::callsOf('AddBillableItem'));
        self::assertSame(['Email archive recovery for example.test', '1320.00', 'nextcron'], [
            LocalApi::callsOf('AddBillableItem')[0]['values']['description'],
            LocalApi::callsOf('AddBillableItem')[0]['values']['amount'],
            LocalApi::callsOf('AddBillableItem')[0]['values']['invoiceaction'],
        ]);
        self::assertStringContainsString('#1 1,320 ZAR raised 2026-11-06 13:00:00 by admin:' . self::ADMIN . ', open', $after);
        self::assertSame([], $this->texts($after, '//tr[@data-archive]//button'), 'a second fee is offered while one is open');

        $again = $this->post(AdminPage::TAB_HELD, ['action' => AdminPage::ACTION_RAISE_RECOVERY, 'server' => $fields['server'], 'archive' => $fields['archive'], 'client' => $fields['client']]);
        self::assertStringContainsString('Recovery fee #1 for example.test (1,320 ZAR, raised 2026-11-06 13:00:00 by admin:3) is not paid yet', $again);
        self::assertCount(1, LocalApi::callsOf('AddBillableItem'));
    }

    public function testRaiseRecoveryFeeOnAPendingAddonNamesItAndARefusalIsShown(): void
    {
        $this->setting('recovery_fee', '1320.00');
        $this->answerBillables();
        $this->created(201);
        $this->fake->coreRun('2026-11-06T13:05:00Z');
        self::assertSame('success', $this->call('TerminateAccount', 201));
        $this->addon(202);
        self::assertSame('A held archive exists for example.test: raise the recovery fee (Addons > Relical for WHMCS > Pending)', $this->call('CreateAccount', 202));

        // Not held yet (the core holds it at its next run): refused.
        $early = $this->post(AdminPage::TAB_PENDING, ['action' => AdminPage::ACTION_RAISE_RECOVERY, 'addon' => '202']);
        self::assertStringContainsString('Plesk holds no archive of example.test now', $early);
        self::assertSame([], LocalApi::callsOf('AddBillableItem'));

        $this->fake->coreRun('2026-11-06T14:00:00Z');
        $html = $this->page(['tab' => AdminPage::TAB_PENDING]);
        self::assertSame([AdminPage::RAISE_RECOVERY], $this->texts($html, '//tr[@data-addon="202"]//button'));

        $after = $this->post(AdminPage::TAB_PENDING, ['action' => AdminPage::ACTION_RAISE_RECOVERY, 'addon' => '202']);

        self::assertStringContainsString('Once it is paid, the cron creates add-on 202, which resumes the held archive.', $after);
        self::assertSame(202, $this->repo->recoveriesForArchive((string) $this->db->table('mod_relical_recoveries')->value('archive_id'))[0]->pendingAddonId);
        self::assertSame('Pending', $this->addonStatus(202));
    }

    public function testMarkCreditedRecordsAPaidFeeCreditedSoItResumesNothing(): void
    {
        $this->created(201);
        $this->fake->coreRun('2026-11-06T13:05:00Z');
        self::assertSame('success', $this->call('TerminateAccount', 201));
        $this->fake->coreRun('2026-11-06T14:00:00Z');
        $archive = (string) $this->dom($this->page(['tab' => AdminPage::TAB_HELD]))->query('//tr[@data-archive]')?->item(0)?->attributes?->getNamedItem('data-archive')?->nodeValue;
        self::assertNotSame('', $archive);
        $id = (int) $this->db->table('mod_relical_recoveries')->insertGetId([
            'archive_id' => $archive, 'domain_guid' => self::MAIN, 'domain_name' => 'example.test', 'client_id' => self::CLIENT,
            'pending_addon_id' => null, 'billable_id' => 11, 'invoice_id' => 7100, 'amount_cents' => 132000, 'currency_code' => 'ZAR',
            'raised_by' => 'admin:3', 'raised_at' => '2026-11-06 15:00:00', 'paid_at' => '2026-11-06 15:10:00',
        ]);
        $html = $this->page(['tab' => AdminPage::TAB_HELD]);
        self::assertSame([AdminPage::CREDIT_RECOVERY], $this->texts($html, '//tr[@data-recovery="' . $id . '"]//button'));
        self::assertSame([], $this->texts($html, '//tr[@data-archive]//button'), 'a fee is offered while a paid one is unused');

        $after = $this->post(AdminPage::TAB_HELD, ['action' => AdminPage::ACTION_CREDIT_RECOVERY, 'recovery' => (string) $id]);

        self::assertStringContainsString('Recovery fee #' . $id . ' for example.test (1,320 ZAR) is marked credited', $after);
        self::assertSame('admin:' . self::ADMIN, $this->repo->recovery($id)?->creditedBy);
        self::assertSame([], $this->texts($after, '//tr[@data-recovery]//button'));
        self::assertSame([AdminPage::RAISE_RECOVERY], $this->texts($after, '//tr[@data-archive]//button'));
        $again = $this->post(AdminPage::TAB_HELD, ['action' => AdminPage::ACTION_CREDIT_RECOVERY, 'recovery' => (string) $id]);
        self::assertStringContainsString('is not paid and unused', $again);
        self::assertSame([], LocalApi::callsOf('AddBillableItem'));
    }

    public function testAGetNamingRaiseRecoveryFeeRaisesNothing(): void
    {
        $this->setting('recovery_fee', '1320.00');
        $this->addon(202);
        $this->chosen(202, self::SHOP, 23, 'shop.example.test');

        $this->page(['tab' => AdminPage::TAB_PENDING, 'action' => AdminPage::ACTION_RAISE_RECOVERY, 'addon' => '202']);

        self::assertSame([], LocalApi::callsOf('AddBillableItem'));
        self::assertSame(0, $this->db->table('mod_relical_recoveries')->count());
    }

    // ---- Charges ---------------------------------------------------------

    public function testTheLedgerIsShownBySlotWithLinksVoidReasonsAndRebills(): void
    {
        $this->created(201);
        $this->db->table('mod_relical_slots')->insert([
            'addon_id' => 201, 'slot_start' => '2026-11-06', 'slot_end' => '2026-12-05', 'terms_id' => 1, 'currency_code' => 'ZAR',
            'block_cents' => 1000, 'block_bytes' => 100_000_000_000, 'floor_blocks' => 1, 'charged_blocks' => 3, 'shortfall_since' => null, 'version' => 2,
        ]);
        $void = $this->charge(['state' => 'void', 'invoice_id' => 7001, 'invoice_item_id' => 55, 'void_reason' => 'invoice-cancelled', 'voided_at' => '2026-11-07 08:00:00']);
        $again = $this->charge(['kind' => 'topup', 'billable_id' => 9, 'rebill_of' => $void, 'confirmed_at' => '2026-11-07 09:00:00']);
        $this->db->table('mod_relical_rebills')->insert(['rebill_id' => $again, 'void_id' => $void, 'blocks' => 3]);
        $this->charge(['addon_id' => 202, 'slot_start' => '2026-10-01']);

        $html = $this->page(['tab' => AdminPage::TAB_CHARGES, 'addon' => '201']);
        $xpath = $this->dom($html);

        self::assertSame(['Add-on #201 example.test, slot 2026-11-06 to 2026-12-05: 3 blocks charged, 10 ZAR per block of 100 GB, minimum 1'], $this->texts($html, '//tr[@data-slot]'));
        $voidRow = $this->texts($html, '//tr[@data-charge="' . $void . '"]/td');
        self::assertSame(['#' . $void, 'advance', '3', '30 ZAR', 'void (invoice-cancelled, 2026-11-07 08:00:00)', '#7001', '#55', 'none', '', '#' . $again . ' (3 blocks)', '2026-11-06 09:00:00'], $voidRow);
        $againRow = $this->texts($html, '//tr[@data-charge="' . $again . '"]/td');
        self::assertSame(['#' . $again, 'topup', '3', '30 ZAR', 'confirmed', 'none', 'none', '#9', '#' . $void . ' (3 blocks)', '', '2026-11-06 09:00:00, confirmed 2026-11-07 09:00:00'], $againRow);
        self::assertSame('invoices.php?action=edit&id=7001', $xpath->query('//tr[@data-charge="' . $void . '"]/td[6]/a')?->item(0)?->attributes?->getNamedItem('href')?->nodeValue);
        self::assertSame('clientsbillableitems.php?userid=301&action=manage&id=9', $xpath->query('//tr[@data-charge="' . $again . '"]/td[8]/a')?->item(0)?->attributes?->getNamedItem('href')?->nodeValue);
        self::assertSame([], $this->texts($html, '//tr[@data-slot="202:2026-10-01"]'), 'the filter showed another add-on');

        $all = $this->page(['tab' => AdminPage::TAB_CHARGES]);
        self::assertCount(3, $this->dom($all)->query('//tr[@data-charge]') ?: []);
        self::assertSame(['202:2026-10-01'], array_values(array_filter(
            array_map(static fn (\DOMNode $n): string => $n instanceof \DOMElement ? $n->getAttribute('data-slot') : '', iterator_to_array($this->dom($all)->query('//tr[@data-slot]') ?: [])),
            static fn (string $s): bool => str_starts_with($s, '202:')
        )));
    }

    // ---- Pending ---------------------------------------------------------

    public function testPendingAddonsShowTheirReasonAndTheStatesWaitingForPleskTheirRetry(): void
    {
        $this->created(201);
        $this->addon(203);
        $this->setStatus(201, 'Suspended');
        $store = new IntentStore($this->db, fn (): \DateTimeImmutable => $this->now);
        $intent = $store->follow(201, 'Suspended');
        self::assertNotNull($intent);
        $store->failed($intent, 'Plesk could not be reached');

        $html = $this->page(['tab' => AdminPage::TAB_PENDING]);
        $xpath = $this->dom($html);

        $pending = $this->texts($html, '//tr[@data-addon="203"]/td');
        self::assertSame(['#203', 'Bob Example', 'none chosen yet', 'no domain is chosen for it yet', 'none'], array_slice($pending, 0, 5));
        $form = $xpath->query('//tr[@data-addon="203"]//form')?->item(0);
        self::assertInstanceOf(\DOMElement::class, $form);
        self::assertSame('post', $form->getAttribute('method'));
        self::assertSame(self::LINK . '&tab=pending', $form->getAttribute('action'));
        self::assertSame(Csrf::TOKEN, $xpath->query('.//input[@name="token"]', $form)?->item(0)?->attributes?->getNamedItem('value')?->nodeValue);
        self::assertSame(AdminPage::ACTION_SET_DOMAIN, $xpath->query('.//input[@name="action"]', $form)?->item(0)?->attributes?->getNamedItem('value')?->nodeValue);
        self::assertSame([AdminPage::SET_DOMAIN], $this->texts($html, '//tr[@data-addon="203"]//button'));

        $waiting = $this->texts($html, '//tr[@data-intent="201"]/td');
        self::assertSame(['#201', 'Suspended', 'example.test'], array_slice($waiting, 0, 3));
        self::assertStringContainsString('frozen (status)', $waiting[3]);
        self::assertStringContainsString('1 attempt, next 2026-11-06 13:05, last error: Plesk could not be reached', $waiting[3]);
        self::assertSame([AdminPage::RETRY], $this->texts($html, '//tr[@data-intent="201"]//button'));
    }

    public function testSetDomainWritesAChosenBindingForAPendingAddon(): void
    {
        $this->created(201);
        $this->addon(203);
        $operations = count($this->operations());

        $html = $this->post(AdminPage::TAB_PENDING, ['action' => AdminPage::ACTION_SET_DOMAIN, 'addon' => '203', 'domain' => 'shop.example.test']);

        self::assertStringContainsString('Add-on 203 will archive shop.example.test', $html);
        $binding = $this->repo->binding(203);
        self::assertNotNull($binding);
        self::assertSame([BindingRow::CHOSEN, self::SHOP, 'admin:' . self::ADMIN, $this->serverId], [$binding->state, $binding->domainGuid, $binding->chosenBy, $binding->serverId]);
        self::assertSame('Pending', $this->addonStatus(203), 'setting the domain changed the status');
        self::assertContains('Relical for WHMCS: add-on 203, shop.example.test: domain chosen by admin:' . self::ADMIN, ActivityLog::messages());
        self::assertSame(['subscription-get'], $this->operationsSince($operations), 'setting the domain did more in Plesk than read the subscription');
        self::assertSame(0, $this->db->table('mod_relical_charges')->count());
    }

    public function testSetDomainIsRefusedForAnAddonThatIsNotPendingOrHasADomain(): void
    {
        $this->created(201);
        $this->addon(203);
        $this->chosen(203, self::SHOP, 23, 'shop.example.test');
        $before = $this->state();

        $active = $this->post(AdminPage::TAB_PENDING, ['action' => AdminPage::ACTION_SET_DOMAIN, 'addon' => '201', 'domain' => 'shop.example.test']);
        self::assertStringContainsString('Add-on 201 is Active: a domain is set here only for a Pending add-on', $active);
        $chosen = $this->post(AdminPage::TAB_PENDING, ['action' => AdminPage::ACTION_SET_DOMAIN, 'addon' => '203', 'domain' => 'example.test']);
        self::assertStringContainsString('Add-on 203 already has shop.example.test (chosen)', $chosen);
        $taken = $this->addon(204);
        $other = $this->post(AdminPage::TAB_PENDING, ['action' => AdminPage::ACTION_SET_DOMAIN, 'addon' => (string) $taken, 'domain' => 'example.test']);
        self::assertStringContainsString('example.test cannot be set for add-on 204', $other);
        $this->db->table('tblhostingaddons')->where('id', 204)->delete();

        self::assertSame($before, $this->state());
    }

    public function testRetryNowSendsTheOpenStateAtOnce(): void
    {
        $this->created(201);
        $this->setStatus(201, 'Suspended');
        $store = new IntentStore($this->db, fn (): \DateTimeImmutable => $this->now);
        $intent = $store->follow(201, 'Suspended');
        self::assertNotNull($intent);
        $store->failed($intent, 'Plesk could not be reached');
        $before = count($this->operations());

        $html = $this->post(AdminPage::TAB_PENDING, ['action' => AdminPage::ACTION_RETRY, 'addon' => '201']);

        self::assertSame(['archive-freeze'], $this->operationsSince($before));
        self::assertSame([IntentStore::FROZEN, IntentStore::REASON_STATUS, false], $this->intentState(201));
        self::assertStringContainsString('Plesk confirmed the state of add-on 201: frozen.', $html);
        self::assertSame(0, $this->db->table('mod_relical_charges')->count());

        $again = $this->post(AdminPage::TAB_PENDING, ['action' => AdminPage::ACTION_RETRY, 'addon' => '201']);
        self::assertStringContainsString('Add-on 201 has no state waiting for Plesk; nothing was sent.', $again);
        self::assertSame(['archive-freeze'], $this->operationsSince($before));
    }

    public function testRetryNowThatFailsAgainSaysWhenTheCronTries(): void
    {
        $this->created(201);
        $this->setStatus(201, 'Suspended');
        $store = new IntentStore($this->db, fn (): \DateTimeImmutable => $this->now);
        $intent = $store->follow(201, 'Suspended');
        self::assertNotNull($intent);
        $store->failed($intent, 'Plesk could not be reached');
        $this->newProcess();
        $this->fake->failNext(FakeRelicalPlesk::FAULT_TIMEOUT);

        $html = $this->post(AdminPage::TAB_PENDING, ['action' => AdminPage::ACTION_RETRY, 'addon' => '201']);

        self::assertStringContainsString('Plesk has not confirmed the state of add-on 201 (frozen)', $html);
        self::assertStringContainsString('The cron tries again from 2026-11-06 13:15', $html);
        self::assertSame(2, $this->intent(201)?->attempts);
    }

    // ---- Servers ---------------------------------------------------------

    public function testTheServersTabTestsTheConnectionAndShowsWhatItFound(): void
    {
        $host = (string) $this->db->table('tblservers')->where('id', $this->serverId)->value('hostname');
        $pin = str_repeat('ab', 32);
        $this->setting('tls_pins', $host . '=' . $pin);
        $this->created(201);
        $this->db->table('mod_relical_readings')->insert([
            'addon_id' => 201, 'day' => '2026-11-05', 'billed_bytes' => 5, 'destination_owner' => 'provider',
            'measured_at' => '2026-11-05 05:41:12', 'read_at' => '2026-11-05 06:00:00', 'source' => 'read',
        ]);
        $this->fake->setExtensionVersion('0.3.0-2');

        $before = $this->page(['tab' => AdminPage::TAB_SERVERS]);
        $row = $this->texts($before, '//tr[@data-server="' . $this->serverId . '"]/td');
        self::assertSame([$host . ':8443', 'not known yet', 'not run from this page yet', '2026-11-05 06:00:00', '1', 'SHA-256 ' . $pin, AdminPage::TEST], array_slice($row, 1));

        $html = $this->post(AdminPage::TAB_SERVERS, ['action' => AdminPage::ACTION_TEST, 'server' => (string) $this->serverId]);

        self::assertStringContainsString('Test Connection to server record #' . $this->serverId . ' passed: Relical for Plesk 0.3.0-2.', $html);
        $row = $this->texts($html, '//tr[@data-server="' . $this->serverId . '"]/td');
        self::assertSame(['0.3.0-2', 'passed 2026-11-06 13:00'], array_slice($row, 2, 2));
    }

    public function testAFailedTestConnectionIsKeptWithItsReasonAndWithoutTheKey(): void
    {
        $this->newProcess();
        $this->fake->failNext(FakeRelicalPlesk::FAULT_PERMISSION_DENIED);

        $html = $this->post(AdminPage::TAB_SERVERS, ['action' => AdminPage::ACTION_TEST, 'server' => (string) $this->serverId]);

        self::assertStringContainsString('Test Connection to server record #' . $this->serverId . ' failed', $html);
        $row = $this->texts($html, '//tr[@data-server="' . $this->serverId . '"]/td');
        self::assertStringStartsWith('failed 2026-11-06 13:00: ', $row[3]);
    }

    // ---- what the page may not do ----------------------------------------

    public function testAPostWithAWrongTokenIsStoppedByWhmcsBeforeAnythingChanges(): void
    {
        $this->created(201);
        $this->addon(203);
        $before = $this->state();
        $operations = count($this->operations());
        Csrf::$valid = false;

        try {
            $this->page(['tab' => AdminPage::TAB_PENDING], ['token' => 'forged', 'action' => AdminPage::ACTION_SET_DOMAIN, 'addon' => '203', 'domain' => 'shop.example.test']);
            self::fail('the page acted on a POST WHMCS refused');
        } catch (\RuntimeException $e) {
            self::assertSame('Invalid CSRF Protection Token', $e->getMessage());
        }

        self::assertSame(['WHMCS.admin.default'], Csrf::checks());
        self::assertSame($before, $this->state());
        self::assertSame($operations, count($this->operations()));
    }

    public function testAPostWithoutATokenChangesNothing(): void
    {
        $this->created(201);
        $this->addon(203);
        $this->setStatus(201, 'Suspended');
        $store = new IntentStore($this->db, fn (): \DateTimeImmutable => $this->now);
        $intent = $store->follow(201, 'Suspended');
        self::assertNotNull($intent);
        $before = $this->state();
        $operations = count($this->operations());

        foreach ([
            ['action' => AdminPage::ACTION_SET_DOMAIN, 'addon' => '203', 'domain' => 'shop.example.test'],
            ['action' => AdminPage::ACTION_RETRY, 'addon' => '201'],
            ['action' => AdminPage::ACTION_TEST, 'server' => (string) $this->serverId],
            ['action' => AdminPage::ACTION_CHECK_STATE, 'addon' => '201'],
        ] as $fields) {
            $html = $this->page(['tab' => AdminPage::TAB_PENDING], $fields);
            self::assertStringContainsString('nothing was changed', $html);
        }

        self::assertSame($before, $this->state());
        self::assertSame($operations, count($this->operations()));
        self::assertSame(0, $this->db->table('mod_relical_cache')->where('cache_key', 'test-connection')->count());
        self::assertSame(0, $this->snapshots());
    }

    public function testAGetNamingAnActionChangesNothing(): void
    {
        $this->created(201);
        $this->addon(203);
        $this->setStatus(201, 'Suspended');
        $store = new IntentStore($this->db, fn (): \DateTimeImmutable => $this->now);
        $intent = $store->follow(201, 'Suspended');
        self::assertNotNull($intent);
        $before = $this->state();
        $operations = count($this->operations());

        foreach (AdminPage::TABS as $tab => $ignored) {
            if ($tab === AdminPage::TAB_HELD) {
                continue;
            }
            $this->page(['tab' => $tab, 'action' => AdminPage::ACTION_SET_DOMAIN, 'addon' => '203', 'domain' => 'shop.example.test', 'token' => Csrf::TOKEN]);
            $this->page(['tab' => $tab, 'action' => AdminPage::ACTION_RETRY, 'addon' => '201', 'token' => Csrf::TOKEN]);
            $this->page(['tab' => $tab, 'action' => AdminPage::ACTION_TEST, 'server' => (string) $this->serverId, 'token' => Csrf::TOKEN]);
            $this->page(['tab' => $tab, 'action' => AdminPage::ACTION_CHECK_STATE, 'addon' => '201', 'token' => Csrf::TOKEN]);
        }

        self::assertSame($before, $this->state());
        self::assertSame($operations, count($this->operations()), 'a GET called Plesk');
        self::assertSame(0, $this->snapshots());
        self::assertSame([], Csrf::checks());
    }

    public function testEveryValueIsEscaped(): void
    {
        $this->addon(203);
        $this->repo->saveBinding(new BindingRow(
            203, self::SERVICE, self::CLIENT, $this->serverId, 17, '<i>sub</i>', 99, '<script>alert(1)</script>.example.test',
            '1b2c3d4e-5f6a-4b7c-8d9e-0f1a2b3c4d5e', null, BindingRow::CHOSEN, 'client', '2026-11-06 12:00:00',
        ));
        $this->db->table('tblclients')->where('id', self::CLIENT)->update(['companyname' => '<img src=x onerror=alert(2)>']);
        $this->difference(['group' => 8, 'kind' => 'domain-moved', 'addon_id' => 203, 'detail' => 'Moved "<b>x</b>" & more']);
        $this->charge(['addon_id' => 203, 'kind' => '<u>k</u>', 'void_reason' => '<em>r</em>', 'state' => 'void']);
        $this->fake->addHeldArchive(
            '<tt>arch</tt>',
            '1b2c3d4e-5f6a-4b7c-8d9e-0f1a2b3c4d5e',
            '<s>held</s>.example.test',
            '<q>hsub</q>',
            '<kbd>login</kbd>',
            '<var>why</var>'
        );

        $held = $this->page(['tab' => AdminPage::TAB_HELD]);
        $row = $this->dom($held)->query('//tr[@data-archive="<tt>arch</tt>"]')?->item(0);
        self::assertInstanceOf(\DOMElement::class, $row, 'the hostile held archive is not on the tab');
        self::assertStringContainsString('#203', $row->textContent, 'the held archive is not matched to the add-on bound to its GUID');
        foreach (['&lt;tt&gt;arch', '&lt;s&gt;held&lt;/s&gt;.example.test', '&lt;q&gt;hsub', '&lt;kbd&gt;login', '&lt;var&gt;why', '&lt;script&gt;alert(1)'] as $escaped) {
            self::assertStringContainsString($escaped, $held, 'Held archives did not show ' . $escaped);
        }

        foreach (AdminPage::TABS as $tab => $ignored) {
            $html = $this->page(['tab' => $tab]);
            foreach (['<script', '<img', '<b>x', '<i>sub', '<u>k', '<em>r', '<tt>', '<s>', '<q>', '<kbd>', '<var>'] as $raw) {
                self::assertStringNotContainsString($raw, $html, $tab . ' printed ' . $raw . ' raw');
            }
        }
        self::assertStringContainsString('&lt;script&gt;alert(1)&lt;/script&gt;.example.test', $this->page());
        self::assertStringContainsString('Moved &quot;&lt;b&gt;x&lt;/b&gt;&quot; &amp; more', $this->page(['tab' => AdminPage::TAB_DIFFERENCES]));
        self::assertStringContainsString('&lt;img src=x onerror=alert(2)&gt;', $this->page(['tab' => AdminPage::TAB_PENDING]));
    }

    public function testAFaultInATabIsShownOnThePage(): void
    {
        $this->db->getSchemaBuilder()->drop('mod_relical_charges');

        $html = $this->page(['tab' => AdminPage::TAB_CHARGES]);

        self::assertStringContainsString('The tab Charges could not be shown', $html);
        self::assertStringContainsString('nav-tabs', $html);
    }
}
