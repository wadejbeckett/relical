<?php

declare(strict_types=1);

namespace Relical\Whmcs\Tests\Module;

use Relical\Whmcs\Tests\Stubs\HookRegistry;
use Relical\Whmcs\Tests\Stubs\LocalApi;
use Relical\Whmcs\Tests\Support\InvoiceDesk;
use Relical\Whmcs\Tests\Support\WhmcsTables;
use WHMCS\Module\Server\Relical\Billing\Charge;
use WHMCS\Module\Server\Relical\Billing\ChargeLedger;
use WHMCS\Module\Server\Relical\Billing\ChargeRow;
use WHMCS\Module\Server\Relical\Billing\ItemTracker;
use WHMCS\Module\Server\Relical\Billing\PlannedCharge;

/**
 * Plan W14, D3.4: a storage charge is judged by the invoice item it was
 * added as, wherever WHMCS has moved that item, never by the invoice it
 * was first added to; a void charge is charged again, and one that comes
 * back to live is never asked for twice.
 *
 * Each case starts from the renewal of 26 November (invoice B): an
 * advance of slot 03/12 and a top-up of slot 03/11, 2 blocks each.
 */
final class ItemTrackerTest extends StorageTestCase
{
    private int $addon;

    private int $b;

    protected function setUp(): void
    {
        parent::setUp();
        $this->addon = $this->orderedAddon();
        $this->b = $this->renewal($this->addon);
        self::assertSame([self::ADVANCE_DEC => 2000, self::TOPUP_NOV => 2000], $this->desk->storage($this->b));
    }

    /** The invoice of 27 December for 03/01-02/02, created; its storage lines. */
    private function next(): int
    {
        $this->at('2026-12-27 00:10');
        $c = $this->desk->invoice('2026-12-27', [['addon' => $this->addon, 'from' => '2027-01-03', 'to' => '2027-02-02']]);
        $this->create($c);

        return $c;
    }

    private const ADVANCE_JAN = 'Email archiving storage for example.test: 200 GB, 03/01/2027 - 02/02/2027';
    private const TOPUP_DEC = 'Email archiving storage for example.test: additional 200 GB used, 03/12/2026 - 02/01/2027';

    /** @return list<int> the storage item ids of an invoice */
    private function storageItems(int $invoice): array
    {
        return array_values(array_column(array_filter($this->desk->lines($invoice), static fn (array $l): bool => $l['type'] === ''), 'id'));
    }

    /** @return list<string> */
    private function states(): array
    {
        return array_map(static fn (ChargeRow $r): string => $r->state, $this->rows($this->addon));
    }

    public function testACancelledInvoiceIsVoidedAndTheNextInvoiceCarriesTheSameStorage(): void
    {
        $this->cancel($this->b);
        self::assertSame([Charge::STATE_VOID, Charge::STATE_VOID], $this->states());
        self::assertSame(ChargeLedger::VOID_INVOICE_CANCELLED, $this->rows($this->addon)[0]->voidReason);
        self::assertSame(0, $this->ledger()->slotCharged($this->addon, '2026-12-03'));

        $c = $this->next();
        self::assertSame([
            self::ADVANCE_JAN => 2000,
            self::TOPUP_NOV => 2000,
            self::TOPUP_DEC => 2000,
        ], $this->desk->storage($c));
    }

    public function testASplitThatMovesTheStorageLineKeepsItsChargeUntilTheNewInvoiceIsCancelled(): void
    {
        $this->at('2026-11-28 10:00');
        $n = $this->desk->invoice('2026-11-28', []);
        $this->desk->moveLines([$this->storageItems($this->b)[1]], $n);
        HookRegistry::fire('InvoiceSplit', ['originalinvoiceid' => $this->b, 'newinvoiceid' => $n]);
        self::assertSame([Charge::STATE_CONFIRMED, Charge::STATE_CONFIRMED], $this->states());

        $this->cancel($n);
        $rows = $this->rows($this->addon);
        self::assertSame(Charge::STATE_CONFIRMED, $rows[0]->state, 'the advance stayed on B');
        self::assertSame(Charge::STATE_VOID, $rows[1]->state, 'judged by its item, now on the cancelled invoice');
        self::assertSame($this->b, $rows[1]->invoiceId, 'first added to B, which is not cancelled');

        $c = $this->next();
        self::assertSame([self::ADVANCE_JAN => 2000, self::TOPUP_NOV => 2000], $this->desk->storage($c));
    }

