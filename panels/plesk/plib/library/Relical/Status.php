<?php

declare(strict_types=1);

namespace Noiz\Relical;

use DateTimeImmutable;
use DateTimeZone;
use RuntimeException;
use Throwable;

/**
 * The administrator's status table, from `relical status` (state.json:
 * subscription -> unit key -> action -> last result). Pure: the controller
 * runs `cli.php status` and hands the output here.
 */
final class Status
{
    /** The unit key the core uses for forget, check and stats results. */
    public const REPOSITORY_KEY = 'repository';

    /** The state key prefix of an archive result: `archive:<domain>` (contract 4.4). */
    public const ARCHIVE_PREFIX = 'archive:';

    /** The state key of the key escrow upload, under `_server` (contract 4.4). */
    public const ESCROW_KEY = 'escrow';

    /** The archive states the column names, in order; any other state follows them. */
    private const ARCHIVE_STATES = ['active' => 'Active', 'frozen' => 'Frozen', 'held' => 'Held', 'blocked' => 'Blocked'];

    /** States that are a problem by themselves (a duplicate binding archives nothing). */
    private const BAD_STATES = ['blocked'];

    /** The state of an archive whose domain is no longer archived (it belongs to a domain that was). */
    private const HELD_STATE = 'held';

    /**
     * What the core says when a repository key has no recorded owner
     * (core/internal/job/run.go: "... run relical adopt --subscription S
     * once ..."). Matching the text is fragile; a structured flag in the
     * core's result (`needs_adopt: true`) would be better and should replace
     * this when the core has one.
     */
    public const ADOPT_HINT = 'relical adopt';

    /**
     * @return array<string, array<string, array<string, array<string, mixed>>>> the state
     * @throws RuntimeException with the core's error, or when the output is not a state
     */
    public static function parse(string $stdout): array
    {
        try {
            $data = json_decode($stdout, true, 16, JSON_THROW_ON_ERROR);
        } catch (Throwable $e) {
            throw new RuntimeException('relical status did not print JSON');
        }
        if (!is_array($data)) {
            throw new RuntimeException('relical status did not print a state');
        }
        if (isset($data['error']) && is_string($data['error'])) {
            throw new RuntimeException($data['error']);
        }
        $state = [];
        foreach ($data as $subscription => $units) {
            if (!is_string($subscription) || !is_array($units)) {
                continue;
            }
            foreach ($units as $unit => $actions) {
                if (!is_string($unit) || !is_array($actions)) {
                    continue;
                }
                foreach ($actions as $action => $result) {
                    if (is_string($action) && is_array($result)) {
                        $state[$subscription][$unit][$action] = $result;
                    }
                }
            }
        }

        return $state;
    }

