<?php

declare(strict_types=1);

namespace Noiz\Relical;

use InvalidArgumentException;

/**
 * One destination record (MODEL 1.1): a named place that holds backups,
 * kept by DestinationStore as root in `/etc/relical/destinations/<id>.json`
 * and pinned in its own `ssh/known_hosts.<id>`. This slice builds the SFTP
 * type only, owned by the provider; the record says so in `type` and
 * `owner` so that later types and owners add values, not keys.
 *
 * Pure: the rules of the form's fields (each refused with the field it
 * belongs to), the payloads the screens send to destinations.php, and the
 * strict reading of a record file. The field rules are ConfigWriter's, so a
 * record holds only values the core's configuration accepts.
 */
final class DestinationRecord
{
    /** Generated ids: d1, d2, ... (MODEL A26); also the record's file name and its known_hosts suffix. */
    public const ID = '/^d[1-9][0-9]{0,8}$/D';

    public const TYPE_SFTP = 'sftp';
    public const OWNER_PROVIDER = 'provider';

    public const NAME_MAX = 64;

    /** The longest payload the screens send (it crosses mod_wrapper as one argument). */
    public const PAYLOAD_MAX = 4096;

    public const PRESET_NONE = 'none';

    /**
     * The SFTP presets: what each fills in on the form. A preset only fills
     * in the form; the record keeps which one was chosen, for the list's
     * Destination type column.
     */
    public const PRESETS = [
        self::PRESET_NONE => [
            'label' => 'None', 'port' => 22, 'path' => '',
            'host_hint' => '', 'user_hint' => '', 'user_help' => '',
        ],
        'hetzner' => [
            'label' => 'Hetzner Storage Box', 'port' => 23, 'path' => 'relical',
            'host_hint' => 'uNNNNNN.your-storagebox.de', 'user_hint' => 'uNNNNNN', 'user_help' => 'uNNNNNN or uNNNNNN-subN',
        ],
    ];

    /** The form's fields, in its order. */
    public const FIELDS = ['name', 'preset', 'host', 'port', 'user', 'path'];

    /** A record's keys, in the order a file is written. */
    private const KEYS = ['id', 'rev', 'name', 'type', 'preset', 'sftp', 'owner', 'last_test', 'created', 'changed', 'changed_by'];

    private const FINGERPRINT_OR_EMPTY = '/^(SHA256:[A-Za-z0-9+\/]{43})?$/D';

    /** @throws InvalidArgumentException when $id is not a destination id */
    public static function id(string $id): string
    {
        if (preg_match(self::ID, $id) !== 1) {
            throw new InvalidArgumentException('a destination id is d followed by a number (d1, d2, ...)');
        }

        return $id;
    }

    /**
     * Each refused field of the form's values and why, in the form's order;
     * empty when every value is good. The port may be an integer or its
     * digits as the form posts them.
     *
     * @param array<string, mixed> $input
     * @return array<string, string> field => message
     */
    public static function errors(array $input): array
    {
        $errors = [];
        foreach (self::FIELDS as $field) {
            try {
                self::field($field, $input[$field] ?? null);
            } catch (InvalidArgumentException $e) {
                $errors[$field] = $e->getMessage();
            }
        }

        return $errors;
    }

    /**
     * The form's values, validated: name, preset, host, port (an integer),
     * user and path (without a trailing "/").
     *
     * @param array<string, mixed> $input
     * @return array{name: string, preset: string, host: string, port: int, user: string, path: string}
     * @throws InvalidArgumentException with the first refused field's message
     */
    public static function values(array $input): array
    {
        $out = [];
        foreach (self::FIELDS as $field) {
            $out[$field] = self::field($field, $input[$field] ?? null);
        }

        /** @var array{name: string, preset: string, host: string, port: int, user: string, path: string} $out */
        return $out;
    }