    public function testASplitThatReplacesTheItemIsFollowedToItsNewLine(): void
    {
        $this->at('2026-11-28 10:00');
        $n = $this->desk->invoice('2026-11-28', []);
        $old = $this->storageItems($this->b)[1];
        $new = $this->desk->replaceLine($old, $n);
        HookRegistry::fire('InvoiceSplit', ['originalinvoiceid' => $this->b, 'newinvoiceid' => $n]);

        $rows = $this->rows($this->addon);
        self::assertSame(Charge::STATE_CONFIRMED, $rows[1]->state);
        self::assertSame($new, $rows[1]->invoiceItemId);

        $this->cancel($n);
        self::assertSame(Charge::STATE_VOID, $this->rows($this->addon)[1]->state);
    }

    public function testAStorageLineDeletedByHandIsChargedAgain(): void
    {
        $this->desk->deleteLine($this->storageItems($this->b)[0]);

        $c = $this->next();
        $rows = $this->rows($this->addon);
        self::assertSame(ChargeLedger::VOID_ITEM_GONE, $rows[0]->voidReason);
        self::assertSame(Charge::STATE_CONFIRMED, $rows[1]->state);
        self::assertSame([self::ADVANCE_JAN => 2000, self::TOPUP_DEC => 2000], $this->desk->storage($c));
    }

    public function testAReversedInvoiceWhosePeriodWasInvoicedAgainIsChargedOnTheNewInvoice(): void
    {
        $this->desk->setStatus($this->b, 'Paid');
        $this->desk->setNextDue($this->addon, '2027-01-03');
        $this->at('2026-12-05 10:00');
        $this->desk->setStatus($this->b, 'Refunded');
        HookRegistry::fire('InvoiceRefunded', ['invoiceid' => $this->b]);
        self::assertSame([Charge::STATE_CONFIRMED, Charge::STATE_CONFIRMED], $this->states(), 'not invoiced again yet');

        // Change Due Dates put the due date back; WHMCS invoices the period again.
        $this->desk->setNextDue($this->addon, '2026-12-03');
        $this->at('2026-12-06 00:10');
        $again = $this->desk->invoice('2026-12-06', [['addon' => $this->addon, 'from' => '2026-12-03', 'to' => '2027-01-02']]);
        $this->create($again);

        $rows = $this->rows($this->addon);
        self::assertSame(ChargeLedger::VOID_REINVOICED, $rows[0]->voidReason);
        self::assertSame(ChargeLedger::VOID_REINVOICED, $rows[1]->voidReason);
        self::assertSame([self::ADVANCE_DEC => 2000, self::TOPUP_NOV => 2000], $this->desk->storage($again), 'an advance again, not only a top-up');
        self::assertSame(12500, $this->desk->total($again));
    }

    public function testARefundedInvoiceWhosePeriodIsNotInvoicedAgainKeepsItsCharges(): void
    {
        $this->desk->setStatus($this->b, 'Refunded');
        HookRegistry::fire('InvoiceRefunded', ['invoiceid' => $this->b]);
        $this->desk->setNextDue($this->addon, '2027-01-03');

        $c = $this->next();
        self::assertSame([Charge::STATE_CONFIRMED, Charge::STATE_CONFIRMED], array_slice($this->states(), 0, 2));
        self::assertSame([self::ADVANCE_JAN => 2000], $this->desk->storage($c));
    }

