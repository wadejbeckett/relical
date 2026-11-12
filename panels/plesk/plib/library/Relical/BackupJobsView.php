<?php

declare(strict_types=1);

namespace Noiz\Relical;

use DateTimeZone;
use Throwable;

/**
 * What the Jobs tab, Add job and the page of one job show (CONTENT s-jobs,
 * s-job-add, "The page of one job"), built from the job records
 * (jobs.php), the destination records (destinations.php), the core's
 * report (its `jobs`, contract 0.4.0 "Reading a job") and the run locks
 * (running.php). Pure, so the views can be rendered in tests with exactly
 * what JobsController hands them.
 *
 * This version builds one job: Name, Back up (Website files with Leave out
 * log files, Databases), Destination and the Keep table are fields;
 * Covers (the whole server), the backup type (Incremental), Runs ("When
 * you press Run now") and Keep (the Keep table) each have one built choice
 * and are plain text. A field not built is left off. On a saved job's page
 * only the name can change: its Destination, ticks and Keep are text.
 */
final class BackupJobsView
{
    /** The form's element names. */
    public const ELEMENTS = [
        'name' => 'job_name',
        'sources' => 'job_sources',
        'leave_out_logs' => 'job_leave_out_logs',
        'destination' => 'job_destination',
    ];
    /** The Keep table's five fields, in CONTENT's order. */
    public const KEEP_ELEMENTS = [
        'hourly' => 'job_keep_hourly',
        'daily' => 'job_keep_daily',
        'weekly' => 'job_keep_weekly',
        'monthly' => 'job_keep_monthly',
        'last' => 'job_keep_last',
    ];
    public const REV_ELEMENT = 'job_rev';
    /** Run now's field: the job it runs. */
    public const RUN_ELEMENT = 'job_id';

    /** The list's columns (CONTENT s-jobs). */
    public const COLUMNS = ['Name', 'Backs up', 'Covers', 'Destination', 'Runs', 'Keep', 'Last run', 'Status'];

    // CONTENT's words.
    public const ADD_JOB = 'Add job';
    public const RUN_NOW = 'Run now';
    /** Seconds between reloads of a job's page while its own run holds its lock. */
    public const REFRESH_SECONDS = 5;
    public const EMPTY = 'No jobs yet. Add a destination first, then add a job.';
    public const EMPTY_LINK = 'Add a destination';
    public const NAME_PLACEHOLDER = 'For example: Nightly sites';
    public const SOURCE_GROUP = 'For each covered subscription:';
    public const SOURCE_LABELS = ['files' => 'Website files', 'db' => 'Databases'];
    public const LEAVE_OUT_LOGS = 'Leave out log files';
    public const DATABASES_HELP = 'MySQL and MariaDB databases on this server; PostgreSQL and remote databases are skipped and listed on Overview';
    public const COVERS = 'The whole server';
    public const COVERS_SHORT = 'Whole server';
    /** The Backup type line, word for word (decision 045; GENERIC-JOB section 4). */
    public const BACKUP_TYPE = 'Incremental. The first run copies everything; each later run stores only what changed. Every copy restores on its own, as a full copy would.';
    public const CHOOSE_DESTINATION = 'Choose a destination';
    public const RUNS = 'When you press Run now';
    public const KEEP_LABELS = ['hourly' => 'Hourly', 'daily' => 'Daily', 'weekly' => 'Weekly', 'monthly' => 'Monthly', 'last' => 'Last'];
    public const KEEP_HELP = 'Last keeps the newest backups, whatever their age';
    /**
     * The G13 line (GENERIC-JOB R11, G13) of a job that runs more often than
     * once a day: a job run by Run now can run many times a day, as one
     * that runs every N hours, so with Hourly 0 the Daily tier keeps only
     * each day's last copy.
     */
    public const G13_HOURLY_ZERO = 'Hourly is 0, so of each day only its last copy is kept.';
    public const STATUS_ON = 'On';
    public const LOG = 'Log';

    /** A pill's word and its colour class (CONTENT section 0, C3). */
    private const PILLS = [
        'OK' => 'ok', 'On' => 'ok',
        'Warning' => 'warn',
        'Failed' => 'fail',
        'Running' => 'info',
    ];

    // ----- the list -----

