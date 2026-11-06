<?php

// SPDX-License-Identifier: GPL-3.0-or-later

declare(strict_types=1);

namespace WHMCS\Module\Server\Relical\Billing;

use Illuminate\Database\Connection;
use WHMCS\Module\Server\Relical\Support\DifferenceRecorder;
use WHMCS\Module\Server\Relical\Support\DifferenceTable;
use WHMCS\Module\Server\Relical\Support\Factory;
use WHMCS\Module\Server\Relical\Support\Settings;
use WHMCS\Module\Server\Relical\Text\ClientText;
use WHMCS\Module\Server\Relical\Whmcs\AddonRow;
use WHMCS\Module\Server\Relical\Whmcs\ApiInvoice;
use WHMCS\Module\Server\Relical\Whmcs\BindingRow;
use WHMCS\Module\Server\Relical\Whmcs\CapsuleRepository;
use WHMCS\Module\Server\Relical\Whmcs\DateFormat;
use WHMCS\Module\Server\Relical\Whmcs\InvoiceApi;
use WHMCS\Module\Server\Relical\Whmcs\InvoiceItemRow;
use WHMCS\Module\Server\Relical\Whmcs\InvoiceRow;
use WHMCS\Module\Server\Relical\Whmcs\Repository;

/**
 * The storage lines of a new invoice (plan D3.3, the InvoiceCreation hook).
 *
 * For every line of the invoice that is a Relical addon's own line
 * (`tblinvoiceitems.type` Addon, relid the addon, of a client in scope):
 *
 * 1. The addon's charges are judged first (ItemTracker), so a charge WHMCS
 *    has undone (a deleted line, a cancelled invoice, a period invoiced
 *    again after a reversal) is charged again here.
 * 2. The period comes from the line's closing "(start - end)" in WHMCS's
 *    date format; a line whose period cannot be read covers its due date
 *    to the day before the addon's next due date after it, never fewer
 *    months than its cycle, and is listed.
 * 3. Under the binding row lock, the charge planner gives the advance for
 *    the slots the period covers and the top-up of every started slot
 *    (ChargePlanner::forInvoiceLine), and the charges are written as
 *    `adding` rows, one line group per line: one advance line, one top-up
 *    line per slot. Nothing calls Plesk: the readings are the module's.
 * 4. After the commit, UpdateInvoice adds the lines (taxed as the addon's
 *    own line is), GetInvoice before and after gives their item ids by
 *    difference, matched by text and amount, and each group is confirmed
 *    with a compare-and-set. A group that cannot be confirmed (the resolver
 *    released it meanwhile) has its line removed again, so a line never
 *    exists without a live charge.
 * 5. An invoice already Paid gets no lines: the same charges are raised at
 *    once as billable items. One found Paid after the lines were added has
 *    them removed, their charges voided (paid-before-lines), and the same
 *    blocks raised as billable items; if WHMCS keeps the lines, they stay
 *    and the case is listed.
 *
 * Rows a crash leaves `adding` count as charged, so nothing is planned
 * twice; the resolver (ItemTracker::resolveAdding) settles them. The scope
 * guard is applied before anything but the invoice's line types and relids
 * is read, and billing_paused adds nothing (the slots wait, nothing is
 * lost).
 */
final class InvoiceCharger
{
    public const GROUP_NOT_COLLECTED = 3;
    public const GROUP_SETTINGS = 11;
    public const GROUP_REBILLS = 12;

    public const KIND_PERIOD_UNREAD = 'addon-line-period-unread';
    public const KIND_UNPRICED = 'storage-unpriced';
    public const KIND_NO_CURRENCY = 'client-currency-unknown';
    public const KIND_OTHER_CURRENCY = 'slot-in-another-currency';
    public const KIND_OTHER_CLIENT = 'addon-line-of-another-client';
    public const KIND_LINE_FAILED = 'storage-line-failed';
    public const KIND_LINES_ON_PAID = 'storage-lines-on-paid-invoice';
    public const KIND_REBILLED = 'storage-rebilled';

    public const MODULE = 'relical';

