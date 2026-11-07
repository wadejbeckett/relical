<?php

// SPDX-License-Identifier: GPL-3.0-or-later

declare(strict_types=1);

namespace WHMCS\Module\Server\Relical\Billing;

/**
 * The exact storage charges to add for one addon, per slot, and nothing
 * else (plan D3.2-D3.4).
 *
 * Inputs: the addon's grid and span, its readings, every terms row, the
 * client's currency, the stored slots and the ledger rows. The planner
 * computes and never writes; the caller records a plan under the binding
 * row lock and plans again from the new rows (or withPlan()) before the
 * next pass.
 *
 * - Charged blocks of a slot: the sum of the deltas of its live charges
 *   (`adding` or `confirmed`, any kind). A void charge does not count, so
 *   its blocks are planned again.
 * - Peak of a slot: the highest billable blocks of any day from its start to
 *   today, or to its end, or to the addon's end, whichever comes first.
 * - Current blocks: the billable blocks of today (or of the end day) at the
 *   slot's own terms.
 * - advance: for the slots an invoice line covers that have not ended and
 *   carry no live advance, current − charged.
 * - topUp: for every started slot of the span, peak − charged.
 * - catchUp: the same, for a slot whose shortfall has been recorded for at
 *   least the catch-up days.
 * - final: for every slot of the span, and past the paid-up or invoiced
 *   span for every slot that started before the end day (the archive
 *   occupied the storage until the end), peak − charged. A slot past the
 *   span that starts on the end day is not charged.
 * - A slot that ended before the first measured figure takes at least that
 *   figure's blocks as its peak (D3.1).
 *
 * Only positive deltas become charges: usage that falls is never refunded
 * and nothing is ever a zero line.
 */
final class ChargePlanner
{
    /** @var list<Slot> in start order */
    private array $slots;

    /** @var array<string, int> slot start => live blocks */
    private array $charged = [];

    /** @var array<string, true> slot starts carrying a live advance */
    private array $advanced = [];

    /**
     * @param list<Terms>  $terms   every terms row
     * @param list<Slot>   $slots   the addon's stored slots
     * @param list<Charge> $charges the addon's ledger rows, any state
     *
     * @throws \InvalidArgumentException when a slot is not stored, slots
     *                                   overlap, or a charge names a slot
     *                                   that is not stored
     */
    public function __construct(
        private SlotGrid $grid,
        private readonly ReadingSeries $readings,
        private readonly array $terms,
        private readonly string $currency,
        array $slots = [],
        array $charges = [],
    ) {
        if ($currency === '') {
            throw new \InvalidArgumentException('The client\'s currency is needed');
        }
        $byStart = [];
        foreach ($slots as $slot) {
            if (!$slot->isStored()) {
                throw new \InvalidArgumentException('Slot ' . $slot->start() . ' is not stored');
            }
            if (isset($byStart[$slot->start()])) {
                throw new \InvalidArgumentException('Slot ' . $slot->start() . ' is given twice');
            }
            $byStart[$slot->start()] = $slot;
        }
        ksort($byStart, SORT_STRING);
        $this->slots = array_values($byStart);
        // Overlaps are refused by the grid.
        $this->grid->ranges($this->grid->spanStart(), $this->grid->spanStart(), $this->fixedRanges());

        foreach ($charges as $charge) {
            if (!isset($byStart[$charge->slotStart()])) {
                throw new \InvalidArgumentException('A charge names slot ' . $charge->slotStart() . ', which is not stored');
            }
            if (!$charge->isLive()) {
                continue;
            }
            $this->charged[$charge->slotStart()] = ($this->charged[$charge->slotStart()] ?? 0) + $charge->deltaBlocks();
            if ($charge->kind() === Charge::KIND_ADVANCE) {
                $this->advanced[$charge->slotStart()] = true;
            }
        }
    }

    /**
     * The same planner with a plan's charges counted as `adding` rows (and
     * its new slots as stored), as they are once recorded.
     */
    public function withPlan(ChargePlan $plan): self
    {
        $copy = clone $this;
        $stored = [];
        foreach ($copy->slots as $slot) {
            $stored[$slot->start()] = $slot;
        }
        foreach ($plan->charges() as $charge) {
            $start = $charge->slot()->start();
            if (!isset($stored[$start])) {
                $stored[$start] = $charge->slot()->asStored();
            }
            $copy->charged[$start] = ($copy->charged[$start] ?? 0) + $charge->deltaBlocks();
            if ($charge->kind() === Charge::KIND_ADVANCE) {
                $copy->advanced[$start] = true;
            }
        }
        ksort($stored, SORT_STRING);
        $copy->slots = array_values($stored);

        return $copy;
    }

