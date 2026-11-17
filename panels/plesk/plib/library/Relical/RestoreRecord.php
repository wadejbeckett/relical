<?php

declare(strict_types=1);

namespace Noiz\Relical;

use DateTimeImmutable;
use DateTimeZone;

/**
 * The record of one customer restore (of mail, files or a database from
 * a backup, or of mail from the email archive: unit `archive`), as
 * restore-run.php writes it and the status page reads it. Pure.
 *
 *     {id, subscription, unit, request: {...}, state: running|done|failed,
 *      started, finished, result: {...core JSON...}|null, error}
 *
 * The core's error goes into the record whole, for the administrator. A
 * customer sees it only when it is one of the plain messages below and
 * names nothing but their own subscription; any other error (it can name
 * the Storage Box, the repository, the host or another subscription) is
 * replaced by a sentence that sends them to their provider.
 */
final class RestoreRecord
{
    public const BUSY = 'Another restore of this subscription is still running. Start this one when it has finished.';
    public const STOPPED = 'The restore stopped before it finished.';
    public const SERVER_BUSY = 'The server is busy with other restores. Try again later.';
    public const CANNOT_START = 'The restore could not be started just now. Try again later; if it keeps happening, contact your hosting provider.';
    public const REFUSED_START = 'The restore could not be started: the server refused the request. Nothing was restored. If it keeps happening, contact your hosting provider.';
    public const READ_BUSY = 'The backups of this subscription are being read for another page. Try again in a moment.';
    /** Files and database restores a customer may start per subscription in DAILY_WINDOW seconds. */
    public const MAX_RESTORES_PER_DAY = 3;
    public const DAILY_WINDOW = 86400;
    public const TOO_MANY_RESTORES = 'This subscription has had 3 website or database restores in the last 24 hours. Try again later, or ask your hosting provider.';
    public const READ_SERVER_BUSY = 'The server is busy reading backups for other customers. Try again in a moment.';

    /** The unit of a subscription's Plesk configuration saved as a file (SCREENS-4 7), an administrator's restore only. */
    public const CONFIG_UNIT = 'panel-config';

    /** The unit of a restore of archived mail (restore-run.php's `archive-restore`). */
    public const ARCHIVE_UNIT = 'archive';
    /** Restores from the email archive a customer may start per subscription in DAILY_WINDOW seconds, apart from files and databases (design 8.3). */
    public const MAX_ARCHIVE_RESTORES_PER_DAY = 3;
    public const TOO_MANY_ARCHIVE_RESTORES = 'This subscription has had 3 restores from the email archive in the last 24 hours. Try again later, or ask your hosting provider.';

    /** What a customer reads for the core's refusals of an archive restore (its own words are never shown). */
    public const ARCHIVE_NOT_AVAILABLE = 'The email archive is not available at the moment. Nothing was restored.';
    public const ARCHIVE_QUOTA = 'The messages would not fit into the mailbox\'s quota. Nothing was restored. Choose fewer messages (one folder, or received dates), or restore into another mailbox.';
    public const ARCHIVE_MAILBOX_BUSY = 'The mailbox is busy with another restore or with archiving. Nothing was restored. Try again in a few minutes.';
    public const ARCHIVE_NOTHING_SELECTED = 'There are no archived messages for this choice. Nothing was restored. Choose another folder or other dates.';
    public const ARCHIVE_FAILED = 'The restore could not be completed. Contact your hosting provider and quote the reference on this page.';
    public const ARCHIVE_PARTIAL = 'Not every message could be restored: %d %s in the new folder %s of %s, %d could not be restored. Contact your hosting provider and quote the reference on this page.';

    /**
     * The core's refusals of an archive restore before anything is read or
     * imported (design 5.5 step 1 and 3), and what a customer reads for
     * each: an archive that is not active (frozen), the target's quota, a
     * busy target mailbox, an empty selection.
     */
    private const ARCHIVE_REFUSALS = [
        '/\b(?:is frozen|not active)\b/' => self::ARCHIVE_NOT_AVAILABLE,
        '/would exceed the mailbox\'s quota/' => self::ARCHIVE_QUOTA,
        '/\bis busy\b/' => self::ARCHIVE_MAILBOX_BUSY,
        '/\b(?:selection is empty|nothing to restore)\b/' => self::ARCHIVE_NOTHING_SELECTED,
    ];