    private const ENDED = ['Terminated', 'Cancelled', 'Fraud', 'Completed'];

    /** @var \Closure(): \DateTimeImmutable */
    private readonly \Closure $clock;

    /**
     * @param (\Closure(): \DateTimeImmutable)|null $clock Factory::now() when null
     */
    public function __construct(
        private readonly Repository $whmcs,
        private readonly ChargeLedger $ledger,
        private readonly ReadingStore $readings,
        private readonly TermsStore $terms,
        private readonly ItemTracker $tracker,
        private readonly InvoiceApi $api,
        private readonly DifferenceRecorder $differences,
        private readonly \DateTimeZone $zone,
        ?\Closure $clock = null,
    ) {
        $this->clock = $clock ?? static fn (): \DateTimeImmutable => Factory::now();
    }

    /** The charger on WHMCS's own database, API, time zone and clock. */
    public static function fromWhmcs(): self
    {
        [$whmcs, $ledger, $tracker, $api, $differences, $zone, $clock, $db] = self::parts();

        return new self(
            $whmcs,
            $ledger,
            new ReadingStore($db, $zone),
            new TermsStore($db, $whmcs, $clock),
            $tracker,
            $api,
            $differences,
            $zone,
            $clock,
        );
    }

    /** The tracker on WHMCS's own database, API and clock. */
    public static function trackerFromWhmcs(): ItemTracker
    {
        return self::parts()[2];
    }

    /**
     * @return array{0: CapsuleRepository, 1: ChargeLedger, 2: ItemTracker, 3: InvoiceApi, 4: DifferenceTable, 5: \DateTimeZone, 6: \Closure(): \DateTimeImmutable, 7: Connection}
     */
    private static function parts(): array
    {
        $db = \WHMCS\Database\Capsule::connection();
        if (!$db instanceof Connection) {
            throw new \LogicException('WHMCS gave no database connection');
        }
        $zone = Day::installationZone();
        $clock = static fn (): \DateTimeImmutable => Factory::now();
        $whmcs = new CapsuleRepository($db, $clock);
        $ledger = new ChargeLedger($db, $zone, $clock);
        $api = new InvoiceApi();
        $differences = new DifferenceTable(static fn (): Connection => $db, $zone);

        return [$whmcs, $ledger, new ItemTracker($whmcs, $ledger, $api, $differences, $clock), $api, $differences, $zone, $clock, $db];
    }

    /**
     * Adds the storage lines of every Relical addon line of the invoice.
     * The number of lines and billable items added.
     */
    public function onInvoiceCreation(int $invoiceId): int
    {
        $settings = Settings::load($this->whmcs);
        if (!$settings->scopeValid() || $settings->billingPaused()) {
            return 0;
        }
        // Only the line types, relids and clients are read before the scope
        // guard has passed a line (plan D8).
        $candidates = [];
        foreach ($this->whmcs->invoiceItems($invoiceId) as $item) {
            if ($item->type === 'Addon' && $item->relId > 0 && $settings->inScope($item->clientId)) {
                $candidates[] = $item;
            }
        }
        if ($candidates === []) {
            return 0;
        }
        $invoice = $this->whmcs->invoice($invoiceId);
        if ($invoice === null || !$settings->inScope($invoice->clientId)) {
            return 0;
        }

        $lines = [];
        foreach ($candidates as $item) {
            $addon = $this->whmcs->addon($item->relId);
            if ($addon === null || $this->whmcs->addonProduct($addon->addonProductId)?->module !== self::MODULE) {
                continue;
            }
            if ($addon->clientId !== $invoice->clientId || $item->clientId !== $invoice->clientId) {
                $this->record(self::GROUP_NOT_COLLECTED, self::KIND_OTHER_CLIENT, sprintf(
                    'Invoice #%d of client #%d carries a line of addon #%d, which belongs to client #%d; no storage is added to it.',
                    $invoiceId,
                    $invoice->clientId,
                    $addon->id,
                    $addon->clientId
                ), $addon->id);
                continue;
            }
            $lines[] = [$item, $addon];
        }
        if ($lines === []) {
            return 0;
        }

        // A settings change not yet frozen takes effect before any charge
        // is planned (W4); sync reads the settings itself under its lock.
        $this->terms->sync('invoice');
        $dates = DateFormat::fromWhmcs($this->whmcs);

        $added = 0;
        foreach ($lines as [$item, $addon]) {
            try {
                $added += $this->chargeLine($invoice, $item, $addon, $dates);
            } catch (\Throwable $fault) {
                // One addon's failure never stops another's storage; rows
                // left `adding` are settled by the resolver.
                $this->record(self::GROUP_NOT_COLLECTED, self::KIND_LINE_FAILED, sprintf(
                    'The storage of addon #%d could not be added to invoice #%d: %s: %s',
                    $addon->id,
                    $invoice->id,
                    $fault::class,
                    $fault->getMessage()
                ), $addon->id);
            }
        }

        return $added;
    }