    /**
     * The Jobs list's rows, by name.
     *
     * @param list<array<string, mixed>>   $records      jobs.php list
     * @param array<string, string>        $destinations destination id => name
     * @param array{available: bool, message: string, jobs: array<string, array<string, mixed>>} $results results()
     * @param array{known: bool, running: bool, jobs: list<string>, message: string} $locks locks()
     * @param callable(string): string     $url          the page of a job id
     * @return list<array{name: string, url: string, backs_up: string, covers: string, destination: string, runs: string, keep: string, last_run: array{word: string, class: string, time: string, reason: string}, status: array{word: string, class: string}}>
     */
    public static function rows(array $records, array $destinations, array $results, array $locks, callable $url, DateTimeZone $zone): array
    {
        usort($records, static fn (array $a, array $b): int => strnatcasecmp((string) $a['name'], (string) $b['name']) ?: strcmp((string) $a['id'], (string) $b['id']));
        $rows = [];
        foreach ($records as $record) {
            $id = (string) $record['id'];
            $rows[] = [
                'name' => (string) $record['name'],
                'url' => $url($id),
                'backs_up' => self::backsUp($record),
                'covers' => self::COVERS_SHORT,
                'destination' => self::destinationName($record, $destinations),
                'runs' => self::RUNS,
                'keep' => self::keepShort($record['keep']),
                'last_run' => self::lastRun($id, $results, $locks, $zone),
                'status' => self::pill(self::STATUS_ON),
            ];
        }

        return $rows;
    }

    /** "Website files, Databases": the ticked data sources in the form's order and names. */
    public static function backsUp(array $record): string
    {
        $names = [];
        foreach (self::SOURCE_LABELS as $source => $label) {
            if (in_array($source, (array) ($record['sources'] ?? []), true)) {
                $names[] = $label;
            }
        }

        return implode(', ', $names);
    }

    /**
     * The Keep column (CONTENT section 1): the tiers that are set, hourly
     * and last only when above 0: "14d · 8w · 12m", "12h · 7d · 4w", "10 last".
     *
     * @param array<string, mixed> $keep
     */
    public static function keepShort(array $keep): string
    {
        $parts = [];
        foreach (['hourly' => '%dh', 'daily' => '%dd', 'weekly' => '%dw', 'monthly' => '%dm', 'last' => '%d last'] as $tier => $format) {
            $count = (int) ($keep[$tier] ?? 0);
            if ($count > 0) {
                $parts[] = sprintf($format, $count);
            }
        }

        return implode(' · ', $parts);
    }

    /**
     * The Keep table as text on a saved job's page: "Hourly 0 · Daily 14 ·
     * Weekly 8 · Monthly 12 · Last 0".
     *
     * @param array<string, mixed> $keep
     */
    public static function keepLong(array $keep): string
    {
        $parts = [];
        foreach (self::KEEP_LABELS as $tier => $label) {
            $parts[] = sprintf('%s %d', $label, (int) ($keep[$tier] ?? 0));
        }

        return implode(' · ', $parts);
    }

    /**
     * The grey line under the Keep table (G13) for a job run by Run now, or
     * "" when none applies: with Hourly 0 and Daily above 0, each day keeps
     * only its last copy.
     *
     * @param array<string, mixed> $keep the five counts, as numbers or as the digits the form posts
     */
    public static function g13Line(array $keep): string
    {
        $count = static fn (string $tier): int => is_numeric($keep[$tier] ?? null) ? (int) $keep[$tier] : 0;

        return $count('hourly') === 0 && $count('daily') > 0 ? self::G13_HOURLY_ZERO : '';
    }

    /** "334 subscriptions", "1 subscription"; "" when the count is not known. */
    public static function subscriptionCount(?int $count): string
    {
        if ($count === null || $count < 0) {
            return '';
        }

        return sprintf('%d %s', $count, $count === 1 ? 'subscription' : 'subscriptions');
    }

    // ----- the page of one job -----

