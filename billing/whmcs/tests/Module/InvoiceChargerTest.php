<?php

declare(strict_types=1);

namespace Relical\Whmcs\Tests\Module;

use Relical\Whmcs\Tests\Stubs\HookRegistry;
use Relical\Whmcs\Tests\Stubs\LocalApi;
use Relical\Whmcs\Tests\Support\InvoiceDesk;
use Relical\Whmcs\Tests\Support\WhmcsTables;
use WHMCS\Module\Server\Relical\Billing\Blocks;
use WHMCS\Module\Server\Relical\Billing\Charge;
use WHMCS\Module\Server\Relical\Billing\ChargeLedger;
use WHMCS\Module\Server\Relical\Billing\InvoiceCharger;
use WHMCS\Module\Server\Relical\Billing\ItemTracker;

/**
 * Plan W14: the storage lines WHMCS's InvoiceCreation hook adds, on
 * invoices shaped as WHMCS writes them. The worked examples 1, 2, 4, 5, 6,
 * 7 and 11 of D3.7 give the invoice totals; the rest are the
 * interleavings in which a block could be charged twice or lost: the hook
 * run twice, a crash on either side of UpdateInvoice, the resolver racing
 * a slow hook, an invoice paid by credit before or while its lines are
 * added, and the scope guard.
 *
 * Terms: block 10.00 per decimal 100 GB, floor one block, base 85.00 (the
 * addon's own line), monthly unless said, in the currency for tests.
 */
final class InvoiceChargerTest extends StorageTestCase
{
    private const TOPUP_DEC = 'Email archiving storage for example.test: additional 100 GB used, 03/12/2026 - 02/01/2027';

    // ---- worked examples of D3.7 ----

    public function testExample1ANewDomainOnTheProvidersStorage(): void
    {
        $addon = $this->orderedAddon();
        $order = 1;

        $b = $this->renewal($addon);
        self::assertSame([self::ADVANCE_DEC => 2000, self::TOPUP_NOV => 2000], $this->desk->storage($b));
        self::assertSame(12500, $this->desk->total($b));
        $this->desk->setStatus($b, 'Paid');
        $this->desk->setNextDue($addon, '2027-01-03');

        $this->desk->read($addon, '2026-12-15 03:40', self::THREE);

        $this->at('2026-12-27 00:10');
        $c = $this->desk->invoice('2026-12-27', [['addon' => $addon, 'from' => '2027-01-03', 'to' => '2027-02-02']]);
        $this->create($c);
        self::assertSame([
            'Email archiving storage for example.test: 300 GB, 03/01/2027 - 02/02/2027' => 3000,
            self::TOPUP_DEC => 1000,
        ], $this->desk->storage($c));
        self::assertSame(12500, $this->desk->total($c));

        self::assertSame(33500, $this->desk->total($order) + $this->desk->total($b) + $this->desk->total($c));
        foreach ([$b, $c] as $invoice) {
            foreach (array_keys($this->desk->storage($invoice)) as $text) {
                self::assertDoesNotMatchRegularExpression('/tax|vat|block|slot|floor|relical|plesk/i', $text);
            }
        }
        foreach ($this->rows($addon) as $row) {
            self::assertSame(Charge::STATE_CONFIRMED, $row->state);
            self::assertNotNull($row->invoiceItemId);
        }
        self::assertSame(2, $this->ledger()->slotCharged($addon, '2026-11-03'));
        self::assertSame(3, $this->ledger()->slotCharged($addon, '2026-12-03'));
        self::assertSame(3, $this->ledger()->slotCharged($addon, '2027-01-03'));
    }

    public function testExample2TheClientsOwnDestinationThenTheProviders(): void
    {
        $addon = $this->desk->addon('example.test', '2026-11-03', '2026-11-03');
        $this->at('2026-11-03 09:00');
        $order = $this->desk->invoice('2026-11-03', [['addon' => $addon, 'from' => '2026-11-03', 'to' => '2026-12-02']], 'Paid');
        $this->create($order);
        $this->desk->setNextDue($addon, '2026-12-03');
        $this->desk->bind($addon, 'example.test');
        $this->desk->assume($addon, '2026-11-03 10:00', Blocks::OWNER_CLIENT);
        $this->desk->read($addon, '2026-11-04 03:40', 0, Blocks::OWNER_CLIENT);

        foreach ([['2026-11-26', '2026-12-03', '2027-01-02', '2027-01-03'], ['2026-12-27', '2027-01-03', '2027-02-02', '2027-02-03']] as [$day, $from, $to, $next]) {
            $this->at($day . ' 00:10');
            $invoice = $this->desk->invoice($day, [['addon' => $addon, 'from' => $from, 'to' => $to]]);
            $this->create($invoice);
            self::assertSame([], $this->desk->storage($invoice), $day . ': nothing on the client\'s own storage');
            self::assertSame(8500, $this->desk->total($invoice));
            $this->desk->setStatus($invoice, 'Paid');
            $this->desk->setNextDue($addon, $next);
        }

        // 10 January: moved to the provider's storage, 0.4 GB (the floor).
        $this->desk->read($addon, '2027-01-10 03:40', 400_000_000);

        $this->at('2027-01-27 00:10');
        $jan = $this->desk->invoice('2027-01-27', [['addon' => $addon, 'from' => '2027-02-03', 'to' => '2027-03-02']]);
        $this->create($jan);
        self::assertSame([
            'Email archiving storage for example.test: 100 GB, 03/02/2027 - 02/03/2027' => 1000,
            'Email archiving storage for example.test: additional 100 GB used, 03/01/2027 - 02/02/2027' => 1000,
        ], $this->desk->storage($jan));
        self::assertSame(10500, $this->desk->total($jan));
    }

    public function testExample4PleskUnreachableBillsTheCarriedFigureAndTopsUpLater(): void
    {
        $addon = $this->desk->addon('example.test', '2027-03-03', '2027-03-03');
        $this->desk->bind($addon, 'example.test');
        $this->desk->read($addon, '2027-02-08 03:40', 296 * InvoiceDesk::GB);

        $this->at('2027-02-24 00:10');
        $feb = $this->desk->invoice('2027-02-24', [['addon' => $addon, 'from' => '2027-03-03', 'to' => '2027-04-02']]);
        $this->create($feb);
        self::assertSame(['Email archiving storage for example.test: 300 GB, 03/03/2027 - 02/04/2027' => 3000], $this->desk->storage($feb));
        $this->desk->setStatus($feb, 'Paid');
        $this->desk->setNextDue($addon, '2027-04-03');

        // Reads fail from 10 to 28 March: 296 GB is carried, never zero.
        $this->desk->carry($addon, '2027-03-10', '2027-03-27');
        $this->at('2027-03-27 00:10');
        $mar = $this->desk->invoice('2027-03-27', [['addon' => $addon, 'from' => '2027-04-03', 'to' => '2027-05-02']]);
        $this->create($mar);
        self::assertSame(['Email archiving storage for example.test: 300 GB, 03/04/2027 - 02/05/2027' => 3000], $this->desk->storage($mar));
        $this->desk->setStatus($mar, 'Paid');
        $this->desk->setNextDue($addon, '2027-05-03');

        $this->desk->carry($addon, '2027-03-28', '2027-03-28');
        $this->desk->read($addon, '2027-03-29 03:40', 312 * InvoiceDesk::GB);
        $this->desk->read($addon, '2027-04-03 03:40', 318 * InvoiceDesk::GB);

        $this->at('2027-04-26 00:10');
        $apr = $this->desk->invoice('2027-04-26', [['addon' => $addon, 'from' => '2027-05-03', 'to' => '2027-06-02']]);
        $this->create($apr);
        self::assertSame([
            'Email archiving storage for example.test: 400 GB, 03/05/2027 - 02/06/2027' => 4000,
            'Email archiving storage for example.test: additional 100 GB used, 03/03/2027 - 02/04/2027' => 1000,
            'Email archiving storage for example.test: additional 100 GB used, 03/04/2027 - 02/05/2027' => 1000,
        ], $this->desk->storage($apr));
        self::assertSame(14500, $this->desk->total($apr));
    }

