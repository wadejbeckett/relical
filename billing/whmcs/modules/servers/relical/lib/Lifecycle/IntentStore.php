<?php

// SPDX-License-Identifier: GPL-3.0-or-later

declare(strict_types=1);

namespace WHMCS\Module\Server\Relical\Lifecycle;

use Illuminate\Database\Connection;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\QueryException;
use WHMCS\Module\Server\Relical\Whmcs\DuplicateKey;

/**
 * The durable desired Plesk state of every addon (plan D4, "When Plesk is
 * unreachable"; 4.1 mod_relical_intents): one row per addon at most, keyed
 * by the addon's id.
 *
 * WHMCS's status is the truth for the API flags. Suspend, Unsuspend and
 * Terminate, the addon hooks, the daily status sweep and the overdue
 * fallback write here first; the lifecycle functions then call Plesk once
 * and the converger retries what is still open, so a state recorded here
 * reaches Plesk even when Plesk is away when it is recorded.
 *
 * - record() is a request for a state (a module function, the overdue
 *   fallback, a recovery, a chosen domain): a different state replaces the
 *   intent, due at once; the same state already confirmed is opened again,
 *   so that it is sent again (an end opened again keeps the moment the end
 *   was first recorded); the same state still open keeps its age and
 *   its back-off, and takes the request's reason unless that reason is
 *   "status" (a module call never hides why the fallback, a recovery or a
 *   chosen domain asked for the state, whichever wrote first).
 * - follow() is WHMCS's status as a hook or the sweep sees it: it changes
 *   the intent only when the status maps to another state, so the sweep
 *   does not send every confirmed state again each day, and a hook firing
 *   for a suspension the fallback made keeps the reason "overdue".
 * - confirm() and failed() take the intent the call was sent for and apply
 *   only while that same intent is open: every new intent takes the next
 *   generation, so when the intent was replaced while the call was under
 *   way, the answer confirms nothing and delays nothing, even when the
 *   state was changed and then recorded again (frozen, on, frozen) before
 *   the answer came back.
 *
 * Every write is one transaction. When no committed row is seen, the write
 * inserts the addon's first intent without a locking read first: on
 * MariaDB's REPEATABLE READ two locking reads of a missing row both take
 * gap locks, and their two inserts then deadlock. Two plain inserts do not:
 * the second waits for the first to commit and then breaks the primary
 * key, and is decided again against that row under a row lock. Any other
 * write reads the row under a row lock before it decides. A deadlock
 * (SQLSTATE 40001: MariaDB rolled the transaction back) is retried in a
 * new transaction, up to ATTEMPTS in all, and decided again against the
 * committed row there, so two writers never leave two rows or lose the
 * later state. MariaDB rolls back the whole transaction on a deadlock, so
 * a write made inside a caller's transaction is not retried and the error
 * goes to the caller: callers do not wrap these writes in a transaction.
 */
final class IntentStore
{
    public const ON = 'on';
    public const FROZEN = 'frozen';
    public const ENDED = 'ended';
    public const DESIRED = [self::ON, self::FROZEN, self::ENDED];

    public const REASON_STATUS = 'status';
    public const REASON_OVERDUE = 'overdue';
    public const REASON_RECOVERY = 'recovery';
    public const REASON_CHOSEN = 'chosen';
    /** A create that waited for the client page's order on the same service (Actions::create). */
    public const REASON_DEFERRED = 'deferred';
    public const REASONS = [self::REASON_STATUS, self::REASON_OVERDUE, self::REASON_RECOVERY, self::REASON_CHOSEN, self::REASON_DEFERRED];

    /**
     * WHMCS's addon statuses (tblhostingaddons.status) and the state each
     * asks of Plesk; a Pending addon asks nothing yet (CreateAccount, or the
     * converger's create of a chosen or recovered addon, switches it on).
     */
    private const STATUS_DESIRED = [
        'Pending' => null,
        'Active' => self::ON,
        'Suspended' => self::FROZEN,
        'Terminated' => self::ENDED,
        'Cancelled' => self::ENDED,
        'Fraud' => self::ENDED,
        'Completed' => self::ENDED,
    ];

    /** Minutes to wait after the first, second and third failure; hourly after. */
    private const BACKOFF = [1 => 5, 2 => 15, 3 => 60];
    private const HOURLY = 60;

    /** The longest error kept, in characters. */
    public const ERROR_LENGTH = 1000;

