<?php

declare(strict_types=1);

namespace Noiz\Relical;

use InvalidArgumentException;

/**
 * What the administrator's subscription page shows (design 8.2,
 * `index/subscription?id=<plesk id>`), and what its POSTs send. Pure: the
 * controller reads Plesk (AdminSubscriptionPanel), the settings files
 * (subscription-settings.php) and the archives (archive-read.php status)
 * and hands the answers here; nothing here reads or writes anything.
 *
 * - The domains table: per mail domain the administrator's switch, the
 *   sources of design 4.6 (plan item, billing interface, client, panel),
 *   the result by the precedence table (EffectiveSettings::domain(), the
 *   one resolution), a conflict line when sources disagree, and a note
 *   when the domain's record was written under another account.
 * - The settings table: each setting in force with its source, why a
 *   client's choice is not in force, the administrator's lock and override.
 * - The archive facts per domain, from `archive-status` (index only), and
 *   the removal of the last 24 hours from the last report (contract 4.4).
 * - The actions offered per domain, each a long job (ArchiveJob). The
 *   clean-up (Cleanup), the archives page (ArchivesView) and archive
 *   restores have their own pages; the page links the clean-up of each
 *   active archive.
 */
final class AdminSubscriptionView
{
    /** The jobs this page starts, with their button labels. */
    public const JOB_LABELS = [
        'archive' => 'Archive now',
        'removal-dry-run' => 'Show what would be removed now',
        'rebuild-dry-run' => 'Rebuild index (dry run first)',
        'rebuild' => 'Rebuild index',
        'repair-dry-run' => 'Repair (dry run first)',
        'repair' => 'Repair',
        'ack' => 'Acknowledge',
    ];

    /** A real rebuild or repair runs only after its own finished dry run. */
    public const AFTER_DRY_RUN = ['rebuild' => 'rebuild-dry-run', 'repair' => 'repair-dry-run'];

    /**
     * The label of every job kind the administrator's pages start: this
     * page's, the clean-up's (Cleanup) and the archives page's
     * (ArchivesView), for the job status page.
     *
     * @return array<string, string>
     */
    public static function allJobLabels(): array
    {
        return self::JOB_LABELS + Cleanup::JOB_LABELS + ArchivesView::JOB_LABELS;
    }

    public const SWITCHES = ['auto' => 'Automatic', 'on' => 'On', 'off' => 'Off'];

    public const LOCK_LABELS = [
        'mode' => 'copy and delete',
        'age' => 'the age',
        'interval' => 'how often',
        'copies' => 'backup copies',
        'domain_off' => 'switching a domain off',
    ];

    private const SOURCE_LABELS = [
        EffectiveSettings::SOURCE_CLIENT => 'Client',
        EffectiveSettings::SOURCE_ADMIN => 'Administrator (this subscription)',
        EffectiveSettings::SOURCE_GLOBAL => 'Global default',
    ];

    /** Who switches archiving on or off, as the conflict lines name them. */
    private const WHO = ['admin' => 'the administrator', 'api' => 'the billing interface', 'plan' => 'the plan item', 'client' => 'the client'];

    private const FROZEN_BY = ['panel' => 'panel suspension', 'admin' => 'the administrator', 'api' => 'the billing interface'];

    /** The most a reason for an acknowledgement may be, in characters. */
    public const REASON_MAX = ArchiveJob::REASON_MAX;

    /**
     * @param array{id: string, name: string, account: array{id: string, login: string}, webspace_suspended: bool, plan_item: bool,
     *              domains: list<array{id: string, guid: string, name: string, main: bool, mail: bool, suspended: bool}>, notes?: list<string>} $facts
     *        what Plesk says about the subscription now (AdminSubscriptionPanel::read())
     * @param array<string, mixed> $doc the subscription's settings file (SubscriptionSettings::decode() or blank())
     * @param array<string, array{record: ?array<string, mixed>, error: string}> $records by domain GUID: the record
     *        (DomainSettings::decode() or blank()), or null with the reason it could not be read
     * @param array{client_may: list<string>, client_intervals: list<int>, client_min_age_days: int, backup_last_max: int} $limits
     * @param array<string, array{data: ?array<mixed>, error: string}> $statuses by domain name: archive-status's answer, or the error
     * @param array{available: bool, message: string, archives: list<array<string, mixed>>} $report the last report (Report::fromCli())
     * @return array<string, mixed>
     */
    public static function build(array $facts, array $doc, array $records, EffectiveSettings $effective, array $limits, array $statuses, array $report): array
    {
        $locks = $doc['admin']['locks'];
        $mailDomains = array_values(array_filter($facts['domains'], static fn (array $d): bool => $d['mail'] === true));
        $settings = $effective->subscription($doc);

        // Amendment A3: the subscription counts as suspended when its
        // webspace is, or its main domain, or any domain that is archived.
        // A suspension never switches archiving on, so which domains are
        // on does not depend on it.
        $suspended = $facts['webspace_suspended'];
        foreach ($facts['domains'] as $domain) {
            if ($domain['suspended'] !== true) {
                continue;
            }
            $record = $records[$domain['guid']]['record'] ?? null;
            if ($domain['main'] || ($record !== null && $effective->domain($doc, $record, self::domainFacts($facts, $domain, false))['on'])) {
                $suspended = true;
            }
        }

        $rows = [];
        foreach ($mailDomains as $index => $domain) {
            $rows[] = self::domainRow($index, $facts, $domain, $doc, $records[$domain['guid']] ?? ['record' => null, 'error' => 'not read'], $effective, $suspended, $statuses[$domain['name']] ?? null, $settings, $report);
        }

        $graceCancel = false;
        foreach ($rows as $row) {
            if (($row['archive']['grace'] ?? null) !== null) {
                $graceCancel = true;
            }
        }

        return [
            'header' => [
                'id' => $facts['id'],
                'name' => $facts['name'],
                'account' => sprintf('%s (id %s)', $facts['account']['login'], $facts['account']['id']),
                'panel' => $suspended ? 'suspended' : 'active',
            ],
            'domains' => $rows,
            'settings' => self::settingsRows($settings, $doc, $effective, $locks),
            'rev' => $doc['rev'],
            'frozen' => $doc['admin']['frozen'],
            'locks' => $locks,
            'grace_cancel' => $graceCancel,
            'notes' => array_values(array_map('strval', $facts['notes'] ?? [])),
            'report_message' => $report['available'] ? '' : $report['message'],
        ];
    }

