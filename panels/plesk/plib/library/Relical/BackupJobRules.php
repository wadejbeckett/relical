<?php

declare(strict_types=1);

namespace Noiz\Relical;

use InvalidArgumentException;

/**
 * One backup job record (GENERIC-JOB section 1; MODEL 4.2 "Jobs"), kept by
 * BackupJobStore as root in `/etc/relical/jobs/<id>.json`, and the rules a
 * job is refused by at Save (GENERIC-JOB 2.6), each with the words shown
 * under its field.
 *
 * Pure. A record holds every field of the generic job as the core's
 * configuration names it (contract 0.4.0, "Jobs in the configuration"),
 * so a later slice adds values, not keys; this version builds what slices
 * 1 to 3 build and refuses every other value: Name, Back up (the whole
 * subscription, or only these parts: Website files with Leave out log
 * files, Databases, Mail), Destination, Runs (every 1, 2, 3, 4, 6, 8 or
 * 12 hours at a minute, daily, weekly or monthly at a time), Keep (the
 * Keep table or Keep everything) and On or off; Covers is the whole
 * server and the backup type Incremental, each the only choice built.
 * Any number of jobs may be saved. What a saved job may change is
 * changeable(): its name, Runs, Leave out log files (with Website files)
 * and On or off; its Back up, Destination and Keep stay as saved until a
 * later slice says what a change does to the copies already stored
 * (WORKING-MODEL rules 21 and 29).
 *
 * `whole_subscription` (slice 3) is written right after `name` and only
 * when true; a record without it reads false, so every record releases 1
 * to 3 wrote reads and writes back byte for byte. It never reaches the
 * configuration: a whole-subscription job's entry lists every part this
 * version builds (BUILT_SOURCES), so a part a later version builds joins
 * the job without a change of its record (rule 22).
 *
 * Besides the job's fields a record keeps `runs_since`, the time from
 * which its Runs count (set to the present on add, on Turn on and when a
 * save changes the Runs, so no run from before is ever due), and
 * `turned_off`, the time of the Turn off while the job is off. A record
 * slice 1 wrote has neither: it reads as `runs_since` and `turned_off`
 * null, gains `turned_off` at its next save and `runs_since` only when its
 * Runs are first set.
 */
final class BackupJobRules
{
    /** A job id as the core takes it (config.ValidJobID). */
    public const ID = '/^j[a-z0-9-]{1,31}$/D';

    /** The ids this extension gives: j1, j2, ... */
    public const GENERATED_ID = '/^j[1-9][0-9]{0,8}$/D';

    // The refusals, word for word (GENERIC-JOB 2.6; CONTENT s-job-add).
    public const NAME_EMPTY = 'Give the job a name.';
    public const NOTHING_TICKED = 'Tick at least one part.';
    public const NO_DESTINATION = 'Choose a destination.';
    public const KEEP_ZERO = 'Keep at least one copy: set one count above 0.';
    public const KEEP_RANGE = 'Use a whole number from 0 to 999.';
    /**
     * The core's own limit on a name (config.Job). "<" and ">" are refused
     * as in a destination's name, so the name is safe in the page title
     * whether Plesk escapes it or not.
     */
    public const NAME_BAD = 'Use at most 100 characters, without control characters, "<" or ">".';

    public const NAME_MAX = 100;
    public const KEEP_MAX = 999;

    /** Every data source of the generic job, in the order a run takes them. */
    public const SOURCES = ['files', 'db', 'mail', 'panel-config', 'server-settings', 'extra-folders'];
    /** The data sources this version builds, in run order: Website files, Databases and Mail. */
    public const BUILT_SOURCES = ['files', 'db', 'mail'];

    public const KEEP_KEYS = ['hourly', 'daily', 'weekly', 'monthly', 'last'];
    /** The Keep table's defaults (decisions 040, 041). */
    public const DEFAULT_KEEP = ['hourly' => 0, 'daily' => 14, 'weekly' => 8, 'monthly' => 12, 'last' => 0];

    /** The Keep payload's keys: the five counts and Keep everything. */
    public const KEEP_PAYLOAD_KEYS = ['hourly', 'daily', 'weekly', 'monthly', 'last', 'everything'];

