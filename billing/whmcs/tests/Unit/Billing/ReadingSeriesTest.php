<?php

// SPDX-License-Identifier: GPL-3.0-or-later

declare(strict_types=1);

namespace Relical\Whmcs\Tests\Unit\Billing;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use WHMCS\Module\Server\Relical\Billing\Blocks;
use WHMCS\Module\Server\Relical\Billing\Day;
use WHMCS\Module\Server\Relical\Billing\Reading;
use WHMCS\Module\Server\Relical\Billing\ReadingSeries;

/**
 * Plan W3 and D3.1: one reading per addon per local day (the day's highest),
 * a failed or missing read carries the last known figure, a reading is
 * placed on the day it was measured and never backfilled, and an assumed
 * reading comes only from a binding's destination.
 */
#[CoversClass(Reading::class)]
#[CoversClass(ReadingSeries::class)]
#[CoversClass(Day::class)]
final class ReadingSeriesTest extends TestCase
{
    private const GB = 1_000_000_000;
    private const BLOCK = 100 * self::GB;

    private \DateTimeZone $zone;

    protected function setUp(): void
    {
        $this->zone = new \DateTimeZone('Europe/Berlin');
    }

    private function at(string $local): \DateTimeImmutable
    {
        return new \DateTimeImmutable($local, $this->zone);
    }

    private function read(string $local, int $bytes, string $owner = Blocks::OWNER_PROVIDER): Reading
    {
        return Reading::measured($bytes, $owner, $this->at($local), $this->at($local), $this->zone);
    }

    public function testAReadingIsPlacedOnTheLocalDayItWasMeasured(): void
    {
        // 23:30 UTC on 2 December is 00:30 on 3 December in the installation's zone.
        $utc = new \DateTimeImmutable('2026-12-02T23:30:00Z');
        $reading = Reading::measured(5 * self::GB, Blocks::OWNER_PROVIDER, $utc, $utc, $this->zone);

        self::assertSame('2026-12-03', $reading->day());
        self::assertSame(Reading::SOURCE_READ, $reading->source());
        self::assertEquals($utc, $reading->measuredAt());
    }

    public function testTwoReadingsOnOneDayKeepTheHigher(): void
    {
        $series = ReadingSeries::of([
            $this->read('2026-11-04 03:00', 141 * self::GB),
            $this->read('2026-11-04 15:00', 120 * self::GB),
        ]);

        $kept = $series->onDay('2026-11-04');
        self::assertNotNull($kept);
        self::assertSame(141 * self::GB, $kept->billedBytes());

        // The order they arrive in does not matter.
        $reversed = ReadingSeries::of([
            $this->read('2026-11-04 15:00', 120 * self::GB),
            $this->read('2026-11-04 03:00', 141 * self::GB),
        ]);
        self::assertSame(141 * self::GB, $reversed->onDay('2026-11-04')?->billedBytes());
    }

    public function testOnOneDayTheProviderOutranksTheClientAtTheSameSize(): void
    {
        $series = ReadingSeries::of([
            $this->read('2026-11-04 03:00', 0, Blocks::OWNER_CLIENT),
            $this->read('2026-11-04 15:00', 0, Blocks::OWNER_PROVIDER),
        ]);

        self::assertSame(Blocks::OWNER_PROVIDER, $series->onDay('2026-11-04')?->owner());
        self::assertSame(1, $series->blocksOn('2026-11-04', self::BLOCK, 1));
    }

    public function testAMeasurementReplacesAnAssumedReadingOfTheSameDay(): void
    {
        $assumed = Reading::assumed(null, $this->at('2026-11-03 10:00'), $this->zone);
        $measured = $this->read('2026-11-03 18:00', 0, Blocks::OWNER_CLIENT);

        self::assertSame(Blocks::OWNER_CLIENT, ReadingSeries::of([$assumed, $measured])->onDay('2026-11-03')?->owner());
        self::assertSame(Blocks::OWNER_CLIENT, ReadingSeries::of([$measured, $assumed])->onDay('2026-11-03')?->owner());
    }

    public function testTheLastKnownFigureIsCarriedForwardNeverZero(): void
    {
        $series = ReadingSeries::of([$this->read('2026-03-08 04:00', 296 * self::GB)]);

        // Reads fail from 10 to 28 March: every day still bills the last figure.
        foreach (['2026-03-10', '2026-03-20', '2026-03-28'] as $day) {
            self::assertSame(296 * self::GB, $series->valueOn($day)?->billedBytes(), $day);
            self::assertSame(3, $series->blocksOn($day, self::BLOCK, 1), $day);
        }
    }

