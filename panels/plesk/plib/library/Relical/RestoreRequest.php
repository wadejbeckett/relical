<?php

declare(strict_types=1);

namespace Noiz\Relical;

use DateTimeImmutable;
use DateTimeZone;
use Exception;
use InvalidArgumentException;
use RuntimeException;

/**
 * Builds the `cli.php` argument lists of the customer restore screens and
 * reads the core's answers. Pure.
 *
 * Nothing from the form is passed on as it came: a mailbox must be one the
 * core listed for the subscription (`mailboxes`), a restore point one the
 * core listed (`snapshots`) with the right unit, a database the one named by
 * that restore point's `db:<name>` tag, and a path must pass the core's rule
 * for paths inside the webspace. Every list ends in
 * Command::customerRestore(), so the allowlist checks it once more.
 *
 * An administrator may restore from a backup job (contract 0.4.0, "Reading
 * a job"): the job comes only from the list restore-read.php returns for
 * the subscription (jobs(), job()), and its reads and restores (mail,
 * website files, databases and, the administrator's only, the Plesk
 * configuration saved as a file: config()) end in `--job <id>`. Without a job, and for every customer, the arguments are
 * the 0.3.0 ones; restore-run.php checks the job again as root
 * (rootJobCheck()).
 */
final class RestoreRequest
{
    private const SNAPSHOT_ID = '/^[0-9a-f]{8,64}$/D';

    /** The administrator's choice of the copies that no job made (the 0.3.0 nightly backup). */
    public const NO_JOB_LABEL = 'No job (the nightly backup)';

    /** A job that is not in the list restore-read.php returned. */
    public const CHOOSE_JOB = 'Choose one of the jobs in the list.';

    /** restore-run.php's refusal of a customer restore that names a job. */
    public const CUSTOMER_JOB = 'a customer restores without the copies of a job in this version';

    /** How each unit is named in a refusal. */
    private const UNIT_WORDS = ['files' => 'website files', 'db' => 'databases', 'mail' => 'mail', 'panel-config' => 'Plesk configuration'];

    /** The label of a job the subscription left (SCREENS-4 8b): its name, then the subscription. */
    public const LEFT_LABEL = '%s (%s has left this job)';

    /** The fact form of a time (SCREENS-3 dates and times): "16 Nov 2026 14:40". */
    public const FACT_FORMAT = 'j M Y H:i';

    // ----- reading the screens' data -----

    /** @return list<string> */
    public static function snapshotsArgs(string $subscription, string $job = ''): array
    {
        return array_merge(['snapshots', '--subscription', Command::domain($subscription)], self::jobArgs($job));
    }

    /** @return list<string> */
    public static function mailboxesArgs(string $subscription): array
    {
        return ['mailboxes', '--subscription', Command::domain($subscription)];
    }

    /** @return list<string> */
    public static function lsArgs(string $subscription, string $snapshot, string $path, string $job = ''): array
    {
        $args = ['ls', '--subscription', Command::domain($subscription), '--snapshot', self::snapshotId($snapshot)];
        $path = self::path($path);
        if ($path !== '') {
            $args[] = '--path';
            $args[] = $path;
        }
        $args = array_merge($args, self::jobArgs($job));
        Command::parse($args);

        return $args;
    }

    /**
     * restore-read.php's arguments for the restore points (of a job, or
     * without one).
     *
     * @return list<string>
     */
    public static function snapshotsRead(string $subscription, string $job): array
    {
        $args = array_merge(['snapshots', $subscription], self::jobArgs($job));
        Command::readCliArgs($args);

        return $args;
    }

    /**
     * restore-read.php's arguments for one folder of a files restore point.
     *
     * @return list<string>
     */
    public static function lsRead(string $subscription, string $snapshot, string $path, string $job): array
    {
        $args = array_merge(
            array_values(array_filter(['ls', $subscription, self::snapshotId($snapshot), self::path($path)], 'strlen')),
            self::jobArgs($job)
        );
        Command::readCliArgs($args);

        return $args;
    }

    /**
     * restore-read.php's arguments for the jobs that cover a subscription.
     *
     * @return list<string>
     */
    public static function jobsRead(string $subscription): array
    {
        return Command::scriptArgs('restore-read.php', ['jobs', $subscription]);
    }

