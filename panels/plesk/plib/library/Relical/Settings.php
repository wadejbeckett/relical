<?php

declare(strict_types=1);

namespace Noiz\Relical;

/**
 * Typed getters over the extension's pm_Settings values, with defaults.
 *
 * Only non-secret values live here. The Storage Box key, the pinned host
 * key and the repository keys are files under /etc/relical (see Paths).
 */
final class Settings
{
    public const SCOPE = 'scope';
    public const SFTP_HOST = 'sftp_host';
    public const SFTP_PORT = 'sftp_port';
    public const SFTP_USER = 'sftp_user';
    public const SFTP_PATH = 'sftp_path';
    public const RETENTION_DAILY = 'retention_daily';
    public const RETENTION_WEEKLY = 'retention_weekly';
    public const RETENTION_MONTHLY = 'retention_monthly';
    public const BACKUP_TIME = 'backup_time';
    public const LIMIT_UPLOAD_KIB = 'limit_upload_kib';

    /** Email archiving, global defaults (design 4.6, level 1). */
    public const ARCHIVE_INTERVAL_HOURS = 'archive_interval_hours';
    public const ARCHIVE_MODE = 'archive_mode';
    public const ARCHIVE_AGE_DAYS = 'archive_age_days';
    public const ARCHIVE_KEEP_FLAGGED = 'archive_keep_flagged';
    /** The global limits of what a client may choose for its subscription (design 4.6, level 1). */
    public const CLIENT_MAY = 'client_may';
    public const CLIENT_INTERVALS = 'client_intervals';
    public const CLIENT_MIN_AGE_DAYS = 'client_min_age_days';
    public const BACKUP_LAST_MAX = 'backup_last_max';
    /** Rendered into config.json: archive.hold_days, archive.auto_purge, escrow.recipients. */
    public const ARCHIVE_HOLD_DAYS = 'archive_hold_days';
    public const ARCHIVE_AUTO_PURGE = 'archive_auto_purge';
    public const ESCROW_RECIPIENTS = 'escrow_recipients';

    /**
     * How an empty list is stored (client_may with nothing allowed): Plesk
     * may hand back an empty value as unset, which would read as the
     * default and allow the client more than the administrator chose.
     */
    public const NONE = 'none';

    /**
     * 20 MiB/s: the first run copies everything (about 3 TiB on a large
     * server), so it should not fill the uplink unless asked to.
     */
    public const DEFAULT_LIMIT_UPLOAD_KIB = 20480;

    /** Every setting, in the order the settings form shows them. */
    public const KEYS = [
        self::SCOPE, self::SFTP_HOST, self::SFTP_PORT, self::SFTP_USER, self::SFTP_PATH,
        self::RETENTION_DAILY, self::RETENTION_WEEKLY, self::RETENTION_MONTHLY,
        self::BACKUP_TIME, self::LIMIT_UPLOAD_KIB,
    ];

    /** The email archiving section of the settings page, in the order it shows them. */
    public const ARCHIVE_KEYS = [
        self::ARCHIVE_INTERVAL_HOURS, self::ARCHIVE_MODE, self::ARCHIVE_AGE_DAYS, self::ARCHIVE_KEEP_FLAGGED,
        self::CLIENT_MAY, self::CLIENT_INTERVALS, self::CLIENT_MIN_AGE_DAYS, self::BACKUP_LAST_MAX,
        self::ARCHIVE_HOLD_DAYS, self::ARCHIVE_AUTO_PURGE, self::ESCROW_RECIPIENTS,
    ];

    /** The defaults of the email archiving section (design 4.6). */
    public const ARCHIVE_DEFAULTS = [
        self::ARCHIVE_INTERVAL_HOURS => '24',
        self::ARCHIVE_MODE => 'copy',
        self::ARCHIVE_AGE_DAYS => '365',
        self::ARCHIVE_KEEP_FLAGGED => '1',
        self::CLIENT_MAY => 'interval,mode,copies',
        self::CLIENT_INTERVALS => '24,12,6',
        self::CLIENT_MIN_AGE_DAYS => '90',
        self::BACKUP_LAST_MAX => '60',
        self::ARCHIVE_HOLD_DAYS => '365',
        self::ARCHIVE_AUTO_PURGE => '0',
        self::ESCROW_RECIPIENTS => '',
    ];

