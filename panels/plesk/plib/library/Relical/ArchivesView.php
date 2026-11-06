<?php

declare(strict_types=1);

namespace Noiz\Relical;

use DateTimeImmutable;
use InvalidArgumentException;

/**
 * What the administrator's archives page shows (design 8.2,
 * `index/archives`) and what its forms may send. Pure: the controller
 * reads `archive-list --held`, the usage document, one archive's status,
 * a subscription's mailboxes and (for an archive held because its owner
 * changed) its own domain in Plesk, and hands the answers here.
 *
 * The list: every held archive, and every archive whose binding another
 * one also carries (a duplicate binding), with its last domain,
 * subscription and account, why and since when it is held, when it may be
 * purged, its size and messages, whether its repository holds mail (the
 * core's `has_content`, never the index's count) and the archives sharing
 * its binding.
 *
 * The actions, each a long job (ArchiveJob), and the rules this page
 * applies before the core checks them all again as root:
 *
 * - Adopt into a domain (design 6.3): a held archive (off, or held because
 *   its owner changed) into a live archived domain whose archive is
 *   missing or empty by the usage document; an archive held because its
 *   owner changed into its own domain (the same GUID) under the new
 *   account, and nothing else; a duplicate binding "keep this one" into
 *   its own domain. A domain whose archive holds mail, whose binding is
 *   duplicated, whose archive is held because its owner changed, or whose
 *   binding a held archive of the list carries (its archiving switched on
 *   again, so it resumes on that archive) is never offered.
 * - Restore into a mailbox: the whole of one archived mailbox of a held
 *   archive into a live mailbox of a chosen subscription (recovery path 3;
 *   the core opens no archive of a duplicated binding, and an archive
 *   restore on a frozen domain is refused, design 5.9).
 * - Purge (design 6.4): offered only for a held archive that is due (its
 *   hold period over), not held because its owner changed, not retired
 *   with mail and on the provider's destination; it runs only after its
 *   own finished dry run of the last hour (DRY_RUN_MAX_AGE) with no failed
 *   guard, with the old domain name typed, and with a second tick when the
 *   dry run found a live domain of that name or a live archived domain of
 *   that owner account: the tick names the match the administrator was
 *   shown, so an older dry run is run again.
 *
 * For Adopt and Restore the targets default to the archive's previous
 * account; others (an owner-changed archive's own domain among them) are
 * listed only behind the "different account" switch,
 * and choosing one needs the previous account's login typed, which goes
 * to the core as `--other-account-ok --confirm-account <login>`.
 */
final class ArchivesView
{
    public const JOB_LABELS = [
        'adopt' => 'Adopt into a domain',
        'restore-into' => 'Restore into a mailbox',
        'purge-dry-run' => 'Purge (dry run first)',
        'purge' => 'Purge',
    ];

    /** A purge runs only after its own finished dry run. */
    public const AFTER_DRY_RUN = ['purge' => 'purge-dry-run'];

    /** How long after its dry run finished a purge may still start (seconds). */
    public const DRY_RUN_MAX_AGE = 3600;

    /** The reasons for which a held archive's mail may be restored into a mailbox (design 6.1, 6.3 recovery path 3). */
    private const RESTORABLE = ['off', 'owner-changed', 'retired'];

    /** The purge guard that a second tick may pass (design 6.4 guard 6, `--live-name-ok`). */
    public const LIVE_NAME_GUARD = 'no-live-name-or-account-match';

    /** The guards `archive-purge --dry-run` prints (contract 4.3). */
    public const GUARD_LABELS = [
        'held-past-hold' => 'Held past its hold period',
        'not-in-inventory' => 'Not archived for any live domain',
        'provider-destination' => 'On the provider\'s destination',
        'repo-id' => 'The repository is this archive\'s',
        'no-snapshot-after-hold' => 'Nothing written to it since the hold began',
        self::LIVE_NAME_GUARD => 'No live domain with that name or owner account',
    ];