    /** A customer may not start a files or database restore while this many `restored-*` copies are in the home directory. */
    public const MAX_RESTORED_FOLDERS = 5;
    public const TOO_MANY_FOLDERS = 'There are already %d restored copies (restored-...) in the home directory. Delete the ones you no longer need in the File Manager, then restore again.';

    /**
     * Core refusals that come before anything is restored: the target is
     * there already (only the core's up-front wording, errTargetExists and
     * errPartialTarget in core/internal/restore/webspace.go), the request
     * is not in the backup, the disk is too full, the repository is locked,
     * or another run holds relical's lock. A restore refused like this does
     * not count towards MAX_RESTORES_PER_DAY. A folder that appeared while
     * the restore ran (errTargetAppeared) comes after restic ran in full,
     * so that restore counts.
     */
    private const NOTHING_RESTORED = [
        '/ already exists \(it may be from an earlier, possibly incomplete restore of this snapshot\); delete or rename it to restore this snapshot again/',
        '/ already exists and is still owned by root: it is left from a restore of this snapshot that was interrupted; /',
        '/is not in snapshot/',
        '/^no backup snapshots/',
        '/^snapshot [0-9a-f]+ not found/',
        '/has no backup of database/',
        '/not enough free space/',
        '/another relical run holds the lock/',
        '/ holds no messages; nothing to restore$/',
    ];

    /**
     * The core's words for a repository locked by a check or prune
     * (core/internal/restic LockedMessage). The rest of that error is
     * restic's lock notice, which names the repository and the host, so a
     * customer gets LOCKED instead of the error.
     */
    public const CORE_LOCKED = 'the backup is being checked or pruned, try again in a few minutes';
    public const LOCKED = 'The backup is being checked or pruned. Try again in a few minutes.';

    /** Core errors a customer may read as they are. */
    private const CUSTOMER_SAFE = [
        '/already exists/',
        '/^restored folder \/\S+ appeared in the webspace while the restore ran; nothing was replaced; ask the server\'s administrator$/',
        '/is not in snapshot/',
        '/^no backup snapshots/',
        '/^snapshot [0-9a-f]+ not found/',
        '/has no backup of database/',
        '/ holds no messages; nothing to restore$/',
        // Only the variant whose incomplete folder was removed: when that
        // failed too, doveadm's own words follow and the folder is still there.
        '/^the restore of \S+@\S+ brought back fewer messages than snapshot [0-9a-f]+ holds: .*; the incomplete folder "(?:[^"\\\\]|\\\\.)*" was removed, so nothing was restored$/D',
    ];

    /**
     * @param list<string> $cliArgs a customer restore (Command::customerRestore), an administrator's (Command::adminRestore, with $admin) or a restore of archived mail (Command::archiveRestoreRun)
     * @return array<string, mixed>
     */
    public static function running(string $id, array $cliArgs, int $now, bool $admin = false): array
    {
        Command::restoreId($id);
        if (($cliArgs[0] ?? '') === 'archive-restore') {
            $run = Command::archiveRestoreRun($cliArgs, $admin);

            return [
                'id' => $id,
                'subscription' => $run['subscription'],
                'unit' => self::ARCHIVE_UNIT,
                'request' => $run['fields'],
                'state' => 'running',
                'by_admin' => $admin,
                'started' => gmdate(DATE_ATOM, $now),
                'finished' => '',
                'result' => null,
                'error' => '',
            ];
        }
        if ($admin) {
            Command::adminRestore($cliArgs);
        } else {
            Command::customerRestore($cliArgs);
        }
        $request = [];
        for ($i = 1, $n = count($cliArgs); $i + 1 < $n; $i += 2) {
            $request[substr($cliArgs[$i], 2)] = $cliArgs[$i + 1];
        }
        $subscription = $request['subscription'];
        $unit = $request['unit'];
        unset($request['subscription'], $request['unit']);

        return [
            'id' => $id,
            'subscription' => $subscription,
            'unit' => $unit,
            'request' => $request,
            'state' => 'running',
            'by_admin' => $admin,
            'started' => gmdate(DATE_ATOM, $now),
            'finished' => '',
            'result' => null,
            'error' => '',
        ];
    }