    /** The mirror of every setting, /etc/relical/panel-settings.json (it survives an uninstall). */
    public const MIRROR_FORMAT = 'relical-panel-settings';
    public const MIRROR_VERSION = 1;

    /** @var callable(string, ?string): ?string */
    private $get;

    /**
     * @param callable(string, ?string): ?string $get reads one setting
     */
    public function __construct(callable $get)
    {
        $this->get = $get;
    }

    /**
     * Checks the values from the settings form, field by field, with the
     * rules the configuration is rendered with (ConfigWriter).
     *
     * @param array<string, mixed> $values setting name => submitted value
     * @return array<string, string> setting name => what is wrong with it; empty when all is well
     */
    public static function errors(array $values): array
    {
        $settings = self::fromValues($values);
        $input = $settings->configInput();
        $checks = [
            self::SCOPE => static function () use ($settings): void {
                if (!Coverage::isValidScope($settings->scope())) {
                    throw new \InvalidArgumentException('choose which subscriptions are backed up');
                }
            },
            self::SFTP_HOST => static fn () => ConfigWriter::host($input['sftp_host']),
            self::SFTP_PORT => static fn () => ConfigWriter::port($input['sftp_port']),
            self::SFTP_USER => static fn () => ConfigWriter::user($input['sftp_user']),
            self::SFTP_PATH => static fn () => ConfigWriter::path($input['sftp_path']),
            self::RETENTION_DAILY => static fn () => ConfigWriter::retention($input['retention']),
            self::BACKUP_TIME => static fn () => ConfigWriter::time($input['backup_time']),
            self::LIMIT_UPLOAD_KIB => static function () use ($input): void {
                if ($input['limit_upload_kib'] < 0) {
                    throw new \InvalidArgumentException('upload limit must be a whole number of KiB/s, 0 for no limit');
                }
            },
        ];
        $errors = [];
        foreach ($checks as $key => $check) {
            try {
                $check();
            } catch (\InvalidArgumentException $e) {
                $errors[$key] = $e->getMessage();
            }
        }
        if (isset($errors[self::RETENTION_DAILY])) {
            // One message for the three retention fields, on the field it names.
            $message = $errors[self::RETENTION_DAILY];
            unset($errors[self::RETENTION_DAILY]);
            $field = str_contains($message, 'weekly') ? self::RETENTION_WEEKLY : (str_contains($message, 'monthly') ? self::RETENTION_MONTHLY : self::RETENTION_DAILY);
            $errors[$field] = $message;
        }
        if ($errors === []) {
            try {
                ConfigWriter::render($input, 'localhost');
            } catch (\InvalidArgumentException $e) {
                $errors[self::SFTP_HOST] = $e->getMessage();
            }
        }

        return $errors;
    }

    /**
     * The submitted values as they are stored, once errors() found nothing:
     * an empty number takes its default and the host is lower-cased.
     *
     * @param array<string, mixed> $values setting name => submitted value
     * @return array<string, string> setting name => value to store, for every KEYS entry
     * @throws \InvalidArgumentException with the first error when a value is not valid
     */
    public static function validated(array $values): array
    {
        $errors = self::errors($values);
        if ($errors !== []) {
            throw new \InvalidArgumentException((string) reset($errors));
        }
        $settings = self::fromValues($values);
        $input = $settings->configInput();

        return [
            self::SCOPE => $settings->scope(),
            self::SFTP_HOST => $input['sftp_host'],
            self::SFTP_PORT => (string) $input['sftp_port'],
            self::SFTP_USER => $input['sftp_user'],
            self::SFTP_PATH => ConfigWriter::path($input['sftp_path']),
            self::RETENTION_DAILY => (string) $input['retention']['daily'],
            self::RETENTION_WEEKLY => (string) $input['retention']['weekly'],
            self::RETENTION_MONTHLY => (string) $input['retention']['monthly'],
            self::BACKUP_TIME => $input['backup_time'],
            self::LIMIT_UPLOAD_KIB => (string) $input['limit_upload_kib'],
        ];
    }

