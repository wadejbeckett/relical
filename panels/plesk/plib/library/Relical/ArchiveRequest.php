<?php

declare(strict_types=1);

namespace Noiz\Relical;

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;

/**
 * Builds what the customer email archive screens send to the root scripts
 * from their forms (design 8.3). Pure.
 *
 * Nothing from a form is passed on as it came. A restore names its
 * archive by a domain the core lists as archived for the viewer's own
 * subscription and `active` (a frozen archive offers no restore), its
 * source mailbox by the archive's mailbox number, a folder by its GUID and
 * a point in time by its run id, each one the core listed for that
 * mailbox (`archive-points`); received dates become unix seconds; the
 * target is one of the subscription's live mailboxes (`mailboxes`). The
 * subscription is the screens' own, never the form's. Every list ends in
 * Command::archiveRestoreRun(), so the allow-list checks it once more, and
 * restore-run.php checks it again as root (rootCheck()).
 *
 * The client's settings are sent as the whole client section of the
 * subscription file (SubscriptionSettings::clientPayload()), with only what
 * the client may choose taken from the form; subscription-settings.php
 * checks the same rules again as root against the global limits.
 */
final class ArchiveRequest
{
    /** The longest age a client can choose on the page: ten years. */
    public const AGE_MAX_DAYS = 3650;

    public const WHAT_ALL = 'all';
    public const WHAT_FOLDER = 'folder';
    public const WHAT_RUN = 'run';

    /** restore-run.php's refusal of an archive restore while the subscription is frozen (plan 5.9 item 8). */
    public const FROZEN = 'the email archive of this subscription is not available at the moment, so no mail can be restored from it';

    private const DATE = '/^([0-9]{4})-([0-9]{2})-([0-9]{2})$/D';

    // ----- restore -----

    /**
     * @param array<string, mixed> $input  domain, mbx, what (all, folder, run), folder (a GUID), run (a run id),
     *                                     since and before (YYYY-MM-DD, optional), into (an address), ignore_quota
     * @param list<array{name: string, state: string}> $domains the subscription's archived domains (ArchiveRead `domains`)
     * @param array<mixed> $status archive-status of the chosen domain (contract 4.3)
     * @param array<mixed> $points archive-points of the chosen mailbox
     * @param array<string, array{domain: string, mailbox: string}> $mailboxes the subscription's live mailboxes (RestoreRequest::mailboxes())
     * @param string $id the restore's own id (RestoreRequest::newId())
     * @return list<string> restore-run.php's arguments after the id (and `--admin`)
     * @throws InvalidArgumentException with a sentence for the form
     */
    public static function restore(string $subscription, array $input, array $domains, array $status, array $points, array $mailboxes, bool $admin, string $id, ?DateTimeZone $zone = null): array
    {
        $domain = self::restorableDomain($domains, self::field($input, 'domain'));
        if (($status['domain']['name'] ?? null) !== $domain || ($status['subscription']['name'] ?? null) !== $subscription) {
            throw new InvalidArgumentException('Choose one of the archived domains in the list.');
        }
        if (($status['state'] ?? null) !== 'active') {
            throw new InvalidArgumentException(sprintf('The email archive of %s is not available at the moment.', $domain));
        }
        $mbx = self::field($input, 'mbx');
        if (!array_key_exists($mbx, self::mailboxOptions($status))) {
            throw new InvalidArgumentException('Choose one of the archived mailboxes in the list.');
        }
        if (($points['archive'] ?? null) !== ($status['archive'] ?? null) || ($points['mbx'] ?? null) !== (int) $mbx) {
            throw new InvalidArgumentException('Choose one of the archived mailboxes in the list.');
        }
        $into = self::field($input, 'into');
        if (!isset($mailboxes[$into])) {
            throw new InvalidArgumentException('Choose one of the mailboxes of this subscription to restore into.');
        }

        $args = [
            'archive-restore', '--subscription', Command::domain($subscription), '--domain', $domain,
            '--from', Command::mailboxNumber($mbx), '--into', Command::login($into),
        ];
        $what = self::field($input, 'what');
        if ($what === self::WHAT_FOLDER) {
            $guid = self::field($input, 'folder');
            if (!array_key_exists($guid, self::folderOptions($points))) {
                throw new InvalidArgumentException('Choose one of the archived folders in the list.');
            }
            array_push($args, '--folder-guid', Command::folderGuid($guid));
        } elseif ($what === self::WHAT_RUN) {
            $run = self::field($input, 'run');
            if (!array_key_exists($run, self::runOptions($points, $zone))) {
                throw new InvalidArgumentException('Choose one of the dates in the list.');
            }
            array_push($args, '--as-at', Command::runId($run));
        } elseif ($what !== self::WHAT_ALL) {
            throw new InvalidArgumentException('Choose what to restore.');
        }
        $since = self::date(self::field($input, 'since'), $zone, 'received from');
        $before = self::date(self::field($input, 'before'), $zone, 'received before');
        if ($since !== null && $before !== null && $since >= $before) {
            throw new InvalidArgumentException('The first date must be before the second.');
        }
        if ($since !== null) {
            array_push($args, '--since', (string) $since);
        }
        if ($before !== null) {
            array_push($args, '--before', (string) $before);
        }
        array_push($args, '--request', Command::restoreId($id));
        if ($admin && self::field($input, 'ignore_quota') === '1') {
            $args[] = '--ignore-quota';
        }
        Command::archiveRestoreRun($args, $admin);

        return $args;
    }