    /**
     * The record once the core has answered.
     *
     * @param array<string, mixed> $record from running()
     * @return array<string, mixed>
     */
    public static function finished(array $record, int $code, string $stdout, string $stderr, bool $timedOut, int $now): array
    {
        $data = json_decode(trim($stdout), true);
        $record['finished'] = gmdate(DATE_ATOM, $now);
        if ($code === 0 && !$timedOut && is_array($data) && is_string($data['restored_to'] ?? null) && $data['restored_to'] !== '') {
            $record['state'] = 'done';
            $record['result'] = $data;
            $record['error'] = '';

            return $record;
        }

        $record['state'] = 'failed';
        $record['result'] = is_array($data) ? $data : null;
        if ($timedOut) {
            $record['error'] = 'the restore did not finish in time';
        } elseif (is_array($data) && is_string($data['error'] ?? null) && $data['error'] !== '') {
            $record['error'] = $data['error'];
        } else {
            $lines = array_values(array_filter(array_map('trim', explode("\n", $stderr)), 'strlen'));
            $record['error'] = $lines !== [] ? (string) end($lines) : sprintf('exit %d', $code);
        }

        return $record;
    }

    /**
     * @param array<string, mixed> $record from running()
     * @return array<string, mixed>
     */
    public static function failed(array $record, string $error, int $now): array
    {
        $record['state'] = 'failed';
        $record['finished'] = gmdate(DATE_ATOM, $now);
        $record['error'] = $error;

        return $record;
    }

    /**
     * What the status page shows.
     *
     * @param ?array<string, mixed> $record what restore-result.php returned (null: none yet)
     * @param string $subscription the viewer's subscription: a record of another one reads as missing
     * @param ?int   $startedAt    from the restore id
     * @return array{state: string, unit: string, request: array<string, string>, location: string, restored_to: string, count: string, error: string, refresh: bool}
     *         state: starting, running, done, failed or missing
     */
    public static function view(?array $record, string $subscription, ?int $startedAt, int $now, bool $admin): array
    {
        $view = ['state' => 'missing', 'unit' => '', 'request' => [], 'location' => '', 'restored_to' => '', 'count' => '', 'error' => '', 'refresh' => false];
        if ($record === null || ($record['subscription'] ?? null) !== $subscription) {
            // Just started: restore-run.php has not written the record yet.
            if ($record === null && $startedAt !== null && $now - $startedAt >= -60 && $now - $startedAt < 120) {
                $view['state'] = 'starting';
                $view['refresh'] = true;
            }

            return $view;
        }
        $view['unit'] = is_string($record['unit'] ?? null) ? $record['unit'] : '';
        if ($view['unit'] === self::CONFIG_UNIT && !$admin) {
            // Rule 26: a subscription's Plesk configuration is the administrator's only.
            $view['unit'] = '';
            return $view;
        }
        $view['request'] = array_filter((array) ($record['request'] ?? []), 'is_string');
        $state = $record['state'] ?? '';
        if ($state === 'running') {
            $view['state'] = 'running';
            $view['refresh'] = true;
            return $view;
        }
        if ($state === 'done' && is_array($record['result'] ?? null)) {
            $result = $record['result'];
            $view['state'] = 'done';
            $view['restored_to'] = (string) ($result['restored_to'] ?? '');
            $view['location'] = self::location($view['unit'], $view['restored_to']);
            if (is_int($result['messages'] ?? null)) {
                $view['count'] = sprintf('%d message%s', $result['messages'], $result['messages'] === 1 ? '' : 's');
            } elseif (is_int($result['files'] ?? null)) {
                $view['count'] = sprintf('%d file%s, %s', $result['files'], $result['files'] === 1 ? '' : 's', Status::bytes((int) ($result['bytes'] ?? 0)));
            } elseif (is_int($result['bytes'] ?? null)) {
                $view['count'] = Status::bytes($result['bytes']);
            }
            return $view;
        }
        $view['state'] = 'failed';
        $error = is_string($record['error'] ?? null) ? $record['error'] : '';
        if ($admin) {
            $view['error'] = $error;
        } elseif ($view['unit'] === self::ARCHIVE_UNIT) {
            $view['error'] = self::customerArchiveError($error, is_array($record['result'] ?? null) ? $record['result'] : null);
        } else {
            $view['error'] = self::customerError($error, $subscription);
        }

        return $view;
    }

