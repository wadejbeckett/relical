<?php

declare(strict_types=1);

namespace Relical\Whmcs\Tests\Module;

use Relical\Whmcs\Tests\Stubs\HookRegistry;
use Relical\Whmcs\Tests\Stubs\LocalApi;
use Relical\Whmcs\Tests\Support\InvoiceDesk;
use Relical\Whmcs\Tests\Support\WhmcsTables;
use WHMCS\Module\Server\Relical\Billing\CatchUp;
use WHMCS\Module\Server\Relical\Billing\Charge;
use WHMCS\Module\Server\Relical\Billing\ChargeLedger;
use WHMCS\Module\Server\Relical\Billing\FinalCharger;
use WHMCS\Module\Server\Relical\Billing\InvoiceCharger;
use WHMCS\Module\Server\Relical\Billing\ItemTracker;
use WHMCS\Module\Server\Relical\Billing\PlannerSource;
use WHMCS\Module\Server\Relical\Billing\ReadingStore;
use WHMCS\Module\Server\Relical\Billing\TermsStore;
use WHMCS\Module\Server\Relical\Support\HookGuard;

/**
 * Plan W15: the storage collected when no renewal invoice follows. The
 * final charge settles every slot to the day an addon ended as one
 * billable item (D3.3, "The end"; example 8 of D3.7); the daily catch-up
 * raises a slot's shortfall that no invoice picked up for the catch-up
 * days (D3.3, "Catch-up"; example 7). The interleavings tested are the
 * ones in which a block could be charged twice or lost: the terminate
 * function, an addon hook and the daily run on one addon, a renewal and a
 * catch-up on one slot, a billable item whose invoice is cancelled, and a
 * crash between the ledger and AddBillableItem.
 *
 * Terms: block 10.00 per decimal 100 GB, floor one block, base 85.00,
 * monthly unless said, in the currency for tests.
 */
final class FinalChargerTest extends StorageTestCase
{
    private const FINAL_DEC = 'Email archiving storage for example.test: additional 100 GB used to 20/12/2026';

    // ---- the final charge ----

    public function testGrowthInTheLastSlotIsRaisedAsOneBillableItem(): void
    {
        $addon = $this->grownInDecember();

        $this->terminate($addon, '2026-12-20 10:00');

        self::assertSame([[self::FINAL_DEC, 1000]], $this->billables());
        $calls = LocalApi::callsOf('AddBillableItem');
        self::assertCount(1, $calls);
        self::assertSame(['clientid' => InvoiceDesk::CLIENT, 'description' => self::FINAL_DEC, 'amount' => '10.00', 'unit' => 'quantity', 'quantity' => 1, 'invoiceaction' => 'nextcron'], $calls[0]['values']);
        $finals = $this->rowsOfKind($addon, Charge::KIND_FINAL);
        self::assertCount(1, $finals);
        self::assertSame(['2026-12-03', 1, 1000, Charge::STATE_CONFIRMED, null, null], [$finals[0]->slotStart, $finals[0]->deltaBlocks, $finals[0]->amountCents, $finals[0]->state, $finals[0]->invoiceId, $finals[0]->invoiceItemId]);
        self::assertSame($this->desk->billables()[0]['id'], $finals[0]->billableId);
        self::assertSame(2, $this->ledger()->slotCharged($addon, '2026-11-03'));
        self::assertSame(3, $this->ledger()->slotCharged($addon, '2026-12-03'));
        self::assertDoesNotMatchRegularExpression('/tax|vat|block|slot|floor|relical|plesk/i', self::FINAL_DEC);
    }

    public function testTheSettleRunTwiceAndTheDailyRunRaiseOneItem(): void
    {
        $addon = $this->grownInDecember();
        $this->terminate($addon, '2026-12-20 10:00');

        // The AddonTerminated hook, then the daily run.
        $this->later('+5 minutes');
        FinalCharger::fromWhmcs()->settle($addon, $this->now);
        $this->daily('2026-12-21');
        $this->daily('2026-12-22');

        self::assertSame([[self::FINAL_DEC, 1000]], $this->billables());
        self::assertCount(1, LocalApi::callsOf('AddBillableItem'));
        self::assertCount(1, $this->rowsOfKind($addon, Charge::KIND_FINAL));
        self::assertSame([], $this->hookErrors());
    }

    /**
     * Example 8: the renewal of 27 December is not paid, the addon is
     * suspended on 23 January (the archive is frozen and stops growing),
     * WHMCS keeps invoicing it, and it is terminated on 28 March: every
     * slot of its span already carries its blocks, so the final charge
     * raises nothing.
     */
    public function testExample8AFrozenAddonWhoseSlotsAreAllInvoicedGetsNoFinalCharge(): void
    {
        $addon = $this->unpaidFromJanuary();
        $this->desk->setAddonStatus($addon, 'Suspended');
        foreach ([['2027-01-27', '2027-02-03', '2027-03-02'], ['2027-02-24', '2027-03-03', '2027-04-02']] as [$day, $from, $to]) {
            $this->at($day . ' 00:10');
            $invoice = $this->desk->invoice($day, [['addon' => $addon, 'from' => $from, 'to' => $to]]);
            $this->create($invoice);
            self::assertCount(1, $this->desk->storage($invoice), $day . ': the advance of a suspended addon');
        }

        $this->terminate($addon, '2027-03-28 00:10');
        $this->daily('2027-03-29');

        self::assertSame([], $this->billables());
        self::assertSame([], LocalApi::callsOf('AddBillableItem'));
        self::assertSame('2027-03-28', $this->ledger()->endDay($addon));
        foreach (['2026-11-03', '2026-12-03', '2027-01-03', '2027-02-03', '2027-03-03'] as $slot) {
            self::assertSame(2, $this->ledger()->slotCharged($addon, $slot), $slot);
        }
    }

    /**
     * Example 8 when WHMCS does not invoice a suspended addon: the slots of
     * 03/02 and 03/03, which no invoice carried, are settled by the final
     * charge at the size the archive was frozen at.
     */
    public function testExample8WithoutInvoicesWhileSuspendedTheFinalSettlesThoseSlots(): void
    {
        $addon = $this->unpaidFromJanuary();
        $this->desk->setAddonStatus($addon, 'Suspended');

        $this->terminate($addon, '2027-03-28 00:10');

        self::assertSame([['Email archiving storage for example.test: additional 200 GB a month used from 03/02/2027 to 28/03/2027', 4000]], $this->billables(), 'two months at 200 GB each');
        self::assertDoesNotMatchRegularExpression('/tax|vat|block|slot|floor|relical|plesk/i', $this->billables()[0][0]);
        self::assertSame(2, $this->ledger()->slotCharged($addon, '2027-02-03'));
        self::assertSame(2, $this->ledger()->slotCharged($addon, '2027-03-03'));
        self::assertNull($this->ledger()->slotCharged($addon, '2027-04-03'), 'nothing after the end');
    }

    public function testACancelledFirstPeriodWithNoRenewalHasItsSlotsSettled(): void
    {
        $addon = $this->orderedAddon();
        // The client asked to cancel at the end of the period: WHMCS
        // creates no renewal and cancels the addon on its due date; no
        // module function runs, the daily run finds it ended.
        $this->at('2026-12-03 00:05');
        $this->desk->setAddonStatus($addon, 'Cancelled', '2026-12-03');

        $this->daily('2026-12-03');

        self::assertSame([['Email archiving storage for example.test: additional 200 GB used to 03/12/2026', 2000]], $this->billables());
        self::assertSame(2, $this->ledger()->slotCharged($addon, '2026-11-03'));
        self::assertNull($this->ledger()->slotCharged($addon, '2026-12-03'), 'the slot that starts on the end day is not charged');

        $this->daily('2027-01-10');
        self::assertCount(1, $this->billables());
    }

    public function testTheEndIsKeptSoALaterRunChargesNoMonthAfterIt(): void
    {
        $addon = $this->grownInDecember();
        // Set to Fraud by hand: no module function, no hook, no
        // termination date.
        $this->at('2026-12-20 18:00');
        $this->desk->setAddonStatus($addon, 'Fraud');
        $this->daily('2026-12-21');
        self::assertSame([['Email archiving storage for example.test: additional 100 GB used to 21/12/2026', 1000]], $this->billables());

        // The daily run of 5 January: 3 January has passed, and a month
        // that starts after the end is never charged.
        $this->daily('2027-01-05');
        $this->daily('2027-02-05');

        self::assertCount(1, $this->billables());
        self::assertSame('2026-12-21', $this->ledger()->endDay($addon));
        self::assertNull($this->ledger()->slotCharged($addon, '2027-01-03'));
    }

    public function testAnAddonMadeLiveAgainEndsOnItsNewEnd(): void
    {
        $addon = $this->grownInDecember();
        $this->terminate($addon, '2026-12-20 10:00');
        self::assertSame('2026-12-20', $this->ledger()->endDay($addon));

        // An administrator sets the addon Active again; the archive runs
        // on, and on 15 January the addon is terminated again.
        $this->desk->setAddonStatus($addon, 'Active');
        $this->terminate($addon, '2027-01-15 10:00');

        self::assertSame('2027-01-15', $this->ledger()->endDay($addon));
        self::assertSame([
            [self::FINAL_DEC, 1000],
            ['Email archiving storage for example.test: additional 300 GB used to 15/01/2027', 3000],
        ], $this->billables());
        self::assertSame(3, $this->ledger()->slotCharged($addon, '2027-01-03'));
    }

