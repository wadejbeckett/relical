<?php

declare(strict_types=1);

namespace Relical\Whmcs\Tests\Stubs;

/**
 * What a hooks.php registered through add_hook(). WHMCS keeps the callable and
 * calls it when the hook point fires; fire() does the same for a test, in
 * priority order (lower first, then registration order).
 */
final class HookRegistry
{
    /** @var array<string, list<array{priority: int, function: callable|string}>> */
    private static array $hooks = [];

    /** @param callable|string $function */
    public static function register(string $hookPoint, int $priority, $function): void
    {
        self::$hooks[$hookPoint][] = ['priority' => $priority, 'function' => $function];
    }

    /** @return array<string, list<array{priority: int, function: callable|string}>> */
    public static function all(): array
    {
        return self::$hooks;
    }

    /** @return list<array{priority: int, function: callable|string}> */
    public static function for(string $hookPoint): array
    {
        return self::$hooks[$hookPoint] ?? [];
    }

    /**
     * Calls every function registered for $hookPoint with $vars and returns
     * their answers in the order they ran.
     *
     * @param array<string, mixed> $vars
     * @return list<mixed>
     */
    public static function fire(string $hookPoint, array $vars = []): array
    {
        $hooks = self::for($hookPoint);
        $order = array_keys($hooks);
        usort(
            $order,
            static fn (int $a, int $b): int => [$hooks[$a]['priority'], $a] <=> [$hooks[$b]['priority'], $b]
        );

        $answers = [];
        foreach ($order as $i) {
            $function = $hooks[$i]['function'];
            if (!is_callable($function)) {
                throw new \LogicException(sprintf('hook %s registered something that cannot be called', $hookPoint));
            }
            $answers[] = $function($vars);
        }

        return $answers;
    }

    public static function reset(): void
    {
        self::$hooks = [];
    }
}