    /** Transactions tried for one write when MariaDB reports a deadlock. */
    public const ATTEMPTS = 3;

    private const TABLE = 'mod_relical_intents';
    private const FORMAT = 'Y-m-d H:i:s';

    private readonly \Closure $clock;

    /**
     * @param (\Closure(): \DateTimeImmutable)|null $clock WHMCS's local time by default
     */
    public function __construct(private readonly Connection $db, ?\Closure $clock = null)
    {
        $this->clock = $clock ?? static fn (): \DateTimeImmutable => new \DateTimeImmutable('now');
    }

    /**
     * The state a WHMCS addon status asks of Plesk; null status means the
     * addon was deleted (ended), and Pending asks nothing (null). A status
     * WHMCS does not have is refused, never guessed.
     *
     * @throws \InvalidArgumentException
     */
    public static function desiredFor(?string $status): ?string
    {
        if ($status === null) {
            return self::ENDED;
        }
        if (!array_key_exists($status, self::STATUS_DESIRED)) {
            throw new \InvalidArgumentException('not a WHMCS addon status: ' . json_encode($status));
        }

        return self::STATUS_DESIRED[$status];
    }

    /**
     * Minutes until the next attempt after $failures failed attempts in a
     * row: 5, 15, 60, then hourly.
     */
    public static function backoffMinutes(int $failures): int
    {
        if ($failures < 1) {
            throw new \InvalidArgumentException("a back-off follows a failure, not $failures");
        }

        return self::BACKOFF[$failures] ?? self::HOURLY;
    }

    public function get(int $addonId): ?IntentRow
    {
        $row = $this->db->table(self::TABLE)->where('addon_id', $addonId)->first();

        return $row === null ? null : self::row((array) $row);
    }

    /**
     * Records a request for $desired and returns the addon's intent after it.
     * $overdueInvoiceId names, for a suspension the overdue fallback makes
     * (frozen, reason "overdue"), the overdue invoice it is made for; it is
     * kept only with that state and reason.
     *
     * @throws \InvalidArgumentException for an addon id below 1, an unknown state or reason, or an invoice id given for another intent
     * @throws QueryException when the write fails, a deadlock included after ATTEMPTS transactions
     */
    public function record(int $addonId, string $desired, string $reason, ?int $overdueInvoiceId = null): IntentRow
    {
        self::check($addonId, $desired, $reason);
        if ($overdueInvoiceId !== null && ($overdueInvoiceId < 1 || $desired !== self::FROZEN || $reason !== self::REASON_OVERDUE)) {
            throw new \InvalidArgumentException("an overdue invoice ($overdueInvoiceId) belongs only to a frozen intent with reason overdue");
        }

        return $this->upsert($addonId, function (?IntentRow $current) use ($desired, $reason, $overdueInvoiceId): ?array {
            if ($current !== null && $current->desired === $desired && $current->isOpen()) {
                // The same request again, or a module call for the state
                // the fallback asked for, keeps the row; a reason that says
                // more than "status" replaces it, nothing else changes.
                if ($reason === self::REASON_STATUS) {
                    return null;
                }
                if ($current->reason === $reason) {
                    return $overdueInvoiceId === null || $current->overdueInvoiceId === $overdueInvoiceId
                        ? null
                        : ['overdue_invoice_id' => $overdueInvoiceId];
                }

                return ['reason' => $reason, 'overdue_invoice_id' => $overdueInvoiceId];
            }

            return ['overdue_invoice_id' => $overdueInvoiceId] + $this->fresh($current, $desired, $reason);
        });
    }

    /**
     * Records the state the addon's WHMCS status asks for (null: the addon
     * was deleted), with reason "status", unless the intent already holds
     * that state, open or confirmed. Returns the addon's intent after it,
     * which is null for a Pending addon that never had one.
     *
     * @throws \InvalidArgumentException for an addon id below 1 or a status WHMCS does not have
     * @throws QueryException when the write fails, a deadlock included after ATTEMPTS transactions
     */
    public function follow(int $addonId, ?string $status): ?IntentRow
    {
        $desired = self::desiredFor($status);
        if ($desired === null) {
            self::check($addonId, self::ON, self::REASON_STATUS);

            return $this->get($addonId);
        }
        self::check($addonId, $desired, self::REASON_STATUS);

        return $this->upsert($addonId, function (?IntentRow $current) use ($desired): ?array {
            if ($current !== null && $current->desired === $desired) {
                return null;
            }

            return $this->fresh($current, $desired, self::REASON_STATUS);
        });
    }