    public function testExample5ThreeDomainsOnOneInvoice(): void
    {
        $sizes = ['example.test' => self::TWO, 'shop.example.test' => 40 * InvoiceDesk::GB, 'mail.example.test' => 30 * InvoiceDesk::GB];
        $lines = [];
        foreach ($sizes as $domain => $bytes) {
            $addon = $this->desk->addon($domain, '2026-12-03', '2026-12-03');
            $this->desk->bind($addon, $domain);
            $this->desk->read($addon, '2026-11-20 03:40', $bytes);
            $lines[] = ['addon' => $addon, 'from' => '2026-12-03', 'to' => '2027-01-02', 'domain' => $domain];
        }
        $this->at('2026-11-26 00:10');
        $invoice = $this->desk->invoice('2026-11-26', $lines);
        $this->create($invoice);

        self::assertSame([
            'Email archiving storage for example.test: 200 GB, 03/12/2026 - 02/01/2027' => 2000,
            'Email archiving storage for shop.example.test: 100 GB, 03/12/2026 - 02/01/2027' => 1000,
            'Email archiving storage for mail.example.test: 100 GB, 03/12/2026 - 02/01/2027' => 1000,
        ], $this->desk->storage($invoice));
        self::assertSame(29500, $this->desk->total($invoice));
    }

    public function testExample6AProratedFirstPeriodCoversTwoSlots(): void
    {
        $addon = $this->desk->addon('example.test', '2026-11-20', '2026-11-20');
        $this->at('2026-11-20 09:00');
        $order = $this->desk->invoice('2026-11-20', [['addon' => $addon, 'from' => '2026-11-20', 'to' => '2026-12-31', 'amount' => 11617]]);
        $this->create($order);
        self::assertSame([], $this->desk->storage($order), 'the order invoice carries the prorated base only');
        $this->desk->setStatus($order, 'Paid');
        $this->desk->setNextDue($addon, '2027-01-01');
        $this->desk->bind($addon, 'example.test');
        $this->desk->read($addon, '2026-11-21 03:40', self::TWO);

        $this->at('2026-12-25 00:10');
        $jan = $this->desk->invoice('2026-12-25', [['addon' => $addon, 'from' => '2027-01-01', 'to' => '2027-01-31']]);
        $this->create($jan);
        self::assertSame([
            'Email archiving storage for example.test: 200 GB, 01/01/2027 - 31/01/2027' => 2000,
            'Email archiving storage for example.test: additional 200 GB used, 20/11/2026 - 30/11/2026' => 2000,
            'Email archiving storage for example.test: additional 200 GB used, 01/12/2026 - 31/12/2026' => 2000,
        ], $this->desk->storage($jan));
        self::assertSame(14500, $this->desk->total($jan));
    }

    public function testExample7AnAnnualAddonTopsUpOnlyTheMonthsThatGrew(): void
    {
        $addon = $this->desk->addon('example.test', '2026-12-03', '2026-12-03', 'Annually', recurring: 102000);
        $this->desk->bind($addon, 'example.test');
        $this->desk->read($addon, '2026-11-04 03:40', self::TWO);

        $this->at('2026-11-05 00:10');
        $first = $this->desk->invoice('2026-11-05', [['addon' => $addon, 'from' => '2026-12-03', 'to' => '2027-12-02', 'amount' => 102000]]);
        $this->create($first);
        self::assertSame(['Email archiving storage for example.test: 200 GB, 03/12/2026 - 02/12/2027' => 24000], $this->desk->storage($first));
        self::assertSame(126000, $this->desk->total($first));
        $this->desk->setStatus($first, 'Paid');
        $this->desk->setNextDue($addon, '2027-12-03');

        // Month 11: the archive reaches three blocks.
        $this->desk->read($addon, '2027-10-10 03:40', self::THREE);

        $this->at('2027-11-05 00:10');
        $second = $this->desk->invoice('2027-11-05', [['addon' => $addon, 'from' => '2027-12-03', 'to' => '2028-12-02', 'amount' => 102000]]);
        $this->create($second);
        self::assertSame([
            'Email archiving storage for example.test: 300 GB, 03/12/2027 - 02/12/2028' => 36000,
            'Email archiving storage for example.test: additional 100 GB used, 03/10/2027 - 02/11/2027' => 1000,
            'Email archiving storage for example.test: additional 100 GB used, 03/11/2027 - 02/12/2027' => 1000,
        ], $this->desk->storage($second));
        self::assertSame(102000 + 36000 + 2000, $this->desk->total($second), 'R20 for months 11 and 12, not R120');
    }

    /**
     * Example 11: invoice B carries the top-up of slot 03/12 to 3 blocks;
     * B is cancelled, so the next invoice C carries that top-up again and
     * the re-bill is listed; B is reopened before C is paid, so C's re-bill
     * line comes off and the client is asked for the R10 once.
     */
    public function testExample11ACancelledInvoiceThatCarriedATopUp(): void
    {
        [$addon, $b] = $this->exampleElevenUpToB();

        $this->cancel($b);
        self::assertSame(2, $this->ledger()->slotCharged($addon, '2026-12-03'), 'B\'s top-up no longer counts');

        $c = $this->exampleElevenC($addon);
        self::assertSame([
            'Email archiving storage for example.test: 300 GB, 03/01/2027 - 02/02/2027' => 3000,
            self::TOPUP_DEC => 1000,
        ], $this->desk->storage($c));
        self::assertCount(1, $this->differenceDetails(InvoiceCharger::KIND_REBILLED), 'the re-bill is listed');
        self::assertStringContainsString('invoice #' . $c, $this->differenceDetails(InvoiceCharger::KIND_REBILLED)[0]);

        $this->reopen($b);
        self::assertSame(['Email archiving storage for example.test: 300 GB, 03/01/2027 - 02/02/2027' => 3000], $this->desk->storage($c));
        self::assertSame(11500, $this->desk->total($c));
        self::assertSame([self::TOPUP_DEC => 1000], $this->desk->storage($b));
        self::assertSame(3, $this->ledger()->slotCharged($addon, '2026-12-03'), 'R10 asked once, on B');
        self::assertNotContains(ItemTracker::KIND_CHARGED_TWICE, $this->differenceKinds());
    }

