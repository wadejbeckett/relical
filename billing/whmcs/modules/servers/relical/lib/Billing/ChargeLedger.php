<?php

// SPDX-License-Identifier: GPL-3.0-or-later

declare(strict_types=1);

namespace WHMCS\Module\Server\Relical\Billing;

use Illuminate\Database\Connection;

/**
 * The slots and charges of the module's tables (mod_relical_slots,
 * mod_relical_charges; plan 4.1, D3.2-D3.4).
 *
 * - A slot row keeps the terms it began with for life, and its
 *   charged_blocks: the sum of the deltas of its live charges (`adding` or
 *   `confirmed`). Every change of a charge's state recomputes it from the
 *   rows and writes it with a compare-and-set on the slot's version, so the
 *   column never drifts from the rows.
 * - Every write that changes what a slot carries (add, release, void,
 *   unvoid) is made by a caller that holds the addon's binding row lock in
 *   the surrounding transaction (Repository::lockBinding); this class
 *   refuses to write outside a transaction. confirm() changes no count: it
 *   is a compare-and-set on the rows' state alone, so a hook and the
 *   resolver can race on it and exactly one wins.
 * - A charge added to a slot that holds void charges bills their blocks
 *   again: mod_relical_rebills records which void charges it covers and
 *   how many blocks of each, oldest first, up to its own blocks. A void
 *   charge counts as billed again only for what live charges cover, so
 *   when the charge that billed it is voided in turn, the next charge on
 *   the slot covers it again. rebill_of keeps the first void charge
 *   covered. Charges voided as duplicates (rebill-withdrawn) or replaced
 *   by billable copies (paid-before-lines) are never billed again.
 * - A final, catch-up or credit-paid charge raised as a billable item is
 *   followed, once WHMCS invoices it, through the invoice item WHMCS made
 *   of it (linkBillable), and is then judged like any line.
 * - The day an addon ended is kept (mod_relical_ends) as its final charge
 *   first settled it, so a later settle never charges past it.
 * - Times are 'Y-m-d H:i:s' in the installation's time zone.
 */
final class ChargeLedger
{
    public const VOID_NOT_ADDED = 'not-added';
    public const VOID_INVOICE_CANCELLED = 'invoice-cancelled';
    public const VOID_ITEM_GONE = 'item-gone';
    public const VOID_ITEM_CANCELLED = 'item-cancelled';
    public const VOID_REINVOICED = 'invoiced-again-after-reversal';
    public const VOID_PAID_BEFORE_LINES = 'paid-before-lines';
    public const VOID_REBILL_WITHDRAWN = 'rebill-withdrawn';
    /** A billable item WHMCS will not invoice (set to Don't Invoice). */
    public const VOID_NOT_INVOICED = 'billable-not-invoiced';

    private const SLOTS = 'mod_relical_slots';
    private const CHARGES = 'mod_relical_charges';
    private const REBILLS = 'mod_relical_rebills';
    private const ENDS = 'mod_relical_ends';

    /** Void charges whose blocks are never billed again. */
    public const NOT_BILLED_AGAIN = [self::VOID_REBILL_WITHDRAWN, self::VOID_PAID_BEFORE_LINES];
    private const TIME = 'Y-m-d H:i:s';

    /** @var \Closure(): \DateTimeImmutable */
    private readonly \Closure $clock;

    /**
     * @param (\Closure(): \DateTimeImmutable)|null $clock
     */
    public function __construct(
        private readonly Connection $db,
        private readonly \DateTimeZone $zone,
        ?\Closure $clock = null,
    ) {
        $this->clock = $clock ?? static fn (): \DateTimeImmutable => new \DateTimeImmutable('now');
    }

    // ---- reads ----

    /** @return list<Slot> the addon's stored slots, in start order */
    public function slots(int $addonId): array
    {
        $out = [];
        foreach ($this->db->table(self::SLOTS)->where('addon_id', $addonId)->orderBy('slot_start')->get() as $row) {
            $out[] = self::slot((array) $row);
        }

        return $out;
    }

