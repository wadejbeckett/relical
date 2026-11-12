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

    /** The refusal of a change built from an older revision. */
    public const STALE = 'this job was changed since the page was opened; open it again and repeat the change';

    private string $dir;
    private PanelAudit $audit;
    /** @var callable(): string */
    private $now;
    private float $lockWait;
    /** @var callable(): bool */
    private $isRoot;

    /**
     * @param ?callable(): string $now    the time as the contract writes it
     * @param ?callable(): bool   $isRoot whether this process runs as root
     */
    public function __construct(string $dir, PanelAudit $audit, ?callable $now = null, float $lockWait = self::LOCK_WAIT, ?callable $isRoot = null)
    {
        $this->dir = rtrim($dir, '/');
        $this->audit = $audit;
        $this->now = $now ?? static fn (): string => gmdate('Y-m-d\TH:i:s\Z');
        $this->lockWait = $lockWait;
        $this->isRoot = $isRoot ?? static fn (): bool => function_exists('posix_geteuid') && posix_geteuid() === 0;
    }

    public static function fromPlesk(): self
    {
        return new self(Paths::BACKUP_JOBS_DIR, PanelAudit::fromPlesk());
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
            $ids = $this->files();
            $values = BackupJobRules::values($input, $destinations);
            $id = $this->nextId($ids);
            $line['job'] = $id;
            $record = BackupJobRules::create($id, $values, Command::actor($actor), ($this->now)());
            $this->writeFile($this->path($id), BackupJobRules::encode($record));
            $line['after'] = self::audit($record);

            return $record;
        });
    }

    /**
     * Gives a job built from revision $rev a new name and Runs
     * (BackupJobRules::changed()). Nothing else of a saved job changes in
     * this version.
     *
     * @param ?array<string, int|string> $runs BackupJobRules::setPayload()'s runs
     * @return array<string, mixed> the record as written
     * @throws BackupJobRefused when the name is refused
     */
    public function set(string $id, string $actor, int $rev, mixed $name, ?array $runs): array
    {
        return $this->change('job-set', $id, $actor, $rev, fn (array $record, string $actor, string $now): array => BackupJobRules::changed($record, $name, $runs, $actor, $now));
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
     * The next id: one above the highest record file, so an id is never
     * given twice while its file is there.
     *
     * @param list<string> $ids
     */
    private function nextId(array $ids): string
    {
        $highest = 0;
        foreach ($ids as $id) {
            $highest = max($highest, (int) substr($id, 1));
        }
        if ($highest >= 999999999) {
            throw new RuntimeException('no job id is left');
        }

        return 'j' . ($highest + 1);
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