    /**
     * Runs's keys in the core's order (config.Runs): which form, then the
     * values the forms use; a key its form does not use is 0 or "".
     */
    public const RUNS_KEYS = ['every', 'hours', 'minute', 'at', 'weekday', 'month_day'];
    /** The forms of Runs, in the order of the Runs select. */
    public const RUNS_FORMS = ['hours', 'daily', 'weekly', 'monthly'];
    /** Every N hours: the N offered (each divides a day). */
    public const RUNS_HOURS = [1, 2, 3, 4, 6, 8, 12];
    /** Weekly: the days offered, Monday first. */
    public const RUNS_WEEKDAYS = ['monday', 'tuesday', 'wednesday', 'thursday', 'friday', 'saturday', 'sunday'];
    /** Monthly: day 1 to 28, or the last day of the month. */
    public const RUNS_LAST_DAY = 'last';
    public const RUNS_MAX_MONTH_DAY = 28;
    /** The Runs of a blank job (GENERIC-JOB field 6): daily at 01:00. */
    public const DEFAULT_RUNS = ['every' => 'daily', 'hours' => 0, 'minute' => 0, 'at' => '01:00', 'weekday' => '', 'month_day' => ''];

    /** The Add job form's fields, in its order: the keys of add's payload and of a refusal. */
    public const FIELDS = ['name', 'whole_subscription', 'sources', 'leave_out_logs', 'destination', 'runs', 'keep'];

    /** Set's payload: the revision the page was built from, the name, the Runs and Leave out log files. */
    public const SET_FIELDS = ['rev', 'name', 'runs', 'leave_out_logs'];

    /** The longest payload the screens send (it crosses mod_wrapper as one argument). */
    public const PAYLOAD_MAX = 4096;

    /** A job's keys in the configuration, in the order the core's fixture writes them. */
    public const CONFIG_KEYS = [
        'id', 'name', 'sources', 'leave_out_logs', 'leave_out', 'extra_folders', 'mailbox_cleanup',
        'covers', 'except', 'backup_type', 'destination', 'runs', 'runs_since', 'keep', 'warn_hours',
        'customers_may_restore', 'notify', 'enabled',
    ];

    /**
     * The fields this version does not build, with the one value each
     * takes (the core refuses any other).
     */
    private const NOT_BUILT = [
        'leave_out' => [],
        'extra_folders' => [],
        'mailbox_cleanup' => null,
        'covers' => ['kind' => 'server', 'items' => []],
        'except' => [],
        'backup_type' => 'incremental',
        'warn_hours' => 0,
        'customers_may_restore' => false,
        'notify' => '',
    ];

    /**
     * A record's keys, in the order a file is written. `turned_off` and
     * `whole_subscription` are the record's own and never reach the
     * configuration; `runs_since` is written only once it is set,
     * `whole_subscription` only when true.
     */
    private const KEYS = [
        'id', 'rev', 'name', 'whole_subscription', 'sources', 'leave_out_logs', 'leave_out', 'extra_folders', 'mailbox_cleanup',
        'covers', 'except', 'backup_type', 'destination', 'runs', 'runs_since', 'keep', 'warn_hours',
        'customers_may_restore', 'notify', 'enabled', 'turned_off', 'created', 'changed', 'changed_by',
    ];

    /** The keys a record may leave out: slice 1 wrote neither of the first two, releases 1 to 3 never the third. */
    private const KEYS_OPTIONAL = ['runs_since', 'turned_off', 'whole_subscription'];

    /** @throws InvalidArgumentException when $id is not a job id this extension gives */
    public static function id(string $id): string
    {
        if (preg_match(self::GENERATED_ID, $id) !== 1) {
            throw new InvalidArgumentException('a job id is j followed by a number (j1, j2, ...)');
        }

        return $id;
    }

