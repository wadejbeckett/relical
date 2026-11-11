<?php

declare(strict_types=1);

namespace Noiz\Relical;

use RuntimeException;

/**
 * Which runs hold their locks now, as running.php reports it: the run lock
 * relical.lock, which every core run holds (the nightly run, Back up now,
 * a job's run), and each job's own locks/job-<id>.lock, which only a run
 * of that job holds (core/internal/job/jobs.go JobLock). Read from
 * /proc/locks; no lock is taken, so asking never stops a run that is just
 * starting.
 *
 * A server where no job lock is held answers `{"running": bool}` exactly
 * as 0.3.0 did; `jobs` is there only when a job's lock is held.
 */
final class RunLocks
{
    /**
     * @param string                $runLock   relical.lock (Paths::LOCK)
     * @param string                $locksDir  the folder of the job locks (Paths::LOCKS_DIR)
     * @param callable(): string    $procLocks the contents of /proc/locks; throws a RuntimeException when it cannot be read
     * @return array{running: bool, jobs?: list<string>} `jobs`: the ids whose lock is held, sorted
     * @throws RuntimeException when /proc/locks cannot be read
     */
    public static function read(string $runLock, string $locksDir, callable $procLocks): array
    {
        clearstatcache();
        $run = is_file($runLock) ? @stat($runLock) : false;
        $jobs = [];
        foreach (glob(rtrim($locksDir, '/') . '/' . Paths::JOB_LOCK_PREFIX . '*' . Paths::JOB_LOCK_SUFFIX) ?: [] as $path) {
            $id = substr(basename($path), strlen(Paths::JOB_LOCK_PREFIX), -strlen(Paths::JOB_LOCK_SUFFIX));
            if (preg_match(BackupJobRules::ID, $id) !== 1 || is_link($path) || !is_file($path)) {
                continue;
            }
            $stat = @stat($path);
            if ($stat !== false) {
                $jobs[$id] = $stat;
            }
        }
        if ($run === false && $jobs === []) {
            return ['running' => false];
        }

        $locks = $procLocks();
        $out = ['running' => $run !== false && Status::lockHeld($locks, (int) $run['dev'], (int) $run['ino'])];
        $held = [];
        foreach ($jobs as $id => $stat) {
            if (Status::lockHeld($locks, (int) $stat['dev'], (int) $stat['ino'])) {
                $held[] = (string) $id;
            }
        }
        sort($held, SORT_STRING);
        if ($held !== []) {
            $out['jobs'] = $held;
        }

        return $out;
    }

    /** /proc/locks, for running.php. */
    public static function procLocks(): string
    {
        $locks = @file_get_contents('/proc/locks');
        if ($locks === false) {
            throw new RuntimeException('could not read /proc/locks');
        }

        return $locks;
    }
}