    public function testABillableItemIsFollowedToItsLineAndChargedAgainWhenItsInvoiceIsCancelled(): void
    {
        $addon = $this->grownInDecember();
        $this->terminate($addon, '2026-12-20 10:00');
        $billable = $this->desk->billables()[0]['id'];

        // WHMCS's next cron invoices the billable item and fires
        // InvoiceCreation for that invoice.
        $this->at('2026-12-21 00:10');
        $invoice = $this->desk->invoiceBillables('2026-12-21');
        self::assertNotNull($invoice);
        $this->create($invoice);
        $line = $this->desk->lines($invoice)[0];
        self::assertSame(['Item', self::FINAL_DEC, 1000], [$line['type'], $line['description'], $line['cents']]);
        $final = $this->rowsOfKind($addon, Charge::KIND_FINAL)[0];
        self::assertSame([$billable, $line['id'], Charge::STATE_CONFIRMED], [$final->billableId, $final->invoiceItemId, $final->state]);

        $this->cancel($invoice);
        self::assertSame(2, $this->ledger()->slotCharged($addon, '2026-12-03'), 'the cancelled final no longer counts');

        $this->daily('2026-12-22');

        self::assertSame([[self::FINAL_DEC, 1000], [self::FINAL_DEC, 1000]], $this->billables());
        $finals = $this->rowsOfKind($addon, Charge::KIND_FINAL);
        self::assertSame([Charge::STATE_VOID, Charge::STATE_CONFIRMED], [$finals[0]->state, $finals[1]->state]);
        self::assertSame(ChargeLedger::VOID_INVOICE_CANCELLED, $finals[0]->voidReason);
        self::assertSame(3, $this->ledger()->slotCharged($addon, '2026-12-03'));
        self::assertCount(1, $this->differenceDetails(ItemTracker::KIND_REBILLED), 'the re-bill is listed');

        // Reopened before the re-bill is invoiced: the first final is live
        // again, and the second, already a billable item, is listed.
        $this->reopen($invoice);
        self::assertContains(ItemTracker::KIND_CHARGED_TWICE, $this->differenceKinds());
    }

    public function testABillableItemsLineWhmcsReplacedIsFollowedAndNotChargedAgain(): void
    {
        $addon = $this->grownInDecember();
        $this->terminate($addon, '2026-12-20 10:00');
        $this->at('2026-12-21 00:10');
        $invoice = $this->desk->invoiceBillables('2026-12-21', text: static fn (string $text): string => '1 x ' . $text);
        self::assertNotNull($invoice);
        $this->create($invoice);
        $old = $this->desk->lines($invoice)[0]['id'];
        self::assertSame($old, $this->rowsOfKind($addon, Charge::KIND_FINAL)[0]->invoiceItemId);

        // A split that replaces the item: the line is followed by the
        // billable item it was made of, whatever text WHMCS gave it.
        $other = $this->desk->invoice('2026-12-21', []);
        $new = $this->desk->replaceLine($old, $other);
        HookRegistry::fire('InvoiceSplit', ['originalinvoiceid' => $invoice, 'newinvoiceid' => $other]);
        $this->daily('2026-12-22');

        $final = $this->rowsOfKind($addon, Charge::KIND_FINAL);
        self::assertCount(1, $final);
        self::assertSame([Charge::STATE_CONFIRMED, $new], [$final[0]->state, $final[0]->invoiceItemId]);
        self::assertCount(1, $this->billables(), 'nothing raised again');
    }

    public function testABillableItemInvoicedAgainAfterItsInvoiceWasCancelledIsFollowedToTheLiveLine(): void
    {
        $addon = $this->grownInDecember();
        $this->terminate($addon, '2026-12-20 10:00');
        $billable = $this->desk->billables()[0]['id'];
        // Neither invoice reaches the module's hooks: the first is
        // cancelled, and WHMCS invoices the billable item again.
        $first = $this->desk->invoiceBillables('2026-12-21');
        self::assertNotNull($first);
        $this->desk->setStatus($first, 'Cancelled');
        $this->db->table('tblbillableitems')->where('id', $billable)->update(['invoicecount' => 0]);
        $second = $this->desk->invoiceBillables('2026-12-22');
        self::assertNotNull($second);

        $this->daily('2026-12-23');

        $final = $this->rowsOfKind($addon, Charge::KIND_FINAL);
        self::assertCount(1, $final);
        self::assertSame([Charge::STATE_CONFIRMED, $this->desk->lines($second)[0]['id']], [$final[0]->state, $final[0]->invoiceItemId]);
        self::assertCount(1, $this->billables(), 'the client is asked once');
    }

    /**
     * The same, then the cancelled invoice is reopened: the billable item's
     * line is on two open invoices, and that is listed.
     */
    /**
     * A cancelled invoice of a final is reopened after WHMCS invoiced the
     * same billable item again: the line on the reopened invoice is removed,
     * so the client is asked once.
     */
    public function testAReopenedInvoiceWhoseBillableItemWasInvoicedAgainHasThatLineRemoved(): void
    {
        [$addon, $first, $second] = $this->billableInvoicedTwice();

        $this->reopen($first);

        self::assertSame([], $this->desk->lines($first));
        self::assertSame([['Item', self::FINAL_DEC, 1000]], array_map(static fn (array $l): array => [$l['type'], $l['description'], $l['cents']], $this->desk->lines($second)));
        self::assertSame([], $this->differenceDetails(ItemTracker::KIND_CHARGED_TWICE));
        self::assertSame(3, $this->ledger()->slotCharged($addon, '2026-12-03'));
        self::assertCount(1, $this->billables(), 'nothing raised again');
    }

    /** The same, when WHMCS keeps the line: it is listed for a credit. */
    public function testAReopenedInvoiceWhoseBillableItemWasInvoicedAgainIsListedWhenWhmcsKeepsTheLine(): void
    {
        [$addon, $first, $second] = $this->billableInvoicedTwice();
        $this->desk->refuseDelete = true;

        $this->reopen($first);

        self::assertCount(1, $this->desk->lines($first));
        $twice = $this->differenceDetails(ItemTracker::KIND_CHARGED_TWICE);
        self::assertCount(1, $twice);
        self::assertStringContainsString('invoice #' . $first, $twice[0]);
        self::assertStringContainsString('invoice #' . $second, $twice[0]);
        self::assertStringContainsString('10.00', $twice[0]);
        self::assertSame(3, $this->ledger()->slotCharged($addon, '2026-12-03'));
        self::assertCount(1, $this->billables(), 'nothing raised again');
    }

    /**
     * A final invoiced on a first invoice that is cancelled, then invoiced
     * again on a second one that the daily run follows.
     *
     * @return array{int, int, int} the addon, the first and the second invoice
     */
    private function billableInvoicedTwice(): array
    {
        $addon = $this->grownInDecember();
        $this->terminate($addon, '2026-12-20 10:00');
        $billable = $this->desk->billables()[0]['id'];
        $first = $this->desk->invoiceBillables('2026-12-21');
        self::assertNotNull($first);
        $this->desk->setStatus($first, 'Cancelled');
        $this->db->table('tblbillableitems')->where('id', $billable)->update(['invoicecount' => 0]);
        $second = $this->desk->invoiceBillables('2026-12-22');
        self::assertNotNull($second);
        $this->daily('2026-12-23');

        return [$addon, $first, $second];
    }

    public function testABillableInvoiceCancelledBeforeTheModuleSawItVoidsTheCharge(): void
    {
        $addon = $this->grownInDecember();
        $this->terminate($addon, '2026-12-20 10:00');
        $invoice = $this->desk->invoiceBillables('2026-12-21');
        self::assertNotNull($invoice);

        // InvoiceCreation did not reach the module; the invoice is cancelled.
        $this->cancel($invoice);

        self::assertSame(ChargeLedger::VOID_INVOICE_CANCELLED, $this->rowsOfKind($addon, Charge::KIND_FINAL)[0]->voidReason);
        self::assertSame(2, $this->ledger()->slotCharged($addon, '2026-12-03'));
    }

    public function testAStorageLineDeletedByHandIsChargedAgainByTheFinal(): void
    {
        $addon = $this->orderedAddon();
        $b = $this->renewal($addon);
        $this->desk->setStatus($b, 'Paid');
        $this->desk->setNextDue($addon, '2027-01-03');
        // The top-up of November is deleted by hand; no hook tells the
        // module.
        foreach ($this->desk->lines($b) as $line) {
            if ($line['description'] === self::TOPUP_NOV) {
                $this->desk->deleteLine($line['id']);
            }
        }

        $this->terminate($addon, '2026-12-20 10:00');

        self::assertSame([['Email archiving storage for example.test: additional 200 GB used to 20/12/2026', 2000]], $this->billables());
        self::assertSame(2, $this->ledger()->slotCharged($addon, '2026-11-03'));
    }

