<?php

// SPDX-License-Identifier: GPL-3.0-or-later

declare(strict_types=1);

namespace WHMCS\Module\Server\Relical\Billing;

use WHMCS\Module\Server\Relical\Whmcs\AddonRow;
use WHMCS\Module\Server\Relical\Whmcs\InvoiceItemRow;
use WHMCS\Module\Server\Relical\Whmcs\Repository;

/**
 * The charge planner of one addon from the module's tables and WHMCS's
 * own dates (plan D3.2): its readings, every terms row, its stored slots
 * and its ledger rows, on the grid of its recurring due day over its span.
 * The storage lines of an invoice, the final charge and the catch-up all
 * plan from here, so the three agree on every slot.
 *
 * - The span starts at the earliest due date of the addon's own lines on
 *   invoices that are not cancelled (else its registration date), and
 *   runs to the day before its next due date; a line being planned is
 *   added to it by the planner.
 * - The end: the day given (the final charge's end day), else, for an
 *   addon in an ended status, its termination date, or today when WHMCS
 *   recorded none.
 * - A deleted addon has no dates left in WHMCS: its grid is rebuilt from
 *   its stored slots (the last one ends the day before a grid date), or,
 *   when none was ever stored, from the day of its first reading, the day
 *   the module first had a figure for it.
 */
final class PlannerSource
{
    /** The addon statuses in which an addon has ended (plan D3.3, "The end"). */
    public const ENDED = ['Terminated', 'Cancelled', 'Fraud', 'Completed'];

    /** @var \Closure(): \DateTimeImmutable */
    private readonly \Closure $clock;

    /**
     * @param (\Closure(): \DateTimeImmutable)|null $clock
     */
    public function __construct(
        private readonly Repository $whmcs,
        private readonly ChargeLedger $ledger,
        private readonly ReadingStore $readings,
        private readonly TermsStore $terms,
        private readonly \DateTimeZone $zone,
        ?\Closure $clock = null,
    ) {
        $this->clock = $clock ?? static fn (): \DateTimeImmutable => new \DateTimeImmutable('now');
    }

    public static function isEnded(AddonRow $addon): bool
    {
        return in_array($addon->status, self::ENDED, true);
    }

    /**
     * The planner of an addon WHMCS still has, in the client's currency;
     * $line is the invoice line being planned, $endDay the day it ended
     * when the caller knows it.
     */
    public function planner(AddonRow $addon, string $currency, ?InvoiceItemRow $line = null, ?string $endDay = null): ChargePlanner
    {
        return $this->build($addon->id, $this->grid($addon, $line, $endDay), $currency);
    }

    /**
     * The planner of an addon WHMCS no longer has, ended on $endDay; null
     * when the module never stored a slot or a reading for it (nothing was
     * ever billable).
     */
    public function plannerOfDeleted(int $addonId, string $currency, string $endDay): ?ChargePlanner
    {
        Day::check($endDay);
        $slots = $this->ledger->slots($addonId);
        if ($slots !== []) {
            $first = $slots[0]->start();
            $next = Day::addDays($slots[count($slots) - 1]->end(), 1);
        } else {
            $first = $this->readings->series($addonId)->firstDay();
            if ($first === null) {
                return null;
            }
            $next = $first;
        }

        return $this->build($addonId, SlotGrid::forAddon($next, $first, null, $endDay, $this->zone), $currency);
    }

    private function build(int $addonId, SlotGrid $grid, string $currency): ChargePlanner
    {
        $terms = array_map(
            static fn (TermsRow $t): Terms => new Terms($t->id, $t->effectiveFrom, $t->blockBytes, $t->floorBlocks, $t->prices()),
            $this->terms->all(),
        );

        return new ChargePlanner(
            $grid,
            $this->readings->series($addonId),
            $terms,
            $currency,
            $this->ledger->slots($addonId),
            $this->ledger->charges($addonId),
        );
    }

    private function grid(AddonRow $addon, ?InvoiceItemRow $line, ?string $endDay): SlotGrid
    {
        $first = $line?->dueDate === null ? null : substr($line->dueDate, 0, 10);
        $lines = $this->whmcs->addonInvoiceItems($addon->id);
        $invoices = $this->whmcs->invoices(array_values(array_unique(array_map(static fn (InvoiceItemRow $i): int => $i->invoiceId, $lines))));
        foreach ($lines as $own) {
            if ($own->dueDate === null) {
                continue;
            }
            $invoice = $invoices[$own->invoiceId] ?? null;
            if ($invoice === null || $invoice->status === 'Cancelled') {
                continue;
            }
            $day = substr($own->dueDate, 0, 10);
            $first = $first === null ? $day : Day::earlier($first, $day);
        }
        $first ??= $addon->regDate === null ? null : substr($addon->regDate, 0, 10);
        $next = $addon->nextDueDate === null ? null : substr($addon->nextDueDate, 0, 10);
        $next ??= $first;
        if ($first === null || $next === null) {
            throw new \UnexpectedValueException('Addon #' . $addon->id . ' has neither a due date nor a registration date');
        }
        $end = $endDay;
        if ($end === null && self::isEnded($addon)) {
            $end = $addon->terminationDate === null ? Day::of(($this->clock)(), $this->zone) : substr($addon->terminationDate, 0, 10);
        }

        return SlotGrid::forAddon($next, $first, null, $end === null ? null : Day::check($end), $this->zone);
    }
}
