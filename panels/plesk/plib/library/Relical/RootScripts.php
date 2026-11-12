<?php

declare(strict_types=1);

namespace Noiz\Relical;

use Throwable;

/**
 * How the administrator screens run the root scripts: through
 * sbin/relical-root and Plesk's mod_wrapper (Command::rootArgv, argv, no
 * shell), waiting at most $timeout seconds, or detached in the
 * background for a backup run (Command::detached, as Cloudflare DNS Sync
 * starts its syncs). The web process itself never runs relical, restic or
 * ssh. Run now of a backup job goes through job-run.php
 * (startBackupJob).
 */
final class RootScripts
{
    /**
     * Never throws: a script that cannot be started or arguments that are
     * refused come back as a failed result whose stderr says why.
     *
     * @param list<string> $args validated by Command::scriptArgs
     * @return array{code: int, data: ?array<mixed>, stdout: string, stderr: string, timed_out: bool}
     */
    public static function run(string $script, array $args = [], float $timeout = 60.0): array
    {
        try {
            $result = Process::capture(Command::rootArgv($script, $args), $timeout);
        } catch (Throwable $e) {
            return ['code' => -1, 'data' => null, 'stdout' => '', 'stderr' => $e->getMessage(), 'timed_out' => false];
        }
        $data = json_decode(trim($result['stdout']), true);

        return $result + ['data' => is_array($data) ? $data : null];
    }

    /**
     * The message to show for a failed run: the script's `error`, else its
     * last line on stderr, else the exit code.
     *
     * @param array{code: int, data: ?array<mixed>, stdout: string, stderr: string, timed_out: bool} $result
     */
    public static function error(array $result): string
    {
        if ($result['timed_out']) {
            return 'the server did not finish in time';
        }
        if (is_string($result['data']['error'] ?? null) && $result['data']['error'] !== '') {
            return $result['data']['error'];
        }
        $lines = array_values(array_filter(array_map('trim', explode("\n", $result['stderr'])), 'strlen'));
        if ($lines !== []) {
            return (string) end($lines);
        }

        return sprintf('exit %d', $result['code']);
    }

    /** @param list<string> $cliArgs validated by Command::parse */
    public static function startInBackground(array $cliArgs): void
    {
        @exec(Command::detached($cliArgs));
    }

    /**
     * How long Run now waits for job-run.php: PHP's start, then
     * `systemctl reset-failed` and systemd-run, each up to
     * Command::START_TIMEOUT.
     */
    public const START_TIMEOUT = 2 * Command::START_TIMEOUT + 10.0;

    /**
     * Run now of backup job $id: job-run.php as root, which starts the
     * core's `backup --job <id>` in its own transient systemd unit with the
     * nightly run's bounds (Command::jobRun), or detached without systemd,
     * and returns once it is started. The run takes the job's lock itself
     * (never relical.lock) and records its results in state-jobs.json;
     * running.php shows it. Never relical-backup.service: that unit is the
     * 0.3.0 nightly run of every subscription.
     *
     * @param ?callable(string, list<string>, float): array{code: int, data: ?array<mixed>, stdout: string, stderr: string, timed_out: bool} $run
     *        run() unless a test passes its own
     * @return ?string null once started, else why not (job-run.php's error,
     *        systemd's refusal among them)
     */
    public static function startBackupJob(string $id, ?callable $run = null): ?string
    {
        try {
            $args = Command::scriptArgs('job-run.php', [$id]);
        } catch (Throwable $e) {
            return $e->getMessage();
        }
        $result = ($run ?? [self::class, 'run'])('job-run.php', $args, self::START_TIMEOUT);
        if (!$result['timed_out'] && $result['code'] === 0 && is_string($result['data']['started'] ?? null)) {
            return null;
        }

        return self::error($result);
    }

    /**
     * Starts a root script detached (restore-run.php for a customer
     * restore); its outcome lands in the script's own record.
     *
     * @param list<string> $args validated by Command::scriptArgs
     * @return bool false when the background job could not be started
     */
    public static function startScriptInBackground(string $script, array $args): bool
    {
        // The shell answers 0 once it has put the job in the background, so
        // this catches only a shell that could not run at all; a script that
        // dies later shows up in its own record (or the lack of one).
        $output = [];
        $code = -1;
        $ran = @exec(Command::detachedScript($script, $args), $output, $code);

        return $ran !== false && $code === 0;
    }

    /**
     * Starts an archive job detached (archive-job.php, ArchiveJob), with
     * its stderr in a fresh start log, so a start that is refused before
     * the job writes its record can still say why. Start logs older than
     * JobStartLog::MAX_AGE are removed first; this runs as the panel user,
     * who owns job-starts/.
     *
     * @param list<string> $args validated by Command::scriptArgs (no --check, no --result)
     * @return bool false when the background job could not be started
     */
    public static function startJobInBackground(array $args, JobStartLog $logs): bool
    {
        try {
            $logs->prune(time());
            $log = $logs->prepare((string) ($args[0] ?? ''));
            $command = Command::detachedScriptLogged('archive-job.php', $args, $log);
        } catch (Throwable $e) {
            return false;
        }
        $output = [];
        $code = -1;
        $ran = @exec($command, $output, $code);

        return $ran !== false && $code === 0;
    }
}