    // ----- the domains table -----

    /** @return array{account_id: string, main: bool, plan_item: bool, panel_suspended: bool} */
    private static function domainFacts(array $facts, array $domain, bool $suspended): array
    {
        return ['account_id' => $facts['account']['id'], 'main' => $domain['main'], 'plan_item' => $facts['plan_item'], 'panel_suspended' => $suspended];
    }

    /**
     * @param array{record: ?array<string, mixed>, error: string} $read
     * @param ?array{data: ?array<mixed>, error: string}           $status
     * @param array<string, mixed>                                 $settings EffectiveSettings::subscription()
     * @param array<string, mixed>                                 $report   Report::fromCli()
     * @return array<string, mixed>
     */
    private static function domainRow(int $index, array $facts, array $domain, array $doc, array $read, EffectiveSettings $effective, bool $suspended, ?array $status, array $settings, array $report): array
    {
        $row = [
            'index' => $index,
            'subscription' => $facts['name'],
            'id' => $domain['id'],
            'guid' => $domain['guid'],
            'name' => $domain['name'],
            'main' => $domain['main'],
            'record_error' => '',
            'switch' => null,
            'rev' => null,
            'row' => null,
            'on' => false,
            'state' => 'unknown',
            'result' => '',
            'sources' => [],
            'conflicts' => [],
            'notes' => [],
            'other_account' => false,
            'archive' => null,
            'archive_error' => '',
            'actions' => [],
        ];
        $panelLine = 'Panel: ' . ($suspended || $domain['suspended'] ? 'suspended' : 'active');
        $planLine = 'Plan item: ' . ($domain['main'] ? ($facts['plan_item'] ? 'yes' : 'no') : 'not the main domain');
        $record = $read['record'];
        if ($record === null) {
            $row['record_error'] = $read['error'] !== '' ? $read['error'] : 'the record could not be read';
            $row['result'] = 'Unknown: the domain\'s switches cannot be read';
            $row['sources'] = [$planLine, $panelLine];

            return $row;
        }

        $locks = $doc['admin']['locks'];
        $resolved = $effective->domain($doc, $record, self::domainFacts($facts, $domain, $suspended));
        $applies = $resolved['record_applies'];
        $row['rev'] = $record['rev'];
        $row['switch'] = $applies ? $record['admin']['archive'] : 'auto';
        $row['row'] = $resolved['row'];
        $row['on'] = $resolved['on'];
        $row['state'] = $resolved['state'];
        $row['other_account'] = $resolved['other_account'];

        $clientMay = $effective->clientMay('domain_off', $locks);
        $clientWhy = in_array('domain_off', $locks, true)
            ? 'switching a domain off is locked for this subscription'
            : 'clients may not switch domains off';
        if (!$applies) {
            $api = 'ignored (set under another account)';
            $client = 'ignored (set under another account)';
        } else {
            $api = self::apiText($record['api']);
            $client = $record['client']['off'] === true
                ? ($clientMay ? 'switched off' : sprintf('switched off, but %s (ignored)', $clientWhy))
                : ($clientMay ? 'may switch it off' : 'may not switch it off');
        }
        $row['sources'] = [$planLine, 'Billing interface: ' . $api, 'Client: ' . $client, $panelLine];

        $row['result'] = self::resultText($resolved);
        if ($status !== null && is_array($status['data'])) {
            $row['archive'] = self::archiveFacts($status['data'], $settings);
            $row['archive']['removed_24h'] = self::removed24h($report, $facts['name'], $row['archive']['id']);
            if ($row['archive']['state'] === 'held') {
                $row['result'] .= sprintf('; archive held since %s (purge due %s)', $row['archive']['held_since'], $row['archive']['purge_due']);
            }
        } elseif ($status !== null) {
            $row['archive_error'] = $status['error'];
        }

        if ($applies) {
            $row['conflicts'] = self::conflicts($resolved, $record, $doc, $facts, $domain, $effective, $clientMay, $clientWhy);
        } else {
            $row['notes'][] = self::otherAccountNote($record);
        }
        $row['actions'] = self::actions($row);

        return $row;
    }

    /** @param array{archive: string, frozen: bool, since: ?string} $api */
    private static function apiText(array $api): string
    {
        $text = match ($api['archive']) {
            'on' => 'on',
            'ended' => 'ended',
            default => 'never called',
        };
        if ($api['archive'] !== 'none' && $api['since'] !== null) {
            $text .= sprintf(' (since %s)', $api['since']);
        }
        if ($api['frozen'] === true) {
            $text .= $api['archive'] === 'none' ? ', but frozen' : ', frozen';
        }

        return $text;
    }