    /**
     * Each refused field of the Add job form and the message shown under
     * it, in the form's order; empty when the job can be saved.
     * $destinations are the ids of the destination records a job may write
     * to. A value no screen offers (a data source not built, a value of the
     * wrong type) is not a refusal under a field but a refused payload.
     *
     * Runs is never refused under its field: the form offers only the
     * values it takes, so a Runs the core would refuse is a refused payload
     * (runs()). With Keep everything the five counts are not read.
     *
     * @param array{name: mixed, whole_subscription: mixed, sources: mixed, leave_out_logs: mixed, destination: mixed, keep: mixed} $input
     * @param list<string> $destinations
     * @return array<string, string> field => message
     * @throws InvalidArgumentException for a value no screen offers
     */
    public static function errors(array $input, array $destinations): array
    {
        $errors = [];
        $name = self::nameError($input['name'] ?? null);
        if ($name !== null) {
            $errors['name'] = $name;
        }
        // Add's payload always holds whole_subscription (addPayload());
        // values built by the code itself may leave it out: false.
        self::bool($input['whole_subscription'] ?? false, 'whole_subscription');
        if (self::sources($input['sources'] ?? null) === []) {
            $errors['sources'] = self::NOTHING_TICKED;
        }
        self::bool($input['leave_out_logs'] ?? null, 'leave_out_logs');
        $destination = $input['destination'] ?? null;
        if (!is_string($destination) || !in_array($destination, $destinations, true)) {
            $errors['destination'] = self::NO_DESTINATION;
        }
        $keep = $input['keep'] ?? null;
        $error = self::everything($keep) ? null : self::keepError(is_array($keep) ? array_diff_key($keep, ['everything' => true]) : $keep);
        if ($error !== null) {
            $errors['keep'] = $error;
        }

        return $errors;
    }

    /**
     * The form's values, checked: name (trimmed), whole_subscription,
     * sources (in run order),
     * leave_out_logs, destination, runs (runs()) and keep (five whole
     * numbers and everything; with Keep everything the five counts are 0
     * whatever was posted).
     *
     * @param array<string, mixed> $input
     * @param list<string>         $destinations
     * @return array{name: string, whole_subscription: bool, sources: list<string>, leave_out_logs: bool, destination: string, runs: array<string, int|string>, keep: array{hourly: int, daily: int, weekly: int, monthly: int, last: int, everything: bool}}
     * @throws BackupJobRefused when a field is refused
     * @throws InvalidArgumentException for a Runs no screen offers
     */
    public static function values(array $input, array $destinations): array
    {
        $errors = self::errors($input, $destinations);
        if ($errors !== []) {
            throw new BackupJobRefused($errors);
        }

        return [
            'name' => trim((string) $input['name']),
            'whole_subscription' => ($input['whole_subscription'] ?? false) === true,
            'sources' => self::sources($input['sources']),
            'leave_out_logs' => (bool) $input['leave_out_logs'],
            'destination' => (string) $input['destination'],
            'runs' => self::runs($input['runs'] ?? null),
            'keep' => self::keep($input['keep']),
        ];
    }

    /**
     * Add's payload: `{"name", "whole_subscription", "sources",
     * "leave_out_logs", "destination", "runs": {"every", "hours", "minute",
     * "at", "weekday", "month_day"}, "keep": {"hourly", "daily", "weekly",
     * "monthly", "last", "everything"}}`, exactly these keys;
     * `whole_subscription` is true or false. Runs must be one the form offers
     * (runs()). The counts may be whole numbers or the digits the form
     * posts; anything else in them is refused under Keep, not here, and
     * with `everything` true they are not read.
     *
     * @return array{name: mixed, whole_subscription: bool, sources: mixed, leave_out_logs: mixed, destination: mixed, runs: array<string, int|string>, keep: mixed}
     */
    public static function addPayload(string $json): array
    {
        $f = StrictJson::fields(StrictJson::object(self::payloadText($json), 'the job'), self::FIELDS, 'the job');
        $f['keep'] = StrictJson::fields($f['keep'], self::KEEP_PAYLOAD_KEYS, 'keep');
        self::bool($f['keep']['everything'], 'keep everything');
        if (!is_string($f['name']) || !is_string($f['destination'])) {
            throw new InvalidArgumentException('the job\'s name and destination must be strings');
        }
        self::bool($f['whole_subscription'], 'whole_subscription');
        self::sources($f['sources']);
        self::bool($f['leave_out_logs'], 'leave_out_logs');
        $f['runs'] = self::runs(self::runsObject($f['runs']));

        /** @var array{name: mixed, whole_subscription: bool, sources: mixed, leave_out_logs: mixed, destination: mixed, runs: array<string, int|string>, keep: mixed} $f */
        return $f;
    }