    public function slotCharged(int $addonId, string $slotStart): ?int
    {
        $value = $this->db->table(self::SLOTS)->where('addon_id', $addonId)->where('slot_start', Day::check($slotStart))->value('charged_blocks');

        return $value === null ? null : self::whole($value);
    }

    /** @return list<ChargeRow> every row of the addon, in id order */
    public function rows(int $addonId): array
    {
        return $this->list($this->db->table(self::CHARGES)->where('addon_id', $addonId)->orderBy('id')->get());
    }

    /** @return list<Charge> the addon's rows as the planner counts them */
    public function charges(int $addonId): array
    {
        return array_map(static fn (ChargeRow $r): Charge => $r->charge(), $this->rows($addonId));
    }

    public function row(int $id): ?ChargeRow
    {
        $row = $this->db->table(self::CHARGES)->where('id', $id)->first();

        return $row === null ? null : self::chargeRow((array) $row);
    }

    /** @return list<ChargeRow> the rows of one line group, in id order */
    public function group(string $lineGroup): array
    {
        return $this->list($this->db->table(self::CHARGES)->where('line_group', $lineGroup)->orderBy('id')->get());
    }

    /**
     * @param list<int> $itemIds
     * @return list<ChargeRow> the rows added as these invoice items, any state
     */
    public function onItems(array $itemIds): array
    {
        if ($itemIds === []) {
            return [];
        }

        return $this->list($this->db->table(self::CHARGES)->whereIn('invoice_item_id', $itemIds)->orderBy('id')->get());
    }

    /**
     * @param list<int> $billableIds
     * @return list<ChargeRow> the rows added as these billable items, any state
     */
    public function onBillables(array $billableIds): array
    {
        if ($billableIds === []) {
            return [];
        }

        return $this->list($this->db->table(self::CHARGES)->whereIn('billable_id', $billableIds)->orderBy('id')->get());
    }

    /** @return list<ChargeRow> the rows first added to this invoice, any state */
    public function addedTo(int $invoiceId): array
    {
        return $this->list($this->db->table(self::CHARGES)->where('invoice_id', $invoiceId)->orderBy('id')->get());
    }

    /** @return list<ChargeRow> the live rows that bill again blocks $chargeId billed */
    public function rebillsOf(int $chargeId): array
    {
        $ids = array_map(
            static fn (mixed $id): int => self::whole($id),
            $this->db->table(self::REBILLS)->where('void_id', $chargeId)->orderBy('rebill_id')->pluck('rebill_id')->all(),
        );
        if ($ids === []) {
            return [];
        }

        return $this->list(
            $this->db->table(self::CHARGES)
                ->whereIn('id', $ids)
                ->where('state', '<>', Charge::STATE_VOID)
                ->orderBy('id')
                ->get()
        );
    }

    /**
     * What a charge bills again: [void charge id => blocks], whatever the
     * state of either charge.
     *
     * @return array<int, int>
     */
    public function covers(int $chargeId): array
    {
        $out = [];
        foreach ($this->db->table(self::REBILLS)->where('rebill_id', $chargeId)->orderBy('void_id')->get() as $row) {
            $r = (array) $row;
            $out[self::whole($r['void_id'] ?? null)] = self::whole($r['blocks'] ?? null);
        }

        return $out;
    }

    /**
     * Every re-bill link of the addon's charges: [re-bill id, void id,
     * blocks], in re-bill order.
     *
     * @return list<array{0: int, 1: int, 2: int}>
     */
    public function links(int $addonId): array
    {
        $rows = $this->db->table(self::REBILLS)
            ->join(self::CHARGES, self::CHARGES . '.id', '=', self::REBILLS . '.rebill_id')
            ->where(self::CHARGES . '.addon_id', $addonId)
            ->orderBy(self::REBILLS . '.rebill_id')
            ->orderBy(self::REBILLS . '.void_id')
            ->get([self::REBILLS . '.rebill_id', self::REBILLS . '.void_id', self::REBILLS . '.blocks']);
        $out = [];
        foreach ($rows as $row) {
            $r = (array) $row;
            $out[] = [self::whole($r['rebill_id'] ?? null), self::whole($r['void_id'] ?? null), self::whole($r['blocks'] ?? null)];
        }

        return $out;
    }