    /**
     * The domain of $name when it is one of the subscription's archived
     * domains and its archive is active.
     *
     * @param list<array{name: string, state: string}> $domains
     * @throws InvalidArgumentException naming why not
     */
    public static function restorableDomain(array $domains, string $name): string
    {
        foreach ($domains as $domain) {
            if (($domain['name'] ?? null) === $name && $name !== '') {
                if (($domain['state'] ?? null) !== 'active') {
                    throw new InvalidArgumentException(sprintf('The email archive of %s is not available at the moment.', $name));
                }

                return Command::domain($name);
            }
        }

        throw new InvalidArgumentException('Choose one of the archived domains in the list.');
    }

    /**
     * archive-status of the domain a restore form is asked for, once the
     * domain is one of the subscription's active archived domains, the
     * core's own state is `active` (it counts over the usage document's,
     * which can lag behind a freeze) and the mailbox number is one of the
     * archive's. Nothing else is read before this answers.
     *
     * @param list<array{name: string, state: string}> $domains the subscription's archived domains (ArchiveRead `domains`)
     * @param callable(string): array<mixed> $status reads archive-status of one domain
     * @return array<mixed> archive-status (contract 4.3)
     * @throws InvalidArgumentException with a sentence for the page
     */
    public static function restoreStatus(array $domains, string $domain, string $mbx, callable $status): array
    {
        $name = self::restorableDomain($domains, $domain);
        $found = $status($name);
        if (($found['state'] ?? null) !== 'active') {
            throw new InvalidArgumentException(sprintf('The email archive of %s is not available at the moment.', $name));
        }
        if (!array_key_exists($mbx, self::mailboxOptions($found))) {
            throw new InvalidArgumentException('Choose one of the archived mailboxes in the list.');
        }

        return $found;
    }

    /**
     * The archive's mailboxes, by mailbox number: their addresses, and
     * "no longer in the panel" for a mailbox that was deleted.
     *
     * @param array<mixed> $status archive-status (contract 4.3)
     * @return array<string, string> mailbox number => label, by address
     */
    public static function mailboxOptions(array $status): array
    {
        $out = [];
        foreach (is_array($status['mailboxes'] ?? null) ? $status['mailboxes'] : [] as $box) {
            if (!is_array($box) || !is_int($box['mbx'] ?? null) || $box['mbx'] < 1) {
                continue;
            }
            $logins = array_values(array_filter(is_array($box['logins'] ?? null) ? $box['logins'] : [], static fn ($l): bool => is_string($l) && $l !== ''));
            if ($logins === []) {
                continue;
            }
            $out[(string) $box['mbx']] = implode(', ', $logins) . (($box['live'] ?? false) === true ? '' : ' (no longer in the panel)');
        }
        asort($out, SORT_STRING);

        return $out;
    }

