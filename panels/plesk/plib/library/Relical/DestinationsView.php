<?php

declare(strict_types=1);

namespace Noiz\Relical;

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use Throwable;

/**
 * What the Destinations tab and its pages show (SCREENS-3.md sections 3, 4
 * and 5), built from the records destinations.php returns: the list's
 * rows, a destination's facts, the form's fields per destination type, the
 * page script's buttons and their answers, and the messages of a save.
 * Pure, so the views can be rendered in tests with exactly what the
 * controller hands them.
 *
 * Two types are built, an SFTP server and a folder on this server; the
 * other four of the type list are shown greyed, "(not yet available)", as
 * are Password sign-in, a customer's destination and Use only to restore
 * from (NotAvailable). Those rows are markup of the page and post nothing.
 */
final class DestinationsView
{
    /** The form's element names (the record's fields, prefixed for Plesk's form). */
    public const ELEMENTS = [
        'name' => 'dest_name',
        'type' => 'dest_type',
        'host' => 'dest_host',
        'port' => 'dest_port',
        'user' => 'dest_user',
        'path' => 'dest_path',
        'folder_path' => 'dest_folder_path',
    ];
    public const FINGERPRINT_ELEMENT = 'dest_fingerprint';
    /** The box of Check host key and its result line (_destination-tools.phtml). */
    public const HOST_KEY_BOX = 'relical-dest-host-key';
    /** The Port of Add a destination. */
    public const NEW_PORT = 22;
    public const REV_ELEMENT = 'dest_rev';

    /** The Destination type select (SCREENS-3 4b), in its order: value => words. */
    public const TYPE_CHOICES = [
        DestinationRecord::TYPE_SFTP => 'SFTP server',
        DestinationRecord::TYPE_FOLDER => 'A folder on this server',
        's3' => 'S3-compatible storage',
        'other-cloud' => 'Other cloud storage',
        'rest' => 'restic REST server',
        'rclone' => 'FTP and other services, through rclone',
    ];
    /** The types of the select that are not built: greyed, never chosen. */
    public const TYPES_NOT_BUILT = ['s3', 'other-cloud', 'rest', 'rclone'];

    public const ADD = 'Add a destination';
    public const TYPE = 'Destination type';
    public const NAME_HELP = 'For example: Offsite backup server';
    public const FOLDER_HELP = "Created if it does not exist. A folder name starts in the user's home folder; a name starting with / is a full path.";
    public const PATH_HELP = 'An absolute path on this server, for example a disk or share you mounted. Created if it does not exist.';
    public const PORT_WORD = 'Port';
    public const AUTHENTICATION = 'Sign in with';
    public const SIGN_IN_KEY = "This server's key (recommended)";
    public const SIGN_IN_PASSWORD = 'Password';
    public const PUBLIC_KEY = "This server's key";
    public const PUBLIC_KEY_HELP = 'Add this line to the file .ssh/authorized_keys of this user on the backup server.';
    public const CHECK_HOST_KEY = 'Check host key';
    public const TEST = 'Test';
    public const TEST_CONNECTION = 'Test connection';
    public const SAVE_ALSO_TESTS = 'Save runs the test again.';
    public const MORE_OPTIONS = 'More options: who it belongs to, use only to restore from';
    public const OWNER = 'Belongs to';
    public const OWNER_YOU = 'You, the server administrator';
    public const OWNER_CUSTOMER = 'A customer';
    public const OWNER_HELP = "A customer's destination holds only that customer's subscriptions.";
    public const RESTORE_ONLY = 'Use only to restore from';
    public const RESTORE_ONLY_TICK = 'Never write to this destination';
    public const RESTORE_ONLY_HELP = 'Used to read the backups of an old server. Jobs cannot choose it.';
    public const REMOVE = 'Remove';
    /** The host key line (SCREENS-3 4c): the first line, then the fingerprint. */
    public const HOST_KEY = 'Host key: ED25519';
    public const SAVING_TRUSTS = 'Saving trusts this host key. If it changes later, backups stop until you check it again.';
    public const MATCHES_TRUSTED = 'This is the trusted host key.';
    public const OTHER_KEY = "This is not the trusted host key. Saving trusts this one instead. Save only if you know the backup server's key changed.";
    public const EMPTY = 'No destinations yet. A destination is where backups are stored.';

