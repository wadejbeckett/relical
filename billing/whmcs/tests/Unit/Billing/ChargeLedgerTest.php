<?php

declare(strict_types=1);

namespace Relical\Whmcs\Tests\Unit\Billing;

use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Database\Connection;
use Illuminate\Database\Events\QueryExecuted;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Relical\Whmcs\Tests\Support\SqliteCapsule;
use WHMCS\Module\Server\Relical\Billing\Blocks;
use WHMCS\Module\Server\Relical\Billing\Charge;
use WHMCS\Module\Server\Relical\Billing\ChargeLedger;
use WHMCS\Module\Server\Relical\Billing\ChargeRow;
use WHMCS\Module\Server\Relical\Billing\PlannedCharge;
use WHMCS\Module\Server\Relical\Billing\Slot;
use WHMCS\Module\Server\Relical\Billing\Terms;
use WHMCS\Module\Server\Relical\Whmcs\Schema;

/**
 * mod_relical_slots and mod_relical_charges (plan 4.1, D3.2): a slot's
 * charged_blocks is always the sum of its live rows, written with a
 * compare-and-set on its version; confirm is a compare-and-set on the
 * rows' state; nothing that changes a count is written outside a
 * transaction.
 */
#[CoversClass(ChargeLedger::class)]
#[CoversClass(ChargeRow::class)]
final class ChargeLedgerTest extends TestCase
{
    private const ADDON = 201;

    private Connection $db;

    private ChargeLedger $ledger;

    private Slot $slot;

    protected function setUp(): void
    {
        $this->db = SqliteCapsule::connection(false);
        Schema::install($this->db);
        $zone = new \DateTimeZone('Europe/Berlin');
        $this->ledger = new ChargeLedger($this->db, $zone, static fn (): \DateTimeImmutable => new \DateTimeImmutable('2026-11-26 00:10', $zone));
        $terms = new Terms(1, new \DateTimeImmutable('2026-01-01', $zone), Blocks::bytesForGb(100), 1, [
            'XTS' => ['block_cents' => 1000, 'recovery_cents' => null, 'source' => 'setting', 'rate' => null],
        ]);
        $this->slot = Slot::open('2026-12-03', '2027-01-02', $terms, 'XTS');
    }

    /** @return list<int> */
    private function add(int $delta, string $group, ?int $invoice = 7): array
    {
        $slot = $this->ledger->slots(self::ADDON)[0] ?? $this->slot;

        return $this->db->transaction(fn (): array => $this->ledger->add(
            self::ADDON,
            [new PlannedCharge($slot, Charge::KIND_ADVANCE, $delta, 0)],
            $invoice,
            $group,
            'Email archiving storage for example.test: 200 GB, 03/12/2026 - 02/01/2027',
        ));
    }

    public function testAddingStoresTheSlotWithItsTermsAndCountsTheRows(): void
    {
        [$id] = $this->add(2, 'g1');

        $slots = $this->ledger->slots(self::ADDON);
        self::assertCount(1, $slots);
        self::assertSame('2027-01-02', $slots[0]->end());
        self::assertSame(1000, $slots[0]->blockCents());
        self::assertSame(1, $slots[0]->version());
        self::assertSame(2, $this->ledger->slotCharged(self::ADDON, '2026-12-03'));
        $row = $this->ledger->row($id);
        self::assertNotNull($row);
        self::assertSame(Charge::STATE_ADDING, $row->state);
        self::assertSame(2000, $row->amountCents);
        self::assertSame(7, $row->invoiceId);
        self::assertSame('2026-11-26 00:10:00', $row->createdAt);
        self::assertSame('Email archiving storage for example.test: 200 GB, 03/12/2026 - 02/01/2027', $row->lineDescription);
    }

    public function testTheEndDayIsKeptAndReplacedInsideATransaction(): void
    {
        self::assertNull($this->ledger->endDay(self::ADDON));
        $this->db->transaction(fn () => $this->ledger->keepEnd(self::ADDON, '2026-12-20'));
        self::assertSame('2026-12-20', $this->ledger->endDay(self::ADDON));
        $this->db->transaction(fn () => $this->ledger->keepEnd(self::ADDON, '2027-01-15'));
        self::assertSame('2027-01-15', $this->ledger->endDay(self::ADDON));
        self::assertSame(1, $this->db->table('mod_relical_ends')->count());
        self::assertNull($this->ledger->endDay(self::ADDON + 1));

        $this->expectException(\LogicException::class);
        $this->ledger->keepEnd(self::ADDON, '2027-02-01');
    }

