<?php

declare(strict_types=1);

namespace Relical\Whmcs\Tests\Module;

use Relical\Whmcs\Tests\Stubs\LocalApi;
use Relical\Whmcs\Tests\Support\FakeRelicalPlesk;
use WHMCS\Module\Server\Relical\Api\ControlClient;
use WHMCS\Module\Server\Relical\Api\Credentials;
use WHMCS\Module\Server\Relical\Lifecycle\Converger;
use WHMCS\Module\Server\Relical\Lifecycle\IntentStore;
use WHMCS\Module\Server\Relical\Text\AdminText;
use WHMCS\Module\Server\Relical\Whmcs\BindingRow;

/**
 * The converger (plan W12b, D4 "When Plesk is unreachable"): every
 * AfterCronJob it sends each open intent that is due, after reading the
 * addon again, so Plesk follows WHMCS's status within the hour whatever
 * changed it; it runs the create of a Pending addon whose chosen domain's
 * order is paid or whose recovery is paid, then makes the addon Active; it
 * mails an intent left unapplied for an hour, then once a day.
 */
final class ConvergerTest extends LifecycleSceneTestCase
{
    private function store(): IntentStore
    {
        return new IntentStore($this->db, fn (): \DateTimeImmutable => $this->now);
    }

    /** Addons 201 (example.test) and 202 (shop.example.test) created and Active. */
    private function twoArchived(): void
    {
        $this->created(201);
        $this->addon(202);
        $this->chosen(202, self::SHOP, 23, 'shop.example.test');
        $this->created(202);
    }

    public function testUnreachableThenReachable(): void
    {
        $this->twoArchived();
        $this->setStatus(201, 'Suspended');
        $this->setStatus(202, 'Suspended');
        $this->addonHook('AddonSuspended', 201);
        $this->addonHook('AddonSuspended', 202);
        self::assertSame([IntentStore::FROZEN, IntentStore::REASON_STATUS, true], $this->intentState(201));
        $before = count($this->operations());

        // Plesk is away for one call: it costs the timeout, the breaker
        // skips the second addon's call (which Plesk would have answered),
        // and both stay open with their back-off.
        $this->fake->failNext(FakeRelicalPlesk::FAULT_TIMEOUT);
        $this->cron();

        self::assertSame([], $this->operationsSince($before), 'the breaker let a second call through');
        self::assertFalse($this->record(self::SHOP)['api_frozen'], 'the breaker let a second call through');
        foreach ([201, 202] as $id) {
            $intent = $this->intent($id);
            self::assertNotNull($intent);
            self::assertSame([IntentStore::FROZEN, true, 1], [$intent->desired, $intent->isOpen(), $intent->attempts]);
            self::assertEquals($this->now->modify('+5 minutes'), $intent->nextAt);
            self::assertContains('10:intent-not-applied', $this->differences($id));
        }
        self::assertFalse($this->record(self::MAIN)['api_frozen']);

        // Not due yet: nothing is sent.
        $this->later('+2 minutes');
        $before = count($this->operations());
        $this->cron();
        self::assertSame([], $this->operationsSince($before));

        // Plesk is back: every addon converges in one run.
        $this->later('+3 minutes');
        $this->cron();
        self::assertSame(['archive-freeze', 'archive-freeze'], $this->operationsSince($before));
        self::assertTrue($this->record(self::MAIN)['api_frozen']);
        self::assertTrue($this->record(self::SHOP)['api_frozen']);
        self::assertSame([IntentStore::FROZEN, IntentStore::REASON_STATUS, false], $this->intentState(201));
        self::assertSame([IntentStore::FROZEN, IntentStore::REASON_STATUS, false], $this->intentState(202));

        // Confirmed: the next run sends nothing.
        $before = count($this->operations());
        $this->later('+1 hour');
        $this->cron();
        self::assertSame([], $this->operationsSince($before));
        $this->assertNoKeyLeaked();
    }

