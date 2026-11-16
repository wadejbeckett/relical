<?php

declare(strict_types=1);

namespace Noiz\Relical;

use DateTimeImmutable;
use RuntimeException;
use stdClass;
use Throwable;

/**
 * What inventory.php works out for the backup jobs before and after
 * Inventory::build (contract 0.4.0, "Which subscriptions a job takes: the
 * inventory and the restore pages"):
 *
 *  - facts(): the facts PleskSource reads for the jobs' choices, and only
 *    those, so a server with server jobs only, or with none, reads Plesk
 *    exactly as 0.3.0;
 *  - lists(): each job's list of subscriptions (JobMembers, under its
 *    lock, with the hour rule) and the core's jobs-copied.json, which
 *    build() turns into each subscription's `jobs` and `left_jobs`;
 *  - unreadFacts(): one informational line per subscription and fact a
 *    job needs and Plesk did not report.
 *
 * With no job record nothing is read, locked or written, and no folder or
 * file is made: a configuration without jobs runs exactly as 0.3.0.
 */
final class InventoryJobs
{
    /** The fact each kind of choice needs (JobCoverage); server and subscriptions need none. */
    private const FACT_OF_KIND = [
        'switched_on' => PleskSource::FACT_SWITCH,
        'plans' => PleskSource::FACT_PLANS,
        'clients' => PleskSource::FACT_OWNERS,
    ];

    /** Each fact's words in a skipped line, and the key of the webspace array that says why it is unread. */
    private const FACT_WORDS = [
        PleskSource::FACT_SWITCH => ['Backup with Relical', 'switch_error'],
        PleskSource::FACT_PLANS => ['service plan', 'main_plan_error'],
        PleskSource::FACT_OWNERS => ['customer or reseller', 'owner_facts_error'],
    ];

    /**
     * The facts PleskSource::webspaces() must read for these job records,
     * in PleskSource's order: none for server jobs and for "only these
     * subscriptions" (the webspace GUID is always read), so the requests
     * stay 0.3.0's.
     *
     * @param list<array<string, mixed>> $jobs BackupJobStore::all()
     * @return list<string> PleskSource::FACT_*
     */
    public static function facts(array $jobs): array
    {
        $want = [];
        foreach ($jobs as $job) {
            $fact = self::FACT_OF_KIND[(string) BackupJobRules::configEntry($job)['covers']['kind']] ?? null;
            if ($fact !== null) {
                $want[$fact] = true;
            }
        }

        return array_values(array_filter(
            [PleskSource::FACT_SWITCH, PleskSource::FACT_PLANS, PleskSource::FACT_OWNERS],
            static fn (string $fact): bool => isset($want[$fact])
        ));
    }

    /**
     * Each job's list after this inventory, and the jobs-copied.json the
     * leavers are found by. With no job record: no lists, no copies, no
     * line, and nothing is read, locked, written or made.
     *
     * JobMembers::update() reads and writes $members under the exclusive
     * lock of $lock; a file it cannot read, a busy lock or a failed save
     * gives an informational line, never a failed inventory. A copies
     * file that cannot be read gives no copies (no subscription is listed
     * for the copies of a job it left this run; nothing is removed) and an
     * informational line.
     *
     * @param list<array<string, mixed>> $jobs          BackupJobStore::all(), readable records only
     * @param list<array<string, mixed>> $webspaces     PleskSource::webspaces() with facts(), before build() drops any
     * @param list<array<string, mixed>> $notes         PleskSource::notes()
     * @param (callable(string, string): void)|null $write writes the lists file (RootFile::write when null)
     * @return array{lists: array<string, list<string>>, copies: array<string, array<string, string>>, skipped: list<array{name: string, reason: string}>}
     */
    public static function lists(
        array $jobs,
        array $webspaces,
        array $notes,
        DateTimeImmutable $now,
        string $members = Paths::JOB_MEMBERS,
        string $lock = Paths::JOB_MEMBERS_LOCK,
        string $copies = Paths::JOB_COPIES,
        ?callable $write = null,
    ): array {
        if ($jobs === []) {
            return ['lists' => [], 'copies' => [], 'skipped' => []];
        }
        $entries = array_map([BackupJobRules::class, 'configEntry'], $jobs);
        $update = JobMembers::update($entries, $webspaces, $notes, $now, $members, $lock, JobMembers::LOCK_WAIT, $write);
        $skipped = $update['note'] === null ? [] : [$update['note']];
        try {
            $copied = self::readCopies($copies);
        } catch (Throwable $e) {
            $copied = [];
            $skipped[] = Inventory::skip('', sprintf(
                'backup jobs: %s cannot be read (%s); this run lists no subscription for the copies of a job it left',
                $copies,
                $e->getMessage(),
            ));
        }

        return ['lists' => JobMembers::lists($update['state']), 'copies' => $copied, 'skipped' => $skipped];
    }

