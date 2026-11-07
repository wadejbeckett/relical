<?php

declare(strict_types=1);

namespace Relical\Whmcs\Tests\Module;

use Relical\Whmcs\Tests\Stubs\HookRegistry;
use Relical\Whmcs\Tests\Stubs\LocalApi;
use Relical\Whmcs\Tests\Support\FakeRelicalPlesk;
use Relical\Whmcs\Tests\Support\WhmcsTables;
use WHMCS\Module\Server\Relical\Api\ControlClient;
use WHMCS\Module\Server\Relical\Api\Credentials;
use WHMCS\Module\Server\Relical\Api\Exception\TransportException;
use WHMCS\Module\Server\Relical\Api\HttpTransportInterface;
use WHMCS\Module\Server\Relical\Api\Target;
use WHMCS\Module\Server\Relical\Billing\Blocks;
use WHMCS\Module\Server\Relical\Billing\CatchUp;
use WHMCS\Module\Server\Relical\Billing\Day;
use WHMCS\Module\Server\Relical\Billing\Reading;
use WHMCS\Module\Server\Relical\Billing\ReadingStore;
use WHMCS\Module\Server\Relical\Billing\TermsStore;
use WHMCS\Module\Server\Relical\Lifecycle\IntentStore;
use WHMCS\Module\Server\Relical\Reconcile\Difference;
use WHMCS\Module\Server\Relical\Reconcile\Reconciler;
use WHMCS\Module\Server\Relical\Support\DifferenceTable;
use WHMCS\Module\Server\Relical\Support\Factory;
use WHMCS\Module\Server\Relical\Support\HookGuard;
use WHMCS\Module\Server\Relical\Text\AdminText;

/**
 * The daily reconciliation (plan W16, D4): each of its groups from a
 * scripted state of WHMCS and the fake Relical for Plesk, through the real
 * DailyCronJob hooks; what it stores, what it mails and when, what it
 * repairs, and what it never does.
 *
 * The scene is LifecycleSceneTestCase's: client 301 in ZAR (prefix R) with
 * the hosting service 101 for example.test; Plesk has the subscription
 * example.test (17) with shop.example.test (23). The archiving addon is
 * priced R85 a month and storage R10 per 100 GB.
 */
final class ReconcilerTest extends LifecycleSceneTestCase
{
    private const BLOG = '5e6f7a8b-9c0d-4e1f-8a2b-3c4d5e6f7a8b';

    protected function setUp(): void
    {
        parent::setUp();
        $this->db->table('tblcurrencies')->where('code', 'ZAR')->update(['prefix' => 'R', 'suffix' => ' ZAR']);
        $zar = (int) $this->db->table('tblcurrencies')->where('code', 'ZAR')->value('id');
        WhmcsTables::insert($this->db, 'tblpricing', ['type' => 'addon', 'currency' => $zar, 'relid' => $this->product, 'monthly' => '85.00']);
        $this->setting('archive_addon_id', (string) $this->product);
    }

    // ---- registration ------------------------------------------------

    public function testTheReconciliationRunsLastInTheDailyCron(): void
    {
        $daily = HookRegistry::for('DailyCronJob');
        self::assertSame([1, 20, 20, 90], array_column($daily, 'priority'));
    }

    // ---- group 1 -----------------------------------------------------

    /** D3 example 9 is the first two lines of the mail (W16 acceptance). */
    public function testUnbilledArchivesAreTheFirstTwoLinesOfTheMail(): void
    {
        $this->exampleNine();

        $this->dailyCron();

        $mails = $this->reconciliationMails();
        self::assertCount(1, $mails);
        self::assertSame('Archived with no WHMCS add-on: shop.example.test (40 GB on our storage) - R95 a month not billed', $mails[0]['lines'][0]);
        self::assertSame('blog.example.test (client\'s own storage) - R85 a month not billed', $mails[0]['lines'][1]);
        self::assertSame(
            [[1, Difference::KIND_UNBILLED, null, self::SHOP, 9500, 'ZAR'], [1, Difference::KIND_UNBILLED, null, self::BLOG, 8500, 'ZAR']],
            $this->open(1)
        );
    }

    public function testAnArchiveKeptOnByTheAdministratorAfterItsAddonEndedIsUnbilledWithItsAmount(): void
    {
        $this->created(201);
        $this->core('2026-11-06T12:30:00Z');
        $this->fake->setAdminSwitch(self::MAIN, 'on');
        self::assertSame('success', $this->call('TerminateAccount', 201));
        $this->core('2026-11-06T12:40:00Z');
        $this->fake->setSizes(self::MAIN, 165_000_000_000, 141_733_920_768, '2026-11-06T12:40:00Z');

        $this->dailyCron();

        self::assertSame([[1, Difference::KIND_UNBILLED_OVERRIDDEN, 201, self::MAIN, 10500, 'ZAR']], $this->open(1));
        $lines = $this->lastMail();
        self::assertSame(
            'Archived with no WHMCS add-on: example.test (141.7 GB on our storage) - R105 a month not billed; '
            . 'kept on by the Plesk administrator\'s switch after add-on 201 ended (Terminated)',
            $lines[0]
        );
        self::assertContains(
            [7, Difference::KIND_ADMIN_OVERRIDES, 201, self::MAIN, null, null],
            $this->open(7)
        );
        // The administrator's switch is reported, never fought.
        self::assertSame('on', $this->record(self::MAIN)['admin']);
        self::assertFalse($this->intent(201)?->isOpen());
    }

    /** Group 1 prices the bytes the usage reader bills: the larger of bytes_at_provider and stored_bytes. */
    public function testAnUnbilledArchiveIsPricedAtTheBytesOnOurStorageWhenTheyExceedItsStoredSize(): void
    {
        $this->exampleNine();
        $this->fake->setBytesAtProvider(self::SHOP, 150_000_000_000);

        $this->dailyCron();

        self::assertContains([1, Difference::KIND_UNBILLED, null, self::SHOP, 10500, 'ZAR'], $this->open(1));
        self::assertSame('Archived with no WHMCS add-on: shop.example.test (150 GB on our storage) - R105 a month not billed', $this->lastMail()[0]);
    }

    /** archive_addon_id ships empty: the one archiving add-on WHMCS has prices example 9. */
    public function testWithoutTheAddonIdTheOneArchivingAddonPricesTheUnbilledArchives(): void
    {
        $this->db->table('tbladdonmodules')->where('module', 'relicalbilling')->where('setting', 'archive_addon_id')->delete();
        $this->exampleNine();

        $this->dailyCron();

        self::assertSame(
            [[1, Difference::KIND_UNBILLED, null, self::SHOP, 9500, 'ZAR'], [1, Difference::KIND_UNBILLED, null, self::BLOG, 8500, 'ZAR']],
            $this->open(1)
        );
    }

    public function testWithoutTheAddonIdAndTwoArchivingAddonsNoAmountIsGuessed(): void
    {
        $this->db->table('tbladdonmodules')->where('module', 'relicalbilling')->where('setting', 'archive_addon_id')->delete();
        WhmcsTables::insert($this->db, 'tbladdons', ['name' => 'Email archiving (old)', 'billingcycle' => 'recurring', 'type' => 'other', 'module' => 'relical']);
        $this->exampleNine();

        $this->dailyCron();

        self::assertSame(
            [[1, Difference::KIND_UNBILLED, null, self::SHOP, null, null], [1, Difference::KIND_UNBILLED, null, self::BLOG, null, null]],
            $this->open(1)
        );
        $why = '; ' . AdminText::noArchiveAddon();
        self::assertSame('Archived with no WHMCS add-on: shop.example.test (40 GB on our storage) - not billed' . $why, $this->lastMail()[0]);
        self::assertSame('blog.example.test (client\'s own storage) - not billed' . $why, $this->lastMail()[1]);
    }