    /**
     * Set's payload: `{"rev", "name", "runs", "leave_out_logs"}`, the
     * revision the page was built from, the name, the Runs (as in add's
     * payload, or null for a job slice 1 saved without Runs, which keeps
     * it so: see changed()) and Leave out log files (true or false; for a
     * job without Website files it must be the saved value). Nothing else
     * of a saved job changes in this version (changeable()).
     *
     * @return array{rev: int, name: mixed, runs: ?array<string, int|string>, leave_out_logs: bool}
     */
    public static function setPayload(string $json): array
    {
        $f = StrictJson::fields(StrictJson::object(self::payloadText($json), 'the job'), self::SET_FIELDS, 'the job');
        if (!is_string($f['name'])) {
            throw new InvalidArgumentException('the job\'s name must be a string');
        }

        return [
            'rev' => self::rev($f['rev']),
            'name' => $f['name'],
            'runs' => $f['runs'] === null ? null : self::runs(self::runsObject($f['runs'])),
            'leave_out_logs' => self::bool($f['leave_out_logs'], 'leave_out_logs'),
        ];
    }

    /**
     * Turn off's and Turn on's payload: `{"rev"}`, the revision the page
     * was built from.
     */
    public static function revPayload(string $json): int
    {
        return self::rev(StrictJson::fields(StrictJson::object(self::payloadText($json), 'the job'), ['rev'], 'the job')['rev']);
    }

    /**
     * A new record from checked values (values()), on and counting its
     * Runs from $now. Duplicate is an add like any other.
     *
     * @param array{name: string, whole_subscription: bool, sources: list<string>, leave_out_logs: bool, destination: string, runs: array<string, int|string>, keep: array<string, int|bool>} $values
     * @return array<string, mixed>
     */
    public static function create(string $id, array $values, string $actor, string $now): array
    {
        $record = [];
        foreach (self::KEYS as $key) {
            $record[$key] = match ($key) {
                'id' => self::id($id),
                'rev' => 1,
                'name', 'whole_subscription', 'sources', 'leave_out_logs', 'destination' => $values[$key],
                'runs' => self::runs($values['runs']),
                'runs_since', 'created', 'changed' => $now,
                'keep' => self::keep($values['keep']),
                'enabled' => true,
                'turned_off' => null,
                'changed_by' => $actor,
                default => self::NOT_BUILT[$key],
            };
        }

        return $record;
    }

    /**
     * What a saved job may change, in the order of its page: the name, the
     * Runs, Leave out log files (only for a job that backs up Website
     * files: the whole subscription, or files among its parts) and On or
     * off (Turn off, Turn on). Back up, Subscriptions, Except, Destination
     * and Keep are not among them (WORKING-MODEL rules 21 and 29): a change
     * there would leave earlier backups outside the job's Keep.
     *
     * @param array<string, mixed> $record
     * @return list<string>
     */
    public static function changeable(array $record): array
    {
        $files = ($record['whole_subscription'] ?? false) === true || in_array('files', (array) ($record['sources'] ?? []), true);

        return $files ? ['name', 'runs', 'leave_out_logs', 'enabled'] : ['name', 'runs', 'enabled'];
    }