    public function testACancelledInvoiceReopenedAfterTheRebillWasPaidIsListedAsChargedTwice(): void
    {
        [$addon, $b] = $this->exampleElevenUpToB();
        $this->cancel($b);
        $c = $this->exampleElevenC($addon);
        $this->desk->setStatus($c, 'Paid');

        $this->reopen($b);
        self::assertSame(12500, $this->desk->total($c), 'a paid invoice is never changed');
        $twice = $this->differenceDetails(ItemTracker::KIND_CHARGED_TWICE);
        self::assertCount(1, $twice);
        self::assertStringContainsString('invoice #' . $b, $twice[0]);
        self::assertStringContainsString('invoice #' . $c, $twice[0]);
        self::assertStringContainsString('10.00', $twice[0]);
        self::assertSame(
            ItemTracker::GROUP_CLIENT_WRONGED,
            (int) $this->db->table('mod_relical_differences')->where('kind', ItemTracker::KIND_CHARGED_TWICE)->value('group'),
        );
    }

    // ---- idempotency and interleavings ----

    public function testTheHookRunTwiceOnOneInvoiceAddsItsLinesOnce(): void
    {
        $addon = $this->orderedAddon();
        $b = $this->renewal($addon);
        $this->create($b);
        $this->later('+2 hours');
        $this->create($b);

        self::assertSame([self::ADVANCE_DEC => 2000, self::TOPUP_NOV => 2000], $this->desk->storage($b));
        self::assertCount(1, LocalApi::callsOf('UpdateInvoice'));
        self::assertCount(2, $this->rows($addon));
    }

    public function testACrashAfterTheRowsAndBeforeTheLineIsReleasedAndChargedAgain(): void
    {
        $addon = $this->orderedAddon();
        $this->desk->beforeUpdate = static function (): void {
            throw new \RuntimeException('the PHP process stopped');
        };
        $b = $this->renewal($addon);
        $this->desk->beforeUpdate = null;

        self::assertSame([], $this->desk->storage($b));
        self::assertSame([Charge::STATE_ADDING, Charge::STATE_ADDING], array_map(static fn ($r): string => $r->state, $this->rows($addon)));
        $this->create($b);
        self::assertCount(2, $this->rows($addon), 'adding rows count as charged: nothing planned twice');

        $this->later('+10 minutes');
        $this->cron();
        self::assertSame([Charge::STATE_ADDING, Charge::STATE_ADDING], array_map(static fn ($r): string => $r->state, $this->rows($addon)), 'younger than 30 minutes: left alone');

        $this->later('+25 minutes');
        $this->cron();
        foreach ($this->rows($addon) as $row) {
            self::assertSame(Charge::STATE_VOID, $row->state);
            self::assertSame(ChargeLedger::VOID_NOT_ADDED, $row->voidReason);
        }
        self::assertContains(ItemTracker::KIND_RELEASED, $this->differenceKinds());

        // The next invoice charges every released block again.
        $this->at('2026-12-27 00:10');
        $c = $this->desk->invoice('2026-12-27', [['addon' => $addon, 'from' => '2027-01-03', 'to' => '2027-02-02']]);
        $this->create($c);
        self::assertSame([
            'Email archiving storage for example.test: 200 GB, 03/01/2027 - 02/02/2027' => 2000,
            self::TOPUP_NOV => 2000,
            'Email archiving storage for example.test: additional 200 GB used, 03/12/2026 - 02/01/2027' => 2000,
        ], $this->desk->storage($c));
    }

    public function testACrashAfterTheLineAndBeforeTheConfirmationIsConfirmedByTheResolver(): void
    {
        $addon = $this->orderedAddon();
        $this->desk->failGetInvoiceAfterUpdate = true;
        $b = $this->renewal($addon);
        $this->desk->failGetInvoiceAfterUpdate = false;

        self::assertSame([self::ADVANCE_DEC => 2000, self::TOPUP_NOV => 2000], $this->desk->storage($b));
        self::assertSame([Charge::STATE_ADDING, Charge::STATE_ADDING], array_map(static fn ($r): string => $r->state, $this->rows($addon)));

        $this->later('+31 minutes');
        $this->cron();
        $items = array_column(array_filter($this->desk->lines($b), static fn (array $l): bool => $l['type'] === ''), 'id');
        foreach ($this->rows($addon) as $i => $row) {
            self::assertSame(Charge::STATE_CONFIRMED, $row->state);
            self::assertSame($items[$i], $row->invoiceItemId);
        }

        $this->at('2026-12-27 00:10');
        $c = $this->desk->invoice('2026-12-27', [['addon' => $addon, 'from' => '2027-01-03', 'to' => '2027-02-02']]);
        $this->create($c);
        self::assertSame(['Email archiving storage for example.test: 200 GB, 03/01/2027 - 02/02/2027' => 2000], $this->desk->storage($c), 'nothing charged twice');
    }

    public function testTheResolverRacingASlowHookRemovesTheLineWhoseConfirmFails(): void
    {
        $addon = $this->orderedAddon();
        $this->desk->beforeUpdate = function (array $values): void {
            if (isset($values['newitemdescription'])) {
                $this->later('+40 minutes');
                $this->cron();
            }
        };
        $b = $this->renewal($addon);
        $this->desk->beforeUpdate = null;

        self::assertSame([], $this->desk->storage($b), 'no line stands without a live charge');
        self::assertSame(8500, $this->desk->total($b));
        $updates = LocalApi::callsOf('UpdateInvoice');
        self::assertCount(3, $updates, 'two lines added, then each removed');
        self::assertArrayHasKey('newitemdescription', $updates[0]['values']);
        self::assertArrayHasKey('deletelineids', $updates[1]['values']);
        self::assertArrayHasKey('deletelineids', $updates[2]['values']);
        foreach ($this->rows($addon) as $row) {
            self::assertSame(Charge::STATE_VOID, $row->state);
        }
        self::assertSame(0, $this->ledger()->slotCharged($addon, '2026-12-03'));
    }

    public function testTheResolverLeavesARowYoungerThanThirtyMinutesToTheSlowHook(): void
    {
        $addon = $this->orderedAddon();
        $this->desk->beforeUpdate = function (array $values): void {
            if (isset($values['newitemdescription'])) {
                $this->later('+10 minutes');
                $this->cron();
            }
        };
        $b = $this->renewal($addon);
        $this->desk->beforeUpdate = null;

        self::assertSame([self::ADVANCE_DEC => 2000, self::TOPUP_NOV => 2000], $this->desk->storage($b));
        foreach ($this->rows($addon) as $row) {
            self::assertSame(Charge::STATE_CONFIRMED, $row->state);
        }
    }

    // ---- invoices paid by credit ----

    public function testAnInvoicePaidByCreditBeforeTheHookGetsBillableItemsInstead(): void
    {
        $addon = $this->orderedAddon();
        $b = $this->renewal($addon, 'Paid');

        self::assertSame([], $this->desk->storage($b));
        self::assertCount(0, LocalApi::callsOf('UpdateInvoice'));
        self::assertSame([[self::ADVANCE_DEC, 2000], [self::TOPUP_NOV, 2000]], array_map(
            static fn (array $b): array => [$b['description'], $b['cents']],
            $this->desk->billables(),
        ));
        self::assertSame('nextcron', LocalApi::callsOf('AddBillableItem')[0]['values']['invoiceaction']);
        $billables = array_column($this->desk->billables(), 'id');
        foreach ($this->rows($addon) as $i => $row) {
            self::assertSame(Charge::STATE_CONFIRMED, $row->state);
            self::assertSame($billables[$i], $row->billableId);
            self::assertNull($row->invoiceId);
        }
        self::assertSame(2, $this->ledger()->slotCharged($addon, '2026-12-03'));
    }