    /** @param array<string, mixed> $resolved EffectiveSettings::domain() */
    private static function resultText(array $resolved): string
    {
        if ($resolved['state'] === 'active') {
            return 'Active';
        }
        if ($resolved['state'] === 'frozen') {
            return 'Frozen by: ' . implode(', ', array_map(static fn (string $s): string => self::FROZEN_BY[$s], $resolved['frozen_by']));
        }
        if ($resolved['off_by'] === []) {
            return 'Off';
        }

        return sprintf('Off (switched off by %s)', implode(', ', array_map(static fn (string $s): string => self::WHO[$s], $resolved['off_by'])));
    }

    /**
     * The lines that say where the sources disagree: what the deciding
     * row overrides, by the rows below it in the 4.6 table.
     *
     * @param array<string, mixed> $resolved
     * @param array<string, mixed> $record
     * @return list<string>
     */
    private static function conflicts(array $resolved, array $record, array $doc, array $facts, array $domain, EffectiveSettings $effective, bool $clientMay, string $clientWhy): array
    {
        $lines = [];
        $clientOff = $record['client']['off'] === true;
        if ($clientOff && !$clientMay) {
            $lines[] = sprintf('The client\'s switch-off is not in force: %s.', $clientWhy);
        }
        $api = $record['api']['archive'];
        $plan = $domain['main'] && $facts['plan_item'];
        $wouldOn = array_values(array_filter([$api === 'on' ? 'api' : null, $plan ? 'plan' : null]));
        $names = static fn (array $who): string => implode(' and ', array_map(static fn (string $s): string => self::WHO[$s], $who));

        switch ($resolved['row']) {
            case 1:
                // What the domain would be without the administrator's Off.
                $without = $record;
                $without['admin'] = ['archive' => 'auto'];
                $under = $effective->domain($doc, $without, self::domainFacts($facts, $domain, false));
                if ($under['on']) {
                    $lines[] = sprintf('Off by the administrator, although %s would switch it on.', $names($under['enabled_by']));
                }
                break;
            case 2:
                if ($clientOff && $clientMay) {
                    $lines[] = 'On by the administrator, although the client switched it off.';
                } elseif ($api === 'ended') {
                    $lines[] = 'On by the administrator, although the billing interface ended archiving.';
                }
                break;
            case 3:
                if ($wouldOn !== []) {
                    $lines[] = sprintf('Switched off by the client, although %s would switch it on.', $names($wouldOn));
                }
                break;
            case 4:
                if ($plan) {
                    $lines[] = 'The billing interface ended archiving, although the plan item would switch it on.';
                }
                break;
        }

        return $lines;
    }

    /** @param array<string, mixed> $record a record that does not apply */
    private static function otherAccountNote(array $record): string
    {
        $flags = ['administrator ' . $record['admin']['archive']];
        if ($record['client']['off'] === true) {
            $flags[] = 'client switched off';
        }
        if ($record['api']['archive'] !== 'none' || $record['api']['frozen'] === true) {
            $flags[] = 'billing interface ' . self::apiText(['since' => null] + $record['api']);
        }

        return sprintf(
            'Switches set under another account (account %s): %s. They are ignored; setting this switch makes the record apply to the current account again, with the client\'s and the billing interface\'s flags it holds.',
            (string) $record['account_id'],
            implode(', ', $flags)
        );
    }

    /**
     * The jobs offered for a domain: archiving and the removal dry run
     * while it is archived and not frozen; the index rebuild once it has an
     * archive; the repair only with an integrity alarm; nothing for a held
     * archive (the archives page). The acknowledgement is offered per
     * alarm, beside it.
     *
     * @param array<string, mixed> $row
     * @return array<string, string> kind => label
     */
    private static function actions(array $row): array
    {
        $archive = $row['archive'];
        if ($archive !== null && $archive['state'] === 'held') {
            return [];
        }
        $out = [];
        if ($row['state'] === 'active') {
            $out['archive'] = self::JOB_LABELS['archive'];
            if ($archive !== null) {
                $out['removal-dry-run'] = self::JOB_LABELS['removal-dry-run'];
            }
        }
        if ($archive !== null) {
            $out['rebuild-dry-run'] = self::JOB_LABELS['rebuild-dry-run'];
            foreach ($archive['alarms'] as $alarm) {
                if ($alarm['kind'] === 'integrity') {
                    $out['repair-dry-run'] = self::JOB_LABELS['repair-dry-run'];
                    break;
                }
            }
        }

        return $out;
    }

    // ----- archive facts -----

