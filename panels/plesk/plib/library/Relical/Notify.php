<?php

declare(strict_types=1);

namespace Noiz\Relical;

use InvalidArgumentException;
use RuntimeException;
use SimpleXMLElement;
use Throwable;

/**
 * What notify.php does when a Relical service fails
 * (`OnFailure=relical-notify@%n.service`): a line in the run log, the
 * failure kept for the settings page, and a mail to the Plesk
 * administrator. Pure, but for decideAndRecord(), which keeps the record
 * of mails sent; notify.php does the rest of the reading and writing.
 *
 * The archive run is hourly, so one lasting problem would otherwise mail
 * every hour. A mail therefore goes out at most once per service in
 * REPEAT_SECONDS for an identical failure set: what failed (the systemd
 * result, the failed rows and archives of `relical report`, and its
 * critical entries), not how the messages were worded. Every set mailed
 * in that time is remembered, so failures that alternate are each mailed
 * once. A different set, and so any new critical entry, is mailed at once. The log line and the
 * record for the settings page are written for every failure.
 *
 * The administrator's address comes from API-RPC
 * `<server><get><admin/></get></server>` (`admin/admin_email`), with
 * `pm_Client::getByLogin('admin')` as the fallback. Without either (no
 * Plesk SDK) the failure is logged only.
 */
final class Notify
{
    /**
     * The installed units whose failure is reported: the four 0.3.0
     * services and the jobs timer's service; a backup job's Run now unit
     * (Units::jobService) is reported too, and notify.php refuses anything
     * else (Units::isService).
     */
    public const UNITS = [...Units::SERVICES, Units::JOBS_SERVICE];

    /** An identical failure set is mailed again after this long (6 hours). */
    public const REPEAT_SECONDS = 21600;

    /** Sets kept per unit in the record of mails sent. */
    public const MAX_SENT_SETS = 64;

    /** The record of mails sent is read up to this size; anything longer reads as malformed. */
    public const SENT_MAX_BYTES = 65536;

    /** Lines of the failure list in the mail. */
    public const MAIL_FAILURE_LINES = 50;

    /** The API-RPC request for the administrator's contact details. */
    public const ADMIN_REQUEST = '<server><get><admin/></get></server>';

    /** Log lines included in the mail. */
    public const MAIL_LOG_LINES = 30;

    public static function unit(string $unit): string
    {
        if (!Units::isService($unit)) {
            throw new InvalidArgumentException(sprintf('notify.php takes one of %s, or %s<job id>.service', implode(', ', self::UNITS), Units::JOB_SERVICE_PREFIX));
        }

        return $unit;
    }

    public static function logLine(string $unit, int $now): string
    {
        return sprintf("%s relical-notify: %s failed; see journalctl -u %s\n", gmdate(DATE_ATOM, $now), self::unit($unit), $unit);
    }

    /** @return array{unit: string, time: string} what the settings page shows */
    public static function record(string $unit, int $now): array
    {
        return ['unit' => self::unit($unit), 'time' => gmdate(DATE_ATOM, $now)];
    }

    /**
     * A failure record read back from disk, or null when it is missing or malformed.
     *
     * @param mixed $data
     * @return ?array{unit: string, time: string}
     */
    public static function parseRecord($data): ?array
    {
        if (!is_array($data) || !is_string($data['unit'] ?? null) || !Units::isService($data['unit'])
            || !is_string($data['time'] ?? null) || strtotime($data['time']) === false) {
            return null;
        }

        return ['unit' => $data['unit'], 'time' => $data['time']];
    }

    /**
     * @param list<string> $logTail  the last lines of the run log
     * @param list<string> $failures failures()['lines']
     * @return array{subject: string, body: string}
     */
    public static function message(string $unit, string $host, int $now, array $logTail, array $failures = []): array
    {
        $what = Units::label(self::unit($unit));
        $host = preg_replace('/[^A-Za-z0-9.-]/', '', $host) ?: 'this server';
        $lines = array_slice($logTail, -self::MAIL_LOG_LINES);
        $listed = array_slice($failures, 0, self::MAIL_FAILURE_LINES);
        $body = sprintf("%s (%s) failed on %s at %s.\n\n", ucfirst($what), $unit, $host, gmdate('Y-m-d H:i', $now) . ' UTC')
            . "Open Extensions > Relical for Plesk in Plesk for the status and the last report, or run\n"
            . sprintf("    journalctl -u %s\n\n", $unit)
            . ($listed === [] ? '' : "What the last report shows:\n\n- " . implode("\n- ", $listed) . "\n"
                . (count($failures) > count($listed) ? sprintf("- and %d more\n", count($failures) - count($listed)) : '') . "\n")
            . ($lines === [] ? "The run log is empty.\n" : "The last lines of the run log:\n\n" . implode("\n", $lines) . "\n");

        return ['subject' => sprintf('Relical: %s failed on %s', $what, $host), 'body' => $body];
    }