    /**
     * The same planner with the addon's stored slots as they are now read
     * again (shortfall days kept, slots stored meanwhile), its charges
     * unchanged: the catch-up plans from it after keeping the shortfalls,
     * without reading the readings, terms and charges again.
     *
     * @param list<Slot> $slots the addon's stored slots
     *
     * @throws \InvalidArgumentException when a slot is not stored, is
     *                                   given twice, or a stored slot is
     *                                   missing
     */
    public function withSlots(array $slots): self
    {
        $byStart = [];
        foreach ($slots as $slot) {
            if (!$slot->isStored()) {
                throw new \InvalidArgumentException('Slot ' . $slot->start() . ' is not stored');
            }
            if (isset($byStart[$slot->start()])) {
                throw new \InvalidArgumentException('Slot ' . $slot->start() . ' is given twice');
            }
            $byStart[$slot->start()] = $slot;
        }
        foreach ($this->slots as $slot) {
            if (!isset($byStart[$slot->start()])) {
                throw new \InvalidArgumentException('Slot ' . $slot->start() . ' is no longer stored');
            }
        }
        ksort($byStart, SORT_STRING);
        $copy = clone $this;
        $copy->slots = array_values($byStart);
        // Overlaps are refused by the grid.
        $copy->grid->ranges($copy->grid->spanStart(), $copy->grid->spanStart(), $copy->fixedRanges());

        return $copy;
    }

    public function chargedBlocks(string $slotStart): int
    {
        return $this->charged[Day::check($slotStart)] ?? 0;
    }

    /**
     * The highest billable blocks of a slot so far; 0 before it starts. A
     * slot that ended before the day of the first measured figure (the
     * addon waited for its binding, or for its first measurement) takes at
     * least that figure's blocks at its own terms, once there is one
     * (D3.1): an assumption on the slot's last day does not stand for the
     * days that ran before it.
     */
    public function peakBlocks(Slot $slot, \DateTimeImmutable $now): int
    {
        $last = $this->lastDay($now);
        if (strcmp($slot->start(), $last) > 0) {
            return 0;
        }
        $peak = $this->readings->peakBlocks(
            $slot->start(),
            Day::earlier($slot->end(), $last),
            $slot->blockBytes(),
            $slot->floorBlocks(),
        );
        $measured = $this->readings->firstMeasured($last);
        if ($measured !== null && strcmp($slot->end(), $measured->day()) < 0) {
            $peak = max($peak, $measured->billableBlocks($slot->blockBytes(), $slot->floorBlocks()));
        }

        return $peak;
    }

    /**
     * The charges for one invoice line of the addon covering a period: the
     * advance for the slots it covers, then the top-up of every started slot.
     */
    public function forInvoiceLine(string $periodStart, string $periodEnd, \DateTimeImmutable $now): ChargePlan
    {
        $withLine = $this->withGrid($this->grid->withInvoiced($periodStart, $periodEnd));
        $advance = $withLine->advance($periodStart, $periodEnd, $now);

        return $advance->merge($withLine->withPlan($advance)->topUp($now));
    }

    /**
     * Advance charges for the slots a period covers.
     */
    public function advance(string $periodStart, string $periodEnd, \DateTimeImmutable $now): ChargePlan
    {
        $grid = $this->grid->withInvoiced($periodStart, $periodEnd);
        $planner = $this->withGrid($grid);
        $today = Day::of($now, $grid->zone());
        $through = $grid->endDay() === null ? $periodEnd : Day::earlier($periodEnd, $grid->endDay());

        [$slots, $unpriced] = $planner->slotsFrom($planner->firstDay(), $through, $periodStart);
        $charges = [];
        foreach ($slots as $slot) {
            if (!$slot->overlaps($periodStart, $periodEnd) || strcmp($slot->end(), $today) < 0) {
                continue;
            }
            if (isset($planner->advanced[$slot->start()])) {
                continue;
            }
            $planner->plan($charges, $slot, Charge::KIND_ADVANCE, $planner->currentBlocks($slot, $now));
        }

        return new ChargePlan($charges, $unpriced);
    }

    /**
     * Top-up charges for every started slot of the span.
     */
    public function topUp(\DateTimeImmutable $now): ChargePlan
    {
        $charges = [];
        [$slots, $unpriced] = $this->startedSlots($now);
        foreach ($slots as $slot) {
            $this->plan($charges, $slot, Charge::KIND_TOPUP, $this->peakBlocks($slot, $now));
        }

        return new ChargePlan($charges, $unpriced);
    }

    /**
     * Catch-up charges for the started slots whose shortfall was recorded at
     * least $catchupDays ago (`shortfall_since`, kept with shortfalls()).
     */
    public function catchUp(\DateTimeImmutable $now, int $catchupDays): ChargePlan
    {
        if ($catchupDays < 1) {
            throw new \InvalidArgumentException('Catch-up days are at least one: ' . $catchupDays);
        }
        $today = Day::of($now, $this->grid->zone());
        $charges = [];
        [$slots, $unpriced] = $this->startedSlots($now);
        foreach ($slots as $slot) {
            $since = $slot->shortfallSince();
            if ($since === null || Day::between($since, $today) < $catchupDays) {
                continue;
            }
            $this->plan($charges, $slot, Charge::KIND_CATCHUP, $this->peakBlocks($slot, $now));
        }

        return new ChargePlan($charges, $unpriced);
    }

