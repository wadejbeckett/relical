<?php

declare(strict_types=1);

namespace Noiz\Relical;

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use RuntimeException;
use stdClass;
use Throwable;

/**
 * The lists of subscriptions each job takes, kept from one inventory to
 * the next in job-members.json (Paths::JOB_MEMBERS), so a subscription
 * leaves a job only when two inventories at least an hour apart miss it
 * (rule 4 of the working model). The lists decide which subscriptions a
 * job backs up and which its forget thins (the core walks exactly the
 * subscriptions whose inventory `jobs` name the job): a member that
 * leaves is no longer thinned, and its backups stay (rule 5).
 *
 * The file, 0600, written with RootFile::write:
 *
 *     {"version": 1, "jobs": {"<job id>": {"members": {
 *         "<subscription GUID>": {"name": "example.test", "locked": false, "missed": null}}}}}
 *
 * `name` is the subscription's name at the last inventory that listed it,
 * `locked` Plesk's lock of its permissions (null when the switch was not
 * read), `missed` the RFC 3339 UTC time of the first inventory that did
 * not take it since it was last taken, or null.
 *
 * next() is pure and takes the time as a parameter; update() reads,
 * works out and writes the file under an exclusive flock of
 * Paths::JOB_MEMBERS_LOCK held from the read to the write.
 */
final class JobMembers
{
    public const VERSION = 1;
    /** A member missed this long after its first miss leaves (rule 4). */
    public const HOUR = 3600;
    /** How long update() waits for the lock before it works without writing. */
    public const LOCK_WAIT = 10.0;

    private const TIME = 'Y-m-d\TH:i:s\Z';

    /**
     * No lists: what a missing file reads as.
     *
     * @return array{version: int, jobs: array<string, array{members: array<string, array{name: string, locked: ?bool, missed: ?string}>}>}
     */
    public static function none(): array
    {
        return ['version' => self::VERSION, 'jobs' => []];
    }

    /**
     * Each job's list: job id => the GUIDs of its members, in the order of
     * the file.
     *
     * @param array<string, mixed> $state
     * @return array<string, list<string>>
     */
    public static function lists(array $state): array
    {
        $out = [];
        foreach ($state['jobs'] as $id => $job) {
            $out[(string) $id] = array_map('strval', array_keys($job['members']));
        }

        return $out;
    }