    /**
     * @param array<mixed>          $s        archive-status's answer (contract 4.3)
     * @param array<string, mixed> $settings EffectiveSettings::subscription()
     * @return array<string, mixed>
     */
    private static function archiveFacts(array $s, array $settings): array
    {
        $text = static fn (mixed $v): string => is_scalar($v) ? (string) $v : '';
        $int = static fn (mixed $v): ?int => is_int($v) ? $v : null;
        $archived = $int($s['archived_bytes'] ?? null);
        $behind = $int($s['behind_bytes'] ?? null) ?? 0;
        $progress = '';
        if (($s['first_pass_complete'] ?? true) === false && $archived !== null) {
            $progress = sprintf('first archive in progress: %s of %s, continues each hour', Status::bytes($archived), Status::bytes($archived + $behind));
        }
        $grace = null;
        if (is_array($s['grace'] ?? null)) {
            $g = $s['grace'];
            $grace = sprintf(
                'On %s, %s messages (%s) older than %d days will be removed from the mailboxes.',
                $text($g['due'] ?? ''),
                $text($g['messages'] ?? ''),
                Status::bytes($int($g['bytes'] ?? null) ?? 0),
                $settings['age_days']['value']
            );
        }
        $alarms = [];
        foreach (is_array($s['alarms'] ?? null) ? $s['alarms'] : [] as $alarm) {
            if (is_array($alarm) && is_string($alarm['id'] ?? null)) {
                $alarms[] = ['id' => $alarm['id'], 'kind' => $text($alarm['kind'] ?? ''), 'raised' => $text($alarm['raised'] ?? ''), 'detail' => $text($alarm['detail'] ?? '')];
            }
        }
        $mailboxes = [];
        foreach (is_array($s['mailboxes'] ?? null) ? $s['mailboxes'] : [] as $m) {
            if (!is_array($m)) {
                continue;
            }
            $mailboxes[] = [
                'mbx' => $text($m['mbx'] ?? ''),
                'logins' => implode(', ', array_map($text, is_array($m['logins'] ?? null) ? $m['logins'] : [])),
                'live' => ($m['live'] ?? false) === true ? 'yes' : 'no',
                'messages' => $text($m['messages'] ?? ''),
                'size' => Status::bytes($int($m['bytes'] ?? null)),
                'live_messages' => $text($m['live_messages'] ?? ''),
                'removed' => $text($m['removed'] ?? ''),
                'folders' => $text($m['folders'] ?? ''),
                'oldest' => $text($m['oldest'] ?? ''),
                'newest' => $text($m['newest'] ?? ''),
            ];
        }
        $confirmed = $s['confirmed_percent'] ?? null;

        return [
            'id' => $text($s['archive'] ?? ''),
            'state' => $text($s['state'] ?? ''),
            'held_since' => $text($s['held_since'] ?? ''),
            'held_reason' => $text($s['held_reason'] ?? ''),
            'purge_due' => $text($s['purge_due'] ?? ''),
            'messages' => $text($s['messages'] ?? ''),
            'archived' => Status::bytes($archived),
            'stored' => Status::bytes($int($s['stored_bytes'] ?? null)),
            'confirmed' => is_int($confirmed) || is_float($confirmed) ? sprintf('%.1f %%', $confirmed) : '',
            'progress' => $progress,
            'oldest' => $text($s['oldest_message'] ?? ''),
            'newest' => $text($s['newest_message'] ?? ''),
            'last_run' => $text($s['last_run'] ?? ''),
            'last_success' => $text($s['last_success'] ?? ''),
            'next_due' => $text($s['next_due'] ?? ''),
            'pending_batches' => $text($s['pending_batches'] ?? ''),
            'grace' => $grace,
            'alarms' => $alarms,
            'mailboxes' => $mailboxes,
        ];
    }

    /**
     * The messages removed from the mailboxes in the last 24 hours, from
     * the report's entry for this very archive of this subscription.
     *
     * @param array<string, mixed> $report Report::fromCli()
     */
    private static function removed24h(array $report, string $subscription, string $archive): string
    {
        if (!$report['available']) {
            return 'not known';
        }
        foreach ($report['archives'] as $entry) {
            if ($archive !== '' && $entry['archive'] === $archive && $entry['subscription'] === $subscription) {
                return $entry['removed_24h'] === null ? 'not known' : (string) $entry['removed_24h'];
            }
        }

        return 'not in the last report';
    }

    // ----- the settings table -----

    /**
     * @param array<string, mixed> $s EffectiveSettings::subscription()
     * @param list<string>         $locks
     * @return list<array<string, mixed>>
     */
    private static function settingsRows(array $s, array $doc, EffectiveSettings $effective, array $locks): array
    {
        $admin = $doc['admin'];
        $client = $doc['client'];
        $mode = static fn (?string $m): string => $m === 'copy-delete' ? 'Copy and delete' : 'Copy';
        $retention = static fn (?array $r): string => $r === null
            ? 'the server\'s retention'
            : sprintf('%d daily, %d weekly, %d monthly, %d latest', $r['daily'], $r['weekly'], $r['monthly'], $r['last']);
        $row = static fn (string $key, string $label, string $value, array $setting, ?string $lock, ?string $override, ?string $chose): array => [
            'key' => $key,
            'label' => $label,
            'value' => $value,
            'source' => self::SOURCE_LABELS[$setting['source']],
            'ignored' => $setting['ignored'] !== null && $chose !== null ? sprintf('Client chose %s: %s', $chose, $setting['ignored']) : null,
            'lock' => $lock,
            'locked' => $lock !== null && in_array($lock, $locks, true),
            'override' => $override,
        ];
        $domainOff = $effective->clientMay('domain_off', $locks);

        return [
            $row('mode', 'Mode', $mode($s['mode']['value']), $s['mode'], 'mode', $admin['mode'], $client['mode'] === null ? null : strtolower($mode($client['mode']))),
            $row('age_days', 'Remove mail older than', $s['age_days']['value'] . ' days', $s['age_days'], 'age', $admin['age_days'] === null ? null : (string) $admin['age_days'], $client['age_days'] === null ? null : $client['age_days'] . ' days'),
            $row('interval_hours', 'Archive mail', sprintf('every %d hours', $s['interval_hours']['value']), $s['interval_hours'], 'interval', $admin['interval_hours'] === null ? null : (string) $admin['interval_hours'], $client['interval_hours'] === null ? null : sprintf('every %d hours', $client['interval_hours'])),
            $row('keep_flagged', 'Flagged messages', $s['keep_flagged']['value'] ? 'kept' : 'removed with the rest', $s['keep_flagged'], null, $admin['keep_flagged'] === null ? null : ($admin['keep_flagged'] ? '1' : '0'), null),
            $row('retention', 'Backup copies', $retention($s['retention']['value']), $s['retention'], 'copies', null, $client['backup_last'] === null ? null : (string) $client['backup_last']),
            [
                'key' => 'domain_off', 'label' => 'Client switches a domain off', 'value' => $domainOff ? 'allowed' : 'not allowed',
                'source' => in_array('domain_off', $locks, true) ? self::SOURCE_LABELS[EffectiveSettings::SOURCE_ADMIN] : self::SOURCE_LABELS[EffectiveSettings::SOURCE_GLOBAL],
                'ignored' => null, 'lock' => 'domain_off', 'locked' => in_array('domain_off', $locks, true), 'override' => null,
            ],
        ];
    }

