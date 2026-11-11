<?php

declare(strict_types=1);

namespace Noiz\Relical;

use InvalidArgumentException;

/**
 * Renders the core's /etc/relical/config.json (version 2) from the
 * extension's settings.
 *
 * Pure: write-config.php reads pm_Settings and writes the files; this class
 * validates the values and builds the document. The configuration holds no
 * secrets, only the paths of the files that do (the SSH key, the pinned host
 * key, the MySQL option file and the repository keys).
 */
final class ConfigWriter
{
    public const DESTINATION = 'storagebox';

    /**
     * Plesk's Dovecot keeps every folder in the inbox namespace
     * (prefix INBOX., separator .), so a mail restore's new folder is
     * INBOX.Restored <date> <id> (core config key mail_folder_prefix).
     */
    public const MAIL_FOLDER_PREFIX = 'INBOX.';

    /** Archive repositories live below the backup base, in their own component (4.1). */
    public const ARCHIVE_SUFFIX = '/_archive/{archive}';

    /** The archive stage, directly below the mail root (archive.stage_dir). */
    public const STAGE_DIR = Paths::MAIL_ROOT . '/.relical-archive';

    /**
     * The archive block of 4.1 apart from the two keys the administrator
     * sets (hold_days, auto_purge): the core's defaults, written out so the
     * file says what is in force.
     */
    public const ARCHIVE_DEFAULTS = [
        'batch_max_bytes' => 8589934592,
        'batch_max_contents' => 50000,
        'run_budget_bytes' => 34359738368,
        'max_run_hours' => 20,
        'check_parts' => 12,
        'checkpoint_every_batches' => 20,
        'expunge_batch' => 500,
        'removal_cap_messages' => 5000,
        'removal_cap_percent' => 10,
        'removal_grace_hours' => 24,
        'max_clock_skew_seconds' => 3600,
        'doveadm_timeout_seconds' => 600,
    ];

    public const HOLD_DAYS_DEFAULT = 365;
    public const HOLD_DAYS_MIN = 30;
    public const HOLD_DAYS_MAX = 3650;
    public const RETENTION_LAST_MAX = 10000;

    private const USER = '/^[a-z0-9_][a-z0-9_-]{0,63}$/D';
    private const PATH = '/^[A-Za-z0-9_.\/][A-Za-z0-9_.\/-]{0,254}$/D';
    private const TIME = '/^([01][0-9]|2[0-3]):[0-5][0-9]$/D';

