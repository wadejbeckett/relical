<?php

declare(strict_types=1);

namespace Relical\Whmcs\Tests\Stubs;

/**
 * The localAPI() double: every call is recorded, and every answer comes from
 * the test's own script. A test scripts a command with answer(), either as a
 * fixed array or as a function of the values sent; answers queued for one
 * command are given in order and the last one repeats. A command the test did
 * not script is a failure of the test, never a made-up answer, so no code path
 * can pass on a reply WHMCS was never shown to give.
 */
final class LocalApi
{
    /** @var list<array{command: string, values: array<string, mixed>, admin: string}> */
    private static array $calls = [];

    /** @var array<string, list<array<string, mixed>|\Closure(array<string, mixed>): array<string, mixed>>> */
    private static array $script = [];

    /** @var array<string, int> */
    private static array $served = [];

    /**
     * @param array<string, mixed>|\Closure(array<string, mixed>): array<string, mixed> $answer
     */
    public static function answer(string $command, array|\Closure $answer): void
    {
        self::$script[$command][] = $answer;
    }

    /**
     * @param array<string, mixed> $values
     * @return array<string, mixed>
     */
    public static function call(string $command, array $values, string $admin): array
    {
        self::$calls[] = ['command' => $command, 'values' => $values, 'admin' => $admin];

        $answers = self::$script[$command] ?? [];
        if ($answers === []) {
            throw new \LogicException(sprintf('localAPI %s was called but the test scripted no answer for it', $command));
        }
        $index = min(self::$served[$command] ?? 0, count($answers) - 1);
        self::$served[$command] = $index + 1;

        $answer = $answers[$index];

        return $answer instanceof \Closure ? $answer($values) : $answer;
    }

    /** @return list<array{command: string, values: array<string, mixed>, admin: string}> */
    public static function calls(): array
    {
        return self::$calls;
    }

    /** @return list<array{command: string, values: array<string, mixed>, admin: string}> */
    public static function callsOf(string $command): array
    {
        return array_values(array_filter(
            self::$calls,
            static fn (array $call): bool => $call['command'] === $command
        ));
    }

    public static function reset(): void
    {
        self::$calls = [];
        self::$script = [];
        self::$served = [];
    }
}