    // ----- a job's result -----

    /**
     * What a finished job's status page says about the core's answer:
     * plain lines for an archive run, a table for the removal dry run, the
     * comparison of the index rebuild's dry run and the repair's dry run
     * (both shown again on the page that confirms the real run), and the
     * answer itself (pretty JSON) for every kind, for the details.
     *
     * @param ?array<mixed> $result the core's answer (ArchiveJob::view()['result'])
     * @return array{lines: list<string>, table: ?array{head: list<string>, rows: list<list<string>>}, json: string}
     */
    public static function jobSummary(string $kind, ?array $result): array
    {
        $out = ['lines' => [], 'table' => null, 'json' => ''];
        if ($result === null) {
            return $out;
        }
        $out['json'] = (string) json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
        // The clean-up's and the archives page's kinds.
        $other = Cleanup::summary($kind, $result) ?? ArchivesView::jobSummary($kind, $result);
        if ($other !== null) {
            return $other + $out;
        }
        $text = static fn (mixed $v): string => is_scalar($v) ? (string) $v : '';
        $int = static fn (mixed $v): int => is_int($v) ? $v : 0;
        if ($kind === 'removal-dry-run') {
            $total = is_array($result['total'] ?? null) ? $result['total'] : [];
            $cutoff = is_int($result['cutoff'] ?? null) ? gmdate('Y-m-d', $result['cutoff']) : '?';
            $out['lines'][] = sprintf('Mail received before %s would be removed from the mailboxes now: %d messages (%s). Nothing was removed.', $cutoff, $int($total['remove_messages'] ?? null), Status::bytes($int($total['remove_bytes'] ?? null)));
            $rows = [];
            foreach (is_array($result['mailboxes'] ?? null) ? $result['mailboxes'] : [] as $m) {
                if (is_array($m)) {
                    $rows[] = [$text($m['login'] ?? ''), $text($m['remove_messages'] ?? ''), Status::bytes($int($m['remove_bytes'] ?? null)), $text($m['kept_flagged'] ?? ''), $text($m['not_confirmed'] ?? ''), $text($m['exempt_folders'] ?? '')];
                }
            }
            $out['table'] = ['head' => ['Mailbox', 'Would be removed', 'Size', 'Flagged, kept', 'Not yet confirmed, kept', 'Exempt folders'], 'rows' => $rows];

            return $out;
        }
        if ($kind === 'rebuild-dry-run') {
            return self::rebuildSummary($result) + $out;
        }
        if ($kind === 'repair-dry-run') {
            return self::repairSummary($result) + $out;
        }
        if ($kind === 'archive' && array_is_list($result)) {
            foreach ($result as $r) {
                if (!is_array($r)) {
                    continue;
                }
                $a = is_array($r['archive'] ?? null) ? $r['archive'] : [];
                $line = sprintf('%s: %d messages archived', $text($a['domain'] ?? $r['subscription'] ?? ''), $int($a['added'] ?? null));
                if ($text($r['note'] ?? '') !== '') {
                    $line .= '; ' . $text($r['note']);
                }
                $out['lines'][] = $line . '.';
                $removal = is_array($a['removal'] ?? null) ? $a['removal'] : null;
                if ($removal !== null) {
                    $state = $text($removal['state'] ?? '');
                    $out['lines'][] = match ($state) {
                        'skipped' => 'Removal: skipped (' . $text($removal['reason'] ?? '') . ').',
                        'grace' => 'Removal: waits for its grace period until ' . $text($removal['due'] ?? '') . '.',
                        'done' => sprintf('Removal: %d messages (%s) removed from the mailboxes.', $int($removal['removed'] ?? null), Status::bytes($int($removal['removed_bytes'] ?? null))),
                        'stopped' => sprintf('Removal: stopped after %d messages (%s).', $int($removal['removed'] ?? null), $text($removal['reason'] ?? '')),
                        default => 'Removal: ' . $state . '.',
                    };
                }
                if (($r['ok'] ?? null) === false) {
                    $out['lines'][] = 'Failed: ' . $text($r['error'] ?? '');
                }
            }
        }

        return $out;
    }

