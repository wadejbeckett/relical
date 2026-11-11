<?php

declare(strict_types=1);

namespace Noiz\Relical;

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use RuntimeException;
use Throwable;

/**
 * The panel's long archive jobs (archive-job.php, design 8.4): archive now,
 * removal dry run, clean-up dry run and run, rebuild, repair, adopt, purge
 * dry run and run, acknowledge, and the restore of an archive's mail into
 * a mailbox from the archives page (`restore-into`, by archive id, so a
 * held archive's mail can go to any live mailbox, design 6.3 recovery
 * path 3). A job runs one core command, detached from
 * the page that started it, under its subscription's job lock (JobStore),
 * and leaves a record that the status page reads.
 *
 * Its arguments, after the script name:
 *
 *     [--check] <job id> <kind> <subscription> <by> [<flags>]
 *     --result <job id>
 *
 * An acknowledgement (`ack`) also takes `--reason <JSON string>`: the
 * administrator's reason, which is written to the panel audit
 * (PanelAudit) with the outcome and never reaches the core. It travels as
 * one JSON string literal (reasonArg()), printable ASCII however the
 * reason is written, so like every other argument it crosses mod_wrapper
 * as it is and the script never decodes RootArgs.
 *
 * Each kind runs exactly one core command, with only the flags KINDS lists
 * for it; the flags that make a kind what it is (`--dry-run` of a dry run)
 * and `--actor` (from <by>, for the kinds that write a ledger line) are
 * added here and refused from the caller. The command line is then checked
 * by Command::parse, the panel's allow-list of core commands, like every
 * other command the panel runs. Every argument is an identifier with an
 * ASCII pattern: the script takes no free text and never decodes RootArgs.
 *
 * `--check` answers {"ok": true} when the same start would be accepted
 * (the arguments, root, no job with that id, no job of the subscription
 * running, the customer's hourly allowance of removal dry runs) and does
 * nothing else; the screens ask it before the detached
 * start, whose own refusal goes only to its start log (JobStartLog).
 * `--result` prints the job's record.
 */
final class ArchiveJob
{
    public const CHECK_FLAG = '--check';
    public const RESULT_FLAG = '--result';

    /**
     * Every job kind: the core command it runs, the flags the caller may
     * give (`required` ones must be there), the boolean flags the kind adds
     * itself, and whether it runs with `--actor <by>`. Nothing else runs:
     * never `--due` (the hourly unit's own runs), never a command that is
     * not here.
     *
     * @var array<string, array{command: string, flags: list<string>, required: list<string>, fixed: list<string>, actor: bool}>
     */
    public const KINDS = [
        'archive' => ['command' => 'archive', 'flags' => ['domain', 'no-remove'], 'required' => ['domain'], 'fixed' => [], 'actor' => false],
        'removal-dry-run' => ['command' => 'archive', 'flags' => ['domain'], 'required' => ['domain'], 'fixed' => ['dry-run'], 'actor' => false],
        'cleanup-dry-run' => ['command' => 'archive-cleanup', 'flags' => ['domain', 'mailbox', 'before'], 'required' => ['domain', 'before'], 'fixed' => ['dry-run'], 'actor' => false],
        'cleanup' => ['command' => 'archive-cleanup', 'flags' => ['domain', 'mailbox', 'plan', 'confirm'], 'required' => ['domain', 'plan', 'confirm'], 'fixed' => [], 'actor' => false],
        'rebuild-dry-run' => ['command' => 'archive-rebuild', 'flags' => ['domain', 'archive'], 'required' => [], 'fixed' => ['dry-run'], 'actor' => false],
        'rebuild' => ['command' => 'archive-rebuild', 'flags' => ['domain', 'archive'], 'required' => [], 'fixed' => [], 'actor' => false],
        'repair-dry-run' => ['command' => 'archive-repair', 'flags' => ['archive'], 'required' => ['archive'], 'fixed' => ['dry-run'], 'actor' => false],
        'repair' => ['command' => 'archive-repair', 'flags' => ['archive'], 'required' => ['archive'], 'fixed' => [], 'actor' => true],
        'adopt' => ['command' => 'archive-adopt', 'flags' => ['archive', 'domain', 'confirm', 'other-account-ok', 'confirm-account'], 'required' => ['archive', 'domain', 'confirm'], 'fixed' => [], 'actor' => true],
        'purge-dry-run' => ['command' => 'archive-purge', 'flags' => ['archive'], 'required' => ['archive'], 'fixed' => ['dry-run'], 'actor' => false],
        'purge' => ['command' => 'archive-purge', 'flags' => ['archive', 'confirm', 'live-name-ok'], 'required' => ['archive', 'confirm'], 'fixed' => [], 'actor' => true],
        'ack' => ['command' => 'archive-ack', 'flags' => ['archive', 'alarm'], 'required' => ['archive', 'alarm'], 'fixed' => [], 'actor' => true],
        'restore-into' => ['command' => 'archive-restore', 'flags' => ['archive', 'from', 'into', 'ignore-quota', 'other-account-ok', 'confirm-account'], 'required' => ['archive', 'from', 'into'], 'fixed' => [], 'actor' => false],
    ];

