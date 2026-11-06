<?php

declare(strict_types=1);

namespace Noiz\Relical;

use InvalidArgumentException;
use JsonException;

/**
 * One call of the control interface as it was given, on its way from the
 * ApiRpc hook (the panel user) to control.php (root), where ApiOps checks
 * it, answers it and audits it (contract 7b.1).
 *
 * Plesk hands the hook `[OPERATION => [field => value]]` (F42), but a
 * repeated element arrives as its last value, an empty element as an empty
 * array (F46), and a non-ASCII value not as UTF-8 (F50). The hook judges
 * none of it: it passes every byte on, so that root refuses it and audits
 * exactly what was sent, refusals included. Each name and value is one
 * item:
 *
 *   - a string, carried as lower-case hexadecimal (any bytes);
 *   - `{"long": N}`, a string of N bytes, longer than any field takes
 *     (only its length is carried);
 *   - `{"nested": true}`, something that is not a string (an array).
 *
 * The argument control.php gets is one JSON object of printable ASCII
 * (Plesk's mod_wrapper refuses anything else), at most MAX_ARG_BYTES:
 *
 *     control.php --call {"op": ITEM|null, "ops": N, "fields": [[ITEM, ITEM], ...]|null,
 *                         "more": BOOL, "caller_admin": BOOL, "caller_login": ITEM,
 *                         "source_address": ITEM}
 *
 * `ops` is how many operations the call named (one is right), `fields`
 * null when the operation's element held text instead of fields, `more`
 * true when it held more than MAX_FIELDS fields (only the first are
 * carried), `caller_admin` whether Plesk's session says the caller is an
 * administrator (root refuses the call unless both it and Plesk's account
 * of the login say so). The same operations run locally as
 *
 *     control.php <op> [--subscription-id N] [--subscription-name D]
 *                      [--domain-id N] [--domain-name D] [--request-id R]
 *
 * with each value checked against its 7b.2 pattern before root is asked;
 * a local call has no caller login or source address.
 */
final class ApiCall
{
    public const MAX_OP_BYTES = 64;
    public const MAX_NAME_BYTES = 64;
    public const MAX_VALUE_BYTES = 256;
    public const MAX_CALLER_BYTES = 256;
    public const MAX_FIELDS = 16;
    public const MAX_ARG_BYTES = 16384;

    /** The local flags and the fields they name. */
    public const LOCAL_FLAGS = [
        '--subscription-id' => 'subscription_id',
        '--subscription-name' => 'subscription_name',
        '--domain-id' => 'domain_id',
        '--domain-name' => 'domain_name',
        '--request-id' => 'request_id',
    ];

    public const ID = '/^[1-9][0-9]{0,9}$/D';
    public const REQUEST_ID = '/^[A-Za-z0-9][A-Za-z0-9._:-]{0,127}$/D';

    /** @var array{0: string, 1?: string|int}|null the operation: ['text', bytes], ['long', n] or ['nested'] */
    private ?array $op;
    private int $ops;
    /** @var ?list<array{0: array, 1: array}> */
    private ?array $fields;
    private bool $more;
    private ?bool $callerAdmin;
    private ?string $callerLogin;
    private ?string $sourceAddress;
    private string $responseKey;

    /**
     * @param ?array{0: string, 1?: string|int}        $op
     * @param ?list<array{0: array, 1: array}>         $fields
     */
    private function __construct(?array $op, int $ops, ?array $fields, bool $more, ?bool $callerAdmin, ?string $callerLogin, ?string $sourceAddress, string $responseKey)
    {
        $this->op = $op;
        $this->ops = $ops;
        $this->fields = $fields;
        $this->more = $more;
        $this->callerAdmin = $callerAdmin;
        $this->callerLogin = $callerLogin;
        $this->sourceAddress = $sourceAddress;
        $this->responseKey = $responseKey;
    }