    private const REASONS = ['off' => 'archiving ended', 'owner-changed' => 'its domain changed owner', 'retired' => 'retired'];

    private const ARCHIVE_ID = '/^a[0-9a-f]{16}$/D';
    private const ID = '/^[1-9][0-9]{0,9}$/D';
    private const GUID = '/^[0-9a-f][0-9a-f-]{7,63}$/D';

    /**
     * @param mixed $held the decoded answer of `archive-list --held` (contract 4.3)
     * @return array{rows: list<array<string, mixed>>, bound: list<string>, unreadable: int, error: string}
     *         bound: the live domain names whose binding an archive of the list carries (no adoption targets)
     */
    public static function build(mixed $held, int $now): array
    {
        $out = ['rows' => [], 'bound' => [], 'unreadable' => 0, 'error' => ''];
        if (!is_array($held) || !array_is_list($held)) {
            $out['error'] = is_array($held) && is_string($held['error'] ?? null) ? $held['error'] : 'the held list is not a list';

            return $out;
        }
        foreach ($held as $entry) {
            $row = is_array($entry) ? self::row($entry, $now) : null;
            if ($row === null) {
                $out['unreadable']++;
                continue;
            }
            $out['rows'][] = $row;
            if ($row['duplicate_of'] !== [] || $row['reason'] === 'owner-changed') {
                $out['bound'][] = $row['domain']['name'];
            }
        }
        $out['bound'] = array_values(array_unique($out['bound']));

        return $out;
    }

    /**
     * One entry of the list, or null when it does not fit the contract.
     *
     * @param array<mixed> $e
     * @return ?array<string, mixed>
     */
    private static function row(array $e, int $now): ?array
    {
        $domain = is_array($e['domain'] ?? null) ? $e['domain'] : [];
        $subscription = is_array($e['subscription'] ?? null) ? $e['subscription'] : [];
        $account = is_array($e['account'] ?? null) ? $e['account'] : [];
        if (!is_string($e['archive'] ?? null) || preg_match(self::ARCHIVE_ID, $e['archive']) !== 1
            || !self::isDomain($domain['name'] ?? null) || !is_string($domain['guid'] ?? null) || preg_match(self::GUID, $domain['guid']) !== 1
            || !self::isDomain($subscription['name'] ?? null)
            || !self::isLogin($account['login'] ?? null) || !is_string($account['id'] ?? null) || preg_match(self::ID, $account['id']) !== 1
            || !is_string($e['state'] ?? null)) {
            return null;
        }
        $duplicates = [];
        foreach (is_array($e['duplicate_of'] ?? null) ? $e['duplicate_of'] : [] as $other) {
            if (is_string($other) && preg_match(self::ARCHIVE_ID, $other) === 1) {
                $duplicates[] = $other;
            }
        }
        $text = static fn (mixed $v): string => is_string($v) ? $v : '';
        $messages = is_int($e['messages'] ?? null) ? $e['messages'] : 0;
        $row = [
            'archive' => $e['archive'],
            'domain' => ['id' => $text($domain['id'] ?? null), 'name' => $domain['name'], 'guid' => $domain['guid']],
            'subscription' => ['id' => $text($subscription['id'] ?? null), 'name' => $subscription['name']],
            'account' => ['id' => $account['id'], 'login' => $account['login'], 'type' => $text($account['type'] ?? null)],
            'state' => $e['state'],
            'reason' => $e['state'] === 'held' ? $text($e['held_reason'] ?? null) : '',
            'held_since' => $text($e['held_since'] ?? null),
            'purge_due' => $text($e['purge_due'] ?? null),
            'destination_owner' => $text($e['destination_owner'] ?? null),
            'size' => Status::bytes(is_int($e['stored_bytes'] ?? null) ? $e['stored_bytes'] : 0),
            'messages' => $messages,
            'removed_ever' => is_int($e['removed_ever'] ?? null) ? $e['removed_ever'] : 0,
            'has_content' => ($e['has_content'] ?? false) === true,
            'duplicate_of' => $duplicates,
        ];
        $row['status'] = self::statusLine($row);
        $row['purge'] = self::purgeOffer($row, $now);
        $actions = [];
        if (($row['state'] === 'held' && in_array($row['reason'], ['off', 'owner-changed'], true)) || ($row['state'] !== 'held' && $duplicates !== [])) {
            $actions['adopt'] = self::JOB_LABELS['adopt'];
        }
        if ($row['state'] === 'held' && in_array($row['reason'], self::RESTORABLE, true) && ($row['has_content'] || $messages > 0)) {
            $actions['restore-into'] = self::JOB_LABELS['restore-into'];
        }
        if ($row['purge']['offered']) {
            $actions['purge-dry-run'] = self::JOB_LABELS['purge-dry-run'];
        }
        $row['actions'] = $actions;

        return $row;
    }