    public function testALaterReadingIsNotBackfilledOverTheGap(): void
    {
        $series = ReadingSeries::of([
            $this->read('2026-03-08 04:00', 296 * self::GB),
            $this->read('2026-03-29 04:00', 312 * self::GB),
        ]);

        self::assertSame(3, $series->blocksOn('2026-03-28', self::BLOCK, 1));
        self::assertSame(4, $series->blocksOn('2026-03-29', self::BLOCK, 1));
        self::assertSame(3, $series->peakBlocks('2026-03-03', '2026-03-28', self::BLOCK, 1));
        self::assertSame(4, $series->peakBlocks('2026-03-03', '2026-04-02', self::BLOCK, 1));
    }

    public function testAMeasurementReplacesAHigherCarriedFigureOfTheSameDay(): void
    {
        // The cron read failed and carried 305 GB onto 24 February; the read
        // before invoicing then measured 296 GB on the same day.
        $last = $this->read('2027-02-20 03:40', 305 * self::GB);
        $carried = Reading::carried($last, '2027-02-24', $this->at('2027-02-24 00:05'));
        $measured = $this->read('2027-02-24 00:08', 296 * self::GB);

        foreach ([[$last, $carried, $measured], [$last, $measured, $carried]] as $order) {
            $series = ReadingSeries::of($order);
            self::assertSame(Reading::SOURCE_READ, $series->onDay('2027-02-24')?->source());
            self::assertSame(3, $series->blocksOn('2027-02-24', self::BLOCK, 1));
        }

        // Among carried rows of one day the higher figure is still kept.
        $low = Reading::carried($this->read('2027-02-19 03:40', 150 * self::GB), '2027-02-24', $this->at('2027-02-24 00:06'));
        self::assertSame(305 * self::GB, ReadingSeries::of([$low, $carried])->onDay('2027-02-24')?->billedBytes());
        self::assertSame(305 * self::GB, ReadingSeries::of([$carried, $low])->onDay('2027-02-24')?->billedBytes());
    }

    public function testACarriedRowKeepsTheMeasuredTimeOfTheFigureItCarries(): void
    {
        $last = $this->read('2026-03-08 04:00', 296 * self::GB);
        $carried = Reading::carried($last, '2026-03-12', $this->at('2026-03-12 00:05'));

        self::assertSame('2026-03-12', $carried->day());
        self::assertSame(Reading::SOURCE_CARRIED, $carried->source());
        self::assertSame(296 * self::GB, $carried->billedBytes());
        self::assertEquals($last->measuredAt(), $carried->measuredAt());

        $this->expectException(\InvalidArgumentException::class);
        Reading::carried($last, '2026-03-08', $this->at('2026-03-08 05:00'));
    }

    public function testThePeakCarriesTheFigureInForceAtTheWindowStart(): void
    {
        $series = ReadingSeries::of([
            $this->read('2027-01-20 04:00', 305 * self::GB),
            $this->read('2027-02-08 04:00', 296 * self::GB),
        ]);

        // Slot 03/02-02/03: 305 GB carried in from 20 January, 296 GB from 8 February.
        self::assertSame(4, $series->peakBlocks('2027-02-03', '2027-03-02', self::BLOCK, 1));
        // A window that starts after the fall sees only the lower figure.
        self::assertSame(3, $series->peakBlocks('2027-02-09', '2027-03-02', self::BLOCK, 1));
    }

    public function testNothingIsBilledBeforeTheFirstReading(): void
    {
        $series = ReadingSeries::of([$this->read('2026-11-21 04:00', 141 * self::GB)]);

        self::assertNull($series->valueOn('2026-11-20'));
        self::assertSame(0, $series->blocksOn('2026-11-20', self::BLOCK, 1));
        self::assertSame(0, $series->peakBlocks('2026-11-01', '2026-11-20', self::BLOCK, 1));
        self::assertSame(2, $series->peakBlocks('2026-11-01', '2026-11-30', self::BLOCK, 1));
        self::assertSame(0, ReadingSeries::of([])->peakBlocks('2026-11-01', '2026-11-30', self::BLOCK, 1));
    }

    public function testAnAssumedReadingComesFromTheBindingsDestination(): void
    {
        $at = $this->at('2026-11-03 10:00');

        $provider = Reading::assumed(Blocks::OWNER_PROVIDER, $at, $this->zone);
        self::assertSame(1, $provider->billedBytes());
        self::assertSame(Blocks::OWNER_PROVIDER, $provider->owner());
        self::assertSame(Reading::SOURCE_ASSUMED, $provider->source());
        self::assertSame('2026-11-03', $provider->day());
        self::assertSame(1, $provider->billableBlocks(self::BLOCK, 1));

        // Unknown: as the provider's storage, so the floor applies.
        $unknown = Reading::assumed(null, $at, $this->zone);
        self::assertSame(1, $unknown->billedBytes());
        self::assertSame(Blocks::OWNER_PROVIDER, $unknown->owner());

        $client = Reading::assumed(Blocks::OWNER_CLIENT, $at, $this->zone);
        self::assertSame(0, $client->billedBytes());
        self::assertSame(Blocks::OWNER_CLIENT, $client->owner());
        self::assertSame(0, $client->billableBlocks(self::BLOCK, 1));
    }

