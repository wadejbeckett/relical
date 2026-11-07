<?php

declare(strict_types=1);

namespace Relical\Whmcs\Tests\Unit\Client;

use Illuminate\Database\Connection;
use Illuminate\Database\Events\QueryExecuted;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Relical\Whmcs\Tests\Support\AfterQuery;
use Relical\Whmcs\Tests\Support\SqliteCapsule;
use WHMCS\Module\Server\Relical\Api\Result\Subscription;
use WHMCS\Module\Server\Relical\Client\CacheRow;
use WHMCS\Module\Server\Relical\Client\SubscriptionCache;
use WHMCS\Module\Server\Relical\Whmcs\Schema;

/**
 * The client page's five-minute subscription-get answers (plan D6): two
 * requests that miss the cache at the same moment both keep their answer,
 * neither failing on the table's key.
 */
#[CoversClass(SubscriptionCache::class)]
#[CoversClass(CacheRow::class)]
final class SubscriptionCacheTest extends TestCase
{
    private const FIXTURE = __DIR__ . '/../../../../../panels/plesk/tests/fixtures/contract/api/subscription-get.json';

    private Connection $db;

    private \DateTimeImmutable $now;

    protected function setUp(): void
    {
        $this->db = SqliteCapsule::connection();
        Schema::install($this->db);
        $this->now = new \DateTimeImmutable('2026-11-06 13:00:00', new \DateTimeZone('Europe/Berlin'));
    }

    private function cache(): SubscriptionCache
    {
        return new SubscriptionCache($this->db, fn (): \DateTimeImmutable => $this->now);
    }

    private function subscription(string $status = 'active'): Subscription
    {
        $fixture = json_decode((string) file_get_contents(self::FIXTURE), true, 512, JSON_THROW_ON_ERROR);
        $answer = $fixture['response'];
        $answer['subscription']['panel_status'] = $status;

        return Subscription::fromAnswer($answer);
    }

    public function testTwoMissesAtTheSameMomentBothKeepTheirAnswer(): void
    {
        // Another request of the client keeps its answer between this
        // request's first and second statement on the table.
        $after = AfterQuery::on(
            $this->db,
            static fn (QueryExecuted $query): bool => str_contains($query->sql, 'mod_relical_cache')
                && !str_starts_with(strtolower(ltrim($query->sql)), 'select'),
            function (): void {
                $this->cache()->put(7, 101, $this->subscription('suspended'), $this->now);
            },
        );

        $this->cache()->put(7, 101, $this->subscription(), $this->now);

        self::assertTrue($after->fired());
        $rows = $this->db->table('mod_relical_cache')->where('cache_key', SubscriptionCache::key(101))->get();
        self::assertCount(1, $rows);
        $kept = $this->cache()->get(7, 101, static fn (): Subscription => throw new \LogicException('kept answer expected'));
        self::assertSame('active', $kept->panelStatus, 'the later write is kept');
    }

    public function testAKeptAnswerIsReusedAndAnotherServersIsDropped(): void
    {
        $this->cache()->put(6, 101, $this->subscription('suspended'), $this->now);
        $this->cache()->put(7, 101, $this->subscription(), $this->now);

        self::assertSame(1, $this->db->table('mod_relical_cache')->where('cache_key', SubscriptionCache::key(101))->count());
        $calls = 0;
        $fetch = function () use (&$calls): Subscription {
            $calls++;

            return $this->subscription();
        };
        self::assertSame('active', $this->cache()->get(7, 101, $fetch)->panelStatus);
        self::assertSame(0, $calls);
        $this->now = $this->now->modify('+' . SubscriptionCache::MINUTES . ' minutes');
        $this->cache()->get(7, 101, $fetch);
        self::assertSame(1, $calls, 'asked again once the answer is MINUTES old');
    }
}
