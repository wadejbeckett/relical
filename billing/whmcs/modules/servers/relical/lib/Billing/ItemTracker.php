<?php

// SPDX-License-Identifier: GPL-3.0-or-later

declare(strict_types=1);

namespace WHMCS\Module\Server\Relical\Billing;

use WHMCS\Module\Server\Relical\Support\DifferenceRecorder;
use WHMCS\Module\Server\Relical\Support\Settings;
use WHMCS\Module\Server\Relical\Whmcs\InvoiceApi;
use WHMCS\Module\Server\Relical\Whmcs\InvoiceItemRow;
use WHMCS\Module\Server\Relical\Whmcs\Repository;

/**
 * Keeps every storage charge in step with the invoice item it was added as
 * (plan D3.3 "Resolving rows left in adding", D3.4). A charge is judged by
 * its item, wherever WHMCS has moved that item, never by the invoice it
 * was first added to.
 *
 * - Void, so its blocks are charged again: the item is gone and the same
 *   line (same text and amount, not another charge's) is nowhere else on
 *   the client's invoices; the item is marked cancelled; it sits on a
 *   Cancelled invoice; or it sits on a Refunded invoice, or one in
 *   Collections, and another invoice that is not cancelled carries the
 *   addon's own line for the same period start (the period was invoiced
 *   again after a reversal).
 * - Moved: a gone item whose line is found again elsewhere (a split or a
 *   merge that replaced it) is followed there: to a line no other line
 *   group was ever confirmed with, on an invoice that is not cancelled,
 *   one that is not reversed first.
 * - Back to live (restore): the charges voided with their Cancelled
 *   invoice once it is no longer cancelled. Every block that is now billed
 *   twice is found through the re-bill links (ChargeLedger): a live charge
 *   that bills again a charge that is live again, or more of a void
 *   charge than it holds. A line made only of such blocks is removed from
 *   an invoice that is still Unpaid or Draft and its charges voided; when
 *   it cannot be (already paid, WHMCS keeps it, or it shares its line with
 *   other storage), "storage charged twice" is recorded with the amount for
 *   the administrator, who credits; the module never credits. A slot that
 *   then carries more blocks than it was ever charged up to, beyond what
 *   was listed, is listed as well.
 * - Rows left `adding` (a crash, a hook still running): only those
 *   written, and sent, more than RESOLVE_AFTER_MINUTES ago are touched;
 *   the line or billable item is looked for, and the rows confirmed with
 *   it (a line found on an invoice that is Paid by then is moved to a
 *   billable item, as the hook does), or released when it is not there.
 *   The hook marks a group sent under the binding row lock just before it
 *   adds the line or billable item, and adds nothing for a group the
 *   resolver released first. A sent group is not released while its
 *   invoice carries an untyped line of its amount that no charge holds and
 *   that is newer than the invoice's lines when the group was written
 *   (WHMCS may have stored the text differently): that is listed, and each
 *   such line holds back one group only.
 *   A billable item is looked for only among those no other line group
 *   ever held.
 * - A billable item raised after the resolver released its group (the
 *   hook stalled between marking and confirming) stands without a charge,
 *   and WHMCS has no call that deletes it: it is listed for the
 *   administrator.
 * - A charge raised as a billable item (final, catch-up, credit-paid) is
 *   followed, once WHMCS has invoiced the item, to the invoice line WHMCS
 *   made of it (type Item, relid the billable item), one on an invoice
 *   that is not cancelled first, and is from then on judged like any
 *   line. A billable item that is gone before WHMCS invoiced it is listed
 *   and its charge kept: the line it became may simply not be found. One
 *   WHMCS counts as invoiced while no such line of it is found is listed:
 *   its charge cannot be followed. One set to Don't Invoice before WHMCS
 *   invoiced it is void, so its blocks are charged again. One WHMCS has not
 *   invoiced NOT_INVOICED_AFTER_DAYS after it was raised is listed with its
 *   id and amount, and its charge kept. The client is the addon's, or the
 *   binding's once WHMCS deleted the addon.
 * - The line such a charge was followed to is gone (its invoice deleted)
 *   while WHMCS will invoice the billable item again (no invoice counted,
 *   an invoice action set): the charge stays live and is followed afresh
 *   to the next line WHMCS makes of it, so it is not charged again.
 * - A line WHMCS makes of the billable item of a void charge (invoiced
 *   again after its line was voided, or after all once set to Don't
 *   Invoice): the charge is live again on that line when nothing charges
 *   its blocks again yet. Otherwise the storage is on two lines and the
 *   client is asked once: the new line is removed from an invoice still
 *   Unpaid or Draft; failing that, the charge is live again and the line
 *   charging the same blocks again is withdrawn as after an un-void; only
 *   what neither removes is listed as "storage charged twice" with the
 *   amounts (reconciliation group 6). A reopened invoice carrying a
 *   billable item's line that was invoiced again while it was cancelled
 *   has that line removed, or listed when WHMCS keeps it.
 *
 * Every change to an addon's charges is made in a transaction holding its
 * binding row lock. Calls to WHMCS's API are made outside it.
 */
final class ItemTracker
{
    public const RESOLVE_AFTER_MINUTES = 30;

    /**
     * The months back the daily reconciliation re-checks confirmed charges
     * (plan D3.4).
     */
    public const FOLLOW_MONTHS = 13;

    /** WHMCS's stored invoice action of a billable item it never invoices. */
    private const DONT_INVOICE = 0;

    /**
     * The days a billable item raised for storage may wait for WHMCS to
     * invoice it (it is raised for the next cron run) before it is listed.
     */
    public const NOT_INVOICED_AFTER_DAYS = 2;

    public const GROUP_NOT_COLLECTED = 3;
    public const GROUP_CLIENT_WRONGED = 6;
    public const GROUP_REBILLS = 12;

    public const KIND_CHARGED_TWICE = 'storage-charged-twice';
    public const KIND_VOIDED = 'storage-voided';
    public const KIND_RELEASED = 'storage-row-released';
    public const KIND_LINE_UNMATCHED = 'storage-line-unmatched';
    public const KIND_LINES_ON_PAID = 'storage-lines-on-paid-invoice';
    public const KIND_REBILLED = 'storage-rebilled';
    public const KIND_BILLABLE_WITHOUT_CHARGE = 'storage-billable-without-charge';
    public const KIND_BILLABLE_GONE = 'storage-billable-gone';
    public const KIND_BILLABLE_LINE_UNFOUND = 'storage-billable-line-not-found';
    public const KIND_BILLABLE_NOT_INVOICED = 'storage-billable-not-invoiced';

    private const OPEN = ['Unpaid', 'Draft'];

    private const REVERSED = ['Refunded', 'Collections'];