    public function testOnceAServerAnswersEveryOpenIntentOnItIsSentInThatRun(): void
    {
        $this->twoArchived();
        $store = $this->store();
        // 202 failed three times (next try in an hour), 201 once (in five
        // minutes): when 201's try reaches Plesk, 202 does not wait.
        $this->setStatus(202, 'Suspended');
        $intent = $store->follow(202, 'Suspended');
        self::assertNotNull($intent);
        foreach ([1, 2, 3] as $ignored) {
            $store->failed($intent, 'Plesk could not be reached');
        }
        $this->setStatus(201, 'Suspended');
        $first = $store->follow(201, 'Suspended');
        self::assertNotNull($first);
        $store->failed($first, 'Plesk could not be reached');
        $this->later('+6 minutes');
        $before = count($this->operations());

        $this->cron();

        self::assertSame(['archive-freeze', 'archive-freeze'], $this->operationsSince($before));
        self::assertFalse($this->intent(201)?->isOpen());
        self::assertFalse($this->intent(202)?->isOpen());
    }

    public function testPaymentArrivingWhileAFreezeIsPendingReplacesTheFreeze(): void
    {
        $this->created(201);
        $this->fake->failNext(FakeRelicalPlesk::FAULT_TIMEOUT);
        self::assertSame('success', $this->call('SuspendAccount', 201));
        self::assertSame([IntentStore::FROZEN, IntentStore::REASON_STATUS, true], $this->intentState(201));
        // The overdue invoice is paid and WHMCS sets the addon Active again,
        // with no module call reaching Plesk.
        $this->setStatus(201, 'Active');
        $this->later('+5 minutes');
        $before = count($this->operations());

        $this->cron();

        self::assertNotContains('archive-freeze', $this->operationsSince($before), 'a freeze was sent from a stale intent');
        self::assertFalse($this->record(self::MAIN)['api_frozen']);
        self::assertSame([IntentStore::ON, IntentStore::REASON_STATUS, false], $this->intentState(201));
    }

    public function testOverriddenIsReportedAndNotRetriedForEver(): void
    {
        $this->created(201);
        $this->fake->setAdminSwitch(self::MAIN, 'on');
        $this->setStatus(201, 'Suspended');
        $this->addonHook('AddonSuspended', 201);

        $this->cron();

        self::assertSame([IntentStore::FROZEN, IntentStore::REASON_STATUS, false], $this->intentState(201));
        self::assertContains('7:overridden', $this->differences(201));
        $before = count($this->operations());
        foreach (['+5 minutes', '+1 hour', '+1 day'] as $step) {
            $this->later($step);
            $this->cron();
        }
        self::assertSame([], $this->operationsSince($before), 'the administrator\'s switch is fought');
    }

    public function testAChosenPendingAddonWithAPaidOrderInvoiceIsCreatedAndActive(): void
    {
        $this->addon(202);
        $this->chosen(202, self::SHOP, 23, 'shop.example.test');
        $order = $this->invoice(202, 'Unpaid', '2026-11-06');

        // Unpaid: nothing is switched on.
        $this->cron();
        self::assertSame([], $this->operations());
        self::assertSame('Pending', $this->addonStatus(202));
        self::assertNull($this->intent(202));

        $this->setInvoiceStatus($order, 'Paid');
        $this->cron();

        self::assertSame('on', $this->record(self::SHOP)['api']);
        self::assertSame(BindingRow::BOUND, $this->repo->binding(202)?->state);
        self::assertSame([[202, 'Active']], $this->statusUpdates());
        self::assertSame('Active', $this->addonStatus(202));
        self::assertSame([IntentStore::ON, IntentStore::REASON_CHOSEN, false], $this->intentState(202));
        self::assertSame(1, $this->db->table('mod_relical_readings')->where('addon_id', 202)->count());
        self::assertSame([], $this->mails());

        $before = count($this->operations());
        $this->later('+10 minutes');
        $this->cron();
        self::assertSame([], $this->operationsSince($before));
        self::assertCount(1, $this->statusUpdates());
    }