    /** An add-on with no price in the client's currency: its storage is counted, and an archive with none is never shown as R0. */
    public function testWithoutAMonthlyPriceOnlyStorageIsCountedAndNeverNothing(): void
    {
        $this->db->table('tblpricing')->where('type', 'addon')->delete();
        $this->exampleNine();

        $this->dailyCron();

        self::assertSame(
            [[1, Difference::KIND_UNBILLED, null, self::SHOP, 1000, 'ZAR'], [1, Difference::KIND_UNBILLED, null, self::BLOG, null, null]],
            $this->open(1)
        );
        self::assertSame(
            'blog.example.test (client\'s own storage) - not billed; ' . AdminText::noBasePrice('ZAR'),
            $this->lastMail()[1]
        );
    }

    // ---- group 2 -----------------------------------------------------

    public function testAPaidAddonPendingFor25HoursIsListedWithItsMonthlyAmount(): void
    {
        $this->addon(202);
        $this->chosen(202, self::SHOP, 23, 'shop.example.test');
        $order = $this->invoice(202, 'Paid', '2026-11-05');
        $this->db->table('tblinvoices')->where('id', $order)->update(['datepaid' => '2026-11-05 12:00:00']);

        $this->dailyCron();

        self::assertSame([[2, Difference::KIND_PENDING_PAID, 202, self::SHOP, 8500, 'ZAR']], $this->open(2));
        self::assertContains(
            'Paid but not running: Add-on 202 (shop.example.test) was paid 25 hours ago and is still Pending: '
            . 'shop.example.test is chosen and waits for its create - R85 a month paid, archiving not running',
            $this->lastMail()
        );
    }

    public function testAPaidAddonPendingFor23HoursIsNotListedYet(): void
    {
        $this->addon(202);
        $this->chosen(202, self::SHOP, 23, 'shop.example.test');
        $order = $this->invoice(202, 'Paid', '2026-11-05');
        $this->db->table('tblinvoices')->where('id', $order)->update(['datepaid' => '2026-11-05 14:00:00']);

        $this->dailyCron();

        self::assertSame([], $this->open(2));
    }

    // ---- group 3 -----------------------------------------------------

    public function testStorageRowsStillBeingAddedAreListedWithTheirAmount(): void
    {
        $this->created(201);
        $this->core('2026-11-06T12:30:00Z');
        $this->db->table('mod_relical_charges')->insert([
            'addon_id' => 201, 'slot_start' => '2026-11-06', 'delta_blocks' => 1, 'amount_cents' => 1000, 'kind' => 'topup',
            'state' => 'adding', 'invoice_id' => 7001, 'line_group' => 'a201-0011223344556677', 'created_at' => '2026-11-06 11:00:00',
            'line_description' => 'Email archiving storage for example.test: additional 100 GB used, 06/11/2026 - 05/12/2026',
        ]);

        $this->dailyCron();

        self::assertContains([3, Difference::KIND_STILL_ADDING, 201, null, 1000, 'ZAR'], $this->open(3));
        self::assertContains(
            'Storage not yet collected: Storage of add-on 201 (R10) is still being added to invoice 7001 since 2026-11-06 11:00:00; '
            . 'the next cron run confirms or releases it',
            $this->lastMail()
        );
    }

    /** What the catch-up of the same DailyCronJob raised is listed that run (D4 group 3). */
    public function testACatchUpRaisedByTheSameDailyRunIsListedWithItsAmount(): void
    {
        $this->fortyDaysShort();

        $this->dailyOn('2026-12-17');

        self::assertCount(1, LocalApi::callsOf('AddBillableItem'));
        self::assertSame([[3, Difference::KIND_CAUGHT_UP, 201, null, 3000, 'ZAR']], $this->open(3));
        self::assertContains(
            'Storage not yet collected: example.test of add-on 201: R30 of storage no invoice picked up was raised as a billable item today',
            $this->lastMail()
        );

        // The next day lists it no more: it was raised on another day.
        $this->dailyOn('2026-12-18');
        self::assertSame([], $this->open(3));
    }

    // ---- group 4 -----------------------------------------------------

    public function testARecurringAmountBelowThePriceIsListedWithTheGap(): void
    {
        $this->created(201);
        $this->core('2026-11-06T12:30:00Z');
        $this->db->table('tblhostingaddons')->where('id', 201)->update(['recurring' => '80.00']);

        $this->dailyCron();

        self::assertSame([[4, Difference::KIND_RECURRING_DIFFERS, 201, null, 500, 'ZAR']], $this->open(4));
        self::assertContains(
            'Billed below the price: Add-on 201 (example.test) recurs at R80, its price is R85 - R5 a month below the price',
            $this->lastMail()
        );
    }

    public function testARecurringAmountAboveThePriceIsListedWithTheGap(): void
    {
        $this->created(201);
        $this->core('2026-11-06T12:30:00Z');
        $this->db->table('tblhostingaddons')->where('id', 201)->update(['recurring' => '90.00']);

        $this->dailyCron();

        self::assertSame([[4, Difference::KIND_RECURRING_DIFFERS, 201, null, 500, 'ZAR']], $this->open(4));
        self::assertContains(
            'Billed below the price: Add-on 201 (example.test) recurs at R90, its price is R85 - R5 a month above the price',
            $this->lastMail()
        );
    }

    /**
     * Agency Discount puts one line over every line it counts: hosting R500
     * of a listed product and two archiving lines of R85 at 10 % give -R67,
     * of which R17 falls on the archiving lines. It is listed once for the
     * invoice; the Monero discount beside it is listed in a row of its own,
     * under its own type, never as Agency Discount's.
     */
    public function testAnAgencyDiscountLineIsListedOncePerInvoiceWithTheShareOfTheArchivingLines(): void
    {
        $this->created(201);
        $this->addon(202, ['status' => 'Active']);
        $this->core('2026-11-06T12:30:00Z');
        $invoice = $this->invoice(201, 'Unpaid', '2026-11-01');
        $this->line($invoice, 'Hosting', self::SERVICE, '500.00');
        $this->line($invoice, 'Addon', 202, '85.00');
        $this->line($invoice, 'AgencyDiscount', 0, '-67.00');
        $this->line($invoice, 'XmrDirectDiscount', 0, '-5.00');
        $xmr = 'Invoice ' . $invoice . ': a line of type XmrDirectDiscount takes off R5 on the invoice, R1.41 of it '
            . 'from the archiving lines of add-ons 201 (example.test) and 202 (example.test); it is a percentage of every line but the domains';

        // Agency Discount ships with no addon listed: it lowers nothing of
        // ours. The Monero discount takes 5 % of every line it counts
        // (R603 with the Agency line): R1.41 of the R170 of archiving.
        $this->agency(['products' => '3']);
        $this->dailyCron();
        self::assertSame([[4, Difference::KIND_DISCOUNTED, null, null, 141, 'ZAR']], $this->open(4));
        self::assertContains('Billed below the price: ' . $xmr, $this->lastMail());

        $this->agency(['addons' => '9, ' . $this->product]);
        $this->later('+1 day');
        $this->dailyCron();

        self::assertSame(
            [[4, Difference::KIND_DISCOUNTED, null, null, 1700, 'ZAR'], [4, Difference::KIND_DISCOUNTED, null, null, 141, 'ZAR']],
            $this->open(4)
        );
        self::assertContains(
            'Billed below the price: Invoice ' . $invoice . ': Agency Discount takes off R67 on the invoice, R17 of it from the archiving lines of '
            . 'add-ons 201 (example.test) and 202 (example.test); Agency Discount\'s settings list the archiving add-on, so its discount covers those lines',
            $this->lastMail()
        );
        self::assertContains($xmr, $this->lastMail());
    }

