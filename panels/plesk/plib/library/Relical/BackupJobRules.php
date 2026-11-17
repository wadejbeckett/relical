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
 * 1 to 4 build and refuses every other value: Name, Back up (the whole
 * subscription, or only these parts: Website files with Leave out log
 * files, Databases, Mail, Plesk configuration), Subscriptions (every
 * choice but `plan_item`: the whole server, switched on, service plans,
 * customers or resellers, only these subscriptions) with an Except
 * (coversChecked(); slice 4), Destination, Runs (every 1, 2, 3, 4, 6, 8
 * or 12 hours at a minute, daily, weekly or monthly at a time), Keep (the
 * Keep table or Keep everything) and On or off; the backup type is
 * Incremental, the only choice built. Add a job saves every choice of
 * Subscriptions with its Except (S4-E5a). A record of releases 1 to 4
 * covers the whole server with no Except and reads and writes back byte
 * for byte: the keys and their order do not change.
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
 * A Keep's `yearly` (slice 3, one backup a year) is written only above 0,
 * between `monthly` and `last`; a Keep without it reads `yearly` 0, in the
 * record, the configuration entry and the add payload alike, so every
 * record and entry of releases 1 to 3 stays byte for byte.
 *
 * Besides the job's fields a record keeps `runs_since`, the time from
 * which its Runs count (set to the present on add, on Turn on and when a
 * save changes the Runs, so no run from before is ever due), and
 * `turned_off`, the time of the Turn off while the job is off. A record
 * slice 1 wrote has neither: it reads as `runs_since` and `turned_off`
 * null, gains `turned_off` at its next save and `runs_since` only when its
 * Runs are first set. A job added without Runs, or moved to "Only when I
 * press Run now", has no `runs_since` until its Runs are set.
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
    public const KEEP_ZERO = 'Keep at least one backup: set one line above 0.';
    public const KEEP_RANGE = 'Use a whole number from 0 to 999.';
    /**
     * J5 (SCREENS-3 section 10): a saved job that keeps rows without an
     * hourly line, and did not run hourly, may not be moved to Hourly: its
     * forget would then keep only the last backup of each day.
     */
    public const HOURLY_NOT_KEPT = 'Not saved: this job keeps no hourly backups, so running it every few hours would keep only the last backup of each day. Add a new hourly job instead.';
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
    /**
     * The data sources this version builds, in run order: Website files,
     * Databases, Mail and Plesk configuration (slice 4; rule 22: every
     * whole-subscription job takes it from its next run, its record
     * unchanged).
     */
    public const BUILT_SOURCES = ['files', 'db', 'mail', 'panel-config'];

    public const KEEP_KEYS = ['hourly', 'daily', 'weekly', 'monthly', 'yearly', 'last'];
    /** The Keep table's defaults (decisions 040, 041). */
    public const DEFAULT_KEEP = ['hourly' => 0, 'daily' => 14, 'weekly' => 8, 'monthly' => 12, 'yearly' => 0, 'last' => 0];

    /** The Keep payload's keys: the six counts and Keep everything. */
    public const KEEP_PAYLOAD_KEYS = ['hourly', 'daily', 'weekly', 'monthly', 'yearly', 'last', 'everything'];

    /**
     * The keys a Keep written before `yearly` has (releases 1 to 3, and
     * the built form until the years line is on it): such a Keep is read
     * with `yearly` 0, and a Keep is written with `yearly` only above 0
     * (keepFile()), so every record and configuration entry of releases 1
     * to 3 stays byte for byte.
     */
    public const KEEP_KEYS_BEFORE_YEARLY = ['hourly', 'daily', 'weekly', 'monthly', 'last'];
    private const KEEP_PAYLOAD_KEYS_BEFORE_YEARLY = ['hourly', 'daily', 'weekly', 'monthly', 'last', 'everything'];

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
    public const FIELDS = ['name', 'whole_subscription', 'sources', 'leave_out_logs', 'covers', 'except', 'destination', 'runs', 'keep'];

    /** Set's payload: the revision the page was built from, the name, the Runs and Leave out log files. */
    public const SET_FIELDS = ['rev', 'name', 'runs', 'leave_out_logs'];

    /**
     * The longest payload the screens send. It crosses Plesk's
     * mod_wrapper as one argument, and mod_wrapper refuses an argument
     * longer than 32768 bytes ("Command line argument number N is too
     * long", measured in the lab on 17 November 2026): room for "Only
     * these subscriptions" with about 800 GUIDs of about 37 bytes each.
     * A longer payload is refused as a payload.
     */
    public const PAYLOAD_MAX = 32768;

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
        'backup_type' => 'incremental',
        'warn_hours' => 0,
        'customers_may_restore' => false,
        'notify' => '',
    ];

    /**
     * The choices of Subscriptions a record may hold (rules 1 and 2 of the
     * working model; contract 0.4.0, "Subscriptions and Except in the
     * configuration"), each with whether it lists items: the whole server
     * and the subscriptions that have Relical switched on list none, the
     * other three at least one GUID. `plan_item` is the core's kind for a
     * later version and is refused as not built.
     */
    public const COVERS_KINDS = ['server' => false, 'switched_on' => false, 'plans' => true, 'clients' => true, 'subscriptions' => true];

    /** What a job covers when the values leave Subscriptions out (values built by the code itself): the whole server, no Except. */
    private const NEW_COVERS = ['kind' => 'server', 'items' => []];

    /**
     * The refusal under the Subscriptions radios of a choice that lists
     * items and has none (SCREENS-4 3f).
     */
    public const COVERS_NONE = [
        'plans' => 'Choose at least one service plan.',
        'clients' => 'Choose at least one customer or reseller.',
        'subscriptions' => 'Choose at least one subscription.',
    ];

    /**
     * The most picks a job holds: the items of the choice and of Except
     * together. Add's payload crosses Plesk's mod_wrapper as one argument
     * of at most PAYLOAD_MAX (32768) bytes; a GUID costs 39 bytes in it
     * (36 characters, two quotes and a comma), and the lab stored 800
     * GUIDs in a payload of 31,462 bytes (S4-E5a), which leaves room for
     * the longest name. A larger pick is refused under `covers` in plain
     * words (SCREENS-4 3f); PAYLOAD_MAX stays the last guard.
     */
    public const PICKS_MAX = 800;

    /** More than PICKS_MAX picks, under the Subscriptions radios (SCREENS-4 3f). */
    public const PICKS_TOO_MANY = 'A job can hold at most 800 picks: the service plans, customers or subscriptions chosen, together with Except. Choose fewer, or use a wider choice with a shorter Except.';

    /** Except with "Only these subscriptions" (no screen sends it; SCREENS-4 3f). */
    public const EXCEPT_NOT_USED = 'Except is not used with Only these subscriptions.';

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
     * Runs is never refused under its field at Add a job: the form offers
     * only the values it takes, so a Runs the core would refuse is a
     * refused payload (runs()). With Keep everything the six counts are
     * not read.
     *
     * Subscriptions: a choice that lists items (service plans, customers
     * or resellers, only these subscriptions) and has none is refused
     * under `covers` (COVERS_NONE), and so are more than PICKS_MAX items
     * of the choice and of Except together (PICKS_TOO_MANY). Add's
     * payload always holds `covers`
     * and `except`; values built by the code itself may leave them out:
     * the whole server, no Except.
     *
     * @param array{name: mixed, whole_subscription: mixed, sources: mixed, leave_out_logs: mixed, covers?: mixed, except?: mixed, destination: mixed, keep: mixed} $input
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
        [$covers, $except] = self::coversInput($input['covers'] ?? self::NEW_COVERS, $input['except'] ?? []);
        if (self::COVERS_KINDS[$covers['kind']] && $covers['items'] === []) {
            $errors['covers'] = self::COVERS_NONE[$covers['kind']];
        } elseif (count($covers['items']) + count($except) > self::PICKS_MAX) {
            $errors['covers'] = self::PICKS_TOO_MANY;
        }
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
     * sources (in run order), leave_out_logs, covers ({kind, items}) and
     * except (GUIDs, as sent; the whole server and no Except where the
     * input leaves them out), destination, runs (runs(), or null for a job
     * that runs only when Run now is pressed) and keep (six whole numbers
     * and everything; with Keep everything the six counts are 0 whatever
     * was posted; a keep without `yearly` reads it as 0).
     *
     * @param array<string, mixed> $input
     * @param list<string>         $destinations
     * @return array{name: string, whole_subscription: bool, sources: list<string>, leave_out_logs: bool, covers: array{kind: string, items: list<string>}, except: list<string>, destination: string, runs: ?array<string, int|string>, keep: array{hourly: int, daily: int, weekly: int, monthly: int, yearly: int, last: int, everything: bool}}
     * @throws BackupJobRefused when a field is refused
     * @throws InvalidArgumentException for a Runs no screen offers
     */
    public static function values(array $input, array $destinations): array
    {
        $errors = self::errors($input, $destinations);
        if ($errors !== []) {
            throw new BackupJobRefused($errors);
        }
        [$covers, $except] = self::coversInput($input['covers'] ?? self::NEW_COVERS, $input['except'] ?? []);

        return [
            'name' => trim((string) $input['name']),
            'whole_subscription' => ($input['whole_subscription'] ?? false) === true,
            'sources' => self::sources($input['sources']),
            'leave_out_logs' => (bool) $input['leave_out_logs'],
            'covers' => $covers,
            'except' => $except,
            'destination' => (string) $input['destination'],
            'runs' => ($input['runs'] ?? null) === null ? null : self::runs($input['runs']),
            'keep' => self::keep($input['keep']),
        ];
    }

    /**
     * Add's payload: `{"name", "whole_subscription", "sources",
     * "leave_out_logs", "covers": {"kind", "items"}, "except",
     * "destination", "runs": {"every", "hours", "minute", "at", "weekday",
     * "month_day"}, "keep": {"hourly", "daily", "weekly", "monthly",
     * "yearly", "last", "everything"}}` (`yearly` optional);
     * `whole_subscription` is true or false. `covers` is a kind of
     * COVERS_KINDS but `plan_item` with its items, and `except` a list,
     * each of distinct lower-case GUIDs: none for the whole server and for
     * switched on, `except` empty with "only these subscriptions"
     * (coversInput()); a choice that lists items may send none, which is
     * refused under Subscriptions (errors()). Runs must be one the form offers
     * (runs()), or null for a job that runs only when Run now is pressed.
     * `keep` may leave `yearly` out, which reads it as 0, and holds it
     * between `monthly` and `last` where it is there. The counts may be
     * whole numbers or the digits the form posts; anything else in them is
     * refused under Keep, not here, and with `everything` true they are
     * not read.
     *
     * @return array{name: mixed, whole_subscription: bool, sources: mixed, leave_out_logs: mixed, covers: array{kind: string, items: list<string>}, except: list<string>, destination: mixed, runs: ?array<string, int|string>, keep: mixed}
     */
    public static function addPayload(string $json): array
    {
        $f = StrictJson::fields(StrictJson::object(self::payloadText($json), 'the job'), self::FIELDS, 'the job');
        $covers = StrictJson::fields($f['covers'], ['kind', 'items'], 'covers');
        [$f['covers'], $f['except']] = self::coversInput(['kind' => $covers['kind'], 'items' => $covers['items']], $f['except']);
        $f['keep'] = self::keepFields($f['keep'], 'keep', false);
        self::bool($f['keep']['everything'], 'keep everything');
        if (!is_string($f['name']) || !is_string($f['destination'])) {
            throw new InvalidArgumentException('the job\'s name and destination must be strings');
        }
        self::bool($f['whole_subscription'], 'whole_subscription');
        self::sources($f['sources']);
        self::bool($f['leave_out_logs'], 'leave_out_logs');
        $f['runs'] = $f['runs'] === null ? null : self::runs(self::runsObject($f['runs']));

        /** @var array{name: mixed, whole_subscription: bool, sources: mixed, leave_out_logs: mixed, covers: array{kind: string, items: list<string>}, except: list<string>, destination: mixed, runs: ?array<string, int|string>, keep: mixed} $f */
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
     * Runs from $now, with the Subscriptions and Except it was given (the
     * whole server and no Except where the values leave them out). A job
     * added without Runs (it runs only when Run now is pressed) has no
     * `runs_since`. Duplicate is an add like any other.
     *
     * @param array{name: string, whole_subscription: bool, sources: list<string>, leave_out_logs: bool, covers?: array{kind: string, items: list<string>}, except?: list<string>, destination: string, runs: ?array<string, int|string>, keep: array<string, int|bool>} $values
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
                'runs' => $values['runs'] === null ? null : self::runs($values['runs']),
                'runs_since' => $values['runs'] === null ? null : $now,
                'created', 'changed' => $now,
                'keep' => self::keep($values['keep']),
                'enabled' => true,
                'turned_off' => null,
                'changed_by' => $actor,
                'covers' => $values['covers'] ?? self::NEW_COVERS,
                'except' => $values['except'] ?? [],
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
     * changes only the name keeps every due time. Runs null is taken for
     * any job: a saved job may be moved to "Only when I press Run now"
     * (SCREENS-3 6e), and its `runs_since` stays as it was. A move to
     * Hourly that would keep only the last backup of each day is refused
     * (J5, hourlyWouldThin()). For a job without Website files Leave out
     * log files must be the saved value.
     *
     * @param array<string, mixed>            $record
     * @param ?array<string, int|string>      $runs   setPayload()'s runs
     * @return array<string, mixed>
     * @throws BackupJobRefused when the name is refused, or the Runs move
     *                           to Hourly against J5
     * @throws InvalidArgumentException when a value changeable() does not
     *                                  name differs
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
        if (self::hourlyWouldThin($record, $runs)) {
            throw new BackupJobRefused(['runs' => self::HOURLY_NOT_KEPT]);
        }
        $runs = $runs === null ? null : self::runs($runs);

        return array_replace($record, [
            'rev' => $record['rev'] + 1,
            'name' => trim((string) $name),
            'runs' => $runs,
            // Runs that do not change, and Runs taken away, keep the time
            // the job's Runs count from; it is set again when Runs are given.
            'runs_since' => $runs === null || $runs === $record['runs'] ? $record['runs_since'] : $now,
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
     * times, checked again, with `keep`'s `yearly` only above 0
     * (keepFile()), so an entry of releases 1 to 3 is unchanged.
     * `runs_since` is left out while it is not set (a job slice 1 saved,
     * or one added to run only when Run now is pressed), so such a job
     * renders exactly as slice 1 rendered it. A whole-subscription job's
     * `sources` are BUILT_SOURCES.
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
            $out[$key] = $key === 'keep' ? self::keepFile($record[$key]) : $record[$key];
        }
        if ($record['whole_subscription']) {
            $out['sources'] = self::BUILT_SOURCES;
        }

        return $out;
    }

    /**
     * The record file's text: every key of the record, `runs_since` only
     * once it is set, `whole_subscription` only when true, and `keep`'s
     * `yearly` only above 0 (keepFile()).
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
            $value = array_key_exists($key, $record) ? $record[$key] : null;
            $file[$key] = $key === 'keep' && is_array($value) ? self::keepFile($value) : $value;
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
        $f['keep'] = self::keepFields($f['keep'], 'the job record\'s keep', true);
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
            throw new InvalidArgumentException(sprintf('the sources of job %s must be Website files, Databases, Mail and Plesk configuration, at least one, in that order', $record['id']));
        }
        self::bool($record['leave_out_logs'] ?? null, 'leave_out_logs');
        DestinationRecord::id(is_string($record['destination'] ?? null) ? $record['destination'] : '');
        $keep = $record['keep'] ?? null;
        $keepKeys = is_array($keep) ? array_keys($keep) : null;
        if (!is_array($keep) || ($keepKeys !== self::KEEP_PAYLOAD_KEYS && $keepKeys !== self::KEEP_PAYLOAD_KEYS_BEFORE_YEARLY) || !is_bool($keep['everything'])) {
            throw new InvalidArgumentException(sprintf('the Keep of job %s must be the six counts and everything', $record['id']));
        }
        foreach (self::KEEP_KEYS as $key) {
            if (!array_key_exists($key, $keep)) {
                // A Keep written before `yearly`: it reads as yearly 0.
                continue;
            }
            if (!is_int($keep[$key])) {
                throw new InvalidArgumentException(sprintf('keep %s of job %s must be a whole number', $key, $record['id']));
            }
            if ($keep['everything'] && $keep[$key] !== 0) {
                throw new InvalidArgumentException(sprintf('job %s keeps everything, so keep %s must be 0', $record['id'], $key));
            }
        }
        if (!$keep['everything'] && self::keepError(array_diff_key($keep, ['everything' => true])) !== null) {
            throw new InvalidArgumentException(sprintf('the Keep table of job %s must be six whole numbers from 0 to 999, one above 0', $record['id']));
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
        self::coversChecked($record);
        foreach (self::NOT_BUILT as $key => $value) {
            if (!array_key_exists($key, $record) || $record[$key] !== $value) {
                throw new InvalidArgumentException(sprintf('%s of job %s is not built in this version', $key, $record['id']));
            }
        }

        return $record;
    }

    /**
     * A record's Subscriptions and Except: `covers` exactly {kind, items}
     * of a kind in COVERS_KINDS, its items distinct lower-case GUIDs
     * (CoreRules::GUID), none for the whole server and for switched on,
     * at least one for the other kinds; `except` distinct GUIDs, none
     * with "only these subscriptions".
     *
     * @param array<string, mixed> $record
     * @throws InvalidArgumentException naming what is wrong
     */
    private static function coversChecked(array $record): void
    {
        $id = $record['id'];
        $covers = $record['covers'] ?? null;
        if (!is_array($covers) || array_keys($covers) !== ['kind', 'items'] || !is_string($covers['kind'])) {
            throw new InvalidArgumentException(sprintf('the covers of job %s must be a kind and its items', $id));
        }
        $kind = $covers['kind'];
        if ($kind === 'plan_item') {
            throw new InvalidArgumentException(sprintf('covers %s of job %s is not built in this version', $kind, $id));
        }
        if (!array_key_exists($kind, self::COVERS_KINDS)) {
            throw new InvalidArgumentException(sprintf('the covers of job %s must be server, switched_on, plans, clients or subscriptions', $id));
        }
        $items = self::guidList($covers['items'], sprintf('the covers items of job %s', $id));
        if (self::COVERS_KINDS[$kind] && $items === []) {
            throw new InvalidArgumentException(sprintf('the covers %s of job %s must list at least one', $kind, $id));
        }
        if (!self::COVERS_KINDS[$kind] && $items !== []) {
            throw new InvalidArgumentException(sprintf('the covers %s of job %s lists nothing', $kind, $id));
        }
        $except = self::guidList($record['except'] ?? null, sprintf('the except of job %s', $id));
        if ($kind === 'subscriptions' && $except !== []) {
            throw new InvalidArgumentException(sprintf('job %s takes only the subscriptions it lists, so its except must be empty', $id));
        }
    }

    /**
     * @return list<string>
     * @throws InvalidArgumentException unless $value is a list of distinct lower-case GUIDs
     */
    private static function guidList(mixed $value, string $what): array
    {
        if (!is_array($value) || !array_is_list($value)) {
            throw new InvalidArgumentException(sprintf('%s must be a list', $what));
        }
        foreach ($value as $i => $guid) {
            if (!is_string($guid) || !CoreRules::validGuid($guid)) {
                throw new InvalidArgumentException(sprintf('%s must be GUIDs in lower case (^[0-9a-f][0-9a-f-]{7,63}$)', $what));
            }
            if (in_array($guid, array_slice($value, 0, $i), true)) {
                throw new InvalidArgumentException(sprintf('%s list %s twice', $what, $guid));
            }
        }

        return $value;
    }

    /**
     * Add's Subscriptions and Except (addPayload(), values()), checked as
     * a record's are (coversChecked()) but for a choice that lists items
     * and has none, which errors() refuses under Subscriptions: `covers`
     * exactly {kind, items} of a kind in COVERS_KINDS (`plan_item` is not
     * built), its items and `except` distinct lower-case GUIDs, no item
     * for the whole server and for switched on, `except` empty with
     * "only these subscriptions".
     *
     * @return array{0: array{kind: string, items: list<string>}, 1: list<string>}
     * @throws InvalidArgumentException for a value no screen offers
     */
    private static function coversInput(mixed $covers, mixed $except): array
    {
        if (!is_array($covers) || array_keys($covers) !== ['kind', 'items']) {
            throw new InvalidArgumentException('covers must be a kind and its items');
        }
        $kind = $covers['kind'];
        if ($kind === 'plan_item') {
            throw new InvalidArgumentException('covers plan_item is not built in this version');
        }
        if (!is_string($kind) || !array_key_exists($kind, self::COVERS_KINDS)) {
            throw new InvalidArgumentException('covers must be server, switched_on, plans, clients or subscriptions');
        }
        $items = self::guidList($covers['items'], 'covers items');
        if (!self::COVERS_KINDS[$kind] && $items !== []) {
            throw new InvalidArgumentException(sprintf('covers %s lists nothing', $kind));
        }
        $except = self::guidList($except, 'except');
        if ($kind === 'subscriptions' && $except !== []) {
            throw new InvalidArgumentException(self::EXCEPT_NOT_USED);
        }

        return [['kind' => $kind, 'items' => $items], $except];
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

    /** The message under Keep, or null when the six counts are good. */
    private static function keepError(mixed $keep): ?string
    {
        $counts = self::counts($keep);
        if ($counts === null) {
            return self::KEEP_RANGE;
        }

        return array_sum($counts) === 0 ? self::KEEP_ZERO : null;
    }

    /**
     * The six counts of a Keep table, in KEEP_KEYS order: exactly the six
     * keys, or the five a Keep written before `yearly` has, which reads
     * with `yearly` 0. Null when a key or a count is not one the form
     * gives.
     *
     * @return ?array<string, int>
     */
    private static function counts(mixed $keep): ?array
    {
        $keys = is_array($keep) ? array_keys($keep) : null;
        if ($keys !== self::KEEP_KEYS && $keys !== self::KEEP_KEYS_BEFORE_YEARLY) {
            return null;
        }
        $out = [];
        foreach (self::KEEP_KEYS as $key) {
            $count = array_key_exists($key, $keep) ? self::count($keep[$key]) : 0;
            if ($count === null) {
                return null;
            }
            $out[$key] = $count;
        }

        return $out;
    }

    /**
     * A Keep as a record file and a configuration entry hold it: `yearly`
     * only when it is above 0, in its place between `monthly` and `last`.
     *
     * @param array<string, mixed> $keep
     * @return array<string, mixed>
     */
    private static function keepFile(array $keep): array
    {
        if (($keep['yearly'] ?? 0) === 0) {
            unset($keep['yearly']);
        }

        return $keep;
    }

    /**
     * A Keep object of a payload or a record file: exactly the six counts
     * and `everything`, or the five of a Keep written before `yearly`,
     * which reads with `yearly` 0. Where `yearly` is there it stands
     * between `monthly` and `last`. A record file is read as strictly as
     * it is written: its keys in KEEP_PAYLOAD_KEYS order (or the order of
     * a Keep written before `yearly`) and `yearly` only above 0, since
     * keepFile() writes no `yearly` 0, so every record that reads writes
     * back byte for byte. The keys come back in KEEP_PAYLOAD_KEYS order.
     *
     * @return array<string, mixed>
     */
    private static function keepFields(mixed $value, string $where, bool $record): array
    {
        $have = $value instanceof \stdClass ? array_map('strval', array_keys(get_object_vars($value))) : [];
        $yearly = in_array('yearly', $have, true);
        $f = StrictJson::fields($value, $yearly ? self::KEEP_PAYLOAD_KEYS : self::KEEP_PAYLOAD_KEYS_BEFORE_YEARLY, $where);
        if ($yearly) {
            $at = (int) array_search('yearly', $have, true);
            if ($at === 0 || $have[$at - 1] !== 'monthly' || ($have[$at + 1] ?? null) !== 'last') {
                throw new InvalidArgumentException(sprintf('%s writes "yearly" only between "monthly" and "last"', $where));
            }
        }
        if ($record) {
            if ($have !== ($yearly ? self::KEEP_PAYLOAD_KEYS : self::KEEP_PAYLOAD_KEYS_BEFORE_YEARLY)) {
                throw new InvalidArgumentException(sprintf('%s must hold its keys in the order %s', $where, implode(', ', self::KEEP_PAYLOAD_KEYS)));
            }
            if ($yearly && $f['yearly'] === 0) {
                throw new InvalidArgumentException(sprintf('%s writes "yearly" only above 0', $where));
            }
        }
        $out = [];
        foreach (self::KEEP_PAYLOAD_KEYS as $key) {
            $out[$key] = array_key_exists($key, $f) ? $f[$key] : 0;
        }

        return $out;
    }

    /**
     * J5: whether this save would move a job to Hourly that keeps rows
     * (not Keep everything) without an hourly line and did not run hourly
     * (Runs null counts as not hourly). Its forget would then keep only
     * the last backup of each day (SCREENS-3 7c, rule 17).
     *
     * @param array<string, mixed>       $record
     * @param ?array<string, int|string> $runs
     */
    private static function hourlyWouldThin(array $record, ?array $runs): bool
    {
        $keep = is_array($record['keep'] ?? null) ? $record['keep'] : [];
        if (($keep['everything'] ?? false) === true || ($keep['hourly'] ?? 0) !== 0) {
            return false;
        }
        $saved = is_array($record['runs'] ?? null) ? ($record['runs']['every'] ?? null) : null;

        return $saved !== 'hours' && $runs !== null && ($runs['every'] ?? null) === 'hours';
    }

    /** Whether a posted Keep is Keep everything. */
    private static function everything(mixed $keep): bool
    {
        return is_array($keep) && ($keep['everything'] ?? false) === true;
    }

    /**
     * The Keep as stored: the six counts and everything, `yearly` 0 where
     * the Keep has none. With Keep
     * everything the counts are 0 whatever was posted, so a record never
     * means both a Keep table and Keep everything.
     *
     * @param array<string, mixed> $keep checked by errors()
     * @return array{hourly: int, daily: int, weekly: int, monthly: int, yearly: int, last: int, everything: bool}
     */
    private static function keep(array $keep): array
    {
        $everything = self::everything($keep);
        $counts = self::counts(array_diff_key($keep, ['everything' => true]));
        $out = [];
        foreach (self::KEEP_KEYS as $key) {
            $out[$key] = $everything ? 0 : (int) ($counts[$key] ?? 0);
        }
        $out['everything'] = $everything;

        /** @var array{hourly: int, daily: int, weekly: int, monthly: int, yearly: int, last: int, everything: bool} $out */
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