    /**
     * The most blocks the slot was ever charged up to (the highest
     * blocks_after of its rows, any state); null when no row records it.
     */
    public function slotHighest(int $addonId, string $slotStart): ?int
    {
        $value = $this->db->table(self::CHARGES)
            ->where('addon_id', $addonId)
            ->where('slot_start', Day::check($slotStart))
            ->max('blocks_after');

        return $value === null ? null : self::whole(is_int($value) ? $value : (string) $value);
    }

    /**
     * The line groups with a row still `adding` that was written, and sent
     * if it was, before $before: [line group, addon id], oldest first.
     *
     * @return list<array{0: string, 1: int}>
     */
    public function addingBefore(\DateTimeImmutable $before): array
    {
        $at = $this->time($before);
        $rows = $this->db->table(self::CHARGES)
            ->where('state', Charge::STATE_ADDING)
            ->where('created_at', '<', $at)
            ->where(static function ($q) use ($at): void {
                $q->whereNull('sent_at')->orWhere('sent_at', '<', $at);
            })
            ->orderBy('id')
            ->get(['line_group', 'addon_id']);
        $out = [];
        foreach ($rows as $row) {
            $r = (array) $row;
            $group = self::text($r['line_group'] ?? null);
            $out[$group] = [$group, self::whole($r['addon_id'] ?? null)];
        }

        return array_values($out);
    }

    /**
     * The `adding` rows of a line group when every one of them was written,
     * and sent if it was, before $before; none when any is younger (a hook
     * may still be adding it).
     *
     * @return list<ChargeRow>
     */
    public function settleable(string $lineGroup, \DateTimeImmutable $before): array
    {
        $at = $this->time($before);
        $rows = array_values(array_filter($this->group($lineGroup), static fn (ChargeRow $r): bool => $r->state === Charge::STATE_ADDING));
        foreach ($rows as $row) {
            if (strcmp($row->createdAt, $at) >= 0 || ($row->sentAt !== null && strcmp($row->sentAt, $at) >= 0)) {
                return [];
            }
        }

        return $rows;
    }

    /** The local day the addon ended, as kept by keepEnd(); null when none is kept. */
    public function endDay(int $addonId): ?string
    {
        $value = $this->db->table(self::ENDS)->where('addon_id', $addonId)->value('end_day');

        return $value === null ? null : substr(self::text($value), 0, 10);
    }

    /**
     * The local day the addon was last seen live again after an end
     * (liveAgain()); null when it never was.
     */
    public function liveSince(int $addonId): ?string
    {
        $value = $this->db->table(self::ENDS)->where('addon_id', $addonId)->value('live_since');

        return $value === null ? null : substr(self::text($value), 0, 10);
    }

    /** @return list<int> the addons whose end is kept, in id order */
    public function endedAddons(): array
    {
        return array_map(
            static fn (mixed $id): int => self::whole($id),
            $this->db->table(self::ENDS)->whereNotNull('end_day')->orderBy('addon_id')->pluck('addon_id')->all(),
        );
    }

    /**
     * Whether the end of an addon still needs its final charger: no end is
     * kept, or no settle of it completed; the end is within the $months the
     * daily reconciliation re-checks charges for (a charge WHMCS undid
     * without a hook is found only by checking it); or a charge of the
     * addon is still `adding`, or was voided after the last settle began.
     */
    public function finalDue(int $addonId, \DateTimeImmutable $now, int $months): bool
    {
        $end = $this->db->table(self::ENDS)->where('addon_id', $addonId)->first();
        $e = $end === null ? [] : (array) $end;
        if (($e['end_day'] ?? null) === null || ($e['settled_at'] ?? null) === null) {
            return true;
        }
        $since = Day::of($now->setTimezone($this->zone)->modify(sprintf('-%d months', $months)), $this->zone);
        if (strcmp(substr(self::text($e['end_day']), 0, 10), $since) >= 0) {
            return true;
        }
        $settled = self::text($e['settled_at']);

        return $this->db->table(self::CHARGES)
            ->where('addon_id', $addonId)
            ->where(static function ($q) use ($settled): void {
                $q->where('state', Charge::STATE_ADDING)->orWhere('voided_at', '>=', $settled);
            })
            ->exists();
    }