    /** @var \Closure(): \DateTimeImmutable */
    private readonly \Closure $clock;

    /**
     * @param (\Closure(): \DateTimeImmutable)|null $clock
     */
    public function __construct(
        private readonly Repository $whmcs,
        private readonly ChargeLedger $ledger,
        private readonly InvoiceApi $api,
        private readonly DifferenceRecorder $differences,
        ?\Closure $clock = null,
    ) {
        $this->clock = $clock ?? static fn (): \DateTimeImmutable => new \DateTimeImmutable('now');
    }

    /**
     * Whether the hooks act on this invoice: it exists and its client is in
     * the scope guard's list (plan D8).
     */
    public function invoiceInScope(int $invoiceId): bool
    {
        $invoice = $this->whmcs->invoice($invoiceId);

        return $invoice !== null && Settings::load($this->whmcs)->inScope($invoice->clientId);
    }

    /**
     * Judges every live charge of the addon that was confirmed as an
     * invoice item, and voids or follows it. The number of rows voided.
     * $recentOnly (the daily runs): only the line groups confirmed within
     * the FOLLOW_MONTHS the daily reconciliation re-checks (plan D3.4);
     * the hooks judge every group the invoice touches.
     */
    public function checkAddon(int $addonId, bool $recentOnly = false): int
    {
        $clientId = $this->clientOf($addonId);
        $since = $recentOnly ? $this->followedSince() : null;

        $doubled = [];
        $voided = $this->whmcs->transaction(function () use ($addonId, $clientId, $since, &$doubled): int {
            if ($this->whmcs->lockBinding($addonId) === null) {
                return 0;
            }
            $this->followBillables($addonId, $clientId);
            if ($clientId !== null) {
                $doubled = $this->reviveBillables($addonId, $clientId);
            }
            $voided = 0;
            foreach ($this->confirmedGroups($addonId, $since) as $group => $rows) {
                $reason = $this->judge($addonId, $clientId, (string) $group, $rows);
                if ($reason === null) {
                    continue;
                }
                $count = $this->ledger->void($addonId, array_map(static fn (ChargeRow $r): int => $r->id, $rows), $reason);
                $voided += $count;
                if ($count > 0) {
                    $this->record(self::GROUP_NOT_COLLECTED, self::KIND_VOIDED, sprintf(
                        'Storage of addon #%d charged as invoice item #%d (%s) is void (%s) and will be charged again.',
                        $addonId,
                        (int) $rows[0]->invoiceItemId,
                        Money::format(self::sum($rows)),
                        $reason
                    ), $addonId);
                }
            }

            return $voided;
        });
        foreach ($doubled as $case) {
            $this->settleInvoicedAgain($addonId, $case['group'], $case['line'], $case['duplicate']);
        }

        return $voided;
    }

    /**
     * Judges every charge whose item is on this invoice, that was first
     * added to it, or that was raised as a billable item the invoice
     * carries: what InvoiceCancelled, InvoiceRefunded and InvoiceSplit (for
     * both invoices) need.
     */
    public function checkInvoice(int $invoiceId): void
    {
        foreach ($this->addonsOn($invoiceId) as $addonId) {
            $this->checkAddon($addonId);
        }
    }

    /**
     * Judges the addons whose charges were raised as these billable items
     * (an invoice WHMCS made of them was created), so each is followed to
     * its line.
     *
     * @param list<int> $billableIds
     */
    public function checkBillables(array $billableIds): void
    {
        $addons = [];
        foreach ($this->ledger->onBillables($billableIds) as $row) {
            $addons[$row->addonId] = true;
        }
        foreach (array_keys($addons) as $addonId) {
            $this->checkAddon((int) $addonId);
        }
    }

    /**
     * InvoiceUnpaid: the invoice is no longer cancelled, so the charges
     * voided with it are live again, and what re-billed them is withdrawn
     * where it can be.
     */
    public function restoreInvoice(int $invoiceId): void
    {
        $invoice = $this->whmcs->invoice($invoiceId);
        if ($invoice === null || $invoice->status === 'Cancelled') {
            return;
        }
        $items = $this->whmcs->invoiceItems($invoiceId);
        $itemIds = array_map(static fn (InvoiceItemRow $i): int => $i->id, $items);
        $this->listBillablesInvoicedAgain($invoiceId, $items);
        $byAddon = [];
        foreach ($this->ledger->onItems($itemIds) as $row) {
            if ($row->state === Charge::STATE_VOID && $row->voidReason === ChargeLedger::VOID_INVOICE_CANCELLED) {
                $byAddon[$row->addonId][] = $row->id;
            }
        }
        foreach ($byAddon as $addonId => $ids) {
            $restored = $this->whmcs->transaction(function () use ($addonId, $ids): ?array {
                if ($this->whmcs->lockBinding($addonId) === null) {
                    return null;
                }
                $before = $this->ledger->rows($addonId);
                if ($this->ledger->unvoid($addonId, $ids) === 0) {
                    return null;
                }

                return $before;
            });
            if ($restored === null) {
                continue;
            }
            $this->withdrawDuplicates($addonId, sprintf('invoice #%d is open again', $invoiceId), $restored, $ids);
            // The restored charges are judged like any other (their items
            // may have been changed while the invoice was cancelled).
            $this->checkAddon($addonId);
        }
    }

    /**
     * A reopened invoice carrying the line of a billable item whose live
     * charge was followed, while this invoice was cancelled, to another
     * line of it on an invoice that is not cancelled: the storage is on two
     * lines. The reopened line is removed while its invoice is Unpaid or
     * Draft, so the client is asked once; when it cannot be (WHMCS keeps
     * it), that is listed (reconciliation group 6).
     *
     * @param list<InvoiceItemRow> $items the reopened invoice's lines
     */
    private function listBillablesInvoicedAgain(int $invoiceId, array $items): void
    {
        $lines = [];
        foreach ($items as $item) {
            if ($item->type === 'Item' && $item->relId > 0) {
                $lines[$item->relId] = $item;
            }
        }
        $groups = [];
        foreach ($this->ledger->onBillables(array_keys($lines)) as $row) {
            if ($row->isLive() && $row->invoiceItemId !== null && $row->invoiceItemId !== $lines[(int) $row->billableId]->id) {
                $groups[$row->lineGroup][] = $row;
            }
        }
        foreach ($groups as $rows) {
            $other = $this->whmcs->invoiceItem((int) $rows[0]->invoiceItemId);
            $on = $other === null ? null : $this->whmcs->invoice($other->invoiceId);
            if ($other === null || $on === null || $on->status === 'Cancelled') {
                continue;
            }
            $line = $lines[(int) $rows[0]->billableId];
            if ($this->removeLine($line)) {
                continue;
            }
            $this->record(self::GROUP_CLIENT_WRONGED, self::KIND_CHARGED_TWICE, sprintf(
                'Storage charged twice for addon #%d: invoice #%d is open again and carries billable item #%d "%s" (%s), which invoice #%d also carries (%s); credit the client for one of them.',
                $rows[0]->addonId,
                $invoiceId,
                (int) $rows[0]->billableId,
                $line->description,
                Money::format($line->amountCents),
                $other->invoiceId,
                Money::format(self::sum($rows))
            ), $rows[0]->addonId);
        }
    }