    private function chargeLine(InvoiceRow $invoice, InvoiceItemRow $item, AddonRow $addon, DateFormat $dates): int
    {
        $this->tracker->checkAddon($addon->id);
        if ($this->whmcs->binding($addon->id) === null) {
            // No storage before the addon has a domain (D3.1).
            return 0;
        }
        $currency = $this->whmcs->clientCurrency($addon->clientId);
        if ($currency === null) {
            $this->record(self::GROUP_SETTINGS, self::KIND_NO_CURRENCY, sprintf(
                'Client #%d has no currency WHMCS knows; no storage is added for addon #%d on invoice #%d.',
                $addon->clientId,
                $addon->id,
                $invoice->id
            ), $addon->id);

            return 0;
        }
        [$from, $to] = $this->period($item, $addon, $dates);
        $before = $this->api->invoice($invoice->id);
        $text = new ClientText($dates);
        $now = ($this->clock)();

        $groups = $this->whmcs->transaction(function () use ($invoice, $item, $addon, $currency, $from, $to, $now, $text, $before): array {
            $binding = $this->whmcs->lockBinding($addon->id);
            if ($binding === null) {
                return [];
            }
            $plan = $this->planner($addon, $item, $currency->code)->forInvoiceLine($from, $to, $now);
            if ($plan->unpricedSlots() !== []) {
                $this->record(self::GROUP_SETTINGS, self::KIND_UNPRICED, sprintf(
                    '%s: no block price is set in %s for the month slots from %s; their storage is charged once one is.',
                    $binding->domainName,
                    $currency->code,
                    implode(', ', $plan->unpricedSlots())
                ), $addon->id);
            }

            return $this->recordLines($plan, $binding, $addon, $currency->code, $invoice, $before->isPaid() ? null : $invoice->id, $from, $to, $text);
        });
        if ($groups === []) {
            return 0;
        }
        if ($before->isPaid()) {
            return $this->raiseBillable($addon, $groups);
        }

        return $this->addLines($invoice, $item, $addon, $before, $groups);
    }