    public function testAnInvoicePaidWhileItsLinesAreAddedHasThemMovedToBillableItems(): void
    {
        $addon = $this->orderedAddon();
        $this->desk->beforeUpdate = function (array $values): void {
            if (isset($values['newitemdescription'])) {
                // The client's credit was applied meanwhile.
                $this->desk->setStatus((int) $values['invoiceid'], 'Paid');
            }
        };
        $b = $this->renewal($addon);

        self::assertSame([], $this->desk->storage($b));
        self::assertCount(2, $this->desk->billables());
        $rows = $this->rows($addon);
        self::assertCount(4, $rows);
        self::assertSame([ChargeLedger::VOID_PAID_BEFORE_LINES, ChargeLedger::VOID_PAID_BEFORE_LINES], [$rows[0]->voidReason, $rows[1]->voidReason]);
        self::assertSame([$rows[0]->id, $rows[1]->id], [$rows[2]->rebillOf, $rows[3]->rebillOf]);
        self::assertSame(array_column($this->desk->billables(), 'id'), [$rows[2]->billableId, $rows[3]->billableId]);
        self::assertSame(2, $this->ledger()->slotCharged($addon, '2026-12-03'), 'charged once');
        self::assertSame(2, $this->ledger()->slotCharged($addon, '2026-11-03'));
    }

    public function testLinesWhmcsKeepsOnAPaidInvoiceStayAndAreListed(): void
    {
        $addon = $this->orderedAddon();
        $this->desk->refuseDeleteOnPaid = true;
        $this->desk->beforeUpdate = function (array $values): void {
            if (isset($values['newitemdescription'])) {
                $this->desk->setStatus((int) $values['invoiceid'], 'Paid');
            }
        };
        $b = $this->renewal($addon);

        self::assertSame([self::ADVANCE_DEC => 2000, self::TOPUP_NOV => 2000], $this->desk->storage($b));
        self::assertSame([], $this->desk->billables(), 'never billed twice');
        self::assertCount(2, $this->differenceDetails(InvoiceCharger::KIND_LINES_ON_PAID));
        foreach ($this->rows($addon) as $row) {
            self::assertSame(Charge::STATE_CONFIRMED, $row->state);
        }
    }

    // ---- what the hook reads, and for whom ----

    public function testAnInvoiceOfAClientOutsideTheScopeIsOnlyReadForLineTypes(): void
    {
        $addon = $this->orderedAddon();
        $this->desk->settings(['scope_client_ids' => '999']);
        LocalApi::reset();
        $this->at('2026-11-26 00:10');
        $b = $this->desk->invoice('2026-11-26', [['addon' => $addon, 'from' => '2026-12-03', 'to' => '2027-01-02']]);
        $this->db->enableQueryLog();
        $this->db->flushQueryLog();

        $this->create($b);
        $queries = $this->db->getQueryLog();
        $this->db->disableQueryLog();
        self::assertNotSame([], $queries);

        self::assertSame([], LocalApi::calls());
        self::assertSame([], $this->desk->storage($b));
        self::assertSame([], $this->rows($addon));
        $itemReads = 0;
        foreach ($queries as $query) {
            foreach (['tblhostingaddons', 'tblinvoices"', 'tblclients', 'mod_relical_bindings', 'mod_relical_readings', 'mod_relical_charges'] as $table) {
                self::assertStringNotContainsString($table, $query['query']);
            }
            if (str_contains($query['query'], 'tblinvoiceitems')) {
                $itemReads++;
                self::assertStringNotContainsString('*', $query['query'], 'only the line types are read');
                foreach (['"description"', '"amount"', '"notes"', '"duedate"'] as $column) {
                    self::assertStringNotContainsString($column, $query['query']);
                }
            }
        }
        self::assertSame(1, $itemReads);
    }

    public function testPausedBillingAddsNothingAndLosesNothing(): void
    {
        $addon = $this->orderedAddon();
        $this->desk->settings(['billing_paused' => 'on']);
        $b = $this->renewal($addon);
        self::assertSame([], $this->desk->storage($b));
        self::assertSame([], $this->rows($addon));

        $this->desk->settings(['billing_paused' => '']);
        $this->at('2026-12-27 00:10');
        $c = $this->desk->invoice('2026-12-27', [['addon' => $addon, 'from' => '2027-01-03', 'to' => '2027-02-02']]);
        $this->create($c);
        self::assertSame([
            'Email archiving storage for example.test: 200 GB, 03/01/2027 - 02/02/2027' => 2000,
            self::TOPUP_NOV => 2000,
            'Email archiving storage for example.test: additional 200 GB used, 03/12/2026 - 02/01/2027' => 2000,
        ], $this->desk->storage($c), 'the paused months are charged once billing resumes');
    }

    public function testALineOfAnAddonOnAnotherClientsInvoiceGetsNothing(): void
    {
        $addon = $this->orderedAddon();
        $this->at('2026-11-26 00:10');
        $invoice = $this->desk->invoice('2026-11-26', [['addon' => $addon, 'from' => '2026-12-03', 'to' => '2027-01-02']], 'Unpaid', InvoiceDesk::OTHER_CLIENT);
        $this->create($invoice);

        self::assertSame([], $this->desk->storage($invoice));
        self::assertSame([], $this->rows($addon));
        self::assertContains(InvoiceCharger::KIND_OTHER_CLIENT, $this->differenceKinds());
    }

    public function testTheStorageLinesAreTaxedAsTheAddonsOwnLine(): void
    {
        $addon = $this->orderedAddon();
        $this->at('2026-11-26 00:10');
        $b = $this->desk->invoice('2026-11-26', [['addon' => $addon, 'from' => '2026-12-03', 'to' => '2027-01-02', 'taxed' => true]]);
        $this->create($b);

        self::assertSame([1, 1], LocalApi::callsOf('UpdateInvoice')[0]['values']['newitemtaxed']);
        self::assertSame(['20.00', '20.00'], LocalApi::callsOf('UpdateInvoice')[0]['values']['newitemamount']);
    }

    public function testALineWhosePeriodCannotBeReadCoversItsCycleFromItsDueDateAndIsListed(): void
    {
        $addon = $this->orderedAddon();
        $this->at('2026-11-26 00:10');
        $b = $this->desk->invoice('2026-11-26', [['addon' => $addon, 'from' => '2026-12-03', 'to' => '2027-01-02']]);
        $this->db->table('tblinvoiceitems')->where('invoiceid', $b)->update(['description' => 'Email archiving for example.test']);
        $this->create($b);

        self::assertSame([self::ADVANCE_DEC => 2000, self::TOPUP_NOV => 2000], $this->desk->storage($b));
        self::assertContains(InvoiceCharger::KIND_PERIOD_UNREAD, $this->differenceKinds());
    }

    public function testAFaultInTheHookIsCaughtAndWhmcsGoesOn(): void
    {
        $addon = $this->orderedAddon();
        $this->db->getSchemaBuilder()->drop('mod_relical_charges');
        $b = $this->renewal($addon);

        self::assertSame([], $this->desk->storage($b));
        self::assertContains(InvoiceCharger::KIND_LINE_FAILED, $this->differenceKinds());
    }

    // ---- terms, currencies and prices ----