    /**
     * $input holds the destination, retention, backup time and upload limit
     * (Settings::configInput()) and, optionally, the administrator's archive
     * and escrow settings of 4.6: `archive_hold_days` (int),
     * `archive_auto_purge` (bool) and `escrow_recipients` (list of age
     * recipients). Each one left out takes its default (365, false, none);
     * one that is given is validated as given. `retention` may carry `last`
     * (default 0).
     *
     * @param array<string, mixed> $input  Settings::configInput()
     * @param string               $serverId this server's host name
     * @return array<string, mixed>
     * @throws InvalidArgumentException naming the first bad value
     */
    public static function render(array $input, string $serverId): array
    {
        $host = self::host((string) ($input['sftp_host'] ?? ''), 'Storage Box host');
        $serverId = self::host(strtolower($serverId), 'server name');
        $port = self::port($input['sftp_port'] ?? null);
        $user = self::user((string) ($input['sftp_user'] ?? ''));
        $path = self::path((string) ($input['sftp_path'] ?? ''));
        $retention = self::retention($input['retention'] ?? null);
        self::time((string) ($input['backup_time'] ?? ''));
        $limit = $input['limit_upload_kib'] ?? 0;
        if (!is_int($limit) || $limit < 0) {
            throw new InvalidArgumentException('upload limit must be a whole number of KiB/s, 0 for no limit');
        }
        $holdDays = self::holdDays($input['archive_hold_days'] ?? self::HOLD_DAYS_DEFAULT);
        $autoPurge = $input['archive_auto_purge'] ?? false;
        if (!is_bool($autoPurge)) {
            throw new InvalidArgumentException('automatic purge must be on or off');
        }
        $recipients = self::escrowRecipients($input['escrow_recipients'] ?? []);
        $base = sprintf('sftp:%s@%s:%s', $user, $host, $path);

        return [
            'version' => 2,
            'server_id' => $serverId,
            'restic_bin' => Paths::RESTIC_BIN,
            'doveadm_bin' => Paths::DOVEADM_BIN,
            'state_dir' => Paths::STATE_DIR,
            'keys_dir' => Paths::KEYS_DIR,
            'mailbox_pattern' => Paths::MAILBOX_PATTERN,
            'mail_folder_prefix' => self::MAIL_FOLDER_PREFIX,
            'roots' => ['files' => [Paths::FILES_ROOT], 'mail' => [Paths::MAIL_ROOT]],
            'mysql' => ['defaults_file' => Paths::MYSQL_CNF],
            'inventory_command' => Paths::inventoryCommand(),
            'default_destination' => self::DESTINATION,
            'destinations' => [
                self::DESTINATION => [
                    'repository' => $base . '/{subscription}',
                    'archive_repository' => $base . self::ARCHIVE_SUFFIX,
                    'env' => new \stdClass(),
                    'sftp_args' => self::sftpArgs($port),
                    'prune' => 'local',
                    'owner' => 'provider',
                ],
            ],
            'retention' => $retention,
            'limit_upload_kib' => $limit,
            'low_priority' => true,
            'archive' => [
                'stage_dir' => self::STAGE_DIR,
                'batch_max_bytes' => self::ARCHIVE_DEFAULTS['batch_max_bytes'],
                'batch_max_contents' => self::ARCHIVE_DEFAULTS['batch_max_contents'],
                'run_budget_bytes' => self::ARCHIVE_DEFAULTS['run_budget_bytes'],
                'max_run_hours' => self::ARCHIVE_DEFAULTS['max_run_hours'],
                'hold_days' => $holdDays,
                'auto_purge' => $autoPurge,
                'check_parts' => self::ARCHIVE_DEFAULTS['check_parts'],
                'checkpoint_every_batches' => self::ARCHIVE_DEFAULTS['checkpoint_every_batches'],
                'expunge_batch' => self::ARCHIVE_DEFAULTS['expunge_batch'],
                'removal_cap_messages' => self::ARCHIVE_DEFAULTS['removal_cap_messages'],
                'removal_cap_percent' => self::ARCHIVE_DEFAULTS['removal_cap_percent'],
                'removal_grace_hours' => self::ARCHIVE_DEFAULTS['removal_grace_hours'],
                'max_clock_skew_seconds' => self::ARCHIVE_DEFAULTS['max_clock_skew_seconds'],
                'doveadm_timeout_seconds' => self::ARCHIVE_DEFAULTS['doveadm_timeout_seconds'],
            ],
            // Escrow goes below the base of the default destination ("").
            'escrow' => [
                'recipients' => $recipients,
                'destination' => '',
                'keep_daily' => 30,
                'keep_monthly' => 12,
            ],
        ];
    }

