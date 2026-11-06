<?php

// SPDX-License-Identifier: GPL-3.0-or-later

declare(strict_types=1);

namespace Relical\Whmcs\Tests\Unit\Billing;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use WHMCS\Module\Server\Relical\Billing\Day;
use WHMCS\Module\Server\Relical\Billing\SlotGrid;

/**
 * Plan W3 and D3.2: month slots on the grid of the recurring due day, a
 * partial first slot when the first period starts off the grid, the due
 * day clamped to the month's last day, and the span from the first invoiced
 * period start to the paid-up or invoiced end, never past the end date.
 */
#[CoversClass(SlotGrid::class)]
#[CoversClass(Day::class)]
final class SlotGridTest extends TestCase
{
    private \DateTimeZone $zone;

    protected function setUp(): void
    {
        $this->zone = new \DateTimeZone('Europe/Berlin');
    }

    private function grid(int $dueDay, string $from = '2026-01-01', string $to = '2030-12-31', ?string $end = null): SlotGrid
    {
        return SlotGrid::onDueDay($dueDay, $from, $to, $end, $this->zone);
    }

    public function testSlotsRunFromAGridDateToTheDayBeforeTheNext(): void
    {
        self::assertSame(
            [['2026-11-03', '2026-12-02'], ['2026-12-03', '2027-01-02']],
            $this->grid(3)->ranges('2026-11-03', '2027-01-02'),
        );
    }

    public function testAFirstPeriodOffTheGridStartsWithAPartialSlot(): void
    {
        // Example 6: parent due on the 1st, ordered 20 November, first period 20/11-31/12.
        self::assertSame(
            [['2026-11-20', '2026-11-30'], ['2026-12-01', '2026-12-31']],
            $this->grid(1)->ranges('2026-11-20', '2026-12-31'),
        );
    }

    public function testADueDayBeyondAMonthsEndIsClampedToItsLastDay(): void
    {
        self::assertSame(
            [
                ['2027-01-31', '2027-02-27'],
                ['2027-02-28', '2027-03-30'],
                ['2027-03-31', '2027-04-29'],
                ['2027-04-30', '2027-05-30'],
            ],
            $this->grid(31)->ranges('2027-01-31', '2027-05-30'),
        );
        self::assertSame(
            [['2028-01-31', '2028-02-28'], ['2028-02-29', '2028-03-30']],
            $this->grid(31)->ranges('2028-01-31', '2028-03-30'),
        );
    }

    public function testARangeThatStartsOnTheLastDayIsReturnedWhole(): void
    {
        self::assertSame(
            [['2026-11-03', '2026-12-02'], ['2026-12-03', '2027-01-02']],
            $this->grid(3)->ranges('2026-11-03', '2026-12-03'),
        );
        self::assertSame([], $this->grid(3)->ranges('2026-12-03', '2026-12-02'));
    }

    /**
     * @return iterable<string, array{string, int}>
     */
    public static function dueDates(): iterable
    {
        yield 'mid-month' => ['2027-03-03', 3];
        yield 'the 30th of a 31-day month' => ['2027-03-30', 30];
        yield 'the last of February' => ['2027-02-28', 31];
        yield 'the last of a leap February' => ['2028-02-29', 31];
        yield 'the last of April' => ['2027-04-30', 31];
        yield 'the 31st' => ['2027-05-31', 31];
    }

    #[DataProvider('dueDates')]
    public function testTheDueDayIsTheDayOfTheNextDueDateWithAMonthsLastDayAsItsEnd(string $nextDueDate, int $dueDay): void
    {
        self::assertSame($dueDay, SlotGrid::dueDayOf($nextDueDate));
    }

    /**
     * @return iterable<string, array{int}>
     */
    public static function monthEndDueDays(): iterable
    {
        yield 'the 28th' => [28];
        yield 'the 29th' => [29];
        yield 'the 30th' => [30];
        yield 'the 31st' => [31];
    }

    /**
     * WHMCS's next due date for an addon due late in the month is clamped in
     * short months; recomputing the grid from it each month, with every
     * slot already made kept as it is, still gives one slot per month: none
     * lost and no extra partial slot.
     */
    #[DataProvider('monthEndDueDays')]
    public function testAMonthEndDueDayGivesOneContiguousSlotPerMonth(int $dueDay): void
    {
        $fixed = [];
        $start = sprintf('2027-01-%02d', $dueDay);
        $cursor = $start;
        for ($i = 0; $i < 24; $i++) {
            [$year, $month] = [(int) substr($cursor, 0, 4), (int) substr($cursor, 5, 2)];
            // The next due date WHMCS shows for this month: the due day, clamped.
            $nextDue = sprintf('%04d-%02d-%02d', $year, $month, min($dueDay, Day::lastOfMonth($year, $month)));
            $grid = SlotGrid::onDueDay(SlotGrid::dueDayOf($nextDue), $start, '2030-12-31', null, $this->zone);
            $ranges = $grid->ranges($start, Day::addDays($cursor, 1), $fixed);
            $fixed = array_slice($ranges, 0, $i + 1);
            $cursor = Day::addDays($fixed[$i][1], 1);
        }

        self::assertCount(24, $fixed);
        for ($i = 1; $i < 24; $i++) {
            self::assertSame(Day::addDays($fixed[$i - 1][1], 1), $fixed[$i][0], 'contiguous at ' . $i);
            $length = Day::between($fixed[$i][0], $fixed[$i][1]) + 1;
            self::assertGreaterThanOrEqual(27, $length, 'slot ' . $i . ' too short');
            self::assertLessThanOrEqual(32, $length, 'slot ' . $i . ' too long');
        }
    }