    /**
     * What a customer reads when a restore from the email archive did not
     * complete: the extension's own refusals as they are; a plain sentence
     * for each refusal of the core before anything was restored; for a
     * restore that brought back only part of the messages (the core keeps
     * what arrived and lists the rest, contract 4.3), where the rest is and
     * how many are missing; else ARCHIVE_FAILED. The core's own words never
     * reach a customer: they can name the repository and its checks.
     *
     * @param ?array<mixed> $result the core's answer, when it gave one
     */
    public static function customerArchiveError(string $error, ?array $result): string
    {
        if (in_array($error, [self::BUSY, self::STOPPED, self::SERVER_BUSY, self::TOO_MANY_ARCHIVE_RESTORES], true)) {
            return $error;
        }
        if (is_array($result) && is_string($result['restored_to'] ?? null) && $result['restored_to'] !== '') {
            $arrived = is_int($result['messages'] ?? null) ? $result['messages'] : 0;
            $missing = is_array($result['not_restored'] ?? null) ? count($result['not_restored']) : 0;
            foreach (is_array($result['folders'] ?? null) ? $result['folders'] : [] as $folder) {
                if (is_array($folder) && is_int($folder['staged'] ?? null) && is_int($folder['imported'] ?? null) && $folder['imported'] < $folder['staged']) {
                    $missing += $folder['staged'] - $folder['imported'];
                }
            }
            $target = (is_string($result['mailbox'] ?? null) ? $result['mailbox'] : '') . '@' . (is_string($result['domain_target'] ?? null) ? $result['domain_target'] : '');

            return sprintf(self::ARCHIVE_PARTIAL, $arrived, $arrived === 1 ? 'message is' : 'messages are', ArchiveRequest::folderLabel($result['restored_to']), $target, $missing);
        }
        if (str_contains($error, self::CORE_LOCKED)) {
            return self::LOCKED;
        }
        foreach (self::ARCHIVE_REFUSALS as $pattern => $sentence) {
            if (preg_match($pattern, $error) === 1) {
                return $sentence;
            }
        }

        return self::ARCHIVE_FAILED;
    }

    /**
     * Why a new restore must not start, from restore-running.php's answer,
     * or null when it may. A missing or unreadable answer refuses (fails
     * closed). Administrators are not held to the count of restored copies.
     *
     * @param ?array<mixed> $state {running, server_busy, restored_folders, recent_restores, recent_archive_restores}
     */
    public static function startRefusal(?array $state, string $unit, bool $admin): ?string
    {
        if (!is_array($state) || !is_bool($state['running'] ?? null) || !is_bool($state['server_busy'] ?? null) || !is_int($state['restored_folders'] ?? null)) {
            return self::CANNOT_START;
        }
        if ($state['running']) {
            return self::BUSY;
        }
        if ($state['server_busy']) {
            return self::SERVER_BUSY;
        }
        $web = in_array($unit, ['files', 'db'], true);
        if (!$admin && $web && $state['restored_folders'] >= self::MAX_RESTORED_FOLDERS) {
            return sprintf(self::TOO_MANY_FOLDERS, $state['restored_folders']);
        }
        // restore-run.php enforces both counters as root; checked here too so the customer is told before a record is made.
        if (!$admin && $web && is_int($state['recent_restores'] ?? null) && $state['recent_restores'] >= self::MAX_RESTORES_PER_DAY) {
            return self::TOO_MANY_RESTORES;
        }
        if (!$admin && $unit === self::ARCHIVE_UNIT && (!is_int($state['recent_archive_restores'] ?? null) || $state['recent_archive_restores'] >= self::MAX_ARCHIVE_RESTORES_PER_DAY)) {
            return is_int($state['recent_archive_restores'] ?? null) ? self::TOO_MANY_ARCHIVE_RESTORES : self::CANNOT_START;
        }

        return null;
    }

