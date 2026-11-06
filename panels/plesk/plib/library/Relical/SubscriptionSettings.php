<?php

declare(strict_types=1);

namespace Noiz\Relical;

use InvalidArgumentException;

/**
 * The per-subscription settings file (design 4.6, levels 2 and 3):
 * `/etc/relical/subscriptions/<Plesk subscription id>.json`, the
 * administrator's overrides, locks and freeze (`admin`) and the client's
 * choices (`client`). Only SettingsStore writes it, as root.
 *
 *     {"format": "relical-subscription-settings", "version": 1, "id": "17",
 *      "name_at_write": "example.test", "rev": 7,
 *      "admin": {"mode", "age_days", "keep_flagged", "interval_hours",
 *                "backup_retention", "locks", "frozen"},
 *      "client": {"mode", "age_days", "interval_hours", "backup_last",
 *                 "single_copy_ack"},
 *      "updated": "...", "updated_by": "<login>"}
 *
 * A null value means "not set at this level". The per-domain switches are
 * not here but in DomainSettings, so they follow the domain when Plesk
 * moves it to another subscription.
 *
 * The screens send a whole section at a time (adminPayload(),
 * clientPayload()) with the `rev` the page was built from; a write from a
 * page that is out of date is refused (SettingsStore).
 */
final class SubscriptionSettings
{
    public const FORMAT = 'relical-subscription-settings';
    public const VERSION = 1;

    /** Who may change the client's section: the subscription's owner or its reseller, holding this permission. */
    public const PERMISSION = 'relical_archive_settings';

    /** What an administrator can lock against the client (`mode` and `age` separately). */
    public const LOCKS = ['mode', 'age', 'interval', 'copies', 'domain_off'];
    /** What the global `client_may` can allow (`mode` covers the mode with its age). */
    public const CLIENT_MAY = ['interval', 'mode', 'copies', 'domain_off'];
    public const MODES = ['copy', 'copy-delete'];
    public const INTERVALS = [6, 12, 24];
    public const AGE_MIN = 30;
    public const AGE_MAX = 36500;
    public const BACKUP_LAST_MAX = 10000;

    public const ADMIN_KEYS = ['mode', 'age_days', 'keep_flagged', 'interval_hours', 'backup_retention', 'locks', 'frozen'];
    public const CLIENT_KEYS = ['mode', 'age_days', 'interval_hours', 'backup_last', 'single_copy_ack'];
    private const KEYS = ['format', 'version', 'id', 'name_at_write', 'rev', 'admin', 'client', 'updated', 'updated_by'];

    /** The longest payload the screens send, in bytes. */
    public const PAYLOAD_MAX = 4096;

    private const ID = '/^[1-9][0-9]{0,9}$/D';
    private const LOGIN = '/^[A-Za-z0-9][A-Za-z0-9._@+-]{0,99}$/D';

    /** A Plesk subscription id, as the file is named. */
    public static function id(string $value): string
    {
        if (preg_match(self::ID, $value) !== 1) {
            throw new InvalidArgumentException('subscription id must be a whole number from 1, without leading zeros');
        }

        return $value;
    }

    /**
     * What a subscription without a file reads as: nothing set at either
     * level, rev 0.
     *
     * @return array<string, mixed>
     */
    public static function blank(string $id): array
    {
        return [
            'format' => self::FORMAT,
            'version' => self::VERSION,
            'id' => self::id($id),
            'name_at_write' => null,
            'rev' => 0,
            'admin' => [
                'mode' => null, 'age_days' => null, 'keep_flagged' => null, 'interval_hours' => null,
                'backup_retention' => null, 'locks' => [], 'frozen' => false,
            ],
            'client' => ['mode' => null, 'age_days' => null, 'interval_hours' => null, 'backup_last' => null, 'single_copy_ack' => null],
            'updated' => null,
            'updated_by' => null,
        ];
    }

    /**
     * Reads a stored file strictly; it must be the file of subscription $id.
     *
     * @return array<string, mixed>
     * @throws InvalidArgumentException naming what does not fit the contract
     */
    public static function decode(string $json, string $id): array
    {
        $f = StrictJson::fields(StrictJson::object($json, 'the subscription settings'), self::KEYS, 'the subscription settings');
        if ($f['format'] !== self::FORMAT || $f['version'] !== self::VERSION) {
            throw new InvalidArgumentException(sprintf('the subscription settings must be format %s version %d', self::FORMAT, self::VERSION));
        }
        if ($f['id'] !== self::id($id)) {
            throw new InvalidArgumentException(sprintf('the subscription settings are not those of subscription %s', $id));
        }
        $name = StrictJson::matching($f['name_at_write'], CoreRules::DOMAIN, 'name_at_write', 'a lower-case domain name');

        return [
            'format' => self::FORMAT,
            'version' => self::VERSION,
            'id' => $id,
            'name_at_write' => $name,
            'rev' => StrictJson::int($f['rev'], 1, PHP_INT_MAX, 'rev'),
            'admin' => self::admin($f['admin'], 'admin'),
            'client' => self::client($f['client'], 'client', false),
            'updated' => StrictJson::time($f['updated'], 'updated'),
            'updated_by' => self::login($f['updated_by'], 'updated_by'),
        ];
    }