    public function testASettingsChangeNotYetFrozenPricesTheSlotsThatStartAfterIt(): void
    {
        $addon = $this->orderedAddon();
        $this->desk->settings(['archive_block_price' => '12.00']);
        $rows = $this->db->table('mod_relical_terms')->count();

        $b = $this->renewal($addon);
        self::assertSame([self::ADVANCE_DEC => 2400, self::TOPUP_NOV => 2000], $this->desk->storage($b), 'slot 03/11 keeps the terms it began with');
        self::assertSame($rows + 1, $this->db->table('mod_relical_terms')->count());
        self::assertSame('invoice', $this->db->table('mod_relical_terms')->orderByDesc('id')->value('saved_by'));
    }

    public function testASlotKeepsItsCurrencyWhenTheClientsCurrencyChangesAndItsShortfallIsListed(): void
    {
        $addon = $this->orderedAddon();
        $b = $this->renewal($addon);
        $this->desk->setStatus($b, 'Paid');
        $this->desk->setNextDue($addon, '2027-01-03');
        $this->desk->read($addon, '2026-12-15 03:40', self::THREE);
        $other = WhmcsTables::insert($this->db, 'tblcurrencies', ['code' => 'XTE', 'rate' => '2.00000', 'default' => 0]);
        $this->db->table('tblclients')->where('id', InvoiceDesk::CLIENT)->update(['currency' => $other]);

        $this->at('2026-12-27 00:10');
        $c = $this->desk->invoice('2026-12-27', [['addon' => $addon, 'from' => '2027-01-03', 'to' => '2027-02-02']]);
        $this->create($c);

        self::assertSame(['Email archiving storage for example.test: 300 GB, 03/01/2027 - 02/02/2027' => 6000], $this->desk->storage($c), 'the new slot in the client\'s new currency');
        $listed = $this->differenceDetails(InvoiceCharger::KIND_OTHER_CURRENCY);
        self::assertCount(1, $listed);
        self::assertStringContainsString('XTS 10.00', $listed[0]);
        self::assertSame(
            InvoiceCharger::GROUP_NOT_COLLECTED,
            (int) $this->db->table('mod_relical_differences')->where('kind', InvoiceCharger::KIND_OTHER_CURRENCY)->value('group'),
        );
        self::assertSame(2, $this->ledger()->slotCharged($addon, '2026-12-03'), 'nothing written for the slot in its old currency');
    }

    public function testAClientWithoutACurrencyGetsNoStorageUntilItHasOne(): void
    {
        $addon = $this->orderedAddon();
        $currency = $this->db->table('tblclients')->where('id', InvoiceDesk::CLIENT)->value('currency');
        $this->db->table('tblclients')->where('id', InvoiceDesk::CLIENT)->update(['currency' => 999]);
        $b = $this->renewal($addon);

        self::assertSame([], $this->desk->storage($b));
        self::assertSame([], $this->rows($addon));
        self::assertSame(
            InvoiceCharger::GROUP_SETTINGS,
            (int) $this->db->table('mod_relical_differences')->where('kind', InvoiceCharger::KIND_NO_CURRENCY)->value('group'),
        );

        $this->db->table('tblclients')->where('id', InvoiceDesk::CLIENT)->update(['currency' => $currency]);
        $this->at('2026-12-27 00:10');
        $c = $this->desk->invoice('2026-12-27', [['addon' => $addon, 'from' => '2027-01-03', 'to' => '2027-02-02']]);
        $this->create($c);
        self::assertSame([
            'Email archiving storage for example.test: 200 GB, 03/01/2027 - 02/02/2027' => 2000,
            self::TOPUP_NOV => 2000,
            'Email archiving storage for example.test: additional 200 GB used, 03/12/2026 - 02/01/2027' => 2000,
        ], $this->desk->storage($c), 'nothing lost meanwhile');
    }

    public function testASlotWithoutABlockPriceIsListedAndTheOthersAreCharged(): void
    {
        $addon = $this->orderedAddon();
        $this->desk->settings(['archive_block_price' => '']);
        $b = $this->renewal($addon);

        self::assertSame([self::TOPUP_NOV => 2000], $this->desk->storage($b), 'slot 03/11 began priced');
        $listed = $this->differenceDetails(InvoiceCharger::KIND_UNPRICED);
        self::assertCount(1, $listed);
        self::assertStringContainsString('2026-12-03', $listed[0]);
        self::assertSame(0, (int) $this->ledger()->slotCharged($addon, '2026-12-03'));
    }

    // ---- re-bills that cover more than one void charge ----

    /**
     * Example 11 with A unpaid: A's advance of slot 03/12 and B's top-up
     * are both cancelled, so C's top-up of 03/12 to 3 blocks charges both
     * again. Each one reopened makes that part of C's line a second charge,
     * which shares its line with the other's blocks and is listed.
     */
    public function testATopUpThatChargesTwoVoidChargesAgainIsListedForEachOneReopened(): void
    {
        $addon = $this->desk->addon('example.test', '2026-12-03', '2026-12-03');
        $this->desk->bind($addon, 'example.test');
        $this->desk->read($addon, '2026-11-20 03:40', self::TWO);
        $a = $this->renewal($addon);
        $this->desk->setNextDue($addon, '2027-01-03');
        $this->desk->read($addon, '2026-12-15 03:40', self::THREE);
        $this->at('2026-12-20 10:00');
        $b = $this->desk->invoice('2026-12-20', [['addon' => $addon, 'from' => '2026-12-03', 'to' => '2027-01-02']]);
        $this->create($b);
        self::assertSame([self::TOPUP_DEC => 1000], $this->desk->storage($b));

        $this->cancel($b);
        $this->cancel($a);
        $c = $this->exampleElevenC($addon);
        self::assertSame([
            'Email archiving storage for example.test: 300 GB, 03/01/2027 - 02/02/2027' => 3000,
            'Email archiving storage for example.test: additional 300 GB used, 03/12/2026 - 02/01/2027' => 3000,
        ], $this->desk->storage($c));
        self::assertCount(2, $this->differenceDetails(InvoiceCharger::KIND_REBILLED), 'both void charges are listed as charged again');

        $this->reopen($b);
        $twice = $this->differenceDetails(ItemTracker::KIND_CHARGED_TWICE);
        self::assertCount(1, $twice);
        self::assertStringContainsString('invoice #' . $b, $twice[0]);
        self::assertStringContainsString('invoice #' . $c, $twice[0]);
        self::assertStringContainsString('10.00', $twice[0]);

        $this->reopen($a);
        $twice = $this->differenceDetails(ItemTracker::KIND_CHARGED_TWICE);
        self::assertCount(2, $twice);
        self::assertStringContainsString('invoice #' . $a, $twice[1]);
        self::assertStringContainsString('20.00', $twice[1]);
    }

    // ---- lines whose outcome the hook could not see ----