    /**
     * One row per subscription, sorted by name with `_server` last.
     *
     * @param array<string, array<string, array<string, array<string, mixed>>>> $state
     * @param list<array<string, mixed>> $archives the report's `archives` (Report::fromCli())
     * `needs_adopt` is set when a failed result asks the administrator to
     * adopt the repository (ADOPT_HINT).
     *
     * The backup columns (units, last success, last error) come from the
     * backup units only. Archive results (`archive:<domain>`) and the
     * escrow upload (`escrow`) go into `archive`, the Archive column: see
     * archiveColumn(). A subscription the report lists archives for has a
     * row even when nothing of it was backed up; `can_back_up` is set only
     * on a subscription's row with backup results, so a row made from
     * archives alone (an archive held after its subscription was deleted,
     * a subscription with nothing to back up) offers no backup.
     *
     * @return list<array{subscription: string, units: list<array{unit: string, ok: bool, time: string}>, last_success: string, last_error: string, stored_bytes: ?int, needs_adopt: bool, can_back_up: bool, archive: array{domains: int, states: list<array{label: string, count: int, bad: bool}>, errors: list<string>, warnings: list<string>, escrow: ?array{ok: bool, time: string, error: string}}}>
     */
    public static function rows(array $state, ?DateTimeZone $zone = null, array $archives = []): array
    {
        $zone ??= new DateTimeZone(date_default_timezone_get());
        $names = array_keys($state);
        foreach ($archives as $entry) {
            if (!in_array($entry['subscription'], $names, true)) {
                $names[] = $entry['subscription'];
            }
        }
        usort($names, static fn (string $a, string $b): int => [$a === Paths::SERVER_REPO, $a] <=> [$b === Paths::SERVER_REPO, $b]);

        $rows = [];
        foreach ($names as $subscription) {
            $units = [];
            $lastSuccess = null;
            $errors = [];
            $stored = null;
            $needsAdopt = false;
            $results = $state[$subscription] ?? [];
            $keys = array_filter(array_keys($results), static fn (string $key): bool => !self::isArchiveKey($key));
            usort($keys, [self::class, 'unitOrder']);
            foreach ($keys as $unit) {
                foreach ($results[$unit] as $action => $result) {
                    $time = self::time($result['time'] ?? null);
                    $ok = ($result['ok'] ?? false) === true;
                    if ($unit === self::REPOSITORY_KEY && $action === 'stats' && $ok && is_int($result['stored_bytes'] ?? null)) {
                        $stored = $result['stored_bytes'];
                    }
                    if ($unit !== self::REPOSITORY_KEY && $action === 'backup') {
                        $units[] = ['unit' => $unit, 'ok' => $ok, 'time' => self::show($time, $zone)];
                        if ($ok && $time !== null && ($lastSuccess === null || $time > $lastSuccess)) {
                            $lastSuccess = $time;
                        }
                    }
                    if (!$ok) {
                        $what = $unit === self::REPOSITORY_KEY ? $action : $unit . ' ' . $action;
                        $error = trim((string) ($result['error'] ?? '')) ?: 'failed';
                        $needsAdopt = $needsAdopt || str_contains($error, self::ADOPT_HINT);
                        $errors[] = [$time, sprintf('%s: %s (%s)', $what, $error, self::show($time, $zone))];
                    }
                }
            }
            usort($errors, static fn (array $a, array $b): int => $b[0] <=> $a[0]);
            $rows[] = [
                'subscription' => $subscription,
                'units' => $units,
                'last_success' => self::show($lastSuccess, $zone),
                'last_error' => implode('; ', array_column($errors, 1)),
                'stored_bytes' => $stored,
                'needs_adopt' => $needsAdopt && $subscription !== Paths::SERVER_REPO,
                'can_back_up' => $keys !== [] && $subscription !== Paths::SERVER_REPO,
                'archive' => self::archiveColumn(
                    $results,
                    array_values(array_filter($archives, static fn (array $a): bool => $a['subscription'] === $subscription)),
                    $zone,
                ),
            ];
        }

        return $rows;
    }

    /** Whether a state key holds an archive or escrow result rather than a backup unit. */
    public static function isArchiveKey(string $key): bool
    {
        return $key === self::ESCROW_KEY || str_starts_with($key, self::ARCHIVE_PREFIX);
    }