    /**
     * `archive-rebuild --dry-run` (contract 4.3): the counts of the
     * current index beside the rebuilt one, per mailbox and in total.
     *
     * @param array<mixed> $result
     * @return array{lines: list<string>, table: array{head: list<string>, rows: list<list<string>>}}
     */
    private static function rebuildSummary(array $result): array
    {
        $text = static fn (mixed $v): string => is_scalar($v) ? (string) $v : '';
        $keys = ['live_messages', 'contents', 'removed'];
        $counts = static function (mixed $side) use ($keys): array {
            $out = [];
            foreach ($keys as $key) {
                $out[$key] = is_array($side) && is_int($side[$key] ?? null) ? $side[$key] : 0;
            }

            return $out;
        };
        $lines = [sprintf(
            'The index of %s was rebuilt beside the current one from a checkpoint and %d later snapshots, and compared with it. Nothing was changed.',
            $text($result['domain'] ?? ''),
            is_int($result['later_snapshots'] ?? null) ? $result['later_snapshots'] : 0
        )];
        $rows = [];
        $differ = 0;
        foreach (is_array($result['mailboxes'] ?? null) ? $result['mailboxes'] : [] as $m) {
            if (!is_array($m)) {
                continue;
            }
            $now = $counts($m['current'] ?? null);
            $rebuilt = $counts($m['rebuilt'] ?? null);
            $same = $now === $rebuilt;
            $differ += $same ? 0 : 1;
            $rows[] = [$text($m['login'] ?? ''), $now['live_messages'] . ' / ' . $rebuilt['live_messages'], $now['contents'] . ' / ' . $rebuilt['contents'], $now['removed'] . ' / ' . $rebuilt['removed'], $same ? 'yes' : 'no'];
        }
        $total = is_array($result['total'] ?? null) ? $result['total'] : [];
        $now = $counts($total['current'] ?? null);
        $rebuilt = $counts($total['rebuilt'] ?? null);
        $lines[] = $differ === 0 && $now === $rebuilt
            ? sprintf('The rebuilt index agrees with the current one: %d messages still in the mailboxes, %d contents, %d removed.', $now['live_messages'], $now['contents'], $now['removed'])
            : sprintf(
                'The rebuilt index differs from the current one for %d %s: now %d messages still in the mailboxes, %d contents, %d removed; rebuilt %d, %d, %d.',
                $differ,
                $differ === 1 ? 'mailbox' : 'mailboxes',
                $now['live_messages'],
                $now['contents'],
                $now['removed'],
                $rebuilt['live_messages'],
                $rebuilt['contents'],
                $rebuilt['removed']
            );

        return ['lines' => $lines, 'table' => ['head' => ['Mailbox', 'Still in the mailbox (now / rebuilt)', 'Contents (now / rebuilt)', 'Removed (now / rebuilt)', 'Agrees'], 'rows' => $rows]];
    }

    /**
     * `archive-repair --dry-run` (contract 4.3): the affected contents
     * still in the mailboxes (archived again) and, named, those that are
     * not (lost unless the repair salvages them).
     *
     * @param array<mixed> $result
     * @return array{lines: list<string>, table: array{head: list<string>, rows: list<list<string>>}}
     */
    private static function repairSummary(array $result): array
    {
        $text = static fn (mixed $v): string => is_scalar($v) ? (string) $v : '';
        $int = static fn (mixed $v): int => is_int($v) ? $v : 0;
        $causes = ['removed' => 'removed by archiving', 'deleted' => 'deleted from the mailbox'];
        $rows = [];
        $named = [];
        foreach (is_array($result['mailboxes'] ?? null) ? $result['mailboxes'] : [] as $m) {
            if (!is_array($m)) {
                continue;
            }
            $lost = is_array($m['lost'] ?? null) ? array_values(array_filter($m['lost'], 'is_array')) : [];
            $rows[] = [$text($m['login'] ?? ''), (string) $int($m['live'] ?? null), (string) count($lost)];
            foreach ($lost as $l) {
                $named[] = sprintf(
                    '%s, %s, received %s, %s (content %s)',
                    $text($m['login'] ?? ''),
                    $text($l['folder'] ?? ''),
                    $text($l['received'] ?? ''),
                    $causes[$text($l['cause'] ?? '')] ?? 'no longer in the mailbox',
                    $text($l['sha'] ?? '')
                );
            }
        }
        $total = is_array($result['total'] ?? null) ? $result['total'] : [];
        $live = $int($total['live'] ?? null);
        $lostCount = $int($total['lost'] ?? null);
        $lines = [sprintf('The damaged packs of the archive of %s hold %d archived contents. Nothing was changed.', $text($result['domain'] ?? ''), $int($result['contents'] ?? null))];
        $lines[] = sprintf('%d %s still in the mailboxes and %s archived again by the next run after the repair.', $live, $live === 1 ? 'is' : 'are', $live === 1 ? 'is' : 'are');
        if ($lostCount > 0 || $named !== []) {
            $lines[] = $lostCount === 1
                ? '1 is no longer in any mailbox: its archived copy is the only one, and it is lost unless the repair can salvage it:'
                : sprintf('%d are no longer in any mailbox: their archived copies are the only ones, and they are lost unless the repair can salvage them:', $lostCount);
            array_push($lines, ...$named);
        } else {
            $lines[] = 'None is missing from the mailboxes, so no message is lost.';
        }

        return ['lines' => $lines, 'table' => ['head' => ['Mailbox', 'Still in the mailbox', 'Lost'], 'rows' => $rows]];
    }

