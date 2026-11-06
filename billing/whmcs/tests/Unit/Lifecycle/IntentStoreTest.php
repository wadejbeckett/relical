<?php

declare(strict_types=1);

namespace Relical\Whmcs\Tests\Unit\Lifecycle;

use Illuminate\Database\Connection;
use Illuminate\Database\QueryException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Relical\Whmcs\Tests\Support\SqliteCapsule;
use WHMCS\Module\Server\Relical\Lifecycle\IntentRow;
use WHMCS\Module\Server\Relical\Lifecycle\IntentStore;
use WHMCS\Module\Server\Relical\Whmcs\Schema;

final class IntentStoreTest extends TestCase
{
    private Connection $db;
    private IntentStore $store;
    private \DateTimeImmutable $now;

    protected function setUp(): void
    {
        $this->db = SqliteCapsule::connection();
        Schema::install($this->db);
        $this->now = new \DateTimeImmutable('2026-11-03 10:00:00');
        $this->store = new IntentStore($this->db, fn (): \DateTimeImmutable => $this->now);
    }

    private function at(string $moment): void
    {
        $this->now = new \DateTimeImmutable($moment);
    }

    /**
     * @return array<string, array{string|null, string|null}>
     */
    public static function statuses(): array
    {
        return [
            'Active' => ['Active', IntentStore::ON],
            'Suspended' => ['Suspended', IntentStore::FROZEN],
            'Terminated' => ['Terminated', IntentStore::ENDED],
            'Cancelled' => ['Cancelled', IntentStore::ENDED],
            'Fraud' => ['Fraud', IntentStore::ENDED],
            'Completed' => ['Completed', IntentStore::ENDED],
            'deleted' => [null, IntentStore::ENDED],
            'Pending' => ['Pending', null],
        ];
    }

    #[DataProvider('statuses')]
    public function testEachWhmcsStatusMapsToItsDesiredState(?string $status, ?string $desired): void
    {
        self::assertSame($desired, IntentStore::desiredFor($status));
    }

    public function testAnUnknownStatusIsRefusedRatherThanGuessed(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        IntentStore::desiredFor('active');
    }

    #[DataProvider('statuses')]
    public function testAStatusRecordsItsIntentDueAtOnce(?string $status, ?string $desired): void
    {
        $row = $this->store->follow(7, $status);
        if ($desired === null) {
            self::assertNull($row, 'a Pending addon has no state for Plesk to follow');
            self::assertSame(0, $this->db->table('mod_relical_intents')->count());
            return;
        }
        self::assertInstanceOf(IntentRow::class, $row);
        self::assertSame([7, $desired, IntentStore::REASON_STATUS, 0, null, null, null], [
            $row->addonId, $row->desired, $row->reason, $row->attempts, $row->lastError, $row->confirmedAt, $row->requestId,
        ]);
        self::assertEquals($this->now, $row->createdAt);
        self::assertEquals($this->now, $row->nextAt);
        self::assertTrue($row->isOpen());
        self::assertEquals($row, $this->store->get(7));
        self::assertSame([7], array_map(static fn (IntentRow $r): int => $r->addonId, $this->store->due()));
    }

    public function testFraudAndCompletedSetByHandMapToEnded(): void
    {
        $this->store->follow(7, 'Active');
        self::assertSame(IntentStore::ENDED, $this->store->follow(7, 'Fraud')?->desired);
        $this->store->follow(8, 'Suspended');
        self::assertSame(IntentStore::ENDED, $this->store->follow(8, 'Completed')?->desired);
    }

    public function testAStatusChangeReplacesTheIntent(): void
    {
        $this->store->follow(7, 'Suspended');
        $this->store->failed(7, IntentStore::FROZEN, 'Plesk could not be reached', 'whmcs-7-archive-freeze-20261103100000');
        $this->store->failed(7, IntentStore::FROZEN, 'Plesk could not be reached');

        $this->at('2026-11-03 10:30:00');
        $row = $this->store->follow(7, 'Active');

        self::assertNotNull($row);
        self::assertSame([IntentStore::ON, IntentStore::REASON_STATUS, 0, null, null], [
            $row->desired, $row->reason, $row->attempts, $row->lastError, $row->requestId,
        ]);
        self::assertEquals($this->now, $row->createdAt);
        self::assertEquals($this->now, $row->nextAt, 'a new state is sent at the next run, not after the old back-off');
        self::assertSame(1, $this->db->table('mod_relical_intents')->count());
    }

