<?php

// SPDX-License-Identifier: GPL-3.0-or-later

declare(strict_types=1);

namespace WHMCS\Module\Server\Relical\Billing;

/**
 * One ledger row of `mod_relical_charges` as the planner sees it: the blocks
 * it adds to its slot and whether it is live (plan D3.2, D3.4).
 *
 * A charge is live while it is `adding` or `confirmed`; a `void` charge no
 * longer counts in its slot, so its blocks are charged again. The kind is
 * an attribute, not a key: every kind counts the same in its slot.
 */
final class Charge
{
    public const KIND_ADVANCE = 'advance';
    public const KIND_TOPUP = 'topup';
    public const KIND_CATCHUP = 'catchup';
    public const KIND_FINAL = 'final';

    public const KINDS = [self::KIND_ADVANCE, self::KIND_TOPUP, self::KIND_CATCHUP, self::KIND_FINAL];

    public const STATE_ADDING = 'adding';
    public const STATE_CONFIRMED = 'confirmed';
    public const STATE_VOID = 'void';

    public function __construct(
        private readonly string $slotStart,
        private readonly int $deltaBlocks,
        private readonly string $state,
        private readonly string $kind,
        private readonly ?int $id = null,
    ) {
        Day::check($slotStart);
        if ($deltaBlocks < 1) {
            throw new \InvalidArgumentException('A charge adds at least one block: ' . $deltaBlocks);
        }
        if (!in_array($state, [self::STATE_ADDING, self::STATE_CONFIRMED, self::STATE_VOID], true)) {
            throw new \InvalidArgumentException('Unknown charge state: "' . $state . '"');
        }
        if (!in_array($kind, self::KINDS, true)) {
            throw new \InvalidArgumentException('Unknown charge kind: "' . $kind . '"');
        }
    }

    public function withState(string $state): self
    {
        return new self($this->slotStart, $this->deltaBlocks, $state, $this->kind, $this->id);
    }

    public function slotStart(): string
    {
        return $this->slotStart;
    }

    public function deltaBlocks(): int
    {
        return $this->deltaBlocks;
    }

    public function state(): string
    {
        return $this->state;
    }

    public function kind(): string
    {
        return $this->kind;
    }

    public function id(): ?int
    {
        return $this->id;
    }

    public function isLive(): bool
    {
        return $this->state !== self::STATE_VOID;
    }
}