    /**
     * The archived folders of one mailbox, by GUID: their names (all the
     * names a folder had), without the `INBOX.` prefix mail programs do
     * not show.
     *
     * @param array<mixed> $points archive-points (contract 4.3)
     * @return array<string, string> folder GUID => label
     */
    public static function folderOptions(array $points): array
    {
        $out = [];
        foreach (is_array($points['folders'] ?? null) ? $points['folders'] : [] as $folder) {
            if (!is_array($folder) || !is_string($folder['guid'] ?? null) || preg_match('/^[0-9a-f]{32}$/D', $folder['guid']) !== 1) {
                continue;
            }
            $names = [];
            foreach (is_array($folder['names'] ?? null) ? $folder['names'] : [] as $name) {
                if (is_string($name) && $name !== '' && preg_match('//u', $name) === 1) {
                    $names[] = self::folderLabel($name);
                }
            }
            if ($names === []) {
                continue;
            }
            $label = implode(' / ', array_values(array_unique($names)));
            if (is_int($folder['messages'] ?? null)) {
                $label .= sprintf(' (%d message%s)', $folder['messages'], $folder['messages'] === 1 ? '' : 's');
            }
            $out[$folder['guid']] = $label;
        }
        asort($out, SORT_STRING);

        return $out;
    }

    /**
     * The runs a mailbox can be restored as it was after, newest first.
     *
     * @param array<mixed> $points archive-points (contract 4.3)
     * @return array<string, string> run id => date and time in $zone
     */
    public static function runOptions(array $points, ?DateTimeZone $zone = null): array
    {
        $zone ??= new DateTimeZone(date_default_timezone_get());
        $runs = [];
        foreach (is_array($points['runs'] ?? null) ? $points['runs'] : [] as $run) {
            if (!is_array($run) || !is_string($run['run'] ?? null) || preg_match('/^r[0-9]{8}T[0-9]{6}Z-[0-9a-f]{6}$/D', $run['run']) !== 1 || !is_string($run['time'] ?? null)) {
                continue;
            }
            try {
                $time = new DateTimeImmutable($run['time']);
            } catch (\Exception $e) {
                continue;
            }
            $runs[] = [$time->getTimestamp(), $run['run'], $time->setTimezone($zone)->format('Y-m-d H:i')];
        }
        usort($runs, static fn (array $a, array $b): int => [$b[0], $b[1]] <=> [$a[0], $a[1]]);
        $out = [];
        foreach ($runs as [, $id, $label]) {
            $out[$id] = $label;
        }

        return $out;
    }

    /**
     * The target offered first: the source mailbox's own address when it
     * is still a live mailbox, else the first live mailbox.
     *
     * @param array<mixed>                                          $status
     * @param array<string, array{domain: string, mailbox: string}> $mailboxes
     */
    public static function defaultInto(array $status, string $mbx, array $mailboxes): string
    {
        foreach (is_array($status['mailboxes'] ?? null) ? $status['mailboxes'] : [] as $box) {
            if (is_array($box) && ($box['mbx'] ?? null) === (int) $mbx) {
                foreach (is_array($box['logins'] ?? null) ? $box['logins'] : [] as $login) {
                    if (is_string($login) && isset($mailboxes[$login])) {
                        return $login;
                    }
                }
            }
        }

        return (string) (array_key_first($mailboxes) ?? '');
    }

    /** A folder name as a customer knows it: without Plesk's `INBOX.` namespace prefix. */
    public static function folderLabel(string $name): string
    {
        return str_starts_with($name, ConfigWriter::MAIL_FOLDER_PREFIX) ? substr($name, strlen(ConfigWriter::MAIL_FOLDER_PREFIX)) : $name;
    }

    /**
     * A received date from the form as unix seconds: the start of that day
     * in $zone; null for an empty field.
     *
     * @throws InvalidArgumentException for anything but a real date YYYY-MM-DD from 1980 on
     */
    public static function date(string $value, ?DateTimeZone $zone, string $label): ?int
    {
        $value = trim($value);
        if ($value === '') {
            return null;
        }
        if (preg_match(self::DATE, $value, $m) !== 1 || !checkdate((int) $m[2], (int) $m[3], (int) $m[1]) || (int) $m[1] < 1980 || (int) $m[1] > 2200) {
            throw new InvalidArgumentException(sprintf('Write the date %s as YYYY-MM-DD, for example 2026-01-31.', $label));
        }
        $day = DateTimeImmutable::createFromFormat('!Y-m-d', $value, $zone ?? new DateTimeZone(date_default_timezone_get()));
        if ($day === false) {
            throw new InvalidArgumentException(sprintf('Write the date %s as YYYY-MM-DD, for example 2026-01-31.', $label));
        }

        return $day->getTimestamp();
    }