    public function testAnInvoiceReopenedWithoutAReBillComesBackWithoutTouchingOtherInvoices(): void
    {
        $this->cancel($this->b);
        LocalApi::reset();
        $this->reopen($this->b);

        self::assertSame([Charge::STATE_CONFIRMED, Charge::STATE_CONFIRMED], $this->states());
        self::assertSame(2, $this->ledger()->slotCharged($this->addon, '2026-12-03'));
        self::assertSame([], LocalApi::calls());
    }

    public function testAReBillSharingItsLineWithOtherStorageIsListedNotRemoved(): void
    {
        // B is cancelled before its advance slot starts, so the next
        // invoice's advance line carries slot 03/12 again beside 03/01.
        $this->cancel($this->b);
        $this->at('2026-11-30 00:10');
        $two = $this->desk->invoice('2026-11-30', [['addon' => $this->addon, 'from' => '2026-12-03', 'to' => '2027-02-02']]);
        $this->create($two);
        self::assertSame([
            'Email archiving storage for example.test: 200 GB, 03/12/2026 - 02/02/2027' => 4000,
            self::TOPUP_NOV => 2000,
        ], $this->desk->storage($two));

        $this->reopen($this->b);
        self::assertSame([
            'Email archiving storage for example.test: 200 GB, 03/12/2026 - 02/02/2027' => 4000,
        ], $this->desk->storage($two), 'the top-up re-bill alone comes off');
        self::assertCount(1, $this->differenceDetails('storage-charged-twice'), 'the shared advance line is listed');
    }

    public function testAReopenedReBillWhoseOriginalIsLiveAgainComesOffItsInvoice(): void
    {
        $this->cancel($this->b);
        $c = $this->next();
        self::assertSame([self::ADVANCE_JAN => 2000, self::TOPUP_NOV => 2000, self::TOPUP_DEC => 2000], $this->desk->storage($c));
        $this->cancel($c);
        $this->reopen($this->b);
        $this->reopen($c);

        self::assertSame([self::ADVANCE_DEC => 2000, self::TOPUP_NOV => 2000], $this->desk->storage($this->b));
        self::assertSame([self::ADVANCE_JAN => 2000], $this->desk->storage($c), 'the re-bills come off C, which is Unpaid');
        self::assertSame(2, $this->ledger()->slotCharged($this->addon, '2026-11-03'));
        self::assertSame(2, $this->ledger()->slotCharged($this->addon, '2026-12-03'));
        self::assertSame(2, $this->ledger()->slotCharged($this->addon, '2027-01-03'));
        self::assertNotContains(ItemTracker::KIND_CHARGED_TWICE, $this->differenceKinds());
    }

    public function testAReopenedReBillThatWhmcsKeepsOnItsInvoiceIsListed(): void
    {
        $this->cancel($this->b);
        $c = $this->next();
        $this->cancel($c);
        $this->reopen($this->b);
        $this->desk->refuseDelete = true;
        $this->reopen($c);

        self::assertSame([self::ADVANCE_JAN => 2000, self::TOPUP_NOV => 2000, self::TOPUP_DEC => 2000], $this->desk->storage($c));
        $twice = $this->differenceDetails(ItemTracker::KIND_CHARGED_TWICE);
        self::assertCount(2, $twice, 'one per re-bill line');
        foreach ($twice as $detail) {
            self::assertStringContainsString('invoice #' . $c, $detail);
            self::assertStringContainsString('20.00', $detail);
        }
    }