    public function testAnAddonInvoicedAgainAfterAnEndEndsOnItsNewEnd(): void
    {
        $addon = $this->grownInDecember();
        $this->terminate($addon, '2026-12-20 10:00');

        // Made Active again, it is invoiced on 27 December, and cancelled
        // by hand on 15 January: the daily run settles it.
        $this->desk->setAddonStatus($addon, 'Active');
        $this->at('2026-12-27 00:10');
        $c = $this->desk->invoice('2026-12-27', [['addon' => $addon, 'from' => '2027-01-03', 'to' => '2027-02-02']]);
        $this->create($c);
        self::assertSame(['Email archiving storage for example.test: 300 GB, 03/01/2027 - 02/02/2027' => 3000], $this->desk->storage($c));
        $this->desk->setStatus($c, 'Paid');
        $this->desk->setNextDue($addon, '2027-02-03');
        $this->desk->read($addon, '2027-01-10 03:40', 300_000_000_001);
        $this->at('2027-01-15 12:00');
        $this->desk->setAddonStatus($addon, 'Cancelled', '2027-01-15');
        $this->daily('2027-01-16');

        self::assertSame('2027-01-15', $this->ledger()->endDay($addon));
        self::assertSame([
            [self::FINAL_DEC, 1000],
            ['Email archiving storage for example.test: additional 100 GB used to 15/01/2027', 1000],
        ], $this->billables());
        self::assertSame(4, $this->ledger()->slotCharged($addon, '2027-01-03'));
    }

    public function testABillableItemWhoseInvoiceTheModuleDidNotSeeIsFollowedByTheDailyRun(): void
    {
        $addon = $this->grownInDecember();
        $this->terminate($addon, '2026-12-20 10:00');
        $billable = $this->desk->billables()[0]['id'];
        $invoice = $this->desk->invoiceBillables('2026-12-21');
        self::assertNotNull($invoice);

        // InvoiceCreation did not reach the module for this invoice; the
        // daily run follows the item through its line anyway.
        $this->daily('2026-12-21');

        $final = $this->rowsOfKind($addon, Charge::KIND_FINAL)[0];
        self::assertSame([$billable, $this->desk->lines($invoice)[0]['id']], [$final->billableId, $final->invoiceItemId]);
        self::assertCount(1, $this->billables());
    }

    public function testABillableItemGoneBeforeItWasInvoicedIsListedAndItsChargeKept(): void
    {
        $addon = $this->grownInDecember();
        $this->terminate($addon, '2026-12-20 10:00');
        $this->desk->deleteBillable($this->desk->billables()[0]['id']);

        $this->daily('2026-12-21');

        self::assertSame([], $this->billables(), 'nothing is raised again on a guess');
        self::assertSame(3, $this->ledger()->slotCharged($addon, '2026-12-03'));
        self::assertCount(1, $this->differenceDetails(ItemTracker::KIND_BILLABLE_GONE));
    }

    public function testAFinalWhoseBillableItemWasNotRaisedIsReleasedAndRaisedByTheNextDailyRun(): void
    {
        $addon = $this->grownInDecember();
        $this->desk->beforeBillable = static function (): void {
            throw new \RuntimeException('the PHP process stopped');
        };
        $this->at('2026-12-20 10:00');
        try {
            FinalCharger::fromWhmcs()->settle($addon, $this->now);
            self::fail('a final charge that could not be raised throws');
        } catch (\RuntimeException $e) {
            self::assertSame('the PHP process stopped', $e->getMessage());
        }
        $this->desk->setAddonStatus($addon, 'Terminated', '2026-12-20');
        $this->desk->beforeBillable = null;
        self::assertSame(3, $this->ledger()->slotCharged($addon, '2026-12-03'), 'counted while it may still be raised');

        // The daily run on the same day finds the rows still adding and
        // raises nothing twice; the resolver releases them after 30 minutes.
        $this->daily('2026-12-20');
        self::assertSame([], $this->billables());
        $this->at('2026-12-20 10:31');
        $this->cron();
        self::assertSame(2, $this->ledger()->slotCharged($addon, '2026-12-03'));

        $this->daily('2026-12-21');

        self::assertSame([[self::FINAL_DEC, 1000]], $this->billables());
        $finals = $this->rowsOfKind($addon, Charge::KIND_FINAL);
        self::assertSame([Charge::STATE_VOID, Charge::STATE_CONFIRMED], [$finals[0]->state, $finals[1]->state]);
        self::assertSame(ChargeLedger::VOID_NOT_ADDED, $finals[0]->voidReason);
    }

    public function testPausedBillingRaisesNoFinalUntilItResumesAndKeepsTheEnd(): void
    {
        $addon = $this->grownInDecember();
        $this->desk->settings(['billing_paused' => 'on']);
        $this->terminate($addon, '2026-12-20 10:00');
        self::assertSame([], $this->billables());
        self::assertContains(FinalCharger::KIND_PAUSED, $this->differenceKinds());
        self::assertSame('2026-12-20', $this->ledger()->endDay($addon));

        $this->desk->settings(['billing_paused' => '']);
        $this->daily('2027-01-05');

        self::assertSame([[self::FINAL_DEC, 1000]], $this->billables(), 'to the day it ended, not to the day billing resumed');
    }

    public function testAClientOutsideTheScopeGetsNoFinalCharge(): void
    {
        $addon = $this->grownInDecember();
        $this->desk->settings(['scope_client_ids' => (string) InvoiceDesk::OTHER_CLIENT]);

        $this->terminate($addon, '2026-12-20 10:00');
        $this->daily('2026-12-21');

        self::assertSame([], $this->billables());
        self::assertNull($this->ledger()->endDay($addon));
        self::assertSame([], LocalApi::callsOf('AddBillableItem'));
    }

    public function testAnAddonWithoutADomainGetsNoFinalCharge(): void
    {
        $addon = $this->desk->addon('example.test', '2026-11-03', '2026-12-03');

        $this->terminate($addon, '2026-12-20 10:00');

        self::assertSame([], $this->billables());
        self::assertSame([], $this->rows($addon));
    }

    public function testADeletedAddonIsSettledFromItsStoredSlots(): void
    {
        $addon = $this->grownInDecember();
        $this->db->table('tblhostingaddons')->where('id', $addon)->delete();
        $this->at('2026-12-20 10:00');

        // The AddonDeleted hook carries only the addon's id.
        FinalCharger::fromWhmcs()->settle($addon, $this->now);

        self::assertSame([[self::FINAL_DEC, 1000]], $this->billables());
        self::assertSame(InvoiceDesk::CLIENT, (int) $this->db->table('tblbillableitems')->value('userid'));
    }

    // ---- the catch-up ----

    /**
     * Example 7 with the catch-up: an annual addon advanced at two blocks
     * reaches three in month 2 (10 January). That month is caught up 40
     * days later, and each later month 40 days after it began short; no
     * month is charged before it began, nor twice.
     */
    public function testAnAnnualAddonGrowingInMonthTwoIsCaughtUpAfterFortyDays(): void
    {
        $addon = $this->annualAdvanced();
        $this->desk->read($addon, '2027-01-10 03:40', self::THREE);

        $this->dailyFromTo('2027-01-10', '2027-02-18');
        self::assertSame([], $this->billables(), 'not before 40 days');

        $this->daily('2027-02-19');
        self::assertSame([['Email archiving storage for example.test: additional 100 GB used, 03/01/2027 - 02/02/2027', 1000]], $this->billables());
        $catchUp = $this->rowsOfKind($addon, Charge::KIND_CATCHUP);
        self::assertSame([['2027-01-03', 1, Charge::STATE_CONFIRMED]], array_map(static fn ($r): array => [$r->slotStart, $r->deltaBlocks, $r->state], $catchUp));

        $this->dailyFromTo('2027-02-20', '2027-03-15');
        self::assertSame([
            ['Email archiving storage for example.test: additional 100 GB used, 03/01/2027 - 02/02/2027', 1000],
            ['Email archiving storage for example.test: additional 100 GB used, 03/02/2027 - 02/03/2027', 1000],
        ], $this->billables(), 'month 3 began short on 3 February: caught up on 15 March');
        self::assertSame(2, $this->ledger()->slotCharged($addon, '2027-03-03'), 'not yet 40 days');
        foreach ($this->billables() as [$text]) {
            self::assertDoesNotMatchRegularExpression('/tax|vat|block|slot|floor|relical|plesk|catch/i', $text);
        }
    }

    public function testAnInvoiceAfterACatchUpChargesThatMonthNoMoreAndTheCatchUpLeavesTheInvoicedOnes(): void
    {
        $addon = $this->annualAdvanced();
        $this->desk->read($addon, '2027-01-10 03:40', self::THREE);
        $this->dailyFromTo('2027-01-10', '2027-02-19');
        self::assertCount(1, $this->billables());

        // An invoice for the same addon on 1 March (an early renewal): it
        // tops up the month not yet caught up, and not the caught-up one.
        $this->at('2027-03-01 00:10');
        $early = $this->desk->invoice('2027-03-01', [['addon' => $addon, 'from' => '2027-12-03', 'to' => '2028-12-02', 'amount' => 102000]]);
        $this->create($early);
        self::assertSame([
            'Email archiving storage for example.test: 300 GB, 03/12/2027 - 02/12/2028' => 36000,
            'Email archiving storage for example.test: additional 100 GB used, 03/02/2027 - 02/03/2027' => 1000,
        ], $this->desk->storage($early));

        $this->dailyFromTo('2027-03-02', '2027-03-20');

        self::assertCount(1, $this->billables(), 'the month the invoice charged is not caught up again');
        self::assertSame(3, $this->ledger()->slotCharged($addon, '2027-01-03'));
        self::assertSame(3, $this->ledger()->slotCharged($addon, '2027-02-03'));
    }

