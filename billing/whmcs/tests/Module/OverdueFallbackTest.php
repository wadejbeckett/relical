<?php

declare(strict_types=1);

namespace Relical\Whmcs\Tests\Module;

use Relical\Whmcs\Tests\Stubs\HookRegistry;
use Relical\Whmcs\Tests\Support\WhmcsTables;
use WHMCS\Module\Server\Relical\Lifecycle\IntentStore;
use WHMCS\Module\Server\Relical\Lifecycle\OverdueFallback;

/**
 * The overdue fallback (plan W12b, D4 "Non-payment automation"): once a
 * day it suspends an Active archiving addon whose oldest unpaid invoice is
 * overdue by WHMCS's Suspend Days and terminates one overdue by its
 * Termination Days, each only while WHMCS's own switch for it is on; when
 * such an invoice is paid it makes an addon it suspended Active again. The
 * example automation settings: suspension at 20 days, termination at 84,
 * unsuspension on.
 */
final class OverdueFallbackTest extends LifecycleSceneTestCase
{
    private const DUE = '2026-11-06';

    protected function setUp(): void
    {
        parent::setUp();
        $this->configuration('AutoSuspension', 'on');
        $this->configuration('AutoSuspensionDays', '20');
        $this->configuration('AutoTermination', 'on');
        $this->configuration('AutoTerminationDays', '84');
        $this->configuration('AutoUnsuspend', 'on');
    }

    /** Addon 201 archiving example.test, with an unpaid invoice due on DUE; returns the invoice. */
    private function overdue(): int
    {
        $this->created(201);
        $this->invoice(201, 'Paid', '2026-10-06');

        return $this->invoice(201, 'Unpaid', self::DUE);
    }

    /** The day's automation at 00:10 on the given day. */
    private function dailyOn(string $day): void
    {
        $this->now = new \DateTimeImmutable($day . ' 00:10:00', new \DateTimeZone(self::ZONE));
        $this->dailyCron();
    }

    private function paid(int $invoiceId): void
    {
        $this->setInvoiceStatus($invoiceId, 'Paid');
        self::assertSame([null], HookRegistry::fire('InvoicePaid', ['invoiceid' => $invoiceId]));
    }

    public function testNineteenDaysOverdueIsLeftAlone(): void
    {
        $this->overdue();

        $this->dailyOn('2026-11-25');

        self::assertSame('Active', $this->addonStatus(201));
        self::assertSame([], $this->statusUpdates());
    }

    public function testTwentyDaysOverdueIsSuspendedAndFrozen(): void
    {
        $this->overdue();

        $this->dailyOn('2026-11-26');

        self::assertSame([[201, 'Suspended']], $this->statusUpdates());
        self::assertSame('Suspended', $this->addonStatus(201));
        self::assertSame([IntentStore::FROZEN, IntentStore::REASON_OVERDUE, true], $this->intentState(201));
        $this->cron();
        self::assertTrue($this->record(self::MAIN)['api_frozen']);
        self::assertSame([IntentStore::FROZEN, IntentStore::REASON_OVERDUE, false], $this->intentState(201));

        // The next day finds it Suspended and does nothing again.
        $this->dailyOn('2026-11-27');
        self::assertCount(1, $this->statusUpdates());
    }

    public function testEightyFourDaysOverdueIsTerminatedEndedAndItsFinalPlanned(): void
    {
        $this->overdue();
        $this->dailyOn('2026-11-26');
        $this->cron();

        $this->dailyOn('2027-01-29');

        self::assertSame([[201, 'Suspended'], [201, 'Terminated']], $this->statusUpdates());
        self::assertSame('Terminated', $this->addonStatus(201));
        self::assertSame([IntentStore::ENDED, IntentStore::REASON_OVERDUE, true], $this->intentState(201));
        self::assertSame([201], array_values(array_unique($this->finals->addons())));
        self::assertSame('2027-01-29 00:10:00', $this->finals->settled[0][1]);
        $this->cron();
        self::assertSame('ended', $this->record(self::MAIN)['api']);
    }

