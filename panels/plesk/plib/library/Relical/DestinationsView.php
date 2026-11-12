<?php

declare(strict_types=1);

namespace Noiz\Relical;

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use Throwable;

/**
 * What the Destinations tab and its pages show (CONTENT s-destinations,
 * s-destination-add, s-destination-storagebox), built from the records
 * destinations.php returns: the list's rows, a destination's facts, the
 * form's fields and the messages of a save. Pure, so the views can be
 * rendered in tests with exactly what the controller hands them.
 *
 * This version builds SFTP destinations owned by the provider: a field
 * that is not built is left off, and a choice with one built option
 * (Destination type, Owner) is plain text.
 */
final class DestinationsView
{
    /** The form's element names (the record's fields, prefixed for Plesk's form). */
    public const ELEMENTS = [
        'name' => 'dest_name',
        'preset' => 'dest_preset',
        'host' => 'dest_host',
        'port' => 'dest_port',
        'user' => 'dest_user',
        'path' => 'dest_path',
    ];
    public const FINGERPRINT_ELEMENT = 'dest_fingerprint';
    public const REV_ELEMENT = 'dest_rev';

    public const TYPE = 'SFTP';
    public const AUTHENTICATION = "This server's key";
    public const OWNER = 'Provider';
    public const PUBLIC_KEY = "This server's public key";
    public const CHECK_HOST_KEY = 'Check host key';
    public const TEST_CONNECTION = 'Test connection';
    public const SAVE_ALSO_TESTS = 'Save also runs the test';
    public const SAVING_TRUSTS = 'Saving trusts this key';
    public const MATCHES_TRUSTED = 'matches the trusted key';
    public const EMPTY = 'No destinations yet.';

    /** The list's columns built in this version. */
    public const COLUMNS = ['Name', 'Destination type', 'Owner', 'Last test'];

    /**
     * The list's rows, by name.
     *
     * @param list<array<string, mixed>> $records
     * @param callable(string): string   $url the page of a destination id
     * @return list<array{name: string, url: string, type: string, owner: string, test: ?array{word: string, time: string}}>
     */
    public static function rows(array $records, callable $url, DateTimeZone $zone): array
    {
        $rows = [];
        foreach ($records as $record) {
            $rows[] = [
                'name' => (string) $record['name'],
                'url' => $url((string) $record['id']),
                'type' => DestinationRecord::typeLabel($record),
                'owner' => self::OWNER,
                'test' => self::test($record['last_test'] ?? null, $zone),
            ];
        }

        return $rows;
    }

    /**
     * A destination page's facts: Last test and Host key.
     *
     * @param array<string, mixed> $record
     * @return array{test: ?array{word: string, time: string, message: string}, host_key: ?string}
     */
    public static function facts(array $record, ?string $hostKey, DateTimeZone $zone): array
    {
        $test = self::test($record['last_test'] ?? null, $zone);

        return [
            'test' => $test === null ? null : $test + ['message' => (string) $record['last_test']['message']],
            'host_key' => $hostKey,
        ];
    }

    /** "1 item total", "3 items total" (the Plesk list's foot). */
    public static function itemsTotal(int $count): string
    {
        return sprintf('%d %s total', $count, $count === 1 ? 'item' : 'items');
    }

    /** The zone line under the title (CONTENT section 0): "Server time: SAST (UTC+2)". */
    public static function zoneLine(DateTimeZone $zone, DateTimeImmutable $now): string
    {
        $local = $now->setTimezone($zone);
        $offset = $local->getOffset();
        $hours = intdiv(abs($offset), 3600);
        $minutes = intdiv(abs($offset) % 3600, 60);
        $utc = 'UTC' . ($offset === 0 ? '' : ($offset < 0 ? '-' : '+') . $hours . ($minutes !== 0 ? sprintf(':%02d', $minutes) : ''));
        $abbreviation = $local->format('T');

        return sprintf('Server time: %s', preg_match('/^[A-Za-z]+$/D', $abbreviation) === 1 && $abbreviation !== $utc ? sprintf('%s (%s)', $abbreviation, $utc) : $utc);
    }

    /** CONTENT's time format, server-local: "10 Nov 2026 14:06". */
    public static function time(string $utc, DateTimeZone $zone): string
    {
        try {
            return (new DateTimeImmutable($utc))->setTimezone($zone)->format('j M Y H:i');
        } catch (Throwable $e) {
            return '';
        }
    }

