<?php

declare(strict_types=1);

namespace Relical\Whmcs\Tests\Module;

use Relical\Whmcs\Tests\Stubs\HookRegistry;
use Relical\Whmcs\Tests\Stubs\LocalApi;
use Relical\Whmcs\Tests\Support\FakeRelicalPlesk;
use Relical\Whmcs\Tests\Support\WhmcsTables;
use WHMCS\Module\Server\Relical\Api\ControlClient;
use WHMCS\Module\Server\Relical\Api\Credentials;
use WHMCS\Module\Server\Relical\Billing\Recovery;
use WHMCS\Module\Server\Relical\Billing\RecoveryRefusedException;
use WHMCS\Module\Server\Relical\Whmcs\BindingRow;
use WHMCS\Module\Server\Relical\Whmcs\RecoveryRow;

/**
 * The recovery fee (plan W18, D4, example 10 of D3) through the real
 * hooks and module functions, on the lifecycle scene: client 301 (ZAR)
 * had add-on 201 archive example.test, it was terminated and Plesk holds
 * the archive. "Raise recovery fee" raises one billable item of the
 * setting's fee in the client's currency, invoiced on the next cron; the
 * invoice paid marks it paid once, and the converger then creates the
 * Pending add-on, which resumes the held archive and uses the recovery.
 * AddBillableItem and WHMCS's next cron run are doubled on the
 * WHMCS-shaped tables.
 */
final class RecoveryTest extends LifecycleSceneTestCase
{
    private const ACTOR = 'admin:3';

    private const TEXT = 'Email archive recovery for example.test';

    private string $held = '';

    /** The error WHMCS answers the next AddBillableItem with, once. */
    private ?string $refuseBillable = null;