    /**
     * Whether the nightly backup exists as `restore-read.php jobs`
     * answered: its "nightly" says whether the configuration in force has
     * the 0.3.0 destination. Only an explicit false means it does not; an
     * answer without it, or none, never hides the 0.3.0 copies.
     *
     * @param mixed $data the decoded output of `restore-read.php jobs`
     */
    public static function nightlyInForce($data): bool
    {
        return !is_array($data) || ($data['nightly'] ?? true) !== false;
    }

    /**
     * The jobs restore-read.php listed for the subscription, keyed by id in
     * its order. A job the subscription left (Inventory::jobsOf's `left`
     * true: its copies of the subscription remain, rule 5) carries `left`
     * true; any other value of `left`, or none, reads as a job that takes
     * it, and the key is left out.
     *
     * @param mixed $data the decoded output of `restore-read.php jobs`
     * @return array<string, array{name: string, sources: list<string>, left?: true}>
     * @throws RuntimeException when the output is not a list of jobs
     */
    public static function jobs($data): array
    {
        if (!is_array($data) || !is_array($data['jobs'] ?? null) || !array_is_list($data['jobs'])) {
            throw new RuntimeException(is_array($data) && is_string($data['error'] ?? null) ? $data['error'] : 'the list of backup jobs could not be read');
        }
        $out = [];
        foreach ($data['jobs'] as $job) {
            if (!is_array($job) || !is_string($job['id'] ?? null) || !is_string($job['name'] ?? null)
                || !is_array($job['sources'] ?? null) || !array_is_list($job['sources'])) {
                throw new RuntimeException('the list of backup jobs could not be read');
            }
            try {
                $id = Command::backupJobId($job['id']);
            } catch (InvalidArgumentException $e) {
                throw new RuntimeException('the list of backup jobs could not be read: ' . $e->getMessage());
            }
            if (isset($out[$id])) {
                throw new RuntimeException(sprintf('the list of backup jobs names %s twice', $id));
            }
            $out[$id] = ['name' => $job['name'], 'sources' => array_values(array_filter($job['sources'], 'is_string'))];
            if (($job['left'] ?? false) === true) {
                $out[$id]['left'] = true;
            }
        }

        return $out;
    }

    /**
     * The job whose copies the pages read: for an administrator the one the
     * request names, which must be in $jobs ('' for the copies without a
     * job, only where they are offered), or the first of $jobs when the
     * request names none; '' when there is no job, and always '' for a
     * customer, who restores exactly as in 0.3.0.
     *
     * @param array<string, array{name: string, sources: list<string>}> $jobs from jobs()
     * @param mixed $requested the request's `job` (null when it has none)
     * @param bool  $nightly   whether the copies without a job are offered (jobChoices())
     * @throws InvalidArgumentException (CHOOSE_JOB) for a choice that is not offered
     */
    public static function job(array $jobs, $requested, bool $admin, bool $nightly): string
    {
        if (!$admin) {
            return '';
        }
        if ($requested === null) {
            return $jobs === [] ? '' : (string) array_key_first($jobs);
        }
        if ($requested === '' && ($nightly || $jobs === [])) {
            return '';
        }
        if (!is_string($requested) || !array_key_exists($requested, $jobs)) {
            throw new InvalidArgumentException(self::CHOOSE_JOB);
        }

        return $requested;
    }

    /**
     * The job a restore's status page carries on to its reload, Reload now
     * and Back to the backups: for an administrator the one its URL names
     * ('' for the copies without a job), so Back opens the restore points
     * the restore was started from; null when the URL names none, and
     * always for a customer, whose links stay as in 0.3.0. The status page
     * reads no job list: the job only has to be of a job's form here, and
     * the restore points page that Back opens checks it against the list
     * (job()).
     *
     * @param mixed $requested the request's `job` (null when it has none)
     * @throws InvalidArgumentException (CHOOSE_JOB) for a job that is not of a job's form
     */
    public static function statusJob($requested, bool $admin): ?string
    {
        if (!$admin || $requested === null) {
            return null;
        }
        if ($requested === '') {
            return '';
        }
        try {
            return Command::backupJobId(is_string($requested) ? $requested : '');
        } catch (InvalidArgumentException $e) {
            throw new InvalidArgumentException(self::CHOOSE_JOB);
        }
    }