    public function testAnOrderInvoiceNoLongerPaidStopsTheCreateItsPaymentOwed(): void
    {
        $this->addon(202);
        $this->chosen(202, self::SHOP, 23, 'shop.example.test');
        $order = $this->invoice(202, 'Paid', '2026-11-06');
        $this->fake->failNext(FakeRelicalPlesk::FAULT_TIMEOUT);
        $this->cron();
        self::assertSame([IntentStore::ON, IntentStore::REASON_CHOSEN, true], $this->intentState(202));
        $before = count($this->operations());

        // The payment is reversed before the next try: the create is no
        // longer owed, so the intent is closed and the addon listed.
        $this->setInvoiceStatus($order, 'Unpaid');
        $this->later('+5 minutes');
        $this->cron();

        self::assertSame([], $this->operationsSince($before));
        self::assertSame('Pending', $this->addonStatus(202));
        self::assertSame(BindingRow::CHOSEN, $this->repo->binding(202)?->state);
        self::assertSame([IntentStore::ON, IntentStore::REASON_CHOSEN, false], $this->intentState(202));
        self::assertContains('2:create-not-owed', $this->differences(202));

        // Paid again: the create is owed again and runs.
        $this->later('+1 hour');
        $this->setInvoiceStatus($order, 'Paid');
        $this->cron();
        self::assertSame('on', $this->record(self::SHOP)['api']);
        self::assertSame('Active', $this->addonStatus(202));
    }

    public function testACreateNoLongerOwedIsNotMailedDayAfterDay(): void
    {
        $this->addon(202, ['nextduedate' => '2026-11-06']);
        $this->chosen(202, self::SHOP, 23, 'shop.example.test');
        $order = $this->invoice(202, 'Paid', '2026-11-06');
        $this->configuration('AutoSuspensionDays', '20');
        $this->fake->failNext(FakeRelicalPlesk::FAULT_TIMEOUT);
        $this->cron();
        $this->setInvoiceStatus($order, 'Unpaid');

        // Forty days of hourly cron calls and daily automation: the sweep
        // releases the choice once the order is overdue.
        $start = $this->now;
        while ($this->now < $start->modify('+40 days')) {
            if ($this->now->format('H') === '00') {
                $this->dailyCron();
            }
            $this->cron();
            $this->later('+1 hour');
        }

        // The converger mails nothing; the daily reconciliation's own mail
        // is the one administrators get each day.
        self::assertSame([], array_values(array_filter(
            $this->mails(),
            static fn (string $subject): bool => !str_starts_with($subject, AdminText::SUBJECT)
        )));
        self::assertFalse($this->intent(202)?->isOpen());
        self::assertSame('Pending', $this->addonStatus(202));
    }

    public function testAnOpenIntentOutsideTheScopeIsClosedAndNotMailed(): void
    {
        $this->addon(201);
        $this->setStatus(201, 'Active');
        $this->addonHook('AddonActivated', 201);
        self::assertSame([IntentStore::ON, IntentStore::REASON_STATUS, true], $this->intentState(201));
        $this->setting('scope_client_ids', '999');

        $start = $this->now;
        while ($this->now < $start->modify('+2 days')) {
            $this->cron();
            $this->later('+1 hour');
        }

        self::assertSame([], $this->operations());
        self::assertSame([], $this->mails());
        self::assertSame([IntentStore::ON, IntentStore::REASON_STATUS, false], $this->intentState(201));
        self::assertContains('11:out-of-scope', $this->differences(201));
        self::assertCount(1, array_filter($this->differences(201), static fn (string $d): bool => $d === '11:out-of-scope'));
    }

