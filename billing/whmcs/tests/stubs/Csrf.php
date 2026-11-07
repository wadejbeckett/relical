<?php

declare(strict_types=1);

namespace Relical\Whmcs\Tests\Stubs;

/**
 * WHMCS's CSRF token in the client area, doubled: generate_token() hands
 * out TOKEN and check_token() accepts a request while $valid is true. The
 * real check_token() stops a request whose token is wrong; the double
 * throws instead, so a test sees that nothing after it ran.
 */
final class Csrf
{
    public const TOKEN = 'example-csrf-token';

    public static bool $valid = true;

    /** @var list<string> the token type of every check, in order */
    private static array $checks = [];

    public static function check(string $type): void
    {
        self::$checks[] = $type;
        if (!self::$valid) {
            throw new \RuntimeException('Invalid CSRF Protection Token');
        }
    }

    /** @return list<string> */
    public static function checks(): array
    {
        return self::$checks;
    }

    public static function reset(): void
    {
        self::$valid = true;
        self::$checks = [];
    }
}