    /**
     * A job page's facts (CONTENT "The page of one job", item 1): Status
     * with its pill, last run and reason; Newest good backup; Next run.
     * `refresh_seconds` is how often the page reloads itself: only while
     * this job's own lock is held (REFRESH_SECONDS), never for relical.lock
     * alone, which another run (the nightly 0.3.0 run among them) may hold
     * for hours while each reload runs four root scripts and the report.
     *
     * @param array<string, mixed> $record
     * @return array{status: array{word: string, class: string, time: string, reason: string}, newest_good: string, next_run: string, running: bool, refresh_seconds: int}
     */
    public static function facts(array $record, array $results, array $locks, DateTimeZone $zone): array
    {
        $id = (string) $record['id'];
        $result = $results['jobs'][$id] ?? null;
        $success = is_array($result) && is_string($result['last_success'] ?? null) ? DestinationsView::time($result['last_success'], $zone) : '';
        $status = self::lastRun($id, $results, $locks, $zone);

        return [
            'status' => $status,
            'newest_good' => $success !== '' ? $success : '—',
            'next_run' => self::RUNS,
            'running' => $status['word'] === 'Running',
            'refresh_seconds' => self::busy($id, $locks) === 'job' ? self::REFRESH_SECONDS : 0,
        ];
    }

    /**
     * The saved job as text (its Destination, ticks and Keep cannot change
     * in this version), in the form's order after Name.
     *
     * @param array<string, mixed>  $record
     * @param array<string, string> $destinations destination id => name
     * @return list<array{label: string, value: string, hint: string}>
     */
    public static function savedRows(array $record, array $destinations, ?int $subscriptions): array
    {
        $rows = [['label' => 'Back up', 'value' => self::backsUp($record), 'hint' => '']];
        if (in_array('files', (array) $record['sources'], true)) {
            $rows[] = ['label' => self::LEAVE_OUT_LOGS, 'value' => $record['leave_out_logs'] === true ? 'On' : 'Off', 'hint' => ''];
        }

        return array_merge($rows, [
            ['label' => 'Covers', 'value' => self::COVERS, 'hint' => self::subscriptionCount($subscriptions)],
            ['label' => 'Backup type', 'value' => self::BACKUP_TYPE, 'hint' => ''],
            ['label' => 'Destination', 'value' => self::destinationName($record, $destinations), 'hint' => ''],
            ['label' => 'Runs', 'value' => self::RUNS, 'hint' => ''],
            ['label' => 'Keep', 'value' => self::keepLong($record['keep']), 'hint' => self::g13Line($record['keep'])],
        ]);
    }

    // ----- the form -----

    /**
     * Add job's elements, in CONTENT's order, for the controller to add to
     * its pm_Form_Simple: each with its element name, type, label, value,
     * whether it is required, its options, its helper text and its
     * attributes. Covers, Backup type and Runs, each with one built
     * choice, are plain rows (plainRows()), not elements; the five Keep
     * counts are elements that the page script sets in one row with the
     * Keep table's helper (formScript()). The blank job: nothing ticked,
     * Leave out log files on, "Choose a destination" unless there is one
     * destination only, the Keep table at 0, 14, 8, 12, 0.
     *
     * @param array<string, string> $destinations destination id => name
     * @return list<array{name: string, type: string, label: string, value: mixed, required: bool, options: array<string, string>, description: string, attributes: array<string, string>}>
     */
    public static function addFields(array $destinations): array
    {
        $field = static fn (string $name, string $type, string $label, mixed $value, bool $required, array $options = [], string $description = '', array $attributes = []): array => [
            'name' => $name, 'type' => $type, 'label' => $label, 'value' => $value, 'required' => $required,
            'options' => $options, 'description' => $description, 'attributes' => $attributes,
        ];
        $fields = [
            $field(self::ELEMENTS['name'], 'text', 'Name', '', true, [], '', ['placeholder' => self::NAME_PLACEHOLDER]),
            $field(self::ELEMENTS['sources'], 'multiCheckbox', 'Back up', [], true, self::SOURCE_LABELS, self::DATABASES_HELP),
            $field(self::ELEMENTS['leave_out_logs'], 'checkbox', self::LEAVE_OUT_LOGS, '1', false),
            $field(self::ELEMENTS['destination'], 'select', 'Destination', count($destinations) === 1 ? (string) array_key_first($destinations) : '', true, ['' => self::CHOOSE_DESTINATION] + $destinations),
        ];
        foreach (self::KEEP_ELEMENTS as $tier => $name) {
            $fields[] = $field($name, 'text', self::KEEP_LABELS[$tier], (string) BackupJobRules::DEFAULT_KEEP[$tier], false, [], '', ['size' => '4', 'inputmode' => 'numeric']);
        }

        return $fields;
    }