    public function testAnAddonOutsideTheScopeWhoseArchiveEndedIsClosedAndNotMailed(): void
    {
        $this->created(201);
        self::assertSame('success', $this->call('TerminateAccount', 201));
        $this->cron();
        self::assertSame(BindingRow::ENDED, $this->repo->binding(201)?->state);
        self::assertSame('ended', $this->record(self::MAIN)['api']);
        $this->setting('scope_client_ids', '999');
        $this->setStatus(201, 'Active');
        $this->addonHook('AddonActivated', 201);
        $before = count($this->operations());
        $mails = count($this->mails());

        $start = $this->now;
        while ($this->now < $start->modify('+2 days')) {
            $this->cron();
            $this->later('+1 hour');
        }

        self::assertSame([], $this->operationsSince($before));
        self::assertSame([], array_slice($this->mails(), $mails));
        self::assertSame([IntentStore::ON, IntentStore::REASON_STATUS, false], $this->intentState(201));
        self::assertCount(1, array_filter($this->differences(201), static fn (string $d): bool => $d === '11:out-of-scope'));
        self::assertSame('ended', $this->record(self::MAIN)['api']);
    }

    public function testAPendingStatusSetByHandAfterTheConvergerActivatedTheAddonStands(): void
    {
        $this->addon(202);
        $this->chosen(202, self::SHOP, 23, 'shop.example.test');
        $this->invoice(202, 'Paid', '2026-11-06');
        $this->cron();
        self::assertSame('Active', $this->addonStatus(202));

        $this->setStatus(202, 'Pending');
        $this->later('+10 minutes');
        $this->cron();
        $this->later('+1 day');
        $this->cron();

        self::assertSame('Pending', $this->addonStatus(202));
        self::assertSame([[202, 'Active']], $this->statusUpdates());
    }

    public function testAPendingStatusSetByHandAfterWhmcsOwnCreateStands(): void
    {
        $this->created(201);
        self::assertSame([IntentStore::ON, IntentStore::REASON_STATUS, false], $this->intentState(201));

        $this->setStatus(201, 'Pending');
        $this->cron();

        self::assertSame('Pending', $this->addonStatus(201));
        self::assertSame([], $this->statusUpdates());
    }

    public function testAPendingStatusSetByHandAfterARetriedActivationStands(): void
    {
        $this->addon(202);
        $this->chosen(202, self::SHOP, 23, 'shop.example.test');
        $this->invoice(202, 'Paid', '2026-11-06');
        $this->updateFails[202] = 'Addon ID Not Found';
        $this->cron();
        $this->later('+5 minutes');
        $this->cron();
        self::assertSame('Active', $this->addonStatus(202));

        $this->setStatus(202, 'Pending');
        $this->later('+5 minutes');
        $this->cron();

        self::assertSame('Pending', $this->addonStatus(202));
        self::assertSame([[202, 'Active'], [202, 'Active']], $this->statusUpdates());
    }

    public function testAChosenPendingAddonOutsideTheScopeIsNotCreated(): void
    {
        $this->setting('scope_client_ids', '999');
        $this->addon(202);
        $this->chosen(202, self::SHOP, 23, 'shop.example.test');
        $this->invoice(202, 'Paid', '2026-11-06');

        $this->cron();

        self::assertSame([], $this->operations());
        self::assertSame([], $this->statusUpdates());
        self::assertNull($this->intent(202));
    }

    public function testTheCreateAFailedCreateLeftIsRunAgainAndTheAddonMadeActive(): void
    {
        $this->fake->setClientMayDomainOff('17', true);
        $this->fake->setClientOff(self::MAIN, true);
        $this->addon(201);
        self::assertNotSame('success', $this->call('CreateAccount', 201));
        self::assertSame([IntentStore::ON, IntentStore::REASON_CHOSEN, true], $this->intentState(201));
        $mails = count($this->mails());

        // Still switched off by the client: the create fails again, quietly.
        $this->cron();
        self::assertSame('Pending', $this->addonStatus(201));
        self::assertSame(1, $this->intent(201)?->attempts);
        self::assertCount($mails, $this->mails(), 'a mail for every cron retry');

        // The client switches archiving on in Plesk.
        $this->fake->setClientOff(self::MAIN, false);
        $this->later('+5 minutes');
        $this->cron();

        self::assertSame('Active', $this->addonStatus(201));
        self::assertSame([[201, 'Active']], $this->statusUpdates());
        self::assertSame([IntentStore::ON, IntentStore::REASON_CHOSEN, false], $this->intentState(201));
    }

