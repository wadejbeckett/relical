<?php

declare(strict_types=1);

namespace Noiz\Relical;

use RuntimeException;

/**
 * Where the panel's long archive jobs (archive-job.php, ArchiveJob) keep
 * their state, in the extension's var dir (`pm_Context::getVarDir()`) plus
 * `jobs/`, 0700 root, so the web process reads it only through root
 * scripts:
 *
 * - `<job id>.json` (0600): one record per job, written by archive-job.php
 *   when the job starts and again when it ends. It does not depend on the
 *   page that started the job: closing the browser changes nothing.
 * - `run-<subscription>.lock`: held (flock) by archive-job.php for as long
 *   as a job of the subscription runs; one archive job per subscription at
 *   a time.
 *
 * The start log of a detached start (JobStartLog) is not here: the web
 * process's shell writes it before root is involved.
 *
 * Asking whether a lock is held reads /proc/locks (Status) and takes no
 * lock, so asking never makes a job that is just starting fail as busy.
 */
final class JobStore
{
    /** Records older than this are removed when the next job starts. */
    public const MAX_AGE = 30 * 86400;

    private string $dir;

    /** @var callable(): string */
    private $procLocks;

    /** @param ?callable(): string $procLocks reads /proc/locks (replaceable in tests) */
    public function __construct(string $dir, ?callable $procLocks = null)
    {
        $this->dir = rtrim($dir, '/');
        $this->procLocks = $procLocks ?? static fn (): string => (string) @file_get_contents('/proc/locks');
    }

    public static function fromPlesk(): self
    {
        return new self(rtrim((string) \pm_Context::getVarDir(), '/') . '/jobs');
    }

    public function ensure(): void
    {
        RootFile::ensureDir($this->dir, 0700);
    }

    public function recordPath(string $id): string
    {
        return $this->dir . '/' . Command::taskId($id) . '.json';
    }

    public function lockPath(string $subscription): string
    {
        return $this->dir . '/run-' . Command::domain($subscription) . '.lock';
    }

    // ----- the job lock -----

    /**
     * Takes the subscription's job lock without waiting.
     *
     * @return resource|null the held lock (keep it open until the job ends), or null while another job of the subscription runs
     */
    public function lock(string $subscription)
    {
        $path = $this->lockPath($subscription);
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
        if (!flock($handle, LOCK_EX | LOCK_NB)) {
            fclose($handle);
            return null;
        }

        return $handle;
    }

    /** @param resource $lock from lock() */
    public static function unlock($lock): void
    {
        flock($lock, LOCK_UN);
        fclose($lock);
    }

    /** Whether a job of the subscription is running now. */
    public function isRunning(string $subscription): bool
    {
        $stat = $this->statOf($this->lockPath($subscription));

        return $stat !== null && Status::lockHeld(($this->procLocks)(), $stat[0], $stat[1]);
    }

    /**
     * Whether a running job's core command is waiting for an archive lock:
     * the run lock of the job's archive (`<archive state>/<id>/run.lock`)
     * is held by a process other than the job's own core command (an
     * hourly archive run, or another command on that archive). Unknown
     * (false) while the record names no archive or no process id.
     *
     * @param array<string, mixed> $record
     */
    public function waiting(array $record, string $archiveStateDir = Paths::ARCHIVE_STATE_DIR): bool
    {
        if (($record['state'] ?? null) !== 'running' || !is_int($record['pid'] ?? null) || !is_string($record['archive'] ?? null)) {
            return false;
        }
        try {
            $archive = Command::archiveId($record['archive']);
        } catch (\InvalidArgumentException $e) {
            return false;
        }
        $stat = $this->statOf(rtrim($archiveStateDir, '/') . '/' . $archive . '/run.lock');
        if ($stat === null) {
            return false;
        }
        foreach (Status::lockHolders(($this->procLocks)(), $stat[0], $stat[1]) as $pid) {
            if ($pid !== $record['pid']) {
                return true;
            }
        }

        return false;
    }

    // ----- records -----

    /** @return ?array<string, mixed> the record, or null when there is none */
    public function read(string $id): ?array
    {
        $path = $this->recordPath($id);
        if (is_link($path) || !is_file($path)) {
            return null;
        }
        $data = json_decode((string) @file_get_contents($path), true);

        return is_array($data) && ($data['id'] ?? null) === $id ? $data : null;
    }

    /** Whether anything (a record, a link, a directory) is at the job id's record path. */
    public function exists(string $id): bool
    {
        $path = $this->recordPath($id);
        clearstatcache(true, $path);

        return file_exists($path) || is_link($path);
    }

    /**
     * The first record of a job; never replaces one.
     *
     * @param array<string, mixed> $record with a valid `id`
     * @return bool false when a job with this id exists already (left as it is)
     */
    public function create(array $record): bool
    {
        return RootFile::writeNew($this->recordPath((string) ($record['id'] ?? '')), self::encode($record));
    }

    /** @param array<string, mixed> $record with a valid `id` */
    public function write(array $record): void
    {
        RootFile::write($this->recordPath((string) ($record['id'] ?? '')), self::encode($record));
    }

    /**
     * Every readable record (malformed ones and links are left out).
     *
     * @return list<array<string, mixed>>
     */
    public function records(): array
    {
        $out = [];
        foreach (glob($this->dir . '/j*.json') ?: [] as $path) {
            if (is_link($path) || !is_file($path)) {
                continue;
            }
            $data = json_decode((string) @file_get_contents($path), true);
            if (is_array($data) && ($data['id'] ?? null) === basename($path, '.json')) {
                $out[] = $data;
            }
        }

        return $out;
    }

    /** Removes records older than MAX_AGE. @return int how many were removed */
    public function prune(int $now): int
    {
        $removed = 0;
        foreach (glob($this->dir . '/j*.json') ?: [] as $path) {
            $mtime = @filemtime($path);
            if (!is_link($path) && is_file($path) && $mtime !== false && $now - $mtime > self::MAX_AGE && @unlink($path)) {
                $removed++;
            }
        }

        return $removed;
    }

    // ----- helpers -----

    /** @param array<string, mixed> $record */
    private static function encode(array $record): string
    {
        return json_encode($record, JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR) . "\n";
    }

    /** @return ?array{int, int} the device and inode of a regular file (never through a link) */
    private function statOf(string $path): ?array
    {
        clearstatcache(true, $path);
        if (is_link($path) || !is_file($path)) {
            return null;
        }
        $stat = @stat($path);

        return $stat === false ? null : [(int) $stat['dev'], (int) $stat['ino']];
    }
}
