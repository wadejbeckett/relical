<?php

// SPDX-License-Identifier: GPL-3.0-or-later

declare(strict_types=1);

namespace WHMCS\Module\Server\Relical\Billing;

/**
 * One addon's readings, one per local day (plan D3.1).
 *
 * - The day's figure is the highest measured figure of that day, else the
 *   highest carried one, else the assumption (Reading::outranks).
 * - The figure of a day without a reading is the last one before it
 *   (carried forward): a failed or missing read never bills zero.
 * - A reading counts from its own day on, never for earlier days: a later
 *   figure is not backfilled over a gap.
 * - Before the first reading there is nothing to bill on a day; the planner
 *   charges a slot that ended before the first measured figure by at least
 *   that figure (firstMeasured(), plan D3.1).
 *
 * Immutable: with() returns a new series.
 */
final class ReadingSeries
{
    /** @var array<string, Reading> keyed by day, in day order */
    private array $byDay = [];

    private function __construct()
    {
    }

    /**
     * @param list<Reading> $readings in any order
     */
    public static function of(array $readings): self
    {
        $series = new self();
        foreach ($readings as $reading) {
            $series->keep($reading);
        }
        ksort($series->byDay, SORT_STRING);

        return $series;
    }

    public function with(Reading $reading): self
    {
        $series = clone $this;
        $series->keep($reading);
        ksort($series->byDay, SORT_STRING);

        return $series;
    }

    /**
     * The series without the readings of days after $day (the addon's end).
     */
    public function through(string $day): self
    {
        Day::check($day);
        $series = new self();
        foreach ($this->byDay as $readingDay => $reading) {
            if (strcmp((string) $readingDay, $day) <= 0) {
                $series->byDay[(string) $readingDay] = $reading;
            }
        }

        return $series;
    }

    /**
     * @return list<Reading> in day order
     */
    public function all(): array
    {
        return array_values($this->byDay);
    }

    /**
     * The reading kept for exactly this day, if any.
     */
    public function onDay(string $day): ?Reading
    {
        return $this->byDay[Day::check($day)] ?? null;
    }

    /**
     * The figure in force on a day: that day's reading, else the last one
     * before it; null before the first reading.
     */
    public function valueOn(string $day): ?Reading
    {
        Day::check($day);
        $found = null;
        foreach ($this->byDay as $readingDay => $reading) {
            if (strcmp((string) $readingDay, $day) > 0) {
                break;
            }
            $found = $reading;
        }

        return $found;
    }

    /**
     * The day of the first reading of any source, or null when there is none.
     */
    public function firstDay(): ?string
    {
        $first = array_key_first($this->byDay);

        return $first === null ? null : (string) $first;
    }

    /**
     * The first figure Plesk measured (source `read`) on or before $through;
     * null when there is none yet. Assumed and carried rows are skipped.
     */
    public function firstMeasured(string $through): ?Reading
    {
        Day::check($through);
        foreach ($this->byDay as $day => $reading) {
            if (strcmp((string) $day, $through) > 0) {
                break;
            }
            if ($reading->source() === Reading::SOURCE_READ) {
                return $reading;
            }
        }

        return null;
    }

    /**
     * Billable blocks on one day; 0 before the first reading.
     */
    public function blocksOn(string $day, int $blockBytes, int $floorBlocks): int
    {
        $reading = $this->valueOn($day);

        return $reading === null ? 0 : $reading->billableBlocks($blockBytes, $floorBlocks);
    }

    /**
     * The highest billable blocks of any day from $from to $through: the
     * figure in force on $from and every reading of a later day up to
     * $through. 0 when no reading is in force in the window.
     */
    public function peakBlocks(string $from, string $through, int $blockBytes, int $floorBlocks): int
    {
        Day::check($from);
        Day::check($through);
        if (strcmp($from, $through) > 0) {
            return 0;
        }
        $peak = $this->blocksOn($from, $blockBytes, $floorBlocks);
        foreach ($this->byDay as $readingDay => $reading) {
            $readingDay = (string) $readingDay;
            if (strcmp($readingDay, $from) <= 0) {
                continue;
            }
            if (strcmp($readingDay, $through) > 0) {
                break;
            }
            $peak = max($peak, $reading->billableBlocks($blockBytes, $floorBlocks));
        }

        return $peak;
    }

    private function keep(Reading $reading): void
    {
        $current = $this->byDay[$reading->day()] ?? null;
        if ($current === null || $reading->outranks($current)) {
            $this->byDay[$reading->day()] = $reading;
        }
    }
}
