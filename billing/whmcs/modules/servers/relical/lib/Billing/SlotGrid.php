<?php

// SPDX-License-Identifier: GPL-3.0-or-later

declare(strict_types=1);

namespace WHMCS\Module\Server\Relical\Billing;

/**
 * An addon's month slots and the span in which they are billable (plan
 * D3.2).
 *
 * - The grid: a slot runs from a grid date to the day before the next one.
 *   The grid date of a month is the recurring due day, clamped to the
 *   month's last day.
 * - A stretch that starts off the grid (a prorated first period, a due date
 *   moved by hand) begins with a partial slot up to the next grid date.
 * - Slots already stored are kept exactly as they are (their start is their
 *   key and their terms are theirs for life); only the days after or between
 *   them follow the current grid.
 * - The span: from the start of the first invoiced period to the later of
 *   the paid-up end (next due date minus one day) and the end of the latest
 *   invoiced period, never past the day the addon ended. Slots come from the
 *   span, never only from invoice lines, so a month without an invoice line
 *   of its own is still a slot.
 */
final class SlotGrid
{
    private function __construct(
        private readonly int $dueDay,
        private readonly string $spanStart,
        private readonly string $spanEnd,
        private readonly ?string $endDay,
        private readonly \DateTimeZone $zone,
    ) {
        if ($dueDay < 1 || $dueDay > 31) {
            throw new \InvalidArgumentException('A due day is 1 to 31: ' . $dueDay);
        }
        Day::check($spanStart);
        Day::check($spanEnd);
        if ($endDay !== null) {
            Day::check($endDay);
        }
    }

    /**
     * The grid and span of an addon from WHMCS's own dates.
     *
     * @param string      $nextDueDate       `tblhostingaddons.nextduedate`: its day of month is the grid's
     * @param string      $firstPeriodStart  the start of the addon's first invoiced period
     * @param string|null $latestInvoicedEnd the end of the latest period an invoice carries, if later than paid
     * @param string|null $endDay            the local day the addon ended (Terminated, Cancelled, Fraud, Completed, deleted)
     */
    public static function forAddon(
        string $nextDueDate,
        string $firstPeriodStart,
        ?string $latestInvoicedEnd,
        ?string $endDay,
        \DateTimeZone $zone,
    ): self {
        $paidUpEnd = Day::addDays(Day::check($nextDueDate), -1);
        $spanEnd = $latestInvoicedEnd === null ? $paidUpEnd : Day::later($paidUpEnd, Day::check($latestInvoicedEnd));

        return new self(self::dueDayOf($nextDueDate), $firstPeriodStart, $spanEnd, $endDay, $zone);
    }

    public static function onDueDay(int $dueDay, string $spanStart, string $spanEnd, ?string $endDay, \DateTimeZone $zone): self
    {
        return new self($dueDay, $spanStart, $spanEnd, $endDay, $zone);
    }

    /**
     * The grid's due day from a next due date: its day of month, except that
     * the last day of a month stands for every due day it is the clamp of
     * (31): an addon due on the 31st shows 28 February, and taking 28 as its
     * due day would cut a partial slot from 28 to 30 March.
     */
    public static function dueDayOf(string $nextDueDate): int
    {
        if (Day::isLastOfMonth($nextDueDate)) {
            return 31;
        }

        return Day::parts($nextDueDate)[2];
    }

    /**
     * The same grid with an invoiced period added to the span (the line
     * being planned is invoiced by definition).
     */
    public function withInvoiced(string $periodStart, string $periodEnd): self
    {
        Day::check($periodStart);
        Day::check($periodEnd);
        if (strcmp($periodStart, $periodEnd) > 0) {
            throw new \InvalidArgumentException('A period cannot end before it starts: ' . $periodStart . ' - ' . $periodEnd);
        }
        return new self(
            $this->dueDay,
            Day::earlier($this->spanStart, $periodStart),
            Day::later($this->spanEnd, $periodEnd),
            $this->endDay,
            $this->zone,
        );
    }