    /**
     * Writes the plan as `adding` rows, one line group per line; the lines
     * to add, in order.
     *
     * @return list<array{group: string, description: string, amountCents: int, ids: list<int>, rebills: list<int>}>
     */
    private function recordLines(
        ChargePlan $plan,
        BindingRow $binding,
        AddonRow $addon,
        string $currency,
        InvoiceRow $invoice,
        ?int $onInvoice,
        string $from,
        string $to,
        ClientText $text,
    ): array {
        $advance = [];
        $topUps = [];
        foreach ($plan->charges() as $charge) {
            if ($charge->currency() !== $currency) {
                $this->record(self::GROUP_SETTINGS, self::KIND_OTHER_CURRENCY, sprintf(
                    '%s: the month slot from %s is billed in %s, the client now in %s; its %s %s is not added to invoice #%d.',
                    $binding->domainName,
                    $charge->slot()->start(),
                    $charge->currency(),
                    $currency,
                    $charge->currency(),
                    Money::format($charge->amountCents()),
                    $invoice->id
                ), $addon->id);
                continue;
            }
            if ($charge->kind() === Charge::KIND_ADVANCE) {
                $advance[] = $charge;
            } else {
                $topUps[] = [$charge];
            }
        }
        $lines = [];
        if ($advance !== []) {
            $first = $advance[0];
            $lines[] = [$advance, $text->advance(
                $binding->domainName,
                ClientText::gb($first->blocksAfter(), $first->slot()->blockBytes()),
                $from,
                $to,
            )];
        }
        foreach ($topUps as $one) {
            $charge = $one[0];
            $lines[] = [$one, $text->additional(
                $binding->domainName,
                ClientText::gb($charge->deltaBlocks(), $charge->slot()->blockBytes()),
                $charge->slot()->start(),
                $charge->slot()->end(),
            )];
        }

        $out = [];
        $taken = [];
        foreach ($lines as [$charges, $description]) {
            $rebillOf = [];
            foreach ($charges as $i => $charge) {
                $target = $this->ledger->rebillTarget($addon->id, $charge->slot()->start(), $taken);
                if ($target !== null) {
                    $rebillOf[$i] = $target->id;
                    $taken[] = $target->id;
                }
            }
            $group = self::newGroup($addon->id);
            $ids = $this->ledger->add($addon->id, $charges, $onInvoice, $group, $description, $rebillOf);
            $out[] = [
                'group' => $group,
                'description' => $description,
                'amountCents' => Money::sum(array_map(static fn (PlannedCharge $c): int => $c->amountCents(), $charges)),
                'ids' => $ids,
                'rebills' => array_values($rebillOf),
            ];
        }

        return $out;
    }

    /**
     * Adds the lines with UpdateInvoice and confirms each group with its
     * item id.
     *
     * @param list<array{group: string, description: string, amountCents: int, ids: list<int>, rebills: list<int>}> $groups
     */
    private function addLines(InvoiceRow $invoice, InvoiceItemRow $item, AddonRow $addon, ApiInvoice $before, array $groups): int
    {
        $this->api->addLines($invoice->id, array_map(
            static fn (array $g): array => ['description' => $g['description'], 'amountCents' => $g['amountCents'], 'taxed' => $item->taxed],
            $groups,
        ));
        $after = $this->api->invoice($invoice->id);

        $known = $before->lineIds();
        $new = array_values(array_filter($after->lines, static fn ($l): bool => !in_array($l->id, $known, true)));
        $confirmed = [];
        foreach ($groups as $g) {
            $itemId = null;
            foreach ($new as $i => $line) {
                if ($line->description === $g['description'] && $line->amountCents === $g['amountCents']) {
                    $itemId = $line->id;
                    unset($new[$i]);
                    break;
                }
            }
            if ($itemId === null) {
                // Not found: the resolver looks again after 30 minutes.
                continue;
            }
            if ($this->confirmed($addon->id, $g['group'], $g['ids'], $itemId)) {
                $confirmed[] = $g + ['item' => $itemId];
                $this->rebilled($addon, $g, 'invoice #' . $invoice->id);
                continue;
            }
            // The resolver released the rows meanwhile: no line may stand
            // without a live charge.
            $this->api->deleteLines($invoice->id, [$itemId]);
        }

        if ($confirmed !== [] && $after->isPaid()) {
            return $this->movePaid($invoice, $addon, $confirmed);
        }

        return count($confirmed);
    }

    /**
     * Confirms a group with its item; true when its rows are confirmed with
     * that item (by this call, or by the resolver that found the line).
     *
     * @param list<int> $ids
     */
    private function confirmed(int $addonId, string $group, array $ids, int $itemId): bool
    {
        if ($this->ledger->confirm($group, $itemId) === count($ids)) {
            return true;
        }
        foreach ($this->ledger->group($group) as $row) {
            if ($row->state !== Charge::STATE_CONFIRMED || $row->invoiceItemId !== $itemId) {
                // Any row the confirm missed and nothing confirmed is
                // released, so the group is all or nothing.
                $this->whmcs->transaction(function () use ($addonId, $group): void {
                    if ($this->whmcs->lockBinding($addonId) !== null) {
                        $this->ledger->release($addonId, $group, ChargeLedger::VOID_NOT_ADDED);
                        $this->ledger->void(
                            $addonId,
                            array_map(static fn (ChargeRow $r): int => $r->id, array_values(array_filter($this->ledger->group($group), static fn (ChargeRow $r): bool => $r->isLive()))),
                            ChargeLedger::VOID_NOT_ADDED,
                        );
                    }
                });

                return false;
            }
        }

        return true;
    }

