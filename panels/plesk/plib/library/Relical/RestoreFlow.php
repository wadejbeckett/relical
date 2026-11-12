<?php

declare(strict_types=1);

namespace Noiz\Relical;

use RuntimeException;

/**
 * What each restore screen may do for a viewer, decided before the screen
 * runs any root script. gate() is pure; RestoreController calls it as the
 * first statement of every action (RestoreFlowTest pins that too), and
 * backups() right after it.
 */
final class RestoreFlow
{
    public const PROCEED = 'proceed';
    /** "Permission denied": no root script runs. */
    public const DENY = 'deny';
    /** The plain "not included in your plan" page: no root script runs. */
    public const NOT_COVERED = 'not-covered';
    /**
     * The plain "no web hosting" page for a files or database screen of a
     * subscription without web hosting: no root script runs.
     */
    public const NO_HOSTING = 'no-hosting';

    /**
     * The plain "Backups" page of a subscription nothing backs up: no
     * nightly backup, and no job covering it or a caller who restores no
     * job copies (a customer). Nothing reads restore points or mailboxes.
     */
    public const NOTHING = 'nothing';

    /** The actions that read restore points or mailboxes. */
    private const READS = ['index', 'mail', 'files', 'database'];

    /** Each action of RestoreController and the unit it needs ('' for none). */
    public const ACTIONS = [
        'index' => '',
        'mail' => 'mail',
        'files' => 'files',
        'database' => 'db',
        'status' => '',
    ];

    public static function gate(RestoreAccess $access, string $action): string
    {
        if (!array_key_exists($action, self::ACTIONS)) {
            return self::DENY;
        }
        if ($access->refusal() === RestoreAccess::NOT_COVERED) {
            return self::NOT_COVERED;
        }
        if (!$access->allowed()) {
            return self::DENY;
        }
        $unit = self::ACTIONS[$action];
        if ($unit !== '' && in_array($unit, $access->withoutHosting(), true)) {
            return self::NO_HOSTING;
        }

        return $unit === '' || $access->may($unit) ? self::PROCEED : self::DENY;
    }

    /**
     * Whether the page of $action has backups to show, decided after
     * gate() and before anything reads restore points or mailboxes; and
     * for an administrator the jobs that cover the subscription, which
     * the page then offers (RestoreController::chooseJob()).
     *
     * An administrator's job list is read as root (`restore-read.php
     * jobs`) for the restore points, files and database pages, and for
     * the mail page only without the nightly backup; a customer, who
     * restores no job copies in this version, reads none. Without the
     * nightly backup ($nightly: the 0.3.0 settings are saved) a customer,
     * and an administrator whose list names no job, get NOTHING: the page
     * would ask the core for the 0.3.0 restore points, which do not
     * exist (before any job, the core answers that config.json is
     * missing). A list that cannot be read goes on with its error, which
     * the restore points page shows. Any other case, and the status page,
     * is PROCEED, as before.
     *
     * @param callable(string, list<string>, float): array{code: int, data: ?array<mixed>, stdout: string, stderr: string, timed_out: bool} $run RootScripts::run
     * @return array{decision: string, jobs: array<string, array{name: string, sources: list<string>}>, error: string}
     */
    public static function backups(RestoreAccess $access, string $action, bool $nightly, callable $run, float $timeout): array
    {
        $reads = in_array($action, self::READS, true);
        $jobs = [];
        $error = '';
        if ($access->isAdmin() && $reads && ($action !== 'mail' || !$nightly)) {
            $result = $run('restore-read.php', RestoreRequest::jobsRead((string) $access->subscription()), $timeout);
            try {
                $jobs = RestoreRequest::jobs($result['data']);
            } catch (RuntimeException $e) {
                $error = $result['data'] !== null ? $e->getMessage() : RootScripts::error($result);
            }
        }
        $nothing = $reads && !$nightly && (!$access->isAdmin() || ($error === '' && $jobs === []));

        return ['decision' => $nothing ? self::NOTHING : self::PROCEED, 'jobs' => $jobs, 'error' => $error];
    }
}