    /** @param array<string, mixed> $config */
    public static function toJson(array $config): string
    {
        return json_encode($config, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n";
    }

    /**
     * The ssh options restic passes to sftp: no ssh configuration file at
     * all (`-F /dev/null`: OpenSSH reads root's ~/.ssh/config whatever $HOME
     * says, and an IdentityFile, ProxyCommand or ProxyJump there would be
     * used), key auth with the extension's key only, only the host key the
     * administrator confirmed, and timeouts, so an unreachable or stalled
     * Storage Box fails the call instead of hanging the night (core review
     * finding 3; the core's runner adds the same options when they are
     * missing, and ssh keeps the first of a repeated option). $knownHosts
     * is the 0.3.0 destination's file, or a destination record's own
     * (Paths::destinationKnownHosts()).
     */
    public static function sftpArgs(int $port, string $knownHosts = Paths::KNOWN_HOSTS): string
    {
        return sprintf(
            '-F /dev/null -p %d -i %s -o IdentitiesOnly=yes -o UserKnownHostsFile=%s -o StrictHostKeyChecking=yes'
            . ' -o ConnectTimeout=30 -o ServerAliveInterval=30 -o ServerAliveCountMax=4 -o BatchMode=yes',
            $port,
            Paths::SSH_KEY,
            $knownHosts
        );
    }

    /**
     * The MySQL option file the core's mysqldump reads. The password is
     * Plesk's admin password; it is quoted so `#`, `;` and spaces survive.
     */
    public static function mysqlOptionFile(string $password): string
    {
        if ($password === '' || preg_match('/[\x00-\x1f\x7f]/', $password) === 1) {
            throw new InvalidArgumentException('the Plesk database admin password is empty or has control characters');
        }
        $quoted = '"' . str_replace(['\\', '"'], ['\\\\', '\\"'], $password) . '"';

        return "[client]\nuser=admin\npassword=" . $quoted . "\n";
    }

    // ----- validators, public so the settings screen, Destination and DestinationRecord use the same rules -----
    // ($what names the field in the message: the 0.3.0 screen's words by default)

    /**
     * The core's sftp host rule exactly (CoreRules::SFTP_HOST, checked
     * against core-rules.json): lower-case labels of letters, digits and
     * inner hyphens, or an IPv4 address; no trailing dot.
     */
    public static function host(string $host, string $what = 'Storage Box host'): string
    {
        if (!CoreRules::validSftpHost($host)) {
            throw new InvalidArgumentException(sprintf('%s must be a lower-case host name (letters, digits and inner "-", no trailing dot) or an IPv4 address', $what));
        }

        return $host;
    }

    public static function user(string $user, string $what = 'Storage Box user'): string
    {
        if (preg_match(self::USER, $user) !== 1) {
            throw new InvalidArgumentException(sprintf('%s must be lower-case letters, digits, "_" or "-"', $what));
        }

        return $user;
    }

    /** @param mixed $port */
    public static function port($port, string $what = 'Storage Box port'): int
    {
        if (!is_int($port) || $port < 1 || $port > 65535) {
            throw new InvalidArgumentException(sprintf('%s must be between 1 and 65535', $what));
        }

        return $port;
    }

    /**
     * The repository base path on the Storage Box, without a trailing "/".
     * Besides the characters, the core's path rule (core-rules.json
     * repository_paths): no empty, "." or ".." component, and no component
     * named _archive or _escrow, where the archive repositories and the key
     * escrow live.
     */
    public static function path(string $path, string $what = 'Storage Box path'): string
    {
        $path = rtrim($path, '/');
        if (preg_match(self::PATH, $path) !== 1) {
            throw new InvalidArgumentException(sprintf('%s may hold only letters, digits, "_", ".", "/" and "-"', $what));
        }
        if (!CoreRules::plainRepositoryPath($path)) {
            throw new InvalidArgumentException(sprintf(
                '%s must not have an empty, "." or ".." part, or a part named %s',
                $what,
                implode(' or ', CoreRules::RESERVED_COMPONENTS)
            ));
        }

        return $path;
    }

    /** @param mixed $days archive.hold_days */
    public static function holdDays($days): int
    {
        if (!is_int($days) || $days < self::HOLD_DAYS_MIN || $days > self::HOLD_DAYS_MAX) {
            throw new InvalidArgumentException(sprintf('the hold period must be %d to %d days', self::HOLD_DAYS_MIN, self::HOLD_DAYS_MAX));
        }

        return $days;
    }

    /**
     * escrow.recipients: at most CoreRules::MAX_ESCROW_RECIPIENTS age
     * public keys, each as the core parses it, none twice.
     *
     * @param mixed $recipients
     * @return list<string>
     */
    public static function escrowRecipients($recipients): array
    {
        if (!is_array($recipients) || !array_is_list($recipients)) {
            throw new InvalidArgumentException('the escrow recipients must be a list');
        }
        if (count($recipients) > CoreRules::MAX_ESCROW_RECIPIENTS) {
            throw new InvalidArgumentException(sprintf('at most %d escrow recipients', CoreRules::MAX_ESCROW_RECIPIENTS));
        }
        foreach ($recipients as $i => $recipient) {
            if (!is_string($recipient) || !CoreRules::validAgeRecipient($recipient)) {
                // A pasted secret key must not be repeated in the message.
                throw new InvalidArgumentException(sprintf('escrow recipient %d is not an age public key (age1 and 58 more characters)', $i + 1));
            }
        }
        if (count(array_unique($recipients)) !== count($recipients)) {
            throw new InvalidArgumentException('an escrow recipient is listed twice');
        }

        return $recipients;
    }

    /**
     * The server-wide retention; `last` (keep the newest N snapshots
     * whatever their age) is optional and 0 when left out.
     *
     * @param mixed $retention
     * @return array{daily: int, weekly: int, monthly: int, last: int}
     */
    public static function retention($retention): array
    {
        $out = [];
        foreach (['daily', 'weekly', 'monthly', 'last'] as $key) {
            $value = is_array($retention) ? ($retention[$key] ?? ($key === 'last' ? 0 : null)) : null;
            if (!is_int($value) || $value < 0 || $value > self::RETENTION_LAST_MAX) {
                throw new InvalidArgumentException(sprintf('retention %s must be a whole number from 0 to %d', $key, self::RETENTION_LAST_MAX));
            }
            $out[$key] = $value;
        }
        if (array_sum($out) === 0) {
            throw new InvalidArgumentException('retention must keep at least one snapshot');
        }

        return $out;
    }

    public static function time(string $time): void
    {
        if (preg_match(self::TIME, $time) !== 1) {
            throw new InvalidArgumentException('backup time must be HH:MM (24-hour)');
        }
    }
}