    /** @param array<string, mixed> $values */
    private static function fromValues(array $values): self
    {
        $raw = [];
        foreach (self::KEYS as $key) {
            $value = $values[$key] ?? '';
            // Anything but a plain value reads as a control character, which every rule refuses.
            $raw[$key] = is_scalar($value) ? trim((string) $value) : "\x01";
        }
        $raw[self::SFTP_HOST] = strtolower($raw[self::SFTP_HOST]);

        return new self(static fn (string $name, ?string $default): ?string => $raw[$name] ?? $default);
    }

    public static function fromPlesk(): self
    {
        return new self(static fn (string $name, ?string $default): ?string => \pm_Settings::get($name, $default));
    }

    public function scope(): string
    {
        return $this->string(self::SCOPE, Coverage::SCOPE_ALL);
    }

    public function sftpHost(): string
    {
        return $this->string(self::SFTP_HOST, '');
    }

    public function sftpPort(): int
    {
        return $this->int(self::SFTP_PORT, 23);
    }

    public function sftpUser(): string
    {
        return $this->string(self::SFTP_USER, '');
    }

    public function sftpPath(): string
    {
        return $this->stringOrDefault(self::SFTP_PATH, 'relical');
    }

    /** @return array{daily: int, weekly: int, monthly: int} */
    public function retention(): array
    {
        return [
            'daily' => $this->int(self::RETENTION_DAILY, 14),
            'weekly' => $this->int(self::RETENTION_WEEKLY, 8),
            'monthly' => $this->int(self::RETENTION_MONTHLY, 12),
        ];
    }

    /** Local time of the nightly backup, HH:MM (used for the timer). */
    public function backupTime(): string
    {
        return $this->stringOrDefault(self::BACKUP_TIME, '01:00');
    }

    /** Upload limit in KiB/s; 0 means no limit, blank the default. */
    public function limitUploadKib(): int
    {
        return $this->int(self::LIMIT_UPLOAD_KIB, self::DEFAULT_LIMIT_UPLOAD_KIB);
    }

    /**
     * The global limits a client's choices are checked against (design
     * 4.6): what it may change (`client_may`), the intervals it may pick,
     * the youngest age from which mail may be removed and the most backup
     * copies. Unset values take the defaults of 4.6; a stored value that
     * cannot be read allows the client nothing (no change, no interval,
     * the oldest age, no copies), never more than it was given.
     *
     * @return array{client_may: list<string>, client_intervals: list<int>, client_min_age_days: int, backup_last_max: int}
     */
    public function clientLimits(): array
    {
        return [
            'client_may' => $this->archiveValue(self::CLIENT_MAY, []),
            'client_intervals' => $this->archiveValue(self::CLIENT_INTERVALS, []),
            'client_min_age_days' => $this->archiveValue(self::CLIENT_MIN_AGE_DAYS, SubscriptionSettings::AGE_MAX),
            'backup_last_max' => $this->archiveValue(self::BACKUP_LAST_MAX, 0),
        ];
    }

    /**
     * The global defaults of email archiving (design 4.6, level 1), as
     * EffectiveSettings takes them. A stored value that cannot be read
     * takes the value that removes the least mail: copy only, the oldest
     * age, flagged messages kept; the interval reads as 24 hours.
     *
     * @return array{mode: string, age_days: int, interval_hours: int, keep_flagged: bool}
     */
    public function archiveDefaults(): array
    {
        return [
            'mode' => $this->archiveMode(),
            'age_days' => $this->archiveValue(self::ARCHIVE_AGE_DAYS, SubscriptionSettings::AGE_MAX),
            'interval_hours' => $this->archiveValue(self::ARCHIVE_INTERVAL_HOURS, 24),
            'keep_flagged' => $this->archiveValue(self::ARCHIVE_KEEP_FLAGGED, true),
        ];
    }

    public function archiveMode(): string
    {
        return $this->archiveValue(self::ARCHIVE_MODE, 'copy');
    }

    /** archive.hold_days; -1, which the configuration refuses, when the stored value cannot be read. */
    public function archiveHoldDays(): int
    {
        return $this->archiveValue(self::ARCHIVE_HOLD_DAYS, -1);
    }

    /** archive.auto_purge; off when the stored value cannot be read. */
    public function archiveAutoPurge(): bool
    {
        return $this->archiveValue(self::ARCHIVE_AUTO_PURGE, false);
    }