    /** @param array<string, mixed> $row */
    private static function statusLine(array $row): string
    {
        if ($row['state'] === 'held') {
            if ($row['reason'] === 'retired') {
                $line = $row['has_content'] ? sprintf('Retired, holds %d messages', $row['messages']) : 'Retired, holds no mail';
            } else {
                $line = sprintf('Held since %s (%s)', $row['held_since'], self::REASONS[$row['reason']] ?? $row['reason']);
            }
        } else {
            $line = ucfirst($row['state']);
        }
        if ($row['duplicate_of'] !== []) {
            $line .= sprintf('; shares the binding of %s with %s', $row['domain']['name'], implode(', ', $row['duplicate_of']));
        }

        return $line;
    }

    /**
     * Whether the purge is offered now, and why not (design 6.4 guards 1
     * and 3, as the list shows them; the core checks every guard again).
     *
     * @param array<string, mixed> $row
     * @return array{offered: bool, why: string}
     */
    private static function purgeOffer(array $row, int $now): array
    {
        $no = static fn (string $why): array => ['offered' => false, 'why' => $why];
        if ($row['state'] !== 'held' || $row['duplicate_of'] !== []) {
            return $no('Only a held archive can be purged.');
        }
        if ($row['reason'] === 'owner-changed') {
            return $no('An archive held because its domain changed owner is never purged: adopt it into its domain under the new account.');
        }
        if ($row['reason'] === 'retired' && $row['has_content']) {
            return $no('A retired archive that holds mail is never purged: restore its mail into a mailbox.');
        }
        if ($row['destination_owner'] !== 'provider') {
            return $no('An archive on a client\'s own destination is never purged by Relical.');
        }
        $due = self::time($row['purge_due']);
        if ($due === null) {
            return $no('When it can be purged is not known.');
        }
        if ($due > $now) {
            return $no(sprintf('It can be purged from %s, when its hold period ends.', $row['purge_due']));
        }

        return ['offered' => true, 'why' => ''];
    }

    // ----- adopt -----