    /**
     * Marks $sent confirmed, the intent whose state Plesk has just answered
     * for, when it is still the addon's open intent; false when it is not
     * (replaced meanwhile, by another state or by the same state recorded
     * again, or already confirmed).
     */
    public function confirm(IntentRow $sent, ?string $requestId = null): bool
    {
        $values = [
            'confirmed_at' => ($this->clock)()->format(self::FORMAT),
            'next_at' => null,
            'last_error' => null,
        ];
        if ($requestId !== null) {
            $values['request_id'] = mb_substr($requestId, 0, 128);
        }

        return $this->sameOpen($sent)->update($values) > 0;
    }

    /**
     * Records a failed attempt at $sent and sets the next attempt by the
     * back-off, when it is still the addon's open intent; false when it is
     * not.
     */
    public function failed(IntentRow $sent, string $error, ?string $requestId = null): bool
    {
        /** @var bool */
        return $this->db->transaction(function () use ($sent, $error, $requestId): bool {
            $current = $this->locked($sent->addonId);
            if ($current === null || !$current->isOpen()
                || $current->desired !== $sent->desired || $current->generation !== $sent->generation) {
                return false;
            }
            $attempts = $current->attempts + 1;
            $now = ($this->clock)();
            $values = [
                'attempts' => $attempts,
                'next_at' => $now->modify('+' . self::backoffMinutes($attempts) . ' minutes')->format(self::FORMAT),
                'last_error' => mb_substr($error, 0, self::ERROR_LENGTH),
            ];
            if ($requestId !== null) {
                $values['request_id'] = mb_substr($requestId, 0, 128);
            }

            return $this->sameOpen($sent)->update($values) > 0;
        });
    }

    /**
     * Marks that the administrator was mailed, at $at (now by default), that
     * $sent is still not applied, when it is still the addon's open intent;
     * false when it is not. The converger mails an intent an hour after it
     * was recorded and then once a day (D4), from this mark.
     */
    public function alerted(IntentRow $sent, ?\DateTimeImmutable $at = null): bool
    {
        $at = ($at ?? ($this->clock)())->format(self::FORMAT);

        return $this->sameOpen($sent)->update(['alerted_at' => $at]) > 0;
    }

    /**
     * Marks that the converger's status update to Active failed after the
     * create of $sent (now confirmed): the converger tries it again while
     * the mark stands. False when $sent is no longer the addon's intent.
     */
    public function activationFailed(IntentRow $sent): bool
    {
        return $this->sameIntent($sent)
            ->update(['activation_failed_at' => ($this->clock)()->format(self::FORMAT)]) > 0;
    }

    /** Clears the mark activationFailed() set: the addon is no longer Pending. */
    public function activationSettled(IntentRow $sent): bool
    {
        return $this->sameIntent($sent)->update(['activation_failed_at' => null]) > 0;
    }

    /** The addon's row while it is still the intent $sent, open or confirmed. */
    private function sameIntent(IntentRow $sent): Builder
    {
        return $this->db->table(self::TABLE)
            ->where('addon_id', $sent->addonId)
            ->where('desired', $sent->desired)
            ->where('generation', $sent->generation);
    }

    /**
     * The addon's row while it is still the open intent $sent: same state,
     * same generation, not yet confirmed (the compare of a compare-and-set).
     */
    private function sameOpen(IntentRow $sent): Builder
    {
        return $this->db->table(self::TABLE)
            ->where('addon_id', $sent->addonId)
            ->where('desired', $sent->desired)
            ->where('generation', $sent->generation)
            ->whereNull('confirmed_at');
    }

    /**
     * The open intents whose next attempt is due at $at (now by default),
     * soonest first.
     *
     * @return list<IntentRow>
     */
    public function due(?\DateTimeImmutable $at = null): array
    {
        $at = ($at ?? ($this->clock)())->format(self::FORMAT);
        $rows = $this->db->table(self::TABLE)
            ->whereNull('confirmed_at')
            ->where(static function ($q) use ($at): void {
                $q->whereNull('next_at')->orWhere('next_at', '<=', $at);
            })
            ->orderBy('next_at')
            ->orderBy('addon_id')
            ->get();

        return self::rows($rows);
    }