    public function testAnAgencyDiscountOverOneArchivingLineNamesItsAddon(): void
    {
        $this->created(201);
        $this->core('2026-11-06T12:30:00Z');
        $invoice = $this->invoice(201, 'Unpaid', '2026-11-01');
        $this->line($invoice, 'Hosting', self::SERVICE, '500.00');
        $this->line($invoice, 'AgencyDiscount', 0, '-58.50');
        $this->agency(['products' => '3', 'addons' => (string) $this->product]);

        $this->dailyCron();

        self::assertSame([[4, Difference::KIND_DISCOUNTED, 201, null, 850, 'ZAR']], $this->open(4));
        self::assertStringContainsString('R8.50 of it from the archiving line of add-on 201 (example.test)', implode("\n", $this->lastMail()));
    }

    /**
     * Agency Discount's base is only the lines its settings count: a hosting
     * line of a product it does not list and an addon line of an addon it
     * does not list are not in it, so all of its -R8.50 (10 % of R85) falls
     * on the archiving line.
     */
    public function testAnAgencyDiscountsShareLeavesOutTheLinesItsSettingsDoNotList(): void
    {
        $this->created(201);
        $this->core('2026-11-06T12:30:00Z');
        $other = WhmcsTables::insert($this->db, 'tbladdons', ['name' => 'Extra mailboxes', 'billingcycle' => 'recurring', 'type' => 'other', 'module' => '']);
        $this->addon(203, ['addonid' => $other, 'status' => 'Active', 'recurring' => '50.00']);
        $invoice = $this->invoice(201, 'Unpaid', '2026-11-01');
        $this->line($invoice, 'Hosting', self::SERVICE, '500.00');
        $this->line($invoice, 'Addon', 203, '50.00');
        $this->line($invoice, 'AgencyDiscount', 0, '-8.50');
        $this->agency(['addons' => (string) $this->product]);

        $this->dailyCron();

        self::assertSame([[4, Difference::KIND_DISCOUNTED, 201, null, 850, 'ZAR']], $this->open(4));
        self::assertContains(
            'Billed below the price: Invoice ' . $invoice . ': Agency Discount takes off R8.50 on the invoice, R8.50 of it from the archiving line of '
            . 'add-on 201 (example.test); Agency Discount\'s settings list the archiving add-on, so its discount covers that line',
            $this->lastMail()
        );
    }

    /**
     * A hosting line counts for Agency Discount when its product's group is
     * listed, as it does when the product is: R500 + R85 at 10 % is -R58.50,
     * R8.50 of it on the archiving line.
     */
    public function testAnAgencyDiscountCountsAHostingLineWhoseProductGroupIsListed(): void
    {
        $this->created(201);
        $this->core('2026-11-06T12:30:00Z');
        WhmcsTables::insert($this->db, 'tblproducts', ['id' => 3, 'type' => 'hostingaccount', 'gid' => 4, 'name' => 'Web hosting']);
        $invoice = $this->invoice(201, 'Unpaid', '2026-11-01');
        $this->line($invoice, 'Hosting', self::SERVICE, '500.00');
        $this->line($invoice, 'AgencyDiscount', 0, '-58.50');
        $this->agency(['product_groups' => '4', 'addons' => (string) $this->product]);

        $this->dailyCron();

        self::assertSame([[4, Difference::KIND_DISCOUNTED, 201, null, 850, 'ZAR']], $this->open(4));
    }

    /**
     * Agency Discount leaves out a hosting line its promotion lowered unless
     * "stack with promotions" is on: the -R8.50 then falls on the archiving
     * line alone.
     */
    public function testAnAgencyDiscountLeavesOutAPromotedHostingLineUnlessItStacks(): void
    {
        $this->created(201);
        $this->core('2026-11-06T12:30:00Z');
        $invoice = $this->invoice(201, 'Unpaid', '2026-11-01');
        $this->line($invoice, 'Hosting', self::SERVICE, '500.00');
        $this->line($invoice, 'PromoHosting', self::SERVICE, '-50.00');
        $this->line($invoice, 'AgencyDiscount', 0, '-8.50');
        $this->agency(['products' => '3', 'addons' => (string) $this->product]);

        $this->dailyCron();
        self::assertSame([[4, Difference::KIND_DISCOUNTED, 201, null, 850, 'ZAR']], $this->open(4));

        // Stacking, the hosting line is in its base: R8.50 x 85 / 585.
        $this->agency(['stack_with_promotions' => 'on']);
        $this->later('+1 day');
        $this->dailyCron();
        self::assertSame([[4, Difference::KIND_DISCOUNTED, 201, null, 124, 'ZAR']], $this->open(4));
    }

    /**
     * The Monero discount (XmrDirectDiscount) is a percentage of every line
     * but the domains, so it lowers the archiving line and the module's
     * storage line too: 5 % of R595 is -R29.75, R4.75 of it on R85 + R10.
     */
    public function testAMoneroDiscountIsListedWithItsShareOfTheArchivingAndStorageLines(): void
    {
        $this->created(201);
        $this->core('2026-11-06T12:30:00Z');
        $invoice = $this->invoice(201, 'Unpaid', '2026-11-01');
        $storage = $this->line($invoice, '', 0, '10.00');
        $this->db->table('mod_relical_charges')->insert([
            'addon_id' => 201, 'slot_start' => '2026-11-01', 'delta_blocks' => 1, 'amount_cents' => 1000, 'kind' => 'topup',
            'state' => 'confirmed', 'invoice_id' => $invoice, 'invoice_item_id' => $storage, 'line_group' => 'a201-8899aabbccddeeff',
            'created_at' => '2026-11-01 11:00:00', 'confirmed_at' => '2026-11-01 11:00:00',
            'line_description' => 'Email archiving storage for example.test: additional 100 GB used, 01/11/2026 - 30/11/2026',
        ]);
        $this->line($invoice, 'Hosting', self::SERVICE, '500.00');
        $this->line($invoice, 'DomainRegister', 41, '200.00');
        $this->line($invoice, 'XmrDirectDiscount', 0, '-29.75');

        $this->dailyCron();

        self::assertSame([[4, Difference::KIND_DISCOUNTED, 201, null, 475, 'ZAR']], $this->open(4));
        self::assertContains(
            'Billed below the price: Invoice ' . $invoice . ': a line of type XmrDirectDiscount takes off R29.75 on the invoice, R4.75 of it '
            . 'from the archiving and storage lines of add-on 201 (example.test); it is a percentage of every line but the domains',
            $this->lastMail()
        );
    }

    /**
     * Any other negative line beside an archiving line is listed under its
     * own type: what it takes off the archiving lines is not known, so the
     * most it can take off them is the amount at stake. A negative line of
     * a hosting service, a domain or another addon is not beside ours.
     */
    public function testAnotherNegativeLineBesideAnArchivingLineIsListedUnderItsOwnType(): void
    {
        $this->created(201);
        $this->core('2026-11-06T12:30:00Z');
        $invoice = $this->invoice(201, 'Unpaid', '2026-11-01');
        $this->line($invoice, 'Hosting', self::SERVICE, '500.00');
        $this->line($invoice, '', 0, '-120.00');
        $this->line($invoice, 'Item', 0, '-20.00');
        $this->line($invoice, 'Hosting', self::SERVICE, '-30.00');
        $this->line($invoice, 'DomainRegister', 41, '-10.00');
        $this->line($invoice, 'PromoAddon', 999, '-5.00');

        $this->dailyCron();

        self::assertSame(
            [[4, Difference::KIND_DISCOUNTED, 201, null, 8500, 'ZAR'], [4, Difference::KIND_DISCOUNTED, 201, null, 2000, 'ZAR']],
            $this->open(4)
        );
        $mail = $this->lastMail();
        self::assertContains(
            'Billed below the price: Invoice ' . $invoice . ': a line with no type takes off R120 on the invoice beside the archiving line of '
            . 'add-on 201 (example.test); how much of it falls on that line is not known, so up to R85 is listed',
            $mail
        );
        self::assertContains(
            'Invoice ' . $invoice . ': a line of type Item takes off R20 on the invoice beside the archiving line of '
            . 'add-on 201 (example.test); how much of it falls on that line is not known, so up to R20 is listed',
            $mail
        );
    }

