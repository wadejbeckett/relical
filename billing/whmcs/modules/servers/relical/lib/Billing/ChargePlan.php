<?php

// SPDX-License-Identifier: GPL-3.0-or-later

declare(strict_types=1);

namespace WHMCS\Module\Server\Relical\Billing;

/**
 * What one planning pass says to add, in the order planned (per kind, in
 * slot order), and the slots it could not price (no terms set a block price
 * in the slot's currency: listed for the administrator, never billed as
 * zero, collected once a price is set).
 */
final class ChargePlan
{
    /**
     * @param list<PlannedCharge> $charges
     * @param list<string>        $unpricedSlots slot starts
     */
    public function __construct(
        private readonly array $charges = [],
        private readonly array $unpricedSlots = [],
    ) {
    }

    /**
     * @return list<PlannedCharge>
     */
    public function charges(): array
    {
        return $this->charges;
    }

    /**
     * @return list<string>
     */
    public function unpricedSlots(): array
    {
        return $this->unpricedSlots;
    }

    public function isEmpty(): bool
    {
        return $this->charges === [];
    }

    /**
     * The sum of the planned amounts, all in one currency.
     *
     * @throws \LogicException when a slot kept an earlier currency of the
     *                         client: use totalsByCurrency()
     */
    public function totalCents(): int
    {
        $totals = $this->totalsByCurrency();
        if (count($totals) > 1) {
            throw new \LogicException('A plan in ' . implode(' and ', array_keys($totals)) . ' has no single total');
        }

        return $totals === [] ? 0 : (int) array_sum($totals);
    }

    /**
     * @return array<string, int> currency code => cents
     */
    public function totalsByCurrency(): array
    {
        $totals = [];
        foreach ($this->charges as $charge) {
            $totals[$charge->currency()] = Money::sum([$totals[$charge->currency()] ?? 0, $charge->amountCents()]);
        }

        return $totals;
    }

    /**
     * The slots this plan charges that have no row yet: stored before (in
     * the same transaction as) the charges.
     *
     * @return list<Slot>
     */
    public function newSlots(): array
    {
        $slots = [];
        foreach ($this->charges as $charge) {
            if (!$charge->slot()->isStored()) {
                $slots[$charge->slot()->start()] = $charge->slot();
            }
        }

        return array_values($slots);
    }

    public function merge(self $other): self
    {
        return new self(
            array_merge($this->charges, $other->charges),
            array_values(array_unique(array_merge($this->unpricedSlots, $other->unpricedSlots))),
        );
    }
}
