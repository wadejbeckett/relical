<?php

// SPDX-License-Identifier: GPL-3.0-or-later

declare(strict_types=1);

namespace WHMCS\Module\Server\Relical\Billing;

/**
 * One month slot of an addon (`mod_relical_slots`; plan D3.2): its days,
 * and the terms and currency it keeps for life, copied in when the slot was
 * first stored, so a later settings change never reaches it.
 *
 * A slot that is not stored yet (version null) is one the planner made from
 * the grid; the code that records a charge on it stores it first.
 */
final class Slot
{
    private function __construct(
        private readonly string $start,
        private readonly string $end,
        private readonly int $termsId,
        private readonly string $currency,
        private readonly int $blockCents,
        private readonly int $blockBytes,
        private readonly int $floorBlocks,
        private readonly ?string $shortfallSince,
        private readonly ?int $version,
    ) {
        if (strcmp(Day::check($start), Day::check($end)) > 0) {
            throw new \InvalidArgumentException('A slot cannot end before it starts: ' . $start . ' - ' . $end);
        }
        if ($currency === '') {
            throw new \InvalidArgumentException('A slot has a currency');
        }
        if ($blockCents < 1) {
            throw new \InvalidArgumentException('A slot\'s block price is above zero: ' . $blockCents);
        }
        if ($blockBytes < 1 || $floorBlocks < 0) {
            throw new \InvalidArgumentException('A slot needs a block of at least one byte and a floor of at least zero');
        }
        if ($shortfallSince !== null) {
            Day::check($shortfallSince);
        }
        if ($version !== null && $version < 0) {
            throw new \InvalidArgumentException('A slot version cannot be negative: ' . $version);
        }
    }

    /**
     * A slot not stored yet, with the terms chosen for it.
     *
     * @throws \InvalidArgumentException when the terms do not price the currency
     */
    public static function open(string $start, string $end, Terms $terms, string $currency): self
    {
        $blockCents = $terms->blockCents($currency);
        if ($blockCents === null) {
            throw new \InvalidArgumentException('Terms ' . $terms->id() . ' set no block price in ' . $currency);
        }

        return new self($start, $end, $terms->id(), $currency, $blockCents, $terms->blockBytes(), $terms->floorBlocks(), null, null);
    }

    /**
     * A slot row as stored.
     */
    public static function stored(
        string $start,
        string $end,
        int $termsId,
        string $currency,
        int $blockCents,
        int $blockBytes,
        int $floorBlocks,
        ?string $shortfallSince,
        int $version,
    ): self {
        return new self($start, $end, $termsId, $currency, $blockCents, $blockBytes, $floorBlocks, $shortfallSince, $version);
    }

    /**
     * The same slot once its row exists.
     */
    public function asStored(int $version = 1): self
    {
        return new self(
            $this->start,
            $this->end,
            $this->termsId,
            $this->currency,
            $this->blockCents,
            $this->blockBytes,
            $this->floorBlocks,
            $this->shortfallSince,
            $version,
        );
    }

    public function withShortfallSince(?string $day): self
    {
        return new self(
            $this->start,
            $this->end,
            $this->termsId,
            $this->currency,
            $this->blockCents,
            $this->blockBytes,
            $this->floorBlocks,
            $day,
            $this->version,
        );
    }

    public function start(): string
    {
        return $this->start;
    }

    public function end(): string
    {
        return $this->end;
    }

    public function termsId(): int
    {
        return $this->termsId;
    }

    public function currency(): string
    {
        return $this->currency;
    }

    public function blockCents(): int
    {
        return $this->blockCents;
    }

    public function blockBytes(): int
    {
        return $this->blockBytes;
    }

    public function floorBlocks(): int
    {
        return $this->floorBlocks;
    }

    public function shortfallSince(): ?string
    {
        return $this->shortfallSince;
    }

    public function version(): ?int
    {
        return $this->version;
    }

    public function isStored(): bool
    {
        return $this->version !== null;
    }

    /**
     * Whether any day of the slot lies from $from to $through.
     */
    public function overlaps(string $from, string $through): bool
    {
        return strcmp($this->start, $through) <= 0 && strcmp($this->end, $from) >= 0;
    }
}