    public function testAStatusChangeReplacesAConfirmedIntent(): void
    {
        $this->store->follow(7, 'Active');
        $this->store->confirm(7, IntentStore::ON);

        $this->at('2026-11-03 11:00:00');
        $row = $this->store->follow(7, 'Terminated');

        self::assertNotNull($row);
        self::assertSame(IntentStore::ENDED, $row->desired);
        self::assertTrue($row->isOpen());
        self::assertEquals($this->now, $row->createdAt);
    }

    public function testTheSameStatusAgainKeepsTheOpenIntentItsAgeAndItsReason(): void
    {
        // The overdue fallback suspends and records why; the AddonSuspended
        // hook that WHMCS fires for that suspension says the same state and
        // must not lose the reason the fallback's unsuspension looks for.
        $this->store->record(7, IntentStore::FROZEN, IntentStore::REASON_OVERDUE);
        $this->store->failed(7, IntentStore::FROZEN, 'busy');
        $before = $this->store->get(7);

        $this->at('2026-11-03 10:02:00');
        $row = $this->store->follow(7, 'Suspended');

        self::assertNotNull($row);
        self::assertEquals($before, $row);
        self::assertSame(IntentStore::REASON_OVERDUE, $row->reason);
        self::assertSame(1, $row->attempts, 'a repeat does not restart the back-off');
        self::assertEquals(new \DateTimeImmutable('2026-11-03 10:00:00'), $row->createdAt, 'a repeat does not make an old intent look new');
    }

    public function testTheSameStatusAfterConfirmationChangesNothing(): void
    {
        $this->store->follow(7, 'Suspended');
        $this->store->confirm(7, IntentStore::FROZEN);
        $confirmed = $this->store->get(7);

        $this->at('2026-11-04 03:00:00');
        $row = $this->store->follow(7, 'Suspended');

        self::assertEquals($confirmed, $row, 'the daily sweep does not send every confirmed state again');
        self::assertSame([], $this->store->due());
    }

    public function testARequestForAConfirmedStateOpensItAgain(): void
    {
        // SuspendAccount called again by the administrator: the state is
        // requested once more and, should the call fail, is retried.
        $this->store->follow(7, 'Suspended');
        $this->store->confirm(7, IntentStore::FROZEN, 'whmcs-7-archive-freeze-20261103100000');

        $this->at('2026-11-05 09:00:00');
        $row = $this->store->record(7, IntentStore::FROZEN, IntentStore::REASON_STATUS);

        self::assertTrue($row->isOpen());
        self::assertSame([0, null, null], [$row->attempts, $row->lastError, $row->requestId]);
        self::assertEquals($this->now, $row->createdAt);
        self::assertEquals($this->now, $row->nextAt);
    }

    public function testARequestForTheOpenStateKeepsItsSchedule(): void
    {
        $this->store->record(7, IntentStore::ENDED, IntentStore::REASON_STATUS);
        $this->store->failed(7, IntentStore::ENDED, 'Plesk could not be reached');
        $before = $this->store->get(7);

        $this->at('2026-11-03 10:01:00');
        self::assertEquals($before, $this->store->record(7, IntentStore::ENDED, IntentStore::REASON_STATUS));
    }

    public function testConfirmationClearsTheIntent(): void
    {
        $this->store->follow(7, 'Suspended');
        $this->store->failed(7, IntentStore::FROZEN, 'busy');
        $this->at('2026-11-03 10:05:00');

        self::assertTrue($this->store->confirm(7, IntentStore::FROZEN, 'whmcs-7-archive-freeze-20261103100500'));

        $row = $this->store->get(7);
        self::assertNotNull($row);
        self::assertFalse($row->isOpen());
        self::assertEquals($this->now, $row->confirmedAt);
        self::assertNull($row->nextAt);
        self::assertNull($row->lastError);
        self::assertSame('whmcs-7-archive-freeze-20261103100500', $row->requestId);
        self::assertSame([], $this->store->due(new \DateTimeImmutable('2026-12-01 00:00:00')));
        self::assertSame([], $this->store->unconfirmed());
        self::assertFalse($this->store->confirm(7, IntentStore::FROZEN), 'a confirmed intent is not confirmed twice');
    }