    /**
     * The lists after one inventory at $now.
     *
     *  - A subscription the job's choice takes (JobCoverage) is a member,
     *    its missed time cleared: it joins at once.
     *  - A member the choice does not take stays; at its first such
     *    inventory its missed time is set to $now. At an inventory
     *    HOUR or more after that time, it leaves.
     *  - Unknown (a fact the choice needs was not read) keeps a member in
     *    and a non-member out, and changes no missed time.
     *  - A member Plesk could not report (a failure note with an `id`,
     *    naming it by name or among its `guids`, or a listed subscription
     *    without a usable GUID and of the member's name) keeps its entry
     *    unchanged.
     *  - A member Plesk no longer lists leaves at once.
     *  - A job that is not in $entries loses its entry; a job that has
     *    none yet gets what its choice takes now.
     * `name` and `locked` follow what Plesk gives.
     *
     * @param array<string, mixed>       $state         none(), read() or decode()
     * @param list<array<string, mixed>> $entries       the jobs' configuration entries (BackupJobRules::configEntry())
     * @param list<array<string, mixed>> $subscriptions PleskSource::webspaces(), with the facts the entries need
     * @param list<array<string, mixed>> $notes         PleskSource::notes()
     * @return array{version: int, jobs: array<string, array{members: array<string, array{name: string, locked: ?bool, missed: ?string}>}>}
     */
    public static function next(array $state, array $entries, array $subscriptions, array $notes, DateTimeImmutable $now): array
    {
        $at = $now->setTimezone(new DateTimeZone('UTC'));
        $stamp = $at->format(self::TIME);

        $listed = [];
        $unreportedNames = [];
        $unreportedGuids = [];
        foreach ($subscriptions as $subscription) {
            $guid = strtolower(trim((string) ($subscription['guid'] ?? '')));
            if (CoreRules::validGuid($guid)) {
                $listed[$guid] = $subscription;
            } else {
                $unreportedNames[(string) ($subscription['name'] ?? '')] = true;
            }
        }
        foreach ($notes as $note) {
            if (!is_array($note) || !array_key_exists('id', $note)) {
                continue;
            }
            $unreportedNames[(string) ($note['name'] ?? '')] = true;
            foreach (is_array($note['guids'] ?? null) ? $note['guids'] : [] as $guid) {
                $unreportedGuids[strtolower((string) $guid)] = true;
            }
        }
        unset($unreportedNames['']);

        $jobs = [];
        foreach ($entries as $entry) {
            $id = (string) $entry['id'];
            $old = $state['jobs'][$id]['members'] ?? [];
            $members = [];
            foreach ($listed as $guid => $subscription) {
                $member = $old[$guid] ?? null;
                $takes = JobCoverage::takes($entry, $subscription);
                $facts = [
                    'name' => (string) ($subscription['name'] ?? ''),
                    'locked' => is_bool($subscription['locked'] ?? null) ? $subscription['locked'] : null,
                ];
                if ($takes === true) {
                    $members[$guid] = $facts + ['missed' => null];
                } elseif ($member === null) {
                    continue;
                } elseif ($takes === null) {
                    $members[$guid] = $facts + ['missed' => $member['missed']];
                } elseif ($member['missed'] === null) {
                    $members[$guid] = $facts + ['missed' => $stamp];
                } elseif ($at->getTimestamp() - self::parse($member['missed'])->getTimestamp() < self::HOUR) {
                    $members[$guid] = $facts + ['missed' => $member['missed']];
                }
            }
            foreach ($old as $guid => $member) {
                $guid = (string) $guid;
                if (isset($listed[$guid])) {
                    continue;
                }
                if (isset($unreportedGuids[$guid]) || isset($unreportedNames[$member['name']])) {
                    $members[$guid] = $member;
                }
            }
            ksort($members, SORT_STRING);
            $jobs[$id] = ['members' => $members];
        }
        uksort($jobs, static fn (string $a, string $b): int => strnatcmp($a, $b));

        return ['version' => self::VERSION, 'jobs' => $jobs];
    }

