<?php

declare(strict_types=1);

namespace Noiz\Relical;

use InvalidArgumentException;
use RuntimeException;
use Throwable;

/**
 * Reads and writes the backup job records as root: one BackupJobRules
 * record per job, `<dir>/<id>.json`, 0600 in a 0700 directory. Modelled on
 * DestinationStore and SettingsStore:
 *
 * - every write runs only as root (the web process reads and writes these
 *   files only through the root script jobs.php);
 * - every write holds one lock for all records (flock of `<dir>.lock`), so
 *   two pages never take the same id;
 * - a new id comes from the issued-ids ledger (`/etc/relical/ids.json`,
 *   `{"version": 1, "job": <highest job number ever issued>}`), written
 *   before the record, so an id is never given twice, not even after its
 *   record was removed by hand: a job's forget selects its snapshots by
 *   the tag `job:<id>`, and a second job with the same id would thin the
 *   first one's backups. Without a ledger it is seeded from every id the
 *   server still names (nextId());
 * - a change built from an older `rev` than the record's is refused;
 * - every write appends one line to the panel audit (PanelAudit) with the
 *   record before and after and the result, refusals included; the audit
 *   file is opened before anything changes;
 * - a record file that cannot be read is never overwritten, and no job is
 *   added while it is there (the configuration could not be written).
 *
 * A refusal is an InvalidArgumentException with a plain message (a
 * BackupJobRefused for the fields of the form); a file that cannot be
 * read, a lock that stays busy (SettingsBusy) or a failed write is a
 * RuntimeException.
 */
final class BackupJobStore
{
    /** How long a write waits for another writer, in seconds. */
    public const LOCK_WAIT = 10.0;

    /** The highest job number ever given (j999999999). */
    private const ID_MAX = 999999999;
    /** The issued-ids ledger's version. */
    private const LEDGER_VERSION = 1;

    /** The refusal of a change built from an older revision. */
    public const STALE = 'this job was changed since the page was opened; open it again and repeat the change';

    private string $dir;
    private PanelAudit $audit;
    /** @var callable(): string */
    private $now;
    private float $lockWait;
    /** @var callable(): bool */
    private $isRoot;
    private ?string $ledger;
    private ?string $config;
    private ?string $stateDir;

    /**
     * $ledger, $config and $stateDir are the issued-ids ledger, config.json
     * and the core's state folder (state-jobs.json, jobs-copied.json).
     * They have no default: only fromPlesk() passes the server's, and a
     * store built without them reads and changes jobs but adds none.
     *
     * @param ?callable(): string $now    the time as the contract writes it
     * @param ?callable(): bool   $isRoot whether this process runs as root
     */
    public function __construct(
        string $dir,
        PanelAudit $audit,
        ?callable $now = null,
        float $lockWait = self::LOCK_WAIT,
        ?callable $isRoot = null,
        ?string $ledger = null,
        ?string $config = null,
        ?string $stateDir = null
    ) {
        $this->dir = rtrim($dir, '/');
        $this->audit = $audit;
        $this->now = $now ?? static fn (): string => gmdate('Y-m-d\TH:i:s\Z');
        $this->lockWait = $lockWait;
        $this->isRoot = $isRoot ?? static fn (): bool => function_exists('posix_geteuid') && posix_geteuid() === 0;
        $this->ledger = $ledger;
        $this->config = $config;
        $this->stateDir = $stateDir === null ? null : rtrim($stateDir, '/');
    }

    public static function fromPlesk(): self
    {
        return new self(Paths::BACKUP_JOBS_DIR, PanelAudit::fromPlesk(), null, self::LOCK_WAIT, null, Paths::JOB_IDS, Paths::CONFIG, Paths::STATE_DIR);
    }

    public function path(string $id): string
    {
        return $this->dir . '/' . BackupJobRules::id($id) . '.json';
    }

    // ----- reads -----

    /**
     * Every record, by name. A record file that cannot be read fails the
     * whole read, so nothing is ever rendered or listed without it.
     *
     * @return list<array<string, mixed>>
     */
    public function all(): array
    {
        if (is_link($this->dir)) {
            throw new RuntimeException(sprintf('%s is a symbolic link', $this->dir));
        }
        $records = [];
        foreach ($this->files() as $id) {
            $record = $this->get($id);
            if ($record !== null) {
                $records[] = $record;
            }
        }
        usort($records, static fn (array $a, array $b): int => [mb_strtolower($a['name'], 'UTF-8'), $a['id']] <=> [mb_strtolower($b['name'], 'UTF-8'), $b['id']]);

        return $records;
    }

