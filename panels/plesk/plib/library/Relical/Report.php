<?php

declare(strict_types=1);

namespace Noiz\Relical;

use Throwable;

/**
 * The "last report" block, from `relical report` (the nightly summary:
 * counts, failures, stored bytes and per-subscription rows). The command
 * arrives with core Task 5; until then the core answers "unknown command"
 * and the block says the report is not available yet.
 *
 * The shape is core/internal/job/report.go's Report (TestReportShape pins
 * the keys there; tests/fixtures/report.json is that core's own output for
 * a sample state, written by its TestReportSample):
 *
 *     {generated, subscriptions, ok, failed, skipped_rows, stored_bytes,
 *      rows: [{subscription, unit, ok, time, error, stored_bytes}],
 *      renamed: [{name, renamed_from, note}],
 *      skipped: [{name, reason}],
 *      warnings: [string]}
 *
 * `skipped` is the inventory's list of subscriptions left out and why: by
 * the adapter, or by validation (an invalid inventory entry, which also
 * has a failed row with unit `inventory`; its time is the report's, so it
 * is not shown). An older core sends a count there instead, and both are
 * read. `skipped_rows` counts the units that were skipped rather than
 * backed up (a database of a type the core cannot dump). Warnings are a
 * stale backup or check, or an inventory that could not be loaded, and
 * from 0.3.0 also archive warnings (held, purge due, behind, escrow).
 *
 * 0.3.0 adds two keys (docs/contract/0.3.0.md 4.4, fixture
 * tests/fixtures/contract/report.json):
 *
 *     archives: [{domain, subscription, archive, state, ok, last_run,
 *                 last_success, messages, stored_bytes, behind_bytes,
 *                 removed_24h, warning, error}]
 *     critical: [string]
 *
 * `archives` are not rows: an archive that is not ok is not a backup
 * failure and is not counted in `failures`; Status builds the Archive
 * column from them. `critical` is the banner at the top of the main page,
 * so nothing in it is ever dropped: an entry that is not text is shown as
 * JSON.
 *
 * 0.4.0 adds `jobs` (docs/contract/0.4.0.md "Reading a job", fixture
 * tests/fixtures/contract/report-jobs.json): one entry per job with its
 * own rows. A job's rows are not the 0.3.0 rows, so they are not counted
 * in `failures` here; the key is known, so it is not named in `unknown`.
 *
 * A key this extension does not read (at the top or in an archive
 * entry) is named in `unknown`, and an archive entry without its domain,
 * subscription, state or ok is counted in `archives_unreadable`, so a newer
 * core's additions are seen instead of silently left out.
 */
final class Report
{
    /** The summary counters shown, in order, with their labels. */
    private const SUMMARY = [
        'subscriptions' => 'Subscriptions',
        'ok' => 'Succeeded',
        'failed' => 'Failed',
        'skipped' => 'Skipped',
        'skipped_rows' => 'Units skipped',
    ];

    /**
     * Every top-level key of the report this extension knows: the 0.2.1 keys,
     * 0.3.0's two and 0.4.0's `jobs` (docs/contract/0.4.0.md "Reading a job"),
     * which this block does not show (a job's results belong to its own screens).
     */
    private const KEYS = ['generated', 'subscriptions', 'ok', 'failed', 'skipped_rows', 'stored_bytes', 'rows', 'renamed', 'skipped', 'warnings', 'archives', 'critical', 'jobs'];

    /** Every key of an `archives` entry. */
    private const ARCHIVE_KEYS = ['domain', 'subscription', 'archive', 'state', 'ok', 'last_run', 'last_success', 'messages', 'stored_bytes', 'behind_bytes', 'removed_24h', 'warning', 'error'];

    /** The unit of a failed row for an invalid inventory entry (core job.InventoryUnit). */
    public const INVENTORY_UNIT = 'inventory';

