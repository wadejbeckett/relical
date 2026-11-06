<?php

declare(strict_types=1);

namespace Noiz\Relical;

use DateTimeImmutable;
use DateTimeZone;

/**
 * What the customer email archive pages show (design 8.3), from the
 * subscription's archived domains (ArchiveFlow::domains()), each domain's
 * archive-status and the settings in force. Pure.
 *
 * The texts say what the client can do and what will happen to their
 * mail; nothing of how the archive works inside (no archive ids, no
 * repositories, no alarms, no core messages). A frozen archive shows one
 * sentence and nothing else.
 */
final class CustomerArchiveView
{
    public const NOT_AVAILABLE = 'The email archive is not available at the moment.';
    public const CANNOT_READ = 'The email archive could not be read just now. Try again later; if it keeps happening, contact your hosting provider.';
    public const SET_BY_PROVIDER = 'Set by your provider';
    public const TAKES_EFFECT = 'Takes effect at the next archive run, within the hour.';

    /**
     * What a failed read of a root script shows: the server's words for an
     * administrator; for a customer the busy sentences, which are written
     * for customers, and CANNOT_READ for anything else (core and extension
     * messages, restic and repository errors).
     */
    public static function safeError(string $message, bool $admin): string
    {
        if ($admin || in_array($message, [ArchiveRead::BUSY, ArchiveRead::SERVER_BUSY, RestoreRecord::READ_BUSY, RestoreRecord::READ_SERVER_BUSY], true)) {
            return $message;
        }

        return self::CANNOT_READ;
    }

    /**
     * The overview: per archived domain its facts and mailboxes, or the
     * one sentence of a frozen archive.
     *
     * @param list<array{name: string, state: string}>                  $domains  ArchiveFlow::domains()
     * @param array<string, array{data: ?array<mixed>, error: string}> $statuses by domain name: archive-status's answer, or the error
     * @param int $ageDays the age in days from which mail is removed (EffectiveSettings, for the grace notice)
     * @return array{intro: string, domains: list<array<string, mixed>>}
     */
    public static function overview(array $domains, array $statuses, int $ageDays, ?DateTimeZone $zone = null): array
    {
        $zone ??= new DateTimeZone(date_default_timezone_get());
        $names = array_map(static fn (array $d): string => $d['name'], $domains);
        $rows = [];
        foreach ($domains as $domain) {
            $rows[] = self::domain($domain, $statuses[$domain['name']] ?? ['data' => null, 'error' => ''], $ageDays, $zone);
        }

        return [
            'intro' => $names === [] ? '' : sprintf(
                'Email archiving keeps a copy of every message in every mailbox of %s, including messages you delete later.',
                self::andList($names)
            ),
            'domains' => $rows,
        ];
    }

