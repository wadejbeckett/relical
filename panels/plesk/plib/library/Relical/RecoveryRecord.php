<?php

declare(strict_types=1);

namespace Noiz\Relical;

use InvalidArgumentException;

/**
 * The recovery record, `/etc/relical/recovery.json` (WORKING-MODEL 3.3 and
 * 4.3; contract 0.4.0, "Recovery record"): notes on the recovery keys,
 * this server's id once a Take over set it, when and where the server copy
 * goes, and the extra folders it saves. The keys themselves stay in the
 * 0.3.0 setting `escrow_recipients`.
 *
 * Declared ahead: slice 6 writes it as root (0600 in a 0700 folder). This
 * class only reads it, as strictly as DestinationRecord reads a
 * destination: exactly the keys, each value of its type and range. The
 * reader checks the form of each destination id; that each one names a
 * provider destination that is not restore-only is the writer's check.
 */
final class RecoveryRecord
{
    /** A record's keys, in the order a file is written. */
    public const KEYS = ['key_notes', 'server_id', 'server_copy', 'extra_folders', 'rev', 'created', 'changed', 'changed_by'];

    /** How a recovery key came: made on Recovery, pasted there, or kept from 0.3.0. */
    public const HOW = ['created', 'pasted', 'from-0.3.0'];

    /** The server copy's time when none is saved (RS 5): every day at 01:30. */
    public const DEFAULT_AT = '01:30';

    /** A server id as restic's host (the host name, or the id a Take over set). */
    public const SERVER_ID = '/^[A-Za-z0-9][A-Za-z0-9._-]{0,252}$/D';

    /** The destination type that is a folder on this server (MODEL 4.1; built by S3-E2). */
    private const FOLDER_TYPE = 'folder';

    /**
     * The record in force: the saved one with `saved` true, or the
     * defaults with `saved` false when there is no file.
     *
     * @param list<array<string, mixed>> $destinations the destination records
     * @return array<string, mixed>
     * @throws \RuntimeException when the file is there and cannot be read
     */
    public static function read(string $path, array $destinations): array
    {
        $json = RecordFields::readFile($path);
        if ($json === null) {
            return self::defaults($destinations) + ['saved' => false];
        }
        try {
            return self::decode($json) + ['saved' => true];
        } catch (InvalidArgumentException $e) {
            throw RecordFields::unreadable($path, $e);
        }
    }

    /**
     * The defaults of WORKING-MODEL 3.3: no key notes, the host name as
     * the server id, the server copy at 01:30 to every provider
     * destination that is not restore-only and not a folder on this
     * server (rule 32), in the order given, and no extra folders.
     *
     * @param list<array<string, mixed>> $destinations
     * @return array<string, mixed>
     */
    public static function defaults(array $destinations): array
    {
        $ids = [];
        foreach ($destinations as $record) {
            if (($record['owner'] ?? null) === DestinationRecord::OWNER_PROVIDER
                && ($record['type'] ?? null) !== self::FOLDER_TYPE
                && ($record['restore_only'] ?? false) !== true
                && is_string($record['id'] ?? null)) {
                $ids[] = $record['id'];
            }
        }

        return [
            'key_notes' => [],
            'server_id' => null,
            'server_copy' => ['at' => self::DEFAULT_AT, 'destinations' => $ids],
            'extra_folders' => [],
        ] + RecordFields::UNSAVED_STAMPS;
    }

    /**
     * A record file, read as strictly as it is written.
     *
     * @return array<string, mixed>
     * @throws InvalidArgumentException naming what is wrong
     */
    public static function decode(string $json): array
    {
        $f = StrictJson::fields(StrictJson::object($json, 'the recovery record'), self::KEYS, 'the recovery record');

        $notes = [];
        foreach (RecordFields::list($f['key_notes'], 'key_notes') as $i => $note) {
            $where = 'key_notes ' . $i;
            $n = StrictJson::fields($note, ['key', 'added', 'how'], $where);
            if (!is_string($n['key']) || !CoreRules::validAgeRecipient($n['key'])) {
                throw new InvalidArgumentException(sprintf('%s.key must be an age public key (age1...)', $where));
            }
            $notes[] = [
                'key' => $n['key'],
                'added' => StrictJson::time($n['added'], $where . '.added'),
                'how' => StrictJson::oneOf($n['how'], self::HOW, $where . '.how'),
            ];
        }
        $keys = array_column($notes, 'key');
        if (count(array_unique($keys)) !== count($keys)) {
            throw new InvalidArgumentException('key_notes notes a key twice');
        }

        $serverId = $f['server_id'] === null ? null
            : StrictJson::matching($f['server_id'], self::SERVER_ID, 'server_id', 'null or a host name of letters, digits, ".", "_" and "-"');

        $copy = StrictJson::fields($f['server_copy'], ['at', 'destinations'], 'server_copy');

        $folders = [];
        foreach (RecordFields::list($f['extra_folders'], 'extra_folders') as $folder) {
            if (!is_string($folder) || $folder === '/' || !CoreRules::cleanAbs($folder)
                || preg_match('//u', $folder) !== 1 || preg_match('/\p{Cc}/u', $folder) === 1) {
                throw new InvalidArgumentException('extra_folders entry must be an absolute folder other than "/", without "." or ".." parts or a trailing "/"');
            }
            $folders[] = $folder;
        }
        if (count(array_unique($folders)) !== count($folders)) {
            throw new InvalidArgumentException('extra_folders names an entry twice');
        }

        return [
            'key_notes' => $notes,
            'server_id' => $serverId,
            'server_copy' => [
                'at' => StrictJson::matching($copy['at'], RecordFields::HHMM, 'server_copy.at', 'a time HH:MM from 00:00 to 23:59'),
                'destinations' => RecordFields::distinct($copy['destinations'], DestinationRecord::ID, 'server_copy.destinations', 'a destination id (d1, d2, ...)'),
            ],
            'extra_folders' => $folders,
        ] + RecordFields::stamps($f);
    }
}