    /**
     * The domains an archive may be adopted into (see the class comment).
     *
     * @param array{rows: list<array<string, mixed>>, bound: list<string>} $page build()
     * @param array<string, mixed>  $row   a row of $page
     * @param ?array<mixed>         $usage the usage document (contract 4.5); null: nothing but "keep this one" and the own domain
     * @param ?array<string, mixed> $own   the live domain named like the archive's last domain: name, guid, subscription, account {id, login} (Plesk)
     * @param bool                  $otherAccounts the "different account" switch
     * @param ?callable(string): ?string $guidOf the GUID Plesk has now for a live domain name, null when it cannot be read;
     *        a live domain without an archive is no target when a held archive of the list carries its GUID, or, when its
     *        GUID cannot be read, when a held archive that holds mail last had its name
     * @return list<array{domain: string, subscription: string, account: array{id: string, login: string}, same_account: bool, kind: string, label: string}>
     */
    public static function adoptTargets(array $page, array $row, ?array $usage, ?array $own, bool $otherAccounts, ?callable $guidOf = null): array
    {
        if (!isset($row['actions']['adopt'])) {
            return [];
        }
        $previous = $row['account'];
        if ($row['state'] !== 'held') {
            return [[
                'domain' => $row['domain']['name'], 'subscription' => $row['subscription']['name'],
                'account' => ['id' => $previous['id'], 'login' => $previous['login']], 'same_account' => true, 'kind' => 'keep',
                'label' => sprintf('Keep this one (%s, account %s)', $row['domain']['name'], $previous['login']),
            ]];
        }
        $out = [];
        if ($row['reason'] === 'owner-changed' && $own !== null && self::isDomain($own['name'] ?? null) && $own['name'] === $row['domain']['name']
            && is_string($own['guid'] ?? null) && strtolower($own['guid']) === strtolower($row['domain']['guid'])
            && self::isDomain($own['subscription'] ?? null) && is_array($own['account'] ?? null) && self::isLogin($own['account']['login'] ?? null)
            && is_string($own['account']['id'] ?? null) && ($otherAccounts || $own['account']['id'] === $previous['id'])) {
            $out[] = [
                'domain' => $own['name'], 'subscription' => $own['subscription'],
                'account' => ['id' => $own['account']['id'], 'login' => $own['account']['login']],
                'same_account' => $own['account']['id'] === $previous['id'], 'kind' => 'own',
                'label' => sprintf('%s, its own domain (previous account %s, new account %s)', $own['name'], $previous['login'], $own['account']['login']),
            ];
        }
        if ($row['reason'] !== 'off' || $usage === null) {
            return $out;
        }
        $archives = [];
        foreach (is_array($usage['domains'] ?? null) ? $usage['domains'] : [] as $entry) {
            if (is_array($entry) && is_string($entry['domain']['name'] ?? null)) {
                $archives[$entry['domain']['name']][] = $entry;
            }
        }
        $heldGuids = [];
        $heldNames = [];
        foreach ($page['rows'] as $held) {
            if ($held['state'] === 'held') {
                $heldGuids[strtolower($held['domain']['guid'])] = true;
                if ($held['has_content']) {
                    $heldNames[$held['domain']['name']] = true;
                }
            }
        }
        $carried = static function (string $name) use ($guidOf, $heldGuids, $heldNames): bool {
            $guid = $guidOf === null ? null : $guidOf($name);
            if (!is_string($guid) || preg_match(self::GUID, strtolower($guid)) !== 1) {
                return isset($heldNames[$name]);
            }

            return isset($heldGuids[strtolower($guid)]);
        };
        $found = [];
        foreach (self::subscriptions($usage) as $s) {
            $same = $s['account']['id'] === $previous['id'];
            if (!$same && !$otherAccounts) {
                continue;
            }
            foreach ($s['archived_domains'] as $name) {
                if (in_array($name, $page['bound'], true) || isset($found[$name])) {
                    continue;
                }
                $kind = self::emptiness($archives[$name] ?? [], $s['id']);
                if ($kind === null || ($kind === 'missing' && $carried($name))) {
                    continue;
                }
                $found[$name] = [
                    'domain' => $name, 'subscription' => $s['name'], 'account' => $s['account'], 'same_account' => $same, 'kind' => $kind,
                    'label' => sprintf('%s (subscription %s, account %s%s; %s)', $name, $s['name'], $s['account']['login'],
                        $same ? ', the previous account' : sprintf(', not the previous account %s', $previous['login']),
                        $kind === 'missing' ? 'no archive yet' : 'its archive is empty'),
                ];
            }
        }
        uasort($found, static fn (array $a, array $b): int => [$a['same_account'] ? 0 : 1, $a['domain']] <=> [$b['same_account'] ? 0 : 1, $b['domain']]);

        return array_merge($out, array_values($found));
    }

