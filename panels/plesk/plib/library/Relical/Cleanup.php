<?php

declare(strict_types=1);

namespace Noiz\Relical;

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;

/**
 * The administrator's clean-up by date of one domain, optionally one
 * mailbox (design 5.4, 8.2; `index/cleanup`). Pure: the controller hands
 * in the subscription page's row of the domain (AdminSubscriptionView),
 * its archive status and the record of the dry run.
 *
 * 1. The dry run (`cleanup-dry-run`): mail received before a date, or
 *    older than N days, at least one day in the past (the core refuses a
 *    later cut-off too); offered only while the domain is archived and its
 *    archive is active. The core stores the plan and prints it.
 * 2. The run (`cleanup`): only that finished dry run's plan, before it
 *    expires, for the same subscription and domain (and the dry run's
 *    mailbox), with the domain name typed exactly. Nothing else of the
 *    form reaches the core.
 */
final class Cleanup
{
    public const JOB_LABELS = [
        'cleanup-dry-run' => 'Clean-up (dry run first)',
        'cleanup' => 'Clean-up',
    ];

    /** The youngest cut-off: one day before now (design 5.3 R1). */
    public const MIN_AGE_SECONDS = 86400;

    /** The most days a clean-up may reach back: a hundred years. */
    public const MAX_DAYS = 36500;

    private const PLAN = '/^p[0-9a-f]{16}$/D';

    /**
     * Whether the clean-up is offered for a row of the subscription page:
     * the domain is archived now and its archive is active (not frozen,
     * held or missing).
     *
     * @param array<string, mixed> $row
     */
    public static function offered(array $row): bool
    {
        return ($row['state'] ?? null) === 'active' && ($row['archive']['state'] ?? null) === 'active' && is_string($row['archive']['id'] ?? null);
    }

    /**
     * The archived mailboxes of the domain, by local part, as the
     * optional mailbox of a clean-up (`--mailbox LOCAL`).
     *
     * @param array<mixed> $status archive-status (contract 4.3)
     * @return array<string, string> local part => login
     */
    public static function mailboxOptions(array $status, string $domain): array
    {
        $out = [];
        foreach (is_array($status['mailboxes'] ?? null) ? $status['mailboxes'] : [] as $box) {
            foreach (is_array($box['logins'] ?? null) ? $box['logins'] : [] as $login) {
                if (!is_string($login) || !str_ends_with($login, '@' . $domain)) {
                    continue;
                }
                $local = substr($login, 0, -strlen('@' . $domain));
                try {
                    $out[Command::mailbox($local)] = $login;
                } catch (InvalidArgumentException $e) {
                    continue;
                }
            }
        }
        ksort($out, SORT_STRING);

        return $out;
    }

    /**
     * What the dry run sends (after the job id, kind, subscription and
     * actor).
     *
     * @param array<string, mixed> $row    the subscription page's row of the domain
     * @param array<mixed>         $status archive-status of the domain
     * @param array<string, mixed> $input  when (date, days), date (YYYY-MM-DD), days, mailbox (a local part, optional)
     * @return list<string>
     * @throws InvalidArgumentException with a sentence for the form
     */
    public static function dryRunFlags(array $row, array $status, array $input, int $now, ?DateTimeZone $zone = null): array
    {
        if (!self::offered($row)) {
            throw new InvalidArgumentException(sprintf('A clean-up of %s is offered only while its archive is active.', (string) ($row['name'] ?? '')));
        }
        if (($status['archive'] ?? null) !== $row['archive']['id']) {
            throw new InvalidArgumentException(sprintf('The archive of %s could not be read.', $row['name']));
        }
        $when = self::field($input, 'when');
        if ($when === 'date') {
            $before = ArchiveRequest::date(self::field($input, 'date'), $zone, 'before which mail is removed');
            if ($before === null) {
                throw new InvalidArgumentException('Write the date before which mail is removed as YYYY-MM-DD, for example 2026-01-31.');
            }
        } elseif ($when === 'days') {
            $days = self::field($input, 'days');
            if (preg_match('/^[1-9][0-9]{0,4}$/D', $days) !== 1 || (int) $days > self::MAX_DAYS) {
                throw new InvalidArgumentException(sprintf('Give the age as a number of days from 1 to %d.', self::MAX_DAYS));
            }
            $before = $now - (int) $days * 86400;
        } else {
            throw new InvalidArgumentException('Choose a date or an age.');
        }
        if ($before > $now - self::MIN_AGE_SECONDS) {
            throw new InvalidArgumentException('The clean-up date must be at least one day in the past.');
        }
        $flags = ['--domain', Command::domain($row['name'])];
        $mailbox = self::field($input, 'mailbox');
        if ($mailbox !== '') {
            if (!array_key_exists($mailbox, self::mailboxOptions($status, $row['name']))) {
                throw new InvalidArgumentException('Choose one of the mailboxes in the list, or none for every mailbox.');
            }
            array_push($flags, '--mailbox', $mailbox);
        }
        array_push($flags, '--before', Command::unixSeconds((string) $before));

        return $flags;
    }