    /**
     * The fields a connection needs (host, port, user, path), validated.
     *
     * @param array<string, mixed> $input
     * @return array{host: string, port: int, user: string, path: string}
     */
    public static function connection(array $input): array
    {
        $out = [];
        foreach (['host', 'port', 'user', 'path'] as $field) {
            $out[$field] = self::field($field, $input[$field] ?? null);
        }

        /** @var array{host: string, port: int, user: string, path: string} $out */
        return $out;
    }

    /**
     * The fields a host key check needs (host, port), validated.
     *
     * @param array<string, mixed> $input
     * @return array{host: string, port: int}
     */
    public static function hostAndPort(array $input): array
    {
        /** @var array{host: string, port: int} */
        return ['host' => self::field('host', $input['host'] ?? null), 'port' => self::field('port', $input['port'] ?? null)];
    }

    /**
     * A save's payload: `{"name", "preset", "host", "port", "user", "path",
     * "fingerprint"}` and, for a change of a saved record, `rev`, the
     * revision the page was built from. `fingerprint` is the host key the
     * administrator checked (`SHA256:...`), or "" to keep the key pinned
     * for an unchanged host and port.
     *
     * @return array{rev: ?int, values: array{name: string, preset: string, host: string, port: int, user: string, path: string}, fingerprint: string}
     */
    public static function savePayload(string $json, bool $withRev): array
    {
        $keys = array_merge($withRev ? ['rev'] : [], self::FIELDS, ['fingerprint']);
        $f = StrictJson::fields(StrictJson::object(self::payloadText($json), 'the destination'), $keys, 'the destination');

        return [
            'rev' => $withRev ? StrictJson::int($f['rev'], 1, PHP_INT_MAX, 'rev') : null,
            'values' => self::values($f),
            'fingerprint' => StrictJson::matching($f['fingerprint'], self::FINGERPRINT_OR_EMPTY, 'fingerprint', 'SHA256: and 43 base64 characters, or empty'),
        ];
    }

    /**
     * A connection test's payload: `{"id", "host", "port", "user", "path",
     * "fingerprint"}`, where `id` is "" on the Add destination page and the
     * record's id on its own page (an unchanged host and port then use the
     * key pinned for it).
     *
     * @return array{id: ?string, connection: array{host: string, port: int, user: string, path: string}, fingerprint: string}
     */
    public static function testPayload(string $json): array
    {
        $f = StrictJson::fields(StrictJson::object(self::payloadText($json), 'the test'), ['id', 'host', 'port', 'user', 'path', 'fingerprint'], 'the test');

        return [
            'id' => self::optionalId($f['id']),
            'connection' => self::connection($f),
            'fingerprint' => StrictJson::matching($f['fingerprint'], self::FINGERPRINT_OR_EMPTY, 'fingerprint', 'SHA256: and 43 base64 characters, or empty'),
        ];
    }

    /**
     * A host key check's payload: `{"id", "host", "port"}` (`id` as in
     * testPayload()).
     *
     * @return array{id: ?string, host: string, port: int}
     */
    public static function scanPayload(string $json): array
    {
        $f = StrictJson::fields(StrictJson::object(self::payloadText($json), 'the host key check'), ['id', 'host', 'port'], 'the host key check');

        return [
            'id' => self::optionalId($f['id']),
            'host' => self::field('host', $f['host']),
            'port' => self::field('port', $f['port']),
        ];
    }

    /**
     * A new record from validated values and the outcome of the test that
     * passed before it was stored.
     *
     * @param array{name: string, preset: string, host: string, port: int, user: string, path: string} $values
     * @param array{time: string, ok: bool, message: string} $test
     * @return array<string, mixed>
     */
    public static function create(string $id, array $values, array $test, string $actor, string $now): array
    {
        return [
            'id' => self::id($id),
            'rev' => 1,
            'name' => $values['name'],
            'type' => self::TYPE_SFTP,
            'preset' => $values['preset'],
            'sftp' => ['host' => $values['host'], 'port' => $values['port'], 'user' => $values['user'], 'path' => $values['path']],
            'owner' => self::OWNER_PROVIDER,
            'last_test' => $test,
            'created' => $now,
            'changed' => $now,
            'changed_by' => $actor,
        ];
    }