    /**
     * Add job's plain rows: the fields with one built choice, shown as
     * text, each under its id in FORM_ORDER.
     *
     * @return list<array{id: string, label: string, value: string, hint: string}>
     */
    public static function plainRows(?int $subscriptions): array
    {
        return [
            ['id' => 'relical-job-covers', 'label' => 'Covers', 'value' => self::COVERS, 'hint' => self::subscriptionCount($subscriptions)],
            ['id' => 'relical-job-type', 'label' => 'Backup type', 'value' => self::BACKUP_TYPE, 'hint' => ''],
            ['id' => 'relical-job-runs', 'label' => 'Runs', 'value' => self::RUNS, 'hint' => ''],
        ];
    }

    /**
     * Add job's rows top to bottom (CONTENT s-job-add items 2 to 9 as far
     * as this version builds them): an element name is the row Plesk's form
     * draws for it, "#id" a row of the page (plainRows() and the Keep row).
     * Leave out log files stands inside Back up, under Website files, and
     * the five Keep counts inside the Keep row.
     */
    public const FORM_ORDER = [
        self::ELEMENTS['name'],
        self::ELEMENTS['sources'],
        '#relical-job-covers',
        '#relical-job-type',
        self::ELEMENTS['destination'],
        '#relical-job-runs',
        '#relical-job-keep',
    ];

    /**
     * Plesk's forgery token in a rendered Plesk form, for a control of the
     * page that posts as a Plesk form would (Run now); '' when it has none.
     */
    public static function formToken(string $formHtml): string
    {
        if (preg_match('/<input\b[^>]*\bname="forgery_protection_token"[^>]*>/', $formHtml, $input) !== 1
            || preg_match('/\bvalue="([0-9A-Fa-f]+)"/', $input[0], $value) !== 1) {
            return '';
        }

        return $value[1];
    }

    /**
     * Add job's posted values as jobs.php add's payload fields. The form
     * has no Runs row and no Keep everything yet: the job gets the blank
     * job's Runs (BackupJobRules::DEFAULT_RUNS) and the Keep table.
     *
     * @param callable(string): mixed $value the form's value of an element name
     * @return array{name: string, sources: list<string>, leave_out_logs: bool, destination: string, runs: array<string, int|string>, keep: array<string, string|bool>}
     */
    public static function posted(callable $value): array
    {
        $text = static fn (string $element): string => is_string($v = $value($element)) ? $v : '';
        $sources = $value(self::ELEMENTS['sources']);
        $sources = is_array($sources) ? array_values(array_filter($sources, static fn ($s): bool => is_string($s) && isset(self::SOURCE_LABELS[$s]))) : [];
        $keep = [];
        foreach (self::KEEP_ELEMENTS as $tier => $element) {
            $keep[$tier] = trim($text($element));
        }

        return [
            'name' => $text(self::ELEMENTS['name']),
            'sources' => array_values(array_intersect(array_keys(self::SOURCE_LABELS), $sources)),
            'leave_out_logs' => in_array($text(self::ELEMENTS['leave_out_logs']), ['1', 'on', 'true'], true),
            'destination' => $text(self::ELEMENTS['destination']),
            'runs' => BackupJobRules::DEFAULT_RUNS,
            'keep' => $keep + ['everything' => false],
        ];
    }

    /**
     * Each refused field and the element its message stands under: the
     * refusals of BackupJobRules, word for word, with Keep's under the count
     * that is wrong, or under Last when every count is 0.
     *
     * @param array<string, string> $errors BackupJobRules::errors() or jobs.php's `errors`
     * @param array<string, string> $keep   the posted counts
     * @return array<string, string> element name => message
     */
    public static function errorElements(array $errors, array $keep): array
    {
        $out = [];
        foreach ($errors as $field => $message) {
            if ($field !== 'keep') {
                $out[self::ELEMENTS[$field] ?? self::ELEMENTS['name']] = $message;
                continue;
            }
            $bad = [];
            foreach (self::KEEP_ELEMENTS as $tier => $element) {
                if (preg_match('/^[0-9]{1,3}$/D', trim((string) ($keep[$tier] ?? ''))) !== 1) {
                    $bad[] = $element;
                }
            }
            if ($bad === []) {
                $out[self::KEEP_ELEMENTS['last']] = $message;
            }
            foreach ($bad as $element) {
                $out[$element] = BackupJobRules::KEEP_RANGE;
            }
        }

        return $out;
    }