    public function testEightyThreeDaysOverdueIsNotTerminated(): void
    {
        $this->overdue();
        $this->dailyOn('2026-11-26');

        $this->dailyOn('2027-01-28');

        self::assertSame([[201, 'Suspended']], $this->statusUpdates());
    }

    public function testPayingTheOverdueInvoiceUnsuspendsAnAddonTheFallbackSuspended(): void
    {
        $invoice = $this->overdue();
        $this->dailyOn('2026-11-26');
        $this->cron();
        $this->later('+3 hours');

        $this->paid($invoice);

        self::assertSame([[201, 'Suspended'], [201, 'Active']], $this->statusUpdates());
        self::assertSame('Active', $this->addonStatus(201));
        self::assertSame([IntentStore::ON, IntentStore::REASON_STATUS, true], $this->intentState(201));
        $this->cron();
        self::assertFalse($this->record(self::MAIN)['api_frozen']);
    }

    public function testAnotherOverdueInvoiceKeepsTheAddonSuspended(): void
    {
        $this->created(201);
        $older = $this->invoice(201, 'Unpaid', '2026-10-06');
        $newer = $this->invoice(201, 'Unpaid', self::DUE);
        $this->dailyOn('2026-11-26');
        self::assertSame('Suspended', $this->addonStatus(201));

        // The newer invoice is 20 days overdue as well.
        $this->paid($older);

        self::assertSame('Suspended', $this->addonStatus(201));
        $this->paid($newer);
        self::assertSame('Active', $this->addonStatus(201));
    }

    public function testAnAddonWhmcsAlreadySuspendedIsNotSuspendedTwiceNorUnsuspendedByTheFallback(): void
    {
        $invoice = $this->overdue();
        // WHMCS's own cron suspended it at 20 days.
        $this->now = new \DateTimeImmutable('2026-11-26 00:05:00', new \DateTimeZone(self::ZONE));
        self::assertSame('success', $this->call('SuspendAccount', 201));

        $this->dailyOn('2026-11-26');

        self::assertSame([], $this->statusUpdates());
        self::assertSame([IntentStore::FROZEN, IntentStore::REASON_STATUS, false], $this->intentState(201));

        $this->paid($invoice);
        self::assertSame([], $this->statusUpdates(), 'WHMCS unsuspends what it suspended');
        self::assertSame('Suspended', $this->addonStatus(201));
    }

    public function testAnAddonWhmcsAlreadyTerminatedIsLeftAlone(): void
    {
        $this->overdue();
        $this->now = new \DateTimeImmutable('2027-01-29 00:05:00', new \DateTimeZone(self::ZONE));
        self::assertSame('success', $this->call('TerminateAccount', 201));
        $settled = count($this->finals->settled);

        $this->dailyOn('2027-01-29');

        self::assertSame([], $this->statusUpdates());
        self::assertSame([IntentStore::ENDED, IntentStore::REASON_STATUS, false], $this->intentState(201));
        self::assertGreaterThanOrEqual($settled, count($this->finals->settled));
    }

    /** @return iterable<string, array{string, string}> */
    public static function switchedOff(): iterable
    {
        yield 'the module\'s fallback' => ['setting', 'overdue_fallback'];
        yield 'WHMCS\'s suspension' => ['configuration', 'AutoSuspension'];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('switchedOff')]
    public function testNothingIsSuspendedWithTheAutomationSwitchedOff(string $where, string $name): void
    {
        $this->overdue();
        $where === 'setting' ? $this->setting($name, '') : $this->configuration($name, '');

        $this->dailyOn('2026-11-26');

        self::assertSame([], $this->statusUpdates());
        self::assertSame('Active', $this->addonStatus(201));
        self::assertSame([IntentStore::ON, false], [$this->intent(201)?->desired, $this->intent(201)?->isOpen()]);
    }

    public function testNothingIsTerminatedWithWhmcsTerminationSwitchedOff(): void
    {
        $this->overdue();
        $this->configuration('AutoTermination', '');
        $this->dailyOn('2026-11-26');

        $this->dailyOn('2027-02-26');

        self::assertSame([[201, 'Suspended']], $this->statusUpdates());
        self::assertSame([], $this->finals->settled);
    }