    /**
     * Whether a job record file is there, readable or not: while one is,
     * the jobs timer is installed (Installer). False only when the
     * directory is missing or holds no record file.
     *
     * @throws RuntimeException when the directory cannot be listed (a
     *                          symbolic link, not a directory, no access),
     *                          which the installer counts as a job
     */
    public function hasRecords(): bool
    {
        if (is_link($this->dir)) {
            throw new RuntimeException(sprintf('%s is a symbolic link', $this->dir));
        }
        clearstatcache(true, $this->dir);
        if (!file_exists($this->dir)) {
            return false;
        }
        $entries = @scandir($this->dir);
        if ($entries === false) {
            throw new RuntimeException(sprintf('could not list %s', $this->dir));
        }
        foreach ($entries as $entry) {
            if (str_ends_with($entry, '.json') && preg_match(BackupJobRules::GENERATED_ID, substr($entry, 0, -strlen('.json'))) === 1) {
                return true;
            }
        }

        return false;
    }

    /** @return ?array<string, mixed> */
    public function get(string $id): ?array
    {
        $path = $this->path($id);
        if (is_link($path)) {
            throw new RuntimeException(sprintf('%s is a symbolic link', $path));
        }
        if (!file_exists($path)) {
            return null;
        }
        $json = @file_get_contents($path);
        if ($json === false) {
            throw new RuntimeException(sprintf('could not read %s', $path));
        }
        try {
            return BackupJobRules::decode($json, $id);
        } catch (InvalidArgumentException $e) {
            throw new RuntimeException(sprintf('%s cannot be read (%s); it is left as it is', $path, $e->getMessage()));
        }
    }

    /**
     * The record, or a refusal naming the id.
     *
     * @return array<string, mixed>
     */
    public function require(string $id): array
    {
        $record = $this->get($id);
        if ($record === null) {
            throw new InvalidArgumentException(sprintf('there is no job %s', $id));
        }

        return $record;
    }

    // ----- writes -----

    /**
     * Stores a new job from the Add job form's values (or a Duplicate's),
     * on, its Runs counting from now. Any number of jobs may be stored;
     * none while a record file cannot be read. $destinations are the ids
     * of the destination records the job may write to.
     *
     * @param array<string, mixed> $input  BackupJobRules::addPayload()
     * @param list<string>         $destinations
     * @return array<string, mixed> the record as written
     * @throws BackupJobRefused for the form's fields
     */
    public function add(string $actor, array $input, array $destinations): array
    {
        return $this->audited('job-add', $actor, null, function (array &$line) use ($actor, $input, $destinations): array {
            $this->all();
            $values = BackupJobRules::values($input, $destinations);
            $id = $this->nextId();
            $line['job'] = $id;
            $record = BackupJobRules::create($id, $values, Command::actor($actor), ($this->now)());
            $this->writeFile($this->path($id), BackupJobRules::encode($record));
            $line['after'] = self::audit($record);

            return $record;
        });
    }

    /**
     * Gives a job built from revision $rev a new name, Runs and Leave out
     * log files (BackupJobRules::changed(), within changeable()). Nothing
     * else of a saved job changes in this version.
     *
     * @param ?array<string, int|string> $runs BackupJobRules::setPayload()'s runs
     * @return array<string, mixed> the record as written
     * @throws BackupJobRefused when the name is refused
     */
    public function set(string $id, string $actor, int $rev, mixed $name, ?array $runs, bool $leaveOutLogs): array
    {
        return $this->change('job-set', $id, $actor, $rev, fn (array $record, string $actor, string $now): array => BackupJobRules::changed($record, $name, $runs, $leaveOutLogs, $actor, $now));
    }

    /**
     * Turn off: the job built from revision $rev runs no more until it is
     * turned on; what it stored stays (BackupJobRules::switched()).
     *
     * @return array<string, mixed> the record as written
     */
    public function turnOff(string $id, string $actor, int $rev): array
    {
        return $this->change('job-off', $id, $actor, $rev, fn (array $record, string $actor, string $now): array => BackupJobRules::switched($record, false, $actor, $now));
    }

    /**
     * Turn on: the job built from revision $rev runs again, its Runs
     * counting from now (BackupJobRules::switched()).
     *
     * @return array<string, mixed> the record as written
     */
    public function turnOn(string $id, string $actor, int $rev): array
    {
        return $this->change('job-on', $id, $actor, $rev, fn (array $record, string $actor, string $now): array => BackupJobRules::switched($record, true, $actor, $now));
    }

    // ----- internals -----