    /**
     * Confirms or releases the line groups left `adding` for longer than
     * RESOLVE_AFTER_MINUTES (the cron). The number of groups resolved.
     */
    public function resolveAdding(): int
    {
        $now = ($this->clock)();
        $before = $now->sub(new \DateInterval('PT' . self::RESOLVE_AFTER_MINUTES . 'M'));
        $resolved = 0;
        $settings = Settings::load($this->whmcs);
        // Lines that hold back a group in this run: each holds one.
        $held = [];
        foreach ($this->ledger->addingBefore($before) as [$group, $addonId]) {
            $clientId = $this->clientOf($addonId);
            if ($clientId !== null && !$settings->inScope($clientId)) {
                continue;
            }
            $done = $this->whmcs->transaction(function () use ($group, $addonId, $clientId, $before, &$held): ?array {
                if ($this->whmcs->lockBinding($addonId) === null) {
                    return null;
                }
                // Read again under the lock: the hook may have sent the
                // group since it was listed.
                $rows = $this->ledger->settleable($group, $before);
                if ($rows === []) {
                    return null;
                }
                $found = $clientId === null ? null : $this->findAgain($group, $rows, $clientId);
                if ($found !== null) {
                    $rows[0]->isBillable()
                        ? $this->ledger->confirm($group, null, $found)
                        : $this->ledger->confirm($group, $found);

                    return ['rows' => $rows, 'item' => $rows[0]->isBillable() ? null : $found];
                }
                $stray = $clientId === null || $rows[0]->isBillable() || $rows[0]->sentAt === null
                    ? null
                    : $this->strayLine($rows, $clientId, $held);
                if ($stray !== null) {
                    $held[$stray->id] = true;
                    $this->record(self::GROUP_NOT_COLLECTED, self::KIND_LINE_UNMATCHED, sprintf(
                        'Invoice #%d carries line #%d (%s), which no storage charge holds, and the storage of addon #%d "%s" (%s) added to that invoice was not found by its text; it stays counted as charged: check the line and settle the charge by hand.',
                        $stray->invoiceId,
                        $stray->id,
                        Money::format($stray->amountCents),
                        $addonId,
                        $rows[0]->lineDescription,
                        Money::format(self::sum($rows))
                    ), $addonId);

                    return null;
                }
                $this->ledger->release($addonId, $group, ChargeLedger::VOID_NOT_ADDED);
                $this->record(self::GROUP_NOT_COLLECTED, self::KIND_RELEASED, sprintf(
                    'Storage of addon #%d (%s) was not found on %s; it will be charged again.',
                    $addonId,
                    Money::format(self::sum($rows)),
                    $rows[0]->isBillable() ? 'a billable item' : 'invoice #' . (int) $rows[0]->invoiceId
                ), $addonId);

                return ['rows' => $rows, 'item' => null];
            });
            if ($done === null) {
                continue;
            }
            $resolved++;
            if ($done['item'] !== null && $clientId !== null) {
                $this->settleConfirmedLine($addonId, $clientId, $group, $done['rows'], $done['item']);
            }
            $this->checkAddon($addonId);
        }

        return $resolved;
    }

    /**
     * Lines confirmed on an invoice that is Paid (the client's credit was
     * applied before or while they were added): they come off it again,
     * their charges are voided (paid-before-lines), and the same blocks are
     * raised as billable items. A line WHMCS keeps stays, confirmed, and is
     * listed for the administrator to collect. The number of lines and
     * billable items that now carry the storage.
     *
     * @param list<array{group: string, description: string, amountCents: int, ids: list<int>, item: int}> $confirmed
     */
    public function movePaid(int $invoiceId, int $addonId, int $clientId, array $confirmed): int
    {
        $itemIds = array_map(static fn (array $g): int => $g['item'], $confirmed);
        try {
            $this->api->deleteLines($invoiceId, $itemIds);
            $left = array_values(array_intersect($itemIds, $this->api->invoice($invoiceId)->lineIds()));
        } catch (\Throwable) {
            $left = $itemIds;
        }
        $moved = [];
        $added = 0;
        foreach ($confirmed as $g) {
            if (in_array($g['item'], $left, true)) {
                $this->record(self::GROUP_NOT_COLLECTED, self::KIND_LINES_ON_PAID, sprintf(
                    'Invoice #%d was paid before its storage line "%s" (%s) was added, and WHMCS kept the line: collect it from the client.',
                    $invoiceId,
                    $g['description'],
                    Money::format($g['amountCents'])
                ), $addonId);
                $added++;
                continue;
            }
            $moved[] = $g;
        }
        if ($moved === []) {
            return $added;
        }
        $groups = $this->whmcs->transaction(function () use ($addonId, $moved): array {
            if ($this->whmcs->lockBinding($addonId) === null) {
                return [];
            }
            $out = [];
            foreach ($moved as $g) {
                $rows = $this->ledger->group($g['group']);
                // The first caller moves the group (the hook and the
                // resolver may both try): only rows all still confirmed are
                // voided and copied, so nothing is raised twice.
                $standing = array_filter($rows, static fn (ChargeRow $r): bool => $r->state === Charge::STATE_CONFIRMED && in_array($r->id, $g['ids'], true));
                if (count($standing) !== count($g['ids'])
                    || $this->ledger->void($addonId, $g['ids'], ChargeLedger::VOID_PAID_BEFORE_LINES) !== count($g['ids'])) {
                    continue;
                }
                $group = 'a' . $addonId . '-' . bin2hex(random_bytes(8));
                $ids = $this->ledger->addCopies($addonId, $rows, $group, $g['description']);
                $out[] = ['group' => $group, 'description' => $g['description'], 'amountCents' => $g['amountCents'], 'ids' => $ids];
            }

            return $out;
        });

        return $added + $this->raiseBillable($addonId, $clientId, $groups, false);
    }