    // ---- writes, under the binding row lock ----

    /**
     * Keeps the local day the addon ended, replacing the one kept before;
     * the end is to be settled again.
     */
    public function keepEnd(int $addonId, string $day): void
    {
        $this->inTransaction();
        Day::check($day);
        $values = ['end_day' => $day, 'recorded_at' => $this->time(($this->clock)()), 'settled_at' => null];
        if ($this->db->table(self::ENDS)->where('addon_id', $addonId)->exists()) {
            $this->db->table(self::ENDS)->where('addon_id', $addonId)->update($values);

            return;
        }
        $this->db->table(self::ENDS)->insert(['addon_id' => $addonId] + $values);
    }

    /**
     * The addon is live again on $day: the end kept for it no longer
     * stands, so a later end is settled to its own day, and a termination
     * date older than $day no longer counts. Nothing is written when no end
     * is kept.
     */
    public function liveAgain(int $addonId, string $day): void
    {
        $this->inTransaction();
        Day::check($day);
        $this->db->table(self::ENDS)
            ->where('addon_id', $addonId)
            ->whereNotNull('end_day')
            ->update(['end_day' => null, 'live_since' => $day, 'settled_at' => null, 'recorded_at' => $this->time(($this->clock)())]);
    }

    /**
     * A settle of the kept end that began at $began completed: until a
     * charge of the addon is voided or left `adding` after it, the end
     * needs no settle once it is older than the re-check window.
     */
    public function endSettled(int $addonId, string $day, \DateTimeImmutable $began): void
    {
        $this->inTransaction();
        $this->db->table(self::ENDS)
            ->where('addon_id', $addonId)
            ->where('end_day', Day::check($day))
            ->update(['settled_at' => $this->time($began)]);
    }

    /**
     * Points the confirmed rows raised as the billable item, and not yet
     * followed to an invoice item, at the invoice item WHMCS made of it.
     * The number of rows pointed.
     */
    public function linkBillable(int $addonId, int $billableId, int $itemId): int
    {
        $this->inTransaction();

        return $this->db->table(self::CHARGES)
            ->where('addon_id', $addonId)
            ->where('billable_id', $billableId)
            ->where('state', Charge::STATE_CONFIRMED)
            ->whereNull('invoice_item_id')
            ->update(['invoice_item_id' => $itemId]);
    }

    /**
     * The invoice line a line group raised as a billable item was followed
     * to is gone, and WHMCS will invoice the billable item again: its
     * confirmed rows are followed afresh to the next line WHMCS makes of
     * it. The number of rows unlinked.
     */
    public function unlinkBillable(string $lineGroup): int
    {
        $this->inTransaction();

        return $this->db->table(self::CHARGES)
            ->where('line_group', $lineGroup)
            ->where('state', Charge::STATE_CONFIRMED)
            ->whereNotNull('billable_id')
            ->update(['invoice_item_id' => null]);
    }

    /**
     * Points the void rows of a line group that were never followed to an
     * invoice line (a billable item WHMCS would not invoice) at the line
     * WHMCS has made of it after all, so they can be brought back to live.
     * The number of rows pointed.
     */
    public function pointVoid(string $lineGroup, int $itemId): int
    {
        $this->inTransaction();

        return $this->db->table(self::CHARGES)
            ->where('line_group', $lineGroup)
            ->where('state', Charge::STATE_VOID)
            ->where('void_reason', self::VOID_NOT_INVOICED)
            ->whereNotNull('billable_id')
            ->whereNull('invoice_item_id')
            ->update(['invoice_item_id' => $itemId]);
    }