    public function testNothingIsUnsuspendedWithWhmcsUnsuspensionSwitchedOff(): void
    {
        $invoice = $this->overdue();
        $this->dailyOn('2026-11-26');
        $this->configuration('AutoUnsuspend', '');

        $this->paid($invoice);
        $this->dailyOn('2026-11-27');

        self::assertSame('Suspended', $this->addonStatus(201));
        self::assertSame([[201, 'Suspended']], $this->statusUpdates());
    }

    public function testAnUnsuspensionWhmcsRefusesIsTriedAgainByTheNextDailyRun(): void
    {
        $invoice = $this->overdue();
        $this->dailyOn('2026-11-26');
        $this->cron();
        $this->later('+3 hours');
        $this->updateFails[201] = 'temporary';

        $this->paid($invoice);

        self::assertSame('Suspended', $this->addonStatus(201));
        self::assertContains('5:paid-not-unsuspended', $this->differences(201));

        $this->dailyOn('2026-11-27');

        self::assertSame('Active', $this->addonStatus(201));
        self::assertSame([[201, 'Suspended'], [201, 'Active'], [201, 'Active']], $this->statusUpdates());
        self::assertSame([IntentStore::ON, IntentStore::REASON_STATUS, true], $this->intentState(201));
        $this->cron();
        self::assertFalse($this->record(self::MAIN)['api_frozen']);
    }

    public function testAPaymentWithNoInvoicePaidHookIsFoundByTheNextDailyRun(): void
    {
        $invoice = $this->overdue();
        $this->dailyOn('2026-11-26');
        $this->cron();
        // Paid between the run's overdue check and its suspension, or the
        // hook failed: WHMCS has the invoice Paid and fired nothing here.
        $this->setInvoiceStatus($invoice, 'Paid');

        $this->dailyOn('2026-11-27');

        self::assertSame('Active', $this->addonStatus(201));
        $this->cron();
        self::assertFalse($this->record(self::MAIN)['api_frozen']);
        $this->dailyOn('2026-11-28');
        self::assertSame([[201, 'Suspended'], [201, 'Active']], $this->statusUpdates());
    }

    public function testASuspensionTheFallbackMadeIsLiftedOnPaymentAfterTheFallbackIsSwitchedOff(): void
    {
        $invoice = $this->overdue();
        $this->dailyOn('2026-11-26');
        $this->setting('overdue_fallback', '');

        $this->paid($invoice);

        self::assertSame('Active', $this->addonStatus(201));
        self::assertSame([[201, 'Suspended'], [201, 'Active']], $this->statusUpdates());
    }

    public function testASuspensionTheFallbackMadeIsLiftedByTheDailyRunAfterTheFallbackIsSwitchedOff(): void
    {
        $invoice = $this->overdue();
        $this->dailyOn('2026-11-26');
        $this->setting('overdue_fallback', '');
        $this->setInvoiceStatus($invoice, 'Paid');

        $this->dailyOn('2026-11-27');

        self::assertSame('Active', $this->addonStatus(201));
    }

    public function testAnUnpaidSuspendedAddonIsNotLiftedByTheDailyRun(): void
    {
        $this->overdue();
        $this->dailyOn('2026-11-26');

        $this->dailyOn('2026-11-27');
        $this->dailyOn('2026-12-20');

        self::assertSame('Suspended', $this->addonStatus(201));
        self::assertSame([[201, 'Suspended']], $this->statusUpdates());
    }

    public function testAPaidAddonOutsideTheScopeGuardIsNotUnsuspended(): void
    {
        $invoice = $this->overdue();
        $this->dailyOn('2026-11-26');
        self::assertSame('Suspended', $this->addonStatus(201));
        $this->setting('scope_client_ids', '999');

        $this->paid($invoice);
        $this->dailyOn('2026-11-27');

        self::assertSame('Suspended', $this->addonStatus(201));
        self::assertSame([[201, 'Suspended']], $this->statusUpdates());
    }