    /**
     * The choices of the restore points page, value => label: the jobs in
     * their order, then "No job (the nightly backup)" where it is offered,
     * which is where the 0.3.0 settings are saved (the nightly backup
     * exists). None without a job: the page is the 0.3.0 page. A job the
     * subscription left reads "{job name} ({subscription} has left this
     * job)" (SCREENS-4 8b).
     *
     * @param array<string, array{name: string, sources: list<string>, left?: true}> $jobs from jobs()
     * @param bool $nightly whether the 0.3.0 settings are saved (ConfigWriter::hasSettings())
     * @return array<string, string>
     */
    public static function jobChoices(array $jobs, bool $nightly, string $subscription = ''): array
    {
        if ($jobs === []) {
            return [];
        }
        $choices = [];
        foreach ($jobs as $id => $job) {
            $choices[(string) $id] = ($job['left'] ?? false) === true ? sprintf(self::LEFT_LABEL, $job['name'], $subscription) : $job['name'];
        }
        if ($nightly) {
            $choices[''] = self::NO_JOB_LABEL;
        }

        return $choices;
    }

    /**
     * Whether the restore points page shows the section "Plesk
     * configuration" (SCREENS-4 7): an administrator's only (rule 26),
     * with a job chosen whose sources hold panel-config; never the copies
     * without a job.
     *
     * @param array<string, array{name: string, sources: list<string>}> $jobs from jobs()
     */
    public static function showsConfig(array $jobs, string $job, bool $admin): bool
    {
        return $admin && $job !== '' && in_array('panel-config', $jobs[$job]['sources'] ?? [], true);
    }

    /**
     * Refuses a unit the chosen job does not back up.
     *
     * @param array<string, array{name: string, sources: list<string>}> $jobs from jobs()
     * @throws InvalidArgumentException naming the job and the unit
     */
    public static function jobUnit(array $jobs, string $job, string $unit): void
    {
        if ($job !== '' && !in_array($unit, $jobs[$job]['sources'] ?? [], true)) {
            throw new InvalidArgumentException(sprintf('The job %s does not back up %s.', $jobs[$job]['name'] ?? $job, self::UNIT_WORDS[$unit] ?? $unit));
        }
    }

    /**
     * The units of $units the chosen job backs up, in their order; $units
     * as they are without a job.
     *
     * @param array<string, array{name: string, sources: list<string>}> $jobs from jobs()
     * @param list<string> $units
     * @return list<string>
     */
    public static function jobFeatures(array $jobs, string $job, array $units): array
    {
        if ($job === '') {
            return $units;
        }

        return array_values(array_intersect($units, $jobs[$job]['sources'] ?? []));
    }

    /**
     * restore-run.php's check as root, before the check answer and before
     * anything runs: a restore that names a job is an administrator's
     * (customers restore without job copies in this version), and the job
     * must cover the subscription as the job records say now. A restore
     * without a job is not asked about and reads no record.
     *
     * @param list<string> $cliArgs a restore (Command::customerRestore(), or Command::adminRestore() for an administrator)
     * @param callable(string): list<string> $covering the ids of the jobs that cover a subscription
     * @throws InvalidArgumentException naming what was refused
     */
    public static function rootJobCheck(array $cliArgs, bool $admin, callable $covering): void
    {
        $flags = self::restoreFlags($admin ? Command::adminRestore($cliArgs) : Command::customerRestore($cliArgs));
        if (!isset($flags['job'])) {
            return;
        }
        if (!$admin) {
            throw new InvalidArgumentException(self::CUSTOMER_JOB);
        }
        self::readJobCheck($flags['subscription'] ?? '', $flags['job'], $covering);
    }

    /**
     * restore-read.php's check as root of a read that names a job: the job
     * must cover the subscription. '' (no job) is not asked about.
     *
     * @param callable(string): list<string> $covering the ids of the jobs that cover a subscription
     * @throws InvalidArgumentException naming what was refused
     */
    public static function readJobCheck(string $subscription, string $job, callable $covering): void
    {
        if ($job === '') {
            return;
        }
        Command::backupJobId($job);
        if (!in_array($job, $covering(Command::domain($subscription)), true)) {
            throw new InvalidArgumentException(sprintf('job %s does not back up %s', $job, $subscription));
        }
    }