    /** One line of ASCII JSON, as the file is written. */
    public static function encode(array $doc): string
    {
        return json_encode($doc, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n";
    }

    /**
     * An administrator's payload: `{"rev": N, "admin": {<every admin key>}}`.
     *
     * @return array{rev: int, admin: array<string, mixed>}
     */
    public static function adminPayload(string $json): array
    {
        $f = StrictJson::fields(StrictJson::object(self::payloadText($json), 'the settings'), ['rev', 'admin'], 'the settings');

        return ['rev' => self::rev($f['rev']), 'admin' => self::admin($f['admin'], 'admin')];
    }

    /**
     * A client's payload: `{"rev": N, "client": {<every client key>}}`,
     * where `single_copy_ack` is the tick (true or false); the time and
     * login of the tick are added as root.
     *
     * @return array{rev: int, client: array<string, mixed>}
     */
    public static function clientPayload(string $json): array
    {
        $f = StrictJson::fields(StrictJson::object(self::payloadText($json), 'the settings'), ['rev', 'client'], 'the settings');

        return ['rev' => self::rev($f['rev']), 'client' => self::client($f['client'], 'client', true)];
    }

    /**
     * The payload as it may cross mod_wrapper: printable ASCII (anything
     * else is written as a JSON \u escape) of at most PAYLOAD_MAX bytes.
     */
    public static function payloadText(string $json): string
    {
        if ($json === '' || strlen($json) > self::PAYLOAD_MAX || preg_match('/^[\x20-\x7e]+$/D', $json) !== 1) {
            throw new InvalidArgumentException(sprintf('the settings must be JSON of at most %d bytes of printable ASCII', self::PAYLOAD_MAX));
        }
        if ($json[0] !== '{') {
            throw new InvalidArgumentException('the settings must be a JSON object');
        }

        return $json;
    }

    /** @return array<string, mixed> the administrator section of $doc replaced */
    public static function withAdmin(array $doc, array $admin, string $name, string $actor, string $now): array
    {
        return self::written($doc, ['admin' => $admin], $name, $actor, $now);
    }

    /**
     * The client's section of $doc replaced by the payload's, after the
     * checks a client's change needs (as root, against the global limits
     * and the administrator's locks). Only values the client changes are
     * checked: a stored value that a later limit no longer allows stays
     * (the resolution ignores it, design 4.6) and does not block the rest.
     *
     * What the client may choose is EffectiveSettings::clientMay(), the
     * rule the resolution itself uses.
     *
     * @param array<string, mixed>                                                                                $doc
     * @param array<string, mixed>                                                                                $client  from clientPayload()
     * @param array{client_may: list<string>, client_intervals: list<int>, client_min_age_days: int, backup_last_max: int} $limits
     * @return array<string, mixed>
     * @throws InvalidArgumentException naming the first choice that is refused
     */
    public static function withClient(array $doc, array $client, EffectiveSettings $effective, array $limits, string $name, string $actor, string $now): array
    {
        $old = $doc['client'];
        $new = $client;
        $new['single_copy_ack'] = $client['single_copy_ack'] === true
            ? ($old['single_copy_ack'] ?? ['at' => $now, 'by' => $actor])
            : null;

        $locks = $doc['admin']['locks'];
        $may = static fn (string $what): bool => $effective->clientMay($what, $locks);
        $changed = static fn (string ...$keys): bool => array_filter($keys, static fn (string $k): bool => $old[$k] !== $new[$k]) !== [];

        if ($changed('mode', 'single_copy_ack') && !$may('mode')) {
            throw new InvalidArgumentException('whether mail is removed from the mailboxes is set by your provider');
        }
        if ($changed('age_days') && !$may('age')) {
            throw new InvalidArgumentException('the age from which mail is removed is set by your provider');
        }
        if ($changed('interval_hours') && (!$may('interval') || $limits['client_intervals'] === [])) {
            throw new InvalidArgumentException('how often mail is archived is set by your provider');
        }
        if ($changed('backup_last') && !$may('copies')) {
            throw new InvalidArgumentException('the number of backup copies is set by your provider');
        }
        if ($changed('interval_hours') && $new['interval_hours'] !== null && !in_array($new['interval_hours'], $limits['client_intervals'], true)) {
            throw new InvalidArgumentException(sprintf('mail can be archived every %s hours', implode(' or ', $limits['client_intervals'])));
        }
        if ($changed('age_days') && $new['age_days'] !== null && $new['age_days'] < $limits['client_min_age_days']) {
            throw new InvalidArgumentException(sprintf('mail can be removed from the mailboxes when it is at least %d days old', $limits['client_min_age_days']));
        }
        if ($changed('backup_last') && $new['backup_last'] !== null && $new['backup_last'] > $limits['backup_last_max']) {
            throw new InvalidArgumentException(sprintf('you can keep at most %d backup copies', $limits['backup_last_max']));
        }
        if ($changed('mode', 'single_copy_ack') && $new['mode'] === 'copy-delete' && $new['single_copy_ack'] === null) {
            throw new InvalidArgumentException('removing mail from the mailboxes needs the tick that it is then kept only in the archive');
        }

        return self::written($doc, ['client' => $new], $name, $actor, $now);
    }

    /**
     * @param array<string, mixed> $doc
     * @param array<string, mixed> $sections
     * @return array<string, mixed>
     */
    private static function written(array $doc, array $sections, string $name, string $actor, string $now): array
    {
        $out = array_replace($doc, $sections, [
            'name_at_write' => $name,
            'rev' => $doc['rev'] + 1,
            'updated' => $now,
            'updated_by' => $actor,
        ]);
        // The file is decoded as strictly as it is read back.
        self::decode(self::encode($out), $doc['id']);

        return $out;
    }

    /** @return array<string, mixed> */
    private static function admin(mixed $value, string $where): array
    {
        $f = StrictJson::fields($value, self::ADMIN_KEYS, $where);
        $retention = null;
        if ($f['backup_retention'] !== null) {
            $r = StrictJson::fields($f['backup_retention'], ['daily', 'weekly', 'monthly', 'last'], $where . '.backup_retention');
            $retention = [];
            foreach ($r as $key => $count) {
                $retention[$key] = StrictJson::int($count, 0, self::BACKUP_LAST_MAX, $where . '.backup_retention.' . $key);
            }
            if (array_sum($retention) === 0) {
                throw new InvalidArgumentException(sprintf('%s.backup_retention must keep at least one snapshot', $where));
            }
        }

        return [
            'mode' => self::nullable($f['mode'], static fn ($v) => StrictJson::oneOf($v, self::MODES, $where . '.mode')),
            'age_days' => self::nullable($f['age_days'], static fn ($v) => StrictJson::int($v, self::AGE_MIN, self::AGE_MAX, $where . '.age_days')),
            'keep_flagged' => self::nullable($f['keep_flagged'], static fn ($v) => StrictJson::bool($v, $where . '.keep_flagged')),
            'interval_hours' => self::nullable($f['interval_hours'], static fn ($v) => StrictJson::oneOf($v, self::INTERVALS, $where . '.interval_hours')),
            'backup_retention' => $retention,
            'locks' => StrictJson::subset($f['locks'], self::LOCKS, $where . '.locks'),
            'frozen' => StrictJson::bool($f['frozen'], $where . '.frozen'),
        ];
    }

    /**
     * @param bool $payload true for a payload (the tick is true or false),
     *                      false for the file (null or {at, by})
     * @return array<string, mixed>
     */
    private static function client(mixed $value, string $where, bool $payload): array
    {
        $f = StrictJson::fields($value, self::CLIENT_KEYS, $where);
        if ($payload) {
            $ack = StrictJson::bool($f['single_copy_ack'], $where . '.single_copy_ack');
        } else {
            $ack = self::nullable($f['single_copy_ack'], static function ($v) use ($where): array {
                $a = StrictJson::fields($v, ['at', 'by'], $where . '.single_copy_ack');

                return ['at' => StrictJson::time($a['at'], $where . '.single_copy_ack.at'), 'by' => self::login($a['by'], $where . '.single_copy_ack.by')];
            });
        }

        return [
            'mode' => self::nullable($f['mode'], static fn ($v) => StrictJson::oneOf($v, self::MODES, $where . '.mode')),
            'age_days' => self::nullable($f['age_days'], static fn ($v) => StrictJson::int($v, self::AGE_MIN, self::AGE_MAX, $where . '.age_days')),
            'interval_hours' => self::nullable($f['interval_hours'], static fn ($v) => StrictJson::oneOf($v, self::INTERVALS, $where . '.interval_hours')),
            'backup_last' => self::nullable($f['backup_last'], static fn ($v) => StrictJson::int($v, 0, self::BACKUP_LAST_MAX, $where . '.backup_last')),
            'single_copy_ack' => $ack,
        ];
    }

    private static function rev(mixed $value): int
    {
        return StrictJson::int($value, 0, PHP_INT_MAX, 'rev');
    }

    private static function login(mixed $value, string $where): string
    {
        return StrictJson::matching($value, self::LOGIN, $where, 'a panel login');
    }

    private static function nullable(mixed $value, callable $read): mixed
    {
        return $value === null ? null : $read($value);
    }
}