    public function testAnEndIsForgottenWhenTheAddonIsLiveAgainAndKeptAgainLater(): void
    {
        $this->db->transaction(fn () => $this->ledger->liveAgain(self::ADDON, '2026-12-22'));
        self::assertSame(0, $this->db->table('mod_relical_ends')->count(), 'nothing to forget');

        $this->db->transaction(fn () => $this->ledger->keepEnd(self::ADDON, '2026-12-20'));
        self::assertSame([self::ADDON], $this->ledger->endedAddons());
        $this->db->transaction(fn () => $this->ledger->liveAgain(self::ADDON, '2026-12-22'));
        self::assertNull($this->ledger->endDay(self::ADDON));
        self::assertSame('2026-12-22', $this->ledger->liveSince(self::ADDON));
        self::assertSame([], $this->ledger->endedAddons());

        $this->db->transaction(fn () => $this->ledger->keepEnd(self::ADDON, '2027-01-15'));
        self::assertSame('2027-01-15', $this->ledger->endDay(self::ADDON));
        self::assertSame('2026-12-22', $this->ledger->liveSince(self::ADDON));

        $this->expectException(\LogicException::class);
        $this->ledger->liveAgain(self::ADDON, '2027-02-01');
    }

    public function testAnEndIsDueUntilSettledThenForThirteenMonthsAndAfterAVoidOrAnAddingRow(): void
    {
        $zone = new \DateTimeZone('Europe/Berlin');
        $at = static fn (string $local): \DateTimeImmutable => new \DateTimeImmutable($local, $zone);
        self::assertTrue($this->ledger->finalDue(self::ADDON, $at('2028-06-01 09:00'), 13), 'no end kept');
        $this->db->transaction(fn () => $this->ledger->keepEnd(self::ADDON, '2026-12-20'));
        self::assertTrue($this->ledger->finalDue(self::ADDON, $at('2028-06-01 09:00'), 13), 'never settled');

        // The ledger's clock stands at 26/11/2026 00:10: rows are written
        // and voided then.
        $this->db->transaction(fn () => $this->ledger->endSettled(self::ADDON, '2026-12-19', $at('2026-11-26 00:05')));
        self::assertTrue($this->ledger->finalDue(self::ADDON, $at('2028-06-01 09:00'), 13), 'a settle of another end day');
        $this->db->transaction(fn () => $this->ledger->endSettled(self::ADDON, '2026-12-20', $at('2026-11-26 00:05')));
        self::assertTrue($this->ledger->finalDue(self::ADDON, $at('2028-01-20 09:00'), 13), 'the last day of the 13 months');
        self::assertFalse($this->ledger->finalDue(self::ADDON, $at('2028-01-21 09:00'), 13));

        [$id] = $this->add(1, 'g1', null);
        self::assertTrue($this->ledger->finalDue(self::ADDON, $at('2028-01-21 09:00'), 13), 'a row still adding');
        $this->ledger->confirm('g1', null, 44);
        self::assertFalse($this->ledger->finalDue(self::ADDON, $at('2028-01-21 09:00'), 13));
        $this->db->transaction(fn () => $this->ledger->void(self::ADDON, [$id], ChargeLedger::VOID_INVOICE_CANCELLED));
        self::assertTrue($this->ledger->finalDue(self::ADDON, $at('2028-01-21 09:00'), 13), 'voided after the settle began');

        $this->db->transaction(fn () => $this->ledger->endSettled(self::ADDON, '2026-12-20', $at('2026-11-26 00:11')));
        self::assertFalse($this->ledger->finalDue(self::ADDON, $at('2028-01-21 09:00'), 13), 'voided before the last settle began');
        $this->db->transaction(fn () => $this->ledger->keepEnd(self::ADDON, '2026-12-19'));
        self::assertTrue($this->ledger->finalDue(self::ADDON, $at('2028-01-21 09:00'), 13), 'a new end is settled again');
    }