    public function testLinesConfirmedByTheResolverOnAnInvoicePaidMeanwhileAreMovedToBillableItems(): void
    {
        $addon = $this->orderedAddon();
        $this->desk->failGetInvoiceAfterUpdate = true;
        $this->desk->beforeUpdate = function (array $values): void {
            if (isset($values['newitemdescription'])) {
                $this->desk->setStatus((int) $values['invoiceid'], 'Paid');
            }
        };
        $b = $this->renewal($addon);
        $this->desk->failGetInvoiceAfterUpdate = false;
        $this->desk->beforeUpdate = null;
        self::assertSame([self::ADVANCE_DEC => 2000, self::TOPUP_NOV => 2000], $this->desk->storage($b));
        $failed = $this->differenceDetails(InvoiceCharger::KIND_LINE_FAILED);
        self::assertCount(1, $failed);
        self::assertStringNotContainsString('could not be added', $failed[0], 'the lines may well stand');

        $this->later('+31 minutes');
        $this->cron();

        self::assertSame([], $this->desk->storage($b));
        self::assertSame([[self::ADVANCE_DEC, 2000], [self::TOPUP_NOV, 2000]], array_map(
            static fn (array $b): array => [$b['description'], $b['cents']],
            $this->desk->billables(),
        ));
        $rows = $this->rows($addon);
        self::assertCount(4, $rows);
        self::assertSame([ChargeLedger::VOID_PAID_BEFORE_LINES, ChargeLedger::VOID_PAID_BEFORE_LINES], [$rows[0]->voidReason, $rows[1]->voidReason]);
        self::assertSame(array_column($this->desk->billables(), 'id'), [$rows[2]->billableId, $rows[3]->billableId]);
        self::assertSame(2, $this->ledger()->slotCharged($addon, '2026-12-03'));
    }

    public function testLinesConfirmedByTheResolverThatWhmcsKeepsOnAPaidInvoiceAreListed(): void
    {
        $addon = $this->orderedAddon();
        $this->desk->refuseDeleteOnPaid = true;
        $this->desk->failGetInvoiceAfterUpdate = true;
        $this->desk->beforeUpdate = function (array $values): void {
            if (isset($values['newitemdescription'])) {
                $this->desk->setStatus((int) $values['invoiceid'], 'Paid');
            }
        };
        $b = $this->renewal($addon);
        $this->desk->failGetInvoiceAfterUpdate = false;
        $this->desk->beforeUpdate = null;

        $this->later('+31 minutes');
        $this->cron();

        self::assertSame([self::ADVANCE_DEC => 2000, self::TOPUP_NOV => 2000], $this->desk->storage($b));
        self::assertSame([], $this->desk->billables(), 'never billed twice');
        $listed = $this->differenceDetails(InvoiceCharger::KIND_LINES_ON_PAID);
        self::assertCount(2, $listed);
        self::assertStringContainsString('20.00', $listed[0]);
        foreach ($this->rows($addon) as $row) {
            self::assertSame(Charge::STATE_CONFIRMED, $row->state);
        }
    }

    public function testANewLineWhmcsStoredUnderOtherTextIsListedAndItsChargeKept(): void
    {
        $addon = $this->orderedAddon();
        $this->desk->storedDescription = static fn (string $text): string => 'Storage: ' . $text;
        $b = $this->renewal($addon);
        $this->desk->storedDescription = null;

        self::assertSame(['Storage: ' . self::ADVANCE_DEC => 2000, 'Storage: ' . self::TOPUP_NOV => 2000], $this->desk->storage($b));
        $unmatched = $this->differenceDetails(InvoiceCharger::KIND_LINE_UNMATCHED);
        self::assertCount(2, $unmatched);
        $items = array_column(array_filter($this->desk->lines($b), static fn (array $l): bool => $l['type'] === ''), 'id');
        self::assertStringContainsString('#' . $items[0], $unmatched[0]);
        self::assertStringContainsString('20.00', $unmatched[0]);

        $this->later('+31 minutes');
        $this->cron();
        self::assertSame([Charge::STATE_ADDING, Charge::STATE_ADDING], array_map(static fn ($r): string => $r->state, $this->rows($addon)), 'never released while its line may stand');
        self::assertNotContains(ItemTracker::KIND_RELEASED, $this->differenceKinds());

        $this->at('2026-12-27 00:10');
        $c = $this->desk->invoice('2026-12-27', [['addon' => $addon, 'from' => '2027-01-03', 'to' => '2027-02-02']]);
        $this->create($c);
        self::assertSame(['Email archiving storage for example.test: 200 GB, 03/01/2027 - 02/02/2027' => 2000], $this->desk->storage($c), 'nothing charged twice');
    }

    public function testALineWhoseChargeWasReleasedAndThatWhmcsKeepsIsListedAsALineWithoutACharge(): void
    {
        $addon = $this->orderedAddon();
        $this->desk->refuseDelete = true;
        $this->desk->beforeUpdate = function (array $values): void {
            if (isset($values['newitemdescription'])) {
                $this->later('+40 minutes');
                $this->cron();
            }
        };
        $b = $this->renewal($addon);
        $this->desk->beforeUpdate = null;

        self::assertSame([self::ADVANCE_DEC => 2000, self::TOPUP_NOV => 2000], $this->desk->storage($b));
        $listed = $this->differenceDetails(InvoiceCharger::KIND_LINE_WITHOUT_CHARGE);
        self::assertCount(2, $listed, 'each line, the second not stopped by the first');
        $items = array_column(array_filter($this->desk->lines($b), static fn (array $l): bool => $l['type'] === ''), 'id');
        self::assertStringContainsString('#' . $items[1], $listed[1]);
        self::assertStringContainsString('20.00', $listed[1]);
        self::assertSame(
            ItemTracker::GROUP_CLIENT_WRONGED,
            (int) $this->db->table('mod_relical_differences')->where('kind', InvoiceCharger::KIND_LINE_WITHOUT_CHARGE)->value('group'),
        );
        self::assertNotContains(InvoiceCharger::KIND_LINE_FAILED, $this->differenceKinds());
    }

    // ---- the second review: races on the billable path ----

    /**
     * Renewal B is Paid before the hook; the hook stalls inside its first
     * AddBillableItem for 40 minutes, and the resolver, finding no billable
     * item, releases both groups. The first billable item then stands with
     * no live charge (WHMCS has no call that deletes it): it is listed for
     * the administrator. The second group is never raised.
     */
    public function testABillableItemRaisedAfterTheResolverReleasedItsRowsIsListedAndTheRestAreNotRaised(): void
    {
        $addon = $this->orderedAddon();
        $stalled = false;
        $this->desk->beforeBillable = function () use (&$stalled): void {
            if (!$stalled) {
                $stalled = true;
                $this->later('+40 minutes');
                $this->cron();
            }
        };
        $this->renewal($addon, 'Paid');
        $this->desk->beforeBillable = null;

        $billables = $this->desk->billables();
        self::assertSame([[self::ADVANCE_DEC, 2000]], array_map(
            static fn (array $b): array => [$b['description'], $b['cents']],
            $billables,
        ), 'a group the resolver released is not raised');
        foreach ($this->rows($addon) as $row) {
            self::assertSame(Charge::STATE_VOID, $row->state);
            self::assertSame(ChargeLedger::VOID_NOT_ADDED, $row->voidReason);
        }
        $listed = $this->differenceDetails(ItemTracker::KIND_BILLABLE_WITHOUT_CHARGE);
        self::assertCount(1, $listed);
        self::assertStringContainsString('Billable item #' . $billables[0]['id'], $listed[0]);
        self::assertStringContainsString('20.00', $listed[0]);
        self::assertSame(
            ItemTracker::GROUP_CLIENT_WRONGED,
            (int) $this->db->table('mod_relical_differences')->where('kind', ItemTracker::KIND_BILLABLE_WITHOUT_CHARGE)->value('group'),
        );
    }