    /**
     * What failed, from systemd's result for the unit (`systemctl show -p
     * Result`, '' when unknown) and the core's report (decoded `relical
     * report`, null when it could not be read).
     *
     * `set` is what de-duplication compares: one entry per failed row
     * (subscription and unit), failed archive (domain and archive id) and
     * critical entry, plus the result, sorted. Error texts and times are not
     * in it, so the same failures worded anew are the same set. `lines` is
     * what the mail lists, with the errors.
     *
     * @param ?array<mixed> $report
     * @return array{set: list<string>, lines: list<string>}
     */
    public static function failures(?array $report, string $result): array
    {
        $set = [];
        $lines = [];
        if (preg_match('/^[a-z-]{1,32}$/D', $result) === 1) {
            $set[] = 'result ' . $result;
        }
        if ($report === null) {
            $set[] = 'report unavailable';
            $lines[] = 'The report could not be read.';
        } else {
            foreach (is_array($report['rows'] ?? null) ? $report['rows'] : [] as $row) {
                if (!is_array($row) || ($row['ok'] ?? null) !== false) {
                    continue;
                }
                $what = self::text($row['subscription'] ?? '') . ' ' . self::text($row['unit'] ?? '');
                $set[] = 'row ' . $what;
                $lines[] = $what . ': ' . (self::text($row['error'] ?? '') ?: 'failed');
            }
            foreach (is_array($report['archives'] ?? null) ? $report['archives'] : [] as $archive) {
                if (!is_array($archive) || ($archive['ok'] ?? null) !== false) {
                    continue;
                }
                $domain = self::text($archive['domain'] ?? '');
                $set[] = 'archive ' . $domain . ' ' . self::text($archive['archive'] ?? '');
                $lines[] = 'archive of ' . $domain . ': ' . (self::text($archive['error'] ?? '') ?: 'failed');
            }
            foreach (is_array($report['critical'] ?? null) ? $report['critical'] : [] as $critical) {
                // Report shows an entry that is not text as JSON; so does the set.
                $text = is_string($critical) ? self::text($critical) : (string) json_encode($critical, JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
                $set[] = 'critical ' . $text;
                $lines[] = 'critical: ' . $text;
            }
        }
        $set = array_values(array_unique($set));
        sort($set);

        return ['set' => $set, 'lines' => $lines];
    }

    /**
     * Whether this failure of $unit is mailed: unless the same set was
     * mailed for the same unit less than REPEAT_SECONDS ago. Every set
     * mailed in that time counts, not only the last one, so two failures
     * that alternate are each mailed once. A record in the future (the
     * clock went back) does not hold a mail back.
     *
     * @param array<string, array<string, string>> $sent parseSent()
     * @param list<string> $set failures()['set']
     */
    public static function shouldMail(array $sent, string $unit, array $set, int $now): bool
    {
        return self::lastMailed($sent, $unit, $set, $now) === null;
    }

    /**
     * The record after a mail for $unit went out. Entries of $unit that no
     * longer hold a mail back are dropped, and at most MAX_SENT_SETS are
     * kept per unit, the newest.
     *
     * @param array<string, array<string, string>> $sent
     * @param list<string> $set
     * @return array<string, array<string, string>>
     */
    public static function markSent(array $sent, string $unit, array $set, int $now): array
    {
        $unit = self::unit($unit);
        $kept = [];
        foreach ($sent[$unit] ?? [] as $fingerprint => $time) {
            if (self::holds($time, $now)) {
                $kept[$fingerprint] = $time;
            }
        }
        $fingerprint = self::fingerprint($set);
        unset($kept[$fingerprint]);
        $kept[$fingerprint] = gmdate(DATE_ATOM, $now);
        $sent[$unit] = array_slice($kept, -self::MAX_SENT_SETS, null, true);

        return $sent;
    }

    /**
     * The record of mails sent, read back from disk: for each unit, the
     * fingerprint of every set mailed and when. Anything malformed reads as
     * nothing sent, so a damaged file costs a mail, never one lost.
     *
     * @param mixed $data
     * @return array<string, array<string, string>>
     */
    public static function parseSent($data): array
    {
        if (!is_array($data)) {
            return [];
        }
        $out = [];
        foreach ($data as $unit => $entries) {
            if (!is_string($unit) || !Units::isService($unit) || !is_array($entries)) {
                return [];
            }
            $out[$unit] = [];
            foreach ($entries as $fingerprint => $time) {
                if (!is_string($fingerprint) || preg_match('/^[0-9a-f]{64}$/D', $fingerprint) !== 1
                    || !is_string($time) || strtotime($time) === false) {
                    return [];
                }
                $out[$unit][$fingerprint] = $time;
            }
        }

        return $out;
    }

    /**
     * Decides whether this failure of $unit is mailed, sends it through
     * $send (which returns whether the mail went out) and records it, under
     * an exclusive lock on "$sentPath.lock", since two services can fail at
     * once. The record is written only after a mail went out. When the
     * record cannot be locked (or it or its lock is a symbolic link), the
     * failure is mailed without the repeat check and nothing is recorded.
     *
     * @param list<string> $set failures()['set']
     * @param callable(): bool $send
     * @return array{mailed: bool, repeat: bool, problems: list<string>}
     */
    public static function decideAndRecord(string $sentPath, string $unit, array $set, int $now, callable $send): array
    {
        $unit = self::unit($unit);
        $out = ['mailed' => false, 'repeat' => false, 'problems' => []];
        $lock = null;
        try {
            if (is_link($sentPath) || is_link($sentPath . '.lock')) {
                throw new RuntimeException($sentPath . ' or its lock is a symbolic link');
            }
            $handle = @fopen($sentPath . '.lock', 'c');
            if ($handle === false) {
                throw new RuntimeException('could not lock ' . $sentPath);
            }
            if (!flock($handle, LOCK_EX)) {
                fclose($handle);
                throw new RuntimeException('could not lock ' . $sentPath);
            }
            $lock = $handle;
        } catch (RuntimeException $e) {
            $out['problems'][] = $e->getMessage() . '; the failure is mailed without the repeat check';
        }

        try {
            $sent = [];
            if ($lock !== null) {
                $raw = @file_get_contents($sentPath, false, null, 0, self::SENT_MAX_BYTES);
                $sent = self::parseSent(is_string($raw) ? json_decode($raw, true) : null);
            }
            $last = self::lastMailed($sent, $unit, $set, $now);
            if ($last !== null) {
                $out['repeat'] = true;
                $out['problems'][] = sprintf('the same failures of %s were mailed at %s; not mailed again within six hours', $unit, $last);

                return $out;
            }
            $out['mailed'] = (bool) $send();
            if ($out['mailed'] && $lock !== null) {
                try {
                    RootFile::write($sentPath, json_encode(self::markSent($sent, $unit, $set, $now), JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n");
                } catch (Throwable $e) {
                    $out['problems'][] = 'the mail was sent but not recorded: ' . $e->getMessage();
                }
            }

            return $out;
        } finally {
            if ($lock !== null) {
                flock($lock, LOCK_UN);
                fclose($lock);
            }
        }
    }

    /**
     * When the same set of $unit was mailed within REPEAT_SECONDS, or null.
     *
     * @param array<string, array<string, string>> $sent
     * @param list<string> $set
     */
    private static function lastMailed(array $sent, string $unit, array $set, int $now): ?string
    {
        $time = $sent[self::unit($unit)][self::fingerprint($set)] ?? null;

        return is_string($time) && self::holds($time, $now) ? $time : null;
    }

    /** Whether a mail sent at $time still holds the same set back at $now. */
    private static function holds(string $time, int $now): bool
    {
        $at = strtotime($time);

        return $at !== false && $at <= $now && $now - $at < self::REPEAT_SECONDS;
    }

    /** @param list<string> $set */
    private static function fingerprint(array $set): string
    {
        return hash('sha256', (string) json_encode($set, JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE));
    }

    /**
     * One line of report text: control characters become spaces; anything
     * but a string is ''.
     *
     * @param mixed $value
     */
    private static function text($value): string
    {
        return is_string($value) ? trim((string) preg_replace('/[\x00-\x1f\x7f]+/', ' ', $value)) : '';
    }

    /** The administrator's address from ADMIN_REQUEST's answer, or '' when there is none. */
    public static function adminEmail(?SimpleXMLElement $response): string
    {
        if ($response === null) {
            return '';
        }
        $found = $response->xpath('//server/get/result/admin/admin_email');

        return self::validEmail(is_array($found) && $found !== [] ? (string) $found[0] : '');
    }

    /** The address when it is a single plain address, else ''. */
    public static function validEmail(string $email): string
    {
        $email = trim($email);
        if ($email === '' || preg_match('/[\s,;<>]/', $email) === 1 || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            return '';
        }

        return $email;
    }
}