    /**
     * The record with a new name, Runs and Leave out log files, one
     * revision on: only what changeable() names. `runs_since` moves to
     * $now only when the Runs differ from the saved Runs, so a save that
     * changes only the name keeps every due time. Runs null is taken only
     * for a job saved without Runs (slice 1), which keeps it. For a job
     * without Website files Leave out log files must be the saved value.
     *
     * @param array<string, mixed>            $record
     * @param ?array<string, int|string>      $runs   setPayload()'s runs
     * @return array<string, mixed>
     * @throws BackupJobRefused when the name is refused
     * @throws InvalidArgumentException when Runs would be taken away or a
     *                                  value changeable() does not name differs
     */
    public static function changed(array $record, mixed $name, ?array $runs, bool $leaveOutLogs, string $actor, string $now): array
    {
        $error = self::nameError($name);
        if ($error !== null) {
            throw new BackupJobRefused(['name' => $error]);
        }
        if (!in_array('leave_out_logs', self::changeable($record), true) && $leaveOutLogs !== $record['leave_out_logs']) {
            throw new InvalidArgumentException(sprintf('job %s backs up no Website files, so leave_out_logs must stay as saved', $record['id']));
        }
        if ($runs === null && $record['runs'] !== null) {
            throw new InvalidArgumentException(sprintf('job %s runs on its Runs; a save cannot take them away', $record['id']));
        }
        $runs = $runs === null ? null : self::runs($runs);

        return array_replace($record, [
            'rev' => $record['rev'] + 1,
            'name' => trim((string) $name),
            'runs' => $runs,
            'runs_since' => $runs === $record['runs'] ? $record['runs_since'] : $now,
            'leave_out_logs' => $leaveOutLogs,
            'turned_off' => $record['turned_off'] ?? null,
            'changed' => $now,
            'changed_by' => $actor,
        ]);
    }

    /**
     * The record turned off (Turn off) or on (Turn on), one revision on.
     * Turn off sets `enabled` false and `turned_off` to $now; Turn on sets
     * `enabled` true, `turned_off` null and, for a job with Runs,
     * `runs_since` to $now, so no run missed while it was off is made up.
     * Nothing else changes. A job already off (on) is refused.
     *
     * @param array<string, mixed> $record
     * @return array<string, mixed>
     * @throws InvalidArgumentException when the job is already so
     */
    public static function switched(array $record, bool $on, string $actor, string $now): array
    {
        if ($record['enabled'] === $on) {
            throw new InvalidArgumentException(sprintf('job %s is already %s', $record['id'], $on ? 'on' : 'off'));
        }
        $change = ['rev' => $record['rev'] + 1, 'enabled' => $on, 'turned_off' => $on ? null : $now, 'changed' => $now, 'changed_by' => $actor];
        if ($on && $record['runs'] !== null) {
            $change['runs_since'] = $now;
        }

        return array_replace($record, $change);
    }

    /**
     * The job's entry in the configuration's `jobs` (contract 0.4.0): the
     * record without its revision, `turned_off`, `whole_subscription` and
     * times, checked again. `runs_since` is left out while it is not set
     * (a job slice 1 saved), so such a job renders exactly as slice 1
     * rendered it. A whole-subscription job's `sources` are BUILT_SOURCES.
     *
     * @param array<string, mixed> $record
     * @return array<string, mixed>
     */
    public static function configEntry(array $record): array
    {
        $record = self::checked($record);
        $out = [];
        foreach (self::CONFIG_KEYS as $key) {
            if ($key === 'runs_since' && $record[$key] === null) {
                continue;
            }
            $out[$key] = $record[$key];
        }
        if ($record['whole_subscription']) {
            $out['sources'] = self::BUILT_SOURCES;
        }

        return $out;
    }

