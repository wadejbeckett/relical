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

    private const SLOTS = 'mod_relical_slots';
    private const CHARGES = 'mod_relical_charges';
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

    /** @return list<ChargeRow> the live rows that bill again what $chargeId billed */
    public function rebillsOf(int $chargeId): array
    {
        return $this->list(
            $this->db->table(self::CHARGES)
                ->where('rebill_of', $chargeId)
                ->where('state', '<>', Charge::STATE_VOID)
                ->orderBy('id')
                ->get()
        );
    }

    /**
     * The line groups with a row still `adding` that was written before
     * $before: [line group, addon id], oldest first.
     *
     * @return list<array{0: string, 1: int}>
     */
    public function addingBefore(\DateTimeImmutable $before): array
    {
        $rows = $this->db->table(self::CHARGES)
            ->where('state', Charge::STATE_ADDING)
            ->where('created_at', '<', $this->time($before))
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
     * The void row of a slot that no live row bills again yet, oldest
     * first, leaving out $taken: what a new charge on the slot re-bills.
     *
     * @param list<int> $taken
     */
    public function rebillTarget(int $addonId, string $slotStart, array $taken = []): ?ChargeRow
    {
        $rows = $this->db->table(self::CHARGES)
            ->where('addon_id', $addonId)
            ->where('slot_start', Day::check($slotStart))
            ->where('state', Charge::STATE_VOID)
            ->orderBy('id')
            ->get();
        foreach ($this->list($rows) as $void) {
            if (in_array($void->id, $taken, true) || $this->rebillsOf($void->id) !== []) {
                continue;
            }

            return $void;
        }

        return null;
    }

    // ---- writes, under the binding row lock ----

    /**
     * Stores the planned charges as `adding` rows of one line group (with
     * any slot they need), and the slots' new counts. $rebillOf maps the
     * index of a planned charge to the void row it bills again.
     *
     * @param list<PlannedCharge>  $charges
     * @param array<int, int>      $rebillOf
     * @return list<int> the new row ids, in the order given
     */
    public function add(int $addonId, array $charges, ?int $invoiceId, string $lineGroup, string $description, array $rebillOf = []): array
    {
        $this->inTransaction();
        $ids = [];
        $touched = [];
        foreach ($charges as $i => $planned) {
            $slot = $planned->slot();
            $this->storeSlot($addonId, $slot);
            $ids[] = $this->insert($addonId, $slot->start(), $planned->deltaBlocks(), $planned->amountCents(), $planned->kind(), $invoiceId, $lineGroup, $description, $rebillOf[$i] ?? null);
            $touched[$slot->start()] = true;
        }
        $this->recount($addonId, array_keys($touched));

        return $ids;
    }

    /**
     * New `adding` rows for a billable item that bill exactly what $of
     * billed, each marked as the re-bill of its row.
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
            $ids[] = $this->insert($addonId, $row->slotStart, $row->deltaBlocks, $row->amountCents, $row->kind, null, $lineGroup, $description, $row->id);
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