    /**
     * Every open intent, oldest first; only those recorded before
     * $createdBefore when it is given (the alert after one hour, the
     * reconciliation's group 10).
     *
     * @return list<IntentRow>
     */
    public function unconfirmed(?\DateTimeImmutable $createdBefore = null): array
    {
        $query = $this->db->table(self::TABLE)->whereNull('confirmed_at');
        if ($createdBefore !== null) {
            $query->where('created_at', '<', $createdBefore->format(self::FORMAT));
        }

        return self::rows($query->orderBy('created_at')->orderBy('addon_id')->get());
    }

    /**
     * Every intent, open or confirmed, whose state is $desired, by addon id:
     * the daily status sweep hands every ended addon to the final charger.
     *
     * @return list<IntentRow>
     */
    public function inState(string $desired): array
    {
        if (!in_array($desired, self::DESIRED, true)) {
            throw new \InvalidArgumentException('not a desired state: ' . json_encode($desired));
        }

        return self::rows($this->db->table(self::TABLE)->where('desired', $desired)->orderBy('addon_id')->get());
    }

    /**
     * Every addon's intent, open or confirmed, by addon id.
     *
     * @return list<IntentRow>
     */
    public function all(): array
    {
        return self::rows($this->db->table(self::TABLE)->orderBy('addon_id')->get());
    }

    /**
     * Writes the addon's row as $decide says, from the row as it stands
     * under the lock (null when there is none); $decide returns the values
     * to write, or null to keep the row. A deadlock is retried in a new
     * transaction, unless the write runs inside a caller's transaction.
     *
     * @param \Closure(?IntentRow): (array<string, mixed>|null) $decide
     */
    private function upsert(int $addonId, \Closure $decide): IntentRow
    {
        $inCallersTransaction = $this->db->transactionLevel() > 0;
        for ($attempt = 1; ; $attempt++) {
            try {
                /** @var IntentRow */
                return $this->db->transaction(fn (): IntentRow => $this->write($addonId, $decide));
            } catch (QueryException $e) {
                if ($inCallersTransaction || $attempt >= self::ATTEMPTS || !self::isDeadlock($e)) {
                    throw $e;
                }
            }
        }
    }

    /**
     * One attempt at upsert(), inside its transaction.
     *
     * @param \Closure(?IntentRow): (array<string, mixed>|null) $decide
     */
    private function write(int $addonId, \Closure $decide): IntentRow
    {
        if ($this->get($addonId) === null) {
            // No committed row: insert first, with no locking read before
            // it (see the class comment).
            $values = $decide(null) ?? throw new \LogicException("no intent was decided for addon $addonId");
            try {
                $this->db->table(self::TABLE)->insert(['addon_id' => $addonId] + $values);

                return $this->mustGet($addonId);
            } catch (QueryException $e) {
                if (!DuplicateKey::is($e)) {
                    throw $e;
                }
                // Another request inserted the addon's first intent and
                // committed it. A locking read sees the latest committed
                // row (MariaDB's REPEATABLE READ snapshot does not), and the
                // write is decided against it below.
            }
        }
        $current = $this->locked($addonId)
            ?? throw new \UnexpectedValueException("the intent of addon $addonId is not there although a row was seen");
        $values = $decide($current);
        if ($values === null) {
            return $current;
        }
        $this->db->table(self::TABLE)->where('addon_id', $addonId)->update($values);

        return $this->mustGet($addonId);
    }

    /**
     * Whether MariaDB rolled the transaction back to end a deadlock (or
     * another serialization failure): SQLSTATE 40001, driver code 1213 for
     * a deadlock.
     */
    private static function isDeadlock(QueryException $e): bool
    {
        $info = is_array($e->errorInfo) ? $e->errorInfo : [];

        return ($info[0] ?? null) === '40001' || (int) ($info[1] ?? 0) === 1213;
    }

    /**
     * A new open intent after $current (null: the addon's first), due at
     * once, in the next generation.
     *
     * @return array<string, mixed>
     */
    private function fresh(?IntentRow $current, string $desired, string $reason): array
    {
        $now = ($this->clock)()->format(self::FORMAT);

        // An end recorded again while the intent is ended keeps the moment
        // the end was first recorded: the final charge bills up to it.
        $endedAt = null;
        if ($desired === self::ENDED) {
            $endedAt = $current !== null && $current->desired === self::ENDED
                ? $current->end()->format(self::FORMAT)
                : $now;
        }

        return [
            'desired' => $desired,
            'reason' => $reason,
            'generation' => ($current === null ? 0 : $current->generation) + 1,
            'request_id' => null,
            'attempts' => 0,
            'next_at' => $now,
            'last_error' => null,
            'created_at' => $now,
            'confirmed_at' => null,
            'alerted_at' => null,
            'ended_at' => $endedAt,
            'activation_failed_at' => null,
            'overdue_invoice_id' => null,
        ];
    }