    /**
     * The Archive column of one subscription, per domain, from the report's
     * entries and the `archive:<domain>` results in the state (the state
     * may be newer than the report, and without a report it is all there
     * is):
     *
     * - `domains`: the domains still archived (an entry in any state but
     *   held, so a state this extension does not know yet counts; or, with
     *   no entry, an archive result);
     * - `states`: how many entries are in each state, then how many
     *   domains are behind and how many failed (an entry not ok, or a
     *   failed last result); `bad` marks the ones to show as errors;
     * - `errors`: why, once per domain and text, with the time when the
     *   state has it;
     * - `warnings`: the report's warnings of the entries;
     * - `escrow`: the last key escrow upload (only under `_server`).
     *
     * @param array<string, array<string, array<string, mixed>>> $results the subscription's state
     * @param list<array<string, mixed>> $entries the report's archives of the subscription
     * @return array{domains: int, states: list<array{label: string, count: int, bad: bool}>, errors: list<string>, warnings: list<string>, escrow: ?array{ok: bool, time: string, error: string}}
     */
    private static function archiveColumn(array $results, array $entries, DateTimeZone $zone): array
    {
        $domains = [];
        foreach ($entries as $entry) {
            $domains[$entry['domain']]['entries'][] = $entry;
        }
        foreach ($results as $key => $actions) {
            if (str_starts_with($key, self::ARCHIVE_PREFIX) && strlen($key) > strlen(self::ARCHIVE_PREFIX)) {
                $domains[substr($key, strlen(self::ARCHIVE_PREFIX))]['results'] = $actions;
            }
        }
        ksort($domains, SORT_STRING);

        $states = [];
        $archived = 0;
        $behind = 0;
        $failed = 0;
        $errors = [];
        $warnings = [];
        foreach ($domains as $domain => $parts) {
            $entriesOf = $parts['entries'] ?? [];
            $isArchived = $entriesOf === [];
            $isBehind = false;
            $isFailed = false;
            $stateErrors = [];
            foreach ($parts['results'] ?? [] as $action => $result) {
                $facts = is_array($result['archive'] ?? null) ? $result['archive'] : [];
                if ($entriesOf === [] && is_int($facts['behind_bytes'] ?? null) && $facts['behind_bytes'] > 0) {
                    $isBehind = true;
                }
                if (($result['ok'] ?? false) !== true) {
                    $isFailed = true;
                    $error = trim((string) ($result['error'] ?? '')) ?: 'failed';
                    $stateErrors[] = $error;
                    $what = $action === 'archive' ? $domain : $domain . ' ' . $action;
                    $errors[] = sprintf('%s: %s (%s)', $what, $error, self::show(self::time($result['time'] ?? null), $zone));
                }
            }
            foreach ($entriesOf as $entry) {
                $states[$entry['state']] = ($states[$entry['state']] ?? 0) + 1;
                $isArchived = $isArchived || $entry['state'] !== self::HELD_STATE;
                $isBehind = $isBehind || ($entry['state'] === 'active' && ($entry['behind_bytes'] ?? 0) > 0);
                if ($entry['warning'] !== '') {
                    $warnings[] = $domain . ': ' . $entry['warning'];
                }
                if (!$entry['ok']) {
                    $isFailed = true;
                    $error = $entry['error'] !== '' ? $entry['error'] : 'failed';
                    if (!in_array($error, $stateErrors, true)) {
                        $errors[] = $domain . ': ' . $error;
                    }
                }
            }
            $archived += $isArchived ? 1 : 0;
            $behind += $isBehind ? 1 : 0;
            $failed += $isFailed ? 1 : 0;
        }

        $column = [];
        foreach (self::ARCHIVE_STATES as $state => $label) {
            if (isset($states[$state])) {
                $column[] = ['label' => $label, 'count' => $states[$state], 'bad' => in_array($state, self::BAD_STATES, true)];
                unset($states[$state]);
            }
        }
        ksort($states, SORT_STRING);
        foreach ($states as $state => $count) {
            $column[] = ['label' => ucfirst((string) $state), 'count' => $count, 'bad' => false];
        }
        if ($behind > 0) {
            $column[] = ['label' => 'Behind', 'count' => $behind, 'bad' => false];
        }
        if ($failed > 0) {
            $column[] = ['label' => 'Failed', 'count' => $failed, 'bad' => true];
        }

        $escrow = null;
        $result = self::latestEscrow($results);
        if (is_array($result)) {
            $ok = ($result['ok'] ?? false) === true;
            $escrow = [
                'ok' => $ok,
                'time' => self::show(self::time($result['time'] ?? null), $zone),
                'error' => $ok ? '' : (trim((string) ($result['error'] ?? '')) ?: 'failed'),
            ];
        }

        return ['domains' => $archived, 'states' => $column, 'errors' => $errors, 'warnings' => $warnings, 'escrow' => $escrow];
    }

    /**
     * The latest result under the escrow key of one subscription's state
     * (the core records action `escrow`), or null.
     *
     * @param array<string, array<string, array<string, mixed>>> $results
     * @return ?array<string, mixed>
     */
    private static function latestEscrow(array $results): ?array
    {
        $result = null;
        foreach ($results[self::ESCROW_KEY] ?? [] as $candidate) {
            if ($result === null || self::time($candidate['time'] ?? null) > self::time($result['time'] ?? null)) {
                $result = $candidate;
            }
        }

        return $result;
    }

    /**
     * The key escrow on the settings page: the last verified upload, from
     * the core's escrow.json (Overview::escrowRecord()), or, without one,
     * the last run when it succeeded (a dry run is never recorded); and the
     * last run under `_server`/`escrow` in the state, with its note or
     * error, so a failure shows beside the upload that still holds.
     *
     * @param array<string, array<string, array<string, array<string, mixed>>>> $state Status::parse()
     * @param ?array{name: string, time: string} $record
     * @return array{last_verified: ?array{time: string, name: string}, last: ?array{ok: bool, time: string, error: string, note: string}}
     */
    public static function escrow(array $state, ?array $record, ?DateTimeZone $zone = null): array
    {
        $zone ??= new DateTimeZone(date_default_timezone_get());
        $result = self::latestEscrow($state[Paths::SERVER_REPO] ?? []);
        $last = null;
        if (is_array($result)) {
            $ok = ($result['ok'] ?? false) === true;
            $last = [
                'ok' => $ok,
                'time' => self::show(self::time($result['time'] ?? null), $zone),
                'error' => $ok ? '' : (trim((string) ($result['error'] ?? '')) ?: 'failed'),
                'note' => $ok && is_string($result['note'] ?? null) ? trim($result['note']) : '',
            ];
        }
        $verified = null;
        if ($record !== null && self::time($record['time']) !== null) {
            $verified = ['time' => self::show(self::time($record['time']), $zone), 'name' => $record['name']];
        } elseif ($last !== null && $last['ok'] && $last['time'] !== '') {
            $verified = ['time' => $last['time'], 'name' => ''];
        }

        return ['last_verified' => $verified, 'last' => $last];
    }