    public function testAPendingAddonWhoseRecoveryIsPaidIsCreated(): void
    {
        $held = $this->heldArchive();
        $this->addon(202);
        self::assertSame('A held archive exists for example.test: raise the recovery fee (Addons > Relical for WHMCS > Pending)', $this->call('CreateAccount', 202));
        $this->cron();
        self::assertSame('Pending', $this->addonStatus(202), 'created without a paid recovery');
        self::assertSame('ended', $this->record(self::MAIN)['api']);

        $recovery = (int) $this->db->table('mod_relical_recoveries')->insertGetId([
            'archive_id' => $held, 'domain_guid' => self::MAIN, 'domain_name' => 'example.test', 'client_id' => self::CLIENT,
            'pending_addon_id' => 202, 'amount_cents' => 132000, 'currency_code' => 'ZAR', 'raised_by' => 'admin',
            'raised_at' => '2026-11-06 17:10:00', 'paid_at' => '2026-11-06 17:20:00', 'invoice_id' => $this->paidInvoice('2026-11-06 17:20:00'),
        ]);
        $this->now = new \DateTimeImmutable('2026-11-06 17:30:00', new \DateTimeZone(self::ZONE));

        $this->cron();

        self::assertSame('Active', $this->addonStatus(202));
        self::assertSame('on', $this->record(self::MAIN)['api']);
        self::assertSame('2026-11-06 17:30:00', $this->db->table('mod_relical_recoveries')->where('id', $recovery)->value('used_at'));
        self::assertSame([IntentStore::ON, IntentStore::REASON_RECOVERY, false], $this->intentState(202));
        self::assertSame([[202, 'Active']], $this->statusUpdates());
    }

    public function testAnActivationWhoseStatusUpdateFailsIsRetriedByTheNextRun(): void
    {
        $this->addon(202);
        $this->chosen(202, self::SHOP, 23, 'shop.example.test');
        $this->invoice(202, 'Paid', '2026-11-06');
        $this->updateFails[202] = 'Addon ID Not Found';

        $this->cron();

        self::assertSame('on', $this->record(self::SHOP)['api']);
        self::assertSame('Pending', $this->addonStatus(202));
        self::assertContains('2:activation-failed', $this->differences(202));

        $this->later('+5 minutes');
        $this->cron();

        self::assertSame('Active', $this->addonStatus(202));
        self::assertSame([[202, 'Active'], [202, 'Active']], $this->statusUpdates());
    }

    public function testAnAddonSetActiveByHandIsArchivedThroughItsCreate(): void
    {
        $this->addon(201);
        $this->setStatus(201, 'Active');
        $this->addonHook('AddonActivated', 201);
        self::assertSame([IntentStore::ON, IntentStore::REASON_STATUS, true], $this->intentState(201));

        $this->cron();

        self::assertSame('on', $this->record(self::MAIN)['api']);
        self::assertSame(BindingRow::BOUND, $this->repo->binding(201)?->state);
        self::assertSame([IntentStore::ON, false], [$this->intent(201)?->desired, $this->intent(201)?->isOpen()]);
        self::assertSame([], $this->statusUpdates(), 'an Active addon is not set Active again');
    }

