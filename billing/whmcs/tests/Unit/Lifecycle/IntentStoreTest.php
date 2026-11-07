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

    /** The addon's intent as it stands, which the call is sent for. */
    private function open(IntentRow|int|null $intent): IntentRow
    {
        $row = is_int($intent) ? $this->store->get($intent) : $intent;
        self::assertInstanceOf(IntentRow::class, $row);

        return $row;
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
        $this->store->failed($this->open(7), 'Plesk could not be reached', 'whmcs-7-archive-freeze-20261103100000');
        $this->store->failed($this->open(7), 'Plesk could not be reached');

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
        $this->store->confirm($this->open(7));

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
        $this->store->failed($this->open(7), 'busy');
        $before = $this->store->get(7);

        $this->at('2026-11-03 10:02:00');
        $row = $this->store->follow(7, 'Suspended');

        self::assertNotNull($row);
        self::assertEquals($before, $row);
        self::assertSame(IntentStore::REASON_OVERDUE, $row->reason);
        self::assertSame(1, $row->attempts, 'a repeat does not restart the back-off');
        self::assertEquals(new \DateTimeImmutable('2026-11-03 10:00:00'), $row->createdAt, 'a repeat does not make an old intent look new');
    }

    public function testTheFallbacksReasonReplacesTheHooksWhenTheHookWroteFirst(): void
    {
        // The overdue fallback sets the addon Suspended with
        // UpdateClientAddon; if WHMCS fires AddonSuspended during that call,
        // the hook records frozen (status) before the fallback records frozen
        // (overdue). The reason must end "overdue", or the fallback's
        // unsuspension on payment would not find the addon; the open
        // intent's age and back-off stay as they were.
        $this->store->follow(7, 'Suspended');
        $this->store->failed($this->open(7), 'busy', 'whmcs-7-archive-freeze-20261103100000');
        $before = $this->store->get(7);
        self::assertNotNull($before);

        $this->at('2026-11-03 10:02:00');
        $row = $this->store->record(7, IntentStore::FROZEN, IntentStore::REASON_OVERDUE);

        self::assertSame(IntentStore::REASON_OVERDUE, $row->reason);
        self::assertSame([IntentStore::FROZEN, 1, 'busy', 'whmcs-7-archive-freeze-20261103100000'], [
            $row->desired, $row->attempts, $row->lastError, $row->requestId,
        ]);
        self::assertEquals($before->createdAt, $row->createdAt);
        self::assertEquals($before->nextAt, $row->nextAt);
        self::assertTrue($row->isOpen());
        self::assertEquals($row, $this->store->get(7));
    }

    public function testAModuleCallForTheSameOpenStateKeepsTheFallbacksReason(): void
    {
        // The other order: the fallback records first, then the
        // UpdateClientAddon it makes runs SuspendAccount, which requests the
        // same state with reason "status". The reason stays "overdue".
        $this->store->record(7, IntentStore::FROZEN, IntentStore::REASON_OVERDUE);
        $before = $this->store->get(7);

        $this->at('2026-11-03 10:01:00');
        $row = $this->store->record(7, IntentStore::FROZEN, IntentStore::REASON_STATUS);

        self::assertEquals($before, $row);
        self::assertSame(IntentStore::REASON_OVERDUE, $row->reason);
    }

    public function testTheSameStatusAfterConfirmationChangesNothing(): void
    {
        $this->store->follow(7, 'Suspended');
        $this->store->confirm($this->open(7));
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
        $first = $this->open($this->store->follow(7, 'Suspended'));
        $this->store->confirm($first, 'whmcs-7-archive-freeze-20261103100000');

        $this->at('2026-11-05 09:00:00');
        $row = $this->store->record(7, IntentStore::FROZEN, IntentStore::REASON_STATUS);

        self::assertTrue($row->isOpen());
        self::assertSame($first->generation + 1, $row->generation, 'a state opened again is a new intent');
        self::assertSame([0, null, null], [$row->attempts, $row->lastError, $row->requestId]);
        self::assertEquals($this->now, $row->createdAt);
        self::assertEquals($this->now, $row->nextAt);
    }

    public function testARequestForTheOpenStateKeepsItsSchedule(): void
    {
        $this->store->record(7, IntentStore::ENDED, IntentStore::REASON_STATUS);
        $this->store->failed($this->open(7), 'Plesk could not be reached');
        $before = $this->store->get(7);

        $this->at('2026-11-03 10:01:00');
        self::assertEquals($before, $this->store->record(7, IntentStore::ENDED, IntentStore::REASON_STATUS));
    }

    public function testConfirmationClearsTheIntent(): void
    {
        $this->store->follow(7, 'Suspended');
        $this->store->failed($this->open(7), 'busy');
        $this->at('2026-11-03 10:05:00');

        self::assertTrue($this->store->confirm($this->open(7), 'whmcs-7-archive-freeze-20261103100500'));

        $row = $this->store->get(7);
        self::assertNotNull($row);
        self::assertFalse($row->isOpen());
        self::assertEquals($this->now, $row->confirmedAt);
        self::assertNull($row->nextAt);
        self::assertNull($row->lastError);
        self::assertSame('whmcs-7-archive-freeze-20261103100500', $row->requestId);
        self::assertSame([], $this->store->due(new \DateTimeImmutable('2026-12-01 00:00:00')));
        self::assertSame([], $this->store->unconfirmed());
        self::assertFalse($this->store->confirm($this->open(7)), 'a confirmed intent is not confirmed twice');
    }

    public function testAnAnswerToAReplacedIntentConfirmsNothing(): void
    {
        // The converger sent the freeze; while it waited, the invoice was
        // paid and the addon unsuspended. The freeze's answer must not mark
        // the new "on" as applied.
        $sent = $this->open($this->store->follow(7, 'Suspended'));
        $this->store->follow(7, 'Active');

        self::assertFalse($this->store->confirm($sent));
        self::assertFalse($this->store->failed($sent, 'busy'));

        $row = $this->store->get(7);
        self::assertSame([IntentStore::ON, 0, null], [$row?->desired, $row?->attempts, $row?->lastError]);
        self::assertTrue($row?->isOpen());
    }

    public function testAStaleAnswerForAStateRecordedAgainConfirmsNothing(): void
    {
        // The converger sent the overdue freeze (A) and waits. Meanwhile
        // UnsuspendAccount records "on" and Plesk confirms it, then
        // SuspendAccount records "frozen" again and its call is skipped by
        // the open breaker. A's late answer is for the first "frozen", not
        // for the one now open: it must neither close nor delay it.
        $sent = $this->store->record(7, IntentStore::FROZEN, IntentStore::REASON_OVERDUE);
        self::assertTrue($this->store->confirm($this->store->record(7, IntentStore::ON, IntentStore::REASON_STATUS)));
        $open = $this->store->record(7, IntentStore::FROZEN, IntentStore::REASON_STATUS);
        self::assertEquals([$sent->desired, $sent->createdAt], [$open->desired, $open->createdAt], 'the same state, recorded in the same second');
        self::assertNotSame($sent->generation, $open->generation);

        self::assertFalse($this->store->confirm($sent), 'the answer to the replaced freeze');
        self::assertFalse($this->store->failed($sent, 'busy'), 'the answer to the replaced freeze');

        self::assertEquals($open, $this->store->get(7));
        self::assertTrue($open->isOpen());
        self::assertSame([7], array_map(static fn (IntentRow $r): int => $r->addonId, $this->store->due()));

        self::assertTrue($this->store->failed($open, 'busy'), 'the answer to the open freeze still counts');
        self::assertTrue($this->store->confirm($open));
    }

    public function testNothingIsConfirmedForAnAddonWithoutAnIntent(): void
    {
        $never = new IntentRow(9, IntentStore::ON, IntentStore::REASON_STATUS, 1, null, 0, $this->now, null, $this->now, null);
        self::assertFalse($this->store->confirm($never));
        self::assertFalse($this->store->failed($never, 'busy'));
        self::assertSame(0, $this->db->table('mod_relical_intents')->count());
    }

    public function testBackOffIsFiveFifteenSixtyMinutesThenHourly(): void
    {
        $this->store->follow(7, 'Terminated');
        $expected = [5, 15, 60, 60, 60, 60];
        $moment = new \DateTimeImmutable('2026-11-03 10:00:00');
        foreach ($expected as $i => $minutes) {
            $this->now = $moment;
            self::assertTrue($this->store->failed($this->open(7), 'attempt ' . ($i + 1) . ' failed'));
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
        $this->store->failed($this->open(3), 'busy');           // due 10:05
        $this->at('2026-11-03 10:01:00');
        $this->store->follow(1, 'Suspended');                       // due 10:01
        $this->store->follow(2, 'Terminated');                      // due 10:01
        $this->store->confirm($this->open(2));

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
        // Another request (a hook) inserted the addon's first intent just
        // before this write's insert: the insert breaks the key, and the
        // write is decided again against the row now there. On MariaDB this
        // is the second of two first inserts, which waits for the first to
        // commit and then breaks the key; the deadlock that a locking read
        // before the insert would cause there is retried (tests below).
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

    /**
     * @param array<mixed> $bindings
     */
    private static function deadlock(string $query, array $bindings): QueryException
    {
        $e = new \PDOException('SQLSTATE[40001]: Serialization failure: 1213 Deadlock found when trying to get lock; try restarting transaction');
        $e->errorInfo = ['40001', 1213, 'Deadlock found when trying to get lock; try restarting transaction'];

        return new QueryException('mysql', $query, $bindings, $e);
    }

    public function testADeadlockOnTheFirstWriteIsRetriedAndDecidedAgainstTheWinnersRow(): void
    {
        // MariaDB chose this write as the deadlock victim and rolled it
        // back; the other writer (the sweep, recording frozen) committed.
        // The write is made again in a new transaction and decided against
        // the committed row, so TerminateAccount's "ended" is not lost.
        $inserts = 0;
        $winnerCommitted = false;
        $this->db->beforeExecuting(function (string $query, array $bindings) use (&$inserts, &$winnerCommitted): void {
            $q = strtolower($query);
            if (str_starts_with($q, 'insert into "mod_relical_intents"')) {
                $inserts++;
                if ($inserts === 1) {
                    throw self::deadlock($query, $bindings);
                }
            }
            if ($inserts === 1 && !$winnerCommitted && str_starts_with($q, 'select')) {
                $winnerCommitted = true;
                $this->db->getPdo()->exec("INSERT INTO mod_relical_intents (addon_id, desired, reason, attempts, next_at, created_at) VALUES (7, 'frozen', 'status', 0, '2026-11-03 10:00:00', '2026-11-03 10:00:00')");
            }
        });

        $row = $this->store->record(7, IntentStore::ENDED, IntentStore::REASON_STATUS);

        self::assertTrue($winnerCommitted);
        self::assertSame(1, $inserts, 'the retry finds the committed row and updates it');
        self::assertSame([IntentStore::ENDED, IntentStore::REASON_STATUS, 0], [$row->desired, $row->reason, $row->attempts]);
        self::assertTrue($row->isOpen());
        self::assertSame(1, $this->db->table('mod_relical_intents')->count());
        self::assertEquals($row, $this->store->get(7));
    }

    public function testADeadlockThatRecursIsThrownAfterTheLastAttempt(): void
    {
        $inserts = 0;
        $this->db->beforeExecuting(function (string $query, array $bindings) use (&$inserts): void {
            if (str_starts_with(strtolower($query), 'insert into "mod_relical_intents"')) {
                $inserts++;
                throw self::deadlock($query, $bindings);
            }
        });

        try {
            $this->store->follow(7, 'Terminated');
            self::fail('a write that never succeeds was reported recorded');
        } catch (QueryException $e) {
            self::assertSame('40001', $e->errorInfo[0] ?? null);
        }
        self::assertSame(IntentStore::ATTEMPTS, $inserts);
        self::assertSame(0, $this->db->table('mod_relical_intents')->count());
        self::assertSame(0, $this->db->transactionLevel());
    }

    public function testADeadlockInsideTheCallersTransactionIsNotRetriedThere(): void
    {
        // MariaDB rolled back the caller's whole transaction, so a retry
        // inside it would write on top of work that is gone; the caller
        // gets the error.
        $inserts = 0;
        $this->db->beforeExecuting(function (string $query, array $bindings) use (&$inserts): void {
            if (str_starts_with(strtolower($query), 'insert into "mod_relical_intents"')) {
                $inserts++;
                throw self::deadlock($query, $bindings);
            }
        });

        try {
            $this->db->transaction(fn () => $this->store->follow(7, 'Terminated'));
            self::fail('a deadlock inside a caller\'s transaction was retried in it');
        } catch (\PDOException) {
            self::assertSame(1, $inserts);
        }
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
        $this->store->failed($this->open(7), str_repeat('é', 3000));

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
    // ---- the converger's alert (W12b) ----

    public function testAnAlertIsMarkedOnTheOpenIntentOnly(): void
    {
        $sent = $this->open($this->store->follow(7, 'Suspended'));
        self::assertNull($sent->alertedAt);

        $this->at('2026-11-03 11:05:00');
        self::assertTrue($this->store->alerted($sent));
        $row = $this->open(7);
        self::assertEquals(new \DateTimeImmutable('2026-11-03 11:05:00'), $row->alertedAt);
        self::assertSame([0, true], [$row->attempts, $row->isOpen()], 'an alert changes nothing else');

        // A new state is a new intent: its own alert, an hour after it.
        $this->store->follow(7, 'Active');
        $next = $this->open(7);
        self::assertNull($next->alertedAt);
        self::assertFalse($this->store->alerted($sent), 'the replaced freeze');
        self::assertNull($this->open(7)->alertedAt);

        $this->store->confirm($next);
        self::assertFalse($this->store->alerted($next), 'a confirmed intent is not alerted');
    }

    public function testTheIntentsOfOneStateAreListedOpenAndConfirmed(): void
    {
        $this->store->follow(7, 'Terminated');
        $this->store->confirm($this->open(7));
        $this->store->follow(8, 'Fraud');
        $this->store->follow(9, 'Active');
        $this->store->follow(6, null);

        self::assertSame([6, 7, 8], array_map(static fn (IntentRow $r): int => $r->addonId, $this->store->inState(IntentStore::ENDED)));
        self::assertSame([9], array_map(static fn (IntentRow $r): int => $r->addonId, $this->store->inState(IntentStore::ON)));
        self::assertSame([6, 7, 8, 9], array_map(static fn (IntentRow $r): int => $r->addonId, $this->store->all()));
    }

    public function testAnEndRecordedAgainKeepsTheMomentItWasFirstRecorded(): void
    {
        $first = $this->store->record(7, IntentStore::ENDED, IntentStore::REASON_STATUS);
        self::assertEquals(new \DateTimeImmutable('2026-11-03 10:00:00'), $first->endedAt);
        $this->store->confirm($first);

        $this->at('2026-12-13 10:00:00');
        $again = $this->store->record(7, IntentStore::ENDED, IntentStore::REASON_OVERDUE);

        self::assertTrue($again->isOpen(), 'sent again');
        self::assertSame($first->generation + 1, $again->generation);
        self::assertEquals(new \DateTimeImmutable('2026-12-13 10:00:00'), $again->createdAt);
        self::assertEquals(new \DateTimeImmutable('2026-11-03 10:00:00'), $again->end());
    }

    public function testAnEndAfterAnotherStateIsANewEnd(): void
    {
        $this->store->confirm($this->open($this->store->record(7, IntentStore::ENDED, IntentStore::REASON_STATUS)));
        $this->at('2026-11-05 10:00:00');
        $on = $this->open($this->store->follow(7, 'Active'));
        self::assertNull($on->endedAt);

        $this->at('2026-11-08 10:00:00');
        $ended = $this->open($this->store->follow(7, 'Cancelled'));

        self::assertEquals(new \DateTimeImmutable('2026-11-08 10:00:00'), $ended->end());
    }

    public function testARowWithoutAnEndMomentEndsWhenItWasRecorded(): void
    {
        $this->db->table('mod_relical_intents')->insert([
            'addon_id' => 7, 'desired' => 'ended', 'reason' => 'status', 'generation' => 1, 'attempts' => 0,
            'created_at' => '2026-11-01 08:00:00', 'confirmed_at' => '2026-11-01 08:00:01',
        ]);

        self::assertEquals(new \DateTimeImmutable('2026-11-01 08:00:00'), $this->open(7)->end());
    }

    public function testAFailedActivationIsMarkedOnTheAddonsIntentUntilSettled(): void
    {
        $created = $this->open($this->store->record(7, IntentStore::ON, IntentStore::REASON_CHOSEN));
        $this->store->confirm($created);
        $created = $this->open(7);

        self::assertTrue($this->store->activationFailed($created));
        self::assertEquals(new \DateTimeImmutable('2026-11-03 10:00:00'), $this->open(7)->activationFailedAt);
        self::assertFalse($this->open(7)->isOpen(), 'the mark leaves the intent confirmed');

        self::assertTrue($this->store->activationSettled($this->open(7)));
        self::assertNull($this->open(7)->activationFailedAt);

        // A new intent starts without the mark, and the old one cannot set it.
        $this->store->activationFailed($this->open(7));
        $this->store->follow(7, 'Suspended');
        self::assertNull($this->open(7)->activationFailedAt);
        self::assertFalse($this->store->activationFailed($created));
    }

    public function testAnOverdueSuspensionKeepsItsInvoiceUntilAnotherIntentReplacesIt(): void
    {
        $this->store->follow(7, 'Suspended');
        $this->store->record(7, IntentStore::FROZEN, IntentStore::REASON_OVERDUE, 7001);
        self::assertSame(7001, $this->open(7)->overdueInvoiceId, 'a reason that says more names its invoice');
        $this->store->record(7, IntentStore::FROZEN, IntentStore::REASON_STATUS);
        self::assertSame([IntentStore::REASON_OVERDUE, 7001], [$this->open(7)->reason, $this->open(7)->overdueInvoiceId]);

        $this->store->record(7, IntentStore::ENDED, IntentStore::REASON_OVERDUE);
        self::assertNull($this->open(7)->overdueInvoiceId);
        $this->store->record(7, IntentStore::FROZEN, IntentStore::REASON_OVERDUE, 7001);
        self::assertSame(7001, $this->open(7)->overdueInvoiceId);
        $this->store->follow(7, 'Active');
        self::assertNull($this->open(7)->overdueInvoiceId);
    }

    public function testAnInvoiceIsRefusedForAnyIntentButAnOverdueSuspension(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->store->record(7, IntentStore::ENDED, IntentStore::REASON_OVERDUE, 7001);
    }
}
