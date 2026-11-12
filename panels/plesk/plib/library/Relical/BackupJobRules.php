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
 * so a later slice adds values, not keys; this version builds only what
 * slice 1 builds and refuses every other value. The fields the Add job
 * form shows are Name, Back up (Website files with Leave out log files,
 * Databases), Destination and the Keep table; Covers is the whole server,
 * the backup type Incremental and Runs "When you press Run now", each the
 * only choice built. A saved job's name can change; its Destination, ticks
 * and Keep stay as saved until a later slice says what a change does to
 * the copies already stored.
 */
final class BackupJobRules
{
    /** A job id as the core takes it (config.ValidJobID). */
    public const ID = '/^j[a-z0-9-]{1,31}$/D';

    /** The ids this extension gives: j1, j2, ... */
    public const GENERATED_ID = '/^j[1-9][0-9]{0,8}$/D';

    /** How many jobs this version runs. */
    public const MAX_JOBS = 1;

    // The refusals, word for word (GENERIC-JOB 2.6; CONTENT s-job-add).
    public const ONE_JOB = 'This version runs one job.';
    public const NAME_EMPTY = 'Give the job a name.';
    public const NOTHING_TICKED = 'Tick at least one thing to back up.';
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
    /** The data sources this version builds: Website files and Databases. */
    public const BUILT_SOURCES = ['files', 'db'];

    public const KEEP_KEYS = ['hourly', 'daily', 'weekly', 'monthly', 'last'];
    /** The Keep table's defaults (decisions 040, 041). */
    public const DEFAULT_KEEP = ['hourly' => 0, 'daily' => 14, 'weekly' => 8, 'monthly' => 12, 'last' => 0];

    /** The Add job form's fields, in its order: the keys of add's payload and of a refusal. */
    public const FIELDS = ['name', 'sources', 'leave_out_logs', 'destination', 'keep'];

    /** The longest payload the screens send (it crosses mod_wrapper as one argument). */
    public const PAYLOAD_MAX = 4096;

    /** A job's keys in the configuration, in the order the core's fixture writes them. */
    public const CONFIG_KEYS = [
        'id', 'name', 'sources', 'leave_out_logs', 'leave_out', 'extra_folders', 'mailbox_cleanup',
        'covers', 'except', 'backup_type', 'destination', 'runs', 'keep', 'warn_hours',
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
        'runs' => null,
        'warn_hours' => 0,
        'customers_may_restore' => false,
        'notify' => '',
        'enabled' => true,
    ];

    /** A record's keys, in the order a file is written. */
    private const KEYS = [
        'id', 'rev', 'name', 'sources', 'leave_out_logs', 'leave_out', 'extra_folders', 'mailbox_cleanup',
        'covers', 'except', 'backup_type', 'destination', 'runs', 'keep', 'warn_hours',
        'customers_may_restore', 'notify', 'enabled', 'created', 'changed', 'changed_by',
    ];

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
     * @param array{name: mixed, sources: mixed, leave_out_logs: mixed, destination: mixed, keep: mixed} $input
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
        if (self::sources($input['sources'] ?? null) === []) {
            $errors['sources'] = self::NOTHING_TICKED;
        }
        self::bool($input['leave_out_logs'] ?? null, 'leave_out_logs');
        $destination = $input['destination'] ?? null;
        if (!is_string($destination) || !in_array($destination, $destinations, true)) {
            $errors['destination'] = self::NO_DESTINATION;
        }
        $keep = self::keepError($input['keep'] ?? null);
        if ($keep !== null) {
            $errors['keep'] = $keep;
        }