    public function testAMonthlyRenewalThatPickedUpTheShortfallLeavesNothingToCatchUp(): void
    {
        $addon = $this->grownInDecember(false);
        $this->dailyFromTo('2026-12-15', '2026-12-26');

        $this->at('2026-12-27 00:10');
        $c = $this->desk->invoice('2026-12-27', [['addon' => $addon, 'from' => '2027-01-03', 'to' => '2027-02-02']]);
        $this->create($c);
        self::assertSame([
            'Email archiving storage for example.test: 300 GB, 03/01/2027 - 02/02/2027' => 3000,
            'Email archiving storage for example.test: additional 100 GB used, 03/12/2026 - 02/01/2027' => 1000,
        ], $this->desk->storage($c));
        $this->desk->setStatus($c, 'Paid');
        $this->desk->setNextDue($addon, '2027-02-03');

        $this->dailyFromTo('2026-12-27', '2027-02-02');

        self::assertSame([], $this->billables());
        $slot = $this->slotRow($addon, '2026-12-03');
        self::assertNull($slot['shortfall_since']);
    }

    public function testAShortfallAfterAnInvoiceCountsFromThatInvoice(): void
    {
        $addon = $this->annualAdvanced();
        $this->desk->read($addon, '2027-01-10 03:40', self::THREE);
        $this->dailyFromTo('2027-01-10', '2027-01-20');

        // An invoice tops the month up on 21 January, and the archive grows
        // again later that day, before the next daily run.
        $this->at('2027-01-21 00:10');
        $mid = $this->desk->invoice('2027-01-21', [['addon' => $addon, 'from' => '2027-12-03', 'to' => '2028-12-02', 'amount' => 102000]]);
        $this->create($mid);
        $this->desk->read($addon, '2027-01-21 03:40', 300_000_000_001);

        $this->dailyFromTo('2027-01-21', '2027-02-28');
        self::assertSame([], $this->billables(), 'short since 21 January only');

        $this->dailyFromTo('2027-03-01', '2027-03-02');
        self::assertSame([['Email archiving storage for example.test: additional 100 GB used, 03/01/2027 - 02/02/2027', 1000]], $this->billables());
    }

    public function testPausedBillingKeepsTheShortfallsAndRaisesThemOnceItResumes(): void
    {
        $addon = $this->annualAdvanced();
        $this->desk->read($addon, '2027-01-10 03:40', self::THREE);
        $this->desk->settings(['billing_paused' => 'on']);
        $this->dailyFromTo('2027-01-10', '2027-02-25');
        self::assertSame([], $this->billables());
        self::assertSame('2027-01-10 00:00:00', $this->slotRow($addon, '2027-01-03')['shortfall_since']);

        $this->desk->settings(['billing_paused' => '']);
        $this->daily('2027-02-26');

        self::assertSame([['Email archiving storage for example.test: additional 100 GB used, 03/01/2027 - 02/02/2027', 1000]], $this->billables());
    }

    public function testTheCatchUpLeavesAClientOutsideTheScopeAndAPendingAddonAlone(): void
    {
        $addon = $this->annualAdvanced();
        $this->desk->read($addon, '2027-01-10 03:40', self::THREE);
        $this->desk->settings(['scope_client_ids' => (string) InvoiceDesk::OTHER_CLIENT]);
        $this->dailyFromTo('2027-01-10', '2027-02-25');
        self::assertSame([], $this->billables());
        self::assertNull($this->slotRow($addon, '2027-01-03')['shortfall_since']);

        $this->desk->settings(['scope_client_ids' => '']);
        $this->desk->setAddonStatus($addon, 'Pending');
        $this->dailyFromTo('2027-02-26', '2027-04-10');
        self::assertSame([], $this->billables());
    }

    public function testOneAddonsFailureDoesNotStopAnothersCatchUp(): void
    {
        $broken = $this->annualAdvanced();
        $addon = $this->annualAdvanced('shop.example.test');
        $this->desk->read($addon, '2027-01-10 03:40', self::THREE);
        $this->db->table('tblhostingaddons')->where('id', $broken)->update(['nextduedate' => '0000-00-00', 'regdate' => '0000-00-00']);
        $this->db->table('tblinvoiceitems')->where('relid', $broken)->update(['duedate' => null]);

        $this->dailyFromTo('2027-01-10', '2027-02-19');

        self::assertSame([['Email archiving storage for shop.example.test: additional 100 GB used, 03/01/2027 - 02/02/2027', 1000]], $this->billables());
        self::assertContains(CatchUp::KIND_FAILED, $this->differenceKinds());
        self::assertSame([], $this->hookErrors());
    }

    public function testTheDailyRunIsRegisteredAfterTheSchemaRepair(): void
    {
        $daily = HookRegistry::for('DailyCronJob');
        self::assertCount(4, $daily);
        self::assertSame([1, 20, 20, 90], array_map(static fn (array $hook): int => $hook['priority'], $daily));
    }

    // ---- an addon made live again ----

    /**
     * An annual addon terminated by mistake on 20 January and set Active
     * again: it grows to three blocks on 10 April, before the catch-up
     * reaches that month, and is set Cancelled by hand on 1 May. The end
     * kept in January no longer stands once the daily run saw the addon
     * live: the month of 3 April is settled to its peak.
     */
    public function testAnAddonLiveAgainAndThenEndedByAStatusIsSettledToItsNewEnd(): void
    {
        $addon = $this->annualAdvanced();
        $this->terminate($addon, '2027-01-20 10:00');
        self::assertSame('2027-01-20', $this->ledger()->endDay($addon));
        $this->desk->setAddonStatus($addon, 'Active');
        $this->desk->read($addon, '2027-04-10 03:40', self::THREE);
        $this->dailyFromTo('2027-01-21', '2027-04-30');
        self::assertSame([], $this->billables(), 'not 40 days short yet');

        $this->at('2027-05-01 18:00');
        $this->desk->setAddonStatus($addon, 'Cancelled');
        $this->daily('2027-05-02');

        self::assertSame('2027-05-02', $this->ledger()->endDay($addon));
        self::assertSame([['Email archiving storage for example.test: additional 100 GB used to 02/05/2027', 1000]], $this->billables());
        self::assertSame(3, $this->ledger()->slotCharged($addon, '2027-04-03'));
    }

    /**
     * The same when WHMCS keeps the old termination date on the addon made
     * Active again and on its later cancellation: a termination date from
     * before the addon was seen live again never moves its new end back.
     */
    public function testATerminationDateFromBeforeTheAddonWasLiveAgainDoesNotMoveItsEndBack(): void
    {
        $addon = $this->annualAdvanced();
        $this->terminate($addon, '2027-01-20 10:00');
        $this->desk->setAddonStatus($addon, 'Active', '2027-01-20');
        $this->desk->read($addon, '2027-04-10 03:40', self::THREE);
        $this->dailyFromTo('2027-01-21', '2027-04-30');

        $this->at('2027-05-01 18:00');
        $this->desk->setAddonStatus($addon, 'Cancelled', '2027-01-20');
        $this->daily('2027-05-02');

        self::assertSame('2027-05-02', $this->ledger()->endDay($addon));
        self::assertSame([['Email archiving storage for example.test: additional 100 GB used to 02/05/2027', 1000]], $this->billables());
    }

    /**
     * Created or unsuspended again (the lifecycle functions tell the final
     * charger), then cancelled by hand before any daily run saw it live:
     * it ends on its new end.
     */
    public function testAnAddonCreatedAgainAndCancelledBeforeADailyRunEndsOnItsNewEnd(): void
    {
        $addon = $this->grownInDecember();
        $this->terminate($addon, '2026-12-20 10:00');

        $this->at('2026-12-22 10:00');
        FinalCharger::fromWhmcs()->liveAgain($addon, false);
        $this->desk->setAddonStatus($addon, 'Active');
        self::assertNull($this->ledger()->endDay($addon));
        $this->at('2027-01-15 12:00');
        $this->desk->setAddonStatus($addon, 'Cancelled');
        $this->daily('2027-01-16');

        self::assertSame('2027-01-16', $this->ledger()->endDay($addon));
        self::assertSame([
            [self::FINAL_DEC, 1000],
            ['Email archiving storage for example.test: additional 300 GB used to 16/01/2027', 3000],
        ], $this->billables());
    }

    public function testTheDailyRunKeepsTheEndOfAnAddonThatIsStillEnded(): void
    {
        $addon = $this->grownInDecember();
        $this->terminate($addon, '2026-12-20 10:00');

        $this->daily('2026-12-21');
        FinalCharger::fromWhmcs()->liveAgain($addon, true);

        self::assertSame('2026-12-20', $this->ledger()->endDay($addon));
    }

    // ---- the client's currency ----