    /** A promotion on the archiving add-on lowers its line by the whole promotion line (D3.6). */
    public function testAPromotionLineOfTheArchivingAddonIsListedWithItsAmount(): void
    {
        $this->created(201);
        $this->core('2026-11-06T12:30:00Z');
        $invoice = $this->invoice(201, 'Unpaid', '2026-11-01');
        $this->line($invoice, 'PromoAddon', 201, '-20.00');
        // A hosting service's promotion is not the archiving line's, even
        // when the service's id is the addon's.
        $this->line($invoice, 'PromoHosting', 201, '-50.00');

        $this->dailyCron();

        self::assertSame([[4, Difference::KIND_DISCOUNTED, 201, null, 2000, 'ZAR']], $this->open(4));
        self::assertContains(
            'Billed below the price: Invoice ' . $invoice . ': a line of type PromoAddon takes off R20 from the line of add-on 201 (example.test); '
            . 'a promotion applies to the archiving add-on',
            $this->lastMail()
        );
    }

    // ---- group 5 -----------------------------------------------------

    public function testAnAddonSuspendedFor87DaysIsListed(): void
    {
        $this->suspendedSince('2026-08-11');

        $this->dailyCron();

        self::assertSame([[5, Difference::KIND_OVERDUE_NOT_ENDED, 201, null, 1000, 'ZAR']], $this->open(5));
        self::assertContains(
            'Overdue and not ended: example.test of add-on 201 has been Suspended for 87 days, past Termination Days (84) + 2 - '
            . 'R10 a month of storage kept while nothing is billed',
            $this->lastMail()
        );
    }

    public function testAnAddonSuspendedFor86DaysIsNotListedYet(): void
    {
        $this->suspendedSince('2026-08-12');

        $this->dailyCron();

        self::assertSame([], $this->open(5));
    }

    /** Termination Days never set: group 5 counts from the stated default, and group 11 says why. */
    public function testWithoutTerminationDaysAnAddonSuspendedTooLongIsStillListed(): void
    {
        $this->created(201);
        $this->core('2026-11-06T12:30:00Z');
        $this->invoice(201, 'Unpaid', '2026-08-05');
        self::assertSame('success', $this->call('SuspendAccount', 201));

        $this->dailyCron();

        self::assertSame([[5, Difference::KIND_OVERDUE_NOT_ENDED, 201, null, 1000, 'ZAR']], $this->open(5));
        $mail = implode("\n", $this->lastMail());
        self::assertStringContainsString(
            'example.test of add-on 201 has been Suspended for 93 days, past 90 days (Termination Days is not set) + 2',
            $mail
        );
        self::assertStringContainsString('WHMCS\'s automation setting AutoTerminationDays is "", not a number of days', $mail);
        self::assertSame(1, substr_count($mail, 'AutoTerminationDays'));
    }

    // ---- group 6 -----------------------------------------------------

    public function testAnActiveAddonFrozenByTheApiIsListedAndTheUnfreezeSentAgain(): void
    {
        $this->created(201);
        $this->core('2026-11-06T12:30:00Z');
        self::assertSame([IntentStore::ON, IntentStore::REASON_STATUS, false], $this->intentState(201));
        // Something other than WHMCS froze it (another billing system, a script).
        $this->otherClient()->archiveFreeze(Target::domain('17', 'example.test', '17', 'example.test'), 999);
        $this->core('2026-11-06T12:40:00Z');

        $this->dailyCron();

        self::assertSame([[6, Difference::KIND_ACTIVE_FROZEN, 201, self::MAIN, 8500, 'ZAR']], $this->open(6));
        self::assertContains(
            'Client wronged: example.test of add-on 201 is Active in WHMCS but frozen by the API in Plesk; the unfreeze is sent again - '
            . 'R85 a month billed while frozen',
            $this->lastMail()
        );
        self::assertSame([IntentStore::ON, IntentStore::REASON_STATUS, true], $this->intentState(201));

        $before = count($this->operations());
        $this->cron();
        self::assertSame(['archive-unfreeze'], $this->operationsSince($before));
        self::assertFalse($this->record(self::MAIN)['api_frozen']);
    }

    /** The difference resolved disappears the next day: from the rows and from the mail. */
    public function testADifferenceResolvedDisappearsTheNextDay(): void
    {
        $this->testAnActiveAddonFrozenByTheApiIsListedAndTheUnfreezeSentAgain();
        $this->later('+1 day');
        $this->core('2026-11-07T11:00:00Z');

        $this->dailyCron();

        self::assertSame([], $this->open());
        self::assertCount(1, $this->reconciliationMails());
        self::assertNotNull($this->db->table('mod_relical_differences')->where('kind', Difference::KIND_ACTIVE_FROZEN)->value('resolved_at'));
    }

    public function testArchiveGetIsCalledOnlyForTheAddonThatDiffers(): void
    {
        $this->created(201);
        $this->addon(202);
        $this->chosen(202, self::SHOP, 23, 'shop.example.test');
        self::assertSame('success', $this->call('CreateAccount', 202));
        // The Plesk administrator switches shop.example.test off before the
        // core ever archived it: the usage document neither lists nor holds it.
        $this->fake->setAdminSwitch(self::SHOP, 'off');
        $this->core('2026-11-06T12:30:00Z');
        $before = count($this->fake->calls());

        $this->dailyCron();

        $calls = array_slice($this->fake->calls(), $before);
        self::assertSame(['usage', 'archive-get'], array_column($calls, 'operation'));
        self::assertSame('shop.example.test', $calls[1]['fields']['domain_name'] ?? null);
        self::assertSame([[6, Difference::KIND_ACTIVE_NOT_ARCHIVING, 202, self::SHOP, 8500, 'ZAR']], $this->open(6));
        self::assertContains(
            'Client wronged: shop.example.test of add-on 202 is Active in WHMCS but its archive is off in Plesk - '
            . 'R85 a month billed for archiving that is not running',
            $this->lastMail()
        );
    }

    public function testAnActiveAddonWhoseArchiveIsHeldIsListedWithoutArchiveGet(): void
    {
        $this->created(201);
        $this->core('2026-11-06T12:30:00Z');
        $this->fake->setAdminSwitch(self::MAIN, 'off');
        $this->core('2026-11-06T12:40:00Z');
        $before = count($this->fake->calls());

        $this->dailyCron();

        self::assertSame(['usage'], array_column(array_slice($this->fake->calls(), $before), 'operation'));
        self::assertSame([[6, Difference::KIND_ACTIVE_NOT_ARCHIVING, 201, self::MAIN, 8500, 'ZAR']], $this->open(6));
        self::assertStringContainsString('its archive is held in Plesk', implode("\n", $this->lastMail()));
    }

    // ---- group 7 -----------------------------------------------------

    public function testASuspendedAddonNotFrozenByTheApiIsListedAndTheFreezeSentAgain(): void
    {
        $this->created(201);
        self::assertSame('success', $this->call('SuspendAccount', 201));
        self::assertSame([IntentStore::FROZEN, IntentStore::REASON_STATUS, false], $this->intentState(201));
        $this->otherClient()->archiveUnfreeze(Target::domain('17', 'example.test', '17', 'example.test'), 999);
        $this->core('2026-11-06T12:30:00Z');

        $this->dailyCron();

        self::assertSame([[7, Difference::KIND_SUSPENDED_NOT_FROZEN, 201, self::MAIN, null, null]], $this->open(7));
        self::assertContains(
            'State differences: example.test of add-on 201 is Suspended in WHMCS but not frozen by the API in Plesk; the freeze is sent again',
            $this->lastMail()
        );
        self::assertSame([IntentStore::FROZEN, IntentStore::REASON_STATUS, true], $this->intentState(201));
    }