    /**
     * The file's text: the shape of the class doc, four-space indented,
     * with a final newline. Empty maps are written `{}`.
     *
     * @param array<string, mixed> $state
     */
    public static function encode(array $state): string
    {
        $jobs = new stdClass();
        foreach ($state['jobs'] as $id => $job) {
            $members = new stdClass();
            foreach ($job['members'] as $guid => $member) {
                $members->{(string) $guid} = ['name' => $member['name'], 'locked' => $member['locked'], 'missed' => $member['missed']];
            }
            $jobs->{(string) $id} = ['members' => $members];
        }

        return json_encode(['version' => self::VERSION, 'jobs' => $jobs], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . "\n";
    }

    /**
     * The file read as strictly as it is written: exactly the keys of the
     * shape, version 1, job ids by BackupJobRules::ID, member keys by the
     * GUID rule, `missed` null or a real UTC time.
     *
     * @return array{version: int, jobs: array<string, array{members: array<string, array{name: string, locked: ?bool, missed: ?string}>}>}
     * @throws InvalidArgumentException naming what is wrong
     */
    public static function decode(string $json): array
    {
        $top = StrictJson::fields(StrictJson::object($json, 'job-members.json'), ['version', 'jobs'], 'job-members.json');
        if ($top['version'] !== self::VERSION) {
            throw new InvalidArgumentException(sprintf('job-members.json: version must be %d', self::VERSION));
        }
        if (!$top['jobs'] instanceof stdClass) {
            throw new InvalidArgumentException('job-members.json: jobs must be an object');
        }
        $jobs = [];
        foreach (get_object_vars($top['jobs']) as $id => $job) {
            $id = (string) $id;
            if (preg_match(BackupJobRules::ID, $id) !== 1) {
                throw new InvalidArgumentException('job-members.json: a key of jobs is not a job id');
            }
            $where = 'jobs.' . $id;
            $fields = StrictJson::fields($job, ['members'], $where);
            if (!$fields['members'] instanceof stdClass) {
                throw new InvalidArgumentException(sprintf('%s.members must be an object', $where));
            }
            $members = [];
            foreach (get_object_vars($fields['members']) as $guid => $member) {
                $guid = (string) $guid;
                if (!CoreRules::validGuid($guid)) {
                    throw new InvalidArgumentException(sprintf('%s.members: a key is not a GUID (^[0-9a-f][0-9a-f-]{7,63}$)', $where));
                }
                $at = $where . '.members.' . $guid;
                $m = StrictJson::fields($member, ['name', 'locked', 'missed'], $at);
                if (!is_string($m['name'])) {
                    throw new InvalidArgumentException(sprintf('%s.name must be a string', $at));
                }
                if ($m['locked'] !== null && !is_bool($m['locked'])) {
                    throw new InvalidArgumentException(sprintf('%s.locked must be true, false or null', $at));
                }
                $missed = $m['missed'] === null ? null : StrictJson::time($m['missed'], $at . '.missed');
                $members[$guid] = ['name' => $m['name'], 'locked' => $m['locked'], 'missed' => $missed];
            }
            $jobs[$id] = ['members' => $members];
        }

        return ['version' => self::VERSION, 'jobs' => $jobs];
    }

    /**
     * The file at $path; none() when nothing is there.
     *
     * @return array{version: int, jobs: array<string, array{members: array<string, array{name: string, locked: ?bool, missed: ?string}>}>}
     * @throws InvalidArgumentException|RuntimeException when it cannot be read or is not the strict shape
     */
    public static function read(string $path = Paths::JOB_MEMBERS): array
    {
        if (is_link($path)) {
            throw new RuntimeException('it is a symbolic link');
        }
        if (!file_exists($path)) {
            return self::none();
        }
        $text = @file_get_contents($path);
        if ($text === false) {
            throw new RuntimeException('it could not be opened');
        }

        return self::decode($text);
    }

    /**
     * One inventory's lists: reads the file, works out next() at $now and
     * writes the result back when it changed, holding an exclusive flock
     * of $lock from the read to the write (the inventory runs for every
     * core command, so a page's report and a job run can run it at once).
     *
     * With no job ($entries []) nothing is read, locked or written, and no
     * folder is made: a configuration without jobs runs as 0.3.0.
     * A file that cannot be read or is not the strict shape is left as it
     * is: the lists are what the choices take now, nothing is written,
     * and `note` is a skipped line (informational, not invalid) naming the
     * file and the error. A lock still busy after $wait seconds: the lists
     * are worked out from the file as it is (it is replaced whole, never
     * half-written), nothing is written, and `note` says so. A folder or
     * lock file that cannot be made or opened: the same, with a line that
     * names the error. A file that cannot be saved: the lists worked out
     * are returned, the file keeps the lists it had, and `note` names the
     * error. update() throws nothing for any of these, so one run never
     * fails the inventory over this file.
     *
     * @param list<array<string, mixed>> $entries
     * @param list<array<string, mixed>> $subscriptions
     * @param list<array<string, mixed>> $notes
     * @param (callable(string, string): void)|null $write writes the file's text (RootFile::write when null)
     * @return array{state: array{version: int, jobs: array<string, array{members: array<string, array{name: string, locked: ?bool, missed: ?string}>}>}, note: ?array{name: string, reason: string}}
     */
    public static function update(
        array $entries,
        array $subscriptions,
        array $notes,
        DateTimeImmutable $now,
        string $path = Paths::JOB_MEMBERS,
        string $lock = Paths::JOB_MEMBERS_LOCK,
        float $wait = self::LOCK_WAIT,
        ?callable $write = null,
    ): array {
        if ($entries === []) {
            return ['state' => self::none(), 'note' => null];
        }
        try {
            $handle = self::openLock($path, $lock);
        } catch (Throwable $e) {
            return self::withoutWriting($entries, $subscriptions, $notes, $now, $path, sprintf(
                'backup jobs: %s cannot be locked (%s); this run worked out its lists from the file as it is and left it unchanged',
                $path,
                $e->getMessage(),
            ));
        }
        try {
            $deadline = microtime(true) + $wait;
            while (!flock($handle, LOCK_EX | LOCK_NB)) {
                if (microtime(true) >= $deadline) {
                    return self::withoutWriting($entries, $subscriptions, $notes, $now, $path, sprintf(
                        'backup jobs: %s is in use by another run; this run worked out its lists from the file as it is and left it unchanged',
                        $path,
                    ));
                }
                usleep(50000);
            }
            try {
                try {
                    $before = self::read($path);
                } catch (Throwable $e) {
                    return ['state' => self::next(self::none(), $entries, $subscriptions, $notes, $now), 'note' => self::broken($path, $e)];
                }
                $state = self::next($before, $entries, $subscriptions, $notes, $now);
                $text = self::encode($state);
                if (!file_exists($path) || @file_get_contents($path) !== $text) {
                    try {
                        ($write ?? [RootFile::class, 'write'])($path, $text);
                    } catch (Throwable $e) {
                        return ['state' => $state, 'note' => Inventory::skip('', sprintf(
                            'backup jobs: %s cannot be saved (%s); this run used the lists it worked out and the file keeps the lists it had',
                            $path,
                            $e->getMessage(),
                        ))];
                    }
                }

                return ['state' => $state, 'note' => null];
            } finally {
                flock($handle, LOCK_UN);
            }
        } finally {
            fclose($handle);
        }
    }

    /**
     * The lock file opened (made 0600 when missing), with the folders of
     * the file and the lock made 0700.
     *
     * @return resource
     * @throws RuntimeException when a folder or the lock file cannot be made or opened
     */
    private static function openLock(string $path, string $lock)
    {
        RootFile::ensureDir(dirname($path));
        if (dirname($lock) !== dirname($path)) {
            RootFile::ensureDir(dirname($lock));
        }
        if (is_link($lock)) {
            throw new RuntimeException(sprintf('%s is a symbolic link', $lock));
        }
        $previousUmask = umask(0077);
        try {
            $handle = @fopen($lock, 'c');
        } finally {
            umask($previousUmask);
        }
        if ($handle === false) {
            throw new RuntimeException(sprintf('could not open %s', $lock));
        }

        return $handle;
    }

    /**
     * The lists worked out from the file without the lock, written
     * nowhere (update() while the lock stays busy).
     *
     * @param list<array<string, mixed>> $entries
     * @param list<array<string, mixed>> $subscriptions
     * @param list<array<string, mixed>> $notes
     * @return array{state: array{version: int, jobs: array<string, array{members: array<string, array{name: string, locked: ?bool, missed: ?string}>}>}, note: array{name: string, reason: string}}
     */
    private static function withoutWriting(array $entries, array $subscriptions, array $notes, DateTimeImmutable $now, string $path, string $busy): array
    {
        try {
            $before = self::read($path);
        } catch (Throwable $e) {
            return ['state' => self::next(self::none(), $entries, $subscriptions, $notes, $now), 'note' => self::broken($path, $e)];
        }

        return ['state' => self::next($before, $entries, $subscriptions, $notes, $now), 'note' => Inventory::skip('', $busy)];
    }

    /** @return array{name: string, reason: string} */
    private static function broken(string $path, Throwable $e): array
    {
        return Inventory::skip('', sprintf(
            'backup jobs: %s cannot be read (%s); this run takes each job\'s subscriptions from its choice alone and leaves the file as it is',
            $path,
            $e->getMessage(),
        ));
    }

    private static function parse(string $time): DateTimeImmutable
    {
        $parsed = DateTimeImmutable::createFromFormat('!' . self::TIME, $time, new DateTimeZone('UTC'));
        if ($parsed === false) {
            throw new InvalidArgumentException('a missed time is not a UTC time');
        }

        return $parsed;
    }
}
