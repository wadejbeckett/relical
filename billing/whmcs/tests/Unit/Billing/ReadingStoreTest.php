<?php

declare(strict_types=1);

namespace Relical\Whmcs\Tests\Unit\Billing;

use Illuminate\Database\Connection;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Relical\Whmcs\Tests\Support\SqliteCapsule;
use WHMCS\Module\Server\Relical\Billing\Blocks;
use WHMCS\Module\Server\Relical\Billing\Reading;
use WHMCS\Module\Server\Relical\Billing\ReadingStore;
use WHMCS\Module\Server\Relical\Whmcs\Schema;

/**
 * mod_relical_readings (plan 4.1, D3.1): one row per addon and local day,
 * the day's highest figure kept, carried rows repeating the figure in force,
 * and a figure never written over a day before the one it was measured on.
 */
#[CoversClass(ReadingStore::class)]
final class ReadingStoreTest extends TestCase
{
    private const GB = 1_000_000_000;

    private Connection $db;

    private \DateTimeZone $zone;

    private ReadingStore $store;

    protected function setUp(): void
    {
        $this->db = SqliteCapsule::connection(false);
        Schema::install($this->db);
        $this->zone = new \DateTimeZone('Europe/Berlin');
        $this->store = new ReadingStore($this->db, $this->zone);
    }

    private function at(string $local): \DateTimeImmutable
    {
        return new \DateTimeImmutable($local, $this->zone);
    }

    private function measured(string $local, int $bytes, string $owner = Blocks::OWNER_PROVIDER, ?string $readLocal = null): Reading
    {
        return Reading::measured($bytes, $owner, $this->at($local), $this->at($readLocal ?? $local), $this->zone);
    }

    /** @return array<string, array{int, string}> day => [bytes, source] */
    private function rows(int $addonId): array
    {
        $out = [];
        foreach ($this->store->series($addonId)->all() as $reading) {
            $out[$reading->day()] = [$reading->billedBytes(), $reading->source()];
        }

        return $out;
    }

    public function testAReadingRoundTripsWithItsTimesInTheInstallationsZone(): void
    {
        self::assertTrue($this->store->keep(7, $this->measured('2026-11-06 04:41:12', 141_733_920_768, readLocal: '2026-11-06 09:00:05')));

        $row = (array) $this->db->table('mod_relical_readings')->first();
        self::assertSame('2026-11-06', $row['day']);
        self::assertSame('2026-11-06 04:41:12', $row['measured_at']);
        self::assertSame('2026-11-06 09:00:05', $row['read_at']);
        self::assertSame('provider', $row['destination_owner']);
        self::assertSame('read', $row['source']);

        $back = $this->store->onDay(7, '2026-11-06');
        self::assertNotNull($back);
        self::assertSame(141_733_920_768, $back->billedBytes());
        self::assertEquals($this->at('2026-11-06 04:41:12'), $back->measuredAt());
        self::assertNull($this->store->onDay(8, '2026-11-06'), 'readings are per addon');
    }

    public function testTwoReadingsOfOneDayKeepTheHigher(): void
    {
        $this->store->keep(7, $this->measured('2026-11-06 03:00', 305 * self::GB));
        self::assertFalse($this->store->keep(7, $this->measured('2026-11-06 15:00', 296 * self::GB)));
        self::assertSame(['2026-11-06' => [305 * self::GB, 'read']], $this->rows(7));

        self::assertTrue($this->store->keep(7, $this->measured('2026-11-06 18:00', 312 * self::GB)));
        self::assertSame(['2026-11-06' => [312 * self::GB, 'read']], $this->rows(7));
        self::assertSame(1, $this->db->table('mod_relical_readings')->count());
    }

    public function testAMeasuredFigureReplacesTheAssumptionOfItsDay(): void
    {
        $this->store->keep(7, Reading::assumed(Blocks::OWNER_PROVIDER, $this->at('2026-11-03 10:00'), $this->zone));
        $this->store->keep(7, $this->measured('2026-11-03 23:00', 0));

        self::assertSame(['2026-11-03' => [0, 'read']], $this->rows(7));
    }