    /**
     * Final charges at the end, to each slot's peak: every slot of the span,
     * and past the span every slot that started before the end day. A slot
     * past the span that starts on the end day is not charged: an addon
     * cancelled at the end of its period ends on its next due date.
     *
     * @throws \LogicException when the addon has not ended
     */
    public function final(\DateTimeImmutable $now): ChargePlan
    {
        $endDay = $this->grid->endDay();
        if ($endDay === null) {
            throw new \LogicException('A final charge needs the day the addon ended');
        }
        $through = Day::earlier(
            $this->lastDay($now),
            Day::later($this->grid->spanEnd(), Day::addDays($endDay, -1)),
        );
        $charges = [];
        [$slots, $unpriced] = $this->slotsFrom($this->firstDay(), $through);
        foreach ($slots as $slot) {
            $this->plan($charges, $slot, Charge::KIND_FINAL, $this->peakBlocks($slot, $now));
        }

        return new ChargePlan($charges, $unpriced);
    }

    /**
     * Every started slot of the span with its shortfall (peak − charged, at
     * least 0) and the value its `shortfall_since` should hold: kept while
     * the shortfall lasts, today when it begins, null when there is none. A
     * slot with a shortfall that is not stored yet must be stored to hold it.
     *
     * @return list<array{slot: Slot, shortfall: int, since: string|null}>
     */
    public function shortfalls(\DateTimeImmutable $now): array
    {
        $today = Day::of($now, $this->grid->zone());
        $rows = [];
        foreach ($this->startedSlots($now)[0] as $slot) {
            $shortfall = max(0, $this->peakBlocks($slot, $now) - $this->chargedBlocks($slot->start()));
            $rows[] = [
                'slot' => $slot,
                'shortfall' => $shortfall,
                'since' => $shortfall > 0 ? ($slot->shortfallSince() ?? $today) : null,
            ];
        }

        return $rows;
    }

    /**
     * @param list<PlannedCharge> $charges
     */
    private function plan(array &$charges, Slot $slot, string $kind, int $target): void
    {
        $charged = $this->chargedBlocks($slot->start());
        if ($target > $charged) {
            $charges[] = new PlannedCharge($slot, $kind, $target - $charged, $charged);
        }
    }

    /**
     * Today's billable blocks at a slot's terms (the end day's once ended).
     */
    private function currentBlocks(Slot $slot, \DateTimeImmutable $now): int
    {
        return $this->readings->blocksOn($this->lastDay($now), $slot->blockBytes(), $slot->floorBlocks());
    }

    /**
     * @return array{0: list<Slot>, 1: list<string>}
     */
    private function startedSlots(\DateTimeImmutable $now): array
    {
        if ($this->grid->isEmpty()) {
            return [[], []];
        }

        return $this->slotsFrom($this->firstDay(), Day::earlier($this->grid->spanEnd(), $this->lastDay($now)));
    }

    /**
     * The slots that start from $from to $through, stored or made from the
     * grid with the terms in force at their start; the ones no terms price
     * are returned apart (by start) when they overlap $listedFrom onwards.
     *
     * @return array{0: list<Slot>, 1: list<string>}
     */
    private function slotsFrom(string $from, string $through, ?string $listedFrom = null): array
    {
        $stored = [];
        foreach ($this->slots as $slot) {
            $stored[$slot->start()] = $slot;
        }
        $slots = [];
        $unpriced = [];
        foreach ($this->grid->ranges($from, $through, $this->fixedRanges()) as [$start, $end]) {
            if (isset($stored[$start])) {
                $slots[] = $stored[$start];
                continue;
            }
            $terms = Terms::forSlot($this->terms, Day::startOf($start, $this->grid->zone()), $this->currency);
            if ($terms === null) {
                if ($listedFrom === null || strcmp($end, $listedFrom) >= 0) {
                    $unpriced[] = $start;
                }
                continue;
            }
            $slots[] = Slot::open($start, $end, $terms, $this->currency);
        }

        return [$slots, $unpriced];
    }

    /**
     * The first day any slot can hold: the span's start, or an earlier
     * stored slot's.
     */
    private function firstDay(): string
    {
        $first = $this->grid->spanStart();
        if ($this->slots !== []) {
            $first = Day::earlier($first, $this->slots[0]->start());
        }

        return $first;
    }

    /**
     * Today, or the end day when the addon ended before today: no day after
     * the end is ever billed.
     */
    private function lastDay(\DateTimeImmutable $now): string
    {
        $today = Day::of($now, $this->grid->zone());
        $end = $this->grid->endDay();

        return $end === null ? $today : Day::earlier($today, $end);
    }

    private function withGrid(SlotGrid $grid): self
    {
        $copy = clone $this;
        $copy->grid = $grid;

        return $copy;
    }

    /**
     * @return list<array{0: string, 1: string}>
     */
    private function fixedRanges(): array
    {
        return array_map(static fn (Slot $s): array => [$s->start(), $s->end()], $this->slots);
    }
}