    /**
     * What to show when restore-run.php's `--check` (run through
     * relical-root, see Command::CHECK_FLAG) did not accept a start, or
     * null when it answered {"ok": true}. Anything else refuses: an
     * administrator reads the server's own words (Plesk's mod_wrapper, the
     * script's refusal), a customer a plain sentence, or CANNOT_START when
     * the check did not answer in time.
     *
     * @param array{code: int, data: ?array<mixed>, stdout: string, stderr: string, timed_out: bool} $check from RootScripts::run
     */
    public static function startError(array $check, bool $admin): ?string
    {
        if ($check['code'] === 0 && !$check['timed_out'] && ($check['data']['ok'] ?? null) === true) {
            return null;
        }
        if (!$admin) {
            return $check['timed_out'] ? self::CANNOT_START : self::REFUSED_START;
        }
        if ($check['timed_out']) {
            $why = 'the server did not finish in time';
        } elseif (is_string($check['data']['error'] ?? null) && $check['data']['error'] !== '') {
            $why = $check['data']['error'];
        } else {
            $lines = array_values(array_filter(array_map('trim', explode("\n", $check['stderr'])), 'strlen'));
            $why = $lines !== [] ? implode('; ', $lines) : sprintf('exit %d', $check['code']);
        }

        return 'The restore was not started: ' . $why;
    }

    /**
     * How many files or database restores customers started for the
     * subscription in the DAILY_WINDOW seconds before $now, from its
     * restore records. Only restores that ran count: restores started by an
     * administrator, starts refused before the core ran (busy, server busy,
     * over the limit) and restores the core refused before restoring
     * anything (NOTHING_RESTORED, a locked repository) do not.
     *
     * @param iterable<mixed> $records
     */
    public static function recentCustomerRestores(iterable $records, string $subscription, int $now): int
    {
        $count = 0;
        foreach ($records as $record) {
            if (!is_array($record) || ($record['subscription'] ?? null) !== $subscription
                || !in_array($record['unit'] ?? null, ['files', 'db'], true) || ($record['by_admin'] ?? false) === true
                || (($record['state'] ?? '') === 'failed' && self::nothingRestored(is_string($record['error'] ?? null) ? $record['error'] : ''))) {
                continue;
            }
            $started = is_string($record['started'] ?? null) ? strtotime($record['started']) : false;
            if ($started !== false && $started <= $now && $now - $started < self::DAILY_WINDOW) {
                $count++;
            }
        }

        return $count;
    }

    /**
     * What restore-run.php refuses as root, under the subscription's
     * restore lock, before the restore runs: a customer's files or database
     * restore past MAX_RESTORES_PER_DAY, and a customer's restore from the
     * email archive past MAX_ARCHIVE_RESTORES_PER_DAY. An administrator is
     * exempt from both; mail restores have no counter.
     *
     * @param iterable<mixed>      $records every restore record (RestoreStore::records())
     * @param array<string, mixed> $record  the record of the restore about to run (running())
     * @return ?string the refusal, null when the restore may run
     */
    public static function runRefusal(iterable $records, array $record, bool $admin, int $now): ?string
    {
        if ($admin) {
            return null;
        }
        $subscription = (string) ($record['subscription'] ?? '');
        $unit = $record['unit'] ?? null;
        if (in_array($unit, ['files', 'db'], true)
            && self::recentCustomerRestores($records, $subscription, $now) >= self::MAX_RESTORES_PER_DAY) {
            return self::TOO_MANY_RESTORES;
        }
        if ($unit === self::ARCHIVE_UNIT
            && self::recentArchiveRestores($records, $subscription, $now) >= self::MAX_ARCHIVE_RESTORES_PER_DAY) {
            return self::TOO_MANY_ARCHIVE_RESTORES;
        }

        return null;
    }