    /**
     * Keeps the day a slot's shortfall began (null: it has none), storing
     * the slot with its terms when it has no row yet; a stored slot is
     * changed with a compare-and-set on its version. Nothing is written
     * when the slot already holds that day.
     */
    public function keepShortfall(int $addonId, Slot $slot, ?string $since): void
    {
        $this->inTransaction();
        if ($since !== null) {
            Day::check($since);
        }
        if (!$slot->isStored()) {
            $this->storeSlot($addonId, $slot->withShortfallSince($since));

            return;
        }
        if ($slot->shortfallSince() === $since) {
            return;
        }
        $changed = $this->db->table(self::SLOTS)
            ->where('addon_id', $addonId)
            ->where('slot_start', $slot->start())
            ->where('version', (int) $slot->version())
            ->update([
                'shortfall_since' => $since === null ? null : $since . ' 00:00:00',
                'version' => (int) $slot->version() + 1,
            ]);
        if ($changed !== 1) {
            throw new \RuntimeException('Slot ' . $slot->start() . ' of addon #' . $addonId . ' changed meanwhile; nothing was written');
        }
    }

    /**
     * Stores the planned charges as `adding` rows of one line group (with
     * any slot they need), and the slots' new counts. Each charge covers
     * the blocks of its slot's void charges that no live charge bills again
     * yet, oldest first, up to its own blocks. $seenItemId is the highest
     * item id the invoice carried when the rows were planned.
     *
     * @param list<PlannedCharge>  $charges
     * @return list<int> the new row ids, in the order given
     */
    public function add(int $addonId, array $charges, ?int $invoiceId, string $lineGroup, string $description, ?int $seenItemId = null): array
    {
        $this->inTransaction();
        $ids = [];
        $touched = [];
        foreach ($charges as $planned) {
            $slot = $planned->slot();
            $this->storeSlot($addonId, $slot);
            $covers = $this->uncovered($addonId, $slot->start(), $planned->deltaBlocks());
            $id = $this->insert($addonId, $slot->start(), $planned->deltaBlocks(), $planned->amountCents(), $planned->kind(), $invoiceId, $lineGroup, $description, array_key_first($covers), $planned->blocksAfter(), $seenItemId);
            $this->link($id, $covers);
            $ids[] = $id;
            $touched[$slot->start()] = true;
        }
        $this->recount($addonId, array_keys($touched));

        return $ids;
    }

    /**
     * New `adding` rows for a billable item that bill exactly what $of
     * billed, each marked as the re-bill of its row (rebill_of) and taking
     * over what its row billed again, so a void charge it covered stays
     * covered.
     *
     * @param list<ChargeRow> $of
     * @return list<int>
     */
    public function addCopies(int $addonId, array $of, string $lineGroup, string $description): array
    {
        $this->inTransaction();
        $ids = [];
        $touched = [];
        foreach ($of as $row) {
            if ($row->addonId !== $addonId) {
                throw new \InvalidArgumentException('Charge #' . $row->id . ' is not of addon #' . $addonId);
            }
            $id = $this->insert($addonId, $row->slotStart, $row->deltaBlocks, $row->amountCents, $row->kind, null, $lineGroup, $description, $row->id, $row->blocksAfter, null);
            $this->link($id, $this->covers($row->id));
            $ids[] = $id;
            $touched[$row->slotStart] = true;
        }
        $this->recount($addonId, array_keys($touched));

        return $ids;
    }

    /**
     * Confirms the `adding` rows of a line group with the item (or billable
     * item) they were added as; a compare-and-set, so rows another process
     * released or confirmed meanwhile are left as they are. The number of
     * rows confirmed.
     */
    public function confirm(string $lineGroup, ?int $itemId, ?int $billableId = null): int
    {
        if (($itemId === null) === ($billableId === null)) {
            throw new \InvalidArgumentException('A charge is confirmed as an invoice item or as a billable item');
        }

        return $this->db->table(self::CHARGES)
            ->where('line_group', $lineGroup)
            ->where('state', Charge::STATE_ADDING)
            ->update([
                'state' => Charge::STATE_CONFIRMED,
                'invoice_item_id' => $itemId,
                'billable_id' => $billableId,
                'confirmed_at' => $this->time(($this->clock)()),
            ]);
    }