    /** The list's columns (SCREENS-3 section 3). */
    public const COLUMNS = ['Name', 'Destination type', 'Where', 'Last test'];

    /** The scan reply's `trusted` (DestinationSave::TRUSTED_*). */
    private const TRUSTED = ['none', 'same', 'other'];

    /**
     * The list's rows, by name. Last test's time is in the list form
     * (BackupJobsView::listTime(), SCREENS-4 V5) against $now, the
     * server's clock (now when null).
     *
     * @param list<array<string, mixed>> $records
     * @param callable(string): string   $url the page of a destination id
     * @return list<array{name: string, url: string, type: string, where: string, test: ?array{word: string, time: string}}>
     */
    public static function rows(array $records, callable $url, DateTimeZone $zone, ?DateTimeImmutable $now = null): array
    {
        $now ??= new DateTimeImmutable('now');
        $rows = [];
        foreach ($records as $record) {
            $rows[] = [
                'name' => (string) $record['name'],
                'url' => $url((string) $record['id']),
                'type' => DestinationRecord::typeLabel($record),
                'where' => self::where($record),
                'test' => self::test($record['last_test'] ?? null, $zone, $now),
            ];
        }

        return $rows;
    }

    /**
     * The list's Where cell: "{user}@{host}, port {port}, folder {folder}"
     * for an SFTP server, the path for a folder on this server.
     *
     * @param array<string, mixed> $record
     */
    public static function where(array $record): string
    {
        if (($record['type'] ?? null) === DestinationRecord::TYPE_FOLDER) {
            return (string) $record['folder']['path'];
        }
        $sftp = $record['sftp'];

        return sprintf('%s@%s, port %d, folder %s', $sftp['user'], $sftp['host'], $sftp['port'], $sftp['path']);
    }

    /**
     * The select's options, the types not built with "(not yet available)".
     *
     * @return array<string, string>
     */
    public static function typeOptions(): array
    {
        $options = [];
        foreach (self::TYPE_CHOICES as $value => $label) {
            $options[$value] = in_array($value, self::TYPES_NOT_BUILT, true) ? NotAvailable::label($label) : $label;
        }

        return $options;
    }