    /**
     * Raises each group as a billable item invoiced on the next cron run,
     * and confirms it with the billable item's id. A group is first marked
     * sent under the binding row lock, and one the resolver released
     * already is not raised; a billable item whose group the resolver
     * released while it was being raised is listed (reconciliation group
     * 6). $listRebills lists what the group bills again (group 12); copies
     * of lines already listed are not listed again.
     *
     * @param list<array{group: string, description: string, amountCents: int, ids: list<int>}> $groups
     */
    public function raiseBillable(int $addonId, int $clientId, array $groups, bool $listRebills = true): int
    {
        $raised = 0;
        foreach ($groups as $g) {
            if (!$this->markSent($addonId, $g['group'], count($g['ids']))) {
                continue;
            }
            $billableId = $this->api->addBillableItem($clientId, $g['description'], $g['amountCents']);
            if ($this->ledger->confirm($g['group'], null, $billableId) !== count($g['ids'])) {
                $this->record(self::GROUP_CLIENT_WRONGED, self::KIND_BILLABLE_WITHOUT_CHARGE, sprintf(
                    'Billable item #%d "%s" (%s) of addon #%d was raised after its storage charge was released, and that storage is charged again on a later invoice: delete the billable item, or credit the client once it is invoiced.',
                    $billableId,
                    $g['description'],
                    Money::format($g['amountCents']),
                    $addonId
                ), $addonId);
                continue;
            }
            $raised++;
            if ($listRebills) {
                $this->listRebills($addonId, $g['ids'], 'billable item #' . $billableId, $g['description'], $g['amountCents']);
            }
        }

        return $raised;
    }

    /**
     * Marks a group sent, under the binding row lock, just before its line
     * or billable item is added; false when the resolver released it (or
     * it was sent) already, and then nothing may be added for it.
     */
    public function markSent(int $addonId, string $group, int $rows): bool
    {
        return $this->whmcs->transaction(fn (): bool => $this->whmcs->lockBinding($addonId) !== null
            && $this->ledger->markSent($addonId, $group) === $rows);
    }

    /**
     * Lists a line or billable item that charges again what void charges
     * charged (reconciliation group 12), so a write-off can be undone.
     *
     * @param list<int> $ids the rows of the line
     */
    public function listRebills(int $addonId, array $ids, string $where, string $description, int $amountCents): void
    {
        foreach ($ids as $id) {
            foreach (array_keys($this->ledger->covers($id)) as $voidId) {
                $void = $this->ledger->row($voidId);
                if ($void === null) {
                    continue;
                }
                $this->record(self::GROUP_REBILLS, self::KIND_REBILLED, sprintf(
                    'Storage of addon #%d for the month slot from %s, void (%s) on %s, is charged again on %s in "%s" (%s).',
                    $addonId,
                    $void->slotStart,
                    (string) $void->voidReason,
                    $void->invoiceId !== null ? 'invoice #' . $void->invoiceId : 'billable item #' . (int) $void->billableId,
                    $where,
                    $description,
                    Money::format($amountCents)
                ), $addonId);
            }
        }
    }

    /**
     * A line group the resolver confirmed: on an invoice Paid by now, it
     * is moved to a billable item as the hook would have; its re-bills are
     * listed.
     *
     * @param list<ChargeRow> $rows
     */
    private function settleConfirmedLine(int $addonId, int $clientId, string $group, array $rows, int $itemId): void
    {
        $item = $this->whmcs->invoiceItem($itemId);
        if ($item === null) {
            return;
        }
        $ids = array_map(static fn (ChargeRow $r): int => $r->id, $rows);
        $this->listRebills($addonId, $ids, 'invoice #' . $item->invoiceId, $rows[0]->lineDescription, self::sum($rows));
        if ($this->whmcs->invoice($item->invoiceId)?->status !== 'Paid') {
            return;
        }
        $this->movePaid($item->invoiceId, $addonId, $clientId, [[
            'group' => $group,
            'description' => $rows[0]->lineDescription,
            'amountCents' => self::sum($rows),
            'ids' => $ids,
            'item' => $itemId,
        ]]);
    }

    /**
     * An untyped line of the client on the rows' invoice, of their amount,
     * newer than the invoice's lines when the rows were written, that no
     * live charge holds and that holds back no other group in this run:
     * perhaps their line, stored by WHMCS under other text.
     *
     * @param list<ChargeRow>   $rows
     * @param array<int, true>  $held lines already holding back a group
     */
    private function strayLine(array $rows, int $clientId, array $held): ?InvoiceItemRow
    {
        $amount = self::sum($rows);
        $seen = $rows[0]->seenItemId ?? 0;
        foreach ($this->whmcs->invoiceItems((int) $rows[0]->invoiceId) as $item) {
            if ($item->type !== '' || $item->relId !== 0 || $item->clientId !== $clientId || $item->amountCents !== $amount
                || $item->id <= $seen || isset($held[$item->id])) {
                continue;
            }
            $held = array_filter($this->ledger->onItems([$item->id]), static fn (ChargeRow $r): bool => $r->isLive());
            if ($held === []) {
                return $item;
            }
        }

        return null;
    }

    /**
     * The item or billable item a group of `adding` rows was added as, found
     * by its text and amount: an item no other live charge claims, or a
     * billable item no other line group ever held.
     *
     * @param list<ChargeRow> $rows
     */
    private function findAgain(string $group, array $rows, int $clientId): ?int
    {
        $first = $rows[0];
        $amount = self::sum($rows);
        if ($first->isBillable()) {
            foreach ($this->whmcs->billableItemsForClient($clientId) as $item) {
                // A billable item is raised for one line group only: one
                // another group ever held, even void (a billable item set to
                // Don't Invoice that this group charges again), is not it.
                if ($item->description === $first->lineDescription && $item->amountCents === $amount
                    && array_filter($this->ledger->onBillables([$item->id]), static fn (ChargeRow $r): bool => $r->lineGroup !== $group) === []) {
                    return $item->id;
                }
            }

            return null;
        }
        foreach ($this->whmcs->invoiceItems((int) $first->invoiceId) as $item) {
            if ($item->description === $first->lineDescription && $item->amountCents === $amount
                && $item->clientId === $clientId && !$this->claimed($this->ledger->onItems([$item->id]), $group)) {
                return $item->id;
            }
        }

        return null;
    }

    /**
     * Why a group of live rows confirmed as one item is void, or null when
     * it stands. A gone item whose line is found again is followed first.
     *
     * @param list<ChargeRow> $rows
     */
    private function judge(int $addonId, ?int $clientId, string $group, array $rows): ?string
    {
        $item = $this->whmcs->invoiceItem((int) $rows[0]->invoiceItemId);
        if ($item === null || ($clientId !== null && $item->clientId !== $clientId)) {
            $item = $clientId === null ? null : $this->relocate($clientId, $group, $rows);
            if ($item === null) {
                return $this->invoicedAgainLater($group, $rows) ? null : ChargeLedger::VOID_ITEM_GONE;
            }
        }
        if ($item->cancelled) {
            return ChargeLedger::VOID_ITEM_CANCELLED;
        }
        $invoice = $this->whmcs->invoice($item->invoiceId);
        if ($invoice === null) {
            return $this->invoicedAgainLater($group, $rows) ? null : ChargeLedger::VOID_ITEM_GONE;
        }
        if ($invoice->status === 'Cancelled') {
            return ChargeLedger::VOID_INVOICE_CANCELLED;
        }
        if (in_array($invoice->status, self::REVERSED, true) && $this->invoicedAgain($addonId, $item->invoiceId)) {
            return ChargeLedger::VOID_REINVOICED;
        }

        return null;
    }

