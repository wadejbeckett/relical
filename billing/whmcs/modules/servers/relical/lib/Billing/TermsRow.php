<?php

// SPDX-License-Identifier: GPL-3.0-or-later

declare(strict_types=1);

namespace WHMCS\Module\Server\Relical\Billing;

/**
 * One row of mod_relical_terms as TermsStore wrote it (plan 4.1, D3.2): the
 * block size, floor and prices in force from $effectiveFrom on.
 *
 * Per currency code: block_cents and recovery_cents (null when not set, never
 * 0), source (how the block price was obtained: setting, or rate for a price
 * converted from the default currency and rounded up), rate (the WHMCS rate
 * used when any price of that currency was converted, else null) and
 * recovery_source (setting, rate, or null when no fee is set). A currency
 * that has neither a price nor a rate is absent: hasCurrency() is false.
 */
final class TermsRow
{
    public const SOURCE_SETTING = 'setting';
    public const SOURCE_RATE = 'rate';

    /**
     * @param array<string, array{block_cents: int|null, recovery_cents: int|null, source: string, rate: string|null, recovery_source: string|null}> $prices
     */
    public function __construct(
        public readonly int $id,
        public readonly \DateTimeImmutable $effectiveFrom,
        public readonly int $blockBytes,
        public readonly int $floorBlocks,
        private readonly array $prices,
        public readonly ?string $savedBy,
    ) {
    }

    /**
     * The prices per currency without recovery_source: the shape the
     * planner's terms take.
     *
     * @return array<string, array{block_cents: int|null, recovery_cents: int|null, source: string, rate: string|null}>
     */
    public function prices(): array
    {
        $out = [];
        foreach ($this->prices as $code => $price) {
            $out[$code] = [
                'block_cents' => $price['block_cents'],
                'recovery_cents' => $price['recovery_cents'],
                'source' => $price['source'],
                'rate' => $price['rate'],
            ];
        }

        return $out;
    }

    /**
     * The prices per currency as stored, recovery_source included.
     *
     * @return array<string, array{block_cents: int|null, recovery_cents: int|null, source: string, rate: string|null, recovery_source: string|null}>
     */
    public function entries(): array
    {
        return $this->prices;
    }

    public function hasCurrency(string $code): bool
    {
        return isset($this->prices[$code]);
    }

    public function blockCents(string $code): ?int
    {
        return $this->prices[$code]['block_cents'] ?? null;
    }

    public function recoveryCents(string $code): ?int
    {
        return $this->prices[$code]['recovery_cents'] ?? null;
    }

    public function priceSource(string $code): ?string
    {
        return $this->prices[$code]['source'] ?? null;
    }

    public function recoverySource(string $code): ?string
    {
        return $this->prices[$code]['recovery_source'] ?? null;
    }

    public function rate(string $code): ?string
    {
        return $this->prices[$code]['rate'] ?? null;
    }
}