    /**
     * @return array{available: bool, message: string, generated: string, summary: list<array{label: string, value: string}>, warnings: list<string>, failures: list<string>, renamed: list<string>, skipped: list<string>, skipped_count: int, skipped_rows: int, failed_count: int, archives: list<array{domain: string, subscription: string, archive: ?string, state: string, ok: bool, last_run: ?string, last_success: ?string, messages: ?int, stored_bytes: ?int, behind_bytes: ?int, removed_24h: ?int, warning: string, error: string}>, archives_unreadable: int, critical: list<string>, unknown: list<string>}
     */
    public static function fromCli(int $code, string $stdout, string $stderr): array
    {
        $empty = ['available' => false, 'message' => '', 'generated' => '', 'summary' => [], 'warnings' => [], 'failures' => [], 'renamed' => [], 'skipped' => [], 'skipped_count' => 0, 'skipped_rows' => 0, 'failed_count' => 0, 'archives' => [], 'archives_unreadable' => 0, 'critical' => [], 'unknown' => []];

        if ($code === 2 && str_contains($stderr, 'unknown command')) {
            return ['message' => 'This version of the Relical core has no report yet.'] + $empty;
        }
        try {
            $data = json_decode($stdout, true, 32, JSON_THROW_ON_ERROR);
        } catch (Throwable $e) {
            $data = null;
        }
        if (!is_array($data)) {
            return ['message' => sprintf('The report could not be read (exit %d).', $code)] + $empty;
        }
        if (isset($data['error']) && is_string($data['error'])) {
            return ['message' => 'The report could not be made: ' . $data['error']] + $empty;
        }

        $skipped = [];
        if (is_array($data['skipped'] ?? null)) {
            foreach ($data['skipped'] as $entry) {
                if (is_array($entry) && is_string($entry['name'] ?? null) && is_string($entry['reason'] ?? null)) {
                    $skipped[] = implode(': ', array_filter([$entry['name'], $entry['reason']], static fn (string $s): bool => $s !== ''));
                }
            }
            $data['skipped'] = count($skipped);
        }

        $summary = [];
        foreach (self::SUMMARY as $key => $label) {
            if (is_int($data[$key] ?? null)) {
                $summary[] = ['label' => $label, 'value' => (string) $data[$key]];
            }
        }
        if (is_int($data['stored_bytes'] ?? null)) {
            $summary[] = ['label' => 'Stored', 'value' => Status::bytes($data['stored_bytes'])];
        }

        $failures = [];
        foreach (is_array($data['rows'] ?? null) ? $data['rows'] : [] as $row) {
            if (!is_array($row) || ($row['ok'] ?? true) !== false) {
                continue;
            }
            // An invalid inventory entry: the error says so, and the time is the report's own.
            $entry = ($row['unit'] ?? null) === self::INVENTORY_UNIT;
            $what = implode(' ', array_filter([
                is_string($row['subscription'] ?? null) ? $row['subscription'] : '',
                is_string($row['unit'] ?? null) && !$entry ? $row['unit'] : '',
            ], static fn (string $s): bool => $s !== ''));
            $error = is_string($row['error'] ?? null) && $row['error'] !== '' ? $row['error'] : ($entry ? 'invalid inventory entry' : 'failed');
            if (!$entry && is_string($row['time'] ?? null) && $row['time'] !== '') {
                $error .= ' (' . $row['time'] . ')';
            }
            $failures[] = ($what !== '' ? $what . ': ' : '') . $error;
        }

        $renamed = [];
        foreach (is_array($data['renamed'] ?? null) ? $data['renamed'] : [] as $entry) {
            if (is_array($entry) && is_string($entry['name'] ?? null) && is_string($entry['renamed_from'] ?? null)) {
                $renamed[] = sprintf('%s was %s; the old repository is kept', $entry['name'], $entry['renamed_from'])
                    . (is_string($entry['note'] ?? null) && $entry['note'] !== '' ? ' (' . $entry['note'] . ')' : '');
            } elseif (is_string($entry)) {
                $renamed[] = $entry;
            }
        }

        return [
            'available' => true,
            'message' => '',
            'generated' => is_string($data['generated'] ?? null) ? $data['generated'] : '',
            'summary' => $summary,
            'warnings' => array_values(array_filter(is_array($data['warnings'] ?? null) ? $data['warnings'] : [], static fn ($w): bool => is_string($w) && $w !== '')),
            'failures' => $failures,
            'renamed' => $renamed,
            'skipped' => $skipped,
            'skipped_count' => is_int($data['skipped'] ?? null) ? max(0, $data['skipped']) : 0,
            'skipped_rows' => is_int($data['skipped_rows'] ?? null) ? max(0, $data['skipped_rows']) : 0,
            'failed_count' => is_int($data['failed'] ?? null) ? max(0, $data['failed']) : count($failures),
        ] + self::archiveParts($data);
    }