    /**
     * Rows raised as a billable item whose line is gone (its invoice was
     * deleted) while WHMCS will invoice the billable item again: no invoice
     * of it is counted and an invoice action is set. They are unlinked, so
     * followBillables follows them to the next line WHMCS makes of it, and
     * stay live. A billable item WHMCS deleted, still counts as invoiced,
     * or will never invoice is not: the charge is void.
     *
     * @param list<ChargeRow> $rows
     */
    private function invoicedAgainLater(string $group, array $rows): bool
    {
        $billableId = $rows[0]->billableId;
        if ($billableId === null) {
            return false;
        }
        $billable = $this->whmcs->billableItem($billableId);
        if ($billable === null || $billable->invoiceCount !== 0 || $billable->invoiceAction === self::DONT_INVOICE) {
            return false;
        }
        $this->ledger->unlinkBillable($group);

        return true;
    }

    /**
     * A line WHMCS made of the billable item of a void charge, after the
     * charge was voided (the billable item was invoiced again, or one set
     * to Don't Invoice was invoiced after all): the charge is live again on
     * it while nothing charges its blocks again and it was not voided as a
     * duplicate. Otherwise the storage is on two lines, and the case is
     * returned for settleInvoicedAgain, which calls WHMCS's API and so runs
     * after the transaction. Under the binding row lock.
     *
     * @return list<array{group: string, line: InvoiceItemRow, duplicate: bool}>
     */
    private function reviveBillables(int $addonId, int $clientId): array
    {
        $void = [];
        foreach ($this->ledger->rows($addonId) as $row) {
            if ($row->state === Charge::STATE_VOID && $row->billableId !== null
                && ($row->invoiceItemId !== null || $row->voidReason === ChargeLedger::VOID_NOT_INVOICED)) {
                $void[$row->lineGroup][] = $row;
            }
        }
        $doubled = [];
        foreach ($void as $group => $rows) {
            $group = (string) $group;
            $line = $this->freshBillableLine((int) $rows[0]->billableId, $clientId);
            if ($line === null) {
                continue;
            }
            $duplicate = in_array($rows[0]->voidReason, ChargeLedger::NOT_BILLED_AGAIN, true);
            if ($this->chargingAgain($rows) === [] && !$duplicate) {
                $this->revive($addonId, $group, $rows, $line);
                continue;
            }
            $doubled[] = ['group' => $group, 'line' => $line, 'duplicate' => $duplicate];
        }

        return $doubled;
    }

    /**
     * Brings the void rows of a billable item's line group back to live on
     * the line WHMCS made of it. Under the binding row lock.
     *
     * @param list<ChargeRow> $rows
     */
    private function revive(int $addonId, string $group, array $rows, InvoiceItemRow $line): bool
    {
        $ids = array_map(static fn (ChargeRow $r): int => $r->id, $rows);
        $this->ledger->pointVoid($group, $line->id);
        if ($this->ledger->unvoid($addonId, $ids) !== count($ids)) {
            return false;
        }
        $this->ledger->repoint($group, $line->id);

        return true;
    }

    /**
     * A void billable item's charge whose blocks another live charge bills
     * already, invoiced again as $line: the storage is on two lines, and
     * the client is asked once (plan D3.4, Un-void). The new line is removed
     * while its invoice is Unpaid or Draft, and the charge stays void.
     * Otherwise the charge is live again on it, and the line that charges
     * the same blocks again is withdrawn as after an un-void (removed from
     * an invoice still Unpaid or Draft and its charge voided). Only what
     * neither removes is listed as "storage charged twice" (reconciliation
     * group 6); so is a new line of a charge withdrawn as a duplicate that
     * cannot be removed.
     */
    private function settleInvoicedAgain(int $addonId, string $group, InvoiceItemRow $line, bool $duplicate): void
    {
        if ($this->removeLine($line)) {
            return;
        }
        $why = sprintf('billable item #%d was invoiced again on invoice #%d', $line->relId, $line->invoiceId);
        if (!$duplicate) {
            $revived = $this->whmcs->transaction(function () use ($addonId, $group, $line): ?array {
                if ($this->whmcs->lockBinding($addonId) === null) {
                    return null;
                }
                // Read again under the lock: another run may have settled it.
                $rows = $this->ledger->group($group);
                if ($rows === [] || array_filter($rows, static fn (ChargeRow $r): bool => $r->state !== Charge::STATE_VOID) !== []
                    || $this->ledger->onItems([$line->id]) !== []) {
                    return null;
                }
                $before = $this->ledger->rows($addonId);

                return $this->revive($addonId, $group, $rows, $line)
                    ? [$before, array_map(static fn (ChargeRow $r): int => $r->id, $rows)]
                    : null;
            });
            if ($revived !== null) {
                $this->withdrawDuplicates($addonId, $why, $revived[0], $revived[1]);
            }

            return;
        }
        $rows = $this->ledger->group($group);
        if ($rows === []) {
            return;
        }
        $this->record(self::GROUP_CLIENT_WRONGED, self::KIND_CHARGED_TWICE, sprintf(
            'Storage charged twice for addon #%d: billable item #%d "%s" (%s), void (%s), was invoiced again on invoice #%d, and %s carries the same storage; credit the client for one of them.',
            $addonId,
            $line->relId,
            $rows[0]->lineDescription,
            Money::format(self::sum($rows)),
            (string) $rows[0]->voidReason,
            $line->invoiceId,
            implode(' and ', $this->chargingAgain($rows)) ?: 'an earlier charge'
        ), $addonId);
    }

    /**
     * Removes a line from its invoice while that invoice is Unpaid or
     * Draft; whether the line is gone.
     */
    private function removeLine(InvoiceItemRow $item): bool
    {
        $on = $this->whmcs->invoice($item->invoiceId);
        if ($on === null || !in_array($on->status, self::OPEN, true)) {
            return false;
        }
        try {
            $this->api->deleteLines($item->invoiceId, [$item->id]);
        } catch (\Throwable) {
            // Judged below: the line is still there.
        }

        return $this->whmcs->invoiceItem($item->id) === null;
    }