    public function testCarryWritesTheFigureInForceOnlyOnADayWithoutARow(): void
    {
        self::assertNull($this->store->carryTo(7, '2026-11-06', $this->at('2026-11-06 09:00')), 'nothing before the first reading');
        self::assertSame(0, $this->db->table('mod_relical_readings')->count());

        $this->store->keep(7, $this->measured('2026-11-04 04:00', 296 * self::GB));
        $carried = $this->store->carryTo(7, '2026-11-06', $this->at('2026-11-06 09:00'));
        self::assertNotNull($carried);
        self::assertEquals($this->at('2026-11-04 04:00'), $carried->measuredAt(), 'a carried row keeps the measured time');
        self::assertNull($this->store->carryTo(7, '2026-11-06', $this->at('2026-11-06 15:00')), 'the day has its row');
        self::assertNull($this->store->carryTo(7, '2026-11-04', $this->at('2026-11-06 15:00')), 'the day has its own reading');

        self::assertSame([
            '2026-11-04' => [296 * self::GB, 'read'],
            '2026-11-06' => [296 * self::GB, 'carried'],
        ], $this->rows(7));
    }

    public function testAReadingIsNeverWrittenOverDaysBeforeItWasMeasured(): void
    {
        $this->store->keep(7, $this->measured('2027-03-09 04:40', 296 * self::GB));
        foreach (['2027-03-10', '2027-03-11', '2027-03-12'] as $day) {
            $this->store->carryTo(7, $day, $this->at($day . ' 09:00'));
        }
        $this->store->keep(7, $this->measured('2027-03-13 04:40', 312 * self::GB));

        self::assertSame([
            '2027-03-09' => [296 * self::GB, 'read'],
            '2027-03-10' => [296 * self::GB, 'carried'],
            '2027-03-11' => [296 * self::GB, 'carried'],
            '2027-03-12' => [296 * self::GB, 'carried'],
            '2027-03-13' => [312 * self::GB, 'read'],
        ], $this->rows(7));
    }

    public function testAFigureLearnedLateCarriesOverTheLaterCarriedDaysOnly(): void
    {
        // Read failed on the 10th and 11th; on the 12th the module learns a
        // figure measured on the 10th. The 9th keeps its own figure, the
        // 10th takes the new one, and the carried 11th now repeats it.
        $this->store->keep(7, $this->measured('2027-03-09 04:40', 296 * self::GB));
        $this->store->carryTo(7, '2027-03-10', $this->at('2027-03-10 09:00'));
        $this->store->carryTo(7, '2027-03-11', $this->at('2027-03-11 09:00'));
        $this->store->keep(7, $this->measured('2027-03-13 04:40', 330 * self::GB));
        $this->store->keep(7, $this->measured('2027-03-10 04:40', 312 * self::GB, readLocal: '2027-03-12 09:00'));

        self::assertSame([
            '2027-03-09' => [296 * self::GB, 'read'],
            '2027-03-10' => [312 * self::GB, 'read'],
            '2027-03-11' => [312 * self::GB, 'carried'],
            '2027-03-13' => [330 * self::GB, 'read'],
        ], $this->rows(7));
        $carried = $this->store->onDay(7, '2027-03-11');
        self::assertNotNull($carried);
        self::assertEquals($this->at('2027-03-10 04:40'), $carried->measuredAt());
    }