    public function testAnAnswerToAReplacedIntentConfirmsNothing(): void
    {
        // The converger sent the freeze; while it waited, the invoice was
        // paid and the addon unsuspended. The freeze's answer must not mark
        // the new "on" as applied.
        $this->store->follow(7, 'Suspended');
        $this->store->follow(7, 'Active');

        self::assertFalse($this->store->confirm(7, IntentStore::FROZEN));
        self::assertFalse($this->store->failed(7, IntentStore::FROZEN, 'busy'));

        $row = $this->store->get(7);
        self::assertSame([IntentStore::ON, 0, null], [$row?->desired, $row?->attempts, $row?->lastError]);
        self::assertTrue($row?->isOpen());
    }

    public function testNothingIsConfirmedForAnAddonWithoutAnIntent(): void
    {
        self::assertFalse($this->store->confirm(9, IntentStore::ON));
        self::assertFalse($this->store->failed(9, IntentStore::ON, 'busy'));
        self::assertSame(0, $this->db->table('mod_relical_intents')->count());
    }

    public function testBackOffIsFiveFifteenSixtyMinutesThenHourly(): void
    {
        $this->store->follow(7, 'Terminated');
        $expected = [5, 15, 60, 60, 60, 60];
        $moment = new \DateTimeImmutable('2026-11-03 10:00:00');
        foreach ($expected as $i => $minutes) {
            $this->now = $moment;
            self::assertTrue($this->store->failed(7, IntentStore::ENDED, 'attempt ' . ($i + 1) . ' failed'));
            $row = $this->store->get(7);
            self::assertNotNull($row);
            self::assertSame($i + 1, $row->attempts);
            self::assertSame('attempt ' . ($i + 1) . ' failed', $row->lastError);
            self::assertEquals($moment->modify("+$minutes minutes"), $row->nextAt, 'after failure ' . ($i + 1));
            self::assertSame([], $this->store->due($moment->modify('+' . ($minutes * 60 - 1) . ' seconds')), 'not due before its time');
            self::assertCount(1, $this->store->due($moment->modify("+$minutes minutes")));
            $moment = $moment->modify("+$minutes minutes");
        }
        self::assertEquals(new \DateTimeImmutable('2026-11-03 10:00:00'), $this->store->get(7)?->createdAt);
    }

    #[DataProvider('failures')]
    public function testBackOffMinutesByFailures(int $failures, int $minutes): void
    {
        self::assertSame($minutes, IntentStore::backoffMinutes($failures));
    }

    /**
     * @return list<array{int, int}>
     */
    public static function failures(): array
    {
        return [[1, 5], [2, 15], [3, 60], [4, 60], [50, 60]];
    }

    public function testBackOffBeforeAnyFailureIsRefused(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        IntentStore::backoffMinutes(0);
    }

    public function testDueListsOpenIntentsByTheirTime(): void
    {
        $this->store->follow(3, 'Active');
        $this->store->failed(3, IntentStore::ON, 'busy');           // due 10:05
        $this->at('2026-11-03 10:01:00');
        $this->store->follow(1, 'Suspended');                       // due 10:01
        $this->store->follow(2, 'Terminated');                      // due 10:01
        $this->store->confirm(2, IntentStore::ENDED);

        $ids = static fn (array $rows): array => array_map(static fn (IntentRow $r): int => $r->addonId, $rows);
        self::assertSame([1], $ids($this->store->due(new \DateTimeImmutable('2026-11-03 10:04:59'))));
        self::assertSame([1, 3], $ids($this->store->due(new \DateTimeImmutable('2026-11-03 10:05:00'))));
        self::assertSame([1], $ids($this->store->due()), 'the clock decides when no time is given');
        self::assertSame([3, 1], $ids($this->store->unconfirmed()));
        self::assertSame([3], $ids($this->store->unconfirmed(new \DateTimeImmutable('2026-11-03 10:01:00'))), 'open since before the cut-off');
    }