    /**
     * The newest line WHMCS made of a billable item for the client that no
     * charge was ever added as, on an invoice that is not cancelled.
     */
    private function freshBillableLine(int $billableId, int $clientId): ?InvoiceItemRow
    {
        $found = null;
        foreach ($this->whmcs->billableInvoiceItems($billableId) as $item) {
            if ($item->clientId !== $clientId || $this->ledger->onItems([$item->id]) !== []) {
                continue;
            }
            $invoice = $this->whmcs->invoice($item->invoiceId);
            if ($invoice === null || $invoice->status === 'Cancelled') {
                continue;
            }
            $found = $item;
        }

        return $found;
    }

    /**
     * Where the blocks of these void rows are charged again, in words with
     * the amount of each line: the live charges that re-bill them, and the
     * live charges they themselves re-billed (a duplicate withdrawn).
     *
     * @param list<ChargeRow> $rows
     * @return list<string>
     */
    private function chargingAgain(array $rows): array
    {
        $byGroup = [];
        foreach ($rows as $row) {
            $live = $this->ledger->rebillsOf($row->id);
            foreach (array_keys($this->ledger->covers($row->id)) as $coveredId) {
                $covered = $this->ledger->row($coveredId);
                if ($covered !== null && $covered->isLive()) {
                    $live[] = $covered;
                }
            }
            foreach ($live as $other) {
                $byGroup[$other->lineGroup] = $other;
            }
        }
        $out = [];
        foreach ($byGroup as $group => $other) {
            $live = array_values(array_filter($this->ledger->group((string) $group), static fn (ChargeRow $r): bool => $r->isLive()));
            $out[] = sprintf('%s ("%s", %s)', $this->where($other), $other->lineDescription, Money::format(self::sum($live)));
        }

        return array_values(array_unique($out));
    }

    /**
     * The line of a gone item found again on the client's invoices: the same
     * text and amount, on an invoice that is not cancelled, that no other
     * line group was ever confirmed with (a void group's old line is not
     * this one), one on an invoice that is not reversed first, then the
     * oldest. The rows are pointed at it.
     *
     * @param list<ChargeRow> $rows
     */
    private function relocate(int $clientId, string $group, array $rows): ?InvoiceItemRow
    {
        if ($rows[0]->billableId !== null) {
            $line = $this->billableLine($rows[0]->billableId, $clientId, $group);
            if ($line !== null) {
                $this->ledger->repoint($group, $line->id);

                return $line;
            }
        }
        $description = $rows[0]->lineDescription;
        if ($description === '') {
            return null;
        }
        $amount = self::sum($rows);
        $reversed = null;
        foreach ($this->whmcs->clientItemsByDescription($clientId, $description) as $candidate) {
            if ($candidate->amountCents !== $amount || $this->everHeld($candidate->id, $group)) {
                continue;
            }
            $invoice = $this->whmcs->invoice($candidate->invoiceId);
            if ($invoice === null || $invoice->status === 'Cancelled') {
                continue;
            }
            if (in_array($invoice->status, self::REVERSED, true)) {
                $reversed ??= $candidate;
                continue;
            }
            $this->ledger->repoint($group, $candidate->id);

            return $candidate;
        }
        if ($reversed !== null) {
            $this->ledger->repoint($group, $reversed->id);
        }

        return $reversed;
    }

    /**
     * Follows the addon's confirmed charges raised as billable items to the
     * invoice line WHMCS made of each, once it has; lists a billable item
     * that is gone before any line of it is found. Under the binding row
     * lock.
     */
    private function followBillables(int $addonId, ?int $clientId): void
    {
        $groups = [];
        foreach ($this->ledger->rows($addonId) as $row) {
            if ($row->state === Charge::STATE_CONFIRMED && $row->billableId !== null && $row->invoiceItemId === null) {
                $groups[$row->billableId][] = $row;
            }
        }
        foreach ($groups as $billableId => $rows) {
            $line = $clientId === null ? null : $this->billableLine($billableId, $clientId, $rows[0]->lineGroup);
            if ($line !== null) {
                $this->ledger->linkBillable($addonId, $billableId, $line->id);
                continue;
            }
            $billable = $this->whmcs->billableItem($billableId);
            if ($billable === null) {
                $this->record(self::GROUP_NOT_COLLECTED, self::KIND_BILLABLE_GONE, sprintf(
                    'Billable item #%d "%s" (%s) of addon #%d is gone and no invoice line of it was found; its storage stays counted as charged: check whether WHMCS invoiced it.',
                    $billableId,
                    $rows[0]->lineDescription,
                    Money::format(self::sum($rows)),
                    $addonId
                ), $addonId);
                continue;
            }
            if ($billable->invoiceCount > 0) {
                // WHMCS invoiced it, but under no line of type Item with
                // its id as relid (plan 5.3 item 11 would be wrong): the
                // charge cannot be followed, so a cancelled invoice would
                // never charge it again.
                $this->record(self::GROUP_NOT_COLLECTED, self::KIND_BILLABLE_LINE_UNFOUND, sprintf(
                    'Storage of addon #%d: billable item #%d was invoiced but its invoice line was not found; its storage is not followed ("%s", %s): check the invoice it went on, and charge again by hand if that invoice is cancelled.',
                    $addonId,
                    $billableId,
                    $rows[0]->lineDescription,
                    Money::format(self::sum($rows))
                ), $addonId);
                continue;
            }
            if ($billable->invoiceAction === self::DONT_INVOICE) {
                // Set not to be invoiced (by an administrator): WHMCS will
                // never ask for it, so its blocks are charged again.
                $count = $this->ledger->void($addonId, array_map(static fn (ChargeRow $r): int => $r->id, $rows), ChargeLedger::VOID_NOT_INVOICED);
                if ($count > 0) {
                    $this->record(self::GROUP_NOT_COLLECTED, self::KIND_VOIDED, sprintf(
                        'Storage of addon #%d raised as billable item #%d ("%s", %s) is void (WHMCS is set not to invoice it) and will be charged again.',
                        $addonId,
                        $billableId,
                        $rows[0]->lineDescription,
                        Money::format(self::sum($rows))
                    ), $addonId);
                }
                continue;
            }
            if ($this->waitedTooLong($rows)) {
                $this->record(self::GROUP_NOT_COLLECTED, self::KIND_BILLABLE_NOT_INVOICED, sprintf(
                    'Storage of addon #%d: billable item #%d ("%s", %s) is still not invoiced %d days after it was raised; its storage stays counted as charged: check why WHMCS does not invoice it, and set it to Don\'t Invoice if it never will be, so that the module charges it again.',
                    $addonId,
                    $billableId,
                    $rows[0]->lineDescription,
                    Money::format(self::sum($rows)),
                    self::NOT_INVOICED_AFTER_DAYS
                ), $addonId);
            }
        }
    }