    /**
     * Whether a live archived domain's archive is missing or empty by the
     * usage document: 'missing' when no entry of the document names it,
     * 'empty' when its one archive is active or frozen with no message and
     * no byte archived or stored; null otherwise (mail, a duplicated
     * binding, or entries that do not fit).
     *
     * @param list<array<mixed>> $entries the document's `domains[]` entries of that name
     */
    private static function emptiness(array $entries, string $subscriptionId): ?string
    {
        if ($entries === []) {
            return 'missing';
        }
        if (count($entries) !== 1 || ($entries[0]['subscription']['id'] ?? null) !== $subscriptionId) {
            return null;
        }
        $a = is_array($entries[0]['archive'] ?? null) ? $entries[0]['archive'] : [];
        if (!in_array($a['state'] ?? null, ['active', 'frozen'], true) || !is_string($a['id'] ?? null) || preg_match(self::ARCHIVE_ID, $a['id']) !== 1) {
            return null;
        }
        foreach (['messages', 'archived_bytes', 'stored_bytes'] as $key) {
            if (($a[$key] ?? null) !== 0) {
                return null;
            }
        }

        return 'empty';
    }

    /**
     * What an adoption sends (after the job id, kind, subscription and
     * actor), and the subscription it runs under: the target's.
     *
     * @param array<string, mixed> $row
     * @param list<array<string, mixed>> $targets adoptTargets() for this request (with the switch as the form had it)
     * @param array<string, mixed> $input domain, confirm (the domain typed), other_account ("1"), confirm_account
     * @return array{subscription: string, flags: list<string>}
     * @throws InvalidArgumentException with a sentence for the form
     */
    public static function adoptFlags(array $row, array $targets, array $input): array
    {
        $domain = self::field($input, 'domain');
        $target = null;
        foreach ($targets as $candidate) {
            if ($candidate['domain'] === $domain && $domain !== '') {
                $target = $candidate;
            }
        }
        if ($target === null) {
            throw new InvalidArgumentException('Choose one of the domains in the list.');
        }
        $cross = self::crossAccount($row, $target['same_account'], $input, $target['domain']);
        if (self::field($input, 'confirm') !== $target['domain']) {
            throw new InvalidArgumentException(sprintf('Type the domain name %s exactly to confirm.', $target['domain']));
        }

        return ['subscription' => Command::domain($target['subscription']), 'flags' => array_merge(['--archive', $row['archive'], '--domain', Command::domain($target['domain']), '--confirm', $target['domain']], $cross)];
    }

    // ----- restore into a mailbox -----

    /**
     * The subscriptions an archive's mail may be restored into, from the
     * usage document: the previous account's first; others only behind
     * the switch.
     *
     * @param array<string, mixed> $row
     * @param ?array<mixed>        $usage
     * @return list<array{subscription: string, id: string, account: array{id: string, login: string}, same_account: bool, label: string}>
     */
    public static function restoreTargets(array $row, ?array $usage, bool $otherAccounts): array
    {
        if ($usage === null || !isset($row['actions']['restore-into'])) {
            return [];
        }
        $out = [];
        foreach (self::subscriptions($usage) as $s) {
            $same = $s['account']['id'] === $row['account']['id'];
            if (!$same && !$otherAccounts) {
                continue;
            }
            $out[$s['name']] = [
                'subscription' => $s['name'], 'id' => $s['id'], 'account' => $s['account'], 'same_account' => $same,
                'label' => sprintf('%s (account %s%s)', $s['name'], $s['account']['login'], $same ? ', the previous account' : sprintf(', not the previous account %s', $row['account']['login'])),
            ];
        }
        uasort($out, static fn (array $a, array $b): int => [$a['same_account'] ? 0 : 1, $a['subscription']] <=> [$b['same_account'] ? 0 : 1, $b['subscription']]);

        return array_values($out);
    }

