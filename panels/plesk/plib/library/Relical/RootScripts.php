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
 * ssh.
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
     * Run now of backup job $id: the core's `backup --job <id>` started
     * detached as root through cli.php, as Back up now starts a backup,
     * returning at once. The run takes the job's lock and relical.lock
     * itself and records its results in state-jobs.json; running.php shows
     * it. Never relical-backup.service: that unit is the 0.3.0 nightly run
     * of every subscription.
     *
     * @return bool false when the background job could not be started
     */
    public static function startBackupJob(string $id): bool
    {
        try {
            $command = self::backupJobCommand($id);
        } catch (Throwable $e) {
            return false;
        }
        // As startScriptInBackground(): 0 once the shell has put the run in
        // the background; a run that fails later says so in its results.
        $output = [];
        $code = -1;
        $ran = @exec($command, $output, $code);

        return $ran !== false && $code === 0;
    }

    /**
     * The shell command startBackupJob() runs: `cli.php backup --job <id>`
     * through relical-root, every word quoted, detached (Command::detached).
     *
     * @throws \InvalidArgumentException when $id is not a job id
     */
    public static function backupJobCommand(string $id): string
    {
        $args = ['backup', '--job', $id];
        Command::parse($args);

        return Command::detached($args);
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