    public function testAClientWhoseCurrencyChangedGetsNoFinalInTheNewCurrency(): void
    {
        $addon = $this->grownInDecember();
        $this->otherCurrency();

        $this->terminate($addon, '2026-12-20 10:00');

        self::assertSame([], $this->billables());
        self::assertSame([], LocalApi::callsOf('AddBillableItem'));
        $listed = $this->differenceDetails(FinalCharger::KIND_OTHER_CURRENCY);
        self::assertCount(1, $listed);
        self::assertStringContainsString('XTS 10.00', $listed[0]);
        self::assertSame(FinalCharger::GROUP_NOT_COLLECTED, (int) $this->db->table('mod_relical_differences')->where('kind', FinalCharger::KIND_OTHER_CURRENCY)->value('group'));
        self::assertSame(2, $this->ledger()->slotCharged($addon, '2026-12-03'));
    }

    public function testAClientWhoseCurrencyChangedGetsNoCatchUpInTheNewCurrency(): void
    {
        $addon = $this->annualAdvanced();
        $this->desk->read($addon, '2027-01-10 03:40', self::THREE);
        $this->otherCurrency();

        $this->dailyFromTo('2027-01-10', '2027-02-19');

        self::assertSame([], $this->billables());
        self::assertSame([], LocalApi::callsOf('AddBillableItem'));
        $listed = $this->differenceDetails(CatchUp::KIND_OTHER_CURRENCY);
        self::assertNotSame([], $listed);
        self::assertStringContainsString('XTS 10.00', $listed[0]);
        self::assertSame(2, $this->ledger()->slotCharged($addon, '2027-01-03'));
    }

    // ---- charges WHMCS undid without a hook ----

    public function testAStorageLineDeletedByHandOnAnAnnualAddonIsCaughtUp(): void
    {
        $addon = $this->annualAdvanced();
        $first = (int) $this->db->table('tblinvoiceitems')->where('description', 'Email archiving storage for example.test: 200 GB, 03/12/2026 - 02/12/2027')->value('id');
        $this->desk->deleteLine($first);

        $this->dailyFromTo('2026-12-03', '2027-01-11');
        self::assertSame([], $this->billables(), 'not before 40 days');
        $this->daily('2027-01-12');

        self::assertSame([['Email archiving storage for example.test: additional 200 GB used, 03/12/2026 - 02/01/2027', 2000]], $this->billables());
        self::assertSame(2, $this->ledger()->slotCharged($addon, '2026-12-03'));
    }

    public function testABillableItemsLineOnAnotherClientsInvoiceIsNotFollowed(): void
    {
        $addon = $this->grownInDecember();
        $this->terminate($addon, '2026-12-20 10:00');
        $billable = $this->desk->billables()[0]['id'];
        $foreign = $this->billableLineFor(InvoiceDesk::OTHER_CLIENT, $billable);

        $this->daily('2026-12-21');
        self::assertNull($this->rowsOfKind($addon, Charge::KIND_FINAL)[0]->invoiceItemId);

        $invoice = $this->desk->invoiceBillables('2026-12-22');
        self::assertNotNull($invoice);
        $this->daily('2026-12-22');

        $final = $this->rowsOfKind($addon, Charge::KIND_FINAL)[0];
        self::assertSame($this->desk->lines($invoice)[0]['id'], $final->invoiceItemId);
        self::assertNotSame($foreign, $final->invoiceItemId);
    }

    public function testAnInvoicedBillableItemWhoseLineIsNotFoundIsListed(): void
    {
        $addon = $this->grownInDecember();
        $this->terminate($addon, '2026-12-20 10:00');
        $billable = $this->desk->billables()[0]['id'];
        $invoice = $this->desk->invoiceBillables('2026-12-21');
        self::assertNotNull($invoice);
        // WHMCS made the line under another relid.
        $this->db->table('tblinvoiceitems')->where('invoiceid', $invoice)->update(['relid' => $billable + 1000]);

        $this->daily('2026-12-21');

        $listed = $this->differenceDetails(ItemTracker::KIND_BILLABLE_LINE_UNFOUND);
        self::assertCount(1, $listed);
        self::assertStringContainsString('billable item #' . $billable . ' was invoiced but its invoice line was not found', $listed[0]);
        self::assertSame(ItemTracker::GROUP_NOT_COLLECTED, (int) $this->db->table('mod_relical_differences')->where('kind', ItemTracker::KIND_BILLABLE_LINE_UNFOUND)->value('group'));
        self::assertSame([], $this->differenceDetails(ItemTracker::KIND_BILLABLE_GONE));
    }

    /**
     * An administrator deletes the invoice WHMCS made of a final, and WHMCS
     * returns the billable item to uninvoiced: the charge stays live and is
     * followed to the line of the next invoice, so the client is asked once.
     */
    public function testAFinalWhoseInvoiceWasDeletedAndIsInvoicedAgainIsChargedOnce(): void
    {
        $addon = $this->grownInDecember();
        $this->terminate($addon, '2026-12-20 10:00');
        $billable = $this->desk->billables()[0]['id'];
        $this->at('2026-12-21 00:10');
        $first = $this->desk->invoiceBillables('2026-12-21');
        self::assertNotNull($first);
        $this->create($first);

        $this->deleteInvoice($first);
        $this->db->table('tblbillableitems')->where('id', $billable)->update(['invoicecount' => 0]);
        $this->daily('2026-12-22');

        $final = $this->rowsOfKind($addon, Charge::KIND_FINAL);
        self::assertCount(1, $final);
        self::assertSame([Charge::STATE_CONFIRMED, $billable, null], [$final[0]->state, $final[0]->billableId, $final[0]->invoiceItemId]);
        self::assertCount(1, $this->billables(), 'nothing raised again while the billable item waits to be invoiced');
        self::assertSame([], $this->differenceDetails(ItemTracker::KIND_VOIDED));
        self::assertSame(3, $this->ledger()->slotCharged($addon, '2026-12-03'));

        $this->at('2026-12-23 00:10');
        $second = $this->desk->invoiceBillables('2026-12-23');
        self::assertNotNull($second);
        $this->create($second);
        $this->daily('2026-12-23');

        self::assertSame([['Item', self::FINAL_DEC, 1000]], array_map(static fn (array $l): array => [$l['type'], $l['description'], $l['cents']], $this->desk->lines($second)));
        $final = $this->rowsOfKind($addon, Charge::KIND_FINAL);
        self::assertCount(1, $final);
        self::assertSame([Charge::STATE_CONFIRMED, $this->desk->lines($second)[0]['id']], [$final[0]->state, $final[0]->invoiceItemId]);
        self::assertCount(1, $this->billables(), 'the client is asked once');
    }

    /**
     * The invoice of a final is deleted and WHMCS keeps the billable item
     * counted as invoiced: the charge is void and raised again. When the
     * first billable item is later invoiced after all, on the same unpaid
     * invoice as its re-bill, its line is removed: the client is asked once.
     */
    public function testAVoidFinalWhoseBillableItemIsInvoicedAgainBesideItsReBillHasThatLineRemoved(): void
    {
        [$addon, $billable] = $this->finalDeletedAndRaisedAgain();

        // The administrator sets the first billable item to be invoiced
        // again; WHMCS's next cron invoices both on one invoice.
        $this->db->table('tblbillableitems')->where('id', $billable)->update(['invoicecount' => 0]);
        $this->at('2026-12-23 00:10');
        $both = $this->desk->invoiceBillables('2026-12-23');
        self::assertNotNull($both);
        $this->create($both);
        $this->daily('2026-12-23');

        $lines = $this->desk->lines($both);
        self::assertCount(1, $lines, 'the client is asked once');
        self::assertSame([self::FINAL_DEC, 1000], [$lines[0]['description'], $lines[0]['cents']]);
        self::assertNotSame($billable, $this->db->table('tblinvoiceitems')->where('id', $lines[0]['id'])->value('relid'));
        self::assertSame([], $this->differenceDetails(ItemTracker::KIND_CHARGED_TWICE));
        $finals = $this->rowsOfKind($addon, Charge::KIND_FINAL);
        self::assertSame([Charge::STATE_VOID, Charge::STATE_CONFIRMED], [$finals[0]->state, $finals[1]->state]);
        self::assertSame($lines[0]['id'], $finals[1]->invoiceItemId);
        self::assertSame(3, $this->ledger()->slotCharged($addon, '2026-12-03'));
        self::assertCount(2, $this->billables(), 'nothing raised a third time');
    }

    /**
     * The same, with the re-bill already paid: the first billable item's
     * line, on an unpaid invoice of its own, is removed.
     */
    public function testAVoidFinalInvoicedAgainAfterItsReBillWasPaidHasItsNewLineRemoved(): void
    {
        [$addon, $billable] = $this->finalDeletedAndRaisedAgain();
        $this->at('2026-12-22 00:20');
        $rebill = $this->desk->invoiceBillables('2026-12-22');
        self::assertNotNull($rebill);
        $this->create($rebill);
        $this->desk->setStatus($rebill, 'Paid');

        $this->db->table('tblbillableitems')->where('id', $billable)->update(['invoicecount' => 0]);
        $this->at('2026-12-23 00:10');
        $again = $this->desk->invoiceBillables('2026-12-23');
        self::assertNotNull($again);
        $this->create($again);
        $this->daily('2026-12-23');

        self::assertSame([], $this->desk->lines($again), 'the client is asked once');
        self::assertCount(1, $this->desk->lines($rebill));
        self::assertSame([], $this->differenceDetails(ItemTracker::KIND_CHARGED_TWICE));
        $finals = $this->rowsOfKind($addon, Charge::KIND_FINAL);
        self::assertSame([Charge::STATE_VOID, Charge::STATE_CONFIRMED], [$finals[0]->state, $finals[1]->state]);
        self::assertSame(3, $this->ledger()->slotCharged($addon, '2026-12-03'));
        self::assertCount(2, $this->billables());
    }