    public function testOneRowPerAddonAtMost(): void
    {
        foreach (['Active', 'Suspended', 'Active', 'Terminated', 'Cancelled', null] as $status) {
            $this->store->follow(7, $status);
        }
        $this->store->record(7, IntentStore::ON, IntentStore::REASON_RECOVERY);
        self::assertSame(1, $this->db->table('mod_relical_intents')->where('addon_id', 7)->count());
        self::assertSame(IntentStore::REASON_RECOVERY, $this->store->get(7)?->reason);
    }

    public function testTwoWritersRacingForOneAddonLeaveOneRowWithTheLaterState(): void
    {
        // Another request (a hook) inserts the addon's first intent between
        // this write's read and its insert: the insert breaks the key, and
        // the write is decided again against the row now there.
        $raced = false;
        $this->db->beforeExecuting(function (string $query) use (&$raced): void {
            if (!$raced && str_starts_with(strtolower($query), 'insert into "mod_relical_intents"')) {
                $raced = true;
                $this->db->getPdo()->exec("INSERT INTO mod_relical_intents (addon_id, desired, reason, attempts, next_at, created_at) VALUES (7, 'frozen', 'status', 2, '2026-11-03 10:20:00', '2026-11-03 09:00:00')");
            }
        });

        $row = $this->store->follow(7, 'Active');

        self::assertTrue($raced);
        self::assertSame(1, $this->db->table('mod_relical_intents')->count());
        self::assertSame([IntentStore::ON, 0], [$row?->desired, $row?->attempts]);
        self::assertEquals($row, $this->store->get(7));
    }

    public function testARacingWriterWithTheSameStateIsKept(): void
    {
        $this->db->beforeExecuting(function (string $query): void {
            if (str_starts_with(strtolower($query), 'insert into "mod_relical_intents"')) {
                $this->db->getPdo()->exec("INSERT INTO mod_relical_intents (addon_id, desired, reason, attempts, next_at, created_at) VALUES (7, 'frozen', 'overdue', 0, '2026-11-03 10:00:00', '2026-11-03 10:00:00')");
            }
        });

        $row = $this->store->follow(7, 'Suspended');

        self::assertSame([IntentStore::FROZEN, IntentStore::REASON_OVERDUE], [$row?->desired, $row?->reason]);
        self::assertSame(1, $this->db->table('mod_relical_intents')->count());
    }

    public function testAnotherDatabaseErrorOnTheInsertIsNotTakenForARace(): void
    {
        $this->db->beforeExecuting(function (string $query, array $bindings): void {
            if (str_starts_with(strtolower($query), 'insert into "mod_relical_intents"')) {
                $e = new \PDOException('SQLSTATE[HY000]: 1205 Lock wait timeout exceeded');
                $e->errorInfo = ['HY000', 1205, 'Lock wait timeout exceeded'];
                throw new QueryException('mysql', $query, $bindings, $e);
            }
        });

        $this->expectException(QueryException::class);
        $this->store->follow(7, 'Active');
    }

    public function testAnErrorIsKeptShortAndWhole(): void
    {
        $this->store->follow(7, 'Active');
        $this->store->failed(7, IntentStore::ON, str_repeat('é', 3000));

        self::assertSame(IntentStore::ERROR_LENGTH, mb_strlen((string) $this->store->get(7)?->lastError));
    }

    /**
     * @return array<string, array{int, string, string}>
     */
    public static function invalidRequests(): array
    {
        return [
            'no addon' => [0, IntentStore::ON, IntentStore::REASON_STATUS],
            'unknown state' => [7, 'off', IntentStore::REASON_STATUS],
            'unknown reason' => [7, IntentStore::ON, 'because'],
        ];
    }

    #[DataProvider('invalidRequests')]
    public function testAnInvalidRequestWritesNothing(int $addonId, string $desired, string $reason): void
    {
        try {
            $this->store->record($addonId, $desired, $reason);
            self::fail('an invalid intent was recorded');
        } catch (\InvalidArgumentException) {
            self::assertSame(0, $this->db->table('mod_relical_intents')->count());
        }
    }

    public function testAStoredRowThatIsNotAnIntentIsRefusedNotGuessed(): void
    {
        $this->db->table('mod_relical_intents')->insert([
            'addon_id' => 7, 'desired' => 'off', 'reason' => 'status', 'attempts' => 0, 'created_at' => '2026-11-03 10:00:00',
        ]);

        $this->expectException(\UnexpectedValueException::class);
        $this->store->get(7);
    }
}