        return $errors;
    }

    /**
     * The form's values, checked: name (trimmed), sources (in run order),
     * leave_out_logs, destination and keep (five whole numbers).
     *
     * @param array<string, mixed> $input
     * @param list<string>         $destinations
     * @return array{name: string, sources: list<string>, leave_out_logs: bool, destination: string, keep: array{hourly: int, daily: int, weekly: int, monthly: int, last: int}}
     * @throws BackupJobRefused when a field is refused
     */
    public static function values(array $input, array $destinations): array
    {
        $errors = self::errors($input, $destinations);
        if ($errors !== []) {
            throw new BackupJobRefused($errors);
        }

        return [
            'name' => trim((string) $input['name']),
            'sources' => self::sources($input['sources']),
            'leave_out_logs' => (bool) $input['leave_out_logs'],
            'destination' => (string) $input['destination'],
            'keep' => self::keep($input['keep']),
        ];
    }

    /**
     * Add's payload: `{"name", "sources", "leave_out_logs", "destination",
     * "keep": {"hourly", "daily", "weekly", "monthly", "last"}}`, exactly
     * these keys. The counts may be whole numbers or the digits the form
     * posts; anything else in them is refused under Keep, not here.
     *
     * @return array{name: mixed, sources: mixed, leave_out_logs: mixed, destination: mixed, keep: mixed}
     */
    public static function addPayload(string $json): array
    {
        $f = StrictJson::fields(StrictJson::object(self::payloadText($json), 'the job'), self::FIELDS, 'the job');
        $f['keep'] = StrictJson::fields($f['keep'], self::KEEP_KEYS, 'keep');
        if (!is_string($f['name']) || !is_string($f['destination'])) {
            throw new InvalidArgumentException('the job\'s name and destination must be strings');
        }
        self::sources($f['sources']);
        self::bool($f['leave_out_logs'], 'leave_out_logs');

        /** @var array{name: mixed, sources: mixed, leave_out_logs: mixed, destination: mixed, keep: mixed} $f */
        return $f;
    }

    /**
     * Set's payload: `{"rev", "name"}`, the revision the page was built
     * from and the new name. Nothing else of a saved job changes in this
     * version.
     *
     * @return array{rev: int, name: mixed}
     */
    public static function setPayload(string $json): array
    {
        $f = StrictJson::fields(StrictJson::object(self::payloadText($json), 'the job'), ['rev', 'name'], 'the job');
        if (!is_string($f['name'])) {
            throw new InvalidArgumentException('the job\'s name must be a string');
        }

        return ['rev' => StrictJson::int($f['rev'], 1, PHP_INT_MAX, 'rev'), 'name' => $f['name']];
    }

    /**
     * A new record from checked values (values()).
     *
     * @param array{name: string, sources: list<string>, leave_out_logs: bool, destination: string, keep: array<string, int>} $values
     * @return array<string, mixed>
     */
    public static function create(string $id, array $values, string $actor, string $now): array
    {
        $record = [];
        foreach (self::KEYS as $key) {
            $record[$key] = match ($key) {
                'id' => self::id($id),
                'rev' => 1,
                'name', 'sources', 'leave_out_logs', 'destination' => $values[$key],
                'keep' => $values['keep'] + ['everything' => false],
                'created', 'changed' => $now,
                'changed_by' => $actor,
                default => self::NOT_BUILT[$key],
            };
        }

        return $record;
    }

    /**
     * The record with a new name, one revision on.
     *
     * @param array<string, mixed> $record
     * @return array<string, mixed>
     * @throws BackupJobRefused when the name is refused
     */
    public static function renamed(array $record, mixed $name, string $actor, string $now): array
    {
        $error = self::nameError($name);
        if ($error !== null) {
            throw new BackupJobRefused(['name' => $error]);
        }

        return array_replace($record, [
            'rev' => $record['rev'] + 1,
            'name' => trim((string) $name),
            'changed' => $now,
            'changed_by' => $actor,
        ]);
    }

    /**
     * The job's entry in the configuration's `jobs` (contract 0.4.0): the
     * record without its revision and times, checked again.
     *
     * @param array<string, mixed> $record
     * @return array<string, mixed>
     */
    public static function configEntry(array $record): array
    {
        $record = self::checked($record);
        $out = [];
        foreach (self::CONFIG_KEYS as $key) {
            $out[$key] = $record[$key];
        }

        return $out;
    }

    /** @param array<string, mixed> $record */
    public static function encode(array $record): string
    {
        return json_encode($record, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . "\n";
    }

    /**
     * A record file, read as strictly as it is written: exactly the keys,
     * each of its type, every value one this version builds.
     *
     * @return array<string, mixed>
     * @throws InvalidArgumentException naming what is wrong
     */
    public static function decode(string $json, string $id): array
    {
        $f = StrictJson::fields(StrictJson::object($json, 'the job record'), self::KEYS, 'the job record');
        if ($f['id'] !== $id) {
            throw new InvalidArgumentException(sprintf('the job record is not the record of %s', $id));
        }
        $covers = StrictJson::fields($f['covers'], ['kind', 'items'], 'covers');
        $f['covers'] = ['kind' => $covers['kind'], 'items' => $covers['items']];
        $f['keep'] = StrictJson::fields($f['keep'], [...self::KEEP_KEYS, 'everything'], 'keep');
        StrictJson::int($f['rev'], 1, PHP_INT_MAX, 'rev');
        $f['created'] = StrictJson::time($f['created'], 'created');
        $f['changed'] = StrictJson::time($f['changed'], 'changed');
        $f['changed_by'] = Command::actor(is_string($f['changed_by']) ? $f['changed_by'] : '');

        return self::checked($f);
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
        $sources = self::sources($record['sources'] ?? null);
        if ($sources === [] || $sources !== $record['sources']) {
            throw new InvalidArgumentException(sprintf('the sources of job %s must be Website files and Databases, at least one, in that order', $record['id']));
        }
        self::bool($record['leave_out_logs'] ?? null, 'leave_out_logs');
        DestinationRecord::id(is_string($record['destination'] ?? null) ? $record['destination'] : '');
        $keep = $record['keep'] ?? null;
        if (!is_array($keep) || ($keep['everything'] ?? null) !== false
            || self::keepError(array_diff_key($keep, ['everything' => true])) !== null) {
            throw new InvalidArgumentException(sprintf('the Keep table of job %s must be five whole numbers from 0 to 999, one above 0, and not Keep everything', $record['id']));
        }
        foreach (self::KEEP_KEYS as $key) {
            if (!is_int($keep[$key])) {
                throw new InvalidArgumentException(sprintf('keep %s of job %s must be a whole number', $key, $record['id']));
            }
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

    /**
     * @param array<string, mixed> $keep checked by keepError()
     * @return array{hourly: int, daily: int, weekly: int, monthly: int, last: int}
     */
    private static function keep(array $keep): array
    {
        $out = [];
        foreach (self::KEEP_KEYS as $key) {
            $out[$key] = (int) self::count($keep[$key]);
        }

        /** @var array{hourly: int, daily: int, weekly: int, monthly: int, last: int} $out */
        return $out;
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