    /**
     * escrow.recipients, one per stored line. Not checked here: the
     * configuration refuses a line that is not an age public key, so a bad
     * stored value stops the configuration from being written.
     *
     * @return list<string>
     */
    public function escrowRecipients(): array
    {
        return self::lines((string) (($this->get)(self::ESCROW_RECIPIENTS, null) ?? ''));
    }

    /**
     * Checks the values from the email archiving section of the settings
     * form, field by field. A blank field takes its default; copy and
     * delete as the default mode needs an escrow recipient.
     *
     * @param array<string, mixed> $values setting name => submitted value (a list for the check boxes)
     * @return array<string, string> setting name => what is wrong with it; empty when all is well
     */
    public static function archiveErrors(array $values): array
    {
        $form = self::archiveForm($values);
        $errors = [];
        foreach ($form as $key => $value) {
            try {
                self::archiveRead($key, $value);
            } catch (\InvalidArgumentException $e) {
                $errors[$key] = $e->getMessage();
            }
        }
        if (!isset($errors[self::ARCHIVE_MODE]) && !isset($errors[self::ESCROW_RECIPIENTS])
            && $form[self::ARCHIVE_MODE] === 'copy-delete' && $form[self::ESCROW_RECIPIENTS] === '') {
            $errors[self::ARCHIVE_MODE] = 'copy and delete can be the default only once an escrow recipient is set below, so the archive keys are kept off this server';
        }

        return $errors;
    }

    /**
     * The submitted email archiving values as they are stored, once
     * archiveErrors() found nothing: lists in a fixed order, an empty
     * `client_may` as NONE, the recipients one per line.
     *
     * @param array<string, mixed> $values
     * @return array<string, string> setting name => value to store, for every ARCHIVE_KEYS entry
     * @throws \InvalidArgumentException with the first error when a value is not valid
     */
    public static function archiveValidated(array $values): array
    {
        $errors = self::archiveErrors($values);
        if ($errors !== []) {
            throw new \InvalidArgumentException((string) reset($errors));
        }

        return self::archiveForm($values);
    }

    /**
     * Every setting stored now, for /etc/relical/panel-settings.json:
     * `{"format": "relical-panel-settings", "version": 1, "written":
     * "<time>", "settings": {<name>: <stored value>}}`, with only the
     * settings that are set. None of them is a secret.
     *
     * @return array{format: string, version: int, written: string, settings: object}
     */
    public function mirror(string $now): array
    {
        $settings = [];
        foreach (array_merge(self::KEYS, self::ARCHIVE_KEYS) as $key) {
            $value = ($this->get)($key, null);
            if ($value !== null) {
                $settings[$key] = (string) $value;
            }
        }

        return ['format' => self::MIRROR_FORMAT, 'version' => self::MIRROR_VERSION, 'written' => $now, 'settings' => (object) $settings];
    }

