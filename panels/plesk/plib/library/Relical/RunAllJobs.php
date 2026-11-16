<?php

declare(strict_types=1);

namespace Noiz\Relical;

/**
 * Run all jobs now, the Overview toolbar's control (CONTENT s-overview,
 * item 3; contract 0.4.0 "Run all jobs now").
 *
 * As root, `job-run.php all` reads the job records and the held job locks
 * itself (never a list from the request) and starts every job that is on
 * and not running, each exactly as Run now starts one (Command::jobRun):
 * start(). Each started job then waits in the core for a free place under
 * Jobs at once. The page posts with Plesk's forgery token
 * (JobsController::runAllAction) and shows what the script answered, the
 * jobs by name: decide() and message().
 */
final class RunAllJobs
{
    /** The control's text. */
    public const RUN_ALL = 'Run all jobs now';

    /** job-run.php's argument for every job, in place of one job id. */
    public const ARGUMENT = 'all';

    /**
     * Jobs at once: the core's default (contract 0.4.0 "Jobs at once":
     * absent or 0 is 2), the only value a server runs with until the
     * Settings tab can change it.
     */
    public const JOBS_AT_ONCE = 2;

    /**
     * The control's hidden field that says which page it stands on
     * (SCREENS-3 8a): `jobs` from the Jobs list, `overview` from Overview.
     * The action goes back to the Jobs list for `jobs` and to Overview for
     * anything else; it never takes an address from the post.
     */
    public const RETURN_FIELD = 'return';
    public const RETURN_JOBS = 'jobs';
    public const RETURN_OVERVIEW = 'overview';

    /** When no job is on, nothing is started. */
    public const NONE_ON = 'No job is on.';

    /**
     * How long the page waits for job-run.php all: PHP's start, then a
     * `systemctl reset-failed` and a `systemd-run --no-block` per job,
     * each answering at once.
     */
    public const TIMEOUT = 120.0;

    /**
     * Where the action goes back to after Run all jobs now: RETURN_JOBS
     * only for exactly `jobs`, RETURN_OVERVIEW for any other value or
     * none. The page is one of these two words, never an address.
     */
    public static function returnTo(mixed $value): string
    {
        return $value === self::RETURN_JOBS ? self::RETURN_JOBS : self::RETURN_OVERVIEW;
    }

    /**
     * Starts, through $start, every job of $records that is on and whose
     * lock is not held ($held, RunLocks::read()'s `jobs`), in the order of
     * their names; a job that is off or running is not started.
     *
     * @param list<array<string, mixed>> $records BackupJobStore::all()
     * @param list<string>               $held    the ids whose job lock is held
     * @param callable(string): ?string  $start   starts one job: null once started, else why not
     * @return array{started: list<string>, running: list<string>, off: list<string>, failed: list<array{id: string, error: string}>}
     */
    public static function start(array $records, array $held, callable $start): array
    {
        usort($records, static fn (array $a, array $b): int => strnatcasecmp((string) $a['name'], (string) $b['name']) ?: strcmp((string) $a['id'], (string) $b['id']));
        $out = ['started' => [], 'running' => [], 'off' => [], 'failed' => []];
        foreach ($records as $record) {
            $id = (string) $record['id'];
            if (($record['enabled'] ?? false) !== true) {
                $out['off'][] = $id;
                continue;
            }
            if (in_array($id, $held, true)) {
                $out['running'][] = $id;
                continue;
            }
            $why = $start($id);
            if ($why === null) {
                $out['started'][] = $id;
            } else {
                $out['failed'][] = ['id' => $id, 'error' => $why];
            }
        }

        return $out;
    }