    /**
     * The restore points of each unit, newest first, from `snapshots`.
     * A db snapshot holds one database (tagged `db:<name>`); one without a
     * valid name tag is left out, as is anything that is not mail, files,
     * db or panel-config. A job's read (`snapshots --job J`) returns every
     * unit's, so a subscription's Plesk configuration points of the job
     * come from the same one read (SCREENS-4 7). Each point carries its
     * time as `label` (the built "2026-10-28 01:00") and `fact` (the fact
     * form "28 Oct 2026 01:00").
     *
     * @param mixed $data the decoded output of `snapshots`
     * @return array{mail: list<array{id: string, short: string, time: string, label: string, fact: string, database: string}>, files: list<array{id: string, short: string, time: string, label: string, fact: string, database: string}>, db: list<array{id: string, short: string, time: string, label: string, fact: string, database: string}>, panel-config: list<array{id: string, short: string, time: string, label: string, fact: string, database: string}>}
     * @throws RuntimeException when the output is not a list of snapshots
     */
    public static function restorePoints($data, ?DateTimeZone $zone = null): array
    {
        if (!is_array($data) || !array_is_list($data)) {
            throw new RuntimeException(is_array($data) && is_string($data['error'] ?? null) ? $data['error'] : 'the list of backups could not be read');
        }
        $zone ??= new DateTimeZone(date_default_timezone_get());
        $points = ['mail' => [], 'files' => [], 'db' => [], 'panel-config' => []];
        foreach ($data as $snapshot) {
            if (!is_array($snapshot) || !is_string($snapshot['id'] ?? null) || preg_match(self::SNAPSHOT_ID, $snapshot['id']) !== 1) {
                continue;
            }
            if (!is_string($snapshot['time'] ?? null) || $snapshot['time'] === '') {
                continue;
            }
            try {
                $time = new DateTimeImmutable($snapshot['time']);
            } catch (Exception $e) {
                continue;
            }
            $tags = array_values(array_filter((array) ($snapshot['tags'] ?? []), 'is_string'));
            $point = [
                'id' => $snapshot['id'],
                'short' => substr($snapshot['id'], 0, 8),
                'time' => $time->format(DATE_ATOM),
                'label' => $time->setTimezone($zone)->format('Y-m-d H:i'),
                'fact' => $time->setTimezone($zone)->format(self::FACT_FORMAT),
                'database' => '',
                'sort' => $time->getTimestamp(),
            ];
            if (in_array('mail', $tags, true)) {
                $points['mail'][] = $point;
            } elseif (in_array('files', $tags, true)) {
                $points['files'][] = $point;
            } elseif (in_array('panel-config', $tags, true)) {
                $points['panel-config'][] = $point;
            } elseif (in_array('db', $tags, true)) {
                foreach ($tags as $tag) {
                    if (str_starts_with($tag, 'db:')) {
                        try {
                            $point['database'] = Command::database(substr($tag, 3));
                        } catch (InvalidArgumentException $e) {
                            continue;
                        }
                        $points['db'][] = $point;
                        break;
                    }
                }
            }
        }
        foreach ($points as &$list) {
            usort($list, static fn (array $a, array $b): int => [$b['sort'], $a['database']] <=> [$a['sort'], $b['database']]);
            $list = array_map(static function (array $p): array {
                unset($p['sort']);
                return $p;
            }, $list);
        }
        unset($list);

        return $points;
    }

    /**
     * The subscription's mailboxes from `mailboxes`, keyed by address.
     *
     * @param mixed $data the decoded output of `mailboxes`
     * @return array<string, array{domain: string, mailbox: string}> address => parts, sorted
     * @throws RuntimeException when the output is not a list of mailboxes
     */
    public static function mailboxes($data): array
    {
        if (!is_array($data) || !array_is_list($data)) {
            throw new RuntimeException(is_array($data) && is_string($data['error'] ?? null) ? $data['error'] : 'the list of mailboxes could not be read');
        }
        $out = [];
        foreach ($data as $box) {
            if (!is_array($box) || !is_string($box['domain'] ?? null) || !is_string($box['mailbox'] ?? null)) {
                continue;
            }
            try {
                $domain = Command::domain($box['domain']);
                $mailbox = Command::mailbox($box['mailbox']);
            } catch (InvalidArgumentException $e) {
                continue;
            }
            $out[$mailbox . '@' . $domain] = ['domain' => $domain, 'mailbox' => $mailbox];
        }
        ksort($out, SORT_STRING);

        return $out;
    }