    public function mirrorJson(string $now): string
    {
        return json_encode($this->mirror($now), JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n";
    }

    /**
     * Reads a mirror back (the settings to restore after a reinstall).
     *
     * @return array<string, string> setting name => stored value
     * @throws \InvalidArgumentException naming what does not fit
     */
    public static function decodeMirror(string $json): array
    {
        $f = StrictJson::fields(StrictJson::object($json, 'the settings mirror'), ['format', 'version', 'written', 'settings'], 'the settings mirror');
        if ($f['format'] !== self::MIRROR_FORMAT || $f['version'] !== self::MIRROR_VERSION) {
            throw new \InvalidArgumentException(sprintf('the settings mirror must be format %s version %d', self::MIRROR_FORMAT, self::MIRROR_VERSION));
        }
        StrictJson::time($f['written'], 'written');
        if (!$f['settings'] instanceof \stdClass) {
            throw new \InvalidArgumentException('the settings mirror\'s settings must be an object');
        }
        $out = [];
        $known = array_merge(self::KEYS, self::ARCHIVE_KEYS);
        foreach (get_object_vars($f['settings']) as $key => $value) {
            $key = (string) $key;
            if (!in_array($key, $known, true)) {
                throw new \InvalidArgumentException(sprintf('the settings mirror has the unknown setting "%s"', preg_replace('/[^\x20-\x7e]/', '?', $key)));
            }
            if (!is_string($value) || strlen($value) > 5000 || preg_match('/[^\x20-\x7e\n]/', $value) === 1) {
                throw new \InvalidArgumentException(sprintf('the settings mirror\'s %s must be printable ASCII text', $key));
            }
            $out[$key] = $value;
        }

        return $out;
    }

    /**
     * The archive form's values as they would be stored: trimmed, a blank
     * field as its default, check-box lists in a fixed order.
     *
     * @param array<string, mixed> $values
     * @return array<string, string>
     */
    private static function archiveForm(array $values): array
    {
        $out = [];
        foreach (self::ARCHIVE_KEYS as $key) {
            $value = $values[$key] ?? null;
            if ($key === self::CLIENT_MAY || $key === self::CLIENT_INTERVALS) {
                $out[$key] = self::formList($key, $value);
                continue;
            }
            if ($key === self::ESCROW_RECIPIENTS) {
                $out[$key] = is_scalar($value) || $value === null ? implode("\n", self::lines((string) $value)) : "\x01";
                continue;
            }
            // Anything but a plain value reads as a control character, which every rule refuses.
            $value = $value === null ? '' : (is_scalar($value) ? trim((string) $value) : "\x01");
            $out[$key] = $value === '' ? self::ARCHIVE_DEFAULTS[$key] : $value;
        }

        return $out;
    }

    /** A check-box list (or a comma list) in the order of its allowed values; nothing ticked is NONE for client_may. */
    private static function formList(string $key, mixed $value): string
    {
        if ($value === null || $value === '') {
            return $key === self::CLIENT_MAY ? self::NONE : '';
        }
        $items = is_array($value) ? $value : (is_scalar($value) ? explode(',', (string) $value) : ["\x01"]);
        $have = [];
        foreach ($items as $item) {
            $have[] = is_scalar($item) ? trim((string) $item) : "\x01";
        }
        $allowed = $key === self::CLIENT_MAY ? SubscriptionSettings::CLIENT_MAY : ['24', '12', '6'];
        $known = array_values(array_filter($allowed, static fn (string $a): bool => in_array($a, $have, true)));
        $unknown = array_values(array_diff($have, $allowed));
        if ($known === [] && $unknown === [] && $key === self::CLIENT_MAY) {
            return self::NONE;
        }

        // Unknown items stay at the end, so the check refuses them.
        return implode(',', array_merge($known, $unknown));
    }

    /**
     * One stored email archiving value read by its rule.
     *
     * @throws \InvalidArgumentException with what is wrong
     */
    private static function archiveRead(string $key, string $value): mixed
    {
        $number = static function (int $min, int $max, string $message) use ($value): int {
            if (preg_match('/^[0-9]{1,9}$/D', $value) !== 1 || (int) $value < $min || (int) $value > $max) {
                throw new \InvalidArgumentException($message);
            }

            return (int) $value;
        };
        $bool = static function (string $message) use ($value): bool {
            if ($value !== '0' && $value !== '1') {
                throw new \InvalidArgumentException($message);
            }

            return $value === '1';
        };
        $list = static function (array $allowed, string $message) use ($value): array {
            $items = $value === '' ? [] : explode(',', $value);
            if (count(array_unique($items)) !== count($items) || array_diff($items, $allowed) !== []) {
                throw new \InvalidArgumentException($message);
            }

            return $items;
        };
        $ages = sprintf('%d to %s days', SubscriptionSettings::AGE_MIN, number_format(SubscriptionSettings::AGE_MAX));

        switch ($key) {
            case self::ARCHIVE_INTERVAL_HOURS:
                if (!in_array($value, ['6', '12', '24'], true)) {
                    throw new \InvalidArgumentException('mail is archived every 6, 12 or 24 hours');
                }

                return (int) $value;
            case self::ARCHIVE_MODE:
                if (!in_array($value, SubscriptionSettings::MODES, true)) {
                    throw new \InvalidArgumentException('choose whether mail is only copied or copied and then removed from the mailboxes');
                }

                return $value;
            case self::ARCHIVE_AGE_DAYS:
                return $number(SubscriptionSettings::AGE_MIN, SubscriptionSettings::AGE_MAX, 'the age must be ' . $ages);
            case self::ARCHIVE_KEEP_FLAGGED:
                return $bool('keeping flagged messages must be on or off');
            case self::CLIENT_MAY:
                return $value === self::NONE ? [] : $list(SubscriptionSettings::CLIENT_MAY, 'choose what clients may change from the list');
            case self::CLIENT_INTERVALS:
                $intervals = array_map('intval', $list(['6', '12', '24'], 'clients may choose from 6, 12 and 24 hours'));
                if ($intervals === []) {
                    throw new \InvalidArgumentException('offer clients at least one interval');
                }

                return $intervals;
            case self::CLIENT_MIN_AGE_DAYS:
                return $number(SubscriptionSettings::AGE_MIN, SubscriptionSettings::AGE_MAX, 'the minimum age must be ' . $ages);
            case self::BACKUP_LAST_MAX:
                return $number(0, SubscriptionSettings::BACKUP_LAST_MAX, sprintf('the most backup copies must be a whole number from 0 to %s', number_format(SubscriptionSettings::BACKUP_LAST_MAX)));
            case self::ARCHIVE_HOLD_DAYS:
                return $number(ConfigWriter::HOLD_DAYS_MIN, ConfigWriter::HOLD_DAYS_MAX, sprintf('the hold period must be %d to %s days', ConfigWriter::HOLD_DAYS_MIN, number_format(ConfigWriter::HOLD_DAYS_MAX)));
            case self::ARCHIVE_AUTO_PURGE:
                return $bool('automatic purge must be on or off');
            case self::ESCROW_RECIPIENTS:
                if (preg_match('/[^\x20-\x7e\n]/', $value) === 1) {
                    throw new \InvalidArgumentException('escrow recipients are age public keys, one per line (age1 and 58 more characters)');
                }

                return ConfigWriter::escrowRecipients(self::lines($value));
        }

        throw new \InvalidArgumentException(sprintf('"%s" is not an email archiving setting', $key));
    }

    /**
     * A stored email archiving value; unset or blank takes its default,
     * one that cannot be read takes $unreadable.
     */
    private function archiveValue(string $key, mixed $unreadable): mixed
    {
        $value = ($this->get)($key, null);
        $value = $value === null ? '' : trim((string) $value);
        $isList = $key === self::CLIENT_MAY || $key === self::CLIENT_INTERVALS;
        if ($value === '' && !$isList) {
            $value = self::ARCHIVE_DEFAULTS[$key];
        } elseif ($value === '' && ($this->get)($key, null) === null) {
            // Unset; a stored empty list allows nothing.
            $value = self::ARCHIVE_DEFAULTS[$key];
        }
        try {
            return self::archiveRead($key, $value);
        } catch (\InvalidArgumentException $e) {
            return $unreadable;
        }
    }

    /** @return list<string> the non-blank lines, trimmed */
    private static function lines(string $text): array
    {
        return array_values(array_filter(array_map('trim', preg_split('/\r\n|\n|\r/', $text) ?: []), static fn (string $l): bool => $l !== ''));
    }

    /**
     * The values ConfigWriter renders the core configuration from.
     *
     * @return array<string, mixed>
     */
    public function configInput(): array
    {
        return [
            'sftp_host' => $this->sftpHost(),
            'sftp_port' => $this->sftpPort(),
            'sftp_user' => $this->sftpUser(),
            'sftp_path' => $this->sftpPath(),
            'retention' => $this->retention(),
            'backup_time' => $this->backupTime(),
            'limit_upload_kib' => $this->limitUploadKib(),
            'archive_hold_days' => $this->archiveHoldDays(),
            'archive_auto_purge' => $this->archiveAutoPurge(),
            'escrow_recipients' => $this->escrowRecipients(),
        ];
    }

    private function string(string $name, string $default): string
    {
        $value = ($this->get)($name, $default);

        return $value === null ? $default : trim((string) $value);
    }

    /**
     * Like string(), but a blank value also takes the default, as a blank
     * number does (int()). For fields whose default is a sensible answer to
     * leaving them empty: the path and the backup time.
     */
    private function stringOrDefault(string $name, string $default): string
    {
        $value = $this->string($name, $default);

        return $value === '' ? $default : $value;
    }

    /**
     * A stored value that is not a whole number reads as -1, which every
     * validator refuses, instead of silently becoming 0.
     */
    private function int(string $name, int $default): int
    {
        $value = ($this->get)($name, null);
        if ($value === null || trim((string) $value) === '') {
            return $default;
        }
        $value = trim((string) $value);

        return preg_match('/^[0-9]{1,9}$/D', $value) === 1 ? (int) $value : -1;
    }
}