    /**
     * The message for a switches form that pm_Form_Simple refused: nothing
     * was saved, and which domain's field was wrong.
     *
     * @param list<array<string, mixed>>               $rows     build()['domains']
     * @param array<string, array<string, string>|mixed> $messages pm_Form_Simple::getMessages()
     */
    public static function invalidSwitches(array $rows, array $messages): string
    {
        $names = [];
        foreach ($rows as $row) {
            $names['switch_' . $row['index']] = $row['name'];
        }
        $parts = [];
        foreach ($messages as $field => $errors) {
            $texts = array_values(array_filter(is_array($errors) ? array_map(static fn ($e): string => is_scalar($e) ? (string) $e : '', $errors) : [], 'strlen'));
            $parts[] = sprintf('%s: %s', $names[(string) $field] ?? (string) $field, $texts === [] ? 'not valid' : implode('; ', $texts));
        }

        return sprintf(
            'Switches: the form was not valid, so nothing was saved%s. Open the page again and choose %s.',
            $parts === [] ? '' : ' (' . implode(', ', $parts) . ')',
            implode(', ', array_slice(self::SWITCHES, 0, -1)) . ' or ' . self::SWITCHES['off']
        );
    }

    // ----- what the POSTs send -----

    /**
     * The administrator's section from the settings form, as
     * SubscriptionSettings::adminPayload() reads it, or the field errors.
     * A blank override is "not set at this level"; a blank backup copies
     * row (all four blank) is the server's retention.
     *
     * @param array<string, mixed> $doc  the file the page was built from
     * @param array<string, mixed> $post the form's values
     * @param bool                 $escrow whether an escrow recipient is set (copy and delete needs one)
     * @return array{payload: ?array{rev: int, admin: array<string, mixed>}, errors: array<string, string>}
     */
    public static function adminPayload(array $doc, array $post, bool $escrow): array
    {
        $errors = [];
        $value = static fn (string $key): string => is_scalar($post[$key] ?? null) ? trim((string) $post[$key]) : '';
        $rev = $value('rev');
        if (preg_match('/^(0|[1-9][0-9]{0,17})$/D', $rev) !== 1) {
            return ['payload' => null, 'errors' => ['rev' => 'the page is out of date; open it again']];
        }

        $mode = $value('override_mode');
        if ($mode !== '' && !in_array($mode, SubscriptionSettings::MODES, true)) {
            $errors['override_mode'] = 'choose copy or copy and delete';
        } elseif ($mode === 'copy-delete' && !$escrow) {
            $errors['override_mode'] = 'copy and delete needs at least one escrow recipient in the global email archiving settings';
        }
        $age = $value('override_age_days');
        if ($age !== '' && (preg_match('/^[1-9][0-9]{0,5}$/D', $age) !== 1 || (int) $age < SubscriptionSettings::AGE_MIN || (int) $age > SubscriptionSettings::AGE_MAX)) {
            $errors['override_age_days'] = sprintf('a whole number of days from %d to %d', SubscriptionSettings::AGE_MIN, SubscriptionSettings::AGE_MAX);
        }
        $interval = $value('override_interval_hours');
        if ($interval !== '' && !in_array($interval, array_map('strval', SubscriptionSettings::INTERVALS), true)) {
            $errors['override_interval_hours'] = 'choose 6, 12 or 24 hours';
        }
        $flagged = $value('override_keep_flagged');
        if ($flagged !== '' && $flagged !== '0' && $flagged !== '1') {
            $errors['override_keep_flagged'] = 'choose kept or removed';
        }

        $retention = null;
        $counts = [];
        foreach (['daily', 'weekly', 'monthly', 'last'] as $key) {
            $counts[$key] = $value('retention_' . $key);
        }
        if (implode('', $counts) !== '') {
            $retention = [];
            foreach ($counts as $key => $count) {
                if ($count !== '' && (preg_match('/^(0|[1-9][0-9]{0,4})$/D', $count) !== 1 || (int) $count > SubscriptionSettings::BACKUP_LAST_MAX)) {
                    $errors['retention_' . $key] = sprintf('a whole number from 0 to %d', SubscriptionSettings::BACKUP_LAST_MAX);
                    continue;
                }
                $retention[$key] = (int) $count;
            }
            if (count($retention) === 4 && array_sum($retention) === 0) {
                $errors['retention_daily'] = 'keep at least one backup copy';
            }
        }

        $posted = $post['locks'] ?? [];
        $locks = [];
        if (!is_array($posted) || array_diff(array_map('strval', $posted), SubscriptionSettings::LOCKS) !== []) {
            $errors['locks'] = 'choose among the listed locks';
        } else {
            $locks = array_values(array_filter(SubscriptionSettings::LOCKS, static fn (string $l): bool => in_array($l, array_map('strval', $posted), true)));
        }

        if ($errors !== []) {
            return ['payload' => null, 'errors' => $errors];
        }

        return ['payload' => [
            'rev' => (int) $rev,
            'admin' => [
                'mode' => $mode === '' ? null : $mode,
                'age_days' => $age === '' ? null : (int) $age,
                'keep_flagged' => $flagged === '' ? null : $flagged === '1',
                'interval_hours' => $interval === '' ? null : (int) $interval,
                'backup_retention' => $retention,
                'locks' => $locks,
                'frozen' => $value('frozen') === '1',
            ],
        ], 'errors' => []];
    }