    public function testASlotCarryingMoreThanItWasChargedForAfterAReopenIsListed(): void
    {
        // The ledger's re-bill links are gone (written by hand, or lost):
        // the slot's own count still shows the storage charged twice.
        $this->cancel($this->b);
        $c = $this->next();
        $this->db->table('mod_relical_rebills')->delete();
        $this->db->table('mod_relical_charges')->update(['rebill_of' => null]);
        $this->reopen($this->b);

        self::assertSame(4, $this->ledger()->slotCharged($this->addon, '2026-12-03'));
        $twice = $this->differenceDetails(ItemTracker::KIND_CHARGED_TWICE);
        self::assertCount(2, $twice, 'slots 03/11 and 03/12');
        foreach ($twice as $detail) {
            self::assertStringContainsString('invoice #' . $this->b, $detail);
            self::assertStringContainsString('20.00', $detail);
        }
        self::assertSame([self::ADVANCE_JAN => 2000, self::TOPUP_NOV => 2000, self::TOPUP_DEC => 2000], $this->desk->storage($c));
    }

    public function testAnItemMarkedCancelledIsChargedAgainAndStaysVoidWhenItsInvoiceIsReopened(): void
    {
        $this->db->table('tblinvoiceitems')->where('id', $this->storageItems($this->b)[0])->update(['is_cancelled' => 1]);
        $c = $this->next();
        self::assertSame(ChargeLedger::VOID_ITEM_CANCELLED, $this->rows($this->addon)[0]->voidReason);
        self::assertSame([self::ADVANCE_JAN => 2000, self::TOPUP_DEC => 2000], $this->desk->storage($c));

        $this->cancel($this->b);
        $this->reopen($this->b);
        $rows = $this->rows($this->addon);
        self::assertSame(ChargeLedger::VOID_ITEM_CANCELLED, $rows[0]->voidReason, 'never brought back: C charged it again');
        self::assertSame(Charge::STATE_CONFIRMED, $rows[1]->state);
        self::assertSame(2, $this->ledger()->slotCharged($this->addon, '2026-12-03'));
    }

    public function testAnInvoiceInCollectionsWhosePeriodWasInvoicedAgainIsChargedOnTheNewInvoice(): void
    {
        $again = $this->reverseAndInvoiceAgain('Collections');

        $rows = $this->rows($this->addon);
        self::assertSame(ChargeLedger::VOID_REINVOICED, $rows[0]->voidReason);
        self::assertSame(ChargeLedger::VOID_REINVOICED, $rows[1]->voidReason);
        self::assertSame([self::ADVANCE_DEC => 2000, self::TOPUP_NOV => 2000], $this->desk->storage($again));
    }

    public function testAReversedInvoiceReopenedKeepsTheChargesItsPeriodWasInvoicedAgainFor(): void
    {
        $this->reverseAndInvoiceAgain('Refunded');
        $this->reopen($this->b);

        $rows = $this->rows($this->addon);
        self::assertSame([Charge::STATE_VOID, Charge::STATE_VOID], [$rows[0]->state, $rows[1]->state]);
        self::assertSame(ChargeLedger::VOID_REINVOICED, $rows[0]->voidReason);
        self::assertSame(2, $this->ledger()->slotCharged($this->addon, '2026-12-03'));
        self::assertSame(2, $this->ledger()->slotCharged($this->addon, '2026-11-03'));
    }

    public function testAGoneItemIsNotFollowedToALineAnotherChargeHolds(): void
    {
        $x = $this->desk->invoice('2026-11-27', []);
        $line = $this->copyLine($this->storageItems($this->b)[0], $x);
        $slot = $this->ledger()->slots($this->addon)[1];
        self::assertSame('2026-12-03', $slot->start());
        $this->db->transaction(fn (): array => $this->ledger()->add($this->addon, [new PlannedCharge($slot, Charge::KIND_ADVANCE, 2, 0)], $x, 'held-elsewhere', self::ADVANCE_DEC));
        $this->ledger()->confirm('held-elsewhere', $line);

        $this->desk->deleteLine($this->storageItems($this->b)[0]);
        $this->next();
        $row = $this->rows($this->addon)[0];
        self::assertSame(Charge::STATE_VOID, $row->state);
        self::assertSame(ChargeLedger::VOID_ITEM_GONE, $row->voidReason);
    }