    public function testAnUnappliedIntentIsMailedAfterAnHourThenOnceADay(): void
    {
        $this->created(201);
        $this->setStatus(201, 'Suspended');
        $this->addonHook('AddonSuspended', 201);

        // Plesk stays away; one cron call every five minutes for a day and
        // a half.
        $runs = 0;
        $mailsAt = [];
        $start = $this->now;
        while ($this->now < $start->modify('+36 hours')) {
            $this->fake->failNext(FakeRelicalPlesk::FAULT_TIMEOUT);
            $mails = count($this->mails());
            $this->cron();
            if (count($this->mails()) > $mails) {
                $mailsAt[] = $this->now->format('Y-m-d H:i');
            }
            $this->later('+5 minutes');
            ++$runs;
        }

        self::assertGreaterThan(400, $runs);
        self::assertSame(['2026-11-06 14:00', '2026-11-07 14:00'], $mailsAt);
        self::assertSame(
            ['Relical for WHMCS: 1 add-on state not yet applied in Plesk', 'Relical for WHMCS: 1 add-on state not yet applied in Plesk'],
            $this->mails()
        );
        $message = (string) LocalApi::callsOf('SendAdminEmail')[0]['values']['custommessage'];
        self::assertStringContainsString('Add-on 201: frozen, recorded 2026-11-06 13:00', $message);
        self::assertStringContainsString('could not be reached', $message);
        // 13:00, 13:05, 13:20, then every hour from 14:20 to 00:20 two
        // days later: 5, 15, 60 minutes, then hourly.
        self::assertSame(3 + 35, $this->intent(201)?->attempts);
        $this->assertNoKeyLeaked();
    }

    public function testAFailingCreateIsRetriedOnTheBackOffAndMailedOnlyByTheAlert(): void
    {
        $held = $this->heldArchive();
        unset($held);
        // A re-order of the held domain, chosen and paid, without a
        // recovery: the guard refuses every create.
        $this->addon(202);
        $this->chosen(202, self::MAIN, 17, 'example.test');
        $this->invoice(202, 'Paid', '2026-11-06');
        $mails = count($this->mails());
        $start = $this->now;
        $attempts = 0;
        while ($this->now < $start->modify('+3 hours')) {
            $this->cron();
            $this->later('+5 minutes');
            ++$attempts;
        }

        self::assertSame('Pending', $this->addonStatus(202));
        self::assertSame('ended', $this->record(self::MAIN)['api']);
        self::assertSame([IntentStore::ON, IntentStore::REASON_CHOSEN, true], $this->intentState(202));
        // 0, 5, 20, 80 and 140 minutes after the first run.
        self::assertSame(5, $this->intent(202)?->attempts);
        self::assertSame(['Relical for WHMCS: 1 add-on state not yet applied in Plesk'], array_slice($this->mails(), $mails));
        self::assertSame([], $this->statusUpdates());
    }

    public function testADeletedAddonIsEndedFromItsBinding(): void
    {
        $this->created(201);
        $this->db->table('tblhostingaddons')->where('id', 201)->delete();
        $this->store()->record(201, IntentStore::ON, IntentStore::REASON_STATUS);

        $this->cron();

        self::assertSame('ended', $this->record(self::MAIN)['api']);
        self::assertSame([IntentStore::ENDED, IntentStore::REASON_STATUS, false], $this->intentState(201));
        self::assertSame(BindingRow::ENDED, $this->repo->binding(201)?->state);
    }

    public function testTheConvergerIsBuiltFromWhmcs(): void
    {
        self::assertInstanceOf(Converger::class, Converger::fromWhmcs());
    }

    /** Addon 201 archived example.test and was terminated; the core holds its archive. */
    private function heldArchive(): string
    {
        $this->created(201);
        $this->fake->coreRun('2026-11-06T14:00:00Z');
        self::assertSame('success', $this->call('TerminateAccount', 201));
        $this->fake->coreRun('2026-11-06T15:00:00Z');
        $this->now = new \DateTimeImmutable('2026-11-06 17:00:00', new \DateTimeZone(self::ZONE));
        $this->fake->setNow('2026-11-06T16:00:00Z');
        self::assertSame(BindingRow::ENDED, $this->repo->binding(201)?->state);
        $reader = new ControlClient(
            Credentials::create('reader.scene.example.test', FakeRelicalPlesk::ADMIN_KEY),
            $this->fake,
            false,
            static function (int $seconds): void {
            },
        );
        $held = $reader->usage()->heldForGuid(self::MAIN);
        self::assertCount(1, $held, 'the core holds no archive of example.test');

        return $held[0]->archiveId;
    }
}
