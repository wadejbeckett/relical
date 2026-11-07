<?php

// SPDX-License-Identifier: GPL-3.0-or-later

declare(strict_types=1);

namespace Relical\Whmcs\Tests\Support;

use WHMCS\Module\Server\Relical\Billing\Blocks;
use WHMCS\Module\Server\Relical\Billing\Charge;
use WHMCS\Module\Server\Relical\Billing\ChargePlan;
use WHMCS\Module\Server\Relical\Billing\ChargePlanner;
use WHMCS\Module\Server\Relical\Billing\Reading;
use WHMCS\Module\Server\Relical\Billing\ReadingSeries;
use WHMCS\Module\Server\Relical\Billing\Slot;
use WHMCS\Module\Server\Relical\Billing\SlotGrid;
use WHMCS\Module\Server\Relical\Billing\Terms;

/**
 * One addon's readings, stored slots and ledger rows, kept in memory for the
 * planner tests: what the module's tables would hold after each step, so a
 * test can apply a plan, void or bring back an invoice's charges and plan
 * again. It never computes a charge itself.
 */
final class BillingLedger
{
    /** @var list<Reading> */
    private array $readings = [];

    /** @var array<string, Slot> keyed by slot start */
    private array $slots = [];

    /** @var array<int, Charge> keyed by charge id */
    private array $charges = [];

    /** @var array<int, string> charge id => the invoice it was added to */
    private array $invoiceOf = [];

    private int $nextId = 1;

    /**
     * @param list<Terms> $terms
     */
    public function __construct(
        private readonly \DateTimeZone $zone,
        private array $terms,
        private string $currency,
    ) {
    }

    public function at(string $local): \DateTimeImmutable
    {
        return new \DateTimeImmutable($local, $this->zone);
    }

    public function read(string $local, int $bytes, string $owner = Blocks::OWNER_PROVIDER): void
    {
        $this->readings[] = Reading::measured($bytes, $owner, $this->at($local), $this->at($local), $this->zone);
    }

    public function readUtc(string $utc, int $bytes): void
    {
        $at = new \DateTimeImmutable($utc);
        $this->readings[] = Reading::measured($bytes, Blocks::OWNER_PROVIDER, $at, $at, $this->zone);
    }

    /**
     * The days from $fromDay to $toDay carry the last reading (reads failed).
     */
    public function carry(string $fromDay, string $toDay): void
    {
        $series = ReadingSeries::of($this->readings);
        for ($day = $fromDay; strcmp($day, $toDay) <= 0; $day = (new \DateTimeImmutable($day . ' 12:00', $this->zone))->modify('+1 day')->format('Y-m-d')) {
            $last = $series->valueOn($day);
            if ($last === null) {
                continue;
            }
            $carried = Reading::carried($last, $day, $this->at($day . ' 00:05'));
            $this->readings[] = $carried;
            $series = $series->with($carried);
        }
    }

    public function assume(?string $owner, string $local): void
    {
        $this->readings[] = Reading::assumed($owner, $this->at($local), $this->zone);
    }

    /**
     * The readings are those of $series from now on: the module's own
     * table, read through ReadingStore, in place of the ones this ledger
     * was given (W13's acceptance plays the usage reads through the hooks).
     */
    public function replaceReadings(ReadingSeries $series): void
    {
        $this->readings = $series->all();
    }

    public function addTerms(Terms $terms): void
    {
        $this->terms[] = $terms;
    }

    public function setCurrency(string $currency): void
    {
        $this->currency = $currency;
    }

    public function planner(SlotGrid $grid): ChargePlanner
    {
        return new ChargePlanner(
            $grid,
            ReadingSeries::of($this->readings),
            $this->terms,
            $this->currency,
            array_values($this->slots),
            array_values($this->charges),
        );
    }

    /**
     * Records a plan as the invoice code would: new slots stored, one ledger
     * row per planned charge, confirmed.
     *
     * @return list<int> the new charge ids
     */
    public function apply(ChargePlan $plan, string $invoice): array
    {
        $ids = [];
        foreach ($plan->charges() as $planned) {
            $slot = $planned->slot();
            if (!isset($this->slots[$slot->start()])) {
                $this->slots[$slot->start()] = $slot->asStored();
            }
            $id = $this->nextId++;
            $this->charges[$id] = new Charge($slot->start(), $planned->deltaBlocks(), Charge::STATE_CONFIRMED, $planned->kind(), $id);
            $this->invoiceOf[$id] = $invoice;
            $ids[] = $id;
        }

        return $ids;
    }

    public function voidInvoice(string $invoice): void
    {
        foreach ($this->invoiceOf as $id => $of) {
            if ($of === $invoice) {
                $this->voidCharge($id);
            }
        }
    }

    public function unvoidInvoice(string $invoice): void
    {
        foreach ($this->invoiceOf as $id => $of) {
            if ($of === $invoice) {
                $this->charges[$id] = $this->charges[$id]->withState(Charge::STATE_CONFIRMED);
            }
        }
    }

    public function voidCharge(int $id): void
    {
        $this->charges[$id] = $this->charges[$id]->withState(Charge::STATE_VOID);
    }

    public function charge(int $id): Charge
    {
        return $this->charges[$id];
    }

    /**
     * The sum of live deltas on a slot, as the slot row's charged_blocks.
     */
    public function charged(string $slotStart): int
    {
        $sum = 0;
        foreach ($this->charges as $charge) {
            if ($charge->slotStart() === $slotStart && $charge->isLive()) {
                $sum += $charge->deltaBlocks();
            }
        }

        return $sum;
    }

    public function slot(string $start): ?Slot
    {
        return $this->slots[$start] ?? null;
    }

    /**
     * The daily upkeep of shortfall_since that the catch-up relies on.
     */
    public function keepShortfalls(SlotGrid $grid, \DateTimeImmutable $now): void
    {
        foreach ($this->planner($grid)->shortfalls($now) as $row) {
            $slot = $row['slot'];
            $stored = $this->slots[$slot->start()] ?? $slot->asStored();
            if ($row['since'] === null && !isset($this->slots[$slot->start()])) {
                continue;
            }
            $this->slots[$slot->start()] = $stored->withShortfallSince($row['since']);
        }
    }
}