    /** jobs.php add's payload: printable ASCII JSON (non-ASCII escaped as \u). */
    public static function addPayload(array $posted): string
    {
        return (string) json_encode($posted, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    }

    /**
     * jobs.php set's payload: the revision the page was built from, the
     * new name and the job's Runs as saved (the page cannot change them
     * yet).
     *
     * @param ?array<string, int|string> $runs
     */
    public static function setPayload(int $rev, string $name, ?array $runs): string
    {
        return (string) json_encode(['rev' => $rev, 'name' => $name, 'runs' => $runs], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    }

    /**
     * What Add job's page script needs: the element names, the order of
     * the rows, the Keep counts in the order of the Keep row, the G13 line
     * and the group line above the Back up ticks.
     */
    public static function formScript(): array
    {
        return [
            'names' => self::ELEMENTS + self::KEEP_ELEMENTS,
            'order' => self::FORM_ORDER,
            'keep' => array_values(self::KEEP_ELEMENTS),
            'g13' => self::G13_HOURLY_ZERO,
            'group' => self::SOURCE_GROUP,
        ];
    }

    // ----- messages -----

    /** After Save, on Add job and on the job page. */
    public static function saved(string $name): string
    {
        return sprintf('Job %s saved', $name);
    }

    /** After Run now. */
    public static function started(string $name): string
    {
        return sprintf('%s started. Follow it on the Log.', $name);
    }

    public static function alreadyRunning(string $name): string
    {
        return sprintf('%s is running already. Press Run now again when it has finished.', $name);
    }

    public static function anotherRun(): string
    {
        return 'Another backup run is in progress. Press Run now again when it has finished.';
    }

    public static function notStarted(string $name, string $why): string
    {
        return sprintf('%s could not be started: %s.', $name, rtrim($why, '.'));
    }

    // ----- reading the core and the root scripts -----

    /**
     * The `jobs` of the core's report (contract 0.4.0 "Reading a job"),
     * keyed by job id. A report that cannot be read is no error of the
     * page: `available` false and the message say so.
     *
     * @return array{available: bool, message: string, jobs: array<string, array{ok: bool, failed: int, last_run: ?string, last_success: ?string, warning: string, rows: list<array<string, mixed>>}>}
     */
    public static function results(int $code, string $stdout, bool $timedOut): array
    {
        $none = static fn (string $message): array => ['available' => false, 'message' => $message, 'jobs' => []];
        if ($timedOut) {
            return $none('The results of the job runs could not be read: the report did not finish in time.');
        }
        try {
            $data = json_decode($stdout, true, 32, JSON_THROW_ON_ERROR);
        } catch (Throwable $e) {
            $data = null;
        }
        if (!is_array($data)) {
            return $none(sprintf('The results of the job runs could not be read (exit %d).', $code));
        }
        if (is_string($data['error'] ?? null)) {
            return $none('The results of the job runs could not be read: ' . $data['error']);
        }
        $jobs = [];
        foreach (is_array($data['jobs'] ?? null) ? $data['jobs'] : [] as $entry) {
            if (!is_array($entry) || !is_string($entry['job'] ?? null)) {
                continue;
            }
            $jobs[$entry['job']] = [
                'ok' => ($entry['ok'] ?? false) === true,
                'failed' => is_int($entry['failed'] ?? null) ? max(0, $entry['failed']) : 0,
                'last_run' => is_string($entry['last_run'] ?? null) && $entry['last_run'] !== '' ? $entry['last_run'] : null,
                'last_success' => is_string($entry['last_success'] ?? null) && $entry['last_success'] !== '' ? $entry['last_success'] : null,
                'warning' => is_string($entry['warning'] ?? null) ? $entry['warning'] : '',
                'rows' => array_values(array_filter(is_array($entry['rows'] ?? null) ? $entry['rows'] : [], 'is_array')),
            ];
        }

        return ['available' => true, 'message' => '', 'jobs' => $jobs];
    }

    /**
     * running.php's answer: whether a run holds relical.lock and which
     * jobs' locks are held.
     *
     * @param ?array<mixed> $data
     * @return array{known: bool, running: bool, jobs: list<string>, message: string}
     */
    public static function locks(?array $data, string $error): array
    {
        if (!is_array($data) || !is_bool($data['running'] ?? null)) {
            return ['known' => false, 'running' => false, 'jobs' => [], 'message' => 'Whether a run is in progress could not be read: ' . $error];
        }
        $jobs = array_values(array_filter(is_array($data['jobs'] ?? null) ? $data['jobs'] : [], static fn ($id): bool => is_string($id) && preg_match(BackupJobRules::ID, $id) === 1));

        return ['known' => true, 'running' => $data['running'], 'jobs' => $jobs, 'message' => ''];
    }

    /** Whether Run now of $id must wait: its own run, or any other run holding relical.lock. */
    public static function busy(string $id, array $locks): ?string
    {
        if (in_array($id, $locks['jobs'], true)) {
            return 'job';
        }

        return $locks['running'] ? 'run' : null;
    }

    /**
     * Run now's decision for job $id. Nothing is read or started unless Plesk's form,
     * with its forgery token, is valid ($formValid). Then the locks
     * (running.php, through $locks) are read: while this job's lock or
     * relical.lock is held, or when they cannot be read, nothing starts;
     * else $start starts the run and answers null, or why it did not
     * start. The answer is the message for the page (level '' when there
     * is none) and whether the run was started.
     *
     * @param callable(): array{known: bool, running: bool, jobs: list<string>, message: string} $locks
     * @param callable(): ?string $start
     * @return array{level: string, message: string, started: bool}
     */
    public static function runNow(bool $formValid, string $id, string $name, callable $locks, callable $start): array
    {
        if (!$formValid) {
            return ['level' => '', 'message' => '', 'started' => false];
        }
        $held = $locks();
        if (!$held['known']) {
            return ['level' => 'error', 'message' => self::notStarted($name, $held['message']), 'started' => false];
        }
        $busy = self::busy($id, $held);
        if ($busy === 'job') {
            return ['level' => 'warning', 'message' => self::alreadyRunning($name), 'started' => false];
        }
        if ($busy === 'run') {
            return ['level' => 'warning', 'message' => self::anotherRun(), 'started' => false];
        }
        $why = $start();
        if ($why !== null) {
            return ['level' => 'error', 'message' => self::notStarted($name, $why), 'started' => false];
        }

        return ['level' => 'info', 'message' => self::started($name), 'started' => true];
    }

    /**
     * A pill's word and its colour class.
     *
     * @return array{word: string, class: string}
     */
    public static function pill(string $word): array
    {
        return ['word' => $word, 'class' => 'relical-pill-' . (self::PILLS[$word] ?? 'off')];
    }

    // ----- internals -----

    /**
     * The Last run of job $id: Running while its lock or relical.lock is
     * held, else the report's result: OK, Warning or Failed with its time
     * and reason, or no pill before the first run.
     *
     * @return array{word: string, class: string, time: string, reason: string}
     */
    private static function lastRun(string $id, array $results, array $locks, DateTimeZone $zone): array
    {
        $busy = self::busy($id, $locks);
        if ($busy !== null) {
            return self::pill('Running') + ['time' => '', 'reason' => $busy === 'run' ? 'another backup run is in progress' : ''];
        }
        $result = $results['jobs'][$id] ?? null;
        if (!$results['available'] || !is_array($result) || $result['last_run'] === null) {
            return ['word' => '', 'class' => '', 'time' => '', 'reason' => $results['available'] ? '' : $results['message']];
        }
        $time = DestinationsView::time($result['last_run'], $zone);
        if (!$result['ok']) {
            return self::pill('Failed') + ['time' => $time, 'reason' => self::failure($result)];
        }
        if ($result['warning'] !== '') {
            return self::pill('Warning') + ['time' => $time, 'reason' => $result['warning']];
        }

        return self::pill('OK') + ['time' => $time, 'reason' => ''];
    }

    /** The first failed row ("example.test db:example_wp: <error>"), else the report's warning. */
    private static function failure(array $result): string
    {
        foreach ($result['rows'] as $row) {
            if (($row['ok'] ?? true) === false) {
                $what = trim(sprintf('%s %s', is_string($row['subscription'] ?? null) ? $row['subscription'] : '', is_string($row['unit'] ?? null) ? $row['unit'] : ''));
                $error = is_string($row['error'] ?? null) && $row['error'] !== '' ? $row['error'] : 'failed';

                return $what !== '' ? $what . ': ' . $error : $error;
            }
        }

        return $result['warning'];
    }

    /** @param array<string, string> $destinations */
    private static function destinationName(array $record, array $destinations): string
    {
        $id = (string) ($record['destination'] ?? '');

        return $destinations[$id] ?? $id;
    }
}
