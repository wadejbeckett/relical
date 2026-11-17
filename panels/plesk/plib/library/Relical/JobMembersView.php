<?php

declare(strict_types=1);

namespace Noiz\Relical;

use Throwable;

/**
 * The subscriptions in each job, as a job's page and the Jobs list show
 * them (SCREENS-4 5a, 5b, 6a): read by jobs.php `list` and `get` as root
 * from the two files the inventory keeps, never written.
 *
 *  - job-members.json (JobMembers::read(), task S4-E3a): each job's list
 *    now, a member with its name, its lock and the time of the check it
 *    was first missed at (it stays in until a check an hour later misses
 *    it too, rule 4);
 *  - jobs-copied.json (InventoryJobs::readCopies(), the core's): the
 *    subscriptions each job backed up, by name, with the time of its last
 *    backup that made a snapshot. A name there that is not in the job's
 *    list now has left the job (rule 5): its backups stay as they are.
 *
 * Nothing here takes the lists' lock, calls JobMembers::next() or
 * update(), or makes a file or a folder: the page only reads (safety
 * level 1). A job the lists file has no list for yet (saved, not yet
 * checked by an inventory) is unknown (null), never an empty list; a
 * file that cannot be read makes every job unknown and says why.
 */
final class JobMembersView
{
    /** The reason when jobs.php's answer carries no members the page can read. */
    public const NO_MEMBERS = 'the answer of jobs.php has no list of the subscriptions in the jobs';

    /**
     * Each job's subscriptions now and those that left it.
     *
     * @param list<string> $ids the jobs to read (the records' ids); none reads no file
     * @return array{error: string, jobs: array<string, ?array{count: int, subscriptions: list<array{guid: string, name: string, locked: ?bool, missed: ?string}>, left: list<array{name: string, time: string}>}>}
     */
    public static function read(array $ids, string $members = Paths::JOB_MEMBERS, string $copies = Paths::JOB_COPIES): array
    {
        $unknown = array_fill_keys(array_map('strval', $ids), null);
        if ($ids === []) {
            return ['error' => '', 'jobs' => []];
        }
        try {
            $lists = JobMembers::read($members);
        } catch (Throwable $e) {
            return ['error' => sprintf('%s cannot be read (%s)', $members, $e->getMessage()), 'jobs' => $unknown];
        }
        try {
            $copied = InventoryJobs::readCopies($copies);
        } catch (Throwable $e) {
            return ['error' => sprintf('%s cannot be read (%s)', $copies, $e->getMessage()), 'jobs' => $unknown];
        }
        $jobs = [];
        foreach (array_keys($unknown) as $id) {
            $id = (string) $id;
            if (!isset($lists['jobs'][$id])) {
                $jobs[$id] = null;
                continue;
            }
            $subscriptions = [];
            $names = [];
            foreach ($lists['jobs'][$id]['members'] as $guid => $member) {
                $subscriptions[] = ['guid' => (string) $guid, 'name' => $member['name'], 'locked' => $member['locked'], 'missed' => $member['missed']];
                $names[$member['name']] = true;
            }
            usort($subscriptions, static fn (array $a, array $b): int => strnatcasecmp($a['name'], $b['name']) ?: strcmp($a['guid'], $b['guid']));
            $left = [];
            foreach ($copied[$id] ?? [] as $name => $time) {
                if (!isset($names[(string) $name])) {
                    $left[] = ['name' => (string) $name, 'time' => $time];
                }
            }
            usort($left, static fn (array $a, array $b): int => strnatcasecmp($a['name'], $b['name']) ?: strcmp($a['name'], $b['name']));
            $jobs[$id] = ['count' => count($subscriptions), 'subscriptions' => $subscriptions, 'left' => $left];
        }

        return ['error' => '', 'jobs' => $jobs];
    }

    /**
     * The members part of jobs.php's `list` or `get` answer as the pages
     * read it, for the jobs $ids: a part of another shape makes every job
     * unknown with NO_MEMBERS; a job the part does not name is unknown.
     *
     * @param mixed        $answer jobs.php's decoded answer
     * @param list<string> $ids
     * @return array{error: string, jobs: array<string, ?array{count: int, subscriptions: list<array{guid: string, name: string, locked: ?bool, missed: ?string}>, left: list<array{name: string, time: string}>}>}
     */
    public static function fromAnswer(mixed $answer, array $ids): array
    {
        $unknown = array_fill_keys(array_map('strval', $ids), null);
        $members = is_array($answer) ? ($answer['members'] ?? null) : null;
        if (!is_array($members) || !is_string($members['error'] ?? null) || !is_array($members['jobs'] ?? null)) {
            return ['error' => self::NO_MEMBERS, 'jobs' => $unknown];
        }
        $jobs = [];
        foreach (array_keys($unknown) as $id) {
            $id = (string) $id;
            $job = $members['jobs'][$id] ?? null;
            if ($job === null) {
                $jobs[$id] = null;
                continue;
            }
            $read = self::job($job);
            if ($read === null) {
                return ['error' => self::NO_MEMBERS, 'jobs' => $unknown];
            }
            $jobs[$id] = $read;
        }

        return ['error' => $members['error'], 'jobs' => $jobs];
    }

    /**
     * One job of the answer, or null when it is not the shape read() gives.
     *
     * @return ?array{count: int, subscriptions: list<array{guid: string, name: string, locked: ?bool, missed: ?string}>, left: list<array{name: string, time: string}>}
     */
    private static function job(mixed $job): ?array
    {
        if (!is_array($job) || !is_int($job['count'] ?? null) || !is_array($job['subscriptions'] ?? null) || !is_array($job['left'] ?? null)) {
            return null;
        }
        $subscriptions = [];
        foreach ($job['subscriptions'] as $s) {
            if (!is_array($s) || !is_string($s['guid'] ?? null) || !is_string($s['name'] ?? null)
                || !(is_bool($s['locked'] ?? null) || ($s['locked'] ?? null) === null)
                || !(is_string($s['missed'] ?? null) || ($s['missed'] ?? null) === null)) {
                return null;
            }
            $subscriptions[] = ['guid' => $s['guid'], 'name' => $s['name'], 'locked' => $s['locked'] ?? null, 'missed' => $s['missed'] ?? null];
        }
        $left = [];
        foreach ($job['left'] as $l) {
            if (!is_array($l) || !is_string($l['name'] ?? null) || !is_string($l['time'] ?? null)) {
                return null;
            }
            $left[] = ['name' => $l['name'], 'time' => $l['time']];
        }

        return ['count' => $job['count'], 'subscriptions' => $subscriptions, 'left' => $left];
    }
}
