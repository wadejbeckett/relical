<?php

declare(strict_types=1);

namespace Noiz\Relical;

use RuntimeException;
use Throwable;

/**
 * Two things share this class.
 *
 * The Overview tab (CONTENT s-overview, index/index): "Nothing set up"
 * while no job exists, else the Jobs tile (jobsTile()) and the
 * Subscriptions table (subscriptionRows()), both from the job records and
 * the `jobs` of the core's report, which the core builds from
 * state-jobs.json (contract 0.4.0 "Reading a job").
 *
 * The 0.3.0 settings page's read-only data (index/settings) in one root
 * call (overview.php): the extension's public key, `relical status`,
 * `relical report`, the last failure notify.php recorded and the last
 * verified key escrow upload. One `extension --exec` instead of three in a
 * row, each core call cut short (timeout()) so a slow or hung core cannot
 * hold the page.
 */
final class Overview
{
    /** "Nothing set up" (CONTENT s-overview, A52): the line, then the first two steps of this version. */
    public const NOTHING_SET_UP = 'Relical is installed. Add a destination, then a job.';
    public const STEP_DESTINATION = 'Add a destination';
    public const STEP_JOB = 'Add a job';

    /** The link to the 0.3.0 settings page (index/settings), on Overview in both states. */
    public const SETTINGS_LINK = '0.3.0 settings, status and email archiving';

    public const JOBS_TILE = 'Jobs';
    public const SUBSCRIPTIONS = 'Subscriptions';
    /** The Subscriptions table's columns; the last holds the Restore link. */
    public const SUBSCRIPTION_COLUMNS = ['Subscription', 'Last backup', 'Jobs', ''];
    public const RESTORE = 'Restore';
    public const NOT_BACKED_UP = 'Not backed up';
    public const LAST_RUN = 'last run';
    public const NO_RUN_YET = 'no run yet';

    /** The Jobs column names the jobs up to this many, else counts them ("3 jobs"). */
    private const JOBS_NAMED = 2;

    /** The warning the core gives every job when state-jobs.json cannot be read (contract 0.4.0 "Reading a job"). */
    private const UNREADABLE = 'the results of job runs cannot be read: ';

    /**
     * $results as Overview reads them: when the core could not read
     * state-jobs.json it still answers, but every job has no rows and
     * the warning UNREADABLE. That is not "no run yet": it reads as a
     * report that cannot be read, with the core's error as the message.
     *
     * @param array{available: bool, message: string, jobs: array<string, array<string, mixed>>} $results BackupJobsView::results()
     * @return array{available: bool, message: string, jobs: array<string, array<string, mixed>>}
     */
    public static function readable(array $results): array
    {
        if (!$results['available']) {
            return $results;
        }
        foreach ($results['jobs'] as $result) {
            $warning = is_string($result['warning'] ?? null) ? $result['warning'] : '';
            if (str_starts_with($warning, self::UNREADABLE)) {
                return [
                    'available' => false,
                    'message' => 'The results of the job runs could not be read: ' . substr($warning, strlen(self::UNREADABLE)),
                    'jobs' => [],
                ];
            }
        }

        return $results;
    }