    public function testAPaidAddonOfAnotherModuleIsNotUnsuspended(): void
    {
        $other = WhmcsTables::insert($this->db, 'tbladdons', ['name' => 'Backups', 'billingcycle' => 'recurring', 'type' => 'other', 'module' => '']);
        $this->addon(205, ['addonid' => $other, 'status' => 'Suspended']);
        $invoice = $this->invoice(205, 'Unpaid', self::DUE);
        (new IntentStore($this->db))->record(205, IntentStore::FROZEN, IntentStore::REASON_OVERDUE);

        $this->paid($invoice);
        $this->dailyOn('2026-11-27');

        self::assertSame('Suspended', $this->addonStatus(205));
        self::assertSame([], $this->statusUpdates());
    }

    public function testAnAddonOutsideTheScopeGuardIsLeftAlone(): void
    {
        $this->overdue();
        $this->setting('scope_client_ids', '999');

        $this->dailyOn('2026-11-26');

        self::assertSame([], $this->statusUpdates());
        self::assertSame('Active', $this->addonStatus(201));
    }

    public function testAScopeThatCannotBeReadStopsTheFallback(): void
    {
        $this->overdue();
        $this->setting('scope_client_ids', '301, a test client');

        $this->dailyOn('2026-11-26');

        self::assertSame([], $this->statusUpdates());
    }

    /**
     * WHMCS's invoice statuses that are still owed besides Unpaid.
     *
     * @return iterable<string, array{string}>
     */
    public static function stillOwed(): iterable
    {
        yield 'Collections' => ['Collections'];
        yield 'Payment Pending' => ['Payment Pending'];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('stillOwed')]
    public function testAStillOwedInvoiceIsSuspendedAtSuspendDaysAndTerminatedAtTerminationDays(string $status): void
    {
        $invoice = $this->overdue();
        $this->setInvoiceStatus($invoice, $status);

        $this->dailyOn('2026-11-26');
        self::assertSame([[201, 'Suspended']], $this->statusUpdates());
        $this->dailyOn('2027-01-29');

        self::assertSame([[201, 'Suspended'], [201, 'Terminated']], $this->statusUpdates());
        self::assertSame([IntentStore::ENDED, IntentStore::REASON_OVERDUE, true], $this->intentState(201));
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('stillOwed')]
    public function testAnOverdueInvoiceMovedToAStillOwedStatusKeepsTheAddonSuspendedUntilItIsTerminated(string $status): void
    {
        $invoice = $this->overdue();
        $this->dailyOn('2026-11-26');
        $this->cron();
        $this->setInvoiceStatus($invoice, $status);

        $this->dailyOn('2026-11-27');
        $this->cron();

        self::assertSame('Suspended', $this->addonStatus(201));
        self::assertSame([IntentStore::FROZEN, IntentStore::REASON_OVERDUE, false], $this->intentState(201));
        self::assertTrue($this->record(self::MAIN)['api_frozen']);
        $this->dailyOn('2027-01-29');
        $this->cron();
        self::assertSame([[201, 'Suspended'], [201, 'Terminated']], $this->statusUpdates());
        self::assertSame('ended', $this->record(self::MAIN)['api']);
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('stillOwed')]
    public function testPayingANewerInvoiceLeavesTheAddonSuspendedWhileAStillOwedOneIsOverdue(string $status): void
    {
        $older = $this->overdue();
        $this->dailyOn('2026-11-26');
        $newer = $this->invoice(201, 'Unpaid', '2026-12-06');
        $this->setInvoiceStatus($older, $status);
        $this->later('+3 hours');

        $this->paid($newer);

        self::assertSame('Suspended', $this->addonStatus(201));
        self::assertSame([[201, 'Suspended']], $this->statusUpdates());
    }

    public function testACancelledLineOrAnInvoiceNoLongerUnpaidIsNotOverdue(): void
    {
        $this->created(201);
        $this->invoice(201, 'Unpaid', '2026-10-01', true);
        $this->invoice(201, 'Cancelled', '2026-10-02');
        $this->invoice(201, 'Refunded', '2026-10-03');

        $this->dailyOn('2026-11-26');

        self::assertSame([], $this->statusUpdates());
    }

