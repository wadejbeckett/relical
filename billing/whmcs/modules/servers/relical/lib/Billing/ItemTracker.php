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
 *   merge that replaced it) is followed there.
 * - Back to live (restore): the charges voided with their Cancelled
 *   invoice once it is no longer cancelled. What re-billed them meanwhile
 *   is removed from an invoice that is still Unpaid; when it cannot be
 *   (already paid, or it shares its line with other charges), "storage
 *   charged twice" is recorded for the administrator, who credits; the
 *   module never credits.
 * - Rows left `adding` (a crash, a hook still running): only those older
 *   than RESOLVE_AFTER_MINUTES are touched; the line or billable item is
 *   looked for, and the rows confirmed with it, or released when it is not
 *   there.
 *
 * Every change to an addon's charges is made in a transaction holding its
 * binding row lock. Calls to WHMCS's API are made outside it.
 */
final class ItemTracker
{
    public const RESOLVE_AFTER_MINUTES = 30;

    public const GROUP_NOT_COLLECTED = 3;
    public const GROUP_CLIENT_WRONGED = 6;
    public const GROUP_REBILLS = 12;

    public const KIND_CHARGED_TWICE = 'storage-charged-twice';
    public const KIND_VOIDED = 'storage-voided';
    public const KIND_RELEASED = 'storage-row-released';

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
     */
    public function checkAddon(int $addonId): int
    {
        $addon = $this->whmcs->addon($addonId);
        $clientId = $addon?->clientId;

        return $this->whmcs->transaction(function () use ($addonId, $clientId): int {
            if ($this->whmcs->lockBinding($addonId) === null) {
                return 0;
            }
            $voided = 0;
            foreach ($this->confirmedGroups($addonId) as $group => $rows) {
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
    }

    /**
     * Judges every charge whose item is on this invoice, or that was first
     * added to it: what InvoiceCancelled, InvoiceRefunded and InvoiceSplit
     * (for both invoices) need.
     */
    public function checkInvoice(int $invoiceId): void
    {
        foreach ($this->addonsOn($invoiceId) as $addonId) {
            $this->checkAddon($addonId);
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
        $itemIds = array_map(static fn (InvoiceItemRow $i): int => $i->id, $this->whmcs->invoiceItems($invoiceId));
        $byAddon = [];
        foreach ($this->ledger->onItems($itemIds) as $row) {
            if ($row->state === Charge::STATE_VOID && $row->voidReason === ChargeLedger::VOID_INVOICE_CANCELLED) {
                $byAddon[$row->addonId][] = $row->id;
            }
        }
        foreach ($byAddon as $addonId => $ids) {
            $restored = $this->whmcs->transaction(function () use ($addonId, $ids): array {
                if ($this->whmcs->lockBinding($addonId) === null) {
                    return [];
                }
                $this->ledger->unvoid($addonId, $ids);

                return $ids;
            });
            if ($restored === []) {
                continue;
            }
            $this->withdrawRebills($addonId, $invoiceId, $restored);
            // The restored charges are judged like any other (their items
            // may have been changed while the invoice was cancelled).
            $this->checkAddon($addonId);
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
        foreach ($this->ledger->addingBefore($before) as [$group, $addonId]) {
            $addon = $this->whmcs->addon($addonId);
            $clientId = $addon?->clientId;
            if ($clientId !== null && !$settings->inScope($clientId)) {
                continue;
            }
            $done = $this->whmcs->transaction(function () use ($group, $addonId, $clientId): bool {
                if ($this->whmcs->lockBinding($addonId) === null) {
                    return false;
                }
                $rows = array_values(array_filter(
                    $this->ledger->group($group),
                    static fn (ChargeRow $r): bool => $r->state === Charge::STATE_ADDING,
                ));
                if ($rows === []) {
                    return false;
                }
                $found = $clientId === null ? null : $this->findAgain($group, $rows, $clientId);
                if ($found !== null) {
                    $rows[0]->isBillable()
                        ? $this->ledger->confirm($group, null, $found)
                        : $this->ledger->confirm($group, $found);

                    return true;
                }
                $this->ledger->release($addonId, $group, ChargeLedger::VOID_NOT_ADDED);
                $this->record(self::GROUP_NOT_COLLECTED, self::KIND_RELEASED, sprintf(
                    'Storage of addon #%d (%s) was not found on %s; it will be charged again.',
                    $addonId,
                    Money::format(self::sum($rows)),
                    $rows[0]->isBillable() ? 'a billable item' : 'invoice #' . (int) $rows[0]->invoiceId
                ), $addonId);

                return true;
            });
            if ($done) {
                $resolved++;
                $this->checkAddon($addonId);
            }
        }

        return $resolved;
    }

    /**
     * The item or billable item a group of `adding` rows was added as, found
     * by its text and amount among what no other live charge claims.
     *
     * @param list<ChargeRow> $rows
     */
    private function findAgain(string $group, array $rows, int $clientId): ?int
    {
        $first = $rows[0];
        $amount = self::sum($rows);
        if ($first->isBillable()) {
            foreach ($this->whmcs->billableItemsForClient($clientId) as $item) {
                if ($item->description === $first->lineDescription && $item->amountCents === $amount
                    && !$this->claimed($this->ledger->onBillables([$item->id]), $group)) {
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
                return ChargeLedger::VOID_ITEM_GONE;
            }
        }
        if ($item->cancelled) {
            return ChargeLedger::VOID_ITEM_CANCELLED;
        }
        $invoice = $this->whmcs->invoice($item->invoiceId);
        if ($invoice === null) {
            return ChargeLedger::VOID_ITEM_GONE;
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
     * The line of a gone item found again on the client's invoices: the same
     * text and amount, on an invoice that is not cancelled, claimed by no
     * other live charge. The rows are pointed at it.
     *
     * @param list<ChargeRow> $rows
     */
    private function relocate(int $clientId, string $group, array $rows): ?InvoiceItemRow
    {
        $description = $rows[0]->lineDescription;
        if ($description === '') {
            return null;
        }
        $amount = self::sum($rows);
        foreach ($this->whmcs->clientItemsByDescription($clientId, $description) as $candidate) {
            if ($candidate->amountCents !== $amount || $this->claimed($this->ledger->onItems([$candidate->id]), $group)) {
                continue;
            }
            $invoice = $this->whmcs->invoice($candidate->invoiceId);
            if ($invoice === null || $invoice->status === 'Cancelled') {
                continue;
            }
            $this->ledger->repoint($group, $candidate->id);

            return $candidate;
        }

        return null;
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
     * Removes the re-bills of restored charges from invoices still Unpaid;
     * records "storage charged twice" for those that cannot be removed.
     *
     * @param list<int> $restored
     */
    private function withdrawRebills(int $addonId, int $invoiceId, array $restored): void
    {
        $groups = [];
        foreach ($restored as $id) {
            foreach ($this->ledger->rebillsOf($id) as $rebill) {
                $groups[$rebill->lineGroup] = true;
            }
        }
        foreach (array_keys($groups) as $group) {
            $group = (string) $group;
            $rows = array_values(array_filter($this->ledger->group($group), static fn (ChargeRow $r): bool => $r->isLive()));
            if ($rows === []) {
                continue;
            }
            $amount = self::sum($rows);
            $only = array_filter($rows, static fn (ChargeRow $r): bool => !in_array($r->rebillOf, $restored, true)) === [];
            $first = $rows[0];
            $item = $first->invoiceItemId === null ? null : $this->whmcs->invoiceItem($first->invoiceItemId);
            $on = $item === null ? null : $this->whmcs->invoice($item->invoiceId);
            if ($only && $first->state === Charge::STATE_CONFIRMED && $item !== null && $on !== null
                && in_array($on->status, ['Unpaid', 'Draft'], true) && $item->invoiceId !== $invoiceId) {
                try {
                    $this->api->deleteLines($item->invoiceId, [$item->id]);
                } catch (\Throwable) {
                    // Judged below: the line is still there.
                }
                if ($this->whmcs->invoiceItem($item->id) === null) {
                    $this->whmcs->transaction(function () use ($addonId, $rows): void {
                        if ($this->whmcs->lockBinding($addonId) !== null) {
                            $this->ledger->void($addonId, array_map(static fn (ChargeRow $r): int => $r->id, $rows), ChargeLedger::VOID_REBILL_WITHDRAWN);
                        }
                    });
                    continue;
                }
            }
            $this->record(self::GROUP_CLIENT_WRONGED, self::KIND_CHARGED_TWICE, sprintf(
                'Storage charged twice for addon #%d: invoice #%d is open again and %s carries the same storage again (%s); credit the client for one of them.',
                $addonId,
                $invoiceId,
                $item !== null ? 'invoice #' . $item->invoiceId : ($first->billableId !== null ? 'billable item #' . $first->billableId : 'a line still being added'),
                Money::format($amount)
            ), $addonId);
        }
    }

    /**
     * The addons with a charge whose item is on the invoice, or that was
     * first added to it.
     *
     * @return list<int>
     */
    private function addonsOn(int $invoiceId): array
    {
        $itemIds = array_map(static fn (InvoiceItemRow $i): int => $i->id, $this->whmcs->invoiceItems($invoiceId));
        $addons = [];
        foreach (array_merge($this->ledger->onItems($itemIds), $this->ledger->addedTo($invoiceId)) as $row) {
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
    private function confirmedGroups(int $addonId): array
    {
        $groups = [];
        foreach ($this->ledger->rows($addonId) as $row) {
            if ($row->state === Charge::STATE_CONFIRMED && $row->invoiceItemId !== null) {
                $groups[$row->lineGroup][] = $row;
            }
        }

        return $groups;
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