    /**
     * The invoice was Paid when the lines were added (credit applied before
     * the hook): the lines come off it again, their charges are voided, and
     * the same blocks are raised as billable items.
     *
     * @param list<array{group: string, description: string, amountCents: int, ids: list<int>, rebills: list<int>, item: int}> $confirmed
     */
    private function movePaid(InvoiceRow $invoice, AddonRow $addon, array $confirmed): int
    {
        $itemIds = array_map(static fn (array $g): int => $g['item'], $confirmed);
        try {
            $this->api->deleteLines($invoice->id, $itemIds);
            $left = array_values(array_intersect($itemIds, $this->api->invoice($invoice->id)->lineIds()));
        } catch (\Throwable) {
            $left = $itemIds;
        }
        $moved = [];
        $added = 0;
        foreach ($confirmed as $g) {
            if (in_array($g['item'], $left, true)) {
                $this->record(self::GROUP_NOT_COLLECTED, self::KIND_LINES_ON_PAID, sprintf(
                    'Invoice #%d was paid before its storage line "%s" (%s) was added, and WHMCS kept the line: collect it from the client.',
                    $invoice->id,
                    $g['description'],
                    Money::format($g['amountCents'])
                ), $addon->id);
                $added++;
                continue;
            }
            $moved[] = $g;
        }
        if ($moved === []) {
            return $added;
        }
        $groups = $this->whmcs->transaction(function () use ($addon, $moved): array {
            if ($this->whmcs->lockBinding($addon->id) === null) {
                return [];
            }
            $out = [];
            foreach ($moved as $g) {
                $rows = $this->ledger->group($g['group']);
                $this->ledger->void($addon->id, $g['ids'], ChargeLedger::VOID_PAID_BEFORE_LINES);
                $group = self::newGroup($addon->id);
                $ids = $this->ledger->addCopies($addon->id, $rows, $group, $g['description']);
                $out[] = ['group' => $group, 'description' => $g['description'], 'amountCents' => $g['amountCents'], 'ids' => $ids, 'rebills' => []];
            }

            return $out;
        });

        return $added + $this->raiseBillable($addon, $groups);
    }

    /**
     * Raises each group as a billable item invoiced on the next cron run,
     * and confirms it with the billable item's id.
     *
     * @param list<array{group: string, description: string, amountCents: int, ids: list<int>, rebills: list<int>}> $groups
     */
    private function raiseBillable(AddonRow $addon, array $groups): int
    {
        $raised = 0;
        foreach ($groups as $g) {
            $billableId = $this->api->addBillableItem($addon->clientId, $g['description'], $g['amountCents']);
            if ($this->ledger->confirm($g['group'], null, $billableId) === count($g['ids'])) {
                $raised++;
                $this->rebilled($addon, $g, 'billable item #' . $billableId);
            }
        }

        return $raised;
    }

    /**
     * Lists a line that charges again what a void charge charged
     * (reconciliation group 12), so a write-off can be undone.
     *
     * @param array{group: string, description: string, amountCents: int, ids: list<int>, rebills: list<int>} $g
     */
    private function rebilled(AddonRow $addon, array $g, string $where): void
    {
        foreach ($g['rebills'] as $voidId) {
            $void = $this->ledger->row($voidId);
            if ($void === null) {
                continue;
            }
            $this->record(self::GROUP_REBILLS, self::KIND_REBILLED, sprintf(
                'Storage of addon #%d for the month slot from %s, void (%s) on %s, is charged again on %s in "%s" (%s).',
                $addon->id,
                $void->slotStart,
                (string) $void->voidReason,
                $void->invoiceId !== null ? 'invoice #' . $void->invoiceId : 'billable item #' . (int) $void->billableId,
                $where,
                $g['description'],
                Money::format($g['amountCents'])
            ), $addon->id);
        }
    }

