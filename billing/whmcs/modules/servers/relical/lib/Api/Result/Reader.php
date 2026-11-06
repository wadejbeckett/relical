<?php

// SPDX-License-Identifier: GPL-3.0-or-later

declare(strict_types=1);

namespace WHMCS\Module\Server\Relical\Api\Result;

use WHMCS\Module\Server\Relical\Api\Exception\MalformedResponseException;

/**
 * Reads one JSON object of a control answer with the types contract 7b.2
 * gives it. A key that is missing or of another type makes the whole answer
 * malformed: nothing is read from it, so a size that did not arrive is never
 * taken as zero (plan D3). Keys the contract does not name are ignored, so a
 * newer extension that adds one is still read.
 */
final class Reader
{
    private const TIME = '/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z$/D';

    /** @param array<array-key, mixed> $data */
    private function __construct(private readonly array $data, private readonly string $where)
    {
    }

    /**
     * @param array<array-key, mixed> $data
     * @param string $where how messages name this object, for example "the answer to usage"
     */
    public static function of(array $data, string $where): self
    {
        if ($data !== [] && array_is_list($data)) {
            throw new MalformedResponseException($where . ' is not a JSON object');
        }

        return new self($data, $where);
    }

    public function string(string $key): string
    {
        $value = $this->data[$key] ?? null;
        if (!is_string($value) || $value === '') {
            throw $this->bad($key, 'a non-empty string');
        }

        return $value;
    }

    public function nullableString(string $key): ?string
    {
        $this->present($key);
        $value = $this->data[$key];
        if ($value === null) {
            return null;
        }
        if (!is_string($value) || $value === '') {
            throw $this->bad($key, 'a non-empty string or null');
        }

        return $value;
    }

    /** A time written YYYY-MM-DDTHH:MM:SSZ. */
    public function time(string $key): string
    {
        $value = $this->string($key);
        if (preg_match(self::TIME, $value) !== 1) {
            throw $this->bad($key, 'a time');
        }

        return $value;
    }

    public function nullableTime(string $key): ?string
    {
        $value = $this->nullableString($key);
        if ($value !== null && preg_match(self::TIME, $value) !== 1) {
            throw $this->bad($key, 'a time or null');
        }

        return $value;
    }

    /** An integer of zero or more: a JSON number without fraction or exponent. */
    public function count(string $key): int
    {
        $value = $this->data[$key] ?? null;
        if (!is_int($value) || $value < 0) {
            throw $this->bad($key, 'a whole number of zero or more');
        }

        return $value;
    }

    public function bool(string $key): bool
    {
        $value = $this->data[$key] ?? null;
        if (!is_bool($value)) {
            throw $this->bad($key, 'true or false');
        }

        return $value;
    }

    /** One of $allowed. */
    public function oneOf(string $key, string ...$allowed): string
    {
        $value = $this->string($key);
        if (!in_array($value, $allowed, true)) {
            throw $this->bad($key, 'one of ' . implode(', ', $allowed));
        }

        return $value;
    }

    /** @return list<string> */
    public function strings(string $key): array
    {
        $value = $this->data[$key] ?? null;
        if (!is_array($value) || !array_is_list($value)) {
            throw $this->bad($key, 'a list');
        }
        foreach ($value as $item) {
            if (!is_string($item) || $item === '') {
                throw $this->bad($key, 'a list of non-empty strings');
            }
        }

        return $value;
    }

    public function object(string $key): self
    {
        $value = $this->data[$key] ?? null;
        if (!is_array($value) || ($value !== [] && array_is_list($value))) {
            throw $this->bad($key, 'an object');
        }

        return new self($value, $this->where . ' ' . $key);
    }

    public function nullableObject(string $key): ?self
    {
        $this->present($key);

        return $this->data[$key] === null ? null : $this->object($key);
    }

    /** The object at $key when the key is present, else null. */
    public function optionalObject(string $key): ?self
    {
        return array_key_exists($key, $this->data) ? $this->object($key) : null;
    }

    /** @return list<self> */
    public function objects(string $key): array
    {
        $value = $this->data[$key] ?? null;
        if (!is_array($value) || !array_is_list($value)) {
            throw $this->bad($key, 'a list');
        }
        $objects = [];
        foreach ($value as $i => $item) {
            if (!is_array($item) || ($item !== [] && array_is_list($item))) {
                throw $this->bad($key, 'a list of objects');
            }
            $objects[] = new self($item, $this->where . ' ' . $key . '[' . $i . ']');
        }

        return $objects;
    }

    /** @return array<array-key, mixed> the object as decoded */
    public function raw(): array
    {
        return $this->data;
    }

    private function present(string $key): void
    {
        if (!array_key_exists($key, $this->data)) {
            throw new MalformedResponseException($this->where . ' has no ' . $key);
        }
    }

    private function bad(string $key, string $expected): MalformedResponseException
    {
        if (!array_key_exists($key, $this->data)) {
            return new MalformedResponseException($this->where . ' has no ' . $key);
        }

        return new MalformedResponseException($this->where . ': ' . $key . ' is not ' . $expected);
    }
}