    /**
     * Whether the rows were confirmed as a billable item more than
     * NOT_INVOICED_AFTER_DAYS ago (as the ledger writes times).
     *
     * @param list<ChargeRow> $rows
     */
    private function waitedTooLong(array $rows): bool
    {
        $limit = ($this->clock)()
            ->setTimezone(Day::installationZone())
            ->modify(sprintf('-%d days', self::NOT_INVOICED_AFTER_DAYS))
            ->format('Y-m-d H:i:s');
        foreach ($rows as $row) {
            if ($row->confirmedAt !== null && strcmp($row->confirmedAt, $limit) < 0) {
                return true;
            }
        }

        return false;
    }

    /**
     * The client whose invoices carry the addon's charges: WHMCS's addon's,
     * or the binding's once WHMCS has deleted the addon.
     */
    private function clientOf(int $addonId): ?int
    {
        return $this->whmcs->addon($addonId)->clientId ?? $this->whmcs->binding($addonId)?->clientId;
    }

    /**
     * The invoice line WHMCS made of a billable item for the client, that
     * no other line group was ever confirmed with: one on an invoice that
     * is not cancelled first, then the oldest.
     */
    private function billableLine(int $billableId, int $clientId, string $group): ?InvoiceItemRow
    {
        $fallback = null;
        foreach ($this->whmcs->billableInvoiceItems($billableId) as $item) {
            if ($item->clientId !== $clientId || $this->everHeld($item->id, $group)) {
                continue;
            }
            $invoice = $this->whmcs->invoice($item->invoiceId);
            if ($invoice === null) {
                continue;
            }
            if ($invoice->status !== 'Cancelled') {
                return $item;
            }
            $fallback ??= $item;
        }

        return $fallback;
    }

