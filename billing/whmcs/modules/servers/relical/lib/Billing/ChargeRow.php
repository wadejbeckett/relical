<?php

// SPDX-License-Identifier: GPL-3.0-or-later

declare(strict_types=1);

namespace WHMCS\Module\Server\Relical\Billing;

/**
 * One row of mod_relical_charges as stored (plan 4.1): the blocks it adds
 * to one slot of one addon, what it was added as (an invoice line, by its
 * item id, or a billable item), and its state.
 *
 * The rows of one line group were added as one invoice line or one
 * billable item: they are confirmed, released or voided together.
 * $invoiceId is where the line was first added and is never used to judge
 * the charge: WHMCS may move the item (plan D3.4). $blocksAfter is the
 * slot's charged blocks once the charge was planned (null on a row written
 * before the column existed). $sentAt is when the hook began sending its
 * line or billable item (null: never sent), and $seenItemId the highest
 * item id its invoice carried when it was written (null on a billable
 * row).
 */
final class ChargeRow
{
    public function __construct(
        public readonly int $id,
        public readonly int $addonId,
        public readonly string $slotStart,
        public readonly int $deltaBlocks,
        public readonly int $amountCents,
        public readonly string $kind,
        public readonly string $state,
        public readonly ?int $invoiceId,
        public readonly ?int $invoiceItemId,
        public readonly ?int $billableId,
        public readonly string $lineGroup,
        public readonly ?int $rebillOf,
        public readonly ?string $voidReason,
        public readonly string $createdAt,
        public readonly ?string $confirmedAt,
        public readonly ?string $voidedAt,
        public readonly string $lineDescription,
        public readonly ?int $blocksAfter = null,
        public readonly ?string $sentAt = null,
        public readonly ?int $seenItemId = null,
    ) {
    }

    /** The row as the charge planner counts it. */
    public function charge(): Charge
    {
        return new Charge($this->slotStart, $this->deltaBlocks, $this->state, $this->kind, $this->id);
    }

    public function isLive(): bool
    {
        return $this->state !== Charge::STATE_VOID;
    }

    /** Added (or to be added) as a billable item rather than an invoice line. */
    public function isBillable(): bool
    {
        return $this->invoiceId === null;
    }
}