    public function testAStoredAssumedRowMustHaveTheShapeOfAnAssumption(): void
    {
        $at = $this->at('2026-11-03 10:00');
        $row = Reading::stored('2026-11-03', 1, Blocks::OWNER_PROVIDER, $at, $at, Reading::SOURCE_ASSUMED, $this->zone);
        self::assertSame(Reading::SOURCE_ASSUMED, $row->source());

        $this->expectException(\InvalidArgumentException::class);
        Reading::stored('2026-11-03', 500 * self::GB, Blocks::OWNER_PROVIDER, $at, $at, Reading::SOURCE_ASSUMED, $this->zone);
    }

    public function testAStoredRowIsKeptOnItsOwnDay(): void
    {
        $measured = $this->at('2026-03-08 04:00');
        $row = Reading::stored('2026-03-12', 296 * self::GB, Blocks::OWNER_PROVIDER, $measured, $this->at('2026-03-12 00:05'), Reading::SOURCE_CARRIED, $this->zone);

        self::assertSame('2026-03-12', ReadingSeries::of([$row])->onDay('2026-03-12')?->day());
    }

    /**
     * @return iterable<string, array{\Closure(\DateTimeImmutable, \DateTimeZone): Reading}>
     */
    public static function invalidReadings(): iterable
    {
        yield 'negative bytes' => [static fn (\DateTimeImmutable $at, \DateTimeZone $z): Reading
            => Reading::measured(-1, Blocks::OWNER_PROVIDER, $at, $at, $z)];
        yield 'unknown owner' => [static fn (\DateTimeImmutable $at, \DateTimeZone $z): Reading
            => Reading::measured(1, 'nobody', $at, $at, $z)];
        yield 'unknown source' =>[static fn (\DateTimeImmutable $at, \DateTimeZone $z): Reading
            => Reading::stored('2026-11-03', 0, Blocks::OWNER_CLIENT, $at, $at, 'guessed', $z)];
        yield 'not a calendar day' => [static fn (\DateTimeImmutable $at, \DateTimeZone $z): Reading
            => Reading::stored('2026-02-30', 0, Blocks::OWNER_CLIENT, $at, $at, Reading::SOURCE_READ, $z)];
        yield 'a read row off its measured day' => [static fn (\DateTimeImmutable $at, \DateTimeZone $z): Reading
            => Reading::stored('2026-11-05', 0, Blocks::OWNER_CLIENT, $at, $at, Reading::SOURCE_READ, $z)];
    }

    /**
     * @param \Closure(\DateTimeImmutable, \DateTimeZone): Reading $make
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('invalidReadings')]
    public function testInvalidReadingsAreRefused(\Closure $make): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $make(new \DateTimeImmutable('2026-11-03T10:00:00Z'), $this->zone);
    }

    public function testReadingsAfterADayAreDropped(): void
    {
        $series = ReadingSeries::of([
            $this->read('2027-07-20 04:00', 312 * self::GB),
            $this->read('2027-07-28 04:00', 512 * self::GB),
        ])->through('2027-07-26');

        self::assertSame(['2027-07-20'], array_map(static fn (Reading $r): string => $r->day(), $series->all()));
        self::assertSame(4, $series->peakBlocks('2027-07-03', '2027-08-02', self::BLOCK, 1));
    }

    public function testTheFirstMeasuredFigureSkipsAssumedAndCarriedRowsAndLaterDays(): void
    {
        $empty = ReadingSeries::of([]);
        self::assertNull($empty->firstDay());
        self::assertNull($empty->firstMeasured('2027-12-31'));

        $assumed = Reading::assumed(Blocks::OWNER_PROVIDER, $this->at('2027-10-05 10:00'), $this->zone);
        $measured = $this->read('2027-10-06 03:40', 150 * self::GB);
        $series = ReadingSeries::of([
            $measured,
            Reading::carried($measured, '2027-10-07', $this->at('2027-10-07 00:05')),
            $assumed,
            $this->read('2027-10-09 03:40', 400 * self::GB),
        ]);

        self::assertSame('2027-10-05', $series->firstDay());
        self::assertNull($series->firstMeasured('2027-10-05'));
        self::assertSame($measured, $series->firstMeasured('2027-10-06'));
        self::assertSame($measured, $series->firstMeasured('2027-12-31'));
    }
}
