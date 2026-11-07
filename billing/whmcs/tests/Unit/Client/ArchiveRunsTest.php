<?php

declare(strict_types=1);

namespace Relical\Whmcs\Tests\Unit\Client;

use Illuminate\Database\Connection;
use Illuminate\Database\Events\QueryExecuted;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Relical\Whmcs\Tests\Support\AfterQuery;
use Relical\Whmcs\Tests\Support\SqliteCapsule;
use WHMCS\Module\Server\Relical\Client\ArchiveRuns;
use WHMCS\Module\Server\Relical\Client\CacheRow;
use WHMCS\Module\Server\Relical\Whmcs\Schema;

/**
 * The addon's last successful archive run for the client panel (plan D6):
 * kept once per addon, and two writers at the same moment neither fail.
 */
#[CoversClass(ArchiveRuns::class)]
#[CoversClass(CacheRow::class)]
final class ArchiveRunsTest extends TestCase
{
    private Connection $db;

    private \DateTimeImmutable $now;

    protected function setUp(): void
    {
        $this->db = SqliteCapsule::connection();
        Schema::install($this->db);
        $this->now = new \DateTimeImmutable('2026-11-06 13:00:00', new \DateTimeZone('UTC'));
    }

    public function testTwoWritersAtTheSameMomentBothSucceed(): void
    {
        $runs = new ArchiveRuns($this->db);
        $after = AfterQuery::on(
            $this->db,
            static fn (QueryExecuted $query): bool => str_contains($query->sql, 'mod_relical_cache')
                && !str_starts_with(strtolower(ltrim($query->sql)), 'select'),
            function () use ($runs): void {
                $runs->keep(201, 7, '2026-11-05T01:00:00+00:00', $this->now);
            },
        );

        $runs->keep(201, 7, '2026-11-06T01:00:00+00:00', $this->now);

        self::assertTrue($after->fired());
        self::assertSame(1, $this->db->table('mod_relical_cache')->where('cache_key', ArchiveRuns::key(201))->count());
        self::assertEquals(new \DateTimeImmutable('2026-11-06T01:00:00+00:00'), $runs->last(201, $this->now));
    }

    public function testAnAddonMovedToAnotherServerKeepsOneRow(): void
    {
        $runs = new ArchiveRuns($this->db);
        $runs->keep(201, 6, '2026-11-05T01:00:00+00:00', $this->now);
        $runs->keep(201, 7, '2026-11-06T01:00:00+00:00', $this->now);

        self::assertSame([7], $this->db->table('mod_relical_cache')->where('cache_key', ArchiveRuns::key(201))->pluck('server_id')->map(static fn ($id): int => (int) $id)->all());
        self::assertEquals(new \DateTimeImmutable('2026-11-06T01:00:00+00:00'), $runs->last(201, $this->now));
        self::assertNull($runs->last(201, $this->now->modify('+' . ArchiveRuns::KEEP_DAYS . ' days')));
    }
}