    /**
     * One directory level of a files restore point, from `ls`: folders
     * first, then files, by name. Each entry carries the path to browse to
     * (folders only, and only when the name makes a valid path).
     *
     * @param mixed  $data the decoded output of `ls`
     * @param string $path the path that was listed (relative, '' for the top)
     * @return array{entries: list<array{name: string, type: string, size: int, mtime: string, browse: string}>, truncated: bool}
     * @throws RuntimeException when the output is not a listing
     */
    public static function listing($data, string $path): array
    {
        if (!is_array($data) || !is_array($data['entries'] ?? null)) {
            throw new RuntimeException(is_array($data) && is_string($data['error'] ?? null) ? $data['error'] : 'the folder could not be listed');
        }
        $path = self::path($path);
        $entries = [];
        foreach ($data['entries'] as $entry) {
            if (!is_array($entry) || !is_string($entry['name'] ?? null) || $entry['name'] === '' || str_contains($entry['name'], '/')) {
                continue;
            }
            $type = is_string($entry['type'] ?? null) ? $entry['type'] : '';
            $browse = '';
            if ($type === 'dir') {
                try {
                    $browse = self::path($path === '' ? $entry['name'] : $path . '/' . $entry['name']);
                } catch (InvalidArgumentException $e) {
                    $browse = '';
                }
            }
            $entries[] = [
                'name' => $entry['name'],
                'type' => $type,
                'size' => is_int($entry['size'] ?? null) ? $entry['size'] : 0,
                'mtime' => is_string($entry['mtime'] ?? null) ? $entry['mtime'] : '',
                'browse' => $browse,
            ];
        }
        usort($entries, static fn (array $a, array $b): int => [$a['type'] !== 'dir', $a['name']] <=> [$b['type'] !== 'dir', $b['name']]);

        return ['entries' => $entries, 'truncated' => ($data['truncated'] ?? false) === true];
    }

    // ----- building a restore from the form -----

    /**
     * @param array<string, mixed> $input  mailbox (an address), snapshot, folder (optional)
     * @param array<string, array{domain: string, mailbox: string}> $mailboxes from mailboxes()
     * @param array{mail: list<array<string, string>>} $points from restorePoints()
     * @param string $job an administrator's chosen job (SCREENS-3 9), '' for the copies without a job
     * @return list<string> the arguments after cli.php, ending in `--job <id>` for a job
     */
    public static function mail(string $subscription, array $input, array $mailboxes, array $points, string $job = ''): array
    {
        $address = self::field($input, 'mailbox');
        if (!isset($mailboxes[$address])) {
            throw new InvalidArgumentException('Choose one of the mailboxes in the list.');
        }
        $point = self::point($points['mail'] ?? [], self::field($input, 'snapshot'));
        $args = [
            'restore', '--subscription', Command::domain($subscription), '--unit', 'mail',
            '--domain', $mailboxes[$address]['domain'], '--mailbox', $mailboxes[$address]['mailbox'],
            '--snapshot', $point['id'],
        ];
        $folder = trim(self::field($input, 'folder'));
        if ($folder !== '') {
            try {
                $args[] = '--folder';
                $args[] = Command::folder($folder);
            } catch (InvalidArgumentException $e) {
                throw new InvalidArgumentException('The folder name is not valid: ' . $e->getMessage() . '.');
            }
        }

        return Command::customerRestore(array_merge($args, self::jobArgs($job)));
    }

    /**
     * @param array<string, mixed> $input snapshot, path (relative), what: "folder" or "all"
     * @param array{files: list<array<string, string>>} $points from restorePoints()
     * @return list<string>
     */
    public static function files(string $subscription, array $input, array $points, string $job = ''): array
    {
        $point = self::point($points['files'] ?? [], self::field($input, 'snapshot'));
        $args = ['restore', '--subscription', Command::domain($subscription), '--unit', 'files', '--snapshot', $point['id']];
        if (self::field($input, 'what') !== 'all') {
            $path = self::path(self::field($input, 'path'));
            if ($path !== '') {
                $args[] = '--path';
                $args[] = $path;
            }
        }

        return Command::customerRestore(array_merge($args, self::jobArgs($job)));
    }

    /**
     * The database comes from the restore point's own `db:<name>` tag, never
     * from the form.
     *
     * @param array<string, mixed> $input snapshot
     * @param array{db: list<array<string, string>>} $points from restorePoints()
     * @return list<string>
     */
    public static function database(string $subscription, array $input, array $points, string $job = ''): array
    {
        $point = self::point($points['db'] ?? [], self::field($input, 'snapshot'));

        return Command::customerRestore(array_merge([
            'restore', '--subscription', Command::domain($subscription), '--unit', 'db',
            '--database', $point['database'], '--snapshot', $point['id'],
        ], self::jobArgs($job)));
    }