    public function testABillableChargeIsLinkedToItsInvoiceItemOnce(): void
    {
        $this->add(1, 'g1', null);
        $this->add(1, 'g2', null);
        self::assertSame(1, $this->ledger->confirm('g1', null, 44));
        self::assertSame(0, $this->db->transaction(fn (): int => $this->ledger->linkBillable(self::ADDON, 45, 90)), 'another billable item');
        self::assertSame(0, $this->db->transaction(fn (): int => $this->ledger->linkBillable(self::ADDON + 1, 44, 90)), 'another addon');

        self::assertSame(1, $this->db->transaction(fn (): int => $this->ledger->linkBillable(self::ADDON, 44, 90)));
        self::assertSame(0, $this->db->transaction(fn (): int => $this->ledger->linkBillable(self::ADDON, 44, 91)), 'linked once');
        $row = $this->ledger->group('g1')[0];
        self::assertSame([44, 90, null, Charge::STATE_CONFIRMED], [$row->billableId, $row->invoiceItemId, $row->invoiceId, $row->state]);
        self::assertNull($this->ledger->group('g2')[0]->invoiceItemId, 'a row still adding is not linked');
        self::assertSame([$row->id], array_map(static fn (ChargeRow $r): int => $r->id, $this->ledger->onItems([90])));
    }

    public function testAShortfallDayIsKeptWithACompareAndSetAndStoresItsSlot(): void
    {
        $this->db->transaction(fn () => $this->ledger->keepShortfall(self::ADDON, $this->slot, '2026-12-15'));
        $stored = $this->ledger->slots(self::ADDON)[0];
        self::assertSame(['2026-12-15', 0, 1000], [$stored->shortfallSince(), $stored->version(), $stored->blockCents()]);
        self::assertSame(0, $this->ledger->slotCharged(self::ADDON, '2026-12-03'));

        $this->db->transaction(fn () => $this->ledger->keepShortfall(self::ADDON, $stored, '2026-12-15'));
        self::assertSame(0, $this->ledger->slots(self::ADDON)[0]->version(), 'the same day writes nothing');

        $this->db->transaction(fn () => $this->ledger->keepShortfall(self::ADDON, $stored, null));
        $cleared = $this->ledger->slots(self::ADDON)[0];
        self::assertSame([null, 1], [$cleared->shortfallSince(), $cleared->version()]);

        try {
            $this->db->transaction(fn () => $this->ledger->keepShortfall(self::ADDON, $stored, '2026-12-20'));
            self::fail('a slot changed meanwhile is not written');
        } catch (\RuntimeException $e) {
            self::assertStringContainsString('changed meanwhile', $e->getMessage());
        }
        self::assertNull($this->ledger->slots(self::ADDON)[0]->shortfallSince());

        $this->expectException(\LogicException::class);
        $this->ledger->keepShortfall(self::ADDON, $cleared, '2026-12-20');
    }

    public function testConfirmIsACompareAndSetOnTheState(): void
    {
        $this->add(2, 'g1');
        self::assertSame(1, $this->ledger->confirm('g1', 55));
        self::assertSame(0, $this->ledger->confirm('g1', 56), 'confirmed once');
        self::assertSame(55, $this->ledger->group('g1')[0]->invoiceItemId);
        self::assertSame(2, $this->ledger->slotCharged(self::ADDON, '2026-12-03'));

        $this->add(1, 'g2');
        $this->db->transaction(fn (): int => $this->ledger->release(self::ADDON, 'g2', ChargeLedger::VOID_NOT_ADDED));
        self::assertSame(0, $this->ledger->confirm('g2', 57), 'a released group is never confirmed');
    }

    public function testVoidAndUnvoidRecountTheSlot(): void
    {
        [$a] = $this->add(2, 'g1');
        [$b] = $this->add(1, 'g2');
        $this->ledger->confirm('g1', 55);
        $this->ledger->confirm('g2', 56);
        self::assertSame(3, $this->ledger->slotCharged(self::ADDON, '2026-12-03'));

        $this->db->transaction(fn (): int => $this->ledger->void(self::ADDON, [$b], ChargeLedger::VOID_INVOICE_CANCELLED));
        self::assertSame(2, $this->ledger->slotCharged(self::ADDON, '2026-12-03'));
        self::assertSame(0, $this->db->transaction(fn (): int => $this->ledger->void(self::ADDON, [$b], ChargeLedger::VOID_ITEM_GONE)), 'void once');
        self::assertSame(ChargeLedger::VOID_INVOICE_CANCELLED, $this->ledger->row($b)?->voidReason);

        self::assertSame(1, $this->db->transaction(fn (): int => $this->ledger->unvoid(self::ADDON, [$b])));
        self::assertSame(3, $this->ledger->slotCharged(self::ADDON, '2026-12-03'));
        self::assertSame(5, $this->ledger->slots(self::ADDON)[0]->version(), 'each count is a new version');
        self::assertSame(Charge::STATE_CONFIRMED, $this->ledger->row($a)?->state);
    }