    public function testSlotsAlreadyMadeAreKeptAndTheGapAfterThemFollowsTheCurrentGrid(): void
    {
        // The due date was moved by hand from the 3rd to the 15th.
        self::assertSame(
            [
                ['2026-11-03', '2026-12-02'],
                ['2026-12-03', '2026-12-14'],
                ['2026-12-15', '2027-01-14'],
                ['2027-01-15', '2027-02-14'],
            ],
            $this->grid(15)->ranges('2026-11-03', '2027-01-20', [['2026-11-03', '2026-12-02']]),
        );
    }

    public function testAGapBeforeAKeptSlotEndsTheDayBeforeIt(): void
    {
        self::assertSame(
            [['2026-12-10', '2026-12-31'], ['2027-01-01', '2027-01-31'], ['2027-02-01', '2027-02-28']],
            $this->grid(1)->ranges('2026-12-10', '2027-02-01', [['2027-01-01', '2027-01-31']]),
        );
        // Off the kept slot's grid: the stretch before it is cut short at it.
        self::assertSame(
            [['2026-12-10', '2026-12-14'], ['2026-12-15', '2026-12-31'], ['2027-01-01', '2027-01-31'], ['2027-02-01', '2027-02-14']],
            $this->grid(15)->ranges('2026-12-10', '2027-02-01', [['2027-01-01', '2027-01-31']]),
        );
        // A kept slot that starts before the range is returned whole.
        self::assertSame(
            [['2027-01-01', '2027-01-31'], ['2027-02-01', '2027-02-28']],
            $this->grid(1)->ranges('2027-01-10', '2027-02-01', [['2027-01-01', '2027-01-31']]),
        );
    }

    public function testOverlappingKeptSlotsAreRefused(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->grid(3)->ranges('2026-11-03', '2027-01-02', [['2026-11-03', '2026-12-02'], ['2026-12-01', '2027-01-02']]);
    }

    /**
     * @return iterable<string, array{int}>
     */
    public static function invalidDueDays(): iterable
    {
        yield 'zero' => [0];
        yield 'thirty-two' => [32];
        yield 'negative' => [-3];
    }

    #[DataProvider('invalidDueDays')]
    public function testAnImpossibleDueDayIsRefused(int $dueDay): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->grid($dueDay);
    }

    public function testTheSpanEndsAtThePaidUpEndOrTheLatestInvoicedEndWhicheverIsLater(): void
    {
        $paidOnly = SlotGrid::forAddon('2026-12-03', '2026-11-03', null, null, $this->zone);
        self::assertSame(3, $paidOnly->dueDay());
        self::assertSame('2026-11-03', $paidOnly->spanStart());
        self::assertSame('2026-12-02', $paidOnly->spanEnd());

        $invoiced = SlotGrid::forAddon('2026-12-03', '2026-11-03', '2027-01-02', null, $this->zone);
        self::assertSame('2027-01-02', $invoiced->spanEnd());

        $olderInvoice = SlotGrid::forAddon('2027-01-03', '2026-11-03', '2026-12-02', null, $this->zone);
        self::assertSame('2027-01-02', $olderInvoice->spanEnd());
    }

    public function testTheSpanNeverRunsPastTheEndDate(): void
    {
        $ended = SlotGrid::forAddon('2027-05-03', '2027-03-03', '2027-08-02', '2027-07-26', $this->zone);
        self::assertSame('2027-07-26', $ended->spanEnd());
        self::assertSame('2027-07-26', $ended->endDay());
    }

    public function testAnInvoicedPeriodWidensTheSpan(): void
    {
        $unpaidFirst = SlotGrid::forAddon('2026-11-03', '2026-11-03', null, null, $this->zone);
        self::assertTrue($unpaidFirst->isEmpty());

        $withLine = $unpaidFirst->withInvoiced('2026-11-03', '2026-12-02');
        self::assertFalse($withLine->isEmpty());
        self::assertSame('2026-11-03', $withLine->spanStart());
        self::assertSame('2026-12-02', $withLine->spanEnd());

        $earlier = $withLine->withInvoiced('2026-10-20', '2026-11-02');
        self::assertSame('2026-10-20', $earlier->spanStart());
        self::assertSame('2026-12-02', $earlier->spanEnd());
    }

    public function testNextGridDateIsStrictlyLater(): void
    {
        $grid = $this->grid(31);
        self::assertSame('2027-02-28', $grid->nextGridDate('2027-01-31'));
        self::assertSame('2027-01-31', $grid->nextGridDate('2027-01-30'));
        self::assertSame('2027-03-31', $grid->nextGridDate('2027-02-28'));
        self::assertTrue($grid->isOnGrid('2027-02-28'));
        self::assertFalse($grid->isOnGrid('2027-03-28'));
    }

    public function testDayArithmetic(): void
    {
        self::assertSame('2027-03-01', Day::addDays('2027-02-28', 1));
        self::assertSame('2026-12-31', Day::addDays('2027-01-01', -1));
        self::assertSame(40, Day::between('2027-02-10', '2027-03-22'));
        self::assertSame(-1, Day::between('2027-01-02', '2027-01-01'));
        self::assertSame('2026-12-03', Day::of(new \DateTimeImmutable('2026-12-02T23:30:00Z'), $this->zone));
        self::assertSame(29, Day::lastOfMonth(2028, 2));
        self::assertEquals(
            new \DateTimeImmutable('2027-01-03 00:00:00', $this->zone),
            Day::startOf('2027-01-03', $this->zone),
        );

        $this->expectException(\InvalidArgumentException::class);
        Day::check('2027-02-29');
    }
}