    /**
     * The call as the ApiRpc hook is given it, with the caller Plesk
     * authenticated (pm_Session): whether the session is an
     * administrator's and its login, and the address it came from.
     */
    public static function fromPlesk(mixed $params, bool $callerAdmin, string $callerLogin, string $sourceAddress): self
    {
        if (!is_array($params) || $params === []) {
            return new self(null, 0, [], false, $callerAdmin, self::cap($callerLogin, self::MAX_CALLER_BYTES), self::cap($sourceAddress, self::MAX_CALLER_BYTES), 'relical');
        }
        $key = array_key_first($params);
        $body = $params[$key];
        $fields = [];
        $more = false;
        if (is_array($body)) {
            foreach ($body as $name => $value) {
                if (count($fields) === self::MAX_FIELDS) {
                    $more = true;
                    break;
                }
                $fields[] = [self::item((string) $name, self::MAX_NAME_BYTES), is_string($value) ? self::item($value, self::MAX_VALUE_BYTES) : ['nested']];
            }
        } elseif ($body !== '' && $body !== null) {
            $fields = null;
        }

        return new self(
            self::item((string) $key, self::MAX_OP_BYTES),
            count($params),
            $fields,
            $more,
            $callerAdmin,
            self::cap($callerLogin, self::MAX_CALLER_BYTES),
            self::cap($sourceAddress, self::MAX_CALLER_BYTES),
            (string) $key
        );
    }

    /**
     * control.php's arguments: `--call <json>` from the hook, else the
     * local grammar.
     *
     * @param list<string> $args
     * @throws InvalidArgumentException naming what was refused
     */
    public static function fromArgs(array $args): self
    {
        $args = array_values(array_map('strval', $args));
        if (($args[0] ?? '') === '--call') {
            if (count($args) !== 2) {
                throw new InvalidArgumentException('control.php --call takes one argument');
            }

            return self::fromArg($args[1]);
        }

        return self::fromLocal($args);
    }

    /**
     * The local grammar: an operation of the control interface and the
     * flags of 7b.1, each at most once, each value by its 7b.2 pattern.
     * Which fields the operation takes is ApiOps's to answer.
     *
     * @param list<string> $args
     */
    public static function fromLocal(array $args): self
    {
        $op = $args[0] ?? '';
        if (!in_array($op, ApiOps::OPERATIONS, true)) {
            throw new InvalidArgumentException('control.php takes --call <json>, or one of ' . implode(', ', ApiOps::OPERATIONS) . ' and its fields');
        }
        $rest = array_slice($args, 1);
        if (count($rest) % 2 !== 0) {
            throw new InvalidArgumentException('control.php takes each field as --<field> <value>');
        }
        $fields = [];
        $seen = [];
        for ($i = 0; $i < count($rest); $i += 2) {
            [$flag, $value] = [$rest[$i], $rest[$i + 1]];
            if (!array_key_exists($flag, self::LOCAL_FLAGS)) {
                throw new InvalidArgumentException(sprintf('control.php does not take "%s"', self::printable($flag)));
            }
            if (isset($seen[$flag])) {
                throw new InvalidArgumentException(sprintf('control.php takes %s once', $flag));
            }
            $seen[$flag] = true;
            $name = self::LOCAL_FLAGS[$flag];
            self::checkValue($name, $value);
            $fields[] = [['text', $name], ['text', $value]];
        }

        return new self(['text', $op], 1, $fields, false, null, null, null, $op);
    }