    /**
     * The Jobs tile: "n OK · n failed" over the jobs that exist, the notes
     * "n warning(s)" and "n running", and the newest run of any job
     * ("today 14:15", with the full time for the hover). A job whose own
     * lock is held ($running: it runs, or waits for a free place under
     * Jobs at once) counts as running and not by its last result; else it
     * counts as failed when its last run has a failed row, as warned when
     * it is OK with the report's warning (its newest good backup is older
     * than 48 hours), and not at all before its first run. A report that
     * cannot be read, or whose job results cannot be read (readable()),
     * leaves the line empty and gives its message.
     *
     * @param list<array<string, mixed>> $records jobs.php list
     * @param array{available: bool, message: string, jobs: array<string, array<string, mixed>>} $results BackupJobsView::results()
     * @param list<string> $running the jobs whose lock is held (BackupJobsView::locks()'s `jobs`)
     * @return array{line: string, notes: list<string>, last_run: string, last_run_full: string, message: string}
     */
    public static function jobsTile(array $records, array $results, \DateTimeZone $zone, \DateTimeImmutable $now, array $running = []): array
    {
        $results = self::readable($results);
        if (!$results['available']) {
            return ['line' => '', 'notes' => [], 'last_run' => '', 'last_run_full' => '', 'message' => $results['message']];
        }
        $ok = 0;
        $failed = 0;
        $warned = 0;
        $busy = 0;
        $last = null;
        foreach ($records as $record) {
            $result = $results['jobs'][(string) $record['id']] ?? null;
            $isRunning = in_array((string) $record['id'], $running, true);
            if ($isRunning) {
                $busy++;
            }
            if (!is_array($result) || $result['last_run'] === null) {
                continue;
            }
            // A running job is counted as running; its last run still dates the tile.
            if (!$isRunning && !$result['ok']) {
                $failed++;
            } elseif (!$isRunning && $result['warning'] !== '') {
                $warned++;
            } elseif (!$isRunning) {
                $ok++;
            }
            $time = self::instant($result['last_run']);
            if ($time !== null && ($last === null || $time > $last)) {
                $last = $time;
            }
        }
        $notes = [];
        if ($warned > 0) {
            $notes[] = sprintf('%d %s', $warned, $warned === 1 ? 'warning' : 'warnings');
        }
        if ($busy > 0) {
            $notes[] = sprintf('%d running', $busy);
        }
        $tile = [
            'line' => sprintf('%d OK · %d failed', $ok, $failed),
            'notes' => $notes,
            'last_run' => '',
            'last_run_full' => '',
            'message' => '',
        ];
        if ($last !== null) {
            $local = $last->setTimezone($zone);
            $tile['last_run_full'] = $local->format('j M Y H:i');
            $tile['last_run'] = $local->format('Y-m-d') === $now->setTimezone($zone)->format('Y-m-d')
                ? 'today ' . $local->format('H:i')
                : $tile['last_run_full'];
        }

        return $tile;
    }

    /**
     * The Subscriptions table: one row per subscription, by name, with its
     * Last backup, the jobs that cover it and its Restore link.
     *
     * Last backup is the newest good run of any job that covers the
     * subscription: a job's last results for it (one per data source,
     * from state-jobs.json through the report) make a good run when none
     * failed, at the time of the newest. Without a good run the newest
     * run shows as Failed; covered by no job, or no run yet, it is "Not
     * backed up". When the report or its job results cannot be read
     * (readable()) it is left empty (the page says why). Jobs names the covering jobs, sorted, or counts them
     * when there are more than two.
     *
     * @param list<array{id: int, name: string}> $subscriptions the subscriptions (Plesk's webspaces)
     * @param list<array<string, mixed>> $records jobs.php list
     * @param array{available: bool, message: string, jobs: array<string, array<string, mixed>>} $results BackupJobsView::results()
     * @param callable(int): string $restoreUrl the restore pages of a subscription id
     * @return list<array{name: string, last_backup: array{word: string, class: string, time: string}, jobs: string, restore_url: string}>
     */
    public static function subscriptionRows(array $subscriptions, array $records, array $results, callable $restoreUrl, \DateTimeZone $zone): array
    {
        $results = self::readable($results);
        usort($subscriptions, static fn (array $a, array $b): int => strnatcasecmp($a['name'], $b['name']) ?: $a['id'] <=> $b['id']);
        $rows = [];
        foreach ($subscriptions as $subscription) {
            $covering = array_values(array_filter($records, static fn (array $record): bool => self::covers($record, $subscription['name'])));
            $names = array_map(static fn (array $record): string => (string) $record['name'], $covering);
            usort($names, 'strnatcasecmp');
            $rows[] = [
                'name' => $subscription['name'],
                'last_backup' => self::lastBackup($subscription['name'], $covering, $results, $zone),
                'jobs' => count($names) > self::JOBS_NAMED ? sprintf('%d jobs', count($names)) : implode(', ', $names),
                'restore_url' => $restoreUrl($subscription['id']),
            ];
        }

        return $rows;
    }