    /** Bytes for people: 1023 B, 1.5 KiB, 2.0 GiB. */
    public static function bytes(?int $bytes): string
    {
        if ($bytes === null) {
            return '';
        }
        $units = ['B', 'KiB', 'MiB', 'GiB', 'TiB', 'PiB'];
        $value = (float) $bytes;
        $i = 0;
        while ($value >= 1024 && $i < count($units) - 1) {
            $value /= 1024;
            $i++;
        }

        return $i === 0 ? sprintf('%d B', $bytes) : sprintf('%.1f %s', $value, $units[$i]);
    }

    /**
     * Whether a process holds an flock on the file with device $device and
     * inode $inode (both from stat()), from the contents of /proc/locks,
     * which prints them as `MAJ:MIN:INODE` with the device numbers in hex.
     * Reading /proc/locks takes no lock itself, so asking never gets in the
     * way of a run that is starting.
     */
    public static function lockHeld(string $procLocks, int $device, int $inode): bool
    {
        [$major, $minor] = self::deviceNumbers($device);
        foreach (preg_split('/\R/', $procLocks) ?: [] as $line) {
            // "1: FLOCK  ADVISORY  WRITE 4242 08:01:131074 0 EOF"
            if (preg_match('/^\d+:\s+(?:->\s+)?FLOCK\s+\S+\s+\S+\s+\d+\s+([0-9a-f]+):([0-9a-f]+):(\d+)\s/i', $line, $m) === 1
                && (int) $m[3] === $inode && hexdec($m[1]) === $major && hexdec($m[2]) === $minor) {
                return true;
            }
        }

        return false;
    }

    /**
     * The process ids that hold an flock on the file with device $device
     * and inode $inode, from the contents of /proc/locks. A waiter (a line
     * with "->") holds nothing and is left out.
     *
     * @return list<int>
     */
    public static function lockHolders(string $procLocks, int $device, int $inode): array
    {
        [$major, $minor] = self::deviceNumbers($device);
        $pids = [];
        foreach (preg_split('/\R/', $procLocks) ?: [] as $line) {
            if (preg_match('/^\d+:\s+FLOCK\s+\S+\s+\S+\s+(\d+)\s+([0-9a-f]+):([0-9a-f]+):(\d+)\s/i', $line, $m) === 1
                && (int) $m[4] === $inode && hexdec($m[2]) === $major && hexdec($m[3]) === $minor) {
                $pids[] = (int) $m[1];
            }
        }

        return $pids;
    }

    /**
     * The major and minor numbers of a stat() `dev` (glibc's encoding:
     * major in bits 8-19 and 32-43, minor in bits 0-7 and 20-31).
     *
     * @return array{int, int}
     */
    public static function deviceNumbers(int $device): array
    {
        $major = (($device >> 8) & 0xfff) | (($device >> 32) & ~0xfff);
        $minor = ($device & 0xff) | (($device >> 12) & ~0xff);

        return [$major, $minor & 0xfffff];
    }

    private static function unitOrder(string $a, string $b): int
    {
        $rank = static function (string $unit): array {
            $order = ['mail' => 0, 'files' => 1, 'db' => 2, 'panel-config' => 4, self::REPOSITORY_KEY => 5];
            if (str_starts_with($unit, 'db:')) {
                return [3, $unit];
            }

            return [$order[$unit] ?? 3, $unit];
        };

        return $rank($a) <=> $rank($b);
    }

    /** @param mixed $value */
    private static function time($value): ?DateTimeImmutable
    {
        if (!is_string($value) || $value === '' || str_starts_with($value, '0001-01-01')) {
            return null;
        }
        try {
            return new DateTimeImmutable($value);
        } catch (Throwable $e) {
            return null;
        }
    }

    private static function show(?DateTimeImmutable $time, DateTimeZone $zone): string
    {
        return $time === null ? '' : $time->setTimezone($zone)->format('Y-m-d H:i');
    }
}
