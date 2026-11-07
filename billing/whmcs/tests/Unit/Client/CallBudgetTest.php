<?php

declare(strict_types=1);

namespace Relical\Whmcs\Tests\Unit\Client;

use Illuminate\Database\Connection;
use Illuminate\Database\Events\QueryExecuted;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Relical\Whmcs\Tests\Support\AfterQuery;
use Relical\Whmcs\Tests\Support\SqliteCapsule;
use WHMCS\Module\Server\Relical\Client\CallBudget;
use WHMCS\Module\Server\Relical\Whmcs\Schema;

/**
 * The client page's calls to Plesk, at most CallBudget::LIMIT a minute per
 * client (plan D6): counted per client, and two first calls at the same
 * moment are both counted, neither failing.
 */
#[CoversClass(CallBudget::class)]
final class CallBudgetTest extends TestCase
{
    private Connection $db;

    private \DateTimeImmutable $now;

    protected function setUp(): void
    {
        $this->db = SqliteCapsule::connection();
        Schema::install($this->db);
        $this->now = new \DateTimeImmutable('2026-11-06 13:00:00', new \DateTimeZone('Europe/Berlin'));
    }

    private function budget(): CallBudget
    {
        return new CallBudget($this->db, fn (): \DateTimeImmutable => $this->now);
    }

    /** @return list<int> the calls kept for the client */
    private function calls(int $clientId): array
    {
        $body = $this->db->table('mod_relical_cache')->where('server_id', 0)->where('cache_key', CallBudget::key($clientId))->value('body');
        $calls = json_decode((string) $body, true);

        return is_array($calls) ? array_values(array_filter($calls, 'is_int')) : [];
    }

    public function testTheEleventhCallInAMinuteIsRefused(): void
    {
        for ($i = 1; $i <= CallBudget::LIMIT; $i++) {
            self::assertTrue($this->budget()->take(301), 'call ' . $i);
            $this->now = $this->now->modify('+5 seconds');
        }
        self::assertFalse($this->budget()->take(301));
        self::assertTrue($this->budget()->take(302), 'another client is not held back');
        $this->now = $this->now->modify('+11 seconds');
        self::assertTrue($this->budget()->take(301), 'a minute after the first call');
        self::assertCount(CallBudget::LIMIT, $this->calls(301));
    }

    public function testTwoFirstCallsAtTheSameMomentAreBothCounted(): void
    {
        // Another request of the client creates the client's row right
        // after this request's first write to it.
        $other = null;
        $after = AfterQuery::on(
            $this->db,
            static fn (QueryExecuted $query): bool => str_contains($query->sql, 'mod_relical_cache')
                && (str_starts_with(strtolower($query->sql), 'insert') || str_starts_with(strtolower($query->sql), 'delete')),
            function () use (&$other): void {
                $other = $this->budget()->take(301);
            },
        );

        self::assertTrue($this->budget()->take(301), 'not an error, and within the limit');
        self::assertTrue($after->fired());
        self::assertTrue($other);
        self::assertSame([$this->now->getTimestamp(), $this->now->getTimestamp()], $this->calls(301), 'both calls counted');
        self::assertSame(1, $this->db->table('mod_relical_cache')->where('cache_key', CallBudget::key(301))->count());
    }

    public function testARowThatExpiredIsCountedAfresh(): void
    {
        self::assertTrue($this->budget()->take(301));
        $this->now = $this->now->modify('+2 minutes');
        self::assertTrue($this->budget()->take(301));
        self::assertSame([$this->now->getTimestamp()], $this->calls(301));
    }
}