    /**
     * What the run sends: the plan of its own finished dry run, which has
     * not expired, with the domain name typed.
     *
     * @param array<string, mixed>  $row
     * @param ?array<string, mixed> $dryRun the record of the dry run (archive-job.php --result)
     * @return list<string>
     * @throws InvalidArgumentException with a sentence for the form
     */
    public static function runFlags(array $row, ?array $dryRun, string $typed, int $now): array
    {
        $name = (string) ($row['name'] ?? '');
        $result = is_array($dryRun['result'] ?? null) ? $dryRun['result'] : null;
        if (!self::offered($row) || $dryRun === null || ($dryRun['kind'] ?? null) !== 'cleanup-dry-run' || ($dryRun['state'] ?? null) !== 'done'
            || ($dryRun['subscription'] ?? null) !== ($row['subscription'] ?? null) || ($dryRun['domain'] ?? null) !== $name
            || $result === null || ($result['domain'] ?? null) !== $name || !is_string($result['plan'] ?? null) || preg_match(self::PLAN, $result['plan']) !== 1) {
            throw new InvalidArgumentException(sprintf('A clean-up runs only after its own finished dry run of %s; start the dry run first.', $name));
        }
        $expires = is_string($result['expires'] ?? null) ? DateTimeImmutable::createFromFormat('Y-m-d\TH:i:s\Z', $result['expires'], new DateTimeZone('UTC')) : false;
        if ($expires === false || $expires->getTimestamp() <= $now) {
            throw new InvalidArgumentException('The plan of this dry run has expired: start the dry run again.');
        }
        if ($typed !== $name) {
            throw new InvalidArgumentException(sprintf('Type the domain name %s exactly to confirm.', $name));
        }
        $flags = ['--domain', Command::domain($name)];
        $args = is_array($dryRun['args'] ?? null) ? $dryRun['args'] : [];
        $at = array_search('--mailbox', $args, true);
        if ($at !== false && is_string($args[$at + 1] ?? null)) {
            array_push($flags, '--mailbox', Command::mailbox($args[$at + 1]));
        }
        array_push($flags, '--plan', $result['plan'], '--confirm', $name);

        return $flags;
    }

    /**
     * What a finished clean-up job says (as AdminSubscriptionView::jobSummary,
     * which hands these kinds here); null for another kind.
     *
     * @param ?array<mixed> $result
     * @return ?array{lines: list<string>, table: ?array{head: list<string>, rows: list<list<string>>}}
     */
    public static function summary(string $kind, ?array $result): ?array
    {
        if (!isset(self::JOB_LABELS[$kind])) {
            return null;
        }
        $result ??= [];
        $text = static fn (mixed $v): string => is_scalar($v) ? (string) $v : '';
        $int = static fn (mixed $v): int => is_int($v) ? $v : 0;
        if ($kind === 'cleanup-dry-run') {
            $total = is_array($result['total'] ?? null) ? $result['total'] : [];
            $before = is_int($result['before'] ?? null) ? gmdate('Y-m-d H:i', $result['before']) . ' UTC' : '?';
            $lines = [
                sprintf('Mail of %s received before %s that would be removed from the mailboxes now: %d messages (%s). Nothing was removed.', $text($result['domain'] ?? ''), $before, $int($total['remove_messages'] ?? null), Status::bytes($int($total['remove_bytes'] ?? null))),
                sprintf('The plan %s is valid until %s. Mail older than the date that is not archived yet is archived first.', $text($result['plan'] ?? ''), $text($result['expires'] ?? '')),
            ];
            // What the dry run skipped, as the copy skips it (a mailbox or
            // a folder): nothing of it is in the plan.
            foreach (is_array($result['warnings'] ?? null) ? $result['warnings'] : [] as $w) {
                if (is_string($w) && $w !== '') {
                    $lines[] = 'Not in the plan, so not cleaned up: ' . $w . '.';
                }
            }
            $rows = [];
            foreach (is_array($result['mailboxes'] ?? null) ? $result['mailboxes'] : [] as $m) {
                if (is_array($m)) {
                    $rows[] = [$text($m['login'] ?? ''), $text($m['remove_messages'] ?? ''), Status::bytes($int($m['remove_bytes'] ?? null)), $text($m['archive_first_messages'] ?? ''), Status::bytes($int($m['archive_first_bytes'] ?? null)), $text($m['kept_flagged'] ?? ''), $text($m['exempt_folders'] ?? ''), (string) $int($m['skipped_folders'] ?? null)];
                }
            }

            return ['lines' => $lines, 'table' => ['head' => ['Mailbox', 'Would be removed', 'Size', 'Archived first', 'Size', 'Flagged, kept', 'Exempt folders', 'Skipped folders'], 'rows' => $rows]];
        }
        $lines = [];
        foreach (array_is_list($result) ? $result : [] as $r) {
            if (!is_array($r) || !is_array($r['archive']['removal'] ?? null)) {
                continue;
            }
            $removal = $r['archive']['removal'];
            $lines[] = sprintf('Clean-up: %d of %d planned messages (%s) removed from the mailboxes.', $int($removal['removed'] ?? null), $int($removal['planned'] ?? null), Status::bytes($int($removal['removed_bytes'] ?? null)));
            if (($removal['state'] ?? null) === 'stopped' || ($removal['state'] ?? null) === 'skipped') {
                $lines[] = 'It stopped: ' . $text($removal['reason'] ?? '') . '.';
            }
            // Each mailbox that kept planned messages, and why.
            foreach (is_array($removal['mailboxes'] ?? null) ? $removal['mailboxes'] : [] as $m) {
                if (is_array($m) && $int($m['skipped'] ?? null) > 0) {
                    $lines[] = sprintf('%s: %d of %d planned messages removed, %d left: %s.', $text($m['login'] ?? ''), $int($m['removed'] ?? null), $int($m['planned'] ?? null), $int($m['skipped']), $text($m['reason'] ?? ''));
                }
            }
            if ($text($r['note'] ?? '') !== '') {
                $lines[] = $text($r['note']) . '.';
            }
            if (($r['ok'] ?? null) === false) {
                $lines[] = 'Failed: ' . $text($r['error'] ?? '');
            }
        }

        return ['lines' => $lines, 'table' => null];
    }

    /** @param array<string, mixed> $input */
    private static function field(array $input, string $name): string
    {
        $value = $input[$name] ?? '';

        return is_string($value) ? $value : (is_int($value) ? (string) $value : '');
    }
}