    /**
     * Marks the `adding` rows of a line group as being sent to WHMCS (the
     * line or billable item is about to be added); a compare-and-set, so a
     * group the resolver released, or one already sent, is not marked. The
     * number of rows marked: the caller sends the group only when it is
     * all of them.
     */
    public function markSent(int $addonId, string $lineGroup): int
    {
        $this->inTransaction();

        return $this->db->table(self::CHARGES)
            ->where('addon_id', $addonId)
            ->where('line_group', $lineGroup)
            ->where('state', Charge::STATE_ADDING)
            ->whereNull('sent_at')
            ->update(['sent_at' => $this->time(($this->clock)())]);
    }

    /**
     * Voids the `adding` rows of a line group (nothing was added as them).
     * The number of rows voided.
     */
    public function release(int $addonId, string $lineGroup, string $reason): int
    {
        $this->inTransaction();
        $starts = $this->startsOf($this->db->table(self::CHARGES)->where('line_group', $lineGroup)->where('state', Charge::STATE_ADDING)->get());
        $count = $this->db->table(self::CHARGES)
            ->where('addon_id', $addonId)
            ->where('line_group', $lineGroup)
            ->where('state', Charge::STATE_ADDING)
            ->update(['state' => Charge::STATE_VOID, 'void_reason' => $reason, 'voided_at' => $this->time(($this->clock)())]);
        $this->recount($addonId, $starts);

        return $count;
    }

    /**
     * Voids live rows of the addon: their blocks no longer count in their
     * slots, so they are charged again. The number of rows voided.
     *
     * @param list<int> $ids
     */
    public function void(int $addonId, array $ids, string $reason): int
    {
        $this->inTransaction();
        if ($ids === []) {
            return 0;
        }
        $starts = $this->startsOf($this->db->table(self::CHARGES)->where('addon_id', $addonId)->whereIn('id', $ids)->get());
        $count = $this->db->table(self::CHARGES)
            ->where('addon_id', $addonId)
            ->whereIn('id', $ids)
            ->where('state', '<>', Charge::STATE_VOID)
            ->update(['state' => Charge::STATE_VOID, 'void_reason' => $reason, 'voided_at' => $this->time(($this->clock)())]);
        $this->recount($addonId, $starts);

        return $count;
    }

    /**
     * Brings void rows that were confirmed back to live (an invoice that
     * is no longer cancelled). The number of rows brought back.
     *
     * @param list<int> $ids
     */
    public function unvoid(int $addonId, array $ids): int
    {
        $this->inTransaction();
        if ($ids === []) {
            return 0;
        }
        $starts = $this->startsOf($this->db->table(self::CHARGES)->where('addon_id', $addonId)->whereIn('id', $ids)->get());
        $count = $this->db->table(self::CHARGES)
            ->where('addon_id', $addonId)
            ->whereIn('id', $ids)
            ->where('state', Charge::STATE_VOID)
            ->whereNotNull('invoice_item_id')
            ->update(['state' => Charge::STATE_CONFIRMED, 'void_reason' => null, 'voided_at' => null]);
        $this->recount($addonId, $starts);

        return $count;
    }

    /**
     * Points the rows of a line group at the item WHMCS now holds their
     * line as (a split or merge replaced the item).
     */
    public function repoint(string $lineGroup, int $itemId): int
    {
        $this->inTransaction();

        return $this->db->table(self::CHARGES)
            ->where('line_group', $lineGroup)
            ->where('state', Charge::STATE_CONFIRMED)
            ->update(['invoice_item_id' => $itemId]);
    }

    // ---- internals ----