    /**
     * Whether job $record covers $subscription. This version builds one
     * Covers, the whole server (BackupJobRules refuses any other in a
     * record); anything else covers nothing here.
     *
     * @param array<string, mixed> $record
     */
    public static function covers(array $record, string $subscription): bool
    {
        return is_array($record['covers'] ?? null) && ($record['covers']['kind'] ?? null) === 'server';
    }

    /**
     * @param list<array<string, mixed>> $covering the jobs that cover $subscription
     * @return array{word: string, class: string, time: string}
     */
    private static function lastBackup(string $subscription, array $covering, array $results, \DateTimeZone $zone): array
    {
        if ($covering !== [] && !$results['available']) {
            return ['word' => '', 'class' => '', 'time' => ''];
        }
        $good = null;
        $newest = null;
        foreach ($covering as $record) {
            $run = null;
            $ok = true;
            foreach ($results['jobs'][(string) $record['id']]['rows'] ?? [] as $row) {
                if (($row['subscription'] ?? null) !== $subscription) {
                    continue;
                }
                $time = is_string($row['time'] ?? null) ? self::instant($row['time']) : null;
                $ok = $ok && ($row['ok'] ?? false) === true;
                if ($time !== null && ($run === null || $time > $run)) {
                    $run = $time;
                }
            }
            if ($run === null) {
                continue;
            }
            if ($ok && ($good === null || $run > $good)) {
                $good = $run;
            }
            if ($newest === null || $run > $newest) {
                $newest = $run;
            }
        }
        if ($good !== null) {
            return BackupJobsView::pill('OK') + ['time' => $good->setTimezone($zone)->format('j M Y H:i')];
        }
        if ($newest !== null) {
            return BackupJobsView::pill('Failed') + ['time' => $newest->setTimezone($zone)->format('j M Y H:i')];
        }

        return BackupJobsView::pill(self::NOT_BACKED_UP) + ['time' => ''];
    }

    private static function instant(string $time): ?\DateTimeImmutable
    {
        try {
            return new \DateTimeImmutable($time);
        } catch (Throwable $e) {
            return null;
        }
    }

    /** `relical status` inside overview.php: it reads only the state file. */
    public const CORE_TIMEOUT = 6.0;

    /**
     * `relical report` inside overview.php: it also loads the inventory
     * (inventory_command, which enumerates every subscription through Plesk),
     * so it gets longer (Task 9 review finding 6; TEST-PLAN times it).
     */
    public const REPORT_TIMEOUT = 12.0;

    /** How long the page waits for overview.php as a whole (both calls in a row, plus PHP's start). */
    public const TIMEOUT = 21.0;

    /** @return float the limit of one core call inside overview.php */
    public static function timeout(string $command): float
    {
        return $command === 'report' ? self::REPORT_TIMEOUT : self::CORE_TIMEOUT;
    }

    /** The public key may be at most this long (an ed25519 line is about 100 bytes). */
    private const KEY_READ_LIMIT = 4096;

    /**
     * The public key as one validated `ssh-ed25519` line.
     *
     * @return array{key: string, error: string}
     */
    public static function publicKey(string $path): array
    {
        try {
            if (is_link($path) || !is_file($path)) {
                throw new RuntimeException(sprintf('%s is missing; run the installer again (plesk bin extension --exec relical post-install.php)', $path));
            }
            $content = @file_get_contents($path, false, null, 0, self::KEY_READ_LIMIT);
            if ($content === false) {
                throw new RuntimeException(sprintf('could not read %s', $path));
            }

            return ['key' => HostKey::publicKeyLine($content), 'error' => ''];
        } catch (Throwable $e) {
            return ['key' => '', 'error' => $e->getMessage()];
        }
    }

