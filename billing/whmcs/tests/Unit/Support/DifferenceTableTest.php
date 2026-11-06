<?php

declare(strict_types=1);

namespace Relical\Whmcs\Tests\Unit\Support;

use Illuminate\Database\Connection;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Relical\Whmcs\Tests\Support\SqliteCapsule;
use WHMCS\Module\Server\Relical\Support\DifferenceTable;
use WHMCS\Module\Server\Relical\Support\HookGuard;
use WHMCS\Module\Server\Relical\Whmcs\Schema;

#[CoversClass(DifferenceTable::class)]
final class DifferenceTableTest extends TestCase
{
    private Connection $db;

    private \DateTimeImmutable $now;

    protected function setUp(): void
    {
        $this->db = SqliteCapsule::connection(false);
        Schema::install($this->db);
        $this->now = new \DateTimeImmutable('2027-03-13 23:30:00', new \DateTimeZone('Europe/Berlin'));
    }

    private function table(): DifferenceTable
    {
        return new DifferenceTable(
            fn (): Connection => $this->db,
            new \DateTimeZone('Europe/Berlin'),
            fn (): \DateTimeImmutable => $this->now,
        );
    }

    /** @return list<array<string, mixed>> */
    private function rows(): array
    {
        return array_map(static fn (object $row): array => (array) $row, $this->db->table('mod_relical_differences')->orderBy('id')->get()->all());
    }

    public function testADifferenceIsWrittenOnTheInstallationsLocalDay(): void
    {
        $this->table()->record(9, 'stale-reading', 'example.test: last measured on 2027-03-09', 7);

        $rows = $this->rows();
        self::assertCount(1, $rows);
        self::assertSame('2027-03-13', $rows[0]['day'], 'the local day, not the UTC one');
        self::assertSame(9, (int) $rows[0]['group']);
        self::assertSame('stale-reading', $rows[0]['kind']);
        self::assertSame(7, (int) $rows[0]['addon_id']);
        self::assertSame('example.test: last measured on 2027-03-09', $rows[0]['detail']);
        self::assertNull($rows[0]['resolved_at']);
    }

    public function testTheSameDifferenceOnTheSameDayIsKeptOnce(): void
    {
        $table = $this->table();
        $table->record(9, 'stale-reading', 'same', 7);
        $table->record(9, 'stale-reading', 'same', 7);
        $table->record(9, 'stale-reading', 'same', null);
        $table->record(9, 'stale-reading', 'same', null);
        $table->record(9, 'stale-reading', 'same', 8);
        $table->record(9, 'stale-reading', 'other', 7);
        $table->record(8, 'stale-reading', 'same', 7);
        self::assertCount(5, $this->rows());

        $this->now = $this->now->modify('+1 day');
        $table->record(9, 'stale-reading', 'same', 7);
        self::assertCount(6, $this->rows(), 'the next day lists it again');

        $this->db->table('mod_relical_differences')->update(['resolved_at' => '2027-03-14 23:40:00']);
        $table->record(9, 'stale-reading', 'same', 7);
        self::assertCount(7, $this->rows(), 'a resolved difference that comes back is listed again');
    }

    public function testTheConnectionIsTakenOnlyWhenADifferenceIsWritten(): void
    {
        $taken = 0;
        $table = new DifferenceTable(function () use (&$taken): Connection {
            $taken++;

            return $this->db;
        });
        self::assertSame(0, $taken);
        HookGuard::forWhmcs();

        $table->record(14, 'hook-error', 'PreCronJob: example');
        self::assertSame(1, $taken);
        self::assertCount(1, $this->rows());
    }
}
