<?php

declare(strict_types=1);

namespace Noiz\Relical;

use RuntimeException;

/**
 * The start logs of detached archive jobs: `<var dir>/job-starts/<job id>.start`.
 *
 * The screens start archive-job.php detached through the shell
 * (Command::detachedScriptLogged). Whatever goes wrong before the job has
 * written its record (Plesk's mod_wrapper refusing an argument,
 * relical-root refusing the script, the script refusing its arguments or
 * not reaching root) is said on stderr, and the shell writes that stderr
 * here instead of to /dev/null. The web process's own shell opens the
 * file, before root is involved, so this directory belongs to the panel
 * user (0700), not to root like `jobs/`; the status page reads it directly
 * when a job's record has not appeared within START_WAIT seconds.
 */
final class JobStartLog
{
    /** How long a detached job has to write its record before it is shown as not started. */
    public const START_WAIT = 60;

    /** At most this much of a start log is shown. */
    public const MAX_BYTES = 2048;

    /** Start logs older than this are removed when the next job starts. */
    public const MAX_AGE = JobStore::MAX_AGE;

    private string $dir;

    public function __construct(string $dir)
    {
        $this->dir = rtrim($dir, '/');
    }

    public static function fromPlesk(): self
    {
        return new self(rtrim((string) \pm_Context::getVarDir(), '/') . '/job-starts');
    }

    public function ensure(): void
    {
        RootFile::ensureDir($this->dir, 0700);
    }

    public function path(string $id): string
    {
        return $this->dir . '/' . Command::taskId($id) . '.start';
    }

    /**
     * What the start said on stderr, as one line of printable text (lines
     * joined with "; ", every other byte shown as "?"), cut at MAX_BYTES;
     * '' when nothing was said or there is no regular file.
     */
    public function read(string $id): string
    {
        $path = $this->path($id);
        clearstatcache(true, $path);
        if (is_link($path) || !is_file($path)) {
            return '';
        }
        $text = (string) @file_get_contents($path, false, null, 0, self::MAX_BYTES);
        $lines = array_values(array_filter(array_map('trim', preg_split('/\R/', $text) ?: []), 'strlen'));

        return substr((string) preg_replace('/[^\x20-\x7e]/', '?', implode('; ', $lines)), 0, self::MAX_BYTES);
    }

    /**
     * A fresh, empty start log for the job, ready for the shell to write
     * to: refuses a link or anything else already at the path.
     */
    public function prepare(string $id): string
    {
        $this->ensure();
        $path = $this->path($id);
        clearstatcache(true, $path);
        if (file_exists($path) || is_link($path)) {
            throw new RuntimeException(sprintf('%s exists already', $path));
        }
        $previousUmask = umask(0077);
        try {
            $handle = @fopen($path, 'x');
        } finally {
            umask($previousUmask);
        }
        if ($handle === false) {
            throw new RuntimeException(sprintf('could not create %s', $path));
        }
        fclose($handle);

        return $path;
    }

    /** Removes start logs older than MAX_AGE. @return int how many were removed */
    public function prune(int $now): int
    {
        $removed = 0;
        foreach (glob($this->dir . '/j*.start') ?: [] as $path) {
            $mtime = @filemtime($path);
            if (!is_link($path) && is_file($path) && $mtime !== false && $now - $mtime > self::MAX_AGE && @unlink($path)) {
                $removed++;
            }
        }

        return $removed;
    }
}