    /**
     * The core's jobs-copied.json: job id => subscription name => the time
     * of the job's last backup of it that made a snapshot. A missing file
     * is no copies. The extension reads it and never writes it.
     *
     * @return array<string, array<string, string>>
     * @throws RuntimeException when it is there but cannot be read or is not that shape
     */
    public static function readCopies(string $path = Paths::JOB_COPIES): array
    {
        clearstatcache(true, $path);
        if (!file_exists($path) && !is_link($path)) {
            return [];
        }
        $text = is_file($path) ? @file_get_contents($path) : false;
        if ($text === false) {
            throw new RuntimeException('it could not be opened');
        }
        try {
            $value = json_decode($text, false, 512, JSON_THROW_ON_ERROR | JSON_BIGINT_AS_STRING);
        } catch (\JsonException $e) {
            throw new RuntimeException('it is not valid JSON');
        }
        if (!$value instanceof stdClass) {
            throw new RuntimeException('it is not a JSON object');
        }
        $out = [];
        foreach (get_object_vars($value) as $job => $subscriptions) {
            if (!$subscriptions instanceof stdClass) {
                throw new RuntimeException(sprintf('the copies of %s are not an object', $job));
            }
            foreach (get_object_vars($subscriptions) as $name => $time) {
                if (!is_string($time)) {
                    throw new RuntimeException(sprintf('the time of %s in %s is not a string', $name, $job));
                }
                $out[(string) $job][(string) $name] = $time;
            }
        }

        return $out;
    }

    /**
     * The lists file for the restore pages: null when it cannot be read,
     * so a broken file never stops a restore from a job (the pages then
     * list the jobs whose copies the subscription holds, none marked
     * left).
     *
     * @return ?array<string, mixed> JobMembers::read()
     */
    public static function readMembersForReads(string $path = Paths::JOB_MEMBERS): ?array
    {
        try {
            return JobMembers::read($path);
        } catch (Throwable $e) {
            return null;
        }
    }

    /**
     * jobs-copied.json for the restore pages: null when it cannot be
     * read, so a broken file never stops a restore from a job that holds
     * the subscription now.
     *
     * @return ?array<string, array<string, string>>
     */
    public static function readCopiesForReads(string $path = Paths::JOB_COPIES): ?array
    {
        try {
            return self::readCopies($path);
        } catch (Throwable $e) {
            return null;
        }
    }

    /**
     * One informational line per subscription and fact a job's choice
     * needs that Plesk did not report (its *_error is not ''):
     * "{fact}: Plesk did not report it ({why}); the jobs that need it keep
     * this subscription as they had it" (JobMembers: unknown keeps a
     * member and keeps a non-member out). Each line is marked jobs_only
     * and is written only for a subscription the inventory lists with a
     * job, so the core drops it from the 0.3.0 runs and the 0.3.0 report;
     * a subscription listed with no job, or not listed, gets none.
     *
     * @param array<string, mixed>       $inventory from build()
     * @param list<array<string, mixed>> $webspaces the same webspaces build() was given
     * @param list<string>               $facts     facts()
     * @return list<array{name: string, reason: string, jobs_only: true}>
     */
    public static function unreadFacts(array $inventory, array $webspaces, array $facts): array
    {
        $withJobs = [];
        foreach ($inventory['subscriptions'] as $subscription) {
            if (($subscription['jobs'] ?? []) !== []) {
                $withJobs[$subscription['name']] = true;
            }
        }
        $lines = [];
        foreach ($webspaces as $webspace) {
            $name = (string) ($webspace['name'] ?? '');
            if (!isset($withJobs[$name])) {
                continue;
            }
            foreach ($facts as $fact) {
                [$words, $key] = self::FACT_WORDS[$fact];
                $why = $webspace[$key] ?? '';
                if (!is_string($why) || $why === '') {
                    continue;
                }
                $lines[] = Inventory::skip($name, sprintf(
                    '%s: Plesk did not report it (%s); the jobs that need it keep this subscription as they had it',
                    $words,
                    $why,
                )) + ['jobs_only' => true];
            }
            // A name is listed once; a second webspace of it was refused by build().
            unset($withJobs[$name]);
        }

        return $lines;
    }
}