    /**
     * What restore-run.php checks as root before an archive restore starts:
     * the archive's domain and the target's domain are domains of the
     * subscription named, as Plesk lists them now.
     *
     * @param array{subscription: string, domain: string, into: string} $run Command::archiveRestoreRun()
     * @param callable(string): ?string $subscriptionOf the subscription a domain name belongs to now, null when Plesk does not know it
     * @throws InvalidArgumentException naming what does not belong to the subscription
     */
    public static function rootCheck(array $run, callable $subscriptionOf): void
    {
        $targetDomain = substr($run['into'], (int) strrpos($run['into'], '@') + 1);
        foreach (['the archive\'s domain' => $run['domain'], 'the target mailbox\'s domain' => $targetDomain] as $what => $name) {
            $owner = $subscriptionOf($name);
            if ($owner !== $run['subscription']) {
                throw new InvalidArgumentException(sprintf('%s %s is not a domain of subscription %s', $what, $name, $run['subscription']));
            }
        }
    }

    /**
     * What restore-run.php checks as root after rootCheck(), for customers
     * and administrators and for `--check` too: that the subscription is
     * not frozen as the extension resolves it now (SettingsStore::frozen():
     * the administrator's freeze, the control interface's, the panel's
     * suspension). The core's recorded state follows only at the next
     * archive run (contract 7b.2); the restore is refused before that.
     *
     * @param array{subscription: string} $run Command::archiveRestoreRun()
     * @param callable(string): ?string $subscriptionIdOf the id of the subscription with that name now, null when Plesk does not know it
     * @param callable(string): bool    $frozen           whether the subscription with that id is frozen; throws RuntimeException when that cannot be told
     * @throws InvalidArgumentException FROZEN, or naming a subscription Plesk does not know
     */
    public static function frozenCheck(array $run, callable $subscriptionIdOf, callable $frozen): void
    {
        $id = $subscriptionIdOf($run['subscription']);
        if ($id === null) {
            throw new InvalidArgumentException(sprintf('%s is not a subscription in Plesk now', $run['subscription']));
        }
        if ($frozen($id)) {
            throw new InvalidArgumentException(self::FROZEN);
        }
    }

    // ----- the client's settings -----