    public function testASuspendDaysSettingThatIsNotANumberIsListedAndNothingIsDone(): void
    {
        $this->overdue();
        $this->configuration('AutoSuspensionDays', 'twenty');

        $this->dailyOn('2026-11-26');

        self::assertSame([], $this->statusUpdates());
        self::assertContains('11:automation-setting', array_map(
            static fn (object $r): string => $r->group . ':' . $r->kind,
            $this->db->table('mod_relical_differences')->get()->all()
        ));
    }

    public function testAStatusUpdateWhmcsRefusesIsListedAndTriedAgainTheNextDay(): void
    {
        $this->overdue();
        $this->updateFails[201] = 'Addon ID Not Found';

        $this->dailyOn('2026-11-26');

        self::assertSame('Active', $this->addonStatus(201));
        self::assertContains('5:overdue-not-suspended', $this->differences(201));
        $this->cron();
        self::assertFalse($this->record(self::MAIN)['api_frozen'], 'frozen while WHMCS keeps the addon Active');

        $this->dailyOn('2026-11-27');
        self::assertSame('Suspended', $this->addonStatus(201));
    }

    /** @return iterable<string, array{string}> */
    public static function zeroDays(): iterable
    {
        yield 'Suspend Days 0' => ['AutoSuspensionDays'];
        yield 'Termination Days 0' => ['AutoTerminationDays'];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('zeroDays')]
    public function testAnInvoiceNotYetDueIsNotOverdueAtZeroDays(string $setting): void
    {
        // WHMCS creates the invoice days before it is due; nothing is owed
        // until the due date, so nothing is suspended or terminated.
        $this->overdue();
        $this->configuration($setting, '0');

        $this->dailyOn('2026-10-23');
        $this->dailyOn('2026-11-05');

        self::assertSame('Active', $this->addonStatus(201));
        self::assertSame([], $this->statusUpdates());
        self::assertSame([], $this->finals->settled);
        self::assertSame([IntentStore::ON, false], [$this->intent(201)?->desired, $this->intent(201)?->isOpen()]);
    }

    public function testSuspendDaysZeroSuspendsOnTheDueDate(): void
    {
        $this->overdue();
        $this->configuration('AutoSuspensionDays', '0');

        $this->dailyOn(self::DUE);

        self::assertSame([[201, 'Suspended']], $this->statusUpdates());
        self::assertSame([IntentStore::FROZEN, IntentStore::REASON_OVERDUE, true], $this->intentState(201));
    }

    public function testPayingTheOverdueInvoiceLiftsTheSuspensionWhileANewerInvoiceIsNotYetDue(): void
    {
        $invoice = $this->overdue();
        $this->configuration('AutoSuspensionDays', '0');
        $this->dailyOn(self::DUE);
        self::assertSame('Suspended', $this->addonStatus(201));
        // Next month's invoice, created before its due date, is unpaid.
        $this->invoice(201, 'Unpaid', '2026-12-06');
        $this->now = new \DateTimeImmutable('2026-11-08 09:00:00', new \DateTimeZone(self::ZONE));

        $this->paid($invoice);

        self::assertSame('Active', $this->addonStatus(201));
        self::assertSame([[201, 'Suspended'], [201, 'Active']], $this->statusUpdates());
    }

    public function testTheDailyRunLiftsAPaidSuspensionWhileANewerInvoiceIsNotYetDue(): void
    {
        $invoice = $this->overdue();
        $this->configuration('AutoSuspensionDays', '0');
        $this->dailyOn(self::DUE);
        $this->invoice(201, 'Unpaid', '2026-12-06');
        $this->setInvoiceStatus($invoice, 'Paid');

        $this->dailyOn('2026-11-08');

        self::assertSame('Active', $this->addonStatus(201));
        self::assertSame([[201, 'Suspended'], [201, 'Active']], $this->statusUpdates());
    }