    /**
     * @param array{name: string, state: string}            $domain
     * @param array{data: ?array<mixed>, error: string}     $status
     * @return array<string, mixed>
     */
    private static function domain(array $domain, array $status, int $ageDays, DateTimeZone $zone): array
    {
        $row = ['name' => $domain['name'], 'available' => false, 'message' => self::NOT_AVAILABLE, 'facts' => [], 'mailboxes' => [], 'grace' => '', 'restore' => false];
        // Frozen (or blocked by a duplicated binding): one sentence, and
        // nothing is read for it.
        if ($domain['state'] !== 'active') {
            return $row;
        }
        $s = $status['data'];
        if (!is_array($s) || ($s['domain']['name'] ?? null) !== $domain['name']) {
            $row['message'] = $status['error'] === ArchiveRead::BUSY || $status['error'] === ArchiveRead::SERVER_BUSY ? $status['error'] : self::CANNOT_READ;

            return $row;
        }
        // The core's state counts over the usage document's, which can be
        // up to a few minutes older.
        if (($s['state'] ?? null) !== 'active') {
            return $row;
        }
        $int = static fn (mixed $v): int => is_int($v) ? $v : 0;
        $row['available'] = true;
        $row['message'] = '';
        $row['restore'] = true;
        $row['facts'] = [
            ['Messages', (string) $int($s['messages'] ?? null)],
            ['Archived size', Status::bytes($int($s['archived_bytes'] ?? null))],
            ['Oldest message', self::day($s['oldest_message'] ?? null, $zone)],
            ['Newest message', self::day($s['newest_message'] ?? null, $zone)],
            ['Last archived', self::time($s['last_success'] ?? null, $zone)],
        ];
        foreach (is_array($s['mailboxes'] ?? null) ? $s['mailboxes'] : [] as $box) {
            if (!is_array($box) || !is_int($box['mbx'] ?? null)) {
                continue;
            }
            $logins = array_values(array_filter(is_array($box['logins'] ?? null) ? $box['logins'] : [], 'is_string'));
            $row['mailboxes'][] = [
                'mbx' => (string) $box['mbx'],
                'address' => implode(', ', $logins),
                'messages' => (string) $int($box['messages'] ?? null),
                'size' => Status::bytes($int($box['bytes'] ?? null)),
                'live' => ($box['live'] ?? false) === true ? 'yes' : 'no longer in the panel',
            ];
        }
        $row['grace'] = self::grace($s['grace'] ?? null, $ageDays, $zone);

        return $row;
    }

    /**
     * The notice of a removal that waits for its grace period: "On 7
     * November 2026 after 03:05, 812 messages older than 365 days will be
     * removed from your mailboxes. They stay in your archive."
     */
    public static function grace(mixed $grace, int $ageDays, DateTimeZone $zone): string
    {
        if (!is_array($grace) || !is_string($grace['due'] ?? null) || !is_int($grace['messages'] ?? null)) {
            return '';
        }
        try {
            $due = (new DateTimeImmutable($grace['due']))->setTimezone($zone);
        } catch (\Exception $e) {
            return '';
        }

        return sprintf(
            'On %s after %s, %d message%s older than %d days will be removed from your mailboxes. They stay in your archive.',
            $due->format('j F Y'),
            $due->format('H:i'),
            $grace['messages'],
            $grace['messages'] === 1 ? '' : 's',
            $ageDays
        );
    }

    // ----- the settings page -----

