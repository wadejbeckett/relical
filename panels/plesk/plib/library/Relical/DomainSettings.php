<?php

declare(strict_types=1);

namespace Noiz\Relical;

use InvalidArgumentException;

/**
 * The per-domain record (design 4.6): `/etc/relical/domains/<domain
 * GUID>.json`, the administrator's switch (`admin.archive`), the client's
 * switch-off (`client.off`) and the control interface's flags (`api`).
 * Keyed by the GUID, so it stays with the domain wherever Plesk moves it.
 * Only SettingsStore writes it, as root.
 *
 *     {"format": "relical-domain-settings", "version": 1, "guid": "...",
 *      "domain_id": "23", "name_at_write": "shop.example.test",
 *      "subscription_id_at_write": "17", "account_id": "5", "rev": 3,
 *      "admin": {"archive": "auto|on|off"}, "client": {"off": false},
 *      "api": {"archive": "none|on|ended", "frozen": false,
 *              "since": null|"<time>", "last_request": null|"<request id>"},
 *      "updated": "...", "updated_by": "<login>"}
 *
 * A record applies only while the domain's current owner account is its
 * `account_id` (applies()); every write sets `account_id` to the current
 * owner. `domain_id`, `name_at_write` and `subscription_id_at_write` are
 * informational.
 */
final class DomainSettings
{
    public const FORMAT = 'relical-domain-settings';
    public const VERSION = 1;

    public const ADMIN_ARCHIVE = ['auto', 'on', 'off'];
    public const API_ARCHIVE = ['none', 'on', 'ended'];

    /** The GUID rule of the inventory (contract 4.2), which also keeps the file name plain. */
    private const GUID = '/^[0-9a-f][0-9a-f-]{7,63}$/D';
    private const ID = '/^[1-9][0-9]{0,9}$/D';
    private const LOGIN = '/^[A-Za-z0-9][A-Za-z0-9._@+-]{0,99}$/D';
    /** The control interface's request_id (contract 7b.2). */
    private const REQUEST_ID = '/^[A-Za-z0-9][A-Za-z0-9._:-]{0,127}$/D';
    private const KEYS = [
        'format', 'version', 'guid', 'domain_id', 'name_at_write', 'subscription_id_at_write', 'account_id', 'rev',
        'admin', 'client', 'api', 'updated', 'updated_by',
    ];

    public static function guid(string $value): string
    {
        if (preg_match(self::GUID, $value) !== 1) {
            throw new InvalidArgumentException('domain GUID must be lower-case hexadecimal digits and "-"');
        }

        return $value;
    }

    /**
     * What a domain without a record reads as: automatic, not switched off,
     * never called by the control interface, not frozen.
     *
     * @return array<string, mixed>
     */
    public static function blank(string $guid): array
    {
        return [
            'format' => self::FORMAT,
            'version' => self::VERSION,
            'guid' => self::guid($guid),
            'domain_id' => null,
            'name_at_write' => null,
            'subscription_id_at_write' => null,
            'account_id' => null,
            'rev' => 0,
            'admin' => ['archive' => 'auto'],
            'client' => ['off' => false],
            'api' => ['archive' => 'none', 'frozen' => false, 'since' => null, 'last_request' => null],
            'updated' => null,
            'updated_by' => null,
        ];
    }

    /**
     * Whether $record applies to the domain now owned by account
     * $accountId: a missing record (rev 0) reads as automatic under any
     * account; a written one only under the account it was written for.
     *
     * @param array<string, mixed> $record
     */
    public static function applies(array $record, string $accountId): bool
    {
        return $record['rev'] === 0 || $record['account_id'] === $accountId;
    }