    /**
     * The same, with the first billable item's new line on an invoice that
     * is paid already (credit) and the re-bill unpaid: the charge is live
     * again on the paid line and the re-bill line is removed.
     */
    public function testAVoidFinalInvoicedAgainOnAPaidInvoiceHasItsUnpaidReBillRemoved(): void
    {
        [$addon, $billable] = $this->finalDeletedAndRaisedAgain();
        $this->at('2026-12-22 00:20');
        $rebill = $this->desk->invoiceBillables('2026-12-22');
        self::assertNotNull($rebill);
        $this->create($rebill);

        $this->db->table('tblbillableitems')->where('id', $billable)->update(['invoicecount' => 0]);
        $this->at('2026-12-23 00:10');
        $again = $this->desk->invoiceBillables('2026-12-23');
        self::assertNotNull($again);
        $this->desk->setStatus($again, 'Paid');
        $this->create($again);
        $this->daily('2026-12-23');

        self::assertSame([], $this->desk->lines($rebill), 'the client is asked once');
        self::assertCount(1, $this->desk->lines($again));
        self::assertSame([], $this->differenceDetails(ItemTracker::KIND_CHARGED_TWICE));
        $finals = $this->rowsOfKind($addon, Charge::KIND_FINAL);
        self::assertSame([Charge::STATE_CONFIRMED, Charge::STATE_VOID], [$finals[0]->state, $finals[1]->state]);
        self::assertSame($this->desk->lines($again)[0]['id'], $finals[0]->invoiceItemId);
        self::assertSame(ChargeLedger::VOID_REBILL_WITHDRAWN, $finals[1]->voidReason);
        self::assertSame(3, $this->ledger()->slotCharged($addon, '2026-12-03'));
        self::assertCount(2, $this->billables());
    }

    /**
     * The same, when neither line can be removed (WHMCS keeps both): the
     * storage on two lines is listed with both amounts.
     */
    public function testAVoidFinalInvoicedAgainBesideItsReBillIsListedWhenNeitherLineCanBeRemoved(): void
    {
        [$addon, $billable] = $this->finalDeletedAndRaisedAgain();
        $this->desk->refuseDelete = true;

        $this->db->table('tblbillableitems')->where('id', $billable)->update(['invoicecount' => 0]);
        $this->at('2026-12-23 00:10');
        $both = $this->desk->invoiceBillables('2026-12-23');
        self::assertNotNull($both);
        $this->create($both);
        $this->daily('2026-12-23');

        self::assertCount(2, $this->desk->lines($both));
        $twice = $this->differenceDetails(ItemTracker::KIND_CHARGED_TWICE);
        self::assertNotSame([], $twice);
        self::assertStringContainsString('billable item #' . $billable, $twice[0]);
        self::assertStringContainsString('invoice #' . $both, $twice[0]);
        self::assertSame(ItemTracker::GROUP_CLIENT_WRONGED, (int) $this->db->table('mod_relical_differences')->where('kind', ItemTracker::KIND_CHARGED_TWICE)->value('group'));
        self::assertCount(2, $this->billables(), 'nothing raised a third time');
    }

    /**
     * A final whose invoice is deleted while WHMCS keeps its billable item
     * counted as invoiced: void, and raised again by the next daily run.
     *
     * @return array{int, int} the addon and the first billable item
     */
    private function finalDeletedAndRaisedAgain(): array
    {
        $addon = $this->grownInDecember();
        $this->terminate($addon, '2026-12-20 10:00');
        $billable = $this->desk->billables()[0]['id'];
        $this->at('2026-12-21 00:10');
        $first = $this->desk->invoiceBillables('2026-12-21');
        self::assertNotNull($first);
        $this->create($first);

        $this->deleteInvoice($first);
        $this->daily('2026-12-22');
        self::assertSame(ChargeLedger::VOID_ITEM_GONE, $this->rowsOfKind($addon, Charge::KIND_FINAL)[0]->voidReason);
        self::assertSame([[self::FINAL_DEC, 1000], [self::FINAL_DEC, 1000]], $this->billables());

        return [$addon, $billable];
    }

    // ---- a billable item WHMCS does not invoice ----

    /**
     * Review W15 (a): the administrator sets a final's billable item to
     * Don't Invoice before WHMCS invoiced it: the charge is void and the
     * final is raised again, once.
     */
    public function testAFinalSetToDontInvoiceIsChargedAgain(): void
    {
        $addon = $this->grownInDecember();
        $this->terminate($addon, '2026-12-20 10:00');
        $billable = $this->desk->billables()[0]['id'];
        $this->db->table('tblbillableitems')->where('id', $billable)->update(['invoiceaction' => 0]);

        $this->daily('2026-12-21');

        $finals = $this->rowsOfKind($addon, Charge::KIND_FINAL);
        self::assertSame([Charge::STATE_VOID, Charge::STATE_CONFIRMED], [$finals[0]->state, $finals[1]->state]);
        self::assertSame(ChargeLedger::VOID_NOT_INVOICED, $finals[0]->voidReason);
        self::assertSame([[self::FINAL_DEC, 1000], [self::FINAL_DEC, 1000]], $this->billables());
        $voided = $this->differenceDetails(ItemTracker::KIND_VOIDED);
        self::assertCount(1, $voided);
        self::assertStringContainsString('billable item #' . $billable, $voided[0]);
        self::assertSame(ItemTracker::GROUP_NOT_COLLECTED, (int) $this->db->table('mod_relical_differences')->where('kind', ItemTracker::KIND_VOIDED)->value('group'));
        self::assertSame(3, $this->ledger()->slotCharged($addon, '2026-12-03'));

        $this->dailyFromTo('2026-12-22', '2027-03-01');
        self::assertCount(2, $this->billables(), 'raised again once');
        self::assertSame(3, $this->ledger()->slotCharged($addon, '2026-12-03'));
    }

    /**
     * Review W15 (b): the invoice of a final is deleted, WHMCS returns its
     * billable item to uninvoiced, and the administrator then sets it to
     * Don't Invoice: the charge is void and raised again.
     */
    public function testAFinalWhoseInvoiceWasDeletedAndThatIsSetToDontInvoiceIsChargedAgain(): void
    {
        $addon = $this->grownInDecember();
        $this->terminate($addon, '2026-12-20 10:00');
        $billable = $this->desk->billables()[0]['id'];
        $this->at('2026-12-21 00:10');
        $first = $this->desk->invoiceBillables('2026-12-21');
        self::assertNotNull($first);
        $this->create($first);
        $this->deleteInvoice($first);
        $this->db->table('tblbillableitems')->where('id', $billable)->update(['invoicecount' => 0]);
        $this->daily('2026-12-22');
        self::assertSame(Charge::STATE_CONFIRMED, $this->rowsOfKind($addon, Charge::KIND_FINAL)[0]->state);

        $this->db->table('tblbillableitems')->where('id', $billable)->update(['invoiceaction' => 0]);
        $this->dailyFromTo('2026-12-23', '2027-03-01');

        $finals = $this->rowsOfKind($addon, Charge::KIND_FINAL);
        self::assertSame([Charge::STATE_VOID, Charge::STATE_CONFIRMED], [$finals[0]->state, $finals[1]->state]);
        self::assertSame(ChargeLedger::VOID_NOT_INVOICED, $finals[0]->voidReason);
        self::assertSame([[self::FINAL_DEC, 1000], [self::FINAL_DEC, 1000]], $this->billables());
        self::assertSame(3, $this->ledger()->slotCharged($addon, '2026-12-03'));
    }

    /**
     * A final's billable item that WHMCS has not invoiced two days after it
     * was raised (a client WHMCS does not invoice) is listed with its id and
     * amount; its charge is kept, since WHMCS may still invoice it.
     */
    public function testAFinalWhmcsHasNotInvoicedAfterTwoDaysIsListed(): void
    {
        $addon = $this->grownInDecember();
        $this->terminate($addon, '2026-12-20 10:00');
        $billable = $this->desk->billables()[0]['id'];

        $this->dailyFromTo('2026-12-21', '2026-12-22');
        self::assertSame([], $this->differenceDetails(ItemTracker::KIND_BILLABLE_NOT_INVOICED), 'not within two days');

        $this->daily('2026-12-23');

        $listed = $this->differenceDetails(ItemTracker::KIND_BILLABLE_NOT_INVOICED);
        self::assertCount(1, $listed);
        self::assertStringContainsString('billable item #' . $billable, $listed[0]);
        self::assertStringContainsString('10.00', $listed[0]);
        self::assertSame(ItemTracker::GROUP_NOT_COLLECTED, (int) $this->db->table('mod_relical_differences')->where('kind', ItemTracker::KIND_BILLABLE_NOT_INVOICED)->value('group'));
        self::assertSame(3, $this->ledger()->slotCharged($addon, '2026-12-03'));
        self::assertCount(1, $this->billables());
    }

