<?php

declare(strict_types=1);

namespace Noiz\Relical;

use InvalidArgumentException;
use stdClass;

/**
 * One destination record (MODEL 1.1): a named place that holds backups,
 * kept by DestinationStore as root in `/etc/relical/destinations/<id>.json`.
 * Two types are built (WORKING-MODEL 3.1, 4.1): an SFTP server, with an
 * `sftp` block and its host key pinned in its own `ssh/known_hosts.<id>`,
 * and a folder on this server, with a `folder` block and no host key. A
 * record holds the block of its type and no other, and a saved type never
 * changes. Every record is owned by the provider.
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
    public const TYPE_FOLDER = 'folder';
    public const TYPES = [self::TYPE_SFTP, self::TYPE_FOLDER];
    public const OWNER_PROVIDER = 'provider';

    /** The refusal of a destination type this version does not build (SCREENS-3 4b). */
    public const TYPE_REFUSED = 'Choose SFTP server or A folder on this server';

    /** The refusal of a change of a saved record's type (MODEL 3.1: a saved type never changes). */
    public const TYPE_FIXED = 'a saved destination keeps its type: SFTP server or A folder on this server';

    public const NAME_MAX = 64;

    /** The longest payload the screens send (it crosses mod_wrapper as one argument). */
    public const PAYLOAD_MAX = 4096;

    /** The SFTP form's fields, in its order (a form input with no type is an SFTP one). */
    public const FIELDS = ['name', 'host', 'port', 'user', 'path'];

    /**
     * The form's fields of a folder on this server: `folder_path` is the
     * Path field (the SFTP form's `path` is its Folder). values() gives
     * them as {name, path}.
     */
    public const FOLDER_FIELDS = ['name', 'folder_path'];

    /** A record's keys per type, in the order a file is written. */
    private const KEYS = [
        self::TYPE_SFTP => ['id', 'rev', 'name', 'type', 'sftp', 'owner', 'last_test', 'created', 'changed', 'changed_by'],
        self::TYPE_FOLDER => ['id', 'rev', 'name', 'type', 'folder', 'owner', 'last_test', 'created', 'changed', 'changed_by'],
    ];

    /**
     * The key the slice 1 and slice 2 lab packages wrote into a record and
     * a save payload (a preset that filled in the form; the owner removed
     * it on 12 November 2026). Reading accepts it and drops it, so such a
     * record keeps working and its next save writes it without the key;
     * no record is rewritten for being read.
     */
    private const OLD_KEY = 'preset';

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
     * empty when every value is good. `type` chooses the fields (absent:
     * sftp, as releases 1 to 3 posted); any other type is refused under
     * `type`. The port may be an integer or its digits as the form posts
     * them.
     *
     * @param array<string, mixed> $input
     * @return array<string, string> field => message
     */
    public static function errors(array $input): array
    {
        $type = $input['type'] ?? self::TYPE_SFTP;
        if (!in_array($type, self::TYPES, true)) {
            return ['type' => self::TYPE_REFUSED];
        }
        $errors = [];
        foreach ($type === self::TYPE_FOLDER ? self::FOLDER_FIELDS : self::FIELDS as $field) {
            try {
                self::field($field, $input[$field] ?? null);
            } catch (InvalidArgumentException $e) {
                $errors[$field] = $e->getMessage();
            }
        }

        return $errors;
    }

    /**
     * The form's values, validated. SFTP (no `type`, or `sftp`): name,
     * host, port (an integer), user and path (without a trailing "/"). A
     * folder on this server: name and path, from `folder_path`, by the
     * lexical path rule (FolderPath).
     *
     * @param array<string, mixed> $input
     * @return array<string, string|int>
     * @throws InvalidArgumentException with the first refused field's message
     */
    public static function values(array $input): array
    {
        $type = $input['type'] ?? self::TYPE_SFTP;
        if (!in_array($type, self::TYPES, true)) {
            throw new InvalidArgumentException(self::TYPE_REFUSED);
        }
        if ($type === self::TYPE_FOLDER) {
            return ['name' => self::name($input['name'] ?? null), 'path' => self::field('folder_path', $input['folder_path'] ?? null)];
        }
        $out = [];
        foreach (self::FIELDS as $field) {
            $out[$field] = self::field($field, $input[$field] ?? null);
        }

        return $out;
    }

    /**
     * Values of a type as values() returns them, validated again (the
     * store's check of what it is given).
     *
     * @param array<string, mixed> $values
     * @return array<string, string|int>
     */
    public static function valuesOfType(string $type, array $values): array
    {
        if ($type === self::TYPE_FOLDER) {
            return self::values(['type' => self::TYPE_FOLDER, 'name' => $values['name'] ?? null, 'folder_path' => $values['path'] ?? null]);
        }

        return self::values(['type' => $type] + $values);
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
     * A save's payload. SFTP: `{"name", "host", "port", "user", "path",
     * "fingerprint"}`, with `"type": "sftp"` or without a type (as
     * releases 1 to 3 sent it). A folder on this server: `{"type":
     * "folder", "name", "path"}`. For a change of a saved record also
     * `rev`, the revision the page was built from. `fingerprint` is the host
     * key the administrator checked (`SHA256:...`), or "" to keep the key
     * pinned for an unchanged host and port; a folder has none ("").
     * A `preset` (OLD_KEY), sent by a page opened before the upgrade, is
     * dropped. Any other type is refused (TYPE_REFUSED).
     *
     * @return array{type: string, rev: ?int, values: array<string, string|int>, fingerprint: string}
     */
    public static function savePayload(string $json, bool $withRev): array
    {
        $object = self::withoutOldKey(StrictJson::object(self::payloadText($json), 'the destination'));
        [$type, $typed] = self::payloadType($object);
        $rev = $withRev ? ['rev'] : [];
        if ($type === self::TYPE_FOLDER) {
            $f = StrictJson::fields($object, array_merge(['type'], $rev, ['name', 'path']), 'the destination');

            return [
                'type' => $type,
                'rev' => $withRev ? StrictJson::int($f['rev'], 1, PHP_INT_MAX, 'rev') : null,
                'values' => self::values(['type' => $type, 'name' => $f['name'], 'folder_path' => $f['path']]),
                'fingerprint' => '',
            ];
        }
        $f = StrictJson::fields($object, array_merge($typed ? ['type'] : [], $rev, self::FIELDS, ['fingerprint']), 'the destination');

        return [
            'type' => $type,
            'rev' => $withRev ? StrictJson::int($f['rev'], 1, PHP_INT_MAX, 'rev') : null,
            'values' => self::values(array_intersect_key($f, array_flip(self::FIELDS))),
            'fingerprint' => StrictJson::matching($f['fingerprint'], self::FINGERPRINT_OR_EMPTY, 'fingerprint', 'SHA256: and 43 base64 characters, or empty'),
        ];
    }

    /**
     * A connection test's payload. SFTP: `{"id", "host", "port", "user",
     * "path", "fingerprint"}`, with `"type": "sftp"` or without a type. A
     * folder on this server: `{"type": "folder", "id", "path"}`. `id` is ""
     * on the Add a destination page and the record's id on its own page (an
     * unchanged host and port then use the key pinned for it). A folder's
     * answer has `path` in place of `connection`, and fingerprint "".
     *
     * @return array{type: string, id: ?string, connection?: array{host: string, port: int, user: string, path: string}, path?: string, fingerprint: string}
     */
    public static function testPayload(string $json): array
    {
        $object = StrictJson::object(self::payloadText($json), 'the test');
        [$type, $typed] = self::payloadType($object);
        if ($type === self::TYPE_FOLDER) {
            $f = StrictJson::fields($object, ['type', 'id', 'path'], 'the test');

            return [
                'type' => $type,
                'id' => self::optionalId($f['id']),
                'path' => (string) self::field('folder_path', $f['path']),
                'fingerprint' => '',
            ];
        }
        $f = StrictJson::fields($object, array_merge($typed ? ['type'] : [], ['id', 'host', 'port', 'user', 'path', 'fingerprint']), 'the test');

        return [
            'type' => $type,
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
     * A new record of $type from validated values (values()) and the
     * outcome of the test that passed before it was stored.
     *
     * @param array<string, string|int> $values
     * @param array{time: string, ok: bool, message: string} $test
     * @return array<string, mixed>
     */
    public static function create(string $id, array $values, array $test, string $actor, string $now, string $type = self::TYPE_SFTP): array
    {
        StrictJson::oneOf($type, self::TYPES, 'type');

        return [
            'id' => self::id($id),
            'rev' => 1,
            'name' => $values['name'],
            'type' => $type,
            $type => self::block($type, $values),
            'owner' => self::OWNER_PROVIDER,
            'last_test' => $test,
            'created' => $now,
            'changed' => $now,
            'changed_by' => $actor,
        ];
    }

    /**
     * The record with new values of its own type, one revision on; the
     * type never changes.
     *
     * @param array<string, mixed> $record
     * @param array<string, string|int> $values
     * @param array{time: string, ok: bool, message: string} $test
     * @return array<string, mixed>
     */
    public static function changed(array $record, array $values, array $test, string $actor, string $now): array
    {
        $type = (string) $record['type'];

        return array_replace($record, [
            'rev' => $record['rev'] + 1,
            'name' => $values['name'],
            $type => self::block($type, $values),
            'last_test' => $test,
            'changed' => $now,
            'changed_by' => $actor,
        ]);
    }

    /**
     * The form's values of a record, as values() returns them: {name,
     * host, port, user, path} for SFTP, {name, path} for a folder.
     *
     * @param array<string, mixed> $record
     * @return array<string, string|int>
     */
    public static function valuesOf(array $record): array
    {
        if (($record['type'] ?? null) === self::TYPE_FOLDER) {
            return ['name' => $record['name'], 'path' => $record['folder']['path']];
        }

        return ['name' => $record['name']] + $record['sftp'];
    }

    /**
     * The words of the list's Destination type column and of a saved
     * record's type (SCREENS-3 section 0 row 21, section 3 column 2).
     *
     * @param array<string, mixed> $record
     */
    public static function typeLabel(array $record): string
    {
        return ($record['type'] ?? null) === self::TYPE_FOLDER ? 'A folder on this server' : 'SFTP server';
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
     * A record file, read as strictly as it is written: its type first,
     * then exactly the keys of that type (so a record with the other
     * type's block, both blocks or neither fails), each of its type, every
     * value as valid as the form makes it; a `preset` (OLD_KEY) of an
     * earlier package is dropped.
     *
     * @return array<string, mixed>
     * @throws InvalidArgumentException naming what is wrong
     */
    public static function decode(string $json, string $id): array
    {
        $object = self::withoutOldKey(StrictJson::object($json, 'the destination record'));
        if (!property_exists($object, 'type')) {
            throw new InvalidArgumentException('the destination record is missing "type"');
        }
        $type = (string) StrictJson::oneOf($object->type, self::TYPES, 'type');
        $f = StrictJson::fields($object, self::KEYS[$type], 'the destination record');
        if ($f['id'] !== $id) {
            throw new InvalidArgumentException(sprintf('the destination record is not the record of %s', $id));
        }
        StrictJson::int($f['rev'], 1, PHP_INT_MAX, 'rev');
        StrictJson::oneOf($f['owner'], [self::OWNER_PROVIDER], 'owner');
        if ($type === self::TYPE_FOLDER) {
            $folder = StrictJson::fields($f['folder'], ['path'], 'folder');
            $values = self::values(['type' => $type, 'name' => $f['name'], 'folder_path' => $folder['path']]);
            if ($values['path'] !== $folder['path']) {
                throw new InvalidArgumentException('folder.path must be written without spaces around it and without a trailing "/"');
            }
        } else {
            $sftp = StrictJson::fields($f['sftp'], ['host', 'port', 'user', 'path'], 'sftp');
            $values = self::values(['name' => $f['name']] + $sftp);
            if ($values['path'] !== $sftp['path']) {
                throw new InvalidArgumentException('sftp.path must not end with "/"');
            }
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
            'type' => $type,
            $type => self::block($type, $values),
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
            case 'folder_path':
                return FolderPath::lexical(is_string($value) ? $value : '');
            default: // path, the SFTP Folder
                $path = is_string($value) ? trim($value) : '';
                if ($path === '' || rtrim($path, '/') === '') {
                    throw new InvalidArgumentException('Folder is required: the folder on the backup server that holds the backups');
                }
                return ConfigWriter::path($path, 'Folder');
        }
    }

    /**
     * The block of a record of $type from its values.
     *
     * @param array<string, string|int> $values
     * @return array<string, string|int>
     */
    private static function block(string $type, array $values): array
    {
        if ($type === self::TYPE_FOLDER) {
            return ['path' => $values['path']];
        }

        return ['host' => $values['host'], 'port' => $values['port'], 'user' => $values['user'], 'path' => $values['path']];
    }

    /**
     * A payload's type: absent reads sftp (releases 1 to 3 sent none); any
     * other value than sftp or folder is refused.
     *
     * @return array{string, bool} the type, and whether the payload names it
     */
    private static function payloadType(stdClass $object): array
    {
        if (!property_exists($object, 'type')) {
            return [self::TYPE_SFTP, false];
        }
        if (!in_array($object->type, self::TYPES, true)) {
            throw new InvalidArgumentException(self::TYPE_REFUSED);
        }

        return [(string) $object->type, true];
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

    /** $object without the key OLD_KEY, whatever its value. */
    private static function withoutOldKey(stdClass $object): stdClass
    {
        unset($object->{self::OLD_KEY});

        return $object;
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