    /**
     * One change of a saved job built from revision $rev, a stale one
     * refused, under the lock with its audit line.
     *
     * @param callable(array<string, mixed>, string, string): array<string, mixed> $change the record, the actor and the present
     * @return array<string, mixed> the record as written
     */
    private function change(string $kind, string $id, string $actor, int $rev, callable $change): array
    {
        return $this->audited($kind, $actor, $id, function (array &$line) use ($id, $actor, $rev, $change): array {
            $record = $this->require($id);
            if ($record['rev'] !== $rev) {
                throw new InvalidArgumentException(self::STALE);
            }
            $line['before'] = self::audit($record);
            $new = $change($record, Command::actor($actor), ($this->now)());
            $this->writeFile($this->path($id), BackupJobRules::encode($new));
            $line['after'] = self::audit($new);

            return $new;
        });
    }

    /**
     * The ids of every record file there is, readable or not.
     *
     * @return list<string>
     */
    private function files(): array
    {
        $ids = [];
        foreach (glob($this->dir . '/j*.json') ?: [] as $file) {
            $id = basename($file, '.json');
            if (preg_match(BackupJobRules::GENERATED_ID, $id) === 1) {
                $ids[] = $id;
            }
        }
        usort($ids, static fn (string $a, string $b): int => (int) substr($a, 1) <=> (int) substr($b, 1));

        return $ids;
    }

    /**
     * The next id, issued in the ledger before its record is written (under
     * the lock): one above the higher of the ledger and the highest record
     * file. A record removed by hand so never frees its id, and a record
     * write that fails after the ledger leaves the number used.
     *
     * Without a ledger (a server releases 1 to 3 set up) it is seeded from
     * the highest id the server still names: the record files, the `jobs`
     * of config.json, and the top-level keys of the core's state-jobs.json
     * and jobs-copied.json (which the core never clears). Only ids this
     * extension gives count. A seed file that is not there is none; one
     * that is there but cannot be read refuses the add. A ledger that is
     * there is never seeded again: one that is a symbolic link, cannot be
     * read or is not exactly `{"version": 1, "job": <1 to 999999999>}`
     * refuses the add and is left as it is.
     *
     * @throws RuntimeException naming the file that cannot be read
     */
    private function nextId(): string
    {
        if ($this->ledger === null || $this->config === null || $this->stateDir === null) {
            throw new RuntimeException('no job can be added: this store was built without the issued-ids ledger, config.json and state paths');
        }
        $records = 0;
        foreach ($this->files() as $id) {
            $records = max($records, self::number($id));
        }
        $issued = $this->readLedger();
        if ($issued === null) {
            $issued = max(
                $this->configIds(),
                $this->stateIds($this->stateDir . '/state-jobs.json'),
                $this->stateIds($this->stateDir . '/jobs-copied.json')
            );
        }
        $highest = max($issued, $records);
        if ($highest >= self::ID_MAX) {
            throw new RuntimeException('no job id is left');
        }
        $next = $highest + 1;
        RootFile::ensureDir(dirname($this->ledger), 0700);
        RootFile::write($this->ledger, json_encode(['version' => self::LEDGER_VERSION, 'job' => $next], JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR) . "\n", 0600);

        return 'j' . $next;
    }

    /** The highest job number the ledger holds, or null when there is no ledger. */
    private function readLedger(): ?int
    {
        $path = (string) $this->ledger;
        if (is_link($path)) {
            throw new RuntimeException(sprintf('%s is a symbolic link; it is left as it is', $path));
        }
        clearstatcache(true, $path);
        if (!file_exists($path)) {
            return null;
        }
        $json = is_file($path) ? @file_get_contents($path) : false;
        if ($json === false) {
            throw new RuntimeException(sprintf('could not read %s; it is left as it is', $path));
        }
        try {
            $f = StrictJson::fields(StrictJson::object($json, 'the issued-ids ledger'), ['version', 'job'], 'the issued-ids ledger');
            StrictJson::int($f['version'], self::LEDGER_VERSION, self::LEDGER_VERSION, 'the ledger\'s version');

            return StrictJson::int($f['job'], 1, self::ID_MAX, 'the ledger\'s job');
        } catch (InvalidArgumentException $e) {
            throw new RuntimeException(sprintf('%s cannot be read (%s); it is left as it is', $path, $e->getMessage()));
        }
    }

    /** The highest job number in the `jobs` of config.json; 0 when there is none. */
    private function configIds(): int
    {
        $config = $this->readObject((string) $this->config);
        if ($config === null || !array_key_exists('jobs', $config)) {
            return 0;
        }
        $jobs = $config['jobs'];
        if (!is_array($jobs) || !array_is_list($jobs)) {
            throw new RuntimeException(sprintf('%s cannot be read (its jobs are not a list)', $this->config));
        }
        $highest = 0;
        foreach ($jobs as $job) {
            if (!is_array($job) || !is_string($job['id'] ?? null)) {
                throw new RuntimeException(sprintf('%s cannot be read (a job without an id)', $this->config));
            }
            $highest = max($highest, self::number($job['id']));
        }

        return $highest;
    }

