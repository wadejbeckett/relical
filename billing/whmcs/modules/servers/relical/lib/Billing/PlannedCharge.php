<?php

// SPDX-License-Identifier: GPL-3.0-or-later

declare(strict_types=1);

namespace WHMCS\Module\Server\Relical\Billing;

/**
 * A charge the planner says to add: blocks for one slot, priced at that
 * slot's own block price in that slot's own currency. Never zero and never
 * negative.
 */
final class PlannedCharge
{
    private readonly int $amountCents;

    /**
     * @param int $chargedBefore the slot's live blocks before this charge
     */
    public function __construct(
        private readonly Slot $slot,
        private readonly string $kind,
        private readonly int $deltaBlocks,
        private readonly int $chargedBefore,
    ) {
        if (!in_array($kind, Charge::KINDS, true)) {
            throw new \InvalidArgumentException('Unknown charge kind: "' . $kind . '"');
        }
        if ($deltaBlocks < 1) {
            throw new \InvalidArgumentException('A planned charge adds at least one block: ' . $deltaBlocks);
        }
        if ($chargedBefore < 0) {
            throw new \InvalidArgumentException('Charged blocks cannot be negative: ' . $chargedBefore);
        }
        $this->amountCents = Money::times($slot->blockCents(), $deltaBlocks);
    }

    public function slot(): Slot
    {
        return $this->slot;
    }

    public function kind(): string
    {
        return $this->kind;
    }

    public function deltaBlocks(): int
    {
        return $this->deltaBlocks;
    }

    public function chargedBefore(): int
    {
        return $this->chargedBefore;
    }

    /**
     * The slot's live blocks once this charge is recorded.
     */
    public function blocksAfter(): int
    {
        return $this->chargedBefore + $this->deltaBlocks;
    }

    public function amountCents(): int
    {
        return $this->amountCents;
    }

    public function currency(): string
    {
        return $this->slot->currency();
    }
}