    /**
     * A final set to Don't Invoice is void; its re-raise fails and is
     * released. When the administrator then has WHMCS invoice the first
     * billable item after all, the charge is live again on its line and
     * nothing is raised again.
     */
    public function testAFinalSetToDontInvoiceAndInvoicedAfterAllIsLiveAgain(): void
    {
        $addon = $this->grownInDecember();
        $this->terminate($addon, '2026-12-20 10:00');
        $billable = $this->desk->billables()[0]['id'];
        $this->db->table('tblbillableitems')->where('id', $billable)->update(['invoiceaction' => 0]);
        $this->desk->beforeBillable = static function (): void {
            throw new \RuntimeException('the PHP process stopped');
        };
        $this->daily('2026-12-21');
        $this->desk->beforeBillable = null;
        $this->at('2026-12-21 09:31');
        $this->cron();
        $finals = $this->rowsOfKind($addon, Charge::KIND_FINAL);
        self::assertSame([ChargeLedger::VOID_NOT_INVOICED, ChargeLedger::VOID_NOT_ADDED], [$finals[0]->voidReason, $finals[1]->voidReason]);

        $this->db->table('tblbillableitems')->where('id', $billable)->update(['invoiceaction' => 1]);
        $this->at('2026-12-21 10:00');
        $invoice = $this->desk->invoiceBillables('2026-12-21');
        self::assertNotNull($invoice);
        $this->create($invoice);

        $final = $this->rowsOfKind($addon, Charge::KIND_FINAL)[0];
        self::assertSame([Charge::STATE_CONFIRMED, $this->desk->lines($invoice)[0]['id']], [$final->state, $final->invoiceItemId]);
        self::assertSame(3, $this->ledger()->slotCharged($addon, '2026-12-03'));
        $this->dailyFromTo('2026-12-22', '2026-12-31');
        self::assertCount(1, $this->billables(), 'the client is asked once');
        self::assertCount(1, $this->desk->lines($invoice));
    }

    /**
     * The invoice of a final is cancelled (the charge is voided at once),
     * and WHMCS invoices the same billable item again before anything
     * re-billed it: the charge is live again on the new line, and nothing is
     * raised again.
     */
    public function testAVoidFinalWhoseBillableItemIsInvoicedAgainBeforeAReBillIsLiveAgain(): void
    {
        $addon = $this->grownInDecember();
        $this->terminate($addon, '2026-12-20 10:00');
        $billable = $this->desk->billables()[0]['id'];
        $this->at('2026-12-21 00:10');
        $first = $this->desk->invoiceBillables('2026-12-21');
        self::assertNotNull($first);
        $this->create($first);
        $this->cancel($first);
        self::assertSame(Charge::STATE_VOID, $this->rowsOfKind($addon, Charge::KIND_FINAL)[0]->state);

        $this->db->table('tblbillableitems')->where('id', $billable)->update(['invoicecount' => 0]);
        $this->at('2026-12-21 08:00');
        $second = $this->desk->invoiceBillables('2026-12-21');
        self::assertNotNull($second);
        $this->create($second);

        $final = $this->rowsOfKind($addon, Charge::KIND_FINAL);
        self::assertCount(1, $final);
        self::assertSame([Charge::STATE_CONFIRMED, null, $this->desk->lines($second)[0]['id']], [$final[0]->state, $final[0]->voidReason, $final[0]->invoiceItemId]);
        self::assertSame(3, $this->ledger()->slotCharged($addon, '2026-12-03'));

        $this->daily('2026-12-22');
        self::assertCount(1, $this->billables(), 'the client is asked once');
        self::assertSame([], $this->differenceDetails(ItemTracker::KIND_CHARGED_TWICE));
    }

    // ---- the cost of the daily run ----

    /**
     * The daily run of a live addon re-checks the charges confirmed within
     * the 13 months the reconciliation re-checks (plan D3.4) and no older
     * ones, and plans it once: its readings are read once.
     */
    public function testTheDailyRunReChecksOnlyTheLastThirteenMonthsAndPlansOnce(): void
    {
        $addon = $this->orderedAddon();
        $b = $this->renewal($addon);
        $this->desk->setStatus($b, 'Paid');
        $this->desk->setNextDue($addon, '2027-01-03');
        $items = array_values(array_column(array_filter($this->desk->lines($b), static fn (array $l): bool => $l['type'] === ''), 'id'));
        self::assertCount(2, $items);

        $this->db->enableQueryLog();
        $this->daily('2027-06-21');
        self::assertSame($items, $this->itemLookups($items), 'within 13 months of their confirmation, the charges are re-checked');
        self::assertCount(1, $this->readingQueries(), 'one planner for the addon');

        $this->db->flushQueryLog();
        $this->daily('2028-01-21');
        self::assertSame([], $this->itemLookups($items), 'confirmed more than 13 months ago');
        $this->db->disableQueryLog();
        self::assertSame([], $this->differenceDetails(CatchUp::KIND_FAILED));
    }

    /** The addon's own invoices are read in one query when it is planned. */
    public function testThePlannerReadsTheAddonsInvoicesInOneQuery(): void
    {
        $addon = $this->orderedAddon();
        $b = $this->renewal($addon);
        $this->desk->setStatus($b, 'Paid');
        $this->at('2026-12-27 00:10');
        $c = $this->desk->invoice('2026-12-27', [['addon' => $addon, 'from' => '2027-01-03', 'to' => '2027-02-02']]);
        $this->desk->setNextDue($addon, '2027-02-03');
        [$whmcs, $ledger, , , , $zone, $clock, $db] = InvoiceCharger::parts();
        $plans = new PlannerSource($whmcs, $ledger, new ReadingStore($db, $zone), new TermsStore($db, $whmcs, $clock), $zone, $clock);
        $row = $whmcs->addon($addon);
        self::assertNotNull($row);

        $this->db->enableQueryLog();
        $planner = $plans->planner($row, InvoiceDesk::CURRENCY);
        $invoiceQueries = array_values(array_filter(
            array_map(static fn (array $q): string => (string) $q['query'], $this->db->getQueryLog()),
            static fn (string $sql): bool => str_contains($sql, 'from "tblinvoices"'),
        ));
        $this->db->disableQueryLog();

        self::assertCount(1, $invoiceQueries);
        self::assertSame(2, $planner->chargedBlocks('2026-12-03'));
        self::assertGreaterThan(0, $c);
    }

    // ---- a deleted addon ----

    public function testADeletedAddonsFinalIsFollowedAndChargedAgainWhenItsInvoiceIsCancelled(): void
    {
        $addon = $this->grownInDecember();
        $this->db->table('tblhostingaddons')->where('id', $addon)->delete();
        $this->at('2026-12-20 10:00');
        FinalCharger::fromWhmcs()->settle($addon, $this->now);

        $this->at('2026-12-21 00:10');
        $invoice = $this->desk->invoiceBillables('2026-12-21');
        self::assertNotNull($invoice);
        $this->create($invoice);
        self::assertSame($this->desk->lines($invoice)[0]['id'], $this->rowsOfKind($addon, Charge::KIND_FINAL)[0]->invoiceItemId);

        $this->cancel($invoice);
        self::assertSame(Charge::STATE_VOID, $this->rowsOfKind($addon, Charge::KIND_FINAL)[0]->state);
        $this->daily('2026-12-22');

        self::assertSame([[self::FINAL_DEC, 1000], [self::FINAL_DEC, 1000]], $this->billables());
        self::assertSame(3, $this->ledger()->slotCharged($addon, '2026-12-03'));
    }

    public function testADeletedAddonsFinalLeftAddingIsConfirmedWithItsBillableItem(): void
    {
        $addon = $this->grownInDecember();
        $this->db->table('tblhostingaddons')->where('id', $addon)->delete();
        $this->at('2026-12-20 10:00');
        FinalCharger::fromWhmcs()->settle($addon, $this->now);
        $billable = $this->desk->billables()[0]['id'];
        // The process stopped after AddBillableItem and before the rows
        // were confirmed.
        $this->db->table('mod_relical_charges')->where('billable_id', $billable)->update(['state' => Charge::STATE_ADDING, 'billable_id' => null, 'confirmed_at' => null]);

        $this->at('2026-12-20 10:31');
        $this->cron();
        $this->daily('2026-12-21');

        $finals = $this->rowsOfKind($addon, Charge::KIND_FINAL);
        self::assertCount(1, $finals);
        self::assertSame([Charge::STATE_CONFIRMED, $billable], [$finals[0]->state, $finals[0]->billableId]);
        self::assertCount(1, $this->billables(), 'raised once');
    }

    // ---- the daily run over ended addons ----

    public function testTheDailyRunLeavesAnAddonSettledLongAgoAlone(): void
    {
        $addon = $this->grownInDecember();
        $this->terminate($addon, '2026-12-20 10:00');
        $this->daily('2026-12-21');

        $this->db->enableQueryLog();
        $this->daily('2027-06-21');
        self::assertNotSame([], $this->readingQueries(), 'within the 13 months the reconciliation re-checks, it is settled again');

        $this->db->flushQueryLog();
        $this->daily('2028-01-21');
        self::assertSame([], $this->readingQueries(), 'settled more than 13 months ago and untouched since');
        $this->db->disableQueryLog();
        self::assertCount(1, $this->billables());
    }

