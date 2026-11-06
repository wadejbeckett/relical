<?php

// SPDX-License-Identifier: GPL-3.0-or-later

declare(strict_types=1);

namespace WHMCS\Module\Server\Relical\Billing;

/**
 * One addon's billed size on one local day (`mod_relical_readings`; plan
 * D3.1).
 *
 * - `read`: measured by Plesk and placed on the installation's local date of
 *   its measured time, never on the day the module read it;
 * - `carried`: a day with no new reading repeats the last known figure, with
 *   that figure's measured time (stale alerts go by measured time);
 * - `assumed`: made only from a binding's destination at CreateAccount: one
 *   byte on the provider's storage or an unknown destination (so the floor
 *   applies), nothing on the client's own.
 */
final class Reading
{
    public const SOURCE_READ = 'read';
    public const SOURCE_CARRIED = 'carried';
    public const SOURCE_ASSUMED = 'assumed';

    private function __construct(
        private readonly string $day,
        private readonly int $billedBytes,
        private readonly string $owner,
        private readonly \DateTimeImmutable $measuredAt,
        private readonly \DateTimeImmutable $readAt,
        private readonly string $source,
    ) {
        Day::check($day);
        if ($billedBytes < 0) {
            throw new \InvalidArgumentException('A billed size cannot be negative: ' . $billedBytes);
        }
        if ($owner !== Blocks::OWNER_PROVIDER && $owner !== Blocks::OWNER_CLIENT) {
            throw new \InvalidArgumentException('Unknown destination owner: "' . $owner . '"');
        }
        if (!in_array($source, [self::SOURCE_READ, self::SOURCE_CARRIED, self::SOURCE_ASSUMED], true)) {
            throw new \InvalidArgumentException('Unknown reading source: "' . $source . '"');
        }
        if ($source === self::SOURCE_ASSUMED && $billedBytes !== self::assumedBytes($owner)) {
            throw new \InvalidArgumentException(
                'An assumed reading is 1 byte on the provider\'s storage or 0 on the client\'s, not ' . $billedBytes
            );
        }
    }

    /**
     * A figure Plesk measured, on the local day of its measured time.
     */
    public static function measured(
        int $billedBytes,
        string $owner,
        \DateTimeImmutable $measuredAt,
        \DateTimeImmutable $readAt,
        \DateTimeZone $zone,
    ): self {
        return new self(Day::of($measuredAt, $zone), $billedBytes, $owner, $measuredAt, $readAt, self::SOURCE_READ);
    }

    /**
     * The last known figure repeated on a later day.
     */
    public static function carried(self $last, string $day, \DateTimeImmutable $readAt): self
    {
        if (strcmp(Day::check($day), $last->day) <= 0) {
            throw new \InvalidArgumentException('A figure is carried only to a later day: ' . $day . ' after ' . $last->day);
        }

        return new self($day, $last->billedBytes, $last->owner, $last->measuredAt, $readAt, self::SOURCE_CARRIED);
    }

    /**
     * The first reading of a binding, from the `destination_owner` of the
     * `archive-enable` answer: `client` bills nothing; `provider`, or an
     * answer without a known owner, bills as one byte on the provider's
     * storage.
     */
    public static function assumed(?string $destinationOwner, \DateTimeImmutable $at, \DateTimeZone $zone): self
    {
        $owner = $destinationOwner === Blocks::OWNER_CLIENT ? Blocks::OWNER_CLIENT : Blocks::OWNER_PROVIDER;

        return new self(Day::of($at, $zone), self::assumedBytes($owner), $owner, $at, $at, self::SOURCE_ASSUMED);
    }

    /**
     * A row of `mod_relical_readings`. A `read` or `assumed` row must sit on
     * the local day of its measured time; a `carried` row on a later day.
     */
    public static function stored(
        string $day,
        int $billedBytes,
        string $owner,
        \DateTimeImmutable $measuredAt,
        \DateTimeImmutable $readAt,
        string $source,
        \DateTimeZone $zone,
    ): self {
        $reading = new self($day, $billedBytes, $owner, $measuredAt, $readAt, $source);
        $measuredDay = Day::of($measuredAt, $zone);
        $placed = $source === self::SOURCE_CARRIED
            ? strcmp($day, $measuredDay) > 0
            : $day === $measuredDay;
        if (!$placed) {
            throw new \InvalidArgumentException(
                'A ' . $source . ' reading measured on ' . $measuredDay . ' cannot sit on ' . $day
            );
        }

        return $reading;
    }

    public function day(): string
    {
        return $this->day;
    }

    public function billedBytes(): int
    {
        return $this->billedBytes;
    }

    public function owner(): string
    {
        return $this->owner;
    }

    public function measuredAt(): \DateTimeImmutable
    {
        return $this->measuredAt;
    }

    public function readAt(): \DateTimeImmutable
    {
        return $this->readAt;
    }

    public function source(): string
    {
        return $this->source;
    }

    public function billableBlocks(int $blockBytes, int $floorBlocks): int
    {
        return Blocks::billable($this->billedBytes, $blockBytes, $floorBlocks, $this->owner);
    }

    /**
     * Whether this reading is kept over another of the same day: a measured
     * or carried figure replaces an assumption, and a measured figure
     * replaces a carried one whatever their sizes (a figure is carried only
     * onto a day with no new reading); otherwise the provider's storage
     * outranks the client's (it bills at least the floor), and then the
     * larger size wins.
     */
    public function outranks(self $other): bool
    {
        $assumed = $this->source === self::SOURCE_ASSUMED;
        $otherAssumed = $other->source === self::SOURCE_ASSUMED;
        if ($assumed !== $otherAssumed) {
            return $otherAssumed;
        }
        $read = $this->source === self::SOURCE_READ;
        $otherRead = $other->source === self::SOURCE_READ;
        if ($read !== $otherRead) {
            return $read;
        }
        if ($this->owner !== $other->owner) {
            return $this->owner === Blocks::OWNER_PROVIDER;
        }

        return $this->billedBytes > $other->billedBytes;
    }

    private static function assumedBytes(string $owner): int
    {
        return $owner === Blocks::OWNER_CLIENT ? 0 : 1;
    }
}
