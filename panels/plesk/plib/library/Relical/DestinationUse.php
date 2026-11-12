<?php

declare(strict_types=1);

namespace Noiz\Relical;

use InvalidArgumentException;
use RuntimeException;

/**
 * Which backup jobs use a destination record, for DestinationSave as root:
 *
 * - while a job record names the destination, its host, port, user and
 *   path cannot be changed (CONNECTION_FIXED): the job's copies stay where
 *   they are, and a destination that pointed elsewhere would make the next
 *   run start new repositories there and leave the copies out of reach.
 *   Its name, its preset and a new host key may still change;
 * - while the run of such a job holds its lock locks/job-<id>.lock
 *   (core/internal/job/jobs.go JobLock), nothing of the destination is
 *   saved or pinned (IN_USE), so a run never sees its known_hosts file or
 *   its repository change under it.
 *
 * hold() takes those job locks itself, exclusive and without waiting, and
 * keeps them until release(): the check and the write are one step, and a
 * run of the job that starts meanwhile is refused by the core as a second
 * start of a running job is. The process ending releases them too.
 */
final class DestinationUse
{
    /** The refusal of a change of where a destination a job names points. */
    public const CONNECTION_FIXED = 'A job stores its copies here, so the host, port, user and path cannot be changed. Add a new destination instead';

    /** The refusal of a save or a pin while a run of a job that names the destination holds its lock. */
    public const IN_USE = 'A backup is using this destination. Save again when it has finished';

    /** @var callable(): list<array<string, mixed>> */
    private $jobs;
    private string $locksDir;
    /** @var list<resource> the job locks held now */
    private array $held = [];

    /**
     * @param callable(): list<array<string, mixed>> $jobs     BackupJobStore::all()
     * @param string                                  $locksDir the folder of the job locks (Paths::LOCKS_DIR)
     */
    public function __construct(callable $jobs, string $locksDir)
    {
        $this->jobs = $jobs;
        $this->locksDir = rtrim($locksDir, '/');
    }

    public static function fromPlesk(): self
    {
        return new self(static fn (): array => BackupJobStore::fromPlesk()->all(), Paths::LOCKS_DIR);
    }

    public function __destruct()
    {
        $this->release();
    }

    /**
     * The ids of the job records that name the destination, sorted. A job
     * record that cannot be read fails the read (BackupJobStore::all()), so
     * nothing is saved without knowing.
     *
     * @return list<string>
     */
    public function jobsNaming(string $destination): array
    {
        $ids = [];
        foreach (($this->jobs)() as $job) {
            if (($job['destination'] ?? null) === $destination) {
                $ids[] = (string) $job['id'];
            }
        }
        sort($ids, SORT_STRING);

        return $ids;
    }

    /**
     * Refuses a change of host, port, user or path while a job names the
     * destination.
     *
     * @param array<string, mixed>                                      $record the saved record
     * @param array{host: string, port: int, user: string, path: string} $values the values to save
     * @throws InvalidArgumentException CONNECTION_FIXED
     */
    public function refuseMove(array $record, array $values): void
    {
        foreach (['host', 'port', 'user', 'path'] as $field) {
            if ($record['sftp'][$field] !== $values[$field]) {
                if ($this->jobsNaming((string) $record['id']) !== []) {
                    throw new InvalidArgumentException(self::CONNECTION_FIXED);
                }

                return;
            }
        }
    }

    /**
     * Takes the lock of every job that names the destination, without
     * waiting, and keeps them until release(); when a run holds one, takes
     * none and refuses.
     *
     * @throws InvalidArgumentException IN_USE
     * @throws RuntimeException when a lock file cannot be opened
     */
    public function hold(string $destination): void
    {
        $this->release();
        $ids = $this->jobsNaming($destination);
        if ($ids === []) {
            return;
        }
        RootFile::ensureDir($this->locksDir, 0700);
        foreach ($ids as $id) {
            $path = $this->locksDir . '/' . Paths::JOB_LOCK_PREFIX . BackupJobRules::id($id) . Paths::JOB_LOCK_SUFFIX;
            if (is_link($path)) {
                $this->release();
                throw new RuntimeException(sprintf('%s is a symbolic link', $path));
            }
            $previousUmask = umask(0077);
            try {
                $handle = @fopen($path, 'c');
            } finally {
                umask($previousUmask);
            }
            if ($handle === false) {
                $this->release();
                throw new RuntimeException(sprintf('could not open %s', $path));
            }
            if (!flock($handle, LOCK_EX | LOCK_NB)) {
                fclose($handle);
                $this->release();
                throw new InvalidArgumentException(self::IN_USE);
            }
            $this->held[] = $handle;
        }
    }

    /** Lets go of the job locks hold() took. */
    public function release(): void
    {
        foreach ($this->held as $handle) {
            flock($handle, LOCK_UN);
            fclose($handle);
        }
        $this->held = [];
    }
}