    /**
     * A destination page's facts: Last test, and Host key for an SFTP
     * server (`type` says the record's type).
     *
     * @param array<string, mixed> $record
     * @return array{type: string, test: ?array{word: string, time: string, message: string}, host_key: ?string}
     */
    public static function facts(array $record, ?string $hostKey, DateTimeZone $zone): array
    {
        $test = self::test($record['last_test'] ?? null, $zone);

        return [
            'type' => (string) ($record['type'] ?? DestinationRecord::TYPE_SFTP),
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
     * The form's elements, in SCREENS-3 4a's order, for the controller to
     * add to its pm_Form_Simple: each with its element name, type, label,
     * value, whether it is required, its options, the options shown greyed
     * (`disabled`, Zend's disable list) and its helper text. Add a
     * destination has the type select and the fields of both built types
     * (the page shows those of the chosen type); a saved page has no type
     * select and only the fields of the record's type, since a saved type
     * never changes.
     *
     * @param ?array<string, mixed> $record the saved record on its own page, null on Add a destination
     * @return list<array{name: string, type: string, label: string, value: string, required: bool, options: array<string, string>, disabled: list<string>, description: string}>
     */
    public static function formFields(?array $record): array
    {
        $type = $record === null ? null : (string) $record['type'];
        $values = $record === null
            ? ['name' => '', 'type' => DestinationRecord::TYPE_SFTP, 'host' => '', 'port' => self::NEW_PORT, 'user' => '', 'path' => '', 'folder_path' => '']
            : DestinationRecord::valuesOf($record);
        if ($type === DestinationRecord::TYPE_FOLDER) {
            $values = ['name' => $values['name'], 'folder_path' => $values['path']];
        }
        $field = static fn (string $key, string $fieldType, string $label, bool $required, string $description = '', array $options = [], array $disabled = []): array => [
            'name' => self::ELEMENTS[$key], 'type' => $fieldType, 'label' => $label, 'value' => (string) $values[$key],
            'required' => $required, 'options' => $options, 'disabled' => $disabled, 'description' => $description,
        ];
        $sftp = static fn (): array => [
            $field('host', 'text', 'Host', true),
            $field('port', 'text', self::PORT_WORD, false),
            $field('user', 'text', 'User', true),
            $field('path', 'text', 'Folder', true, self::FOLDER_HELP),
        ];
        $folder = static fn (): array => [$field('folder_path', 'text', 'Path', true, self::PATH_HELP)];
        $name = $field('name', 'text', 'Name', true, self::NAME_HELP);
        if ($type === null) {
            return array_merge([$name, $field('type', 'select', self::TYPE, true, '', self::typeOptions(), self::TYPES_NOT_BUILT)], $sftp(), $folder());
        }

        return array_merge([$name], $type === DestinationRecord::TYPE_FOLDER ? $folder() : $sftp());
    }

    /**
     * The destination form's rows top to bottom (SCREENS-3 4a; section 5):
     * an element name is the row Plesk's form draws for it, "#id" a row of
     * the page (_destination-tools.phtml). Add a destination has the type
     * select, the rows of both types and the Test row; a saved page the
     * type as plain text, the rows of its type and no Test row (its Test
     * connection stands above the form). Check host key is no row: it
     * stands in the Host row (hostKey()).
     *
     * @param string $mode 'add' (Add a destination) or 'edit' (a destination's page)
     * @param string $type the saved record's type ('edit' only)
     * @return list<string>
     */
    public static function formOrder(string $mode, string $type = DestinationRecord::TYPE_SFTP): array
    {
        $e = self::ELEMENTS;
        $sftp = [$e['host'], $e['port'], $e['user'], $e['path']];
        $sftpRows = ['#relical-dest-auth', '#relical-dest-key'];
        $more = ['#relical-dest-more', '#relical-dest-more-box'];
        if ($mode === 'add') {
            return array_merge([$e['name'], $e['type']], $sftp, [$e['folder_path']], $sftpRows, ['#relical-dest-connection'], $more);
        }
        if ($type === DestinationRecord::TYPE_FOLDER) {
            return array_merge([$e['name'], '#relical-dest-type', $e['folder_path']], $more);
        }

        return array_merge([$e['name'], '#relical-dest-type'], $sftp, $sftpRows, $more);
    }

    /**
     * The rows shown only with each type (SCREENS-3 4a "Shown"): the page
     * script shows the chosen type's and hides the other's.
     *
     * @return array<string, list<string>>
     */
    public static function typeRows(): array
    {
        $e = self::ELEMENTS;

        return [
            DestinationRecord::TYPE_SFTP => [$e['host'], $e['port'], $e['user'], $e['path'], '#relical-dest-auth', '#relical-dest-key'],
            DestinationRecord::TYPE_FOLDER => [$e['folder_path']],
        ];
    }

    /**
     * Host, Port and Check host key on one row (the owner, 12 November
     * 2026: next to the host name; SCREENS-3 4a row 3): the page script
     * puts the word Port, Port's own row and the box with the button and
     * its result line into the Host row's field-value, right after the
     * Host field.
     *
     * @return array{box: string, field: string, port: string}
     */
    public static function hostKey(): array
    {
        return ['box' => self::HOST_KEY_BOX, 'field' => self::ELEMENTS['host'], 'port' => self::ELEMENTS['port']];
    }

    /**
     * The form's posted values under the input keys of
     * DestinationRecord::errors() and values(): the fields of one type
     * only. On a saved page (no type select) the type is the record's; on
     * Add a destination it is the posted `dest_type`, and a post without
     * one reads as releases 1 to 3 posted it (SFTP, no `type` key). Any
     * other posted type is kept for errors() to refuse under the select.
     *
     * @param callable(string): mixed $value the form's value of an element name
     * @param ?string $savedType the saved record's type, null on Add a destination
     * @return array<string, mixed>
     */
    public static function posted(callable $value, ?string $savedType = null): array
    {
        $text = static fn (string $key): string => is_string($v = $value(self::ELEMENTS[$key])) ? $v : '';
        $posted = $value(self::ELEMENTS['type']);
        $type = $savedType ?? (is_string($posted) ? $posted : null);
        if ($type === DestinationRecord::TYPE_FOLDER) {
            return ['type' => $type, 'name' => $text('name'), 'folder_path' => $text('folder_path')];
        }
        $out = $type === null ? [] : ['type' => $type];
        if ($type !== null && $type !== DestinationRecord::TYPE_SFTP) {
            return $out;
        }
        foreach (DestinationRecord::FIELDS as $field) {
            $out[$field] = $text($field);
        }

        return $out;
    }

    /** The element a refused input key of DestinationRecord::errors() stands under. */
    public static function errorElement(string $field): string
    {
        return self::ELEMENTS[$field] ?? self::ELEMENTS['name'];
    }

    /** Where a failed test stands (SCREENS-3 4f): under Host for SFTP, under Path for a folder. */
    public static function testElement(string $type): string
    {
        return $type === DestinationRecord::TYPE_FOLDER ? self::ELEMENTS['folder_path'] : self::ELEMENTS['host'];
    }

    /** Where a root script's refusal of a save stands: under Name when it is about the name, else as a failed test. */
    public static function refusalElement(string $type, string $message): string
    {
        return str_starts_with($message, 'Name ') ? self::ELEMENTS['name'] : self::testElement($type);
    }

    /**
     * The JSON a save sends to destinations.php (DestinationRecord::savePayload()):
     * SFTP `{"type", "rev", "name", "host", "port", "user", "path",
     * "fingerprint"}`, a folder `{"type", "rev", "name", "path"}`, `rev`
     * only on a saved page. A $type of null (a post without `dest_type`)
     * sends the payload of releases 1 to 3, without `type`.
     *
     * @param array<string, string|int> $values DestinationRecord::values()
     */
    public static function savePayload(array $values, string $fingerprint, ?int $rev, ?string $type = null): string
    {
        $head = ($type === null ? [] : ['type' => $type]) + ($rev === null ? [] : ['rev' => $rev]);
        $payload = $type === DestinationRecord::TYPE_FOLDER
            ? $head + ['name' => $values['name'], 'path' => $values['path']]
            : $head + $values + ['fingerprint' => $fingerprint];

        return (string) json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    }

    /**
     * A button of the page script (index/destination-check), answered as
     * the page shows it: `scan` (Check host key) sends only the host and
     * port, as the page does before User and Folder are typed, and answers
     * {ok, fingerprint, trusted} or {ok: false, message}; `test` (Test
     * connection on Add a destination) sends the values of its type
     * (SCREENS-3 4d) and `probe` (Test connection of a saved destination)
     * runs test-saved as $actor; both answer {ok, message}. `probe` also
     * answers `time`: test-saved keeps the test as the destination's last
     * test, so the page writes it into the Last test row (SCREENS-4 C13),
     * with the time in the fact form ("16 Nov 2026 14:40") in $zone, read
     * from the server's clock ($now, or now) once test-saved has answered,
     * as the record's own time was. A refused field or request is answered
     * before anything runs, with its message and a full stop; a root
     * script's refusal without its "refused: ".
     *
     * @param array<string, mixed> $post the posted fields
     * @param callable(list<string>): array{code: int, data: ?array<mixed>, stdout: string, stderr: string, timed_out: bool} $run destinations.php with these arguments
     * @return array{ok: bool, message?: string, fingerprint?: string, trusted?: string, time?: string}
     */
    public static function check(array $post, string $actor, callable $run, ?DateTimeZone $zone = null, ?DateTimeImmutable $now = null): array
    {
        $text = static fn (string $key): string => is_string($post[$key] ?? null) ? trim($post[$key]) : '';
        $op = $text('op');
        try {
            $id = $text('id');
            if ($id !== '') {
                DestinationRecord::id($id);
            }
            if ($op === 'probe') {
                if ($id === '') {
                    throw new InvalidArgumentException('Test connection needs a saved destination');
                }
                $args = ['test-saved', $id, $actor];
            } else {
                $args = [$op, self::checkPayload($op, $post)];
            }
        } catch (InvalidArgumentException $e) {
            return ['ok' => false, 'message' => ucfirst($e->getMessage()) . '.'];
        }
        $result = $run($args);
        $data = $result['data'];
        if ($result['code'] !== 0 || !is_array($data)) {
            return ['ok' => false, 'message' => self::refusal(RootScripts::error($result))];
        }
        if ($op === 'scan') {
            if (($data['ok'] ?? true) === false) {
                return ['ok' => false, 'message' => (string) ($data['message'] ?? '')];
            }
            $trusted = $data['trusted'] ?? null;

            return ['ok' => true, 'fingerprint' => (string) ($data['fingerprint'] ?? ''), 'trusted' => in_array($trusted, self::TRUSTED, true) ? $trusted : 'none'];
        }
        $answer = ['ok' => ($data['ok'] ?? false) === true, 'message' => (string) ($data['message'] ?? '')];
        if ($op === 'probe') {
            $answer['time'] = self::time(($now ?? new DateTimeImmutable('now'))->format(DATE_ATOM), $zone ?? new DateTimeZone('UTC'));
        }

        return $answer;
    }

    /** The message after a save: SCREENS-3 section 10, D1 and D2. */
    public static function saved(string $name, bool $added): string
    {
        return $added ? sprintf('Destination %s saved; test OK.', $name) : 'Destination saved; test OK.';
    }

    /** The message when Save's test failed (SCREENS-3 4f): the test's message says what to do. */
    public static function notSaved(string $reason): string
    {
        return sprintf('Not saved: the test failed. %s', rtrim($reason));
    }

    /** A root script's refusal without its "refused: " prefix. */
    public static function refusal(string $error): string
    {
        $error = str_starts_with($error, 'refused: ') ? substr($error, 9) : $error;

        return ucfirst($error);
    }

    /**
     * The JSON destinations.php gets for Check host key (`scan`: the host
     * and port) or Test connection (`test`: per type, SCREENS-3 4d; a post
     * without `type` is an SFTP test).
     *
     * @param array<string, mixed> $post
     * @throws InvalidArgumentException with the first refused field's message, or "Unknown request"
     */
    private static function checkPayload(string $op, array $post): string
    {
        $text = static fn (string $key): string => is_string($post[$key] ?? null) ? trim($post[$key]) : '';
        $id = $text('id');
        if ($op === 'scan') {
            return (string) json_encode(['id' => $id] + DestinationRecord::hostAndPort($post), JSON_UNESCAPED_SLASHES);
        }
        if ($op !== 'test') {
            throw new InvalidArgumentException('Unknown request');
        }
        $type = $text('type') === '' ? DestinationRecord::TYPE_SFTP : $text('type');
        if ($type === DestinationRecord::TYPE_FOLDER) {
            return (string) json_encode(['id' => $id, 'type' => $type, 'path' => FolderPath::lexical($text('path'))], JSON_UNESCAPED_SLASHES);
        }
        if ($type !== DestinationRecord::TYPE_SFTP) {
            throw new InvalidArgumentException(DestinationRecord::TYPE_REFUSED);
        }

        return (string) json_encode(['id' => $id, 'type' => $type] + DestinationRecord::connection($post) + ['fingerprint' => $text('fingerprint')], JSON_UNESCAPED_SLASHES);
    }

    /**
     * A record's last test: its pill word and its time, in the list form
     * against $now (the list), else in the fact form (a page's facts).
     *
     * @param mixed $test a record's `last_test`
     * @return ?array{word: string, time: string}
     */
    private static function test($test, DateTimeZone $zone, ?DateTimeImmutable $now = null): ?array
    {
        if (!is_array($test) || !is_bool($test['ok'] ?? null) || !is_string($test['time'] ?? null)) {
            return null;
        }
        $time = $now === null ? self::time($test['time'], $zone) : BackupJobsView::listTimeOf($test['time'], $zone, $now);

        return ['word' => $test['ok'] ? 'OK' : 'Failed', 'time' => $time];
    }
}