    /**
     * The void rows of a slot whose blocks no live charge bills again, up
     * to $blocks in all, oldest first: [void id => blocks].
     *
     * @return array<int, int>
     */
    private function uncovered(int $addonId, string $slotStart, int $blocks): array
    {
        $voids = $this->list(
            $this->db->table(self::CHARGES)
                ->where('addon_id', $addonId)
                ->where('slot_start', $slotStart)
                ->where('state', Charge::STATE_VOID)
                ->orderBy('id')
                ->get()
        );
        $out = [];
        foreach ($voids as $void) {
            if ($blocks < 1) {
                break;
            }
            if (in_array($void->voidReason, self::NOT_BILLED_AGAIN, true)) {
                continue;
            }
            $covered = 0;
            foreach ($this->rebillsOf($void->id) as $live) {
                $covered += $this->covers($live->id)[$void->id] ?? 0;
            }
            $free = $void->deltaBlocks - $covered;
            if ($free < 1) {
                continue;
            }
            $take = min($free, $blocks);
            $out[$void->id] = $take;
            $blocks -= $take;
        }

        return $out;
    }

    /** @param array<int, int> $covers void id => blocks */
    private function link(int $rebillId, array $covers): void
    {
        foreach ($covers as $voidId => $blocks) {
            $this->db->table(self::REBILLS)->insert(['rebill_id' => $rebillId, 'void_id' => $voidId, 'blocks' => $blocks]);
        }
    }

    private function storeSlot(int $addonId, Slot $slot): void
    {
        $exists = $this->db->table(self::SLOTS)->where('addon_id', $addonId)->where('slot_start', $slot->start())->exists();
        if ($exists) {
            if (!$slot->isStored()) {
                throw new \RuntimeException('Slot ' . $slot->start() . ' of addon #' . $addonId . ' was stored meanwhile; plan again');
            }

            return;
        }
        $this->db->table(self::SLOTS)->insert([
            'addon_id' => $addonId,
            'slot_start' => $slot->start(),
            'slot_end' => $slot->end(),
            'terms_id' => $slot->termsId(),
            'currency_code' => $slot->currency(),
            'block_cents' => $slot->blockCents(),
            'block_bytes' => $slot->blockBytes(),
            'floor_blocks' => $slot->floorBlocks(),
            'charged_blocks' => 0,
            'shortfall_since' => $slot->shortfallSince() === null ? null : $slot->shortfallSince() . ' 00:00:00',
            'version' => 0,
        ]);
    }

    private function insert(
        int $addonId,
        string $slotStart,
        int $delta,
        int $cents,
        string $kind,
        ?int $invoiceId,
        string $lineGroup,
        string $description,
        ?int $rebillOf,
        ?int $blocksAfter,
        ?int $seenItemId,
    ): int {
        if ($delta < 1 || $cents < 1) {
            throw new \InvalidArgumentException('A charge adds at least one block at a price above zero');
        }

        return (int) $this->db->table(self::CHARGES)->insertGetId([
            'addon_id' => $addonId,
            'slot_start' => $slotStart,
            'delta_blocks' => $delta,
            'amount_cents' => $cents,
            'kind' => $kind,
            'state' => Charge::STATE_ADDING,
            'invoice_id' => $invoiceId,
            'invoice_item_id' => null,
            'billable_id' => null,
            'line_group' => $lineGroup,
            'rebill_of' => $rebillOf,
            'void_reason' => null,
            'created_at' => $this->time(($this->clock)()),
            'confirmed_at' => null,
            'voided_at' => null,
            'line_description' => $description,
            'blocks_after' => $blocksAfter,
            'sent_at' => null,
            'seen_item_id' => $seenItemId,
        ]);
    }

    /**
     * Writes each slot's charged_blocks as the sum of its live rows, with a
     * compare-and-set on its version.
     *
     * @param list<string> $starts
     */
    private function recount(int $addonId, array $starts): void
    {
        foreach (array_unique($starts) as $start) {
            $slot = $this->db->table(self::SLOTS)->where('addon_id', $addonId)->where('slot_start', $start)->first();
            if ($slot === null) {
                throw new \RuntimeException('A charge of addon #' . $addonId . ' names slot ' . $start . ', which is not stored');
            }
            $version = self::whole(((array) $slot)['version'] ?? null);
            $live = $this->db->table(self::CHARGES)
                ->where('addon_id', $addonId)
                ->where('slot_start', $start)
                ->where('state', '<>', Charge::STATE_VOID)
                ->sum('delta_blocks');
            $changed = $this->db->table(self::SLOTS)
                ->where('addon_id', $addonId)
                ->where('slot_start', $start)
                ->where('version', $version)
                ->update(['charged_blocks' => self::whole($live), 'version' => $version + 1]);
            if ($changed !== 1) {
                throw new \RuntimeException('Slot ' . $start . ' of addon #' . $addonId . ' changed meanwhile; nothing was written');
            }
        }
    }