    /**
     * The repair keeps why the state was asked for: a suspension the
     * overdue fallback made, whose API freeze was lost, is frozen again with
     * reason "overdue", so paying the overdue invoice still makes the addon
     * Active (D4: the repair re-sends the flags and nothing else).
     */
    public function testAFallbackSuspensionFrozenAgainByTheRepairIsUnsuspendedWhenPaid(): void
    {
        $this->configuration('AutoSuspension', 'on');
        $this->configuration('AutoSuspensionDays', '20');
        $this->configuration('AutoTermination', 'on');
        $this->configuration('AutoTerminationDays', '84');
        $this->configuration('AutoUnsuspend', 'on');
        $this->created(201);
        $this->invoice(201, 'Paid', '2026-10-06');
        $overdue = $this->invoice(201, 'Unpaid', '2026-11-06');
        $this->core('2026-11-06T12:30:00Z');
        $this->dailyOn('2026-11-26');
        $this->cron();
        self::assertSame('Suspended', $this->addonStatus(201));
        self::assertSame([IntentStore::FROZEN, IntentStore::REASON_OVERDUE, false], $this->intentState(201));
        // Something outside WHMCS clears the API freeze; the core runs.
        $this->otherClient()->archiveUnfreeze(Target::domain('17', 'example.test', '17', 'example.test'), 999);
        $this->core('2026-11-26T12:00:00Z');

        $this->dailyOn('2026-11-27');

        self::assertSame([[7, Difference::KIND_SUSPENDED_NOT_FROZEN, 201, self::MAIN, null, null]], $this->open(7));
        self::assertSame([IntentStore::FROZEN, IntentStore::REASON_OVERDUE, true], $this->intentState(201));
        self::assertSame($overdue, $this->intent(201)?->overdueInvoiceId);
        $this->cron();
        self::assertTrue($this->record(self::MAIN)['api_frozen']);

        $this->later('+3 hours');
        $this->setInvoiceStatus($overdue, 'Paid');
        self::assertSame([null], HookRegistry::fire('InvoicePaid', ['invoiceid' => $overdue]));

        self::assertSame('Active', $this->addonStatus(201));
        $this->cron();
        self::assertFalse($this->record(self::MAIN)['api_frozen']);
    }

    public function testACancelledAddonStillArchivedIsListedInGroupsOneAndSeven(): void
    {
        $this->created(201);
        $this->core('2026-11-06T12:30:00Z');
        $this->setStatus(201, 'Cancelled');

        $this->dailyCron();

        self::assertSame([[1, Difference::KIND_UNBILLED, 201, self::MAIN, 9500, 'ZAR']], $this->open(1));
        // The sweep recorded the end before; the converger sends it.
        self::assertSame([[7, Difference::KIND_ENDED_STILL_ON, 201, self::MAIN, null, null]], $this->open(7));
        self::assertSame([IntentStore::ENDED, IntentStore::REASON_STATUS, true], $this->intentState(201));
    }

    /**
     * An ended addon whose archive is on through the API: while its binding
     * is still live (the ended mark on the binding was lost to another
     * writer), the end is recorded again and the converger sends it; once
     * the binding has ended, the archive is no longer the addon's to end,
     * so it is listed and nothing is recorded.
     */
    public function testAnEndedAddonWhoseArchiveIsOnAgainThroughTheApiHasItsEndSentAgainWhileItsBindingIsLive(): void
    {
        $this->created(201);
        $this->core('2026-11-06T12:30:00Z');
        $this->setStatus(201, 'Cancelled');
        $this->dailyCron();
        $this->cron();
        self::assertSame([IntentStore::ENDED, IntentStore::REASON_STATUS, false], $this->intentState(201));
        $ended = $this->intent(201)?->endedAt;
        // Another control client switches archiving on again.
        $this->otherClient()->archiveEnable(Target::domain('17', 'example.test', '17', 'example.test'), 999);
        $this->core('2026-11-06T14:00:00Z');

        $this->later('+1 day');
        $this->dailyCron();
        self::assertSame([[7, Difference::KIND_ENDED_STILL_ON, 201, self::MAIN, null, null]], $this->open(7));
        self::assertContains(
            'State differences: example.test of add-on 201 is Cancelled in WHMCS but still archived in Plesk',
            $this->lastMail()
        );
        self::assertSame([IntentStore::ENDED, IntentStore::REASON_STATUS, false], $this->intentState(201));

        $this->db->table('mod_relical_bindings')->where('addon_id', 201)->update(['state' => 'bound']);
        $this->later('+1 day');
        $this->dailyCron();

        self::assertSame([[7, Difference::KIND_ENDED_STILL_ON, 201, self::MAIN, null, null]], $this->open(7));
        self::assertContains(
            'State differences: example.test of add-on 201 is Cancelled in WHMCS but still archived in Plesk; the end is sent again',
            $this->lastMail()
        );
        self::assertSame([IntentStore::ENDED, IntentStore::REASON_STATUS, true], $this->intentState(201));
        self::assertEquals($ended, $this->intent(201)?->endedAt, 'the end keeps the moment it was first recorded');
        $before = count($this->operations());
        $this->cron();
        self::assertSame(['archive-end'], $this->operationsSince($before));
        self::assertSame('ended', $this->record(self::MAIN)['api']);
    }

    // ---- group 8 -----------------------------------------------------

    public function testABindingWhoseServerDiffersFromTheParentServicesServerIsListed(): void
    {
        $this->created(201);
        $this->core('2026-11-06T12:30:00Z');
        // The hosting service moved to another Plesk server, which has its own Relical record.
        $other = 'moved.scene.example.test';
        $relical = WhmcsTables::insert($this->db, 'tblservers', [
            'name' => 'Relical ' . $other, 'hostname' => $other, 'ipaddress' => '192.0.2.20', 'type' => 'relical',
            'password' => 'enc-' . $other, 'secure' => 'on', 'port' => 8443, 'disabled' => 0,
        ]);
        $plesk = WhmcsTables::insert($this->db, 'tblservers', [
            'name' => 'Plesk ' . $other, 'hostname' => $other, 'ipaddress' => '192.0.2.20', 'type' => 'plesk',
            'password' => 'enc-plesk', 'secure' => 'on', 'port' => 8443, 'disabled' => 0,
        ]);
        $this->db->table('tblhosting')->where('id', self::SERVICE)->update(['server' => $plesk]);
        $this->transportByHost([$other => new FakeRelicalPlesk('moved.example.test')]);

        $this->dailyCron();

        self::assertSame([[8, Difference::KIND_SERVER_DIFFERS, 201, self::MAIN, null, null]], $this->open(8));
        self::assertContains(
            sprintf(
                'Domains: example.test of add-on 201 is bound on Relical server record %d, but its hosting service 101 is on the server of '
                . 'Relical server record %d (the service was moved to another Plesk server)',
                $this->serverId,
                $relical
            ),
            $this->lastMail()
        );
    }

    // ---- group 9 -----------------------------------------------------

    public function testAServerThatCannotBeReadIsListedAndItsDomainsAreNotCompared(): void
    {
        $this->created(201);
        $this->core('2026-11-06T12:30:00Z');
        $this->db->table('tblhostingaddons')->where('id', 201)->update(['recurring' => '80.00']);
        $this->setStatus(201, 'Suspended');
        $this->fake->failNext(FakeRelicalPlesk::FAULT_TIMEOUT);

        $this->dailyCron();

        $rows = $this->open(9);
        self::assertCount(1, $rows);
        self::assertSame([9, Difference::KIND_USAGE_UNREAD, null, null, null, null], $rows[0]);
        // WHMCS's own figures are still compared; Plesk's state is not guessed.
        self::assertSame([4], array_values(array_unique(array_column($this->open(4), 0))));
        self::assertSame([], $this->open(7));
        $this->assertNoKeyLeaked();
    }

