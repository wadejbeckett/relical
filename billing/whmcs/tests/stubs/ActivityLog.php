<?php

declare(strict_types=1);

namespace Relical\Whmcs\Tests\Stubs;

/** What logActivity() was given, in order. */
final class ActivityLog
{
    /** @var list<array{message: string, userId: int}> */
    private static array $entries = [];

    public static function record(string $message, int $userId): void
    {
        self::$entries[] = ['message' => $message, 'userId' => $userId];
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
    }
}