    public function testANewChargeBillsAgainTheBlocksOfItsSlotsVoidChargesOldestFirst(): void
    {
        [$a] = $this->add(2, 'g1');
        [$b] = $this->add(1, 'g2');
        $this->ledger->confirm('g1', 55);
        $this->ledger->confirm('g2', 56);
        $this->db->transaction(fn (): int => $this->ledger->void(self::ADDON, [$a, $b], ChargeLedger::VOID_INVOICE_CANCELLED));

        [$c] = $this->add(3, 'g3');
        self::assertSame([$a => 2, $b => 1], $this->ledger->covers($c), 'one charge covers two void ones');
        self::assertSame($a, $this->ledger->row($c)?->rebillOf);
        self::assertSame([$c], array_map(static fn (ChargeRow $r): int => $r->id, $this->ledger->rebillsOf($b)));
        self::assertSame([[$c, $a, 2], [$c, $b, 1]], $this->ledger->links(self::ADDON));

        [$d] = $this->add(1, 'g4');
        self::assertSame([], $this->ledger->covers($d), 'nothing void is left uncovered');

        $this->db->transaction(fn (): int => $this->ledger->void(self::ADDON, [$c], ChargeLedger::VOID_ITEM_GONE));
        self::assertSame([], $this->ledger->rebillsOf($a), 'a void re-bill bills nothing again');
        [$e] = $this->add(2, 'g5');
        self::assertSame([$a => 2], $this->ledger->covers($e));

        $this->db->transaction(fn (): int => $this->ledger->void(self::ADDON, [$e], ChargeLedger::VOID_REBILL_WITHDRAWN));
        [$f] = $this->add(3, 'g6');
        self::assertSame([$a => 2, $b => 1], $this->ledger->covers($f), 'a withdrawn duplicate is never billed again');
        self::assertSame(3, $this->ledger->slotHighest(self::ADDON, '2026-12-03'));
        self::assertNull($this->ledger->slotHighest(self::ADDON, '2027-01-03'));
    }

    public function testARowReleasedBeforeItWasConfirmedIsNeverBroughtBack(): void
    {
        [$id] = $this->add(2, 'g1');
        $this->db->transaction(fn (): int => $this->ledger->release(self::ADDON, 'g1', ChargeLedger::VOID_NOT_ADDED));
        self::assertSame(0, $this->db->transaction(fn (): int => $this->ledger->unvoid(self::ADDON, [$id])));
        self::assertSame(0, $this->ledger->slotCharged(self::ADDON, '2026-12-03'));
    }

    public function testACountChangedMeanwhileWritesNothing(): void
    {
        $this->add(2, 'g1');
        $this->ledger->confirm('g1', 55);
        $stored = $this->ledger->slots(self::ADDON)[0];

        // Another writer moves the slot's version between this writer's
        // read of the slot and its update.
        $armed = true;
        $this->db->setEventDispatcher(new class (function (object $event) use (&$armed): void {
            if ($armed && $event instanceof QueryExecuted && str_starts_with($event->sql, 'select * from "mod_relical_slots"')) {
                $armed = false;
                $this->db->table('mod_relical_slots')->update(['version' => 99]);
            }
        }) implements Dispatcher {
            /** @param \Closure(object): void $after */
            public function __construct(private readonly \Closure $after)
            {
            }

            /**
             * @param \Closure|string|array<mixed> $events
             * @param \Closure|string|array<mixed>|null $listener
             */
            public function listen($events, $listener = null): void
            {
            }

            public function hasListeners($eventName): bool
            {
                return true;
            }

            public function subscribe($subscriber): void
            {
            }

            public function until($event, $payload = []): mixed
            {
                return null;
            }

            /** @return array<mixed>|null */
            public function dispatch($event, $payload = [], $halt = false): ?array
            {
                if (is_object($event)) {
                    ($this->after)($event);
                }

                return null;
            }

            /** @param array<mixed> $payload */
            public function push($event, $payload = []): void
            {
            }

            public function flush($event): void
            {
            }

            public function forget($event): void
            {
            }

            public function forgetPushed(): void
            {
            }
        });
        try {
            $this->db->transaction(fn (): array => $this->ledger->add(
                self::ADDON,
                [new PlannedCharge($stored, Charge::KIND_TOPUP, 1, 2)],
                7,
                'g2',
                'x',
            ));
            self::fail('a count written over a newer version');
        } catch (\RuntimeException $e) {
            self::assertStringContainsString('changed meanwhile', $e->getMessage());
        }
        self::assertSame(2, $this->ledger->slotCharged(self::ADDON, '2026-12-03'));
        self::assertSame([], $this->ledger->group('g2'), 'the rows went with the transaction');
    }