    /** A fault whose message carries the server key never puts it in a row or the mail. */
    public function testAUsageFaultCarryingTheKeyIsListedMasked(): void
    {
        $this->created(201);
        $this->core('2026-11-06T12:30:00Z');
        $this->transportFailing(static fn (string $packet): bool => true);

        $this->dailyCron();

        self::assertCount(1, $this->open(9));
        $this->assertNoKeyInRowsOrMail();
        self::assertStringContainsString('KEY: ***', implode("\n", $this->lastMail()));
    }

    public function testAnArchiveGetFaultCarryingTheKeyIsListedMasked(): void
    {
        $this->created(201);
        $this->addon(202);
        $this->chosen(202, self::SHOP, 23, 'shop.example.test');
        self::assertSame('success', $this->call('CreateAccount', 202));
        $this->fake->setAdminSwitch(self::SHOP, 'off');
        $this->core('2026-11-06T12:30:00Z');
        $this->transportFailing(static fn (string $packet): bool => str_contains($packet, 'archive-get'));

        $this->dailyCron();

        self::assertSame([[6, Difference::KIND_ACTIVE_NOT_ARCHIVING, 202, self::SHOP, 8500, 'ZAR']], $this->open(6));
        $this->assertNoKeyInRowsOrMail();
        self::assertStringContainsString('its state could not be read (', implode("\n", $this->lastMail()));
        self::assertStringContainsString('KEY: ***', implode("\n", $this->lastMail()));
    }

    // ---- group 10 ----------------------------------------------------

    public function testAnIntentUnconfirmedForMoreThanAnHourIsListed(): void
    {
        $this->created(201);
        $this->core('2026-11-06T12:30:00Z');
        $this->fake->failNext(FakeRelicalPlesk::FAULT_TIMEOUT);
        self::assertSame('success', $this->call('SuspendAccount', 201));
        $this->later('+2 hours');
        $before = count($this->operations());

        $this->dailyCron();

        // The converger's own failure (intent-not-applied) is listed beside it.
        self::assertContains([10, Difference::KIND_INTENT_OPEN, 201, null, null, null], $this->open(10));
        self::assertStringContainsString(
            "\nThe Plesk state \"frozen\" of add-on 201 (example.test) is not confirmed since 2026-11-06 13:00:00: Plesk at",
            implode("\n", $this->lastMail())
        );
        // The intent is open: the converger sends it, the reconciliation only reads.
        self::assertSame(['usage'], $this->operationsSince($before));
    }

    public function testAnIntentOpenLessThanAnHourIsNotListed(): void
    {
        $this->created(201);
        $this->core('2026-11-06T12:30:00Z');
        $this->fake->failNext(FakeRelicalPlesk::FAULT_TIMEOUT);
        self::assertSame('success', $this->call('SuspendAccount', 201));
        $this->later('+30 minutes');

        $this->dailyCron();

        self::assertNotContains([10, Difference::KIND_INTENT_OPEN, 201, null, null, null], $this->open(10));
        self::assertNotSame([], $this->open(10), 'the failed attempt itself is listed');
    }

    // ---- group 11 ----------------------------------------------------

    public function testSettingsAndRefusedAddonsAreListed(): void
    {
        $this->created(201);
        $this->core('2026-11-06T12:30:00Z');
        $this->db->table('tblhostingaddons')->where('id', 201)->update(['qty' => 2]);
        $this->setting('catchup_days', '10');

        $this->dailyCron();

        $kinds = array_map(static fn (array $row): string => $row[1] . ':' . ($row[2] ?? '-'), $this->open(11));
        self::assertContains(Difference::KIND_ADDON_REFUSED . ':201', $kinds);
        self::assertContains(Difference::KIND_SETTING . ':-', $kinds);
        $mail = implode("\n", $this->lastMail());
        self::assertStringContainsString('Add-on 201 has a quantity of 2: one Email archiving add-on archives one domain', $mail);
        self::assertStringContainsString('"10"', $mail);
    }

    // ---- groups recorded elsewhere: 9, 12, 14 ------------------------

    public function testRowsRecordedSinceTheLastMailGoOutOnceInTheOrderOfTheGroups(): void
    {
        $this->exampleNine();
        $this->dailyCron();
        self::assertCount(1, $this->reconciliationMails());

        // After the day's mail: a hook fails, a re-bill and a stale reading are recorded.
        $this->later('+2 hours');
        HookGuard::forWhmcs()->run('InvoicePaid', static function (): never {
            throw new \RuntimeException('an example fault');
        });
        $recorder = new DifferenceTable();
        $recorder->record(12, 'storage-rebilled', 'Storage of add-on 201 voided on invoice 7001 is charged again on invoice 7002 (R10.00).', 201);
        $recorder->record(9, 'stale-reading', 'example.test: the size billed was last measured on 2026-11-01, 5 days ago.', 201);

        $this->later('+1 day');
        $this->dailyCron();

        $lines = $this->lastMail();
        self::assertCount(2, $this->reconciliationMails());
        $titles = array_values(array_filter($lines, static fn (string $line): bool => preg_match('/^[A-Z][A-Za-z ]+: /', $line) === 1));
        self::assertSame('Archived with no WHMCS add-on: shop.example.test (40 GB on our storage) - R95 a month not billed', $lines[0]);
        self::assertSame('blog.example.test (client\'s own storage) - R85 a month not billed', $lines[1]);
        self::assertCount(3, $titles);
        self::assertStringStartsWith('Readings: example.test: the size billed was last measured', $titles[0]);
        self::assertStringStartsWith('Storage charged again: Storage of add-on 201', $titles[1]);
        self::assertStringStartsWith('Errors caught in hooks: InvoicePaid: RuntimeException: an example fault', $titles[2]);

        // The next day they are not mailed again; what is still wrong is.
        $this->later('+1 day');
        $this->dailyCron();
        $last = implode("\n", $this->lastMail());
        self::assertCount(3, $this->reconciliationMails());
        self::assertStringNotContainsString('an example fault', $last);
        self::assertStringNotContainsString('charged again on invoice 7002', $last);
        self::assertStringContainsString('shop.example.test (40 GB on our storage)', $last);
    }

    // ---- the mail ----------------------------------------------------

    public function testNothingToReportSendsNoMail(): void
    {
        $this->created(201);
        $this->core('2026-11-06T12:30:00Z');

        $this->dailyCron();

        self::assertSame([], $this->open());
        self::assertSame([], $this->reconciliationMails());
    }

    public function testOneMailADay(): void
    {
        $this->exampleNine();
        $this->dailyCron();
        $this->later('+3 hours');
        $this->addon(205, ['qty' => 3, 'status' => 'Active']);

        // A second run the same day (WHMCS's cron forced again) keeps the list and sends nothing.
        $this->dailyCron();

        self::assertCount(1, $this->reconciliationMails());
        self::assertContains([11, Difference::KIND_ADDON_REFUSED, 205, null, null, null], $this->open(11));
        self::assertSame(1, $this->db->table('mod_relical_differences')->where('domain_guid', self::SHOP)->whereNull('resolved_at')->count());

        $this->later('+1 day');
        $this->dailyCron();
        self::assertCount(2, $this->reconciliationMails());
        self::assertStringContainsString('Add-on 205 has a quantity of 3', implode("\n", $this->lastMail()));
    }

    public function testPausedBillingIsTheFirstLineOfTheMail(): void
    {
        $this->exampleNine();
        $this->setting('billing_paused', 'on');

        $this->dailyCron();

        $lines = $this->lastMail();
        self::assertSame(AdminText::paused(), $lines[0]);
        self::assertSame('', $lines[1]);
        self::assertSame('Archived with no WHMCS add-on: shop.example.test (40 GB on our storage) - R95 a month not billed', $lines[2]);
        self::assertSame(1, substr_count(implode("\n", $lines), 'Billing is paused'));
    }