    /**
     * A core call's outcome as overview.php prints it.
     *
     * @param array{code: int, stdout: string, stderr: string, timed_out: bool} $result
     * @return array{code: int, stdout: string, stderr: string, timed_out: bool}
     */
    public static function call(array $result): array
    {
        return [
            'code' => $result['code'],
            'stdout' => $result['stdout'],
            'stderr' => $result['stderr'],
            'timed_out' => $result['timed_out'],
        ];
    }

    /**
     * Reads overview.php's answer, whatever came back: a part that is
     * missing or of the wrong shape reads as a failed call whose stderr says
     * why ($error: RootScripts::error() of the whole call).
     *
     * @param ?array<mixed> $data
     * @return array{public_key: array{key: string, error: string}, status: array{code: int, stdout: string, stderr: string, timed_out: bool}, report: array{code: int, stdout: string, stderr: string, timed_out: bool}, last_failure: ?array{unit: string, time: string}, config_destination: string, escrow_record: ?array{name: string, time: string}}
     */
    public static function parse(?array $data, string $error): array
    {
        $key = $data['public_key'] ?? null;
        $out = [
            'public_key' => is_array($key) && is_string($key['key'] ?? null) && is_string($key['error'] ?? null)
                ? ['key' => $key['key'], 'error' => $key['error']]
                : ['key' => '', 'error' => $error],
        ];
        $out['last_failure'] = Notify::parseRecord($data['last_failure'] ?? null);
        $out['config_destination'] = is_string($data['config_destination'] ?? null) ? $data['config_destination'] : '';
        $out['escrow_record'] = self::parseEscrowRecord($data['escrow_record'] ?? null);
        foreach (['status', 'report'] as $part) {
            $call = $data[$part] ?? null;
            $out[$part] = is_array($call) && is_int($call['code'] ?? null) && is_string($call['stdout'] ?? null) && is_string($call['stderr'] ?? null)
                ? ['code' => $call['code'], 'stdout' => $call['stdout'], 'stderr' => $call['stderr'], 'timed_out' => ($call['timed_out'] ?? false) === true]
                : ['code' => -1, 'stdout' => '', 'stderr' => $error, 'timed_out' => false];
            if ($out[$part]['timed_out']) {
                $out[$part]['stderr'] = trim($out[$part]['stderr'] . "\nrelical did not answer within " . (int) self::timeout($part) . ' seconds');
            }
        }

        return $out;
    }

    /**
     * The last failure notify.php recorded, or null when there is none or it
     * cannot be read.
     *
     * @return ?array{unit: string, time: string}
     */
    public static function lastFailure(string $path): ?array
    {
        if (is_link($path) || !is_file($path)) {
            return null;
        }

        return Notify::parseRecord(json_decode((string) @file_get_contents($path, false, null, 0, 4096), true));
    }

    /** The largest escrow.json read: it lists every key file's hash, two per archive. */
    private const ESCROW_RECORD_LIMIT = 16 << 20;

    /**
     * The last verified key escrow upload from the core's escrow.json
     * (`{name, time, recipients, files}`): its bundle name and time, or
     * null when there is none or it cannot be read. The recipients and
     * hashes stay behind.
     *
     * @return ?array{name: string, time: string}
     */
    public static function escrowRecord(string $path): ?array
    {
        if (is_link($path) || !is_file($path)) {
            return null;
        }
        $text = @file_get_contents($path, false, null, 0, self::ESCROW_RECORD_LIMIT);
        if (!is_string($text) || strlen($text) >= self::ESCROW_RECORD_LIMIT) {
            return null;
        }

        return self::parseEscrowRecord(json_decode($text, true, 8));
    }