    /**
     * The hook's argument, checked to be exactly what toArg() writes.
     *
     * @throws InvalidArgumentException naming what was refused
     */
    public static function fromArg(string $arg): self
    {
        if (strlen($arg) > self::MAX_ARG_BYTES || preg_match('/^[\x20-\x7e]*$/D', $arg) !== 1) {
            throw new InvalidArgumentException(sprintf('control.php --call takes printable ASCII of at most %d bytes', self::MAX_ARG_BYTES));
        }
        try {
            $doc = json_decode($arg, true, 8, JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            throw new InvalidArgumentException('control.php --call takes one JSON object');
        }
        $keys = ['op', 'ops', 'fields', 'more', 'caller_admin', 'caller_login', 'source_address'];
        if (!is_array($doc) || array_keys($doc) !== $keys) {
            throw new InvalidArgumentException('control.php --call takes {' . implode(', ', $keys) . '}');
        }
        if (!is_int($doc['ops']) || $doc['ops'] < 0 || !is_bool($doc['more']) || !is_bool($doc['caller_admin'])) {
            throw new InvalidArgumentException('control.php --call: ops is a count, more and caller_admin are bools');
        }
        $op = $doc['op'] === null ? null : self::decodeItem($doc['op'], self::MAX_OP_BYTES, 'op');
        if (($op === null) !== ($doc['ops'] === 0)) {
            throw new InvalidArgumentException('control.php --call: an operation is named exactly when ops is not 0');
        }
        $fields = null;
        if ($doc['fields'] !== null) {
            if (!is_array($doc['fields']) || !array_is_list($doc['fields']) || count($doc['fields']) > self::MAX_FIELDS) {
                throw new InvalidArgumentException(sprintf('control.php --call: fields is a list of at most %d', self::MAX_FIELDS));
            }
            $fields = [];
            foreach ($doc['fields'] as $pair) {
                if (!is_array($pair) || !array_is_list($pair) || count($pair) !== 2) {
                    throw new InvalidArgumentException('control.php --call: each field is [name, value]');
                }
                $name = self::decodeItem($pair[0], self::MAX_NAME_BYTES, 'a field name');
                if ($name[0] === 'nested') {
                    throw new InvalidArgumentException('control.php --call: a field name is a string');
                }
                $fields[] = [$name, self::decodeItem($pair[1], self::MAX_VALUE_BYTES, 'a field value')];
            }
        }
        $caller = [];
        foreach (['caller_login', 'source_address'] as $key) {
            if (!is_string($doc[$key]) || preg_match('/^(?:[0-9a-f]{2}){0,' . self::MAX_CALLER_BYTES . '}$/D', $doc[$key]) !== 1) {
                throw new InvalidArgumentException(sprintf('control.php --call: %s is lower-case hexadecimal', $key));
            }
            $caller[$key] = (string) hex2bin($doc[$key]);
        }

        return new self($op, $doc['ops'], $fields, $doc['more'], $doc['caller_admin'], $caller['caller_login'], $caller['source_address'], $op !== null && $op[0] === 'text' ? (string) $op[1] : 'relical');
    }

    /** The argument the hook hands to control.php after `--call`. */
    public function toArg(): string
    {
        if ($this->callerLogin === null || $this->sourceAddress === null) {
            throw new InvalidArgumentException('a local call runs with its own arguments, not --call');
        }

        return json_encode([
            'op' => $this->op === null ? null : self::encodeItem($this->op),
            'ops' => $this->ops,
            'fields' => $this->fields === null ? null : array_map(static fn (array $pair): array => [self::encodeItem($pair[0]), self::encodeItem($pair[1])], $this->fields),
            'more' => $this->more,
            'caller_admin' => (bool) $this->callerAdmin,
            'caller_login' => bin2hex($this->callerLogin),
            'source_address' => bin2hex($this->sourceAddress),
        ], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    }

    /** True for a call made on this server's command line (not through the hook). */
    public function isLocal(): bool
    {
        return $this->callerLogin === null;
    }

    /** What the hook answers under: the operation as Plesk gave it. */
    public function responseKey(): string
    {
        return $this->responseKey;
    }

    /** @return ?array{0: string, 1?: string|int} */
    public function op(): ?array
    {
        return $this->op;
    }

    public function operations(): int
    {
        return $this->ops;
    }

    /** @return ?list<array{0: array, 1: array}> null when the operation's element held text */
    public function fields(): ?array
    {
        return $this->fields;
    }

    public function hasMoreFields(): bool
    {
        return $this->more;
    }

    /** Whether Plesk's session said the caller is an administrator; null for a local call. */
    public function callerAdmin(): ?bool
    {
        return $this->callerAdmin;
    }

    public function callerLogin(): ?string
    {
        return $this->callerLogin;
    }

    public function sourceAddress(): ?string
    {
        return $this->sourceAddress;
    }

    /**
     * The printable ASCII string an item holds, or null when it holds
     * anything else.
     *
     * @param array{0: string, 1?: string|int} $item
     */
    public static function text(array $item): ?string
    {
        return $item[0] === 'text' && preg_match('/^[\x20-\x7e]*$/D', (string) $item[1]) === 1 ? (string) $item[1] : null;
    }

    /**
     * An item as the audit writes it (7b.1): the value as sent when it is
     * printable ASCII, else `{"refused": "not-a-string"}`, `{"refused":
     * "not-ascii", "hex", "bytes"}` or `{"refused": "too-long", "bytes"}`,
     * so the line is valid JSON whatever bytes Plesk passed.
     *
     * @param array{0: string, 1?: string|int} $item
     * @return string|array<string, string|int>
     */
    public static function audited(array $item): string|array
    {
        if ($item[0] === 'nested') {
            return ['refused' => 'not-a-string'];
        }
        if ($item[0] === 'long') {
            return ['refused' => 'too-long', 'bytes' => (int) $item[1]];
        }
        $text = self::text($item);

        return $text ?? ['refused' => 'not-ascii', 'hex' => bin2hex((string) $item[1]), 'bytes' => strlen((string) $item[1])];
    }

    /** Checks a field's value against its 7b.2 pattern; the message names the field. */
    public static function checkValue(string $name, string $value): void
    {
        $ok = match ($name) {
            'subscription_id', 'domain_id' => preg_match(self::ID, $value) === 1,
            'subscription_name', 'domain_name' => CoreRules::validDomain($value),
            'request_id' => preg_match(self::REQUEST_ID, $value) === 1,
            default => false,
        };
        if (!$ok) {
            throw new InvalidArgumentException(match ($name) {
                'subscription_id', 'domain_id' => sprintf('%s must be a Plesk id (digits, no leading zero)', $name),
                'subscription_name', 'domain_name' => sprintf('%s must be a domain name in lower case (an IDN in its xn-- form)', $name),
                'request_id' => 'request_id must be letters, digits, ".", "_", ":" and "-", starting with a letter or digit, at most 128',
                default => sprintf('"%s" is not a field of the control interface', self::printable($name)),
            });
        }
    }

    /** For messages: never echo control characters or other bytes back. */
    public static function printable(string $value): string
    {
        return substr((string) preg_replace('/[^\x20-\x7e]/', '?', $value), 0, 64);
    }

    /** @return array{0: string, 1: string|int} */
    private static function item(string $value, int $max): array
    {
        return strlen($value) > $max ? ['long', strlen($value)] : ['text', $value];
    }

    private static function cap(string $value, int $max): string
    {
        return substr($value, 0, $max);
    }

    /**
     * @param array{0: string, 1?: string|int} $item
     * @return string|array<string, int|bool>
     */
    private static function encodeItem(array $item): string|array
    {
        return match ($item[0]) {
            'text' => bin2hex((string) $item[1]),
            'long' => ['long' => (int) $item[1]],
            default => ['nested' => true],
        };
    }

    /** @return array{0: string, 1?: string|int} */
    private static function decodeItem(mixed $value, int $max, string $what): array
    {
        if (is_string($value)) {
            if (preg_match('/^(?:[0-9a-f]{2}){0,' . $max . '}$/D', $value) !== 1) {
                throw new InvalidArgumentException(sprintf('control.php --call: %s is lower-case hexadecimal of at most %d bytes', $what, $max));
            }

            return ['text', (string) hex2bin($value)];
        }
        if ($value === ['nested' => true]) {
            return ['nested'];
        }
        if (is_array($value) && array_keys($value) === ['long'] && is_int($value['long']) && $value['long'] > $max) {
            return ['long', $value['long']];
        }
        throw new InvalidArgumentException(sprintf('control.php --call: %s is a string, {"long": N} or {"nested": true}', $what));
    }
}