    /**
     * The form's elements, in CONTENT's order, for the controller to add to
     * its pm_Form_Simple: each with its element name, type, label, value,
     * whether it is required, its options and its helper text.
     *
     * @param ?array<string, mixed> $record the saved record on its own page, null on Add destination
     * @return list<array{name: string, type: string, label: string, value: string, required: bool, options: array<string, string>, description: string}>
     */
    public static function formFields(?array $record): array
    {
        $values = $record === null
            ? ['name' => '', 'preset' => DestinationRecord::PRESET_NONE, 'host' => '', 'port' => DestinationRecord::PRESETS[DestinationRecord::PRESET_NONE]['port'], 'user' => '', 'path' => '']
            : DestinationRecord::valuesOf($record);
        $presets = [];
        foreach (DestinationRecord::PRESETS as $key => $preset) {
            $presets[$key] = $preset['label'];
        }
        $field = static fn (string $key, string $type, string $label, bool $required, array $options = [], string $description = ''): array => [
            'name' => self::ELEMENTS[$key], 'type' => $type, 'label' => $label, 'value' => (string) $values[$key],
            'required' => $required, 'options' => $options, 'description' => $description,
        ];

        return [
            $field('name', 'text', 'Name', true),
            $field('preset', 'select', 'Preset', false, $presets),
            $field('host', 'text', 'Host', true),
            $field('port', 'text', 'Port', false),
            // The preset's helper under User ("uNNNNNN or uNNNNNN-subN") is shown by the page script, with the preset chosen.
            $field('user', 'text', 'User', true),
            $field('path', 'text', 'Path', true),
        ];
    }

    /**
     * The destination form's rows top to bottom (CONTENT s-destination-add;
     * the destination page has no Connection row, its Test connection
     * stands above the form): an element name is the row Plesk's form
     * draws for it, "#id" a row of the page (_destination-tools.phtml).
     *
     * @param string $mode 'add' (Add destination) or 'edit' (a destination's page)
     * @return list<string>
     */
    public static function formOrder(string $mode): array
    {
        $order = [
            self::ELEMENTS['name'], '#relical-dest-type', self::ELEMENTS['preset'], self::ELEMENTS['host'], self::ELEMENTS['port'],
            self::ELEMENTS['user'], self::ELEMENTS['path'], '#relical-dest-auth', '#relical-dest-key', '#relical-dest-host-key', '#relical-dest-owner',
        ];

        return $mode === 'add' ? array_merge($order, ['#relical-dest-connection']) : $order;
    }

    /**
     * What the page script needs of each preset: the values it fills in and
     * the hints it shows.
     *
     * @return array<string, array{port: int, path: string, host_hint: string, user_hint: string, user_help: string}>
     */
    public static function presetScript(): array
    {
        $out = [];
        foreach (DestinationRecord::PRESETS as $key => $preset) {
            unset($preset['label']);
            $out[$key] = $preset;
        }

        return $out;
    }

    /**
     * The form's posted values under the record's field names.
     *
     * @param callable(string): mixed $value the form's value of an element name
     * @return array<string, mixed>
     */
    public static function posted(callable $value): array
    {
        $out = [];
        foreach (self::ELEMENTS as $field => $element) {
            $out[$field] = is_string($v = $value($element)) ? $v : '';
        }

        return $out;
    }

    /**
     * The JSON a save sends to destinations.php (DestinationRecord::savePayload()).
     *
     * @param array{name: string, preset: string, host: string, port: int, user: string, path: string} $values
     */
    public static function savePayload(array $values, string $fingerprint, ?int $rev): string
    {
        $payload = ($rev === null ? [] : ['rev' => $rev]) + $values + ['fingerprint' => $fingerprint];

        return (string) json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    }

    /**
     * The JSON destinations.php gets for a button of the page script
     * (destination-check): `scan` (Check host key) needs only the host and
     * port, as the page sends them before User and Path are typed; `test`
     * (Test connection) every connection field and the checked key.
     *
     * @param array<string, mixed> $post the posted fields (`id`, `host`, `port`, `user`, `path`, `fingerprint`)
     * @throws InvalidArgumentException with the first refused field's message, or "Unknown request"
     */
    public static function checkPayload(string $op, array $post): string
    {
        $text = static fn (string $key): string => is_string($post[$key] ?? null) ? trim($post[$key]) : '';
        $id = $text('id');
        if ($op === 'scan') {
            return (string) json_encode(['id' => $id] + DestinationRecord::hostAndPort($post), JSON_UNESCAPED_SLASHES);
        }
        if ($op === 'test') {
            return (string) json_encode(['id' => $id] + DestinationRecord::connection($post) + ['fingerprint' => $text('fingerprint')], JSON_UNESCAPED_SLASHES);
        }
        throw new InvalidArgumentException('Unknown request');
    }

    /** The message after a save: CONTENT's words. */
    public static function saved(string $name, bool $added): string
    {
        return $added ? sprintf('Destination %s saved; test OK', $name) : 'Destination saved; test OK';
    }

    /** The message when Save's test failed: the form stays as typed and nothing is stored. */
    public static function notSaved(string $reason): string
    {
        return sprintf("Not saved: the test failed. %s Add this server's public key to authorized_keys of the SFTP user, check the host key, and save again.", rtrim($reason));
    }

    /** A root script's refusal without its "refused: " prefix. */
    public static function refusal(string $error): string
    {
        $error = str_starts_with($error, 'refused: ') ? substr($error, 9) : $error;

        return ucfirst($error);
    }

    /**
     * @param mixed $test a record's `last_test`
     * @return ?array{word: string, time: string}
     */
    private static function test($test, DateTimeZone $zone): ?array
    {
        if (!is_array($test) || !is_bool($test['ok'] ?? null) || !is_string($test['time'] ?? null)) {
            return null;
        }

        return ['word' => $test['ok'] ? 'OK' : 'Failed', 'time' => self::time($test['time'], $zone)];
    }
}