    public function testAGoneItemIsNotFollowedToALineOnACancelledInvoice(): void
    {
        $x = $this->desk->invoice('2026-11-27', [], 'Cancelled');
        $this->copyLine($this->storageItems($this->b)[0], $x);

        $this->desk->deleteLine($this->storageItems($this->b)[0]);
        $c = $this->next();
        $row = $this->rows($this->addon)[0];
        self::assertSame(ChargeLedger::VOID_ITEM_GONE, $row->voidReason);
        self::assertSame([self::ADVANCE_JAN => 2000, self::TOPUP_DEC => 2000], $this->desk->storage($c));
    }

    public function testAGoneItemIsFollowedToALineOnAnInvoiceThatIsNotReversedFirst(): void
    {
        $x = $this->desk->invoice('2026-11-27', [], 'Refunded');
        $this->copyLine($this->storageItems($this->b)[1], $x);
        $this->at('2026-11-28 10:00');
        $n = $this->desk->invoice('2026-11-28', []);
        $new = $this->desk->replaceLine($this->storageItems($this->b)[1], $n);
        HookRegistry::fire('InvoiceSplit', ['originalinvoiceid' => $this->b, 'newinvoiceid' => $n]);

        $row = $this->rows($this->addon)[1];
        self::assertSame(Charge::STATE_CONFIRMED, $row->state);
        self::assertSame($new, $row->invoiceItemId, 'not the older line on the refunded invoice');
    }

    public function testAMergedReInvoiceIsFollowedToItsNewLineNotToTheReversedOne(): void
    {
        $again = $this->reverseAndInvoiceAgain('Refunded');
        $merged = $this->desk->invoice('2026-12-07', []);
        foreach ($this->desk->lines($again) as $line) {
            $this->desk->replaceLine($line['id'], $merged);
        }
        $this->desk->setStatus($again, 'Cancelled');

        $c = $this->next();
        $rows = $this->rows($this->addon);
        self::assertSame([Charge::STATE_CONFIRMED, Charge::STATE_CONFIRMED], [$rows[2]->state, $rows[3]->state]);
        self::assertSame($this->storageItems($merged), [$rows[2]->invoiceItemId, $rows[3]->invoiceItemId]);
        self::assertSame([self::ADVANCE_JAN => 2000], $this->desk->storage($c), 'the merged invoice carries the storage once');
    }

    /**
     * B paid, then reversed; the due date put back, so WHMCS invoices the
     * period again; the new invoice, created.
     */
    private function reverseAndInvoiceAgain(string $status): int
    {
        $this->desk->setStatus($this->b, 'Paid');
        $this->desk->setNextDue($this->addon, '2027-01-03');
        $this->at('2026-12-05 10:00');
        $this->desk->setStatus($this->b, $status);
        HookRegistry::fire('InvoiceRefunded', ['invoiceid' => $this->b]);
        $this->desk->setNextDue($this->addon, '2026-12-03');
        $this->at('2026-12-06 00:10');
        $again = $this->desk->invoice('2026-12-06', [['addon' => $this->addon, 'from' => '2026-12-03', 'to' => '2027-01-02']]);
        $this->create($again);

        return $again;
    }

    /** A line of the same text and amount as $itemId on another invoice; its id. */
    private function copyLine(int $itemId, int $invoice): int
    {
        $row = (array) $this->db->table('tblinvoiceitems')->where('id', $itemId)->first();
        unset($row['id']);
        $row['invoiceid'] = $invoice;
        self::assertSame(InvoiceDesk::CLIENT, (int) $row['userid']);

        /** @var array<string, scalar|null> $row */
        return WhmcsTables::insert($this->db, 'tblinvoiceitems', $row);
    }

    public function testInvoicesOfAClientOutsideTheScopeAreNotTouched(): void
    {
        $this->desk->settings(['scope_client_ids' => '999']);
        $this->cancel($this->b);

        self::assertSame([Charge::STATE_CONFIRMED, Charge::STATE_CONFIRMED], $this->states());
    }
}