    /**
     * @param iterable<mixed> $rows
     * @return list<string>
     */
    private function startsOf(iterable $rows): array
    {
        $starts = [];
        foreach ($rows as $row) {
            $starts[] = substr(self::text(((array) $row)['slot_start'] ?? null), 0, 10);
        }

        return array_values(array_unique($starts));
    }

    private function inTransaction(): void
    {
        if ($this->db->transactionLevel() === 0) {
            throw new \LogicException('Charges are changed only inside a transaction that holds the binding row lock');
        }
    }

    /**
     * @param iterable<mixed> $rows
     * @return list<ChargeRow>
     */
    private function list(iterable $rows): array
    {
        $out = [];
        foreach ($rows as $row) {
            $out[] = self::chargeRow((array) $row);
        }

        return $out;
    }

    /** @param array<mixed> $r */
    private static function slot(array $r): Slot
    {
        $since = $r['shortfall_since'] ?? null;

        return Slot::stored(
            substr(self::text($r['slot_start'] ?? null), 0, 10),
            substr(self::text($r['slot_end'] ?? null), 0, 10),
            self::whole($r['terms_id'] ?? null),
            self::text($r['currency_code'] ?? null),
            self::whole($r['block_cents'] ?? null),
            self::whole($r['block_bytes'] ?? null),
            self::whole($r['floor_blocks'] ?? null),
            $since === null ? null : substr(self::text($since), 0, 10),
            self::whole($r['version'] ?? null),
        );
    }

    /** @param array<mixed> $r */
    private static function chargeRow(array $r): ChargeRow
    {
        return new ChargeRow(
            self::whole($r['id'] ?? null),
            self::whole($r['addon_id'] ?? null),
            substr(self::text($r['slot_start'] ?? null), 0, 10),
            self::whole($r['delta_blocks'] ?? null),
            self::whole($r['amount_cents'] ?? null),
            self::text($r['kind'] ?? null),
            self::text($r['state'] ?? null),
            self::maybe($r['invoice_id'] ?? null),
            self::maybe($r['invoice_item_id'] ?? null),
            self::maybe($r['billable_id'] ?? null),
            self::text($r['line_group'] ?? null),
            self::maybe($r['rebill_of'] ?? null),
            isset($r['void_reason']) ? self::text($r['void_reason']) : null,
            self::text($r['created_at'] ?? null),
            isset($r['confirmed_at']) ? self::text($r['confirmed_at']) : null,
            isset($r['voided_at']) ? self::text($r['voided_at']) : null,
            isset($r['line_description']) ? self::text($r['line_description']) : '',
            self::maybe($r['blocks_after'] ?? null),
            isset($r['sent_at']) ? self::text($r['sent_at']) : null,
            self::maybe($r['seen_item_id'] ?? null),
        );
    }

    private function time(\DateTimeImmutable $moment): string
    {
        return $moment->setTimezone($this->zone)->format(self::TIME);
    }

    private static function maybe(mixed $value): ?int
    {
        return $value === null ? null : self::whole($value);
    }

    private static function whole(mixed $value): int
    {
        if (is_int($value)) {
            return $value;
        }
        if (is_string($value) && preg_match('/^[0-9]{1,19}$/D', $value) === 1) {
            return (int) $value;
        }
        throw new \UnexpectedValueException('A ledger column is not a whole number: ' . var_export($value, true));
    }

    private static function text(mixed $value): string
    {
        if (!is_string($value)) {
            throw new \UnexpectedValueException('A ledger column is not text: ' . var_export($value, true));
        }

        return $value;
    }
}