    /**
     * The settings page: each choice the client may make, or what is in
     * force with "Set by your provider", and why a choice of the client's
     * is not in force.
     *
     * @param array<string, mixed> $doc the subscription file
     * @param array{client_may: list<string>, client_intervals: list<int>, client_min_age_days: int, backup_last_max: int} $limits
     * @param bool $copies whether the subscription has website backups (backup copies are offered only then)
     * @param list<array<string, mixed>> $domainRows domainRows()
     * @return array<string, mixed>
     */
    public static function settings(array $doc, EffectiveSettings $effective, array $limits, bool $copies, int $holdDays, array $domainRows): array
    {
        $locks = $doc['admin']['locks'];
        $s = $effective->subscription($doc);
        $intervals = $limits['client_intervals'];
        rsort($intervals);
        $intervalOptions = [];
        foreach ($intervals as $hours) {
            $intervalOptions[(string) $hours] = sprintf('Every %d hours', $hours);
        }
        $minAge = max($limits['client_min_age_days'], SubscriptionSettings::AGE_MIN);
        $notes = [];
        foreach (['interval_hours' => 'how often mail is archived', 'mode' => 'whether mail is removed from the mailboxes', 'age_days' => 'the age from which mail is removed', 'retention' => 'the number of backup copies'] as $key => $label) {
            if ($s[$key]['source'] !== EffectiveSettings::SOURCE_CLIENT && $s[$key]['ignored'] !== null && ($key !== 'retention' || $copies)) {
                $notes[] = sprintf('Your choice of %s is not in force: %s.', $label, str_replace('the administrator', 'your provider', (string) $s[$key]['ignored']));
            }
        }
        $retention = $s['retention']['value'];

        return [
            'rev' => (int) $doc['rev'],
            'interval' => [
                'allowed' => $effective->clientMay('interval', $locks) && $intervalOptions !== [],
                'value' => (string) $s['interval_hours']['value'],
                'options' => $intervalOptions,
                'text' => sprintf('Every %d hours', $s['interval_hours']['value']),
            ],
            'mode' => [
                'allowed' => $effective->clientMay('mode', $locks),
                'value' => $s['mode']['value'],
                'text' => self::modeText($s['mode']['value'], $s['age_days']['value']),
                'age_allowed' => $effective->clientMay('age', $locks),
                'age' => (string) $s['age_days']['value'],
                'age_min' => $minAge,
                'age_max' => ArchiveRequest::AGE_MAX_DAYS,
                'ack' => $doc['client']['single_copy_ack'] !== null,
            ],
            'flagged' => $s['keep_flagged']['value']
                ? 'Flagged messages are never removed from the mailboxes.'
                : 'Flagged messages are removed like the others.',
            'copies' => [
                'shown' => $copies,
                'allowed' => $copies && $effective->clientMay('copies', $locks),
                'value' => $s['retention']['source'] === EffectiveSettings::SOURCE_CLIENT && $retention !== null ? (string) $retention['last'] : '',
                'max' => $limits['backup_last_max'],
                'text' => $retention === null ? 'Your provider\'s choice' : self::retentionText($retention),
            ],
            'notes' => $notes,
            'domains' => $domainRows,
            'domains_allowed' => $effective->clientMay('domain_off', $locks),
            'hold' => sprintf('When archiving of a domain is switched off, its archive is kept for %d days. After that it can be deleted.', $holdDays),
        ];
    }

    /**
     * The domains whose archiving the client may switch off (or on again,
     * after switching it off), from Plesk's facts and the domain records.
     * A domain is listed only while the client may switch domains off: as
     * editable where the client's switch decides (row 3 of the 4.6 table,
     * or an archive the plan or the billing interface switched on), else
     * "Set by your provider" when it is archived; a domain the client did
     * not switch off and that is not archived is not listed (a client can
     * never switch a further domain on).
     *
     * @param array{account: array{id: string}, plan_item: bool, domains: list<array{guid: string, name: string, main: bool, mail: bool}>} $facts AdminSubscriptionPanel::read()
     * @param array<string, array{record: ?array<string, mixed>, error: string}> $records by GUID
     * @param array<string, mixed> $doc
     * @return list<array{guid: string, name: string, rev: int, off: bool, editable: bool, text: string}>
     */
    public static function domainRows(array $facts, array $records, array $doc, EffectiveSettings $effective): array
    {
        if (!$effective->clientMay('domain_off', $doc['admin']['locks'])) {
            return [];
        }
        $rows = [];
        foreach ($facts['domains'] as $domain) {
            if ($domain['mail'] !== true) {
                continue;
            }
            $record = $records[$domain['guid']]['record'] ?? null;
            if ($record === null) {
                continue;
            }
            $resolved = $effective->domain($doc, $record, [
                'account_id' => $facts['account']['id'], 'main' => $domain['main'], 'plan_item' => $facts['plan_item'], 'panel_suspended' => false,
            ]);
            $clientOff = in_array('client', $resolved['off_by'], true);
            $clientDecides = $resolved['record_applies'] && $record['admin']['archive'] === 'auto'
                && ($clientOff || ($resolved['on'] && in_array($resolved['row'], [5, 6], true)));
            if ($clientDecides) {
                $off = $clientOff;
                $rows[] = ['guid' => $domain['guid'], 'name' => $domain['name'], 'rev' => (int) $record['rev'], 'off' => $off, 'editable' => true,
                    'text' => $off ? 'Archiving is switched off' : 'Archived'];
            } elseif ($resolved['on']) {
                $rows[] = ['guid' => $domain['guid'], 'name' => $domain['name'], 'rev' => (int) $record['rev'], 'off' => false, 'editable' => false,
                    'text' => 'Archived. ' . self::SET_BY_PROVIDER . '.'];
            }
        }

        return $rows;
    }