    public function testAFigureMeasuredBeforeTheAssumptionReplacesItAndTheDaysItCarries(): void
    {
        // The addon was created on the 6th, but the archive was last measured
        // on the 5th (frozen, or switched on before the addon was sold).
        $this->store->keep(7, Reading::assumed(Blocks::OWNER_PROVIDER, $this->at('2026-11-06 08:00'), $this->zone));
        $this->store->carryTo(7, '2026-11-07', $this->at('2026-11-07 09:00'));
        $this->store->keep(7, $this->measured('2026-11-05 11:00', 500 * self::GB, readLocal: '2026-11-07 09:00'));
        $this->store->carryTo(7, '2026-11-08', $this->at('2026-11-08 09:00'));

        self::assertSame([
            '2026-11-05' => [500 * self::GB, 'read'],
            '2026-11-06' => [500 * self::GB, 'carried'],
            '2026-11-07' => [500 * self::GB, 'carried'],
            '2026-11-08' => [500 * self::GB, 'carried'],
        ], $this->rows(7));
        $superseded = $this->store->onDay(7, '2026-11-06');
        self::assertNotNull($superseded);
        self::assertEquals($this->at('2026-11-05 11:00'), $superseded->measuredAt(), 'with the time it was measured');
        self::assertEquals($this->at('2026-11-06 08:00'), $superseded->readAt());
        self::assertSame(5, $this->store->series(7)->blocksOn('2026-11-08', Blocks::bytesForGb(100), 1));
    }

    public function testAnAssumptionAfterAFigureOnTheSameStorageIsRefused(): void
    {
        // Read on the 12th; the addon is created again on the 14th and its
        // readings survive. A carried row between them changes nothing.
        $this->store->keep(7, $this->measured('2026-11-12 04:00', 500 * self::GB));
        $this->store->carryTo(7, '2026-11-13', $this->at('2026-11-13 09:00'));

        self::assertFalse($this->store->keep(7, Reading::assumed(Blocks::OWNER_PROVIDER, $this->at('2026-11-14 08:00'), $this->zone)));
        // The same figure delivered again changes nothing either.
        self::assertFalse($this->store->keep(7, $this->measured('2026-11-12 04:00', 500 * self::GB, readLocal: '2026-11-15 09:00')));
        $this->store->carryTo(7, '2026-11-15', $this->at('2026-11-15 09:00'));

        self::assertSame([
            '2026-11-12' => [500 * self::GB, 'read'],
            '2026-11-13' => [500 * self::GB, 'carried'],
            '2026-11-15' => [500 * self::GB, 'carried'],
        ], $this->rows(7));
        self::assertSame(5, $this->store->series(7)->blocksOn('2026-11-14', Blocks::bytesForGb(100), 1));
    }

    public function testAnAssumptionAfterAFigureOnAnotherStorageIsKept(): void
    {
        // The last figure is on the client's own destination; archive-enable
        // then names the provider's storage: a newer fact.
        $this->store->keep(7, $this->measured('2026-11-12 04:00', 0, Blocks::OWNER_CLIENT));

        self::assertTrue($this->store->keep(7, Reading::assumed(Blocks::OWNER_PROVIDER, $this->at('2026-11-14 08:00'), $this->zone)));
        self::assertSame([
            '2026-11-12' => [0, 'read'],
            '2026-11-14' => [1, 'assumed'],
        ], $this->rows(7));
    }

    public function testAnAssumptionOfAnotherOwnerIsKeptOverAnEarlierFigure(): void
    {
        // archive-enable said the client's own destination on the 6th: a
        // newer fact than a figure on the provider's storage of the 5th.
        $this->store->keep(7, Reading::assumed(Blocks::OWNER_CLIENT, $this->at('2026-11-06 08:00'), $this->zone));
        $this->store->keep(7, $this->measured('2026-11-05 11:00', 500 * self::GB, readLocal: '2026-11-06 09:00'));

        self::assertSame([
            '2026-11-05' => [500 * self::GB, 'read'],
            '2026-11-06' => [0, 'assumed'],
        ], $this->rows(7));
    }

    public function testTheClientsOwnDestinationIsKeptAsZero(): void
    {
        $this->store->keep(7, $this->measured('2026-11-06 04:00', 0, Blocks::OWNER_CLIENT));

        $reading = $this->store->onDay(7, '2026-11-06');
        self::assertNotNull($reading);
        self::assertSame(Blocks::OWNER_CLIENT, $reading->owner());
        self::assertSame(0, $reading->billableBlocks(Blocks::bytesForGb(100), 1));
    }
}