    /**
     * What a restore into a mailbox sends, and the subscription it runs
     * under: the target's.
     *
     * @param array<string, mixed> $row
     * @param array<mixed>         $status `archive-status --archive` of the row's archive (contract 4.3)
     * @param list<array<string, mixed>> $targets restoreTargets() for this request
     * @param array<string, array{domain: string, mailbox: string}> $mailboxes the live mailboxes of the chosen subscription (RestoreRequest::mailboxes())
     * @param array<string, mixed> $input subscription, mbx, into, ignore_quota ("1"), other_account ("1"), confirm_account
     * @return array{subscription: string, flags: list<string>}
     * @throws InvalidArgumentException with a sentence for the form
     */
    public static function restoreFlags(array $row, array $status, array $targets, array $mailboxes, array $input): array
    {
        if (($status['archive'] ?? null) !== $row['archive']) {
            throw new InvalidArgumentException('The mailboxes of this archive could not be read.');
        }
        $mbx = self::field($input, 'mbx');
        if (!array_key_exists($mbx, ArchiveRequest::mailboxOptions($status))) {
            throw new InvalidArgumentException('Choose one of the archived mailboxes in the list.');
        }
        $name = self::field($input, 'subscription');
        $target = null;
        foreach ($targets as $candidate) {
            if ($candidate['subscription'] === $name && $name !== '') {
                $target = $candidate;
            }
        }
        if ($target === null) {
            throw new InvalidArgumentException('Choose one of the subscriptions in the list.');
        }
        $into = self::field($input, 'into');
        if (!isset($mailboxes[$into]) || !str_ends_with($into, '@' . $mailboxes[$into]['domain'])) {
            throw new InvalidArgumentException(sprintf('Choose one of the mailboxes of %s to restore into.', $target['subscription']));
        }
        $cross = self::crossAccount($row, $target['same_account'], $input, $target['subscription']);
        $flags = ['--archive', $row['archive'], '--from', Command::mailboxNumber($mbx), '--into', Command::login($into)];
        if (self::field($input, 'ignore_quota') === '1') {
            $flags[] = '--ignore-quota';
        }

        return ['subscription' => Command::domain($target['subscription']), 'flags' => array_merge($flags, $cross)];
    }

    /**
     * The cross-account flags: none for a target of the previous account;
     * for another, the switch on and the previous account's login typed
     * exactly, else a refusal.
     *
     * @param array<string, mixed> $row
     * @param array<string, mixed> $input
     * @return list<string>
     */
    private static function crossAccount(array $row, bool $sameAccount, array $input, string $what): array
    {
        if ($sameAccount) {
            return [];
        }
        if (self::field($input, 'other_account') !== '1') {
            throw new InvalidArgumentException(sprintf('%s belongs to another account than the archive\'s: switch to "different account" and type the previous account\'s login.', $what));
        }
        if (self::field($input, 'confirm_account') !== $row['account']['login']) {
            throw new InvalidArgumentException('Type the login of the archive\'s previous account exactly, as the list shows it, to restore or adopt it under another account.');
        }

        return ['--other-account-ok', '--confirm-account', Command::confirmAccount($row['account']['login'])];
    }

    // ----- purge -----

    /**
     * The guards of a purge dry run (contract 4.3), as the confirmation
     * shows them. `live_match`: guard 6 failed, so the purge needs the
     * second tick; `blocked`: another guard failed, or none was printed,
     * so the purge is not offered.
     *
     * @param array<mixed> $result `archive-purge --dry-run`
     * @return array{rows: list<array{0: string, 1: string, 2: string}>, live_match: bool, blocked: bool}
     */
    public static function purgeGuards(array $result): array
    {
        $rows = [];
        $live = false;
        $blocked = false;
        $seen = 0;
        foreach (is_array($result['guards'] ?? null) ? $result['guards'] : [] as $guard) {
            if (!is_array($guard) || !is_string($guard['guard'] ?? null)) {
                $blocked = true;
                continue;
            }
            $seen++;
            $ok = ($guard['ok'] ?? null) === true;
            $rows[] = [self::GUARD_LABELS[$guard['guard']] ?? $guard['guard'], $ok ? 'yes' : 'no', is_string($guard['detail'] ?? null) ? $guard['detail'] : ''];
            if (!$ok) {
                if ($guard['guard'] === self::LIVE_NAME_GUARD) {
                    $live = true;
                } else {
                    $blocked = true;
                }
            }
        }

        return ['rows' => $rows, 'live_match' => $live, 'blocked' => $blocked || $seen === 0];
    }

