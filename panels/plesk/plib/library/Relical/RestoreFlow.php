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
     * nightly backup (no 0.3.0 settings, and no 0.3.0 destination in the
     * configuration in force), and no job covering it or a caller who
     * restores no job copies (a customer). Nothing reads restore points or
     * mailboxes.
     */
    public const NOTHING = 'nothing';

    /** The actions that read restore points or mailboxes. */
    private const READS = ['index', 'mail', 'files', 'database', 'config'];

    /**
     * Each action of RestoreController and the unit it needs ('' for
     * none). `config` (Save as a file of a subscription's Plesk
     * configuration, SCREENS-4 7) is the administrator's only (rule 26).
     */
    public const ACTIONS = [
        'index' => '',
        'mail' => 'mail',
        'files' => 'files',
        'database' => 'db',
        'config' => 'panel-config',
        'status' => '',
    ];

    /** The unit only an administrator restores (RestoreAccess grants it to nobody). */
    private const ADMIN_UNIT = 'panel-config';

    public static function gate(RestoreAccess $access, string $action): string
    {
        if (!array_key_exists($action, self::ACTIONS)) {
            return self::DENY;
        }
        if (self::ACTIONS[$action] === self::ADMIN_UNIT) {
            // Before the plan's own pages: a customer, covered or not, is denied.
            return $access->isAdmin() && $access->allowed() ? self::PROCEED : self::DENY;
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
     * $settings: the 0.3.0 settings are saved (RestoreController reads
     * them from pm_Settings, no root process), so the nightly backup
     * exists. Without them it may still exist: after the extension was
     * installed again without its settings, and before any destination or
     * job record, config.json is not written again, so the 0.3.0 one stays
     * in force and its nightly run keeps backing up
     * (ConfigWriter::usesSettingsScope()). Only root reads config.json, so
     * the job list (`restore-read.php jobs`) also answers "nightly":
     * whether the configuration in force has the 0.3.0 destination
     * (RestoreRequest::nightlyInForce()).
     *
     * An administrator's job list is read for every reading page (the
     * restore points, mail, files and database pages, and Save as a file
     * of the Plesk configuration), with or without
     * the 0.3.0 settings, so mail is restored from a job too (SCREENS-3
     * 9). A customer, who restores no job copies in this version,
     * reads it only without the 0.3.0 settings, for "nightly" alone: no job
     * and no job error reaches the customer's page. When the nightly backup
     * does not exist, a customer, and an administrator whose list names no
     * job, get NOTHING: the page would ask the core for the 0.3.0 restore
     * points, which do not exist (before any job, the core answers that
     * config.json is missing). A list that cannot be read goes on with its
     * error, which an administrator's restore points page shows: whether
     * the nightly backup exists is then unknown, and its copies are never
     * hidden. Any other case, and the status page, is PROCEED, as before.
     *
     * @param callable(string, list<string>, float): array{code: int, data: ?array<mixed>, stdout: string, stderr: string, timed_out: bool} $run RootScripts::run
     * @return array{decision: string, jobs: array<string, array{name: string, sources: list<string>, left?: true}>, error: string}
     */
    public static function backups(RestoreAccess $access, string $action, bool $settings, callable $run, float $timeout): array
    {
        $reads = in_array($action, self::READS, true);
        $admin = $access->isAdmin();
        $jobs = [];
        $error = '';
        $nightly = $settings;
        if ($reads && (!$settings || $admin)) {
            $result = $run('restore-read.php', RestoreRequest::jobsRead((string) $access->subscription()), $timeout);
            try {
                $listed = RestoreRequest::jobs($result['data']);
                $nightly = $nightly || RestoreRequest::nightlyInForce($result['data']);
                if ($admin) {
                    $jobs = $listed;
                }
            } catch (RuntimeException $e) {
                $nightly = true;
                if ($admin) {
                    $error = $result['data'] !== null ? $e->getMessage() : RootScripts::error($result);
                }
            }
        }
        $nothing = $reads && !$nightly && (!$admin || $jobs === []);

        return ['decision' => $nothing ? self::NOTHING : self::PROCEED, 'jobs' => $jobs, 'error' => $error];
    }
}
