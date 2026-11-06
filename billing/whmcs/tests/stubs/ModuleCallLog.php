<?php

declare(strict_types=1);

namespace Relical\Whmcs\Tests\Stubs;

/**
 * What logModuleCall() was given, in order. masked() applies $replaceVars the
 * way the module log does, so a test can prove a secret never reaches it.
 */
final class ModuleCallLog
{
    /** @var list<array{module: string, action: string, request: mixed, response: mixed, processed: mixed, replaceVars: array<int, string>}> */
    private static array $entries = [];

    /** @param array<int, string> $replaceVars */
    public static function record(
        string $module,
        string $action,
        mixed $request,
        mixed $response,
        mixed $processed,
        array $replaceVars
    ): void {
        self::$entries[] = [
            'module' => $module,
            'action' => $action,
            'request' => $request,
            'response' => $response,
            'processed' => $processed,
            'replaceVars' => $replaceVars,
        ];
    }

    /** @return list<array{module: string, action: string, request: mixed, response: mixed, processed: mixed, replaceVars: array<int, string>}> */
    public static function entries(): array
    {
        return self::$entries;
    }

    /**
     * The stored text of one entry (request, response and processed data)
     * after every non-empty $replaceVars value, longest first, is replaced by
     * "***".
     */
    public static function masked(int $index): string
    {
        $entry = self::$entries[$index] ?? null;
        if ($entry === null) {
            throw new \OutOfRangeException(sprintf('no module log entry %d', $index));
        }
        $masks = array_values(array_filter($entry['replaceVars'], static fn (string $v): bool => $v !== ''));
        usort($masks, static fn (string $a, string $b): int => strlen($b) <=> strlen($a));

        return str_replace(
            $masks,
            '***',
            print_r($entry['request'], true) . ' ' . print_r($entry['response'], true) . ' '
                . print_r($entry['processed'], true)
        );
    }

    public static function reset(): void
    {
        self::$entries = [];
    }
}
