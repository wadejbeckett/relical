<?php

declare(strict_types=1);

namespace Relical\Whmcs\Tests\Stubs;

/**
 * What logActivity() was given, in order. failNext() makes the next call
 * throw instead, for a test of a fault that escapes the code under test.
 */
final class ActivityLog
{
    /** @var list<array{message: string, userId: int}> */
    private static array $entries = [];

    private static ?\Throwable $failure = null;

    public static function record(string $message, int $userId): void
    {
        if (self::$failure !== null) {
            $failure = self::$failure;
            self::$failure = null;
            throw $failure;
        }
        self::$entries[] = ['message' => $message, 'userId' => $userId];
    }

    public static function failNext(\Throwable $failure): void
    {
        self::$failure = $failure;
    }

    /** @return list<array{message: string, userId: int}> */
    public static function entries(): array
    {
        return self::$entries;
    }

    /** @return list<string> */
    public static function messages(): array
    {
        return array_column(self::$entries, 'message');
    }

    public static function reset(): void
    {
        self::$entries = [];
        self::$failure = null;
    }
}