    /**
     * @return array<string, mixed>
     * @throws InvalidArgumentException naming what does not fit the contract
     */
    public static function decode(string $json, string $guid): array
    {
        $f = StrictJson::fields(StrictJson::object($json, 'the domain settings'), self::KEYS, 'the domain settings');
        if ($f['format'] !== self::FORMAT || $f['version'] !== self::VERSION) {
            throw new InvalidArgumentException(sprintf('the domain settings must be format %s version %d', self::FORMAT, self::VERSION));
        }
        if ($f['guid'] !== self::guid($guid)) {
            throw new InvalidArgumentException(sprintf('the domain settings are not those of domain %s', $guid));
        }

        return [
            'format' => self::FORMAT,
            'version' => self::VERSION,
            'guid' => $guid,
            'domain_id' => StrictJson::matching($f['domain_id'], self::ID, 'domain_id', 'a Plesk id'),
            'name_at_write' => StrictJson::matching($f['name_at_write'], CoreRules::DOMAIN, 'name_at_write', 'a lower-case domain name'),
            'subscription_id_at_write' => StrictJson::matching($f['subscription_id_at_write'], self::ID, 'subscription_id_at_write', 'a Plesk id'),
            'account_id' => StrictJson::matching($f['account_id'], self::ID, 'account_id', 'a Plesk client id'),
            'rev' => StrictJson::int($f['rev'], 1, PHP_INT_MAX, 'rev'),
            'admin' => self::admin($f['admin'], 'admin'),
            'client' => self::client($f['client'], 'client'),
            'api' => self::api($f['api'], 'api'),
            'updated' => StrictJson::time($f['updated'], 'updated'),
            'updated_by' => StrictJson::matching($f['updated_by'], self::LOGIN, 'updated_by', 'a panel login'),
        ];
    }

    public static function encode(array $record): string
    {
        return json_encode($record, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n";
    }

    /** @return array{rev: int, admin: array{archive: string}} */
    public static function adminPayload(string $json): array
    {
        $f = StrictJson::fields(StrictJson::object(SubscriptionSettings::payloadText($json), 'the settings'), ['rev', 'admin'], 'the settings');

        return ['rev' => StrictJson::int($f['rev'], 0, PHP_INT_MAX, 'rev'), 'admin' => self::admin($f['admin'], 'admin')];
    }

    /** @return array{rev: int, client: array{off: bool}} */
    public static function clientPayload(string $json): array
    {
        $f = StrictJson::fields(StrictJson::object(SubscriptionSettings::payloadText($json), 'the settings'), ['rev', 'client'], 'the settings');

        return ['rev' => StrictJson::int($f['rev'], 0, PHP_INT_MAX, 'rev'), 'client' => self::client($f['client'], 'client')];
    }

    /**
     * $record with one section replaced, written for the domain as Plesk
     * lists it now: its id, name, subscription and current owner account.
     *
     * @param array<string, mixed>                                                                   $record
     * @param 'admin'|'client'|'api'                                                                 $section
     * @param array<string, mixed>                                                                   $values
     * @param array{id: string, guid: string, name: string, subscription_id: string, account_id: string} $live
     * @return array<string, mixed>
     */
    public static function with(array $record, string $section, array $values, array $live, string $actor, string $now): array
    {
        if (!in_array($section, ['admin', 'client', 'api'], true)) {
            throw new InvalidArgumentException(sprintf('the domain settings have no section "%s"', $section));
        }
        if ($live['guid'] !== $record['guid']) {
            throw new InvalidArgumentException('the domain settings are written for their own domain only');
        }
        $out = array_replace($record, [
            $section => $values,
            'domain_id' => $live['id'],
            'name_at_write' => $live['name'],
            'subscription_id_at_write' => $live['subscription_id'],
            'account_id' => $live['account_id'],
            'rev' => $record['rev'] + 1,
            'updated' => $now,
            'updated_by' => $actor,
        ]);
        self::decode(self::encode($out), $record['guid']);

        return $out;
    }

    /** @return array{archive: string} */
    private static function admin(mixed $value, string $where): array
    {
        $f = StrictJson::fields($value, ['archive'], $where);

        return ['archive' => (string) StrictJson::oneOf($f['archive'], self::ADMIN_ARCHIVE, $where . '.archive')];
    }

    /** @return array{off: bool} */
    private static function client(mixed $value, string $where): array
    {
        $f = StrictJson::fields($value, ['off'], $where);

        return ['off' => StrictJson::bool($f['off'], $where . '.off')];
    }

    /**
     * The control interface's section (written by control.php through
     * SettingsStore).
     *
     * @return array{archive: string, frozen: bool, since: ?string, last_request: ?string}
     */
    public static function api(mixed $value, string $where = 'api'): array
    {
        $f = StrictJson::fields($value, ['archive', 'frozen', 'since', 'last_request'], $where);

        return [
            'archive' => (string) StrictJson::oneOf($f['archive'], self::API_ARCHIVE, $where . '.archive'),
            'frozen' => StrictJson::bool($f['frozen'], $where . '.frozen'),
            'since' => $f['since'] === null ? null : StrictJson::time($f['since'], $where . '.since'),
            'last_request' => $f['last_request'] === null ? null : StrictJson::matching($f['last_request'], self::REQUEST_ID, $where . '.last_request', 'a request id'),
        ];
    }
}