    /**
     * `archives`, `critical` and the keys nothing here reads.
     *
     * @param array<mixed> $data the decoded report
     * @return array{archives: list<array<string, mixed>>, archives_unreadable: int, critical: list<string>, unknown: list<string>}
     */
    private static function archiveParts(array $data): array
    {
        $unknown = [];
        foreach (array_keys($data) as $key) {
            if (!in_array($key, self::KEYS, true)) {
                $unknown[] = (string) $key;
            }
        }

        $archives = [];
        $unreadable = 0;
        $entryUnknown = [];
        $list = $data['archives'] ?? [];
        if (!is_array($list) || !array_is_list($list)) {
            $list = [];
            $unreadable++;
        }
        foreach ($list as $entry) {
            $archive = is_array($entry) ? self::archive($entry) : null;
            if ($archive === null) {
                $unreadable++;
                continue;
            }
            $archives[] = $archive;
            foreach (array_keys($entry) as $key) {
                if (!in_array($key, self::ARCHIVE_KEYS, true)) {
                    $entryUnknown['archives[].' . $key] = true;
                }
            }
        }
        $entryUnknown = array_keys($entryUnknown);
        sort($entryUnknown);

        $critical = [];
        $entries = $data['critical'] ?? [];
        foreach (is_array($entries) ? $entries : [$entries] as $entry) {
            if ($entry === null || $entry === '') {
                continue;
            }
            $critical[] = is_string($entry) ? $entry : (string) json_encode($entry, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR);
        }

        return [
            'archives' => $archives,
            'archives_unreadable' => $unreadable,
            'critical' => $critical,
            'unknown' => array_merge($unknown, $entryUnknown),
        ];
    }

    /**
     * One `archives` entry, or null when it lacks what the Archive column
     * needs (a domain, its subscription, a state and ok). Other fields of
     * the wrong type read as null (numbers, times, the archive id) or ''.
     *
     * @param array<mixed> $entry
     * @return ?array<string, mixed>
     */
    private static function archive(array $entry): ?array
    {
        foreach (['domain', 'subscription', 'state'] as $key) {
            if (!is_string($entry[$key] ?? null) || $entry[$key] === '') {
                return null;
            }
        }
        if (!is_bool($entry['ok'] ?? null)) {
            return null;
        }
        $text = static fn (string $key): ?string => is_string($entry[$key] ?? null) && $entry[$key] !== '' ? $entry[$key] : null;
        $count = static fn (string $key): ?int => is_int($entry[$key] ?? null) ? $entry[$key] : null;

        return [
            'domain' => $entry['domain'],
            'subscription' => $entry['subscription'],
            'archive' => $text('archive'),
            'state' => $entry['state'],
            'ok' => $entry['ok'],
            'last_run' => $text('last_run'),
            'last_success' => $text('last_success'),
            'messages' => $count('messages'),
            'stored_bytes' => $count('stored_bytes'),
            'behind_bytes' => $count('behind_bytes'),
            'removed_24h' => $count('removed_24h'),
            'warning' => $text('warning') ?? '',
            'error' => $text('error') ?? '',
        ];
    }
}