    public function testAFinalVoidedLongAfterTheEndIsChargedAgain(): void
    {
        $addon = $this->grownInDecember();
        $this->terminate($addon, '2026-12-20 10:00');
        $this->at('2026-12-21 00:10');
        $invoice = $this->desk->invoiceBillables('2026-12-21');
        self::assertNotNull($invoice);
        $this->create($invoice);
        $this->daily('2026-12-21');

        $this->at('2028-02-01 10:00');
        $this->cancel($invoice);
        $this->daily('2028-02-02');

        self::assertSame([[self::FINAL_DEC, 1000], [self::FINAL_DEC, 1000]], $this->billables());
        self::assertSame(3, $this->ledger()->slotCharged($addon, '2026-12-03'));
    }

    /**
     * A charge voided while the final was being settled (the renewal is
     * cancelled as the billable item is raised) counts as voided after
     * that settle: the end is settled again even once it is older than the
     * 13 months the reconciliation re-checks.
     */
    public function testAChargeVoidedWhileTheFinalIsSettledIsChargedAgainLater(): void
    {
        $addon = $this->orderedAddon();
        $b = $this->renewal($addon);
        $this->desk->setStatus($b, 'Paid');
        $this->desk->setNextDue($addon, '2027-01-03');
        $this->desk->read($addon, '2026-12-15 03:40', self::THREE);
        $this->desk->beforeBillable = function () use ($b): void {
            $this->desk->beforeBillable = null;
            $this->later('+1 minute');
            $this->cancel($b);
        };

        $this->terminate($addon, '2026-12-20 10:00');
        self::assertSame([[self::FINAL_DEC, 1000]], $this->billables());
        self::assertSame(1, $this->ledger()->slotCharged($addon, '2026-12-03'), 'the renewal\'s advance is void');

        $this->daily('2028-02-02');

        self::assertSame([
            [self::FINAL_DEC, 1000],
            ['Email archiving storage for example.test: additional 200 GB a month used from 03/11/2026 to 20/12/2026', 4000],
        ], $this->billables());
        self::assertSame(3, $this->ledger()->slotCharged($addon, '2026-12-03'));
    }

    // ---- scenes ----

    /** The client now bills in another currency, XTE, at two to one. */
    private function otherCurrency(): void
    {
        $other = WhmcsTables::insert($this->db, 'tblcurrencies', ['code' => 'XTE', 'rate' => '2.00000', 'default' => 0]);
        $this->db->table('tblclients')->where('id', InvoiceDesk::CLIENT)->update(['currency' => $other]);
    }

    /** An invoice of $client carrying a line of type Item, relid $billable; the line's id. */
    private function billableLineFor(int $client, int $billable): int
    {
        $invoice = $this->desk->invoice('2026-12-21', [], 'Unpaid', $client);

        return WhmcsTables::insert($this->db, 'tblinvoiceitems', [
            'invoiceid' => $invoice, 'userid' => $client, 'type' => 'Item', 'relid' => $billable,
            'description' => self::FINAL_DEC, 'amount' => '10.00', 'taxed' => 0, 'duedate' => '2026-12-21', 'paymentmethod' => 'banktransfer',
        ]);
    }

    /**
     * @param list<int> $items
     * @return list<int> the items of $items looked up by id, in order
     */
    private function itemLookups(array $items): array
    {
        $out = [];
        foreach ($this->db->getQueryLog() as $q) {
            $sql = (string) $q['query'];
            $bindings = $q['bindings'];
            if (str_contains($sql, 'from "tblinvoiceitems" where "id" = ?') && isset($bindings[0]) && in_array((int) $bindings[0], $items, true)) {
                $out[(int) $bindings[0]] = true;
            }
        }
        $found = array_keys($out);
        sort($found);

        return $found;
    }

    /** Deletes an invoice and its lines, as an administrator does. */
    private function deleteInvoice(int $invoice): void
    {
        $this->db->table('tblinvoiceitems')->where('invoiceid', $invoice)->delete();
        $this->db->table('tblinvoices')->where('id', $invoice)->delete();
    }

    /** @return list<string> the queries logged that read the stored readings */
    private function readingQueries(): array
    {
        // The status sweep's check that an ended addon has storage at all
        // (a cheap exists) is not a plan.
        return array_values(array_filter(
            array_map(static fn (array $q): string => (string) $q['query'], $this->db->getQueryLog()),
            static fn (string $sql): bool => str_contains($sql, 'from "mod_relical_readings"') && !str_starts_with($sql, 'select exists('),
        ));
    }

    /**
     * Example 1 to 15 December: slot 03/11 topped up and slot 03/12
     * advanced at two blocks by the renewal of 26 November (paid); the
     * archive passes 200 GB on 15 December. With $grow false, the growth
     * is still read on 15 December, but the test plays the days itself.
     */
    private function grownInDecember(bool $grow = true): int
    {
        $addon = $this->orderedAddon();
        $b = $this->renewal($addon);
        self::assertSame([self::ADVANCE_DEC => 2000, self::TOPUP_NOV => 2000], $this->desk->storage($b));
        $this->desk->setStatus($b, 'Paid');
        $this->desk->setNextDue($addon, '2027-01-03');
        $this->desk->read($addon, '2026-12-15 03:40', self::THREE);
        if ($grow) {
            $this->at('2026-12-15 09:00');
        }

        return $addon;
    }

    /**
     * Example 1 with the renewal of 27 December for 03/01-02/02 created and
     * never paid (its advance charges slot 03/01); the archive stays at two
     * blocks.
     */
    private function unpaidFromJanuary(): int
    {
        $addon = $this->orderedAddon();
        $b = $this->renewal($addon);
        $this->desk->setStatus($b, 'Paid');
        $this->desk->setNextDue($addon, '2027-01-03');
        $this->at('2026-12-27 00:10');
        $c = $this->desk->invoice('2026-12-27', [['addon' => $addon, 'from' => '2027-01-03', 'to' => '2027-02-02']]);
        $this->create($c);
        self::assertSame(['Email archiving storage for example.test: 200 GB, 03/01/2027 - 02/02/2027' => 2000], $this->desk->storage($c));

        return $addon;
    }

    /**
     * Example 7's annual addon: advanced at two blocks for 03/12/2026 -
     * 02/12/2027 (twelve slots) by its first invoice, paid.
     */
    private function annualAdvanced(string $domain = 'example.test'): int
    {
        $addon = $this->desk->addon($domain, '2026-12-03', '2026-12-03', 'Annually', recurring: 102000);
        $this->desk->bind($addon, $domain);
        $this->desk->read($addon, '2026-11-04 03:40', self::TWO);
        $this->at('2026-11-05 00:10');
        $first = $this->desk->invoice('2026-11-05', [['addon' => $addon, 'from' => '2026-12-03', 'to' => '2027-12-02', 'amount' => 102000, 'domain' => $domain]]);
        $this->create($first);
        self::assertSame(['Email archiving storage for ' . $domain . ': 200 GB, 03/12/2026 - 02/12/2027' => 24000], $this->desk->storage($first));
        $this->desk->setStatus($first, 'Paid');
        $this->desk->setNextDue($addon, '2027-12-03');

        return $addon;
    }

    /** TerminateAccount at $local hands the addon to the final charger; WHMCS then sets it ended. */
    private function terminate(int $addon, string $local): void
    {
        $this->at($local);
        FinalCharger::fromWhmcs()->settle($addon, $this->now);
        $this->desk->setAddonStatus($addon, 'Terminated', substr($local, 0, 10));
    }

    /** WHMCS's daily cron of $day: DailyCronJob at 09:00. */
    private function daily(string $day): void
    {
        $this->at($day . ' 09:00');
        HookRegistry::fire('DailyCronJob', []);
    }

    private function dailyFromTo(string $from, string $to): void
    {
        for ($day = $from; strcmp($day, $to) <= 0; $day = (new \DateTimeImmutable($day))->modify('+1 day')->format('Y-m-d')) {
            $this->daily($day);
        }
    }

    /** @return list<array{string, int}> every billable item: text and cents */
    private function billables(): array
    {
        return array_map(static fn (array $b): array => [$b['description'], $b['cents']], $this->desk->billables());
    }

    /** @return list<\WHMCS\Module\Server\Relical\Billing\ChargeRow> */
    private function rowsOfKind(int $addon, string $kind): array
    {
        return array_values(array_filter($this->rows($addon), static fn ($r): bool => $r->kind === $kind));
    }

    /** @return array<string, mixed> */
    private function slotRow(int $addon, string $start): array
    {
        $row = $this->db->table('mod_relical_slots')->where('addon_id', $addon)->where('slot_start', $start)->first();
        self::assertNotNull($row, 'slot ' . $start . ' is stored');

        return (array) $row;
    }

    /** @return list<string> */
    private function hookErrors(): array
    {
        return $this->differenceDetails(HookGuard::DIFFERENCE_KIND);
    }
}