    public function dueDay(): int
    {
        return $this->dueDay;
    }

    public function spanStart(): string
    {
        return $this->spanStart;
    }

    /**
     * The last billable day of the span: never past the end date.
     */
    public function spanEnd(): string
    {
        return $this->endDay === null ? $this->spanEnd : Day::earlier($this->spanEnd, $this->endDay);
    }

    public function endDay(): ?string
    {
        return $this->endDay;
    }

    public function zone(): \DateTimeZone
    {
        return $this->zone;
    }

    /**
     * No period has been invoiced or paid yet.
     */
    public function isEmpty(): bool
    {
        return strcmp($this->spanEnd, $this->spanStart) < 0;
    }

    public function gridDate(int $year, int $month): string
    {
        return sprintf('%04d-%02d-%02d', $year, $month, min($this->dueDay, Day::lastOfMonth($year, $month)));
    }

    public function isOnGrid(string $day): bool
    {
        [$year, $month] = Day::parts($day);

        return $this->gridDate($year, $month) === $day;
    }

    /**
     * The first grid date strictly after a day.
     */
    public function nextGridDate(string $day): string
    {
        [$year, $month] = Day::parts($day);
        $candidate = $this->gridDate($year, $month);
        if (strcmp($candidate, $day) > 0) {
            return $candidate;
        }
        if ($month === 12) {
            return $this->gridDate($year + 1, 1);
        }

        return $this->gridDate($year, $month + 1);
    }

    /**
     * The slot ranges that start from $from to $through, in order, each
     * returned whole: kept ranges as they are (one that holds $from is
     * returned from its own start), the days outside them cut on the grid.
     *
     * @param list<array{0: string, 1: string}> $fixed the stored slots' ranges
     *
     * @return list<array{0: string, 1: string}>
     *
     * @throws \InvalidArgumentException when kept ranges overlap or are reversed
     */
    public function ranges(string $from, string $through, array $fixed = []): array
    {
        Day::check($from);
        Day::check($through);
        $fixed = self::sortedFixed($fixed);

        $ranges = [];
        $cursor = $from;
        foreach ($fixed as [$start, $end]) {
            if (strcmp($start, $from) < 0 && strcmp($end, $from) >= 0) {
                $ranges[] = [$start, $end];
                $cursor = Day::addDays($end, 1);
            }
        }
        $next = 0;
        while (strcmp($cursor, $through) <= 0) {
            while ($next < count($fixed) && strcmp($fixed[$next][1], $cursor) < 0) {
                $next++;
            }
            if ($next < count($fixed) && $fixed[$next][0] === $cursor) {
                $ranges[] = $fixed[$next];
                $cursor = Day::addDays($fixed[$next][1], 1);
                continue;
            }
            $end = Day::addDays($this->nextGridDate($cursor), -1);
            if ($next < count($fixed)) {
                $end = Day::earlier($end, Day::addDays($fixed[$next][0], -1));
            }
            $ranges[] = [$cursor, $end];
            $cursor = Day::addDays($end, 1);
        }

        return $ranges;
    }

    /**
     * @param list<array{0: string, 1: string}> $fixed
     *
     * @return list<array{0: string, 1: string}>
     */
    private static function sortedFixed(array $fixed): array
    {
        foreach ($fixed as [$start, $end]) {
            if (strcmp(Day::check($start), Day::check($end)) > 0) {
                throw new \InvalidArgumentException('A slot cannot end before it starts: ' . $start . ' - ' . $end);
            }
        }
        usort($fixed, static fn (array $a, array $b): int => strcmp($a[0], $b[0]));
        for ($i = 1; $i < count($fixed); $i++) {
            if (strcmp($fixed[$i][0], $fixed[$i - 1][1]) <= 0) {
                throw new \InvalidArgumentException(
                    'Stored slots overlap: ' . $fixed[$i - 1][0] . ' - ' . $fixed[$i - 1][1]
                    . ' and ' . $fixed[$i][0] . ' - ' . $fixed[$i][1]
                );
            }
        }

        return $fixed;
    }
}