    /** Whether rows of another line group were ever added as this item. */
    private function everHeld(int $itemId, string $group): bool
    {
        foreach ($this->ledger->onItems([$itemId]) as $holder) {
            if ($holder->lineGroup !== $group) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether another invoice, not cancelled, carries the addon's own line
     * for a period start that this invoice carries.
     */
    private function invoicedAgain(int $addonId, int $invoiceId): bool
    {
        $lines = $this->whmcs->addonInvoiceItems($addonId);
        $starts = [];
        foreach ($lines as $line) {
            if ($line->invoiceId === $invoiceId && $line->dueDate !== null) {
                $starts[] = substr($line->dueDate, 0, 10);
            }
        }
        foreach ($lines as $line) {
            if ($line->invoiceId === $invoiceId || $line->dueDate === null || !in_array(substr($line->dueDate, 0, 10), $starts, true)) {
                continue;
            }
            $other = $this->whmcs->invoice($line->invoiceId);
            if ($other !== null && $other->status !== 'Cancelled') {
                return true;
            }
        }

        return false;
    }

    /**
     * After an un-void: every block now billed twice. A line made only of
     * such blocks is removed from an invoice still Unpaid or Draft and its
     * charges voided; any other is listed as "storage charged twice" with
     * its amount; and a slot that carries more than it was ever charged up
     * to, beyond what was listed, is listed too.
     *
     * @param string          $why    what brought the rows back, for the listing
     * @param list<ChargeRow> $before the addon's rows before the un-void
     * @param list<int>       $restored
     */
    private function withdrawDuplicates(int $addonId, string $why, array $before, array $restored): void
    {
        $after = $this->ledger->rows($addonId);
        $byId = [];
        foreach ($after as $row) {
            $byId[$row->id] = $row;
        }
        $links = $this->ledger->links($addonId);
        $was = self::duplicates($links, self::byId($before));
        $now = self::duplicates($links, $byId);

        // New duplicate blocks per re-bill row, and the void rows they double.
        $dup = [];
        $doubles = [];
        foreach ($now as $rebillId => $perVoid) {
            foreach ($perVoid as $voidId => $blocks) {
                $new = $blocks - ($was[$rebillId][$voidId] ?? 0);
                if ($new > 0) {
                    $dup[$rebillId] = ($dup[$rebillId] ?? 0) + $new;
                    $doubles[$rebillId][] = $voidId;
                }
            }
        }

        $groups = [];
        foreach (array_keys($dup) as $rebillId) {
            $groups[$byId[$rebillId]->lineGroup] = true;
        }
        $listed = [];
        foreach (array_keys($groups) as $group) {
            $group = (string) $group;
            $rows = array_values(array_filter($this->ledger->group($group), static fn (ChargeRow $r): bool => $r->isLive()));
            $mine = array_values(array_filter($rows, static fn (ChargeRow $r): bool => isset($dup[$r->id])));
            if ($mine === []) {
                continue;
            }
            $whole = array_filter($rows, static fn (ChargeRow $r): bool => ($dup[$r->id] ?? 0) !== $r->deltaBlocks) === [];
            $first = $rows[0];
            $item = $first->invoiceItemId === null ? null : $this->whmcs->invoiceItem($first->invoiceItemId);
            $on = $item === null ? null : $this->whmcs->invoice($item->invoiceId);
            if ($whole && $first->state === Charge::STATE_CONFIRMED && $item !== null && $on !== null && in_array($on->status, self::OPEN, true)
                && $this->withdraw($addonId, $item, $rows)) {
                continue;
            }
            $amount = 0;
            $originals = [];
            foreach ($mine as $row) {
                $amount += intdiv($row->amountCents * $dup[$row->id], $row->deltaBlocks);
                $listed[$row->slotStart] = ($listed[$row->slotStart] ?? 0) + $dup[$row->id];
                foreach ($doubles[$row->id] as $voidId) {
                    $originals[] = $this->where($byId[$voidId] ?? null);
                }
            }
            $this->record(self::GROUP_CLIENT_WRONGED, self::KIND_CHARGED_TWICE, sprintf(
                'Storage charged twice for addon #%d: %s and %s carries the same storage again in "%s" (%s) as %s; credit the client for one of them.',
                $addonId,
                $why,
                $item !== null ? 'invoice #' . $item->invoiceId : ($first->billableId !== null ? 'billable item #' . $first->billableId : 'a line still being added'),
                $first->lineDescription,
                Money::format($amount),
                implode(' and ', array_values(array_unique($originals)))
            ), $addonId);
        }

        $this->listExcess($addonId, $why, $before, $restored, $listed);
    }

    /**
     * Removes a line that only doubles other storage and voids its rows;
     * false when WHMCS keeps the line.
     *
     * @param list<ChargeRow> $rows
     */
    private function withdraw(int $addonId, InvoiceItemRow $item, array $rows): bool
    {
        if (!$this->removeLine($item)) {
            return false;
        }
        $this->whmcs->transaction(function () use ($addonId, $rows): void {
            if ($this->whmcs->lockBinding($addonId) !== null) {
                $this->ledger->void($addonId, array_map(static fn (ChargeRow $r): int => $r->id, $rows), ChargeLedger::VOID_REBILL_WITHDRAWN);
            }
        });

        return true;
    }

    /**
     * The safety net: each slot of the restored rows that now carries more
     * blocks than it was ever charged up to, by more than before the
     * un-void and more than was listed, is listed with the excess.
     *
     * @param list<ChargeRow>     $before
     * @param list<int>           $restored
     * @param array<string, int>  $listed blocks listed per slot start
     */
    private function listExcess(int $addonId, string $why, array $before, array $restored, array $listed): void
    {
        $starts = [];
        foreach ($before as $row) {
            if (in_array($row->id, $restored, true)) {
                $starts[$row->slotStart] = true;
            }
        }
        $slots = [];
        foreach ($this->ledger->slots($addonId) as $slot) {
            $slots[$slot->start()] = $slot;
        }
        foreach (array_keys($starts) as $start) {
            $start = (string) $start;
            $highest = $this->ledger->slotHighest($addonId, $start);
            if ($highest === null || !isset($slots[$start])) {
                continue;
            }
            $was = 0;
            foreach ($before as $row) {
                if ($row->slotStart === $start && $row->isLive()) {
                    $was += $row->deltaBlocks;
                }
            }
            $now = (int) $this->ledger->slotCharged($addonId, $start);
            $extra = max(0, $now - $highest) - max(0, $was - $highest) - ($listed[$start] ?? 0);
            if ($extra < 1) {
                continue;
            }
            $this->record(self::GROUP_CLIENT_WRONGED, self::KIND_CHARGED_TWICE, sprintf(
                'Storage charged twice for addon #%d: %s and the month slot from %s now carries %d blocks more than it was ever charged for (%s); credit the client for one of them.',
                $addonId,
                $why,
                $start,
                $extra,
                Money::format($extra * $slots[$start]->blockCents())
            ), $addonId);
        }
    }

    /**
     * The blocks each live re-bill doubles, per void row it covers: a row
     * that is live holds its own blocks, so all its coverage is double; a
     * void one is held once, so coverage beyond its blocks is double, the
     * newest re-bills first.
     *
     * @param list<array{0: int, 1: int, 2: int}> $links re-bill id order
     * @param array<int, ChargeRow>               $rows
     * @return array<int, array<int, int>> re-bill id => void id => blocks
     */
    private static function duplicates(array $links, array $rows): array
    {
        $byVoid = [];
        foreach ($links as [$rebillId, $voidId, $blocks]) {
            if (isset($rows[$rebillId]) && $rows[$rebillId]->isLive() && isset($rows[$voidId])) {
                $byVoid[$voidId][] = [$rebillId, $blocks];
            }
        }
        $out = [];
        foreach ($byVoid as $voidId => $coverers) {
            $allowed = $rows[$voidId]->isLive() ? 0 : $rows[$voidId]->deltaBlocks;
            $sum = 0;
            foreach ($coverers as [$rebillId, $blocks]) {
                $over = max(0, $sum + $blocks - $allowed) - max(0, $sum - $allowed);
                $sum += $blocks;
                if ($over > 0) {
                    $out[$rebillId][$voidId] = $over;
                }
            }
        }

        return $out;
    }

    /**
     * @param list<ChargeRow> $rows
     * @return array<int, ChargeRow>
     */
    private static function byId(array $rows): array
    {
        $out = [];
        foreach ($rows as $row) {
            $out[$row->id] = $row;
        }

        return $out;
    }

    /** Where a charge stands, in words for the administrator. */
    private function where(?ChargeRow $row): string
    {
        if ($row === null) {
            return 'an earlier charge';
        }
        if ($row->invoiceItemId !== null) {
            $item = $this->whmcs->invoiceItem($row->invoiceItemId);
            if ($item !== null) {
                return 'invoice #' . $item->invoiceId;
            }
        }
        if ($row->billableId !== null) {
            return 'billable item #' . $row->billableId;
        }

        return $row->invoiceId !== null ? 'invoice #' . $row->invoiceId : 'an earlier charge';
    }

    /**
     * The addons with a charge whose item is on the invoice, that was first
     * added to it, or whose billable item it carries.
     *
     * @return list<int>
     */
    private function addonsOn(int $invoiceId): array
    {
        $items = $this->whmcs->invoiceItems($invoiceId);
        $itemIds = array_map(static fn (InvoiceItemRow $i): int => $i->id, $items);
        $billableIds = array_values(array_map(
            static fn (InvoiceItemRow $i): int => $i->relId,
            array_filter($items, static fn (InvoiceItemRow $i): bool => $i->type === 'Item' && $i->relId > 0),
        ));
        $addons = [];
        foreach (array_merge($this->ledger->onItems($itemIds), $this->ledger->addedTo($invoiceId), $this->ledger->onBillables($billableIds)) as $row) {
            $addons[$row->addonId] = true;
        }

        return array_map('intval', array_keys($addons));
    }

    /**
     * The addon's live confirmed rows that were added as invoice items, by
     * line group.
     *
     * @return array<string, list<ChargeRow>>
     */
    private function confirmedGroups(int $addonId, ?string $since = null): array
    {
        $groups = [];
        $recent = [];
        foreach ($this->ledger->rows($addonId) as $row) {
            if ($row->state === Charge::STATE_CONFIRMED && $row->invoiceItemId !== null) {
                $groups[$row->lineGroup][] = $row;
                if ($since !== null && strcmp($row->confirmedAt ?? $row->createdAt, $since) >= 0) {
                    $recent[$row->lineGroup] = true;
                }
            }
        }

        return $since === null ? $groups : array_intersect_key($groups, $recent);
    }

    /**
     * The first moment of the FOLLOW_MONTHS window, as the ledger writes
     * times ('Y-m-d H:i:s' in the installation's time zone).
     */
    private function followedSince(): string
    {
        return ($this->clock)()
            ->setTimezone(Day::installationZone())
            ->modify(sprintf('-%d months', self::FOLLOW_MONTHS))
            ->format('Y-m-d H:i:s');
    }

    /**
     * Whether rows of another line group hold this item live.
     *
     * @param list<ChargeRow> $holders
     */
    private function claimed(array $holders, string $group): bool
    {
        foreach ($holders as $holder) {
            if ($holder->isLive() && $holder->lineGroup !== $group) {
                return true;
            }
        }

        return false;
    }

    /** @param list<ChargeRow> $rows */
    private static function sum(array $rows): int
    {
        return Money::sum(array_map(static fn (ChargeRow $r): int => $r->amountCents, $rows));
    }

    private function record(int $group, string $kind, string $detail, int $addonId): void
    {
        $this->differences->record($group, $kind, $detail, $addonId);
    }
}