    public function testTheMailGoesOutAsTheAlertTypeOfTheSettings(): void
    {
        $this->exampleNine();
        $this->setting('alert_type', 'account');

        $this->dailyCron();

        $calls = array_values(array_filter(
            LocalApi::callsOf('SendAdminEmail'),
            static fn (array $call): bool => str_starts_with((string) $call['values']['customsubject'], AdminText::SUBJECT)
        ));
        self::assertCount(1, $calls);
        self::assertSame('account', $calls[0]['values']['type']);
        self::assertSame(AdminText::SUBJECT . ', 2026-11-06: 2 differences', $calls[0]['values']['customsubject']);
    }

    public function testAMailWhmcsRefusesIsSentTheNextDay(): void
    {
        $this->exampleNine();
        LocalApi::reset();
        LocalApi::answer('DecryptPassword', ['result' => 'success', 'password' => FakeRelicalPlesk::ADMIN_KEY]);
        LocalApi::answer('SendAdminEmail', ['result' => 'error', 'message' => 'no administrator receives this type']);
        LocalApi::answer('SendAdminEmail', ['result' => 'success']);

        $this->dailyCron();
        self::assertSame(0, $this->db->table('mod_relical_differences')->whereNotNull('mailed_at')->count());

        $this->later('+1 day');
        $this->dailyCron();

        self::assertCount(2, LocalApi::callsOf('SendAdminEmail'));
        self::assertSame(2, $this->db->table('mod_relical_differences')->whereNotNull('mailed_at')->whereNull('resolved_at')->count());
    }

    /** A catch-up is listed only on the day it was raised: when that day's mail is refused, the next day's mail carries it. */
    public function testACatchUpWhoseMailWhmcsRefusedIsMailedTheNextDay(): void
    {
        $this->fortyDaysShort();
        LocalApi::reset();
        LocalApi::answer('DecryptPassword', ['result' => 'success', 'password' => FakeRelicalPlesk::ADMIN_KEY]);
        LocalApi::answer('SendAdminEmail', ['result' => 'error', 'message' => 'no administrator receives this type']);
        LocalApi::answer('SendAdminEmail', ['result' => 'success']);
        $this->billableItems();

        $this->dailyOn('2026-12-17');
        self::assertCount(1, LocalApi::callsOf('SendAdminEmail'));
        self::assertSame(0, $this->db->table('mod_relical_differences')->whereNotNull('mailed_at')->count());

        $this->dailyOn('2026-12-18');

        self::assertCount(2, LocalApi::callsOf('SendAdminEmail'));
        self::assertContains(
            'Storage not yet collected: example.test of add-on 201: R30 of storage no invoice picked up was raised as a billable item today',
            $this->lastMail()
        );
        // Mailed once, it is resolved the day after.
        $this->dailyOn('2026-12-19');
        self::assertSame([], $this->open(3));
    }

    public function testAServerThatCouldNotBeReadOnADayWhoseMailWasRefusedIsMailedTheNextDay(): void
    {
        $this->created(201);
        $this->core('2026-11-06T12:30:00Z');
        LocalApi::reset();
        LocalApi::answer('DecryptPassword', ['result' => 'success', 'password' => FakeRelicalPlesk::ADMIN_KEY]);
        LocalApi::answer('SendAdminEmail', ['result' => 'error', 'message' => 'no administrator receives this type']);
        LocalApi::answer('SendAdminEmail', ['result' => 'success']);
        $this->fake->failNext(FakeRelicalPlesk::FAULT_TIMEOUT);
        $this->dailyCron();
        self::assertSame(0, $this->db->table('mod_relical_differences')->whereNotNull('mailed_at')->count());

        $this->later('+1 day');
        $this->dailyCron();

        self::assertCount(2, LocalApi::callsOf('SendAdminEmail'));
        self::assertStringContainsString('Readings: ', implode("\n", $this->lastMail()));
        self::assertSame([[9, Difference::KIND_USAGE_UNREAD, null, null, null, null]], $this->open(9));
    }

    // ---- scope guard and terms ---------------------------------------

    public function testTheScopeGuardLimitsWhatIsCompared(): void
    {
        $this->exampleNine();
        $this->created(201);
        $this->core('2026-11-06T12:40:00Z');
        $this->fake->setSizes(self::SHOP, 45_000_000_000, 40_000_000_000, '2026-11-06T12:40:00Z');
        $this->db->table('tblhostingaddons')->where('id', 201)->update(['recurring' => '80.00']);
        $this->setting('scope_client_ids', '999');

        $this->dailyCron();

        self::assertSame([], $this->open());
        self::assertSame([], $this->reconciliationMails());
    }

    /** Storage rows still being added and open intents of a client outside the scope are not listed. */
    public function testTheScopeGuardLeavesOutAnotherClientsStorageRowsAndIntents(): void
    {
        $this->created(201);
        $this->core('2026-11-06T12:30:00Z');
        $this->db->table('mod_relical_charges')->insert([
            'addon_id' => 201, 'slot_start' => '2026-11-06', 'delta_blocks' => 1, 'amount_cents' => 1000, 'kind' => 'topup',
            'state' => 'adding', 'invoice_id' => 7001, 'line_group' => 'a201-0011223344556677', 'created_at' => '2026-11-06 11:00:00',
            'line_description' => 'Email archiving storage for example.test: additional 100 GB used, 06/11/2026 - 05/12/2026',
        ]);
        $this->fake->failNext(FakeRelicalPlesk::FAULT_TIMEOUT);
        self::assertSame('success', $this->call('SuspendAccount', 201));
        $this->later('+2 hours');
        $this->setting('scope_client_ids', '999');

        $this->dailyCron();

        $kinds = array_column($this->open(), 1);
        self::assertNotContains(Difference::KIND_STILL_ADDING, $kinds);
        self::assertNotContains(Difference::KIND_INTENT_OPEN, $kinds);

        // The same rows are listed once the client is in scope.
        $this->setting('scope_client_ids', (string) self::CLIENT);
        $this->later('+1 day');
        $this->dailyCron();
        $kinds = array_column($this->open(), 1);
        self::assertContains(Difference::KIND_STILL_ADDING, $kinds);
        self::assertContains(Difference::KIND_INTENT_OPEN, $kinds);
    }

    public function testTheTermsAreSyncedBeforeAnythingIsPriced(): void
    {
        (new TermsStore($this->db, $this->repo))->sync('admin:1');
        $this->exampleNine();
        $this->setting('archive_block_price', '12.00');

        $result = Reconciler::fromWhmcs()->run();

        $latest = (new TermsStore($this->db, $this->repo))->latest();
        self::assertNotNull($latest);
        self::assertSame('cron', $latest->savedBy);
        self::assertSame(1200, $latest->blockCents('ZAR'));
        self::assertSame(9700, $result['found'][0]->amountCents);
        self::assertSame(2, $result['mailed']);
    }

    // ---- the scene ---------------------------------------------------

    /**
     * D3 example 9: the Plesk administrator switches archiving on for
     * shop.example.test (40 GB on our storage) and for blog.example.test
     * (on the client's own storage), with no addon in WHMCS.
     */
    private function exampleNine(): void
    {
        $this->fake->addDomain('17', '24', 'blog.example.test', self::BLOG);
        $this->fake->setAdminSwitch(self::SHOP, 'on');
        $this->fake->setAdminSwitch(self::BLOG, 'on');
        $this->fake->setDestinationOwner(self::BLOG, 'client');
        $this->core('2026-11-06T04:00:00Z');
        $this->fake->setSizes(self::SHOP, 45_000_000_000, 40_000_000_000, '2026-11-06T03:50:00Z');
    }