    /** The error WHMCS answers the next AddBillableItem with after it raised the item, once. */
    private ?string $failAfterRaise = null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setting('recovery_fee', '1320.00');
        LocalApi::answer('AddBillableItem', function (array $values): array {
            if ($this->refuseBillable !== null) {
                $message = $this->refuseBillable;
                $this->refuseBillable = null;

                return ['result' => 'error', 'message' => $message];
            }
            if (($values['invoiceaction'] ?? null) !== 'nextcron' || ($values['unit'] ?? null) !== 'quantity' || ($values['quantity'] ?? null) !== 1) {
                return ['result' => 'error', 'message' => 'the module raises one of quantity, invoiced on the next cron run'];
            }
            $id = WhmcsTables::insert($this->db, 'tblbillableitems', [
                'userid' => (int) $values['clientid'], 'description' => (string) $values['description'],
                'hours' => '1.00', 'amount' => (string) $values['amount'], 'invoiceaction' => 1,
                'duedate' => $this->now->format('Y-m-d'), 'invoicecount' => 0,
            ]);

            if ($this->failAfterRaise !== null) {
                $message = $this->failAfterRaise;
                $this->failAfterRaise = null;

                return ['result' => 'error', 'message' => $message];
            }

            return ['result' => 'success', 'billableid' => (string) $id];
        });
    }

    // ---- the scene -----------------------------------------------------

    /**
     * Addon 201 archived example.test and was terminated; the core has
     * held the archive since. Its id.
     */
    private function heldArchive(): string
    {
        $this->created(201);
        $this->fake->coreRun('2026-11-06T14:00:00Z');
        self::assertSame('success', $this->call('TerminateAccount', 201));
        $this->fake->coreRun('2026-11-06T15:00:00Z');
        $this->now = new \DateTimeImmutable('2026-11-06 17:00:00', new \DateTimeZone(self::ZONE));
        $this->fake->setNow('2026-11-06T16:00:00Z');
        self::assertSame(BindingRow::ENDED, $this->repo->binding(201)?->state);
        $held = $this->heldNow();
        self::assertCount(1, $held, 'the core holds no archive of example.test');

        return $this->held = $held[0]->archiveId;
    }

    /**
     * The archives Plesk holds for example.test now.
     *
     * @return list<\WHMCS\Module\Server\Relical\Api\Result\HeldArchive>
     */
    private function heldNow(): array
    {
        $reader = new ControlClient(
            Credentials::create('reader.scene.example.test', FakeRelicalPlesk::ADMIN_KEY),
            $this->fake,
            false,
            static function (int $seconds): void {
            },
        );

        return $reader->usage()->heldForGuid(self::MAIN);
    }

    /** The client orders the archiving add-on again: WHMCS's Create, stopped by the held-archive guard. */
    private function reorder(int $addonId = 202): void
    {
        $this->addon($addonId);
        self::assertSame('A held archive exists for example.test: raise the recovery fee (Addons > Relical for WHMCS > Pending)', $this->call('CreateAccount', $addonId));
        self::assertSame('Pending', $this->addonStatus($addonId));
        self::assertSame(self::MAIN, $this->repo->binding($addonId)?->domainGuid);
    }

    private function recovery(): Recovery
    {
        $this->newProcess();

        return Recovery::fromWhmcs();
    }

    /**
     * WHMCS's next cron run invoicing the client's billable items due then:
     * one invoice, each as a line of type Item with relid the billable item.
     */
    private function invoiceBillables(int $client = self::CLIENT): int
    {
        $due = $this->db->table('tblbillableitems')->where('userid', $client)->where('invoiceaction', 1)->where('invoicecount', 0)->orderBy('id')->get();
        self::assertNotCount(0, $due, 'no billable item is due');
        $day = $this->now->format('Y-m-d');
        $invoice = WhmcsTables::insert($this->db, 'tblinvoices', [
            'userid' => $client, 'date' => $day, 'duedate' => $day, 'datepaid' => '0000-00-00 00:00:00', 'status' => 'Unpaid',
            'subtotal' => '0.00', 'total' => '0.00', 'paymentmethod' => 'banktransfer',
        ]);
        foreach ($due as $row) {
            $r = (array) $row;
            WhmcsTables::insert($this->db, 'tblinvoiceitems', [
                'invoiceid' => $invoice, 'userid' => $client, 'type' => 'Item', 'relid' => (int) $r['id'],
                'description' => (string) $r['description'], 'amount' => (string) $r['amount'], 'taxed' => 0, 'duedate' => $day,
                'paymentmethod' => 'banktransfer',
            ]);
            $this->db->table('tblbillableitems')->where('id', (int) $r['id'])->update(['invoicecount' => 1]);
        }

        return $invoice;
    }

    /** The invoice paid: WHMCS marks it Paid and fires InvoicePaid. */
    private function pay(int $invoice): void
    {
        $this->db->table('tblinvoices')->where('id', $invoice)->update(['status' => 'Paid', 'datepaid' => $this->now->format('Y-m-d H:i:s')]);
        $this->newProcess();
        self::assertSame([null], HookRegistry::fire('InvoicePaid', ['invoiceid' => $invoice]));
    }

    /** A line of the client's for something else, on the invoice. */
    private function otherLine(int $invoice, int $client = self::CLIENT): void
    {
        WhmcsTables::insert($this->db, 'tblinvoiceitems', [
            'invoiceid' => $invoice, 'userid' => $client, 'type' => 'Hosting', 'relid' => self::SERVICE,
            'description' => 'Web hosting', 'amount' => '150.00', 'taxed' => 0, 'duedate' => $this->now->format('Y-m-d'),
            'paymentmethod' => 'banktransfer',
        ]);
    }

    /**
     * The recovery fee's line on the invoice, changed as an administrator can.
     *
     * @param array<string, int|string> $values
     */
    private function changeLine(int $invoice, RecoveryRow $recovery, array $values): void
    {
        self::assertSame(1, $this->db->table('tblinvoiceitems')->where('invoiceid', $invoice)->where('type', 'Item')->where('relid', $recovery->billableId)->update($values));
    }

    /** @return list<string> the administrator mails sent since $before of them */
    private function mailsSince(int $before): array
    {
        return array_slice($this->mails(), $before);
    }

    private function row(int $id): RecoveryRow
    {
        return $this->repo->recovery($id) ?? self::fail('no recovery #' . $id);
    }

    /** @return list<array<string, mixed>> the values of every AddBillableItem call */
    private function raised(): array
    {
        return array_map(static fn (array $call): array => $call['values'], LocalApi::callsOf('AddBillableItem'));
    }

    private function assertRefused(string $expected, \Closure $raise): void
    {
        try {
            $raise();
            self::fail('the recovery fee was raised');
        } catch (RecoveryRefusedException $e) {
            self::assertStringContainsString($expected, $e->getMessage());
        }
    }

    private function assertNoClientMail(): void
    {
        foreach (LocalApi::calls() as $call) {
            self::assertNotContains($call['command'], ['SendEmail', 'SendQuote', 'SendInvoice'], 'the module mailed the client');
        }
    }

    // ---- raise -----------------------------------------------------------

    public function testARecoveryFeeIsRaisedOnceAsABillableItemOfTheSettingsFee(): void
    {
        $this->heldArchive();
        $this->reorder();

        $row = $this->recovery()->raiseForAddon(202, self::ACTOR);

        self::assertSame([[
            'clientid' => self::CLIENT,
            'description' => self::TEXT,
            'amount' => '1320.00',
            'unit' => 'quantity',
            'quantity' => 1,
            'invoiceaction' => 'nextcron',
        ]], $this->raised());
        $billable = (int) $this->db->table('tblbillableitems')->value('id');
        self::assertSame([$this->held, self::MAIN, 'example.test', self::CLIENT, 202, $billable, null, 132000, 'ZAR', self::ACTOR, '2026-11-06 17:00:00', null, null, null], [
            $row->archiveId, $row->domainGuid, $row->domainName, $row->clientId, $row->pendingAddonId, $row->billableId, $row->invoiceId,
            $row->amountCents, $row->currencyCode, $row->raisedBy, $row->raisedAt, $row->paidAt, $row->usedAt, $row->voidedAt,
        ]);
        self::assertSame('Pending', $this->addonStatus(202), 'raising the fee created the add-on');
        self::assertSame('ended', $this->record(self::MAIN)['api']);
        $this->assertNoClientMail();
    }

    public function testASecondRecoveryFeeIsRefusedWhileOneIsOpen(): void
    {
        $this->heldArchive();
        $this->reorder();
        $first = $this->recovery()->raiseForAddon(202, self::ACTOR);

        $this->assertRefused('Recovery fee #' . $first->id . ' for example.test (1,320 ZAR, raised 2026-11-06 17:00:00 by admin:3) is not paid yet', fn () => $this->recovery()->raiseForAddon(202, 'admin:4'));
        $this->assertRefused('is not paid yet', fn () => $this->recovery()->raiseForArchive($this->serverId, $this->held, self::CLIENT, 'admin:4'));

        // Paid and not yet used: still not raised twice.
        $this->pay($this->invoiceBillables());
        $this->setStatus(202, 'Cancelled');
        $this->assertRefused('is paid and waits for the add-on whose create resumes the archive', fn () => $this->recovery()->raiseForArchive($this->serverId, $this->held, self::CLIENT, 'admin:4'));

        self::assertCount(1, $this->raised());
        self::assertSame(1, $this->db->table('mod_relical_recoveries')->count());
    }

    public function testTwoRaisesAtOnceRecordOneRecovery(): void
    {
        $this->heldArchive();
        $this->reorder();
        // The other administrator's raise is recorded between this one's
        // check and its insert: the archive's open key refuses the second.
        $other = $this->repo->addRecovery($this->held, self::MAIN, 'example.test', self::CLIENT, 202, 132000, 'ZAR', 'admin:4', '2026-11-06 17:00:00');
        self::assertNotNull($other);

        self::assertNull($this->repo->addRecovery($this->held, self::MAIN, 'example.test', self::CLIENT, 202, 132000, 'ZAR', self::ACTOR, '2026-11-06 17:00:00'));
        self::assertSame(1, $this->db->table('mod_relical_recoveries')->count());
    }

    public function testNoRecoveryFeeIsRaisedWithoutAFeeSet(): void
    {
        $this->heldArchive();
        $this->reorder();
        $this->setting('recovery_fee', '');

        $this->assertRefused('No recovery fee is set in ZAR', fn () => $this->recovery()->raiseForAddon(202, self::ACTOR));

        self::assertSame([], $this->raised());
        self::assertSame(0, $this->db->table('mod_relical_recoveries')->count());
    }

    public function testAClientBilledInEurosIsRaisedTheFeeAtWhmcsRateRoundedUp(): void
    {
        $this->heldArchive();
        $this->reorder();
        $eur = WhmcsTables::insert($this->db, 'tblcurrencies', ['code' => 'EUR', 'rate' => '0.05000', 'default' => 0]);
        $this->db->table('tblclients')->where('id', self::CLIENT)->update(['currency' => $eur]);

        $row = $this->recovery()->raiseForAddon(202, self::ACTOR);

        self::assertSame('66.00', $this->raised()[0]['amount']);
        self::assertSame([6600, 'EUR'], [$row->amountCents, $row->currencyCode]);
    }

    public function testAnArchivePastItsPurgeDateIsRefused(): void
    {
        $this->fake->setHoldDays(0);
        $this->heldArchive();
        $this->reorder();

        $this->assertRefused('was due to be purged on 2026-11-06 16:00', fn () => $this->recovery()->raiseForAddon(202, self::ACTOR));
        $this->assertRefused('was due to be purged', fn () => $this->recovery()->raiseForArchive($this->serverId, $this->held, self::CLIENT, self::ACTOR));

        self::assertSame([], $this->raised());
        self::assertSame(0, $this->db->table('mod_relical_recoveries')->count());
    }

    public function testNothingIsRaisedWhileBillingIsPausedOrForAClientOutsideTheScope(): void
    {
        $this->heldArchive();
        $this->reorder();
        $this->setting('billing_paused', 'on');
        $this->assertRefused('Billing is paused', fn () => $this->recovery()->raiseForAddon(202, self::ACTOR));

        $this->setting('billing_paused', '');
        $this->setting('scope_client_ids', '999');
        $this->assertRefused('is limited to test clients', fn () => $this->recovery()->raiseForAddon(202, self::ACTOR));

        self::assertSame([], $this->raised());
    }

    public function testAHeldArchiveIsRaisedOnlyForTheClientWhoseAddonArchivedIt(): void
    {
        $this->heldArchive();
        WhmcsTables::insert($this->db, 'tblclients', ['id' => 302, 'currency' => 1]);

        $this->assertRefused('No add-on of client #302 archived example.test', fn () => $this->recovery()->raiseForArchive($this->serverId, $this->held, 302, self::ACTOR));
        $this->assertRefused('holds no archive a0000000000000000 now', fn () => $this->recovery()->raiseForArchive($this->serverId, 'a0000000000000000', self::CLIENT, self::ACTOR));
        $this->assertRefused('Plesk holds no archive of shop.example.test now', function (): void {
            $this->addon(203);
            $this->chosen(203, self::SHOP, 23, 'shop.example.test');
            $this->recovery()->raiseForAddon(203, self::ACTOR);
        });

        self::assertSame([], $this->raised());
    }

    public function testABillableItemWhmcsRefusesIsVoidSoTheFeeCanBeRaisedAgain(): void
    {
        $this->heldArchive();
        $this->reorder();
        $this->refuseBillable = 'Client ID Not Found';

        $this->assertRefused('WHMCS did not raise the recovery fee for example.test: AddBillableItem for invoice or client 301 failed: Client ID Not Found. Nothing was raised.', fn () => $this->recovery()->raiseForAddon(202, self::ACTOR));
        $void = $this->repo->recoveriesForArchive($this->held)[0];
        self::assertNotNull($void->voidedAt);
        self::assertFalse($void->blocks());

        $row = $this->recovery()->raiseForAddon(202, self::ACTOR);
        self::assertNotSame($void->id, $row->id);
        self::assertTrue($row->blocks());
    }

    // ---- paid --------------------------------------------------------------

    /**
     * Example 10 of D3: a returning client re-orders after the termination,
     * the add-on stays Pending, the administrator raises the fee, and once
     * it is paid the cron creates the add-on, which resumes the held
     * archive; the recovery is used, and only once.
     */
    public function testAPaidRecoveryCreatesTheWaitingAddonWhichResumesTheArchive(): void
    {
        $this->heldArchive();
        $this->reorder();
        $row = $this->recovery()->raiseForAddon(202, self::ACTOR);
        $invoice = $this->invoiceBillables();
        $this->cron();
        self::assertSame('Pending', $this->addonStatus(202), 'created before the fee was paid');
        self::assertNull($this->row($row->id)->paidAt);

        $this->later('+10 minutes');
        $mails = count($this->mails());
        $this->pay($invoice);

        self::assertSame(['2026-11-06 17:10:00', $invoice, null], [$this->row($row->id)->paidAt, $this->row($row->id)->invoiceId, $this->row($row->id)->usedAt]);
        self::assertSame([], array_slice($this->mails(), $mails), 'a waiting add-on needs no mail');

        $this->later('+5 minutes');
        $this->cron();

        self::assertSame('Active', $this->addonStatus(202));
        self::assertSame('on', $this->record(self::MAIN)['api']);
        self::assertSame('2026-11-06 17:15:00', $this->row($row->id)->usedAt);
        self::assertSame(BindingRow::BOUND, $this->repo->binding(202)?->state);

        // The same payment seen again changes nothing, and a later re-order
        // cannot resume the archive with the recovery already used.
        $this->pay($invoice);
        self::assertSame('2026-11-06 17:10:00', $this->row($row->id)->paidAt);
        self::assertSame('success', $this->call('TerminateAccount', 202));
        $this->fake->coreRun('2026-11-06T17:00:00Z');
        $this->reorder(203);
        $this->cron();
        self::assertSame('Pending', $this->addonStatus(203));
        self::assertCount(1, $this->raised());
        $this->assertNoClientMail();
    }

    public function testAPaidRecoveryWithNoAddonWaitingMailsTheAdministrator(): void
    {
        $this->heldArchive();
        $row = $this->recovery()->raiseForArchive($this->serverId, $this->held, self::CLIENT, self::ACTOR);
        self::assertNull($row->pendingAddonId);

        $this->pay($this->invoiceBillables());

        self::assertSame(['Recovery paid for example.test'], $this->mails());
        $message = (string) LocalApi::callsOf('SendAdminEmail')[0]['values']['custommessage'];
        self::assertStringContainsString('Recovery paid for example.test: order its Email archiving add-on (it resumes the held archive), or restore the mail in Plesk.', html_entity_decode($message));
        self::assertNotNull($this->row($row->id)->paidAt);
        self::assertNull($this->row($row->id)->usedAt);
        $this->assertNoClientMail();

        // The client then orders the add-on: WHMCS's own Create resumes the
        // archive with the paid recovery.
        $this->addon(202);
        self::assertSame('success', $this->call('CreateAccount', 202));
        self::assertSame('on', $this->record(self::MAIN)['api']);
        self::assertNotNull($this->row($row->id)->usedAt);
    }

    public function testAReorderPlacedAfterTheRaiseIsCreatedOnceTheFeeIsPaid(): void
    {
        $this->heldArchive();
        $row = $this->recovery()->raiseForArchive($this->serverId, $this->held, self::CLIENT, self::ACTOR);
        $invoice = $this->invoiceBillables();
        $this->reorder();
        $mails = count($this->mails());

        $this->pay($invoice);

        self::assertSame(202, $this->row($row->id)->pendingAddonId);
        self::assertSame([], array_slice($this->mails(), $mails));
        $this->cron();
        self::assertSame('Active', $this->addonStatus(202));
        self::assertNotNull($this->row($row->id)->usedAt);
    }

    public function testARaiseOnAHeldArchiveNamesTheAddonTheGuardStopped(): void
    {
        $this->heldArchive();
        $this->reorder();

        $row = $this->recovery()->raiseForArchive($this->serverId, $this->held, self::CLIENT, self::ACTOR);

        self::assertSame(202, $row->pendingAddonId);
    }

    public function testAPaymentTheHookMissedIsFoundByTheCron(): void
    {
        $this->heldArchive();
        $this->reorder();
        $row = $this->recovery()->raiseForAddon(202, self::ACTOR);
        $invoice = $this->invoiceBillables();
        $this->db->table('tblinvoices')->where('id', $invoice)->update(['status' => 'Paid']);

        $this->later('+5 minutes');
        $this->cron();

        self::assertSame($invoice, $this->row($row->id)->invoiceId);
        self::assertSame('Active', $this->addonStatus(202), 'the converger runs after the recovery is found paid');
        self::assertNotNull($this->row($row->id)->usedAt);
    }

    public function testAnInvoiceOfAClientOutsideTheScopeIsNotRead(): void
    {
        $this->heldArchive();
        $this->reorder();
        $row = $this->recovery()->raiseForAddon(202, self::ACTOR);
        $invoice = $this->invoiceBillables();
        $this->setting('scope_client_ids', '999');

        $this->pay($invoice);

        self::assertNull($this->row($row->id)->paidAt);
    }

    // ---- void ----------------------------------------------------------------

    public function testARecoveryWhoseInvoiceIsCancelledIsVoidAndRaisedAgain(): void
    {
        $this->heldArchive();
        $this->reorder();
        $first = $this->recovery()->raiseForAddon(202, self::ACTOR);
        $invoice = $this->invoiceBillables();
        $this->setInvoiceStatus($invoice, 'Cancelled');

        $second = $this->recovery()->raiseForAddon(202, self::ACTOR);

        self::assertSame('its invoice #' . $invoice . ' was cancelled', $this->row($first->id)->voidReason);
        self::assertTrue($second->blocks());
        self::assertCount(2, $this->raised());

        // The cancelled invoice is reopened and paid all the same: both
        // fees would be paid, so the administrator is told to credit one.
        $this->setInvoiceStatus($invoice, 'Unpaid');
        $mails = count($this->mails());
        $this->pay($invoice);
        self::assertNotNull($this->row($first->id)->paidAt);
        self::assertSame(['Recovery fee paid twice for example.test'], array_slice($this->mails(), $mails));
    }

    public function testARecoverySetNotToBeInvoicedIsVoid(): void
    {
        $this->heldArchive();
        $this->reorder();
        $first = $this->recovery()->raiseForAddon(202, self::ACTOR);
        $this->db->table('tblbillableitems')->where('id', $first->billableId)->update(['invoiceaction' => 0]);

        $this->cron();

        self::assertSame('its billable item #' . $first->billableId . ' is set not to be invoiced', $this->row($first->id)->voidReason);
    }

    public function testARecoveryWaitingForWhmcsToInvoiceItStaysOpen(): void
    {
        $this->heldArchive();
        $this->reorder();
        $first = $this->recovery()->raiseForAddon(202, self::ACTOR);
        $this->later('+3 days');

        $this->cron();

        self::assertTrue($this->row($first->id)->blocks());
        self::assertNull($this->row($first->id)->voidedAt);
    }

    public function testARaiseWhoseBillableIdWasNotRecordedIsFollowedByItsText(): void
    {
        $this->heldArchive();
        $this->reorder();
        // The process stopped after WHMCS raised the item and before its id
        // was recorded.
        $id = (int) $this->repo->addRecovery($this->held, self::MAIN, 'example.test', self::CLIENT, 202, 132000, 'ZAR', self::ACTOR, '2026-11-06 17:00:00');
        WhmcsTables::insert($this->db, 'tblbillableitems', [
            'userid' => self::CLIENT, 'description' => self::TEXT, 'hours' => '1.00', 'amount' => '1320.00', 'invoiceaction' => 1,
            'duedate' => '2026-11-06', 'invoicecount' => 0,
        ]);
        $this->assertRefused('is still being raised', fn () => $this->recovery()->raiseForAddon(202, 'admin:4'));

        $this->later('+31 minutes');
        $this->assertRefused('is not paid yet', fn () => $this->recovery()->raiseForAddon(202, 'admin:4'));
        self::assertNotNull($this->row($id)->billableId);
        self::assertSame([], $this->raised());

        $this->pay($this->invoiceBillables());
        self::assertNotNull($this->row($id)->paidAt);
    }

    public function testARaiseThatStoppedBeforeWhmcsRaisedAnythingIsVoidAfterHalfAnHour(): void
    {
        $this->heldArchive();
        $this->reorder();
        $id = (int) $this->repo->addRecovery($this->held, self::MAIN, 'example.test', self::CLIENT, 202, 132000, 'ZAR', self::ACTOR, '2026-11-06 17:00:00');

        $this->later('+31 minutes');
        $this->cron();

        self::assertSame('its billable item was never raised in WHMCS', $this->row($id)->voidReason);
        self::assertTrue($this->recovery()->raiseForAddon(202, self::ACTOR)->blocks());
    }

    // ---- review of W18: what pays a fee ----------------------------------

    public function testACancelledRecoveryLineOnAPaidInvoiceDoesNotPayTheFee(): void
    {
        $this->heldArchive();
        $this->reorder();
        $row = $this->recovery()->raiseForAddon(202, self::ACTOR);
        $invoice = $this->invoiceBillables();
        $this->otherLine($invoice);
        $this->changeLine($invoice, $row, ['is_cancelled' => 1]);

        $this->pay($invoice);

        self::assertNull($this->row($row->id)->paidAt);
        $this->later('+5 minutes');
        $this->cron();
        self::assertNull($this->row($row->id)->paidAt);
        self::assertNull($this->row($row->id)->usedAt);
        self::assertSame('Pending', $this->addonStatus(202), 'the archive was resumed without the fee being paid');
        self::assertSame('ended', $this->record(self::MAIN)['api']);
    }

    public function testARecoveryLinePaidForLessThanTheFeeDoesNotPayItAndIsMailed(): void
    {
        $this->heldArchive();
        $this->reorder();
        $row = $this->recovery()->raiseForAddon(202, self::ACTOR);
        $invoice = $this->invoiceBillables();
        $this->changeLine($invoice, $row, ['amount' => '1000.00']);
        $mails = count($this->mails());

        $this->pay($invoice);

        self::assertNull($this->row($row->id)->paidAt);
        self::assertSame(['Recovery fee paid short for example.test'], $this->mailsSince($mails));
        $this->later('+5 minutes');
        $this->cron();
        self::assertNull($this->row($row->id)->paidAt);
        self::assertTrue($this->row($row->id)->blocks(), 'a fee paid short let another be raised');
        self::assertSame('Pending', $this->addonStatus(202));
    }

    // ---- review of W18: a fee paid twice -----------------------------------

    public function testASecondFeePaidAfterTheFirstWasUsedIsMailedAsPaidTwiceAndResumesNoLaterHold(): void
    {
        $this->heldArchive();
        $this->reorder();
        $first = $this->recovery()->raiseForAddon(202, self::ACTOR);
        $one = $this->invoiceBillables();
        $this->setInvoiceStatus($one, 'Cancelled');
        $second = $this->recovery()->raiseForAddon(202, self::ACTOR);
        $two = $this->invoiceBillables();
        $this->setInvoiceStatus($one, 'Unpaid');
        $this->pay($one);
        $this->later('+5 minutes');
        $this->cron();
        self::assertSame('Active', $this->addonStatus(202));
        self::assertNotNull($this->row($first->id)->usedAt);
        $this->fake->coreRun('2026-11-06T16:10:00Z');
        self::assertSame([], $this->heldNow(), 'the core did not resume the archive');

        $mails = count($this->mails());
        $this->later('+5 minutes');
        $this->pay($two);

        self::assertNotNull($this->row($second->id)->paidAt);
        self::assertSame(['Recovery fee paid twice for example.test'], $this->mailsSince($mails), 'the client paid the fee twice and no one was told');

        // The archive is held again later: the fee paid twice in the first
        // hold resumes nothing in this one.
        self::assertSame('success', $this->call('TerminateAccount', 202));
        $this->fake->coreRun('2026-11-06T17:00:00Z');
        $this->later('+2 hours');
        $this->reorder(203);
        $this->cron();
        self::assertSame('Pending', $this->addonStatus(203));
        self::assertNull($this->row($second->id)->usedAt);
        self::assertCount(2, $this->raised());

        // Credited to the client and marked so: a fee for this hold can be
        // raised.
        $this->assertRefused('is paid and waits for the add-on whose create resumes the archive', fn () => $this->recovery()->raiseForAddon(203, self::ACTOR));
        self::assertTrue($this->repo->creditRecovery($second->id, 'admin:4', $this->now->format('Y-m-d H:i:s')));
        $third = $this->recovery()->raiseForAddon(203, self::ACTOR);
        self::assertSame(203, $third->pendingAddonId);
        self::assertCount(3, $this->raised());
    }

    public function testACreditedFeeOpensNoGuard(): void
    {
        $this->heldArchive();
        $row = $this->recovery()->raiseForArchive($this->serverId, $this->held, self::CLIENT, self::ACTOR);
        $this->pay($this->invoiceBillables());
        self::assertNotNull($this->row($row->id)->paidAt);

        self::assertTrue($this->repo->creditRecovery($row->id, 'admin:4', '2026-11-06 17:30:00'));
        self::assertFalse($this->repo->creditRecovery($row->id, 'admin:4', '2026-11-06 17:31:00'), 'credited twice');

        $credited = $this->row($row->id);
        self::assertSame(['2026-11-06 17:30:00', 'admin:4'], [$credited->creditedAt, $credited->creditedBy]);
        self::assertFalse($credited->blocks());
        $this->reorder();
        $this->cron();
        self::assertSame('Pending', $this->addonStatus(202));
        self::assertNull($this->row($row->id)->usedAt);
    }

    public function testAVoidFeePaidAfterAnotherWasRaisedStopsAThirdBeingRaised(): void
    {
        $this->heldArchive();
        $first = $this->recovery()->raiseForArchive($this->serverId, $this->held, self::CLIENT, self::ACTOR);
        $one = $this->invoiceBillables();
        $this->setInvoiceStatus($one, 'Cancelled');
        $second = $this->recovery()->raiseForArchive($this->serverId, $this->held, self::CLIENT, self::ACTOR);
        $two = $this->invoiceBillables();
        $this->setInvoiceStatus($one, 'Unpaid');
        $this->pay($one);
        $this->setInvoiceStatus($two, 'Cancelled');
        $this->later('+5 minutes');
        $this->cron();
        self::assertNotNull($this->row($second->id)->voidedAt);
        self::assertNotNull($this->row($first->id)->paidAt);

        self::assertTrue($this->row($first->id)->blocks(), 'a void fee paid all the same blocks no further fee');
        $this->assertRefused('Recovery fee #' . $first->id . ' for example.test', fn () => $this->recovery()->raiseForArchive($this->serverId, $this->held, self::CLIENT, 'admin:4'));
        self::assertCount(2, $this->raised());
    }

    // ---- review of W18: whose archive ----------------------------------------

    public function testNoFeeIsRaisedForAnotherClientWhoseAddonOnlyChoseTheDomain(): void
    {
        $this->heldArchive();
        WhmcsTables::insert($this->db, 'tblclients', ['id' => 302, 'currency' => 1]);
        $this->addon(210, ['userid' => 302, 'hostingid' => 102]);
        // The domain moved in Plesk to client 302's subscription, whose
        // add-on chose it.
        $this->repo->saveBinding(new BindingRow(
            210, 102, 302, $this->serverId, 17, 'example.test', 17, 'example.test', self::MAIN, null,
            BindingRow::CHOSEN, 'client', '2026-11-06 17:00:00',
        ));

        $this->assertRefused('kept for client #301', fn () => $this->recovery()->raiseForAddon(210, self::ACTOR));
        $this->assertRefused('kept for client #301', fn () => $this->recovery()->raiseForArchive($this->serverId, $this->held, 302, self::ACTOR));

        self::assertSame([], $this->raised());
        self::assertSame(0, $this->db->table('mod_relical_recoveries')->count());
    }

    // ---- review of W18: branches that guard the money -------------------------

    public function testTwoArchivesHeldForTheDomainAreNotGuessedBetween(): void
    {
        $this->heldArchive();
        $this->reorder();
        $this->fake->addHeldArchive('a9999999999999999', self::MAIN, 'example.test', 'example.test', 'cust1', 'off');

        $this->assertRefused('Plesk holds 2 archives of example.test', fn () => $this->recovery()->raiseForAddon(202, self::ACTOR));

        self::assertSame([], $this->raised());
    }

    public function testAFeeWhoseBillableItemWasDeletedIsFollowedByItsLineUntilPaid(): void
    {
        $this->heldArchive();
        $this->reorder();
        $row = $this->recovery()->raiseForAddon(202, self::ACTOR);
        $invoice = $this->invoiceBillables();
        // The item deleted in WHMCS, and its line no longer naming it.
        $this->changeLine($invoice, $row, ['relid' => 0]);
        $this->db->table('tblbillableitems')->where('id', $row->billableId)->delete();

        $this->later('+5 minutes');
        $this->cron();
        self::assertNull($this->row($row->id)->voidedAt, 'a fee still asked for on an invoice was void');
        self::assertTrue($this->row($row->id)->blocks());

        $this->pay($invoice);
        $this->later('+5 minutes');
        $this->cron();

        self::assertSame($invoice, $this->row($row->id)->invoiceId);
        self::assertSame('Active', $this->addonStatus(202));
    }

    public function testAnAddBillableItemThatFailsAfterWhmcsRaisedTheItemKeepsThatItem(): void
    {
        $this->heldArchive();
        $this->reorder();
        $this->failAfterRaise = 'the connection was lost';

        $row = $this->recovery()->raiseForAddon(202, self::ACTOR);

        $billable = (int) $this->db->table('tblbillableitems')->max('id');
        self::assertSame([$billable, null], [$row->billableId, $row->voidedAt]);
        $this->assertRefused('is not paid yet (billable item #' . $billable . ')', fn () => $this->recovery()->raiseForAddon(202, 'admin:4'));
        self::assertSame(1, $this->db->table('tblbillableitems')->count());
    }

    public function testALineOfTheItemOnAnotherClientsInvoiceDoesNotPayTheFee(): void
    {
        $this->heldArchive();
        $this->reorder();
        $row = $this->recovery()->raiseForAddon(202, self::ACTOR);
        WhmcsTables::insert($this->db, 'tblclients', ['id' => 302, 'currency' => 1]);
        $day = $this->now->format('Y-m-d');
        $invoice = WhmcsTables::insert($this->db, 'tblinvoices', [
            'userid' => 302, 'date' => $day, 'duedate' => $day, 'datepaid' => '0000-00-00 00:00:00', 'status' => 'Unpaid',
            'subtotal' => '1320.00', 'total' => '1320.00', 'paymentmethod' => 'banktransfer',
        ]);
        WhmcsTables::insert($this->db, 'tblinvoiceitems', [
            'invoiceid' => $invoice, 'userid' => 302, 'type' => 'Item', 'relid' => (int) $row->billableId,
            'description' => self::TEXT, 'amount' => '1320.00', 'taxed' => 0, 'duedate' => $day, 'paymentmethod' => 'banktransfer',
        ]);

        $this->pay($invoice);

        self::assertNull($this->row($row->id)->paidAt);
    }

    public function testAVoidFeePaidWithTheKeyFreeHoldsTheKeyAgain(): void
    {
        $this->heldArchive();
        $first = $this->recovery()->raiseForArchive($this->serverId, $this->held, self::CLIENT, self::ACTOR);
        $invoice = $this->invoiceBillables();
        $this->setInvoiceStatus($invoice, 'Cancelled');
        $this->later('+5 minutes');
        $this->cron();
        self::assertNotNull($this->row($first->id)->voidedAt);

        $this->setInvoiceStatus($invoice, 'Unpaid');
        $this->pay($invoice);

        self::assertNotNull($this->row($first->id)->paidAt);
        self::assertNull(
            $this->repo->addRecovery($this->held, self::MAIN, 'example.test', self::CLIENT, null, 132000, 'ZAR', 'admin:4', '2026-11-06 17:10:00'),
            'the archive\'s open key was left free'
        );
    }

    public function testAPaidLineOfOneFeeIsNotTakenForAnotherRaisedWithoutItsItem(): void
    {
        $this->heldArchive();
        $first = $this->recovery()->raiseForArchive($this->serverId, $this->held, self::CLIENT, self::ACTOR);
        $invoice = $this->invoiceBillables();
        $this->setInvoiceStatus($invoice, 'Cancelled');
        $this->later('+5 minutes');
        $this->cron();
        self::assertNotNull($this->row($first->id)->voidedAt);
        // A second raise stopped before WHMCS raised its item.
        $second = (int) $this->repo->addRecovery($this->held, self::MAIN, 'example.test', self::CLIENT, null, 132000, 'ZAR', 'admin:4', '2026-11-06 17:05:00');
        self::assertGreaterThan(0, $second);

        $this->setInvoiceStatus($invoice, 'Unpaid');
        $this->pay($invoice);

        self::assertNotNull($this->row($first->id)->paidAt);
        self::assertSame([null, null], [$this->row($second)->paidAt, $this->row($second)->billableId]);
    }

    // ---- review of W18: an archive gone before the fee is paid ---------------

    public function testAFeeForAnArchivePastItsPurgeDateIsListedAndAPaymentAfterThePurgeIsMailedForACredit(): void
    {
        $this->fake->setHoldDays(1);
        $this->heldArchive();
        $this->reorder();
        $row = $this->recovery()->raiseForAddon(202, self::ACTOR);
        $invoice = $this->invoiceBillables();

        $this->later('+1 day');
        $this->fake->setNow('2026-11-07T16:00:00Z');
        $this->dailyCron();
        $listed = $this->db->table('mod_relical_differences')->where('kind', 'recovery-archive-gone')->whereNull('resolved_at')->get();
        self::assertCount(1, $listed, 'an open fee for an archive past its purge date is not listed');
        $difference = (array) $listed[0];
        self::assertSame([6, 132000, 'ZAR', self::MAIN], [(int) $difference['group'], (int) $difference['amount_cents'], $difference['currency_code'], $difference['domain_guid']]);
        self::assertStringContainsString('Recovery fee #' . $row->id . ' for example.test', (string) $difference['detail']);

        // Plesk's administrator purges the archive, and the client pays.
        $this->fake->purgeArchive($this->held);
        $mails = count($this->mails());
        $this->pay($invoice);

        self::assertNotNull($this->row($row->id)->paidAt);
        self::assertSame(['Recovery paid for example.test, whose archive Plesk no longer holds'], $this->mailsSince($mails));
        $message = html_entity_decode((string) LocalApi::callsOf('SendAdminEmail')[$mails]['values']['custommessage']);
        self::assertStringContainsString('credit the client', $message);
        self::assertStringNotContainsString('order its Email archiving add-on', $message);
        self::assertStringContainsString('Add-on 202 no longer waits for it', $message);
        self::assertNull($this->row($row->id)->pendingAddonId);
        $this->later('+5 minutes');
        $this->cron();
        self::assertSame('Pending', $this->addonStatus(202), 'the fee was handed to the converger as a recovery');
        $this->assertNoClientMail();
    }

    public function testAnOpenFeeIsListedOnceItsArchiveIsNoLongerHeld(): void
    {
        $this->heldArchive();
        $this->reorder();
        $row = $this->recovery()->raiseForAddon(202, self::ACTOR);
        $this->dailyCron();
        self::assertSame(0, $this->db->table('mod_relical_differences')->where('kind', 'recovery-archive-gone')->count(), 'a fee for a held archive was listed');

        $this->fake->purgeArchive($this->held);
        $this->later('+1 hour');
        $this->dailyCron();

        $detail = (string) $this->db->table('mod_relical_differences')->where('kind', 'recovery-archive-gone')->whereNull('resolved_at')->value('detail');
        self::assertStringContainsString('Recovery fee #' . $row->id . ' for example.test is still asked of client #301', $detail);
        self::assertStringContainsString('no longer holds its archive ' . $this->held, $detail);
    }
}