    /**
     * Save as a file (SCREENS-4 7): the arguments of an administrator's
     * restore of the subscription's Plesk configuration from the chosen
     * job's restore point, written as a file and never applied (rule 26).
     * The restore point must be one of the job's Plesk configuration
     * points; the copies without a job have none.
     *
     * @param array<string, mixed> $input snapshot
     * @param array{panel-config?: list<array<string, string>>} $points from restorePoints()
     * @return list<string> `restore --subscription S --unit panel-config --snapshot ID --job J`
     * @throws InvalidArgumentException (CHOOSE_JOB) without a job; "Choose one of the restore points in the list." for any other point
     */
    public static function config(string $subscription, array $input, array $points, string $job): array
    {
        if ($job === '') {
            throw new InvalidArgumentException(self::CHOOSE_JOB);
        }
        $point = self::point($points['panel-config'] ?? [], self::field($input, 'snapshot'));

        return Command::adminRestore(array_merge(
            ['restore', '--subscription', Command::domain($subscription), '--unit', 'panel-config', '--snapshot', $point['id']],
            self::jobArgs($job)
        ));
    }

    // ----- paths and references -----

    /**
     * A path inside the webspace as the core takes it: relative, without a
     * leading or trailing "/", no empty, "." or ".." segment. '' is the top.
     */
    public static function path(string $value): string
    {
        $value = trim($value, '/');
        if ($value === '') {
            return '';
        }
        if (str_contains($value, '//')) {
            throw new InvalidArgumentException('path must not contain empty segments');
        }

        return Command::path($value);
    }

    /**
     * The breadcrumb of a path: the top, then each folder down to it.
     *
     * @return list<array{name: string, path: string}>
     */
    public static function breadcrumb(string $path): array
    {
        $crumbs = [['name' => '', 'path' => '']];
        $so = '';
        foreach (self::path($path) === '' ? [] : explode('/', self::path($path)) as $part) {
            $so = $so === '' ? $part : $so . '/' . $part;
            $crumbs[] = ['name' => $part, 'path' => $so];
        }

        return $crumbs;
    }

    /**
     * A new restore's reference: its start time (UTC) and 96 random bits.
     *
     * @param string $random 12 random bytes (random_bytes(12))
     */
    public static function newId(int $now, string $random): string
    {
        if (strlen($random) !== 12) {
            throw new InvalidArgumentException('a restore id needs 12 random bytes');
        }

        return Command::restoreId(gmdate('YmdHis', $now) . '-' . bin2hex($random));
    }

    /** When a restore was started, from its reference (null when not a reference). */
    public static function startedAt(string $id): ?int
    {
        try {
            Command::restoreId($id);
        } catch (InvalidArgumentException $e) {
            return null;
        }
        $time = DateTimeImmutable::createFromFormat('!YmdHis', substr($id, 0, 14), new DateTimeZone('UTC'));

        return $time === false ? null : $time->getTimestamp();
    }

    public static function snapshotId(string $value): string
    {
        if (preg_match(self::SNAPSHOT_ID, $value) !== 1) {
            throw new InvalidArgumentException('Choose one of the restore points in the list.');
        }

        return $value;
    }

    // ----- helpers -----

    /** @return list<string> `--job <id>`, or nothing without a job */
    private static function jobArgs(string $job): array
    {
        return $job === '' ? [] : ['--job', Command::backupJobId($job)];
    }

    /**
     * A restore's flags by name (Command::customerRestore() or
     * Command::adminRestore() checked them).
     *
     * @param list<string> $cliArgs
     * @return array<string, string>
     */
    private static function restoreFlags(array $cliArgs): array
    {
        $flags = [];
        for ($i = 1, $n = count($cliArgs); $i + 1 < $n; $i += 2) {
            $flags[substr($cliArgs[$i], 2)] = $cliArgs[$i + 1];
        }

        return $flags;
    }

    /**
     * @param list<array<string, string>> $points
     * @return array<string, string>
     */
    private static function point(array $points, string $id): array
    {
        foreach ($points as $point) {
            if (($point['id'] ?? null) === $id && $id !== '') {
                return $point;
            }
        }

        throw new InvalidArgumentException('Choose one of the restore points in the list.');
    }

    /** @param array<string, mixed> $input */
    private static function field(array $input, string $name): string
    {
        $value = $input[$name] ?? '';

        return is_string($value) ? $value : '';
    }
}