    /** A hook still raising a billable item is left alone by the resolver. */
    public function testTheResolverLeavesABillableGroupTheHookIsRaisingToTheHook(): void
    {
        $addon = $this->orderedAddon();
        $stalled = false;
        $this->desk->beforeBillable = function () use (&$stalled): void {
            if (!$stalled) {
                $stalled = true;
                $this->later('+10 minutes');
                $this->cron();
            }
        };
        $this->renewal($addon, 'Paid');
        $this->desk->beforeBillable = null;

        self::assertCount(2, $this->desk->billables());
        foreach ($this->rows($addon) as $row) {
            self::assertSame(Charge::STATE_CONFIRMED, $row->state);
        }
        self::assertSame([], $this->differenceDetails(ItemTracker::KIND_BILLABLE_WITHOUT_CHARGE));
    }

    /**
     * The hook (after the resolver confirmed its lines) and the resolver
     * both move the same confirmed lines of a Paid invoice: the first wins,
     * the second raises nothing.
     */
    public function testTheSameLinesMovedTwiceToBillableItemsAreRaisedOnce(): void
    {
        $addon = $this->orderedAddon();
        $b = $this->renewal($addon);
        $this->desk->setStatus($b, 'Paid');
        $byGroup = [];
        foreach ($this->rows($addon) as $row) {
            $byGroup[$row->lineGroup][] = $row;
        }
        $confirmed = [];
        foreach ($byGroup as $group => $rows) {
            $confirmed[] = [
                'group' => (string) $group,
                'description' => $rows[0]->lineDescription,
                'amountCents' => array_sum(array_map(static fn ($r): int => $r->amountCents, $rows)),
                'ids' => array_map(static fn ($r): int => $r->id, $rows),
                'item' => (int) $rows[0]->invoiceItemId,
            ];
        }

        $tracker = InvoiceCharger::trackerFromWhmcs();
        self::assertSame(2, $tracker->movePaid($b, $addon, InvoiceDesk::CLIENT, $confirmed));
        self::assertSame(0, $tracker->movePaid($b, $addon, InvoiceDesk::CLIENT, $confirmed));

        self::assertSame([[self::ADVANCE_DEC, 2000], [self::TOPUP_NOV, 2000]], array_map(
            static fn (array $b): array => [$b['description'], $b['cents']],
            $this->desk->billables(),
        ));
        self::assertCount(4, $this->rows($addon));
        self::assertSame(2, $this->ledger()->slotCharged($addon, '2026-12-03'));
        self::assertSame(2, $this->ledger()->slotCharged($addon, '2026-11-03'));
    }

    // ---- the second review: stray lines ----

    public function testALineTheInvoiceCarriedBeforeTheHookDoesNotHoldBackItsRowsLeftAdding(): void
    {
        $addon = $this->orderedAddon();
        $this->at('2026-11-26 00:10');
        $b = $this->desk->invoice('2026-11-26', [['addon' => $addon, 'from' => '2026-12-03', 'to' => '2027-01-02']]);
        $this->desk->manualLine($b, 'Setup fee', 2000);
        $this->desk->beforeUpdate = static function (): void {
            throw new \RuntimeException('the PHP process stopped');
        };
        $this->create($b);
        $this->desk->beforeUpdate = null;

        $this->later('+31 minutes');
        $this->cron();
        foreach ($this->rows($addon) as $row) {
            self::assertSame(Charge::STATE_VOID, $row->state);
            self::assertSame(ChargeLedger::VOID_NOT_ADDED, $row->voidReason);
        }
        self::assertNotContains(ItemTracker::KIND_LINE_UNMATCHED, $this->differenceKinds());
        $this->assertNextInvoiceChargesTheReleasedStorage($addon);
    }

    public function testALineNoChargeHoldsHoldsBackOneGroupOnly(): void
    {
        $addon = $this->orderedAddon();
        $this->desk->beforeUpdate = static function (): void {
            throw new \RuntimeException('the PHP process stopped');
        };
        $b = $this->renewal($addon);
        $this->desk->beforeUpdate = null;
        $manual = $this->desk->manualLine($b, 'Setup fee', 2000);

        $this->later('+31 minutes');
        $this->cron();
        $this->later('+1 day');
        $this->cron();
        self::assertSame([Charge::STATE_ADDING, Charge::STATE_VOID], array_map(static fn ($r): string => $r->state, $this->rows($addon)));
        $unmatched = $this->differenceDetails(ItemTracker::KIND_LINE_UNMATCHED);
        self::assertCount(2, $unmatched, 'the same group, listed on each run');
        foreach ($unmatched as $detail) {
            self::assertStringContainsString('#' . $manual, $detail);
            self::assertStringContainsString(self::ADVANCE_DEC, $detail);
        }
        self::assertCount(1, $this->differenceDetails(ItemTracker::KIND_RELEASED));
    }

    /**
     * Rows a hook left before it sent their line (it stopped between the
     * ledger and UpdateInvoice): no line of theirs can be on the invoice,
     * so a line no charge holds does not hold them back.
     */
    public function testRowsLeftAddingBeforeTheirLineWasSentAreReleasedWhateverTheInvoiceCarries(): void
    {
        $addon = $this->orderedAddon();
        $this->desk->beforeUpdate = static function (): void {
            throw new \RuntimeException('the PHP process stopped');
        };
        $b = $this->renewal($addon);
        $this->desk->beforeUpdate = null;
        $this->db->table('mod_relical_charges')->where('addon_id', $addon)->update(['sent_at' => null]);
        $this->desk->manualLine($b, 'Setup fee', 2000);

        $this->later('+31 minutes');
        $this->cron();
        foreach ($this->rows($addon) as $row) {
            self::assertSame(Charge::STATE_VOID, $row->state);
        }
        self::assertNotContains(ItemTracker::KIND_LINE_UNMATCHED, $this->differenceKinds());
        $this->assertNextInvoiceChargesTheReleasedStorage($addon);
    }

    // ---- the second review: rules no test held ----

    /**
     * Example 11, B reopened while C is open: C's re-bill is withdrawn. A
     * later top-up of the same slot for growth bills no void charge again
     * (a withdrawn re-bill is never billed again) and is not listed as a
     * re-bill.
     */
    public function testAGrowthTopUpAfterAWithdrawnRebillChargesNothingAgain(): void
    {
        [$addon, $b] = $this->exampleElevenUpToB();
        $this->cancel($b);
        $c = $this->exampleElevenC($addon);
        $this->reopen($b);
        self::assertSame(['Email archiving storage for example.test: 300 GB, 03/01/2027 - 02/02/2027' => 3000], $this->desk->storage($c));
        self::assertCount(1, $this->differenceDetails(InvoiceCharger::KIND_REBILLED));

        $this->desk->setStatus($c, 'Paid');
        $this->desk->setNextDue($addon, '2027-02-03');
        $this->desk->read($addon, '2026-12-30 03:40', 350 * InvoiceDesk::GB);
        $this->at('2027-01-27 00:10');
        $d = $this->desk->invoice('2027-01-27', [['addon' => $addon, 'from' => '2027-02-03', 'to' => '2027-03-02']]);
        $this->create($d);

        self::assertSame([
            'Email archiving storage for example.test: 400 GB, 03/02/2027 - 02/03/2027' => 4000,
            self::TOPUP_DEC => 1000,
            'Email archiving storage for example.test: additional 100 GB used, 03/01/2027 - 02/02/2027' => 1000,
        ], $this->desk->storage($d));
        self::assertCount(1, $this->differenceDetails(InvoiceCharger::KIND_REBILLED), 'the growth bills nothing again');
        $topUp = array_values(array_filter($this->rows($addon), static fn ($r): bool => $r->lineDescription === self::TOPUP_DEC && $r->isLive() && $r->invoiceId === $d));
        self::assertCount(1, $topUp);
        self::assertSame([], $this->ledger()->covers($topUp[0]->id));
        self::assertSame(4, $this->ledger()->slotCharged($addon, '2026-12-03'));
    }