    public function testCopiesBillWhatTheVoidRowsBilledAsABillableGroup(): void
    {
        $this->add(2, 'g1');
        $this->ledger->confirm('g1', 55);
        $rows = $this->ledger->group('g1');
        $this->db->transaction(function () use ($rows): void {
            $this->ledger->void(self::ADDON, [$rows[0]->id], ChargeLedger::VOID_PAID_BEFORE_LINES);
            $this->ledger->addCopies(self::ADDON, $rows, 'g3', 'text');
        });
        $copy = $this->ledger->group('g3')[0];
        self::assertTrue($copy->isBillable());
        self::assertSame($rows[0]->id, $copy->rebillOf);
        self::assertSame($rows[0]->blocksAfter, $copy->blocksAfter);
        self::assertSame(2, $this->ledger->slotCharged(self::ADDON, '2026-12-03'));
        self::assertSame(1, $this->ledger->confirm('g3', null, 44));
        self::assertSame(44, $this->ledger->onBillables([44])[0]->billableId);
    }

    public function testNothingThatChangesACountIsWrittenOutsideATransaction(): void
    {
        $this->expectException(\LogicException::class);
        $this->ledger->add(self::ADDON, [new PlannedCharge($this->slot, Charge::KIND_ADVANCE, 1, 0)], 7, 'g1', 'x');
    }

    public function testAConfirmNamesExactlyOneKindOfItem(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->ledger->confirm('g1', 55, 44);
    }

    public function testRowsLeftAddingAreFoundByAge(): void
    {
        $this->add(2, 'g1');
        $zone = new \DateTimeZone('Europe/Berlin');
        self::assertSame([], $this->ledger->addingBefore(new \DateTimeImmutable('2026-11-26 00:10', $zone)));
        self::assertSame([['g1', self::ADDON]], $this->ledger->addingBefore(new \DateTimeImmutable('2026-11-26 00:11', $zone)));
        $this->ledger->confirm('g1', 55);
        self::assertSame([], $this->ledger->addingBefore(new \DateTimeImmutable('2026-11-26 00:11', $zone)));
    }

    public function testAGroupIsMarkedSentOnceAndNotAfterItWasReleased(): void
    {
        $zone = new \DateTimeZone('Europe/Berlin');
        $later = new ChargeLedger($this->db, $zone, static fn (): \DateTimeImmutable => new \DateTimeImmutable('2026-11-26 00:40', $zone));
        $this->add(2, 'g1');
        $this->add(1, 'g2');

        self::assertSame(1, $this->db->transaction(fn (): int => $later->markSent(self::ADDON, 'g1')));
        self::assertSame(0, $this->db->transaction(fn (): int => $later->markSent(self::ADDON, 'g1')), 'sent once');
        self::assertSame('2026-11-26 00:40:00', $this->ledger->group('g1')[0]->sentAt);
        $this->db->transaction(fn (): int => $this->ledger->release(self::ADDON, 'g2', ChargeLedger::VOID_NOT_ADDED));
        self::assertSame(0, $this->db->transaction(fn (): int => $later->markSent(self::ADDON, 'g2')), 'a released group is not sent');
        self::assertNull($this->ledger->group('g2')[0]->sentAt);
    }

    public function testASentGroupsAgeCountsFromWhenItWasSent(): void
    {
        $zone = new \DateTimeZone('Europe/Berlin');
        $later = new ChargeLedger($this->db, $zone, static fn (): \DateTimeImmutable => new \DateTimeImmutable('2026-11-26 00:40', $zone));
        $this->add(2, 'g1');
        $this->db->transaction(fn (): int => $later->markSent(self::ADDON, 'g1'));

        $at = new \DateTimeImmutable('2026-11-26 00:30', $zone);
        self::assertSame([], $this->ledger->addingBefore($at), 'written before, sent after');
        self::assertSame([], $this->ledger->settleable('g1', $at));
        $at = new \DateTimeImmutable('2026-11-26 00:41', $zone);
        self::assertSame([['g1', self::ADDON]], $this->ledger->addingBefore($at));
        self::assertCount(1, $this->ledger->settleable('g1', $at));
    }

    public function testRowsKeepTheHighestItemIdTheirInvoiceCarried(): void
    {
        $ids = $this->db->transaction(fn (): array => $this->ledger->add(self::ADDON, [new PlannedCharge($this->slot, Charge::KIND_ADVANCE, 1, 0)], 7, 'g1', 'x', 912));
        self::assertSame(912, $this->ledger->row($ids[0])?->seenItemId);
    }
}