    /**
     * The client's section of the subscription file from the settings form.
     * Only what the client may choose (EffectiveSettings::clientMay()) is
     * taken from $post; everything else keeps the stored value. A choice
     * equal to what is in force while the client has chosen nothing stays
     * "not chosen", so the provider's later changes still reach it.
     *
     * @param array<string, mixed> $doc   the subscription file (SubscriptionSettings::decode() or blank())
     * @param array<string, mixed> $post  interval_hours, mode (copy, copy-delete), age_days, single_copy_ack ("1"), backup_last
     * @param array{client_may: list<string>, client_intervals: list<int>, client_min_age_days: int, backup_last_max: int} $limits
     * @param bool $copies whether the subscription has website backups (the backup copies field is shown)
     * @return array{payload: ?array{rev: int, client: array<string, mixed>}, errors: array<string, string>}
     */
    public static function clientSettings(array $doc, array $post, EffectiveSettings $effective, array $limits, bool $copies): array
    {
        $locks = $doc['admin']['locks'];
        $stored = $doc['client'];
        $inForce = $effective->subscription($doc);
        $client = [
            'mode' => $stored['mode'],
            'age_days' => $stored['age_days'],
            'interval_hours' => $stored['interval_hours'],
            'backup_last' => $stored['backup_last'],
            'single_copy_ack' => $stored['single_copy_ack'] !== null,
        ];
        $errors = [];
        $keep = static fn (mixed $chosen, mixed $storedValue, mixed $inForceValue): mixed => $storedValue === null && $chosen === $inForceValue ? null : $chosen;

        if ($effective->clientMay('interval', $locks) && $limits['client_intervals'] !== []) {
            $value = self::field($post, 'interval_hours');
            if (ctype_digit($value) && in_array((int) $value, $limits['client_intervals'], true)) {
                $client['interval_hours'] = $keep((int) $value, $stored['interval_hours'], $inForce['interval_hours']['value']);
            } else {
                $errors['interval_hours'] = 'Choose one of the intervals in the list.';
            }
        }
        $mode = $inForce['mode']['value'];
        if ($effective->clientMay('mode', $locks)) {
            $mode = self::field($post, 'mode');
            if ($mode === 'copy-delete') {
                $ticked = self::field($post, 'single_copy_ack') === '1';
                if (!$ticked) {
                    $errors['single_copy_ack'] = 'Tick this to have mail removed from the mailboxes.';
                }
                $client['mode'] = 'copy-delete';
                $client['single_copy_ack'] = $ticked;
            } elseif ($mode === 'copy') {
                $client['mode'] = $keep('copy', $stored['mode'], $inForce['mode']['value']);
                $client['single_copy_ack'] = false;
            } else {
                $errors['mode'] = 'Choose whether mail stays in the mailboxes.';
            }
        }
        // The age counts only with copy and delete; it is read only then.
        if ($mode === 'copy-delete' && $effective->clientMay('age', $locks)) {
            $age = trim(self::field($post, 'age_days'));
            $min = max($limits['client_min_age_days'], SubscriptionSettings::AGE_MIN);
            if (!ctype_digit($age) || (int) $age < $min || (int) $age > self::AGE_MAX_DAYS) {
                $errors['age_days'] = sprintf('Mail can be removed when it is %d to %d days old.', $min, self::AGE_MAX_DAYS);
            } else {
                $client['age_days'] = $keep((int) $age, $stored['age_days'], $inForce['age_days']['value']);
            }
        }
        if ($copies && $effective->clientMay('copies', $locks)) {
            $last = trim(self::field($post, 'backup_last'));
            if ($last === '') {
                $client['backup_last'] = null;
            } elseif (ctype_digit($last) && (int) $last >= 1 && (int) $last <= $limits['backup_last_max']) {
                $client['backup_last'] = (int) $last;
            } else {
                $errors['backup_last'] = sprintf('Keep 1 to %d backup copies, or leave it empty for your provider\'s choice.', $limits['backup_last_max']);
            }
        }

        if ($errors !== []) {
            return ['payload' => null, 'errors' => $errors];
        }
        $payload = ['rev' => (int) $doc['rev'], 'client' => $client];
        // As the root script will read it.
        SubscriptionSettings::clientPayload((string) json_encode($payload, JSON_UNESCAPED_SLASHES));

        return ['payload' => $payload, 'errors' => []];
    }

    /**
     * The domains whose switch the client changed: the payload of
     * `set-client-domain` for each.
     *
     * @param list<array{guid: string, name: string, rev: int, off: bool, editable: bool}> $rows CustomerArchiveView::settings()['domains']
     * @param array<string, mixed> $post off_<n> ("1" when ticked) for the editable rows
     * @return list<array{guid: string, name: string, off: bool, payload: string}>
     */
    public static function domainChanges(array $rows, array $post): array
    {
        $out = [];
        foreach ($rows as $n => $row) {
            if (!$row['editable']) {
                continue;
            }
            $off = self::field($post, 'off_' . $n) === '1';
            if ($off === $row['off']) {
                continue;
            }
            $payload = (string) json_encode(['rev' => $row['rev'], 'client' => ['off' => $off]], JSON_UNESCAPED_SLASHES);
            DomainSettings::clientPayload($payload);
            $out[] = ['guid' => DomainSettings::guid($row['guid']), 'name' => $row['name'], 'off' => $off, 'payload' => $payload];
        }

        return $out;
    }

    /** @param array<string, mixed> $input */
    private static function field(array $input, string $name): string
    {
        $value = $input[$name] ?? '';
        if (is_int($value)) {
            return (string) $value;
        }

        return is_string($value) ? $value : '';
    }
}