    /**
     * The planner of the addon, from its readings, every terms row, its
     * stored slots and its ledger rows.
     */
    private function planner(AddonRow $addon, InvoiceItemRow $line, string $currency): ChargePlanner
    {
        $terms = array_map(
            static fn (TermsRow $t): Terms => new Terms($t->id, $t->effectiveFrom, $t->blockBytes, $t->floorBlocks, $t->prices()),
            $this->terms->all(),
        );

        return new ChargePlanner(
            $this->grid($addon, $line),
            $this->readings->series($addon->id),
            $terms,
            $currency,
            $this->ledger->slots($addon->id),
            $this->ledger->charges($addon->id),
        );
    }

    /**
     * The addon's grid (its next due date's day of month) and span: from
     * the start of its first invoiced period, the earliest due date of its
     * own lines on invoices that are not cancelled (else its registration
     * date), to the day before its next due date; the line being planned
     * is added to the span by the planner.
     */
    private function grid(AddonRow $addon, InvoiceItemRow $line): SlotGrid
    {
        $first = $line->dueDate === null ? null : substr($line->dueDate, 0, 10);
        foreach ($this->whmcs->addonInvoiceItems($addon->id) as $own) {
            if ($own->dueDate === null) {
                continue;
            }
            $invoice = $this->whmcs->invoice($own->invoiceId);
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
        $end = null;
        if (in_array($addon->status, self::ENDED, true)) {
            $end = $addon->terminationDate === null ? Day::of(($this->clock)(), $this->zone) : substr($addon->terminationDate, 0, 10);
        }

        return SlotGrid::forAddon($next, $first, null, $end, $this->zone);
    }

    /**
     * The period an addon line covers: its "(start - end)" when it reads in
     * WHMCS's date format and starts on the line's due date; else from the
     * due date to the day before the addon's next due date after it, and
     * never fewer months than the addon's cycle (listed).
     *
     * @return array{0: string, 1: string}
     */
    private function period(InvoiceItemRow $item, AddonRow $addon, DateFormat $dates): array
    {
        $due = $item->dueDate === null ? null : substr($item->dueDate, 0, 10);
        $read = $dates->period($item->description);
        if ($read !== null && ($due === null || $read[0] === $due)) {
            return $read;
        }
        $start = $due ?? ($addon->nextDueDate === null ? null : substr($addon->nextDueDate, 0, 10));
        if ($start === null) {
            throw new \UnexpectedValueException('The line of addon #' . $addon->id . ' has neither a period nor a due date');
        }
        $months = 1;
        try {
            $months = Cycle::months($addon->billingCycle);
        } catch (\InvalidArgumentException) {
            // A refused cycle is listed by CreateAccount; a month is the least.
        }
        $end = Day::addDays(self::addMonths($start, $months), -1);
        $next = $addon->nextDueDate === null ? null : substr($addon->nextDueDate, 0, 10);
        if ($next !== null && strcmp($next, $start) > 0) {
            $end = Day::later($end, Day::addDays($next, -1));
        }
        $this->record(self::GROUP_NOT_COLLECTED, self::KIND_PERIOD_UNREAD, sprintf(
            'The period of line #%d on invoice #%d ("%s") cannot be read; its storage is charged for %s to %s.',
            $item->id,
            $item->invoiceId,
            $item->description,
            $start,
            $end
        ), $addon->id);

        return [$start, $end];
    }

    /** The same day of month $months later, clamped to the month's last day. */
    private static function addMonths(string $day, int $months): string
    {
        [$year, $month, $date] = Day::parts($day);
        $index = $year * 12 + ($month - 1) + $months;
        $y = intdiv($index, 12);
        $m = $index % 12 + 1;

        return sprintf('%04d-%02d-%02d', $y, $m, min($date, Day::lastOfMonth($y, $m)));
    }

    private static function newGroup(int $addonId): string
    {
        return 'a' . $addonId . '-' . bin2hex(random_bytes(8));
    }

    private function record(int $group, string $kind, string $detail, int $addonId): void
    {
        $this->differences->record($group, $kind, $detail, $addonId);
    }
}