    /**
     * Whether a dry run's record finished at most DRY_RUN_MAX_AGE seconds
     * before $now (and not after it).
     *
     * @param array<string, mixed> $dryRun
     */
    public static function dryRunRecent(array $dryRun, int $now): bool
    {
        $finished = is_string($dryRun['finished'] ?? null) ? DateTimeImmutable::createFromFormat(DATE_ATOM, $dryRun['finished']) : false;
        if ($finished === false) {
            return false;
        }
        $age = $now - $finished->getTimestamp();

        return $age >= 0 && $age <= self::DRY_RUN_MAX_AGE;
    }

    /**
     * What a purge sends, after its own finished dry run of the last hour.
     *
     * @param array<string, mixed>  $row
     * @param ?array<string, mixed> $dryRun the record of the dry run (archive-job.php --result)
     * @param array<string, mixed>  $input  confirm (the old domain name typed), live_name_ok ("1")
     * @return list<string>
     * @throws InvalidArgumentException with a sentence for the form
     */
    public static function purgeFlags(array $row, ?array $dryRun, array $input, int $now): array
    {
        if (!$row['purge']['offered']) {
            throw new InvalidArgumentException($row['purge']['why']);
        }
        $result = is_array($dryRun['result'] ?? null) ? $dryRun['result'] : null;
        if ($dryRun === null || ($dryRun['kind'] ?? null) !== 'purge-dry-run' || ($dryRun['state'] ?? null) !== 'done'
            || ($dryRun['archive'] ?? null) !== $row['archive'] || ($dryRun['subscription'] ?? null) !== $row['subscription']['name']
            || $result === null || ($result['archive'] ?? null) !== $row['archive']) {
            throw new InvalidArgumentException(sprintf('A purge runs only after its own finished dry run of %s; start the dry run first.', $row['archive']));
        }
        if (!self::dryRunRecent($dryRun, $now)) {
            throw new InvalidArgumentException('The dry run of this purge finished more than an hour ago, or when is not known: start the dry run again.');
        }
        $guards = self::purgeGuards($result);
        if ($guards['blocked']) {
            throw new InvalidArgumentException('The dry run found a guard that stops the purge, so it is not offered.');
        }
        $flags = ['--archive', $row['archive']];
        $name = $row['domain']['name'];
        if (self::field($input, 'confirm') !== $name || ($result['last_name'] ?? $name) !== $name) {
            throw new InvalidArgumentException(sprintf('Type the old domain name %s exactly to confirm.', $name));
        }
        $flags[] = '--confirm';
        $flags[] = $name;
        if ($guards['live_match']) {
            if (self::field($input, 'live_name_ok') !== '1') {
                throw new InvalidArgumentException('A live domain or account matches this archive (see the dry run): give the second tick to purge it all the same.');
            }
            $flags[] = '--live-name-ok';
        }

        return $flags;
    }

    // ----- a job's result -----