    /**
     * How many restores from the email archive customers started for the
     * subscription in the DAILY_WINDOW seconds before $now: their own
     * counter, apart from files and databases. Restores started by an
     * administrator do not count, nor do refusals before anything was
     * restored: the extension's own (busy, server busy, over the limit) and
     * the core's, which answer an error without a restore document (no
     * `restored_to`). A restore that brought back part of the messages
     * counts, and so does one that ended without an answer of the core
     * (stopped, timed out), as nobody can tell what it restored.
     *
     * @param iterable<mixed> $records
     */
    public static function recentArchiveRestores(iterable $records, string $subscription, int $now): int
    {
        $count = 0;
        foreach ($records as $record) {
            if (!is_array($record) || ($record['subscription'] ?? null) !== $subscription
                || ($record['unit'] ?? null) !== self::ARCHIVE_UNIT || ($record['by_admin'] ?? false) === true
                || self::archiveNothingRestored($record)) {
                continue;
            }
            $started = is_string($record['started'] ?? null) ? strtotime($record['started']) : false;
            if ($started !== false && $started <= $now && $now - $started < self::DAILY_WINDOW) {
                $count++;
            }
        }

        return $count;
    }

    /** @param array<mixed> $record */
    private static function archiveNothingRestored(array $record): bool
    {
        if (($record['state'] ?? '') !== 'failed') {
            return false;
        }
        if (in_array($record['error'] ?? null, [self::BUSY, self::SERVER_BUSY, self::TOO_MANY_ARCHIVE_RESTORES], true)) {
            return true;
        }
        $result = $record['result'] ?? null;

        return is_array($result) && is_string($result['error'] ?? null) && !array_key_exists('restored_to', $result);
    }

    /** Whether a failed restore's error says it was refused before anything was restored. */
    private static function nothingRestored(string $error): bool
    {
        if (in_array($error, [self::BUSY, self::SERVER_BUSY, self::TOO_MANY_RESTORES], true) || str_contains($error, self::CORE_LOCKED)) {
            return true;
        }
        foreach (self::NOTHING_RESTORED as $pattern) {
            if (preg_match($pattern, $error) === 1) {
                return true;
            }
        }

        return false;
    }

    /**
     * The error a customer may see: one of the plain core errors, unless it
     * names anything beyond the customer's own subscription ($subscription,
     * its subdomains, paths under its home, its own mailboxes).
     */
    public static function customerError(string $error, string $subscription = ''): string
    {
        if (in_array($error, [self::BUSY, self::STOPPED, self::SERVER_BUSY, self::TOO_MANY_RESTORES], true)) {
            return $error;
        }
        if (str_contains($error, self::CORE_LOCKED)) {
            return self::LOCKED;
        }
        foreach (self::CUSTOMER_SAFE as $pattern) {
            if (preg_match($pattern, $error) === 1 && !self::namesMore($error, $subscription)) {
                return ucfirst($error) . (str_ends_with($error, '.') ? '' : '.');
            }
        }

        return 'The restore could not be completed. Nothing was changed. Contact your hosting provider and quote the reference on this page.';
    }

    /**
     * Whether a core error names anything a customer of $subscription must
     * not read: the repository or its sftp: address, the Storage Box, a
     * host, /etc/relical, a path outside the subscription's home, or a
     * domain other than the subscription and its subdomains. Quoted text is
     * the customer's own request echoed back (a path, a folder name) and is
     * not looked at; a mail login (user@domain) is one of the subscription's
     * mailboxes, as the core only restores those.
     */
    private static function namesMore(string $error, string $subscription): bool
    {
        if (preg_match('/sftp:|repository|repo\b|storagebox|storage box|\/etc\/|relical\/|\bhost\b|\bssh\b/i', $error) === 1) {
            return true;
        }
        $rest = (string) preg_replace('/"(?:[^"\\\\]|\\\\.)*"/', '""', $error);
        $sub = preg_quote($subscription, '#');
        foreach (preg_match_all('#/[^\s"]+#', $rest, $m) > 0 ? $m[0] : [] as $path) {
            // Under the home: no dotted name before the subscription's own.
            if ($subscription === '' || preg_match('#^(?:/[^/.]+)*/' . $sub . '(?:/|$)#', rtrim($path, '.,;:')) !== 1) {
                return true;
            }
        }
        $rest = (string) preg_replace('#/[^\s"]+#', '', $rest);
        $rest = (string) preg_replace('/[^\s@"]+@[a-z0-9.-]+/i', '', $rest);
        foreach (preg_match_all('/(?:[a-z0-9-]+\.)+[a-z][a-z0-9-]*/i', $rest, $m) > 0 ? $m[0] : [] as $domain) {
            $domain = strtolower($domain);
            if ($subscription === '' || ($domain !== $subscription && !str_ends_with($domain, '.' . $subscription))) {
                return true;
            }
        }

        return false;
    }