    /** Addon 201 Active on example.test, Suspended, with an unpaid invoice due on $due (Termination Days 84). */
    private function suspendedSince(string $due): void
    {
        $this->created(201);
        $this->core('2026-11-06T12:30:00Z');
        $this->invoice(201, 'Unpaid', $due);
        $this->configuration('AutoTerminationDays', '84');
        self::assertSame('success', $this->call('SuspendAccount', 201));
    }

    /** WHMCS's daily automation at 00:10 on $day. */
    private function dailyOn(string $day): void
    {
        $this->now = new \DateTimeImmutable($day . ' 00:10:00', new \DateTimeZone(self::ZONE));
        $this->dailyCron();
    }

    /** A measured reading of $bytes on our storage for the addon at $local. */
    private function measured(int $addonId, string $local, int $bytes): void
    {
        $zone = new \DateTimeZone(self::ZONE);
        $at = new \DateTimeImmutable($local, $zone);
        (new ReadingStore($this->db, $zone))->keep($addonId, Reading::measured($bytes, Blocks::OWNER_PROVIDER, $at, $at, $zone));
    }

    /** Another line on the invoice. */
    /**
     * Agency Discount's settings, as its Settings tab saves them in
     * tbladdonmodules; a setting given again replaces the stored one.
     *
     * @param array<string, string> $settings
     */
    private function agency(array $settings): void
    {
        foreach ($settings as $setting => $value) {
            $this->db->table('tbladdonmodules')->where('module', 'agencydiscount')->where('setting', $setting)->delete();
            WhmcsTables::insert($this->db, 'tbladdonmodules', ['module' => 'agencydiscount', 'setting' => $setting, 'value' => $value]);
        }
    }

    private function line(int $invoiceId, string $type, int $relId, string $amount): int
    {
        return WhmcsTables::insert($this->db, 'tblinvoiceitems', [
            'invoiceid' => $invoiceId, 'userid' => self::CLIENT, 'type' => $type, 'relid' => $relId,
            'description' => $type . ' line', 'amount' => $amount, 'taxed' => 0, 'duedate' => '2026-11-01',
            'paymentmethod' => 'banktransfer',
        ]);
    }

    /**
     * Addon 201 on example.test holds 250 GB from its first day, which no
     * invoice picks up; the catch-up has run every day up to 16 December,
     * 40 days, and raised nothing yet.
     */
    private function fortyDaysShort(): void
    {
        $this->billableItems();
        $this->created(201);
        $this->core('2026-11-06T12:30:00Z');
        $this->measured(201, '2026-11-07 03:40', 250_000_000_000);
        for ($day = '2026-11-07'; $day !== '2026-12-17'; $day = Day::addDays($day, 1)) {
            $this->now = new \DateTimeImmutable($day . ' 00:10:00', new \DateTimeZone(self::ZONE));
            CatchUp::fromWhmcs()->run();
        }
        self::assertSame([], LocalApi::callsOf('AddBillableItem'), 'not before 40 days');
    }

    /** AddBillableItem as WHMCS answers it: a row of tblbillableitems. */
    private function billableItems(): void
    {
        LocalApi::answer('AddBillableItem', function (array $values): array {
            $id = WhmcsTables::insert($this->db, 'tblbillableitems', [
                'userid' => (int) $values['clientid'], 'description' => (string) $values['description'],
                'hours' => '1.00', 'amount' => (string) $values['amount'], 'invoiceaction' => 1,
                'duedate' => $this->now->format('Y-m-d'),
            ]);

            return ['result' => 'success', 'billableid' => (string) $id];
        });
    }

    /**
     * Every call whose packet $fails matches fails as a transport fault
     * whose message carries the server key; the others reach the scene's
     * fake.
     *
     * @param \Closure(string): bool $fails
     */
    private function transportFailing(\Closure $fails): void
    {
        $scene = $this->fake;
        Factory::$transportFactory = static fn (): HttpTransportInterface => new class ($scene, $fails) implements HttpTransportInterface {
            public function __construct(private readonly FakeRelicalPlesk $scene, private readonly \Closure $fails)
            {
            }

            public function post(Credentials $credentials, string $packet): string
            {
                if (($this->fails)($packet)) {
                    throw new TransportException('the connection was reset after the header KEY: ' . FakeRelicalPlesk::ADMIN_KEY);
                }

                return $this->scene->post($credentials, $packet);
            }
        };
    }

    private function assertNoKeyInRowsOrMail(): void
    {
        foreach ($this->db->table('mod_relical_differences')->pluck('detail') as $detail) {
            self::assertStringNotContainsString(FakeRelicalPlesk::ADMIN_KEY, (string) $detail);
        }
        $this->assertNoKeyLeaked();
    }

    /** The core's next run at $at (UTC). */
    private function core(string $at): void
    {
        $this->fake->coreRun($at);
    }

    /** A control client of another system with the administrator's key. */
    private function otherClient(): ControlClient
    {
        return new ControlClient(
            Credentials::create('other.scene.example.test', FakeRelicalPlesk::ADMIN_KEY),
            $this->fake,
            false,
            static function (int $seconds): void {
            },
        );
    }

    /**
     * Calls to the hosts named go to their own fake; every other call to
     * the scene's fake.
     *
     * @param array<string, FakeRelicalPlesk> $fakes
     */
    private function transportByHost(array $fakes): void
    {
        $scene = $this->fake;
        Factory::$transportFactory = static fn (): HttpTransportInterface => new class ($scene, $fakes) implements HttpTransportInterface {
            /** @param array<string, FakeRelicalPlesk> $fakes */
            public function __construct(private readonly FakeRelicalPlesk $scene, private readonly array $fakes)
            {
            }

            public function post(Credentials $credentials, string $packet): string
            {
                $host = explode(':', $credentials->serverKey())[0];

                return ($this->fakes[$host] ?? $this->scene)->post($credentials, $packet);
            }
        };
    }

    /**
     * The unresolved rows, by group then id: group, kind, addon, GUID,
     * amount, currency.
     *
     * @return list<array{0: int, 1: string, 2: ?int, 3: ?string, 4: ?int, 5: ?string}>
     */
    private function open(?int $group = null): array
    {
        $query = $this->db->table('mod_relical_differences')->whereNull('resolved_at')->orderBy('group')->orderBy('id');
        if ($group !== null) {
            $query->where('group', $group);
        }
        $out = [];
        foreach ($query->get() as $row) {
            $r = (array) $row;
            $out[] = [
                (int) $r['group'],
                (string) $r['kind'],
                $r['addon_id'] === null ? null : (int) $r['addon_id'],
                $r['domain_guid'] === null ? null : (string) $r['domain_guid'],
                $r['amount_cents'] === null ? null : (int) $r['amount_cents'],
                $r['currency_code'] === null ? null : (string) $r['currency_code'],
            ];
        }

        return $out;
    }

    /**
     * The reconciliation's mails, their text as the administrator reads it.
     *
     * @return list<array{subject: string, lines: list<string>}>
     */
    private function reconciliationMails(): array
    {
        $out = [];
        foreach (LocalApi::callsOf('SendAdminEmail') as $call) {
            $subject = (string) $call['values']['customsubject'];
            if (!str_starts_with($subject, AdminText::SUBJECT)) {
                continue;
            }
            $text = html_entity_decode(str_replace('<br />', '', (string) $call['values']['custommessage']), ENT_QUOTES | ENT_HTML5, 'UTF-8');
            $out[] = ['subject' => $subject, 'lines' => explode("\n", rtrim($text, "\n"))];
        }

        return $out;
    }

    /** @return list<string> */
    private function lastMail(): array
    {
        $mails = $this->reconciliationMails();
        self::assertNotSame([], $mails, 'no reconciliation mail was sent');

        return $mails[count($mails) - 1]['lines'];
    }
}