    /**
     * The kinds only an administrator starts (as archive-job.php finds the
     * starter, as root): the ones that remove mail, delete an archive, or
     * move an archive or its mail to another domain or account. Customers
     * start the others from their own pages.
     */
    public const ADMIN_KINDS = ['cleanup-dry-run', 'cleanup', 'adopt', 'purge-dry-run', 'purge', 'restore-into'];

    public const ADMIN_ONLY = 'Only an administrator can start this job.';

    /**
     * The kinds whose outcome is written to the panel audit (design 6.3,
     * 6.5, 8.2), with the audit's kind: the acknowledgement's reason, and
     * the adoption, the restore into a mailbox and the purge with both
     * accounts' facts the job knows (the core's ledger records the rest).
     * None of them runs when the audit cannot be opened.
     */
    public const AUDITED = ['ack' => 'archive-ack', 'adopt' => 'archive-adopt', 'restore-into' => 'archive-restore', 'purge' => 'archive-purge'];

    /**
     * The Plesk Action Log event of a purge that was made (design 6.4;
     * registered by the ActionLog hook, submitted by archive-job.php).
     */
    public const PURGE_EVENT = 'relical_archive_purged';

    /** What an audited kind is called in its refusal. */
    private const AUDITED_NAMES = ['ack' => 'acknowledgement', 'adopt' => 'adoption', 'restore-into' => 'restore', 'purge' => 'purge'];

    /** The longest a job runs before it is stopped and recorded as failed (systemd's backstop of the hourly unit). */
    public const JOB_TIMEOUT = 21 * 3600.0;

    /** How long the question "which archive is this, and whose" may take before the job runs. */
    public const STATUS_TIMEOUT = 50.0;

    public const BUSY = 'Another archive job of this subscription is still running. Start this one when it has finished.';
    public const STOPPED = 'The job stopped before it finished.';
    public const WAITING = 'Waiting for the current archive run of this domain.';
    public const NOT_STARTED = 'The job did not start';
    public const CANNOT_START = 'The job could not be started just now. Try again later; if it keeps happening, contact your hosting provider.';
    public const REFUSED_START = 'The job could not be started: the server refused the request. Nothing was changed. If it keeps happening, contact your hosting provider.';
    public const FAILED = 'The job did not finish. If it keeps happening, contact your hosting provider.';
    public const INTERRUPTED = 'the job was interrupted';
    public const TIMED_OUT = 'the job did not finish in time';

    /** The longest reason of an acknowledgement, in characters. */
    public const REASON_MAX = 500;

    /** The job-level flag of an acknowledgement's reason (not a core flag). */
    public const REASON_FLAG = '--reason';

    /** Removal dry runs customers may start per subscription in DRY_RUN_WINDOW seconds (plan 5.9). */
    public const MAX_CUSTOMER_DRY_RUNS_PER_HOUR = 6;
    public const DRY_RUN_WINDOW = 3600;
    public const TOO_MANY_DRY_RUNS = 'This subscription has had 6 removal dry runs in the last hour. Try again later.';

    /** What a customer may read of a failed job as it is; anything else reads as FAILED. */
    private const CUSTOMER_SAFE = [self::BUSY, self::STOPPED, self::TOO_MANY_DRY_RUNS];

    // ----- arguments -----

    /**
     * Checks archive-job.php's arguments (see the class comment).
     *
     * @param list<string> $args
     * @return array{mode: string, id: string, kind: string, subscription: string, by: string, cli: list<string>, reason: ?string}
     *         mode: check, run or result (result has only the id; the rest is '', [] or null);
     *         reason: the acknowledgement's reason, null for every other kind
     * @throws InvalidArgumentException naming what was refused
     */
    public static function parseArgs(array $args): array
    {
        $args = array_values(array_map('strval', $args));
        if (($args[0] ?? '') === self::RESULT_FLAG) {
            if (count($args) !== 2) {
                throw new InvalidArgumentException('archive-job.php --result takes <job id>');
            }

            return ['mode' => 'result', 'id' => Command::taskId($args[1]), 'kind' => '', 'subscription' => '', 'by' => '', 'cli' => [], 'reason' => null];
        }
        $mode = 'run';
        if (($args[0] ?? '') === self::CHECK_FLAG) {
            $mode = 'check';
            array_shift($args);
        }
        if (count($args) < 4) {
            throw new InvalidArgumentException('archive-job.php takes [--check] <job id> <kind> <subscription> <by> [<flags>], or --result <job id>');
        }
        [$id, $kind, $subscription, $by] = $args;
        Command::taskId($id);
        if (!array_key_exists($kind, self::KINDS)) {
            throw new InvalidArgumentException(sprintf('job kind "%s" is not allowed', substr((string) preg_replace('/[^\x20-\x7e]/', '?', $kind), 0, 40)));
        }
        Command::domain($subscription);
        Command::actor($by);
        [$flags, $reason] = self::takeReason($kind, array_slice($args, 4));

        return ['mode' => $mode, 'id' => $id, 'kind' => $kind, 'subscription' => $subscription, 'by' => $by, 'cli' => self::coreArgs($kind, $by, $flags), 'reason' => $reason];
    }