    /**
     * A record's name and time, each by its pattern (the core's bundle name
     * `relical-keys-<server_id>-<UTC YYYYMMDDTHHMMSSZ>.tar.age`, an RFC 3339
     * time), else null.
     *
     * @return ?array{name: string, time: string}
     */
    public static function parseEscrowRecord(mixed $data): ?array
    {
        if (!is_array($data) || !is_string($data['name'] ?? null) || !is_string($data['time'] ?? null)) {
            return null;
        }
        if (preg_match('/^relical-keys-[A-Za-z0-9][A-Za-z0-9.-]{0,252}-[0-9]{8}T[0-9]{6}Z\.tar\.age$/D', $data['name']) !== 1
            || \DateTimeImmutable::createFromFormat(\DateTimeInterface::RFC3339, $data['time']) === false) {
            return null;
        }

        return ['name' => $data['name'], 'time' => $data['time']];
    }

    /**
     * The line at the top of the settings page: when a backup last
     * succeeded, how many units failed or were skipped in the last report,
     * and the last failed run.
     *
     * @param list<array{last_success: string}>                          $rows        Status::rows()
     * @param array{available: bool, failed_count: int, skipped_count: int} $report      Report::fromCli()
     * @param ?array{unit: string, time: string}                         $lastFailure
     * @return array{last_success: string, failed: ?int, skipped: ?int, last_failure: string}
     */
    public static function headline(array $rows, array $report, ?array $lastFailure, ?\DateTimeZone $zone = null): array
    {
        $lastSuccess = '';
        foreach ($rows as $row) {
            // Status::show() gives 'Y-m-d H:i', which sorts as text.
            if (($row['last_success'] ?? '') > $lastSuccess) {
                $lastSuccess = (string) $row['last_success'];
            }
        }
        $failure = '';
        if ($lastFailure !== null) {
            $zone ??= new \DateTimeZone(date_default_timezone_get());
            $when = (new \DateTimeImmutable($lastFailure['time']))->setTimezone($zone)->format('Y-m-d H:i');
            // parseRecord() admits only Units::isService() units, each of which has a label.
            $failure = sprintf('%s at %s', Units::label($lastFailure['unit']), $when);
        }

        return [
            'last_success' => $lastSuccess,
            'failed' => $report['available'] ? $report['failed_count'] : null,
            'skipped' => $report['available'] ? $report['skipped_count'] : null,
            'last_failure' => $failure,
        ];
    }

    /**
     * The 0.3.0 destination config.json sends backups to, as
     * Destination::display() shows it, or '' when there is no
     * configuration, it cannot be read or its default destination is not
     * the 0.3.0 one. After a reinstall Plesk's settings are empty while the
     * old config.json is still in force; the settings page says so. A
     * configuration written from destination and job records alone (no
     * 0.3.0 settings saved) has a record as its default, which is not
     * that case.
     */
    public static function configuredDestination(string $path): string
    {
        if (is_link($path) || !is_file($path)) {
            return '';
        }
        $config = json_decode((string) @file_get_contents($path, false, null, 0, 65536), true);
        if (!is_array($config)) {
            return '';
        }
        $name = $config['default_destination'] ?? null;
        $destination = $name === ConfigWriter::DESTINATION ? ($config['destinations'][$name] ?? null) : null;
        if (!is_array($destination) || !is_string($destination['repository'] ?? null)
            || preg_match('#^sftp:([^@/\s]+)@([^:/\s]+):(\S*?)/\{subscription\}$#D', $destination['repository'], $m) !== 1) {
            return '';
        }
        $port = 22;
        if (is_string($destination['sftp_args'] ?? null) && preg_match('/(?:^|\s)-p (\d{1,5})(?:\s|$)/', $destination['sftp_args'], $p) === 1) {
            $port = (int) $p[1];
        }

        return sprintf('%s@%s:%s (port %d)', $m[1], $m[2], $m[3], $port);
    }
}