    /** The highest job number among the top-level keys of a core state file; 0 when there is none. */
    private function stateIds(string $path): int
    {
        $state = $this->readObject($path);
        $highest = 0;
        foreach (array_keys($state ?? []) as $id) {
            $highest = max($highest, self::number((string) $id));
        }

        return $highest;
    }

    /**
     * A JSON object file as an array, or null when it is not there.
     *
     * @return ?array<string, mixed>
     * @throws RuntimeException when it is there but cannot be read or is not one JSON object
     */
    private function readObject(string $path): ?array
    {
        clearstatcache(true, $path);
        if (!file_exists($path) && !is_link($path)) {
            return null;
        }
        $json = is_file($path) ? @file_get_contents($path) : false;
        if ($json === false) {
            throw new RuntimeException(sprintf('could not read %s, so no job id can be given', $path));
        }
        try {
            $value = json_decode($json, false, 512, JSON_THROW_ON_ERROR | JSON_BIGINT_AS_STRING);
        } catch (\JsonException $e) {
            throw new RuntimeException(sprintf('%s cannot be read (not valid JSON), so no job id can be given', $path));
        }
        if (!$value instanceof \stdClass) {
            throw new RuntimeException(sprintf('%s cannot be read (not a JSON object), so no job id can be given', $path));
        }

        return json_decode($json, true, 512, JSON_THROW_ON_ERROR | JSON_BIGINT_AS_STRING);
    }

    /** The number of a job id this extension gives (j1 is 1); 0 for any other id. */
    private static function number(string $id): int
    {
        return preg_match(BackupJobRules::GENERATED_ID, $id) === 1 ? (int) substr($id, 1) : 0;
    }

    /**
     * What the audit keeps of a record: every field of the job and its
     * revision.
     *
     * @param array<string, mixed> $record
     * @return array<string, mixed>
     */
    private static function audit(array $record): array
    {
        return ['rev' => $record['rev']] + BackupJobRules::configEntry($record);
    }

    /**
     * Runs one write under the lock with its audit line.
     *
     * @param callable(array<string, mixed>&): array<string, mixed> $write
     * @return array<string, mixed>
     */
    private function audited(string $kind, string $actor, ?string $id, callable $write): array
    {
        if (!($this->isRoot)()) {
            throw new RuntimeException('the job records are written only as root, through jobs.php');
        }
        $handle = $this->audit->open();
        $line = [
            'actor' => $actor, 'kind' => $kind, 'subscription' => null, 'domain' => null, 'job' => $id,
            'before' => null, 'after' => null, 'request' => null, 'source_address' => null, 'result' => 'ok',
        ];
        try {
            $out = $this->locked(function () use ($write, &$line): array {
                return $write($line);
            });
        } catch (InvalidArgumentException $e) {
            $line['after'] = null;
            $line['result'] = 'refused: ' . $e->getMessage();
            $this->audit->write($handle, $line);
            fclose($handle);
            throw $e;
        } catch (Throwable $e) {
            $line['after'] = null;
            $line['result'] = 'failed: ' . $e->getMessage();
            $this->audit->write($handle, $line);
            fclose($handle);
            throw $e;
        }
        try {
            $this->audit->write($handle, $line);
        } finally {
            fclose($handle);
        }

        return $out;
    }

    private function writeFile(string $path, string $content): void
    {
        RootFile::ensureDir(dirname($path), 0700);
        RootFile::write($path, $content, 0600);
    }

    /**
     * @template T
     * @param callable(): T $fn
     * @return T
     */
    private function locked(callable $fn): mixed
    {
        $path = $this->dir . '.lock';
        RootFile::ensureDir(dirname($path), 0700);
        if (is_link($path)) {
            throw new RuntimeException(sprintf('%s is a symbolic link', $path));
        }
        $previousUmask = umask(0077);
        try {
            $handle = @fopen($path, 'c');
        } finally {
            umask($previousUmask);
        }
        if ($handle === false) {
            throw new RuntimeException(sprintf('could not open %s', $path));
        }
        try {
            $deadline = microtime(true) + $this->lockWait;
            while (!flock($handle, LOCK_EX | LOCK_NB)) {
                if (microtime(true) >= $deadline) {
                    throw new SettingsBusy('busy: another change to the jobs is being saved; try again in a moment');
                }
                usleep(50000);
            }
            try {
                return $fn();
            } finally {
                flock($handle, LOCK_UN);
            }
        } finally {
            fclose($handle);
        }
    }
}