    public function testATerminationWhmcsRefusesKeepsTheSuspensionLiftableOnPayment(): void
    {
        $invoice = $this->overdue();
        $this->dailyOn('2026-11-26');
        $this->cron();
        $this->updateFails[201] = 'temporary';

        $this->dailyOn('2027-01-29');

        self::assertSame('Suspended', $this->addonStatus(201));
        self::assertContains('5:overdue-not-terminated', $this->differences(201));
        self::assertSame([IntentStore::FROZEN, IntentStore::REASON_OVERDUE], array_slice($this->intentState(201) ?? [], 0, 2));
        $this->cron();
        $this->later('+3 hours');

        $this->paid($invoice);

        self::assertSame('Active', $this->addonStatus(201));
        self::assertSame([[201, 'Suspended'], [201, 'Terminated'], [201, 'Active']], $this->statusUpdates());
        self::assertSame([IntentStore::ON, IntentStore::REASON_STATUS, true], $this->intentState(201));
        $this->cron();
        self::assertFalse($this->record(self::MAIN)['api_frozen']);
    }

    public function testATerminationWhmcsRefusesIsLiftedByTheDailyRunOncePaid(): void
    {
        $invoice = $this->overdue();
        $this->dailyOn('2026-11-26');
        $this->updateFails[201] = 'temporary';
        $this->dailyOn('2027-01-29');
        $this->setInvoiceStatus($invoice, 'Paid');

        $this->dailyOn('2027-01-30');

        self::assertSame('Active', $this->addonStatus(201));
        self::assertSame([IntentStore::ON, IntentStore::REASON_STATUS, true], $this->intentState(201));
    }

    public function testASuspensionWhmcsRefusesKeepsTheEarlierReason(): void
    {
        $this->overdue();
        $this->db->table('mod_relical_intents')->where('addon_id', 201)->update(['reason' => IntentStore::REASON_CHOSEN]);
        $this->updateFails[201] = 'temporary';

        $this->dailyOn('2026-11-26');

        self::assertSame('Active', $this->addonStatus(201));
        self::assertSame([IntentStore::ON, IntentStore::REASON_CHOSEN], array_slice($this->intentState(201) ?? [], 0, 2));
    }

    /**
     * WHMCS's statuses for an invoice that is no longer due but was not
     * paid either.
     *
     * @return iterable<string, array{string}>
     */
    public static function closedUnpaid(): iterable
    {
        yield 'Cancelled' => ['Cancelled'];
        yield 'Refunded' => ['Refunded'];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('closedUnpaid')]
    public function testAnOverdueInvoiceClosedWithoutPaymentKeepsTheSuspensionUntilTermination(string $status): void
    {
        $invoice = $this->overdue();
        $this->dailyOn('2026-11-26');
        $this->cron();
        $this->setInvoiceStatus($invoice, $status);

        $this->dailyOn('2026-11-27');
        $this->cron();

        self::assertSame('Suspended', $this->addonStatus(201));
        self::assertSame([IntentStore::FROZEN, IntentStore::REASON_OVERDUE, false], $this->intentState(201));
        self::assertTrue($this->record(self::MAIN)['api_frozen']);
        $this->dailyOn('2027-01-29');
        $this->cron();
        self::assertSame([[201, 'Suspended'], [201, 'Terminated']], $this->statusUpdates());
        self::assertSame('ended', $this->record(self::MAIN)['api']);
    }

    public function testAnInvoiceCancelledBeforeTheSuspensionDoesNotHoldItOncePaid(): void
    {
        $this->created(201);
        $this->invoice(201, 'Cancelled', '2026-10-01');
        $invoice = $this->invoice(201, 'Unpaid', self::DUE);
        $this->dailyOn('2026-11-26');
        $this->later('+3 hours');

        $this->paid($invoice);

        self::assertSame('Active', $this->addonStatus(201));
    }

    public function testAnAddonMadeActiveByHandAfterItsInvoiceIsCancelledIsNotSuspendedAgain(): void
    {
        $invoice = $this->overdue();
        $this->dailyOn('2026-11-26');
        $this->setInvoiceStatus($invoice, 'Cancelled');
        $this->setStatus(201, 'Active');
        $this->addonHook('AddonUnsuspended', 201);

        $this->dailyOn('2026-11-27');
        $this->dailyOn('2027-01-29');

        self::assertSame('Active', $this->addonStatus(201));
        self::assertSame([[201, 'Suspended']], $this->statusUpdates());
    }

    public function testTheFallbackIsBuiltFromWhmcs(): void
    {
        self::assertInstanceOf(OverdueFallback::class, OverdueFallback::fromWhmcs());
    }
}
