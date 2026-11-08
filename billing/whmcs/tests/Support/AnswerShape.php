<?php

// SPDX-License-Identifier: GPL-3.0-or-later

declare(strict_types=1);

namespace Relical\Whmcs\Tests\Support;

/**
 * Compares a real answer of Relical for Plesk with its contract fixture
 * (contract 7b: field names and types), for the Docker Plesk test of the
 * control client (task W23, tests/docker/client.php). It needs nothing but
 * PHP, so client.php loads it in a PHP container without Composer.
 *
 * A field path names a field wherever it sits: "archive.held_since",
 * "domains[].domain.guid", and "frozen_by[]" for the items of a list.
 *
 * - extra: a field of the real answer the fixture never has, where the
 *   fixture has the object that would hold it;
 * - missing: a field the fixture has in every object that holds it and the
 *   real answer lacks in one of them, where the real answer has that object;
 * - types: a value whose JSON type (null, bool, int, float, string, list,
 *   object) the contract never has at that path. The contract's types at a
 *   path are those of the fixture compared with and of every other contract
 *   fixture at the same path, so a field the fixture shows as null (an
 *   archive not yet held) accepts the type it has where it is set, and a
 *   field null in every fixture accepts only null. An empty array is an
 *   empty list or object, and a whole number is also a float (JSON writes
 *   2.0 as 2).
 */
final class AnswerShape
{
    public const FIXTURES = __DIR__ . '/../../../../panels/plesk/tests/fixtures/contract/api';

    /** @var array<string, array<string, true>> the JSON types each path has in the contract */
    private array $contract = [];

    /** @param list<array<array-key, mixed>> $responses the responses of the contract fixtures */
    public function __construct(array $responses)
    {
        foreach ($responses as $response) {
            $fields = $objects = [];
            self::paths($response, '', $fields, $objects, $this->contract);
        }
    }

    /** The comparison with the types of every fixture under FIXTURES. */
    public static function withContractTypes(): self
    {
        $responses = [];
        foreach (glob(self::FIXTURES . '/*.json') ?: [] as $file) {
            $responses[] = self::read($file);
        }
        if ($responses === []) {
            throw new \RuntimeException('no contract fixture under ' . self::FIXTURES);
        }

        return new self($responses);
    }

    /** @return array<array-key, mixed> the response of the contract fixture of that name, read in place */
    public static function fixture(string $name): array
    {
        if (preg_match('/^[a-z0-9-]+$/D', $name) !== 1) {
            throw new \InvalidArgumentException('a fixture name such as archive-get-held, not ' . $name);
        }

        return self::read(self::FIXTURES . '/' . $name . '.json');
    }

    /**
     * @param array<array-key, mixed> $real
     * @param array<array-key, mixed> $fixture
     * @return array{extra: list<string>, missing: list<string>, types: list<string>}
     */
    public function compare(array $real, array $fixture): array
    {
        $realFields = $realObjects = $realTypes = [];
        $fixtureFields = $fixtureObjects = $fixtureTypes = [];
        self::paths($real, '', $realFields, $realObjects, $realTypes);
        self::paths($fixture, '', $fixtureFields, $fixtureObjects, $fixtureTypes);

        $extra = [];
        foreach (array_keys($realFields) as $path) {
            if (!isset($fixtureFields[$path]) && isset($fixtureObjects[self::parent($path)])) {
                $extra[] = $path;
            }
        }
        $missing = [];
        foreach ($fixtureFields as $path => $count) {
            $holder = self::parent($path);
            if ($count === $fixtureObjects[$holder] && isset($realObjects[$holder])
                && ($realFields[$path] ?? 0) < $realObjects[$holder]) {
                $missing[] = $path;
            }
        }
        $types = [];
        foreach ($realTypes as $path => $kinds) {
            $allowed = ($fixtureTypes[$path] ?? []) + ($this->contract[$path] ?? []);
            if ($allowed === []) {
                continue;
            }
            foreach (array_keys($kinds) as $kind) {
                if (!self::fits($kind, $allowed)) {
                    $names = array_keys($allowed);
                    sort($names);
                    $types[] = $path . ': ' . $kind . ', the contract has ' . implode('|', $names);
                }
            }
        }

        return ['extra' => $extra, 'missing' => $missing, 'types' => $types];
    }

    /** @param array<string, true> $allowed */
    private static function fits(string $kind, array $allowed): bool
    {
        if (isset($allowed[$kind])) {
            return true;
        }

        return match ($kind) {
            'empty' => isset($allowed['list']) || isset($allowed['object']),
            'list', 'object' => isset($allowed['empty']),
            'int' => isset($allowed['float']),
            default => false,
        };
    }

    /** The JSON type of a decoded value; "empty" for [], which JSON may have written as [] or {}. */
    private static function kind(mixed $value): string
    {
        return match (true) {
            $value === null => 'null',
            is_bool($value) => 'bool',
            is_int($value) => 'int',
            is_float($value) => 'float',
            is_string($value) => 'string',
            $value === [] => 'empty',
            is_array($value) && array_is_list($value) => 'list',
            default => 'object',
        };
    }

    /**
     * Counts the field paths of a decoded answer: how often each object
     * path was met, and how often each field was met in it (a field met as
     * often as its object is in every one of them; one met less often,
     * blocked_reason only on a blocked entry of a list, is optional), and
     * the JSON types met at each path.
     *
     * @param array<string, int> $fields
     * @param array<string, int> $objects
     * @param array<string, array<string, true>> $types
     */
    private static function paths(mixed $value, string $at, array &$fields, array &$objects, array &$types): void
    {
        if (!is_array($value) || $value === []) {
            return;
        }
        if (array_is_list($value)) {
            foreach ($value as $item) {
                $types[$at . '[]'][self::kind($item)] = true;
                self::paths($item, $at . '[]', $fields, $objects, $types);
            }

            return;
        }
        $objects[$at] = ($objects[$at] ?? 0) + 1;
        foreach ($value as $name => $item) {
            $path = $at === '' ? (string) $name : $at . '.' . $name;
            $fields[$path] = ($fields[$path] ?? 0) + 1;
            $types[$path][self::kind($item)] = true;
            self::paths($item, $path, $fields, $objects, $types);
        }
    }

    private static function parent(string $path): string
    {
        $dot = strrpos($path, '.');

        return $dot === false ? '' : substr($path, 0, $dot);
    }

    /** @return array<array-key, mixed> */
    private static function read(string $file): array
    {
        $json = is_file($file) ? file_get_contents($file) : false;
        $decoded = is_string($json) ? json_decode($json, true) : null;
        if (!is_array($decoded) || !is_array($decoded['response'] ?? null)) {
            throw new \RuntimeException('no contract fixture ' . basename($file, '.json'));
        }

        return $decoded['response'];
    }
}
