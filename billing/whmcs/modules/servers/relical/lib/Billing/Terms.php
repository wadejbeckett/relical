<?php

// SPDX-License-Identifier: GPL-3.0-or-later

declare(strict_types=1);

namespace WHMCS\Module\Server\Relical\Billing;

/**
 * One row of `mod_relical_terms`: the block size, floor and prices in force
 * from a moment on (plan 4.1, D3.2). Every save of the price, size or floor
 * settings writes one; a slot takes the terms in force when it began and
 * keeps them for life.
 *
 * Prices are per currency code: `block_cents` (null when the price is not
 * set: no storage is billed in that currency until it is), `recovery_cents`
 * (null when not set), `source` (`setting`, or `rate` for a price converted
 * with WHMCS's rate, rounded up) and the `rate` used.
 */
final class Terms
{
    public const SOURCE_SETTING = 'setting';
    public const SOURCE_RATE = 'rate';

    /**
     * @param array<string, array{block_cents: int|null, recovery_cents: int|null, source: string, rate: string|null}> $prices
     */
    public function __construct(
        private readonly int $id,
        private readonly \DateTimeImmutable $effectiveFrom,
        private readonly int $blockBytes,
        private readonly int $floorBlocks,
        private readonly array $prices,
    ) {
        if ($id < 1) {
            throw new \InvalidArgumentException('A terms id is positive: ' . $id);
        }
        if ($blockBytes < 1) {
            throw new \InvalidArgumentException('A block must be at least one byte: ' . $blockBytes);
        }
        if ($floorBlocks < 0) {
            throw new \InvalidArgumentException('A floor cannot be negative: ' . $floorBlocks);
        }
        foreach ($prices as $currency => $price) {
            if (preg_match('/^[A-Z0-9]{1,10}$/D', (string) $currency) !== 1) {
                throw new \InvalidArgumentException('Not a currency code: "' . $currency . '"');
            }
            foreach (['block_cents', 'recovery_cents'] as $key) {
                if ($price[$key] !== null && $price[$key] < 1) {
                    throw new \InvalidArgumentException(
                        'A ' . $key . ' price is above zero or not set, never ' . $price[$key] . ' (' . $currency . ')'
                    );
                }
            }
            if ($price['source'] !== self::SOURCE_SETTING && $price['source'] !== self::SOURCE_RATE) {
                throw new \InvalidArgumentException('Unknown price source: "' . $price['source'] . '"');
            }
            if ($price['source'] === self::SOURCE_RATE && $price['rate'] === null) {
                throw new \InvalidArgumentException('A converted price records its rate (' . $currency . ')');
            }
        }
    }

    /**
     * The terms a slot takes, for a slot that begins at $slotBegins and is
     * billed in $currency: the terms in force then, when they price that
     * currency; when they do not (the price was not set), the first later
     * terms that do, so the slot is collected once the price is set. Null
     * when no terms price the currency.
     *
     * @param list<self> $terms in any order
     */
    public static function forSlot(array $terms, \DateTimeImmutable $slotBegins, string $currency): ?self
    {
        usort($terms, static fn (self $a, self $b): int => [$a->effectiveFrom, $a->id] <=> [$b->effectiveFrom, $b->id]);
        $inForce = null;
        foreach ($terms as $candidate) {
            if ($candidate->effectiveFrom <= $slotBegins) {
                $inForce = $candidate;
            }
        }
        if ($inForce !== null && $inForce->blockCents($currency) !== null) {
            return $inForce;
        }
        foreach ($terms as $candidate) {
            if ($candidate->effectiveFrom > $slotBegins && $candidate->blockCents($currency) !== null) {
                return $candidate;
            }
        }

        return null;
    }

    public function id(): int
    {
        return $this->id;
    }

    public function effectiveFrom(): \DateTimeImmutable
    {
        return $this->effectiveFrom;
    }

    public function blockBytes(): int
    {
        return $this->blockBytes;
    }

    public function floorBlocks(): int
    {
        return $this->floorBlocks;
    }

    /**
     * The block price in a currency, or null when it is not set.
     */
    public function blockCents(string $currency): ?int
    {
        return $this->prices[$currency]['block_cents'] ?? null;
    }

    /**
     * The recovery fee in a currency, or null when it is not set.
     */
    public function recoveryCents(string $currency): ?int
    {
        return $this->prices[$currency]['recovery_cents'] ?? null;
    }

    public function priceSource(string $currency): ?string
    {
        return $this->prices[$currency]['source'] ?? null;
    }

    public function rate(string $currency): ?string
    {
        return $this->prices[$currency]['rate'] ?? null;
    }

    /**
     * @return list<string>
     */
    public function currencies(): array
    {
        return array_map('strval', array_keys($this->prices));
    }
}
