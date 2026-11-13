<?php

declare(strict_types=1);

namespace Noiz\Relical;

use InvalidArgumentException;
use RuntimeException;

/**
 * What the readers of the records declared ahead share (contract 0.4.0,
 * "0.4.0, slice 3: records declared ahead"): the strict rules of the
 * values they have in common beside StrictJson's, and reading a record
 * file or a folder of record files as BackupJobStore reads job records
 * (a symbolic link, a file or folder that cannot be read, or a record
 * that fails its rules fails the whole read; an absent one is none).
 *
 * Every message names the field and never echoes a value.
 */
final class RecordFields
{
    /** A restic snapshot id in full. */
    public const SNAPSHOT = '/^[0-9a-f]{64}$/D';
    /** A time of day, server time. */
    public const HHMM = '/^([01][0-9]|2[0-3]):[0-5][0-9]$/D';
    /** The core's name of the server's own backups (contract 4.3, `_server`): 0.3.0's panel copies. */
    public const SERVER = '_server';
    /** The reserved repository of the server copy (WORKING-MODEL rules 32 and 33). */
    public const SERVER_COPY = '_server-copy';
    /** The parts a job, a held item and an own schedule name (BackupJobRules::SOURCES that a subscription has). */
    public const PARTS = ['files', 'db', 'mail', 'panel-config'];
    /** The core's units without a name: Website files, Mail, the Plesk configuration, the key escrow. */
    public const UNITS = ['files', 'mail', 'panel-config', 'escrow'];

    /** The stamps of a record that was never saved: rev 0 and no times. */
    public const UNSAVED_STAMPS = ['rev' => 0, 'created' => null, 'changed' => null, 'changed_by' => null];

    private const LONGEST_TEXT = 2000;

    // ----- values -----

    /**
     * A JSON array.
     *
     * @return list<mixed>
     */
    public static function list(mixed $value, string $where): array
    {
        if (!is_array($value) || !array_is_list($value)) {
            throw new InvalidArgumentException(sprintf('%s must be a list', $where));
        }

        return $value;
    }

    /**
     * A list of distinct strings that each match $pattern.
     *
     * @return list<string>
     */
    public static function distinct(mixed $value, string $pattern, string $where, string $rule): array
    {
        $out = [];
        foreach (self::list($value, $where) as $item) {
            $out[] = StrictJson::matching($item, $pattern, $where . ' entry', $rule);
        }
        if (count(array_unique($out)) !== count($out)) {
            throw new InvalidArgumentException(sprintf('%s names an entry twice', $where));
        }

        return $out;
    }

    /** Text without control characters, of 1 (or 0 when $empty) to LONGEST_TEXT characters. */
    public static function text(mixed $value, string $where, bool $empty = false): string
    {
        if (!is_string($value) || preg_match('//u', $value) !== 1 || preg_match('/\p{Cc}/u', $value) === 1
            || mb_strlen($value, 'UTF-8') > self::LONGEST_TEXT || (!$empty && trim($value) === '')) {
            throw new InvalidArgumentException(sprintf(
                '%s must be %stext of at most %d characters without control characters',
                $where,
                $empty ? '' : 'non-empty ',
                self::LONGEST_TEXT
            ));
        }

        return $value;
    }

    public static function login(mixed $value, string $where): string
    {
        return StrictJson::matching($value, CoreRules::LOGIN, $where, 'a panel login');
    }

    public static function guid(mixed $value, string $where): string
    {
        return StrictJson::matching($value, CoreRules::GUID, $where, 'a GUID as Plesk prints it');
    }

    /** A subscription's name as the core takes it (config.ValidDomain). */
    public static function subscriptionName(mixed $value, string $where): string
    {
        if (!is_string($value) || !CoreRules::validDomain($value)) {
            throw new InvalidArgumentException(sprintf('%s must be a subscription name', $where));
        }

        return $value;
    }

    /** A unit of the core: files, mail, panel-config, escrow or db:<database>. */
    public static function unit(mixed $value, string $where, bool $escrow = true): string
    {
        $units = $escrow ? self::UNITS : array_values(array_diff(self::UNITS, ['escrow']));
        if (is_string($value) && (in_array($value, $units, true)
            || (str_starts_with($value, 'db:') && CoreRules::validDbName(substr($value, 3))))) {
            return $value;
        }
        throw new InvalidArgumentException(sprintf('%s must be one of %s or db:<database>', $where, implode(', ', $units)));
    }

    /**
     * rev, created, changed and changed_by of a record that keeps them.
     *
     * @param array<string, mixed> $f
     * @return array{rev: int, created: string, changed: string, changed_by: string}
     */
    public static function stamps(array $f): array
    {
        return [
            'rev' => StrictJson::int($f['rev'], 1, PHP_INT_MAX, 'rev'),
            'created' => StrictJson::time($f['created'], 'created'),
            'changed' => StrictJson::time($f['changed'], 'changed'),
            'changed_by' => self::login($f['changed_by'], 'changed_by'),
        ];
    }

    // ----- files -----

    /**
     * The text of a record file, or null when there is none. With $most,
     * a file of more bytes fails.
     *
     * @throws RuntimeException when it is a symbolic link, cannot be read or is larger than $most
     */
    public static function readFile(string $path, ?int $most = null): ?string
    {
        if (is_link($path)) {
            throw new RuntimeException(sprintf('%s is a symbolic link', $path));
        }
        clearstatcache(true, $path);
        if (!file_exists($path)) {
            return null;
        }
        // With a bound, at most one byte past it is read: enough to tell.
        $text = is_file($path) ? @file_get_contents($path, false, null, 0, $most === null ? null : $most + 1) : false;
        if ($text === false) {
            throw new RuntimeException(sprintf('could not read %s', $path));
        }
        if ($most !== null && strlen($text) > $most) {
            throw new RuntimeException(sprintf('%s is larger than %d bytes', $path, $most));
        }

        return $text;
    }

    /**
     * The names (without `.json`) of the record files in $dir whose name
     * matches $pattern, in the order of $order; none when $dir is absent.
     *
     * @param callable(string, string): int $order
     * @return list<string>
     * @throws RuntimeException when $dir is a symbolic link or cannot be listed
     */
    public static function names(string $dir, string $pattern, callable $order): array
    {
        if (is_link($dir)) {
            throw new RuntimeException(sprintf('%s is a symbolic link', $dir));
        }
        clearstatcache(true, $dir);
        if (!file_exists($dir)) {
            return [];
        }
        $entries = is_dir($dir) ? @scandir($dir) : false;
        if ($entries === false) {
            throw new RuntimeException(sprintf('could not list %s', $dir));
        }
        $names = [];
        foreach ($entries as $entry) {
            if (str_ends_with($entry, '.json') && preg_match($pattern, substr($entry, 0, -strlen('.json'))) === 1) {
                $names[] = substr($entry, 0, -strlen('.json'));
            }
        }
        usort($names, $order);

        return $names;
    }

    /** The error of a record file that fails its rules: the whole read fails. */
    public static function unreadable(string $path, InvalidArgumentException $e): RuntimeException
    {
        return new RuntimeException(sprintf('%s cannot be read (%s); it is left as it is', $path, $e->getMessage()), 0, $e);
    }
}
