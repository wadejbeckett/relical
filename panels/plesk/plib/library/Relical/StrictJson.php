<?php

declare(strict_types=1);

namespace Noiz\Relical;

use InvalidArgumentException;
use JsonException;
use stdClass;

/**
 * Strict reading of the extension's own JSON documents (the settings files
 * of design 4.6 and the payloads the screens send for them): one object,
 * exactly the keys of the contract, each value of exactly its type. JSON
 * objects stay stdClass until a caller names their keys, so `{}` and `[]`
 * are never mistaken for each other, and a number is an integer only when
 * JSON wrote it as one (`7.0`, `1e2` and `"7"` are not).
 *
 * Every message names the field by its path and never echoes a value, so a
 * refusal is plain ASCII whatever the input held.
 */
final class StrictJson
{
    private const TIME = '/^[0-9]{4}-[0-9]{2}-[0-9]{2}T[0-9]{2}:[0-9]{2}:[0-9]{2}Z$/D';

    /** @throws InvalidArgumentException when $json is not one JSON object */
    public static function object(string $json, string $what): stdClass
    {
        try {
            $value = json_decode($json, false, 16, JSON_THROW_ON_ERROR | JSON_BIGINT_AS_STRING);
        } catch (JsonException $e) {
            throw new InvalidArgumentException(sprintf('%s is not valid JSON', $what));
        }
        if (!$value instanceof stdClass) {
            throw new InvalidArgumentException(sprintf('%s must be a JSON object', $what));
        }

        return $value;
    }

    /**
     * The fields of an object that must have exactly $keys.
     *
     * @param list<string> $keys
     * @return array<string, mixed> in the order of $keys
     */
    public static function fields(mixed $value, array $keys, string $where): array
    {
        if (!$value instanceof stdClass) {
            throw new InvalidArgumentException(sprintf('%s must be an object', $where));
        }
        $have = get_object_vars($value);
        foreach (array_keys($have) as $key) {
            if (!in_array((string) $key, $keys, true)) {
                throw new InvalidArgumentException(sprintf('%s has the unknown key "%s"', $where, self::printable((string) $key)));
            }
        }
        $out = [];
        foreach ($keys as $key) {
            if (!array_key_exists($key, $have)) {
                throw new InvalidArgumentException(sprintf('%s is missing "%s"', $where, $key));
            }
            $out[$key] = $have[$key];
        }

        return $out;
    }

    public static function int(mixed $value, int $min, int $max, string $where): int
    {
        if (!is_int($value) || $value < $min || $value > $max) {
            throw new InvalidArgumentException(sprintf('%s must be a whole number from %d to %d', $where, $min, $max));
        }

        return $value;
    }

    public static function bool(mixed $value, string $where): bool
    {
        if (!is_bool($value)) {
            throw new InvalidArgumentException(sprintf('%s must be true or false', $where));
        }

        return $value;
    }

    /** @param list<string|int> $allowed */
    public static function oneOf(mixed $value, array $allowed, string $where): string|int
    {
        if ((!is_string($value) && !is_int($value)) || !in_array($value, $allowed, true)) {
            throw new InvalidArgumentException(sprintf('%s must be one of %s', $where, implode(', ', $allowed)));
        }

        return $value;
    }

    /** A string matching $pattern (ASCII patterns only). */
    public static function matching(mixed $value, string $pattern, string $where, string $rule): string
    {
        if (!is_string($value) || preg_match($pattern, $value) !== 1) {
            throw new InvalidArgumentException(sprintf('%s must be %s', $where, $rule));
        }

        return $value;
    }

    /** A UTC time as the contract writes it, 2026-11-06T09:12:00Z. */
    public static function time(mixed $value, string $where): string
    {
        $time = self::matching($value, self::TIME, $where, 'a UTC time (YYYY-MM-DDTHH:MM:SSZ)');
        $parsed = \DateTimeImmutable::createFromFormat('!Y-m-d\TH:i:s\Z', $time, new \DateTimeZone('UTC'));
        if ($parsed === false || $parsed->format('Y-m-d\TH:i:s\Z') !== $time) {
            throw new InvalidArgumentException(sprintf('%s is not a real time', $where));
        }

        return $time;
    }

    /**
     * A JSON array of distinct values from $allowed.
     *
     * @param list<string> $allowed
     * @return list<string>
     */
    public static function subset(mixed $value, array $allowed, string $where): array
    {
        if (!is_array($value) || !array_is_list($value)) {
            throw new InvalidArgumentException(sprintf('%s must be a list', $where));
        }
        foreach ($value as $item) {
            self::oneOf($item, $allowed, $where . ' entry');
        }
        if (count(array_unique($value)) !== count($value)) {
            throw new InvalidArgumentException(sprintf('%s names an entry twice', $where));
        }

        return $value;
    }

    /** For messages: never echo anything but printable ASCII. */
    private static function printable(string $value): string
    {
        return substr((string) preg_replace('/[^\x20-\x7e]/', '?', $value), 0, 40);
    }
}