    /**
     * The record with new values, one revision on.
     *
     * @param array<string, mixed> $record
     * @param array{name: string, preset: string, host: string, port: int, user: string, path: string} $values
     * @param array{time: string, ok: bool, message: string} $test
     * @return array<string, mixed>
     */
    public static function changed(array $record, array $values, array $test, string $actor, string $now): array
    {
        return array_replace($record, [
            'rev' => $record['rev'] + 1,
            'name' => $values['name'],
            'preset' => $values['preset'],
            'sftp' => ['host' => $values['host'], 'port' => $values['port'], 'user' => $values['user'], 'path' => $values['path']],
            'last_test' => $test,
            'changed' => $now,
            'changed_by' => $actor,
        ]);
    }

    /**
     * The form's values of a record, as values() returns them.
     *
     * @param array<string, mixed> $record
     * @return array{name: string, preset: string, host: string, port: int, user: string, path: string}
     */
    public static function valuesOf(array $record): array
    {
        return ['name' => $record['name'], 'preset' => $record['preset']] + $record['sftp'];
    }

    /**
     * The words of the list's Destination type column: "SFTP", or "SFTP
     * (<preset>)" when a preset was chosen.
     *
     * @param array<string, mixed> $record
     */
    public static function typeLabel(array $record): string
    {
        $preset = (string) $record['preset'];

        return $preset === self::PRESET_NONE ? 'SFTP' : sprintf('SFTP (%s)', self::PRESETS[$preset]['label']);
    }

    /**
     * The ssh options of the record's configuration entry: the 0.3.0
     * options with the record's own known_hosts file.
     *
     * @param array<string, mixed> $record
     */
    public static function sftpArgs(array $record): string
    {
        return ConfigWriter::sftpArgs((int) $record['sftp']['port'], Paths::destinationKnownHosts((string) $record['id']));
    }