    /**
     * Example 11 with C paid while its lines are added: C's re-bill of B's
     * top-up becomes a billable copy, which covers B's charge as C's line
     * did; B reopened, the copy is seen as charging B's blocks twice.
     */
    public function testABillableCopyOfARebillIsSeenAsChargedTwiceWhenItsOriginalIsReopened(): void
    {
        [$addon, $b] = $this->exampleElevenUpToB();
        $this->cancel($b);
        $this->desk->beforeUpdate = function (array $values): void {
            if (isset($values['newitemdescription'])) {
                $this->desk->setStatus((int) $values['invoiceid'], 'Paid');
            }
        };
        $c = $this->exampleElevenC($addon);
        $this->desk->beforeUpdate = null;
        self::assertSame([], $this->desk->storage($c));
        $billables = $this->desk->billables();
        self::assertSame(['Email archiving storage for example.test: 300 GB, 03/01/2027 - 02/02/2027', self::TOPUP_DEC], array_column($billables, 'description'));

        $bTopUp = array_values(array_filter($this->rows($addon), static fn ($r): bool => $r->invoiceId === $b))[0];
        $copy = array_values(array_filter($this->rows($addon), static fn ($r): bool => $r->billableId === $billables[1]['id']))[0];
        self::assertSame([$bTopUp->id => 1], $this->ledger()->covers($copy->id), 'the copy covers what its original covered');

        $this->reopen($b);
        $twice = $this->differenceDetails(ItemTracker::KIND_CHARGED_TWICE);
        self::assertCount(1, $twice);
        self::assertStringContainsString('billable item #' . $billables[1]['id'], $twice[0]);
        self::assertStringContainsString('invoice #' . $b, $twice[0]);
        self::assertStringContainsString('10.00', $twice[0]);
    }

    /**
     * The resolver finds and confirms the lines between the hook's
     * UpdateInvoice and its confirm: the hook keeps them, and each charge
     * is confirmed once, with its line.
     */
    public function testLinesTheResolverConfirmedBeforeTheSlowHookAreKept(): void
    {
        $addon = $this->orderedAddon();
        $this->desk->afterUpdate = function (array $values): void {
            if (isset($values['newitemdescription'])) {
                $this->later('+40 minutes');
                $this->cron();
            }
        };
        $b = $this->renewal($addon);
        $this->desk->afterUpdate = null;

        self::assertSame([self::ADVANCE_DEC => 2000, self::TOPUP_NOV => 2000], $this->desk->storage($b));
        self::assertCount(1, LocalApi::callsOf('UpdateInvoice'), 'nothing removed');
        $items = array_column(array_filter($this->desk->lines($b), static fn (array $l): bool => $l['type'] === ''), 'id');
        $rows = $this->rows($addon);
        self::assertCount(2, $rows);
        foreach ($rows as $i => $row) {
            self::assertSame(Charge::STATE_CONFIRMED, $row->state);
            self::assertSame($items[$i], $row->invoiceItemId);
        }
        self::assertNotContains(ItemTracker::KIND_RELEASED, $this->differenceKinds());
        self::assertSame(2, $this->ledger()->slotCharged($addon, '2026-12-03'));
    }

    /**
     * The hook stops before it confirms its lines and the invoice is then
     * cancelled: the resolver confirms the lines and, in the same run,
     * voids them with their invoice, so the next invoice charges them.
     */
    public function testLinesTheResolverConfirmsOnAnInvoiceCancelledMeanwhileAreVoidedInTheSameRun(): void
    {
        $addon = $this->orderedAddon();
        $this->desk->failGetInvoiceAfterUpdate = true;
        $b = $this->renewal($addon);
        $this->desk->failGetInvoiceAfterUpdate = false;
        $this->cancel($b);
        self::assertSame([Charge::STATE_ADDING, Charge::STATE_ADDING], array_map(static fn ($r): string => $r->state, $this->rows($addon)));

        $this->later('+31 minutes');
        $this->cron();
        foreach ($this->rows($addon) as $row) {
            self::assertSame(Charge::STATE_VOID, $row->state);
            self::assertSame(ChargeLedger::VOID_INVOICE_CANCELLED, $row->voidReason);
            self::assertNotNull($row->invoiceItemId);
        }
        self::assertSame(0, $this->ledger()->slotCharged($addon, '2026-12-03'));
    }

    public function testTheHooksAreRegistered(): void
    {
        foreach (['InvoiceCreation', 'InvoiceCancelled', 'InvoiceRefunded', 'InvoiceSplit', 'InvoiceUnpaid', 'AfterCronJob'] as $hook) {
            self::assertCount(1, HookRegistry::for($hook), $hook);
        }
    }

    // ---- example 11's invoices ----

    /**
     * Slot 03/12-02/01 advanced at 2 blocks on invoice A (paid); the archive
     * passes 200 GB on 15 December; invoice B of 20 December carries the
     * addon's line for the same period again, and with it the top-up of
     * slot 03/12 to 3 blocks.
     *
     * @return array{int, int}
     */
    private function exampleElevenUpToB(): array
    {
        $addon = $this->desk->addon('example.test', '2026-12-03', '2026-12-03');
        $this->desk->bind($addon, 'example.test');
        $this->desk->read($addon, '2026-11-20 03:40', self::TWO);
        $a = $this->renewal($addon);
        self::assertSame([self::ADVANCE_DEC => 2000], $this->desk->storage($a));
        $this->desk->setStatus($a, 'Paid');
        $this->desk->setNextDue($addon, '2027-01-03');

        $this->desk->read($addon, '2026-12-15 03:40', self::THREE);
        $this->at('2026-12-20 10:00');
        $b = $this->desk->invoice('2026-12-20', [['addon' => $addon, 'from' => '2026-12-03', 'to' => '2027-01-02']]);
        $this->create($b);
        self::assertSame([self::TOPUP_DEC => 1000], $this->desk->storage($b));
        self::assertSame(3, $this->ledger()->slotCharged($addon, '2026-12-03'));

        return [$addon, $b];
    }

    /** The invoice of 27 December carries again every block released from B. */
    private function assertNextInvoiceChargesTheReleasedStorage(int $addon): void
    {
        $this->at('2026-12-27 00:10');
        $c = $this->desk->invoice('2026-12-27', [['addon' => $addon, 'from' => '2027-01-03', 'to' => '2027-02-02']]);
        $this->create($c);
        self::assertSame([
            'Email archiving storage for example.test: 200 GB, 03/01/2027 - 02/02/2027' => 2000,
            self::TOPUP_NOV => 2000,
            'Email archiving storage for example.test: additional 200 GB used, 03/12/2026 - 02/01/2027' => 2000,
        ], $this->desk->storage($c));
    }

    private function exampleElevenC(int $addon): int
    {
        $this->at('2026-12-27 00:10');
        $c = $this->desk->invoice('2026-12-27', [['addon' => $addon, 'from' => '2027-01-03', 'to' => '2027-02-02']]);
        $this->create($c);

        return $c;
    }
}