    /**
     * The domain records to write from the switches form: one payload per
     * domain whose posted switch differs from the switch in force. The
     * form names its rows by position with the GUID and rev beside each,
     * so a form built when the subscription had other domains is refused
     * as a whole, never applied to the wrong domain.
     *
     * @param list<array<string, mixed>> $rows build()['domains'], read again for this POST
     * @param array<string, mixed>       $post
     * @return list<array{guid: string, name: string, payload: string}>
     * @throws InvalidArgumentException when the form does not fit the domains as they are now
     */
    public static function switchChanges(array $rows, array $post): array
    {
        $stale = new InvalidArgumentException('the domains of this subscription changed since the page was opened; open the page again');
        $byIndex = [];
        foreach ($rows as $row) {
            $byIndex[$row['index']] = $row;
        }
        foreach (array_keys($post) as $key) {
            if (preg_match('/^(switch|guid|rev)_([0-9]+)$/D', (string) $key, $m) === 1 && !isset($byIndex[(int) $m[2]])) {
                throw $stale;
            }
        }
        $changes = [];
        foreach ($rows as $row) {
            $n = $row['index'];
            if (!array_key_exists('switch_' . $n, $post) || $row['switch'] === null) {
                continue;
            }
            $switch = $post['switch_' . $n];
            $guid = $post['guid_' . $n] ?? null;
            $rev = $post['rev_' . $n] ?? null;
            if ($guid !== $row['guid'] || !is_string($rev) || preg_match('/^(0|[1-9][0-9]{0,17})$/D', $rev) !== 1 || !is_string($switch) || !array_key_exists($switch, self::SWITCHES)) {
                throw $stale;
            }
            if ($switch === $row['switch']) {
                continue;
            }
            $changes[] = [
                'guid' => $row['guid'],
                'name' => $row['name'],
                'payload' => (string) json_encode(['rev' => (int) $rev, 'admin' => ['archive' => $switch]], JSON_UNESCAPED_SLASHES),
            ];
        }

        return $changes;
    }

    /**
     * The administrator's section that cancels a pending removal grace:
     * the mode back to copy as the administrator's override, and `mode`
     * locked when the client's copy and delete is what is in force (an
     * override alone would not outrank it).
     *
     * @param array<string, mixed> $doc
     * @return array{rev: int, admin: array<string, mixed>}
     */
    public static function graceCancelPayload(array $doc, EffectiveSettings $effective): array
    {
        $admin = $doc['admin'];
        $admin['mode'] = 'copy';
        if ($effective->subscription($doc)['mode']['source'] === EffectiveSettings::SOURCE_CLIENT && !in_array('mode', $admin['locks'], true)) {
            $admin['locks'][] = 'mode';
            $admin['locks'] = array_values(array_filter(SubscriptionSettings::LOCKS, static fn (string $l): bool => in_array($l, $admin['locks'], true)));
        }

        return ['rev' => $doc['rev'], 'admin' => $admin];
    }

    /**
     * The flags of a job the page starts for one domain row (after the
     * job id, kind, subscription and actor), checked against what the page
     * offers for that row now: an action not offered, an alarm the archive
     * does not have, or a real rebuild or repair without its own finished
     * dry run is refused.
     *
     * @param array<string, mixed>  $row    a row of build()['domains'], read again for this request
     * @param array<string, mixed>  $params `alarm` and `reason` for an acknowledgement
     * @param ?array<string, mixed> $dryRun the record of the dry run a rebuild or repair follows (archive-job.php --result)
     * @return list<string>
     * @throws InvalidArgumentException naming what was refused
     */
    public static function jobFlags(array $row, string $kind, array $params, ?array $dryRun): array
    {
        if (!array_key_exists($kind, self::JOB_LABELS)) {
            throw new InvalidArgumentException('this page does not start that job');
        }
        $archive = $row['archive']['id'] ?? '';
        if ($kind === 'ack') {
            $alarm = is_string($params['alarm'] ?? null) ? $params['alarm'] : '';
            $known = array_column($row['archive']['alarms'] ?? [], 'id');
            if ($archive === '' || !in_array($alarm, $known, true)) {
                throw new InvalidArgumentException(sprintf('the archive of %s has no such alarm', $row['name']));
            }

            return ['--archive', $archive, '--alarm', $alarm, '--reason', ArchiveJob::reasonArg(is_string($params['reason'] ?? null) ? $params['reason'] : '')];
        }
        if (isset(self::AFTER_DRY_RUN[$kind])) {
            $wanted = self::AFTER_DRY_RUN[$kind];
            if (!array_key_exists($wanted, $row['actions'])) {
                throw new InvalidArgumentException(sprintf('%s is not offered for %s now', strtolower(self::JOB_LABELS[$kind]), $row['name']));
            }
            $sameTarget = $kind === 'rebuild'
                ? ($dryRun['domain'] ?? null) === $row['name']
                : ($dryRun['archive'] ?? null) === $archive;
            if ($dryRun === null || ($dryRun['kind'] ?? null) !== $wanted || ($dryRun['state'] ?? null) !== 'done'
                || ($dryRun['subscription'] ?? null) !== $row['subscription'] || !$sameTarget) {
                throw new InvalidArgumentException(sprintf('a %s runs only after its own finished dry run of %s; start the dry run first', strtolower(self::JOB_LABELS[$kind]), $row['name']));
            }
        } elseif (!array_key_exists($kind, $row['actions'])) {
            throw new InvalidArgumentException(sprintf('%s is not offered for %s now', strtolower(self::JOB_LABELS[$kind]), $row['name']));
        }

        return in_array($kind, ['repair-dry-run', 'repair'], true) ? ['--archive', $archive] : ['--domain', $row['name']];
    }
}