    /**
     * What a finished job of this page's kinds says (as
     * AdminSubscriptionView::jobSummary, which hands these kinds here);
     * null for another kind.
     *
     * @param ?array<mixed> $result
     * @return ?array{lines: list<string>, table: ?array{head: list<string>, rows: list<list<string>>}}
     */
    public static function jobSummary(string $kind, ?array $result): ?array
    {
        if (!isset(self::JOB_LABELS[$kind])) {
            return null;
        }
        $result ??= [];
        $text = static fn (mixed $v): string => is_scalar($v) ? (string) $v : '';
        if ($kind === 'purge-dry-run') {
            $guards = self::purgeGuards($result);
            $lines = [sprintf('The purge of the archive %s of %s was checked; nothing was deleted.', $text($result['archive'] ?? ''), $text($result['last_name'] ?? ''))];
            $lines[] = $guards['blocked']
                ? 'It would not be purged: a guard below failed.'
                : ($guards['live_match'] ? 'It would not be purged without the second tick: a live domain or account matches it.' : 'Every guard passed: it can be purged.');

            return ['lines' => $lines, 'table' => ['head' => ['Guard', 'Passed', 'Detail'], 'rows' => $guards['rows']]];
        }
        if ($kind === 'restore-into') {
            $lines = [sprintf(
                '%s messages (%s) were restored into %s@%s, in the folder %s.',
                $text($result['messages'] ?? 0),
                Status::bytes(is_int($result['bytes'] ?? null) ? $result['bytes'] : 0),
                $text($result['mailbox'] ?? ''),
                $text($result['domain_target'] ?? ''),
                $text($result['restored_to'] ?? '')
            )];
            $missing = is_array($result['not_restored'] ?? null) ? count($result['not_restored']) : 0;
            if ($missing > 0) {
                $lines[] = sprintf('%d messages were not restored; the answer below names each one.', $missing);
            }

            return ['lines' => $lines, 'table' => null];
        }
        if ($kind === 'adopt') {
            return ['lines' => ['The archive is adopted: the domain\'s next archive run continues on it.'], 'table' => null];
        }

        return ['lines' => ['The archive is purged: its repository was deleted from the destination.'], 'table' => null];
    }

    // ----- helpers -----

    /**
     * The usage document's subscriptions that fit the contract.
     *
     * @param array<mixed> $usage
     * @return list<array{id: string, name: string, account: array{id: string, login: string}, archived_domains: list<string>}>
     */
    private static function subscriptions(array $usage): array
    {
        $out = [];
        foreach (is_array($usage['subscriptions'] ?? null) ? $usage['subscriptions'] : [] as $s) {
            if (!is_array($s) || !is_string($s['id'] ?? null) || preg_match(self::ID, $s['id']) !== 1 || !self::isDomain($s['name'] ?? null)
                || !is_array($s['account'] ?? null) || !is_string($s['account']['id'] ?? null) || preg_match(self::ID, $s['account']['id']) !== 1
                || !self::isLogin($s['account']['login'] ?? null)) {
                continue;
            }
            $names = array_values(array_filter(is_array($s['archived_domains'] ?? null) ? $s['archived_domains'] : [], [self::class, 'isDomain']));
            $out[] = ['id' => $s['id'], 'name' => $s['name'], 'account' => ['id' => $s['account']['id'], 'login' => $s['account']['login']], 'archived_domains' => $names];
        }

        return $out;
    }

    private static function isDomain(mixed $name): bool
    {
        return is_string($name) && CoreRules::validDomain($name);
    }

    private static function isLogin(mixed $login): bool
    {
        try {
            return is_string($login) && Command::confirmAccount($login) === $login;
        } catch (InvalidArgumentException $e) {
            return false;
        }
    }

    private static function time(string $value): ?int
    {
        $time = DateTimeImmutable::createFromFormat('Y-m-d\TH:i:s\Z', $value, new \DateTimeZone('UTC'));

        return $time === false || $time->format('Y-m-d\TH:i:s\Z') !== $value ? null : $time->getTimestamp();
    }

    /** @param array<string, mixed> $input */
    private static function field(array $input, string $name): string
    {
        $value = $input[$name] ?? '';

        return is_string($value) ? $value : (is_int($value) ? (string) $value : '');
    }
}