    /**
     * job-run.php all's answer, or null when it is not one.
     *
     * @param ?array<mixed> $data
     * @return ?array{started: list<string>, running: list<string>, off: list<string>, failed: list<array{id: string, error: string}>}
     */
    public static function answer(?array $data): ?array
    {
        if (!is_array($data)) {
            return null;
        }
        $out = [];
        foreach (['started', 'running', 'off'] as $key) {
            $ids = $data[$key] ?? null;
            if (!is_array($ids) || !array_is_list($ids)) {
                return null;
            }
            foreach ($ids as $id) {
                if (!is_string($id) || preg_match(BackupJobRules::ID, $id) !== 1) {
                    return null;
                }
            }
            $out[$key] = $ids;
        }
        $failed = $data['failed'] ?? null;
        if (!is_array($failed) || !array_is_list($failed)) {
            return null;
        }
        $out['failed'] = [];
        foreach ($failed as $entry) {
            if (!is_array($entry) || !is_string($entry['id'] ?? null) || preg_match(BackupJobRules::ID, $entry['id']) !== 1 || !is_string($entry['error'] ?? null)) {
                return null;
            }
            $out['failed'][] = ['id' => $entry['id'], 'error' => $entry['error']];
        }

        return $out;
    }

    /**
     * The message after Run all jobs now: "Started: A, B. C is already
     * running. Backup jobs beyond 2 at once wait for a free place." (the
     * last sentence only when a job was started), a job that could not be
     * started with its reason, and "No job is on." when every job is off.
     * Jobs are named by $names, sorted by name; a job off is not named.
     *
     * @param array{started: list<string>, running: list<string>, off: list<string>, failed: list<array{id: string, error: string}>} $answer
     * @param array<string, string> $names job id => name
     * @return array{level: string, message: string}
     */
    public static function message(array $answer, array $names): array
    {
        $name = static fn (string $id): string => $names[$id] ?? $id;
        $sorted = static function (array $ids) use ($name): array {
            $list = array_map($name, $ids);
            usort($list, 'strnatcasecmp');

            return $list;
        };
        $parts = [];
        if ($answer['started'] !== []) {
            $parts[] = sprintf('Started: %s.', implode(', ', $sorted($answer['started'])));
        }
        $running = $sorted($answer['running']);
        if (count($running) === 1) {
            $parts[] = sprintf('%s is already running.', $running[0]);
        } elseif ($running !== []) {
            $last = array_pop($running);
            $parts[] = sprintf('%s and %s are already running.', implode(', ', $running), $last);
        }
        $failed = $answer['failed'];
        usort($failed, static fn (array $a, array $b): int => strnatcasecmp($name($a['id']), $name($b['id'])));
        foreach ($failed as $entry) {
            $parts[] = BackupJobsView::notStarted($name($entry['id']), $entry['error']);
        }
        if ($answer['started'] !== []) {
            $parts[] = sprintf('Backup jobs beyond %d at once wait for a free place.', self::JOBS_AT_ONCE);
        }
        if ($parts === []) {
            return ['level' => 'warning', 'message' => self::NONE_ON];
        }
        $level = $answer['failed'] !== [] ? 'error' : ($answer['started'] !== [] ? 'info' : 'warning');

        return ['level' => $level, 'message' => implode(' ', $parts)];
    }

    /** When job-run.php all gave no answer it can read. */
    public static function failed(string $why): string
    {
        return sprintf('Run all jobs now failed: %s. The Jobs tab shows which jobs are running.', rtrim($why, '.'));
    }

    /**
     * Run all jobs now's decision. Nothing is run unless Plesk's form,
     * with its forgery token, is valid ($formValid); then $run runs
     * job-run.php all as root, and $names (the job records' names, read
     * only once there is an answer) names the jobs in the message.
     *
     * @param callable(): array{code: int, data: ?array<mixed>, stdout: string, stderr: string, timed_out: bool} $run
     * @param callable(): array<string, string> $names job id => name
     * @return array{level: string, message: string}
     */
    public static function decide(bool $formValid, callable $run, callable $names): array
    {
        if (!$formValid) {
            return ['level' => '', 'message' => ''];
        }
        $result = $run();
        $answer = !$result['timed_out'] && $result['code'] === 0 ? self::answer($result['data']) : null;
        if ($answer === null) {
            return ['level' => 'error', 'message' => self::failed(RootScripts::error($result))];
        }

        return self::message($answer, $names());
    }
}