    /** @param array<string, mixed> $record */
    public static function encode(array $record): string
    {
        return json_encode($record, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . "\n";
    }

    /**
     * A record file, read as strictly as it is written: exactly the keys,
     * each of its type, every value as valid as the form makes it.
     *
     * @return array<string, mixed>
     * @throws InvalidArgumentException naming what is wrong
     */
    public static function decode(string $json, string $id): array
    {
        $f = StrictJson::fields(StrictJson::object($json, 'the destination record'), self::KEYS, 'the destination record');
        if ($f['id'] !== $id) {
            throw new InvalidArgumentException(sprintf('the destination record is not the record of %s', $id));
        }
        StrictJson::int($f['rev'], 1, PHP_INT_MAX, 'rev');
        StrictJson::oneOf($f['type'], [self::TYPE_SFTP], 'type');
        StrictJson::oneOf($f['owner'], [self::OWNER_PROVIDER], 'owner');
        $sftp = StrictJson::fields($f['sftp'], ['host', 'port', 'user', 'path'], 'sftp');
        $values = self::values(['name' => $f['name'], 'preset' => $f['preset']] + $sftp);
        if ($values['path'] !== $sftp['path']) {
            throw new InvalidArgumentException('sftp.path must not end with "/"');
        }
        $test = null;
        if ($f['last_test'] !== null) {
            $t = StrictJson::fields($f['last_test'], ['time', 'ok', 'message'], 'last_test');
            $test = [
                'time' => StrictJson::time($t['time'], 'last_test.time'),
                'ok' => StrictJson::bool($t['ok'], 'last_test.ok'),
                'message' => self::message($t['message'], 'last_test.message'),
            ];
        }

        return [
            'id' => $id,
            'rev' => $f['rev'],
            'name' => $values['name'],
            'type' => $f['type'],
            'preset' => $values['preset'],
            'sftp' => ['host' => $values['host'], 'port' => $values['port'], 'user' => $values['user'], 'path' => $values['path']],
            'owner' => $f['owner'],
            'last_test' => $test,
            'created' => StrictJson::time($f['created'], 'created'),
            'changed' => StrictJson::time($f['changed'], 'changed'),
            'changed_by' => Command::actor(is_string($f['changed_by']) ? $f['changed_by'] : ''),
        ];
    }

    /**
     * A test's outcome as a record keeps it: the message as printable
     * text of at most 500 characters.
     *
     * @return array{time: string, ok: bool, message: string}
     */
    public static function test(string $time, bool $ok, string $message): array
    {
        $clean = substr(trim((string) preg_replace('/[^\x20-\x7e]+/', ' ', $message)), 0, 500);

        return ['time' => StrictJson::time($time, 'the test time'), 'ok' => $ok, 'message' => $clean];
    }

    // ----- one field -----

    private static function field(string $field, mixed $value): string|int
    {
        switch ($field) {
            case 'name':
                return self::name($value);
            case 'preset':
                if (!is_string($value) || !array_key_exists($value, self::PRESETS)) {
                    throw new InvalidArgumentException('Preset must be one of the choices offered');
                }
                return $value;
            case 'host':
                $host = is_string($value) ? trim($value) : '';
                if ($host === '') {
                    throw new InvalidArgumentException('Host is required');
                }
                return ConfigWriter::host($host, 'Host');
            case 'port':
                if (is_string($value) && preg_match('/^[0-9]{1,5}$/D', trim($value)) === 1) {
                    $value = (int) trim($value);
                }
                return ConfigWriter::port($value, 'Port');
            case 'user':
                $user = is_string($value) ? trim($value) : '';
                if ($user === '') {
                    throw new InvalidArgumentException('User is required');
                }
                return ConfigWriter::user($user, 'User');
            default: // path
                $path = is_string($value) ? trim($value) : '';
                if ($path === '' || rtrim($path, '/') === '') {
                    throw new InvalidArgumentException('Path is required: the folder on the server that holds the backups');
                }
                return ConfigWriter::path($path, 'Path');
        }
    }

    private static function name(mixed $value): string
    {
        $name = is_string($value) ? trim($value) : '';
        if ($name === '') {
            throw new InvalidArgumentException('Name is required');
        }
        if (preg_match('//u', $name) !== 1 || preg_match('/[\p{Cc}<>]/u', $name) === 1 || mb_strlen($name, 'UTF-8') > self::NAME_MAX) {
            throw new InvalidArgumentException(sprintf('Name may be at most %d characters, without control characters, "<" or ">"', self::NAME_MAX));
        }

        return $name;
    }

    private static function message(mixed $value, string $where): string
    {
        if (!is_string($value) || strlen($value) > 500 || preg_match('/^[\x20-\x7e]*$/D', $value) !== 1) {
            throw new InvalidArgumentException(sprintf('%s must be printable text of at most 500 characters', $where));
        }

        return $value;
    }

    private static function optionalId(mixed $value): ?string
    {
        if ($value === '') {
            return null;
        }

        return self::id(is_string($value) ? $value : '');
    }

    /**
     * The payload as it may cross mod_wrapper: printable ASCII (anything
     * else is written as a JSON \u escape) of at most PAYLOAD_MAX bytes.
     */
    private static function payloadText(string $json): string
    {
        if ($json === '' || strlen($json) > self::PAYLOAD_MAX || preg_match('/^[\x20-\x7e]+$/D', $json) !== 1 || $json[0] !== '{') {
            throw new InvalidArgumentException(sprintf('the destination must be a JSON object of at most %d bytes of printable ASCII', self::PAYLOAD_MAX));
        }

        return $json;
    }
}