    /**
     * The record file's text: every key of the record, `runs_since` only
     * once it is set, `whole_subscription` only when true.
     *
     * @param array<string, mixed> $record
     */
    public static function encode(array $record): string
    {
        $file = [];
        foreach (self::KEYS as $key) {
            if ($key === 'runs_since' && ($record[$key] ?? null) === null) {
                continue;
            }
            if ($key === 'whole_subscription' && ($record[$key] ?? false) !== true) {
                continue;
            }
            $file[$key] = array_key_exists($key, $record) ? $record[$key] : null;
        }

        return json_encode($file, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . "\n";
    }

    /**
     * A record file, read as strictly as it is written: exactly the keys,
     * each of its type, every value one this version builds. Two shapes
     * are written: a record slice 1 wrote (Runs null, neither `runs_since`
     * nor `turned_off`), which reads with both null, and a record this
     * version writes (`turned_off` always, `runs_since` once it is set,
     * which it is whenever the job has Runs). `whole_subscription` is
     * written only when true and reads false when it is not there.
     *
     * @return array<string, mixed>
     * @throws InvalidArgumentException naming what is wrong
     */
    public static function decode(string $json, string $id): array
    {
        $object = StrictJson::object($json, 'the job record');
        $have = get_object_vars($object);
        $since = array_key_exists('runs_since', $have);
        $off = array_key_exists('turned_off', $have);
        $keys = array_values(array_filter(
            self::KEYS,
            static fn (string $key): bool => !in_array($key, self::KEYS_OPTIONAL, true) || array_key_exists($key, $have)
        ));
        $f = StrictJson::fields($object, $keys, 'the job record');
        if (array_key_exists('whole_subscription', $f) && $f['whole_subscription'] !== true) {
            throw new InvalidArgumentException('the job record writes whole_subscription only when it is true');
        }
        $f += ['runs_since' => null, 'turned_off' => null, 'whole_subscription' => false];
        if ($f['id'] !== $id) {
            throw new InvalidArgumentException(sprintf('the job record is not the record of %s', $id));
        }
        if (!$off && ($since || $f['runs'] !== null)) {
            throw new InvalidArgumentException('the job record misses turned_off');
        }
        if ($f['runs'] !== null && !$since) {
            throw new InvalidArgumentException('the job record has Runs, so it needs runs_since');
        }
        if ($since && $f['runs_since'] === null) {
            throw new InvalidArgumentException('the job record writes runs_since only once it is set');
        }
        $covers = StrictJson::fields($f['covers'], ['kind', 'items'], 'covers');
        $f['covers'] = ['kind' => $covers['kind'], 'items' => $covers['items']];
        $f['keep'] = StrictJson::fields($f['keep'], self::KEEP_PAYLOAD_KEYS, 'keep');
        if ($f['runs'] !== null) {
            $f['runs'] = StrictJson::fields($f['runs'], self::RUNS_KEYS, 'runs');
        }
        if ($f['runs_since'] !== null) {
            $f['runs_since'] = StrictJson::time($f['runs_since'], 'runs_since');
        }
        if ($f['turned_off'] !== null) {
            $f['turned_off'] = StrictJson::time($f['turned_off'], 'turned_off');
        }
        StrictJson::int($f['rev'], 1, PHP_INT_MAX, 'rev');
        $f['created'] = StrictJson::time($f['created'], 'created');
        $f['changed'] = StrictJson::time($f['changed'], 'changed');
        $f['changed_by'] = Command::actor(is_string($f['changed_by']) ? $f['changed_by'] : '');
        $record = [];
        foreach (self::KEYS as $key) {
            $record[$key] = $f[$key];
        }

        return self::checked($record);
    }

    // ----- one field -----

    /**
     * Every value of a record checked: the form's fields by their rules
     * (a destination by its id only: whether it exists is the
     * configuration's check) and every field not built at its one value.
     *
     * @param array<string, mixed> $record
     * @return array<string, mixed>
     */
    private static function checked(array $record): array
    {
        if (!is_string($record['id'] ?? null) || preg_match(self::ID, $record['id']) !== 1) {
            throw new InvalidArgumentException('the job id must be "j" and 1 to 31 of a-z, 0-9 and "-"');
        }
        $name = $record['name'] ?? null;
        if (self::nameError($name) !== null || $name !== trim((string) $name)) {
            throw new InvalidArgumentException(sprintf('the name of job %s is not a name the form gives', $record['id']));
        }
        self::bool($record['whole_subscription'] ?? null, 'whole_subscription');
        $sources = self::sources($record['sources'] ?? null);
        if ($sources === [] || $sources !== $record['sources']) {
            throw new InvalidArgumentException(sprintf('the sources of job %s must be Website files, Databases and Mail, at least one, in that order', $record['id']));
        }
        self::bool($record['leave_out_logs'] ?? null, 'leave_out_logs');
        DestinationRecord::id(is_string($record['destination'] ?? null) ? $record['destination'] : '');
        $keep = $record['keep'] ?? null;
        if (!is_array($keep) || array_keys($keep) !== self::KEEP_PAYLOAD_KEYS || !is_bool($keep['everything'])) {
            throw new InvalidArgumentException(sprintf('the Keep of job %s must be the five counts and everything', $record['id']));
        }
        foreach (self::KEEP_KEYS as $key) {
            if (!is_int($keep[$key])) {
                throw new InvalidArgumentException(sprintf('keep %s of job %s must be a whole number', $key, $record['id']));
            }
            if ($keep['everything'] && $keep[$key] !== 0) {
                throw new InvalidArgumentException(sprintf('job %s keeps everything, so keep %s must be 0', $record['id'], $key));
            }
        }
        if (!$keep['everything'] && self::keepError(array_diff_key($keep, ['everything' => true])) !== null) {
            throw new InvalidArgumentException(sprintf('the Keep table of job %s must be five whole numbers from 0 to 999, one above 0', $record['id']));
        }
        $runs = $record['runs'] ?? null;
        if ($runs !== null && (!is_array($runs) || self::runs($runs) !== $runs)) {
            throw new InvalidArgumentException(sprintf('the Runs of job %s are not Runs the form gives', $record['id']));
        }
        $since = $record['runs_since'] ?? null;
        if ($since !== null) {
            StrictJson::time($since, 'runs_since');
        } elseif ($runs !== null) {
            throw new InvalidArgumentException(sprintf('job %s has Runs, so it needs runs_since', $record['id']));
        }
        $enabled = self::bool($record['enabled'] ?? null, 'enabled');
        $off = $record['turned_off'] ?? null;
        if ($off !== null) {
            StrictJson::time($off, 'turned_off');
        }
        if ($enabled !== ($off === null)) {
            throw new InvalidArgumentException(sprintf('job %s must have turned_off exactly while it is off', $record['id']));
        }
        foreach (self::NOT_BUILT as $key => $value) {
            if (!array_key_exists($key, $record) || $record[$key] !== $value) {
                throw new InvalidArgumentException(sprintf('%s of job %s is not built in this version', $key, $record['id']));
            }
        }

        return $record;
    }

    private static function nameError(mixed $value): ?string
    {
        $name = is_string($value) ? trim($value) : '';
        if ($name === '') {
            return self::NAME_EMPTY;
        }
        if (preg_match('//u', $name) !== 1 || preg_match('/[\p{Cc}<>]/u', $name) === 1 || mb_strlen($name, 'UTF-8') > self::NAME_MAX) {
            return self::NAME_BAD;
        }

        return null;
    }

    /**
     * The ticked data sources in run order; a source this version does not
     * build, or a value that is not one, is refused.
     *
     * @return list<string>
     */
    private static function sources(mixed $value): array
    {
        $sources = StrictJson::subset($value, self::SOURCES, 'sources');
        $notBuilt = array_values(array_diff($sources, self::BUILT_SOURCES));
        if ($notBuilt !== []) {
            throw new InvalidArgumentException(sprintf('the data source %s is not built in this version', $notBuilt[0]));
        }

        return array_values(array_intersect(self::SOURCES, $sources));
    }

    private static function bool(mixed $value, string $where): bool
    {
        return StrictJson::bool($value, $where);
    }

    /** The message under Keep, or null when the five counts are good. */
    private static function keepError(mixed $keep): ?string
    {
        if (!is_array($keep) || array_keys($keep) !== self::KEEP_KEYS) {
            return self::KEEP_RANGE;
        }
        $sum = 0;
        foreach (self::KEEP_KEYS as $key) {
            $count = self::count($keep[$key]);
            if ($count === null) {
                return self::KEEP_RANGE;
            }
            $sum += $count;
        }

        return $sum === 0 ? self::KEEP_ZERO : null;
    }

    /** Whether a posted Keep is Keep everything. */
    private static function everything(mixed $keep): bool
    {
        return is_array($keep) && ($keep['everything'] ?? false) === true;
    }

    /**
     * The Keep as stored: the five counts and everything. With Keep
     * everything the counts are 0 whatever was posted, so a record never
     * means both a Keep table and Keep everything.
     *
     * @param array<string, mixed> $keep checked by errors()
     * @return array{hourly: int, daily: int, weekly: int, monthly: int, last: int, everything: bool}
     */
    private static function keep(array $keep): array
    {
        $everything = self::everything($keep);
        $out = [];
        foreach (self::KEEP_KEYS as $key) {
            $out[$key] = $everything ? 0 : (int) self::count($keep[$key]);
        }
        $out['everything'] = $everything;

        /** @var array{hourly: int, daily: int, weekly: int, monthly: int, last: int, everything: bool} $out */
        return $out;
    }

    /**
     * Runs as the core takes it (config.Runs, contract 0.4.0 "Runs in the
     * configuration"), with its keys put in the core's order: exactly
     * RUNS_KEYS, one of the forms with its values as the form offers them
     * and every key the form does not use at 0 or "". Anything else is a
     * value no screen offers.
     *
     * @return array{every: string, hours: int, minute: int, at: string, weekday: string, month_day: string}
     * @throws InvalidArgumentException naming what is wrong
     */
    public static function runs(mixed $runs): array
    {
        $keys = is_array($runs) ? array_map('strval', array_keys($runs)) : [];
        sort($keys);
        $want = self::RUNS_KEYS;
        sort($want);
        if ($keys !== $want) {
            throw new InvalidArgumentException('runs must be {"every", "hours", "minute", "at", "weekday", "month_day"}');
        }
        $runs = array_merge(array_flip(self::RUNS_KEYS), $runs);
        $every = $runs['every'];
        if (!is_string($every) || !in_array($every, self::RUNS_FORMS, true)) {
            throw new InvalidArgumentException('runs every must be one of ' . implode(', ', self::RUNS_FORMS));
        }
        $uses = [
            'hours' => $every === 'hours',
            'minute' => $every === 'hours',
            'at' => $every !== 'hours',
            'weekday' => $every === 'weekly',
            'month_day' => $every === 'monthly',
        ];
        $zero = ['hours' => 0, 'minute' => 0, 'at' => '', 'weekday' => '', 'month_day' => ''];
        foreach ($uses as $key => $used) {
            $value = $runs[$key];
            if (!$used) {
                if ($value !== $zero[$key]) {
                    throw new InvalidArgumentException(sprintf('runs %s must be %s when runs every is %s', $key, $zero[$key] === 0 ? '0' : '""', $every));
                }
                continue;
            }
            $ok = match ($key) {
                'hours' => is_int($value) && in_array($value, self::RUNS_HOURS, true),
                'minute' => is_int($value) && $value >= 0 && $value <= 59,
                'at' => is_string($value) && preg_match('/^([01][0-9]|2[0-3]):[0-5][0-9]$/D', $value) === 1,
                'weekday' => is_string($value) && in_array($value, self::RUNS_WEEKDAYS, true),
                'month_day' => is_string($value) && ($value === self::RUNS_LAST_DAY
                    || (preg_match('/^[1-9][0-9]?$/D', $value) === 1 && (int) $value <= self::RUNS_MAX_MONTH_DAY)),
            };
            if (!$ok) {
                throw new InvalidArgumentException(sprintf('runs %s is not a value the form offers', $key));
            }
        }

        /** @var array{every: string, hours: int, minute: int, at: string, weekday: string, month_day: string} $runs */
        return $runs;
    }

    /**
     * A payload's runs object as an array in the order of its keys.
     *
     * @return array<string, mixed>
     */
    private static function runsObject(mixed $runs): array
    {
        if (!$runs instanceof \stdClass) {
            throw new InvalidArgumentException('runs must be an object');
        }

        return get_object_vars($runs);
    }

    private static function rev(mixed $rev): int
    {
        return StrictJson::int($rev, 1, PHP_INT_MAX, 'rev');
    }

    /** A count from 0 to 999, as a whole number or the digits the form posts; null otherwise. */
    private static function count(mixed $value): ?int
    {
        if (is_string($value) && preg_match('/^[0-9]{1,3}$/D', trim($value)) === 1) {
            $value = (int) trim($value);
        }

        return is_int($value) && $value >= 0 && $value <= self::KEEP_MAX ? $value : null;
    }

    /**
     * The payload as it may cross mod_wrapper: printable ASCII (anything
     * else is written as a JSON \u escape) of at most PAYLOAD_MAX bytes.
     */
    private static function payloadText(string $json): string
    {
        if ($json === '' || strlen($json) > self::PAYLOAD_MAX || preg_match('/^[\x20-\x7e]+$/D', $json) !== 1 || $json[0] !== '{') {
            throw new InvalidArgumentException(sprintf('the job must be a JSON object of at most %d bytes of printable ASCII', self::PAYLOAD_MAX));
        }

        return $json;
    }
}
