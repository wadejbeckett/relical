<?php

declare(strict_types=1);

namespace Relical\Whmcs\Tests\Module;

use Relical\Whmcs\Tests\Stubs\HookRegistry;
use Relical\Whmcs\Tests\Stubs\LocalApi;
use WHMCS\Module\Server\Relical\Billing\Charge;
use WHMCS\Module\Server\Relical\Billing\ChargeLedger;
use WHMCS\Module\Server\Relical\Billing\ChargeRow;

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

    public function testInvoicesOfAClientOutsideTheScopeAreNotTouched(): void
    {
        $this->desk->settings(['scope_client_ids' => '999']);
        $this->cancel($this->b);

        self::assertSame([Charge::STATE_CONFIRMED, Charge::STATE_CONFIRMED], $this->states());
    }
}