    /**
     * What the removal dry run found (`archive --dry-run`, contract 4.3),
     * as the client reads it.
     *
     * @param ?array<mixed> $result the core's answer, null while there is none
     * @return array{lines: list<string>, rows: list<list<string>>}
     */
    public static function removalSummary(?array $result, ?DateTimeZone $zone = null): array
    {
        if ($result === null) {
            return ['lines' => [], 'rows' => []];
        }
        $zone ??= new DateTimeZone(date_default_timezone_get());
        $int = static fn (mixed $v): int => is_int($v) ? $v : 0;
        $total = is_array($result['total'] ?? null) ? $result['total'] : [];
        $lines = [];
        if (is_int($result['cutoff'] ?? null)) {
            $lines[] = sprintf(
                'Mail received before %s would be removed from the mailboxes now: %d message%s (%s). It stays in your archive. Nothing was removed.',
                (new DateTimeImmutable('@' . $result['cutoff']))->setTimezone($zone)->format('j F Y'),
                $int($total['remove_messages'] ?? null),
                $int($total['remove_messages'] ?? null) === 1 ? '' : 's',
                Status::bytes($int($total['remove_bytes'] ?? null))
            );
        } else {
            $lines[] = 'Nothing would be removed from the mailboxes now.';
        }
        $rows = [];
        foreach (is_array($result['mailboxes'] ?? null) ? $result['mailboxes'] : [] as $m) {
            if (is_array($m) && is_string($m['login'] ?? null)) {
                $rows[] = [$m['login'], (string) $int($m['remove_messages'] ?? null), Status::bytes($int($m['remove_bytes'] ?? null)), (string) $int($m['kept_flagged'] ?? null)];
            }
        }

        return ['lines' => $lines, 'rows' => $rows];
    }

    private static function modeText(string $mode, int $age): string
    {
        return $mode === 'copy-delete'
            ? sprintf('Keep a copy and remove mail older than %d days from the mailboxes', $age)
            : 'Keep a copy and leave the mail in the mailboxes';
    }

    /** @param array{daily: int, weekly: int, monthly: int, last: int} $r */
    private static function retentionText(array $r): string
    {
        if ($r['daily'] === 0 && $r['weekly'] === 0 && $r['monthly'] === 0) {
            return sprintf('The newest %d backup copies', $r['last']);
        }
        $parts = [];
        foreach (['daily' => 'daily', 'weekly' => 'weekly', 'monthly' => 'monthly', 'last' => 'newest'] as $key => $label) {
            if ($r[$key] > 0) {
                $parts[] = sprintf('%d %s', $r[$key], $label);
            }
        }

        return 'Backup copies kept: ' . implode(', ', $parts);
    }

    /** @param list<string> $names */
    private static function andList(array $names): string
    {
        if (count($names) <= 1) {
            return implode('', $names);
        }
        $last = array_pop($names);

        return implode(', ', $names) . ' and ' . $last;
    }

    private static function day(mixed $time, DateTimeZone $zone): string
    {
        if (!is_string($time) || $time === '') {
            return 'none yet';
        }
        try {
            return (new DateTimeImmutable($time))->setTimezone($zone)->format('Y-m-d');
        } catch (\Exception $e) {
            return 'none yet';
        }
    }

    private static function time(mixed $time, DateTimeZone $zone): string
    {
        if (!is_string($time) || $time === '') {
            return 'not yet';
        }
        try {
            return (new DateTimeImmutable($time))->setTimezone($zone)->format('Y-m-d H:i');
        } catch (\Exception $e) {
            return 'not yet';
        }
    }
}