    /**
     * An acknowledgement's reason as archive-job.php takes it: one JSON
     * string literal, with every character outside printable ASCII
     * written as a \u escape.
     *
     * @throws InvalidArgumentException for a reason reason() would refuse
     */
    public static function reasonArg(string $reason): string
    {
        $reason = trim($reason);
        if (preg_match('//u', $reason) !== 1) {
            throw new InvalidArgumentException('the reason must be text');
        }
        $arg = json_encode($reason, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        self::reason($arg);

        return $arg;
    }

    /**
     * Reads an acknowledgement's reason from its argument: a JSON string
     * literal of printable ASCII that decodes to 1 to REASON_MAX
     * characters of UTF-8 text, trimmed, with no control character, line
     * or paragraph separator, or bidirectional embedding, override or
     * isolate (the rule of Command::folder()).
     *
     * @throws InvalidArgumentException naming what was refused
     */
    public static function reason(string $arg): string
    {
        if (strlen($arg) > 12 * self::REASON_MAX + 2 || preg_match('/^"[\x20-\x7e]*"$/D', $arg) !== 1) {
            throw new InvalidArgumentException('--reason must be one JSON string of printable ASCII');
        }
        try {
            $reason = json_decode($arg, false, 2, JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            throw new InvalidArgumentException('--reason must be one JSON string of printable ASCII');
        }
        if (!is_string($reason) || preg_match('//u', $reason) !== 1) {
            throw new InvalidArgumentException('--reason must be one JSON string of UTF-8 text');
        }
        $reason = trim($reason);
        if ($reason === '' || mb_strlen($reason, 'UTF-8') > self::REASON_MAX) {
            throw new InvalidArgumentException(sprintf('the reason must be 1 to %d characters', self::REASON_MAX));
        }
        if (preg_match('/^[^\p{Cc}\p{Zl}\p{Zp}\x{202A}-\x{202E}\x{2066}-\x{2069}]+$/uD', $reason) !== 1) {
            throw new InvalidArgumentException('the reason must be one line of text without control or direction characters');
        }

        return $reason;
    }

    /**
     * Splits the reason off an acknowledgement's flags: required there,
     * refused for every other kind.
     *
     * @param list<string> $flags
     * @return array{0: list<string>, 1: ?string} the core flags and the reason
     */
    private static function takeReason(string $kind, array $flags): array
    {
        $rest = [];
        $reason = null;
        for ($i = 0, $n = count($flags); $i < $n; $i++) {
            if ($flags[$i] !== self::REASON_FLAG) {
                $rest[] = $flags[$i];
                continue;
            }
            if ($kind !== 'ack') {
                throw new InvalidArgumentException(sprintf('%s is not allowed for a %s job', self::REASON_FLAG, $kind));
            }
            if ($reason !== null) {
                throw new InvalidArgumentException(sprintf('%s given twice', self::REASON_FLAG));
            }
            if ($i + 1 >= $n) {
                throw new InvalidArgumentException(sprintf('%s needs a value', self::REASON_FLAG));
            }
            $reason = self::reason($flags[++$i]);
        }
        if ($kind === 'ack' && $reason === null) {
            throw new InvalidArgumentException(sprintf('an ack job needs %s', self::REASON_FLAG));
        }

        return [$rest, $reason];
    }

    /**
     * The core command line of a job (after `relical -config <file>`), as
     * Command::parse builds it.
     *
     * @param list<string> $flags the caller's flags for this kind
     * @return list<string> the command and its flags
     * @throws InvalidArgumentException naming what was refused
     */
    public static function coreArgs(string $kind, string $by, array $flags): array
    {
        if (!array_key_exists($kind, self::KINDS)) {
            throw new InvalidArgumentException('job kind is not allowed');
        }
        $spec = self::KINDS[$kind];
        $given = [];
        $cli = [$spec['command']];
        for ($i = 0, $n = count($flags); $i < $n; $i++) {
            if (preg_match('/^--([a-z][a-z-]*)$/D', $flags[$i], $m) !== 1) {
                throw new InvalidArgumentException(sprintf('unexpected argument "%s"', substr((string) preg_replace('/[^\x20-\x7e]/', '?', $flags[$i]), 0, 80)));
            }
            $name = $m[1];
            if (!in_array($name, $spec['flags'], true)) {
                throw new InvalidArgumentException(sprintf('--%s is not allowed for a %s job', $name, $kind));
            }
            if (isset($given[$name])) {
                throw new InvalidArgumentException(sprintf('--%s given twice', $name));
            }
            $given[$name] = true;
            $cli[] = $flags[$i];
            if (!in_array($name, Command::BOOL_FLAGS, true)) {
                if ($i + 1 >= $n) {
                    throw new InvalidArgumentException(sprintf('--%s needs a value', $name));
                }
                $cli[] = $flags[++$i];
            }
        }
        foreach ($spec['required'] as $name) {
            if (!isset($given[$name])) {
                throw new InvalidArgumentException(sprintf('a %s job needs --%s', $kind, $name));
            }
        }
        foreach ($spec['fixed'] as $name) {
            $cli[] = '--' . $name;
        }
        if ($spec['actor']) {
            $cli[] = '--actor';
            $cli[] = Command::actor($by);
        }

        return array_slice(Command::parse($cli)->argv(), 3);
    }

    /** A new job's id: its start time (UTC) and 24 random bits. @param string $random 3 random bytes */
    public static function newId(int $now, string $random): string
    {
        if (strlen($random) !== 3) {
            throw new InvalidArgumentException('a job id needs 3 random bytes');
        }

        return Command::taskId('j' . gmdate('Ymd\THis\Z', $now) . '-' . bin2hex($random));
    }

    /** When a job was started, from its id (null when not a job id). */
    public static function startedAt(string $id): ?int
    {
        try {
            Command::taskId($id);
        } catch (InvalidArgumentException $e) {
            return null;
        }
        $time = DateTimeImmutable::createFromFormat('!Ymd\THis', substr($id, 1, 15), new DateTimeZone('UTC'));

        return $time === false || $time->format('Ymd\THis') !== substr($id, 1, 15) ? null : $time->getTimestamp();
    }

    // ----- records -----

    /**
     * The record of a job that is starting. `by_admin` is true only when
     * archive-job.php found, as root, that <by> is an administrator
     * (`admin` in $job); else the job counts as a customer's.
     *
     * @param array{id: string, kind: string, subscription: string, by: string, cli: list<string>, reason: ?string, admin?: bool} $job from parseArgs()
     * @return array<string, mixed>
     */
    public static function running(array $job, int $now): array
    {
        return [
            'id' => $job['id'],
            'kind' => $job['kind'],
            'subscription' => $job['subscription'],
            'domain' => self::flag($job['cli'], 'domain'),
            'archive' => self::flag($job['cli'], 'archive'),
            'args' => $job['cli'],
            'state' => 'running',
            'started' => gmdate(DATE_ATOM, $now),
            'finished' => '',
            'result' => null,
            'error' => '',
            'warning' => '',
            'by' => $job['by'],
            'by_admin' => ($job['admin'] ?? false) === true,
            'pid' => null,
        ];
    }

    /**
     * The record once the core has answered: done when it exited 0 with a
     * JSON answer, else failed with the core's own error.
     *
     * @param array<string, mixed> $record
     * @return array<string, mixed>
     */
    public static function finished(array $record, int $code, string $stdout, string $stderr, bool $timedOut, int $now): array
    {
        $data = json_decode(trim($stdout), true);
        $record['finished'] = gmdate(DATE_ATOM, $now);
        $record['result'] = is_array($data) ? $data : null;
        if ($code === 0 && !$timedOut && is_array($data)) {
            $record['state'] = 'done';
            $record['error'] = '';

            return $record;
        }
        $record['state'] = 'failed';
        if ($timedOut) {
            $record['error'] = self::TIMED_OUT;
        } elseif ($code === 4) {
            $record['error'] = self::INTERRUPTED;
        } elseif (($error = self::coreError($data)) !== '') {
            $record['error'] = $error;
        } else {
            $lines = array_values(array_filter(array_map('trim', explode("\n", $stderr)), 'strlen'));
            $record['error'] = $lines !== [] ? (string) end($lines) : sprintf('exit %d', $code);
        }

        return $record;
    }

    /**
     * @param array<string, mixed> $record
     * @return array<string, mixed>
     */
    public static function failed(array $record, string $error, int $now): array
    {
        $record['state'] = 'failed';
        $record['finished'] = gmdate(DATE_ATOM, $now);
        $record['error'] = $error;

        return $record;
    }

    // ----- running a job (as root) -----

    /**
     * Whether the start would be accepted, for `--check` (after the
     * arguments and root were checked): no job with this id, no job of the
     * subscription running, and the customer's allowance (rateRefusal()).
     *
     * @param array{id: string, kind: string, subscription: string, admin?: bool} $job
     * @return ?string why not, or null
     */
    public static function check(JobStore $jobs, array $job, int $now): ?string
    {
        if ($jobs->exists($job['id'])) {
            return 'a job with this id exists already';
        }
        if (($refusal = self::adminRefusal($job)) !== null) {
            return $refusal;
        }
        if ($jobs->isRunning($job['subscription'])) {
            return self::BUSY;
        }

        return self::rateRefusal($jobs->records(), $job, $now);
    }

    /**
     * ADMIN_ONLY for a kind of ADMIN_KINDS started by someone archive-job.php
     * did not find to be an administrator (`admin` in $job), else null.
     *
     * @param array{kind: string, admin?: bool} $job
     */
    public static function adminRefusal(array $job): ?string
    {
        return in_array($job['kind'], self::ADMIN_KINDS, true) && ($job['admin'] ?? false) !== true ? self::ADMIN_ONLY : null;
    }

    /**
     * What archive-job.php checks as root, for `--check` and for the run:
     * the live target of an adoption (its `--domain`) or of a restore into
     * a mailbox (the domain of `--into`) is a domain of the job's
     * subscription as Plesk lists it now, so the job runs under the lock,
     * record and audit of the subscription that receives the archive or the
     * mail. Null when it is, or when the kind has no live target.
     *
     * @param array{kind: string, subscription: string, cli: list<string>} $job from parseArgs()
     * @param callable(string): ?string $subscriptionOf the name of the subscription a domain belongs to now, null when Plesk does not know it
     */
    public static function targetRefusal(array $job, callable $subscriptionOf): ?string
    {
        if ($job['kind'] === 'adopt') {
            $domain = (string) self::flag($job['cli'], 'domain');

            return $subscriptionOf($domain) === $job['subscription'] ? null : sprintf('%s is not a domain of subscription %s', $domain, $job['subscription']);
        }
        if ($job['kind'] === 'restore-into') {
            $into = (string) self::flag($job['cli'], 'into');
            $domain = substr($into, (int) strrpos($into, '@') + 1);

            return $subscriptionOf($domain) === $job['subscription'] ? null : sprintf('the mailbox %s is not of subscription %s', $into, $job['subscription']);
        }

        return null;
    }

    /**
     * TOO_MANY_DRY_RUNS when a customer starts a removal dry run past
     * MAX_CUSTOMER_DRY_RUNS_PER_HOUR for the subscription, else null. An
     * administrator (`admin` in $job, from archive-job.php) is exempt.
     *
     * @param iterable<mixed>                                          $records every job record (JobStore::records())
     * @param array{kind: string, subscription: string, admin?: bool} $job
     */
    public static function rateRefusal(iterable $records, array $job, int $now): ?string
    {
        if (($job['admin'] ?? false) === true || $job['kind'] !== 'removal-dry-run') {
            return null;
        }

        return self::recentCustomerDryRuns($records, $job['subscription'], $now) >= self::MAX_CUSTOMER_DRY_RUNS_PER_HOUR ? self::TOO_MANY_DRY_RUNS : null;
    }

    /**
     * How many removal dry runs customers started for the subscription in
     * the DRY_RUN_WINDOW seconds before $now. An administrator's do not
     * count, nor do refusals before the job ran (busy, over the limit); a
     * run that failed counts, as it made the core work.
     *
     * @param iterable<mixed> $records
     */
    public static function recentCustomerDryRuns(iterable $records, string $subscription, int $now): int
    {
        $count = 0;
        foreach ($records as $record) {
            if (!is_array($record) || ($record['kind'] ?? null) !== 'removal-dry-run' || ($record['subscription'] ?? null) !== $subscription
                || ($record['by_admin'] ?? false) === true
                || (($record['state'] ?? '') === 'failed' && in_array($record['error'] ?? null, [self::BUSY, self::TOO_MANY_DRY_RUNS], true))) {
                continue;
            }
            $started = is_string($record['started'] ?? null) ? strtotime($record['started']) : false;
            if ($started !== false && $started <= $now && $now - $started < self::DRY_RUN_WINDOW) {
                $count++;
            }
        }

        return $count;
    }

    /**
     * Runs one job to its end and returns its last record.
     *
     * Under the subscription's job lock: writes the record (never over an
     * existing one), asks the core which archive the job is about and
     * refuses one the core records under another subscription, runs the
     * command (recording its process id), writes the outcome, and forgets
     * the cached archive and backup answers of the subscription and the
     * held list (they may have changed). A job refused as busy leaves a
     * failed record and runs nothing.
     *
     * @param array{id: string, kind: string, subscription: string, by: string, cli: list<string>, reason: ?string} $job from parseArgs()
     * @param callable(list<string>, float, ?callable(int): void): array{code: int, stdout: string, stderr: string, timed_out: bool} $core
     *        runs `relical -config <file> <cli>` (Command::parse, Process::capture)
     * A kind of ADMIN_KINDS started by someone who is not an administrator
     * leaves a failed record (ADMIN_ONLY) and runs nothing. An audited kind
     * (AUDITED) opens the panel audit before its core command runs (it is
     * not made when it cannot be audited) and writes one line with the
     * outcome after it. A purge that was made is submitted to Plesk's
     * Action Log (PURGE_EVENT). The core having acted, a line that could
     * not be written or an event that was refused leaves the job done
     * with a `warning` for the status page.
     *
     * @param callable(): int $clock
     * @param ?PanelAudit     $audit where the audited kinds' lines go (AUDITED; required for them)
     * @param ?callable(string, int, array<string, string>, array<string, string>): void $actionLog pm_ActionLog::submit
     * @return array<string, mixed>
     */
    public static function execute(JobStore $jobs, RestoreStore $cache, array $job, callable $core, callable $clock, ?PanelAudit $audit = null, ?callable $actionLog = null): array
    {
        $jobs->ensure();
        $jobs->prune($clock());
        $record = self::running($job, $clock());
        if ($jobs->exists($job['id'])) {
            throw new RuntimeException('a job with this id exists already');
        }
        $lock = $jobs->lock($job['subscription']);
        if ($lock === null) {
            $record = self::failed($record, self::BUSY, $clock());
            $jobs->create($record);

            return $record;
        }
        try {
            // The customer's allowance, counted under the job lock.
            $refusal = self::adminRefusal($job) ?? self::rateRefusal($jobs->records(), $job, $clock());
            if ($refusal !== null) {
                $record = self::failed($record, $refusal, $clock());
                if (!$jobs->create($record)) {
                    throw new RuntimeException('a job with this id exists already');
                }

                return $record;
            }
            if (!$jobs->create($record)) {
                throw new RuntimeException('a job with this id exists already');
            }
            try {
                $record = self::resolve($record, $core, $clock);
                $handle = null;
                if ($record['state'] === 'running' && isset(self::AUDITED[$job['kind']])) {
                    try {
                        if ($audit === null) {
                            throw new RuntimeException('no audit was given');
                        }
                        $handle = $audit->open();
                    } catch (Throwable $e) {
                        $record = self::failed($record, sprintf('the %s could not be audited, so it was not made: ', self::AUDITED_NAMES[$job['kind']]) . $e->getMessage(), $clock());
                    }
                }
                if ($record['state'] === 'running') {
                    $jobs->write($record);
                    try {
                        $result = $core($record['args'], self::JOB_TIMEOUT, static function (int $pid) use (&$record, $jobs): void {
                            $record['pid'] = $pid;
                            $jobs->write($record);
                        });
                        $record = self::finished($record, $result['code'], $result['stdout'], $result['stderr'], $result['timed_out'], $clock());
                    } catch (Throwable $e) {
                        $record = self::failed($record, $e->getMessage(), $clock());
                    }
                }
                if ($handle !== null && $audit !== null) {
                    try {
                        $audit->write($handle, self::auditLine($job, $record));
                    } catch (Throwable $e) {
                        $name = self::AUDITED_NAMES[$job['kind']];
                        if ($record['state'] === 'done') {
                            $record['warning'] = sprintf('The %s was made, but it could not be written to the panel audit: %s', $name, $e->getMessage());
                        } else {
                            $record['error'] = trim(sprintf('%s; the %s could not be written to the panel audit either: %s', $record['error'], $name, $e->getMessage()), '; ');
                        }
                    } finally {
                        fclose($handle);
                    }
                }
                if ($job['kind'] === 'purge' && $record['state'] === 'done' && $actionLog !== null) {
                    try {
                        $actionLog(self::PURGE_EVENT, 0, [], [
                            'archive' => (string) $record['archive'],
                            'domain' => (string) self::flag($record['args'], 'confirm'),
                            'subscription' => $job['subscription'],
                            'actor' => $job['by'],
                            'live_name_ok' => in_array('--live-name-ok', $record['args'], true) ? 'yes' : 'no',
                            'job' => $job['id'],
                        ]);
                    } catch (Throwable $e) {
                        $record['warning'] = trim($record['warning'] . ' The purge was made, but Plesk\'s Action Log refused it: ' . $e->getMessage());
                    }
                }
            } catch (Throwable $e) {
                $record = self::failed($record, $e->getMessage(), $clock());
            }
            $jobs->write($record);
            $cache->clearCache($job['subscription']);
            $cache->clearCache(Paths::SERVER_REPO);
        } finally {
            JobStore::unlock($lock);
        }

        return $record;
    }

    /**
     * What `--result` prints: {"found": false}, or the record and whether
     * its core command waits for an archive lock. A record still marked
     * running whose job lock nobody holds belonged to a process that died;
     * it is reported (not rewritten) as failed.
     *
     * @return array<string, mixed>
     */
    public static function result(JobStore $jobs, string $id, int $now, string $archiveStateDir = Paths::ARCHIVE_STATE_DIR): array
    {
        $record = $jobs->read($id);
        if ($record === null) {
            return ['found' => false];
        }
        if (($record['state'] ?? '') === 'running') {
            $subscription = is_string($record['subscription'] ?? null) ? $record['subscription'] : '';
            try {
                $running = $jobs->isRunning($subscription);
            } catch (InvalidArgumentException $e) {
                $running = false;
            }
            if (!$running) {
                $record = self::failed($record, self::STOPPED, $now);
            }
        }

        return ['found' => true, 'record' => $record, 'waiting' => $jobs->waiting($record, $archiveStateDir)];
    }

    // ----- the screens -----

    /**
     * What to show when `--check` did not accept a start, or null when it
     * answered {"ok": true}; as RestoreRecord::startError.
     *
     * @param array{code: int, data: ?array<mixed>, stdout: string, stderr: string, timed_out: bool} $check from RootScripts::run
     */
    public static function startError(array $check, bool $admin): ?string
    {
        if ($check['code'] === 0 && !$check['timed_out'] && ($check['data']['ok'] ?? null) === true) {
            return null;
        }
        if (in_array($check['data']['error'] ?? null, [self::BUSY, self::TOO_MANY_DRY_RUNS], true)) {
            return $check['data']['error'];
        }
        if (!$admin) {
            return $check['timed_out'] ? self::CANNOT_START : self::REFUSED_START;
        }
        if ($check['timed_out']) {
            $why = 'the server did not finish in time';
        } elseif (is_string($check['data']['error'] ?? null) && $check['data']['error'] !== '') {
            $why = $check['data']['error'];
        } else {
            $lines = array_values(array_filter(array_map('trim', explode("\n", $check['stderr'])), 'strlen'));
            $why = $lines !== [] ? implode('; ', $lines) : sprintf('exit %d', $check['code']);
        }

        return 'The job was not started: ' . $why;
    }

    /**
     * What the status page shows (it refreshes every five seconds while
     * `refresh` is true).
     *
     * @param ?array<mixed> $answer       what `--result` printed (null: no answer)
     * @param ?string       $subscription the viewer's subscription, or null for an administrator, who sees every job; a record of another subscription reads as missing
     * @param string        $startLog     JobStartLog::read() of the job
     * @return array{state: string, kind: string, domain: string, result: ?array<mixed>, error: string, warning: string, refresh: bool}
     *         state: starting, not-started, running, waiting, done, failed or missing;
     *         warning: for an administrator, what went wrong after the core acted (a done job's audit line or Action Log event)
     */
    public static function view(?array $answer, ?string $subscription, string $id, int $now, string $startLog, bool $admin): array
    {
        $view = ['state' => 'missing', 'kind' => '', 'domain' => '', 'result' => null, 'error' => '', 'warning' => '', 'refresh' => false];
        $record = ($answer['found'] ?? null) === true && is_array($answer['record'] ?? null) ? $answer['record'] : null;
        if ($record === null) {
            $startedAt = self::startedAt($id);
            if (($answer['found'] ?? null) === false && $startedAt !== null) {
                $age = $now - $startedAt;
                if ($age >= -JobStartLog::START_WAIT && $age < JobStartLog::START_WAIT) {
                    $view['state'] = 'starting';
                    $view['refresh'] = true;
                } elseif ($age >= JobStartLog::START_WAIT && $age <= JobStore::MAX_AGE) {
                    $view['state'] = 'not-started';
                    $view['error'] = $admin
                        ? self::NOT_STARTED . ($startLog !== '' ? ': ' . $startLog : '.')
                        : self::CANNOT_START;
                }
            }

            return $view;
        }
        if (($record['id'] ?? null) !== $id || ($subscription !== null && ($record['subscription'] ?? null) !== $subscription)) {
            return $view;
        }
        $view['kind'] = is_string($record['kind'] ?? null) ? $record['kind'] : '';
        $view['domain'] = is_string($record['domain'] ?? null) ? $record['domain'] : '';
        $state = $record['state'] ?? '';
        if ($state === 'running') {
            $view['state'] = ($answer['waiting'] ?? false) === true ? 'waiting' : 'running';
            $view['error'] = $view['state'] === 'waiting' ? self::WAITING : '';
            $view['refresh'] = true;

            return $view;
        }
        if ($state === 'done') {
            $view['state'] = 'done';
            $view['result'] = is_array($record['result'] ?? null) ? $record['result'] : null;
            $view['warning'] = $admin && is_string($record['warning'] ?? null) ? $record['warning'] : '';

            return $view;
        }
        $view['state'] = 'failed';
        $error = is_string($record['error'] ?? null) ? $record['error'] : '';
        $view['error'] = $admin || in_array($error, self::CUSTOMER_SAFE, true) ? $error : self::FAILED;
        if ($admin) {
            $view['result'] = is_array($record['result'] ?? null) ? $record['result'] : null;
        }

        return $view;
    }

    // ----- helpers -----

    /**
     * Which archive the job is about, from the core's archive-status (it
     * reads the index only), and a refusal when the core records that
     * archive under another subscription than the job's. An adoption names
     * two archives' domains; its archive is the held one it names. A
     * restore into a mailbox runs under the target's subscription, which
     * an archive held elsewhere is never recorded under. When
     * the core cannot say (no archive yet, a core without the command),
     * the job runs with the archive unknown.
     *
     * @param array<string, mixed> $record
     * @param callable(list<string>, float, ?callable(int): void): array{code: int, stdout: string, stderr: string, timed_out: bool} $core
     * @param callable(): int $clock
     * @return array<string, mixed>
     */
    private static function resolve(array $record, callable $core, callable $clock): array
    {
        if ($record['kind'] === 'adopt' || $record['kind'] === 'restore-into') {
            return $record;
        }
        if (is_string($record['archive'])) {
            $ask = ['archive-status', '--archive', $record['archive']];
        } elseif (is_string($record['domain'])) {
            $ask = ['archive-status', '--domain', $record['domain']];
        } else {
            return $record;
        }
        $status = $core($ask, self::STATUS_TIMEOUT, null);
        $data = json_decode(trim($status['stdout']), true);
        if ($status['code'] !== 0 || $status['timed_out'] || !is_array($data) || !is_string($data['archive'] ?? null)) {
            return $record;
        }
        try {
            $archive = Command::archiveId($data['archive']);
        } catch (InvalidArgumentException $e) {
            return $record;
        }
        if (is_string($record['archive']) && $record['archive'] !== $archive) {
            return self::failed($record, 'the core answered for another archive; nothing was done', $clock());
        }
        $owner = $data['subscription']['name'] ?? null;
        if ($owner !== null && $owner !== $record['subscription']) {
            $named = is_string($owner) && CoreRules::validDomain($owner) ? 'subscription ' . $owner : 'another subscription';

            return self::failed($record, sprintf('the archive %s is recorded under %s, not %s; nothing was done', $archive, $named, $record['subscription']), $clock());
        }
        $record['archive'] = $archive;

        return $record;
    }

    /**
     * The panel audit line of an audited kind (the fields of a settings
     * write, design 6.5): an acknowledgement's reason; an adoption's
     * target domain and, when it crosses accounts, the previous account's
     * login as typed; a restore's source mailbox and target; a purge's
     * typed name and second tick. The job's subscription is the one that
     * receives the archive or the mail (a purge's: the archive's last).
     *
     * @param array{id: string, kind: string, subscription: string, by: string, reason: ?string} $job
     * @param array<string, mixed>                                                               $record
     * @return array<string, mixed>
     */
    private static function auditLine(array $job, array $record): array
    {
        $cli = $record['args'];
        $has = static fn (string $name): bool => in_array('--' . $name, $cli, true);
        $after = match ($job['kind']) {
            'ack' => ['archive' => $record['archive'], 'alarm' => self::flag($cli, 'alarm'), 'reason' => $job['reason']],
            'adopt' => ['archive' => $record['archive'], 'domain' => self::flag($cli, 'domain'), 'other_account' => $has('other-account-ok'), 'previous_account' => self::flag($cli, 'confirm-account')],
            'restore-into' => ['archive' => $record['archive'], 'from' => self::flag($cli, 'from'), 'into' => self::flag($cli, 'into'), 'other_account' => $has('other-account-ok'), 'previous_account' => self::flag($cli, 'confirm-account'), 'ignore_quota' => $has('ignore-quota')],
            default => ['archive' => $record['archive'], 'confirm' => self::flag($cli, 'confirm'), 'live_name_ok' => $has('live-name-ok')],
        };

        return [
            'actor' => $job['by'],
            'kind' => self::AUDITED[$job['kind']],
            'subscription' => ['id' => null, 'name' => $job['subscription']],
            'domain' => $job['kind'] === 'adopt' ? self::flag($cli, 'domain') : null,
            'before' => null,
            'after' => $after,
            'request' => $job['id'],
            'source_address' => null,
            'result' => $record['state'] === 'done' ? 'ok' : 'failed: ' . $record['error'],
        ];
    }

    /** @param list<string> $cli */
    private static function flag(array $cli, string $name): ?string
    {
        $at = array_search('--' . $name, $cli, true);

        return $at === false || !isset($cli[$at + 1]) ? null : $cli[$at + 1];
    }

    /** The core's own error: `error` of an answer, or of the first failed result of a list. */
    private static function coreError(mixed $data): string
    {
        if (!is_array($data)) {
            return '';
        }
        if (is_string($data['error'] ?? null) && $data['error'] !== '') {
            return $data['error'];
        }
        if (array_is_list($data)) {
            foreach ($data as $result) {
                if (is_array($result) && ($result['ok'] ?? null) === false && is_string($result['error'] ?? null) && $result['error'] !== '') {
                    return $result['error'];
                }
            }
        }

        return '';
    }
}