    private function locked(int $addonId): ?IntentRow
    {
        $row = $this->db->table(self::TABLE)->where('addon_id', $addonId)->lockForUpdate()->first();

        return $row === null ? null : self::row((array) $row);
    }

    private function mustGet(int $addonId): IntentRow
    {
        return $this->locked($addonId)
            ?? throw new \LogicException("the intent of addon $addonId was written but cannot be read back");
    }

    private static function check(int $addonId, string $desired, string $reason): void
    {
        if ($addonId < 1) {
            throw new \InvalidArgumentException("an addon id is 1 or more, not $addonId");
        }
        if (!in_array($desired, self::DESIRED, true)) {
            throw new \InvalidArgumentException('not a desired state: ' . json_encode($desired));
        }
        if (!in_array($reason, self::REASONS, true)) {
            throw new \InvalidArgumentException('not a reason for an intent: ' . json_encode($reason));
        }
    }

    /**
     * @param iterable<mixed> $rows
     * @return list<IntentRow>
     */
    private static function rows(iterable $rows): array
    {
        $out = [];
        foreach ($rows as $row) {
            $out[] = self::row((array) $row);
        }

        return $out;
    }

    /**
     * A stored row, refused (never guessed) unless it has the shape this
     * class writes.
     *
     * @param array<mixed> $r
     */
    private static function row(array $r): IntentRow
    {
        $addonId = self::int($r, 'addon_id', 1);
        $fail = static fn (string $why): \UnexpectedValueException => new \UnexpectedValueException(
            "mod_relical_intents row of addon $addonId cannot be read: $why"
        );
        $desired = $r['desired'] ?? null;
        if (!is_string($desired) || !in_array($desired, self::DESIRED, true)) {
            throw $fail('desired is ' . var_export($desired, true));
        }
        $reason = $r['reason'] ?? null;
        if (!is_string($reason) || !in_array($reason, self::REASONS, true)) {
            throw $fail('reason is ' . var_export($reason, true));
        }
        $requestId = $r['request_id'] ?? null;
        $lastError = $r['last_error'] ?? null;
        if (($requestId !== null && !is_string($requestId)) || ($lastError !== null && !is_string($lastError))) {
            throw $fail('request_id or last_error is not text');
        }
        $createdAt = self::moment($r['created_at'] ?? null, 'created_at', $addonId);
        if ($createdAt === null) {
            throw $fail('created_at is ' . var_export($r['created_at'] ?? null, true));
        }

        return new IntentRow(
            $addonId,
            $desired,
            $reason,
            self::int($r, 'generation', 0),
            $requestId,
            self::int($r, 'attempts', 0),
            self::moment($r['next_at'] ?? null, 'next_at', $addonId),
            $lastError,
            $createdAt,
            self::moment($r['confirmed_at'] ?? null, 'confirmed_at', $addonId),
            self::moment($r['alerted_at'] ?? null, 'alerted_at', $addonId),
            self::moment($r['ended_at'] ?? null, 'ended_at', $addonId),
            self::moment($r['activation_failed_at'] ?? null, 'activation_failed_at', $addonId),
            ($r['overdue_invoice_id'] ?? null) === null ? null : self::int($r, 'overdue_invoice_id', 1),
        );
    }

    /**
     * @param array<mixed> $r
     */
    private static function int(array $r, string $column, int $min): int
    {
        $value = $r[$column] ?? null;
        if (is_string($value) && preg_match('/^[0-9]{1,18}$/D', $value) === 1) {
            $value = (int) $value;
        }
        if (!is_int($value) || $value < $min) {
            throw new \UnexpectedValueException("mod_relical_intents.$column cannot be read: " . var_export($value, true));
        }

        return $value;
    }

    private static function moment(mixed $value, string $column, int $addonId): ?\DateTimeImmutable
    {
        if ($value === null) {
            return null;
        }
        $moment = is_string($value) ? \DateTimeImmutable::createFromFormat('!' . self::FORMAT, $value) : false;
        if ($moment === false) {
            throw new \UnexpectedValueException("mod_relical_intents.$column of addon $addonId cannot be read: " . var_export($value, true));
        }

        return $moment;
    }
}