    public const NO_BACKUPS_YET = 'There are no backups of this subscription yet. The first one is made during the next nightly backup.';
    public const CANNOT_READ = 'The backups could not be read just now. Try again later; if it keeps happening, contact your hosting provider.';

    /**
     * What a customer sees when the restore points or mailboxes could not be
     * read: "no backups yet" for the core's words before a subscription's
     * first backup (no key yet, no repository, no snapshots), LOCKED while a
     * check or prune holds the repository, else a plain sentence. The core's
     * message itself is never shown to a customer.
     */
    public static function customerReadError(string $message): string
    {
        if ($message === self::READ_BUSY || $message === self::READ_SERVER_BUSY) {
            return $message;
        }
        if (str_contains($message, self::CORE_LOCKED)) {
            return self::LOCKED;
        }
        if (preg_match('/repository does not exist|no backup snapshots|no key for|no key file/i', $message) === 1) {
            return self::NO_BACKUPS_YET;
        }

        return self::CANNOT_READ;
    }

    /**
     * The values of the status page's paragraphs of a subscription's Plesk
     * configuration saved as a file (SCREENS-4 7): {path} the file
     * (restored_to), {key} the subscription's own key
     * (Paths::KEYS_DIR/{subscription}.key: a job's configuration copy is
     * encrypted with it), {time} the restore point's time in the fact form,
     * from the job's restore points ($points, RestoreRequest::
     * restorePoints()'s `panel-config`; null when they could not be read).
     * The record keeps the snapshot's id, not its time: when the point is
     * not among $points, {time} is the date the file's name carries
     * (`panel-config-<date>-<short id>.tar`, the snapshot's date in UTC)
     * in the fact form's date part, and without one the snapshot's short id.
     *
     * @param array{restored_to: string, request: array<string, string>} $view from view(), a done panel-config restore
     * @param ?list<array<string, string>> $points
     * @return array{subscription: string, time: string, path: string, key: string}
     */
    public static function configFile(array $view, string $subscription, ?array $points): array
    {
        $snapshot = $view['request']['snapshot'] ?? '';
        $time = '';
        foreach ($points ?? [] as $point) {
            if ($snapshot !== '' && ($point['id'] ?? null) === $snapshot && is_string($point['fact'] ?? null)) {
                $time = $point['fact'];
                break;
            }
        }
        if ($time === '' && preg_match('/^panel-config-(\d{4}-\d{2}-\d{2})-[0-9a-f]+\.[a-z0-9]+$/D', basename($view['restored_to']), $m) === 1) {
            $date = DateTimeImmutable::createFromFormat('!Y-m-d', $m[1], new DateTimeZone('UTC'));
            $time = $date === false ? '' : $date->format('j M Y');
        }
        if ($time === '') {
            $time = substr($snapshot, 0, 8);
        }

        return [
            'subscription' => $subscription,
            'time' => $time,
            'path' => $view['restored_to'],
            'key' => Paths::KEYS_DIR . '/' . $subscription . '.key',
        ];
    }

    /**
     * Where the restored copy is, as the customer finds it: the IMAP folder
     * for mail, without Plesk's `INBOX.` namespace prefix that webmail and
     * mail programs do not show, the whole path of a Plesk configuration
     * file (an administrator's, outside any home directory), else the path
     * from the `restored-<date>-<id>` folder in the subscription's home
     * directory (above httpdocs) down.
     */
    public static function location(string $unit, string $restoredTo): string
    {
        if ($unit === self::CONFIG_UNIT) {
            return $restoredTo;
        }
        if ($unit === 'mail' || $unit === self::ARCHIVE_UNIT) {
            return str_starts_with($restoredTo, ConfigWriter::MAIL_FOLDER_PREFIX)
                ? substr($restoredTo, strlen(ConfigWriter::MAIL_FOLDER_PREFIX))
                : $restoredTo;
        }
        $at = strpos($restoredTo, '/restored-');

        return $at === false ? basename($restoredTo) : substr($restoredTo, $at + 1);
    }
}
