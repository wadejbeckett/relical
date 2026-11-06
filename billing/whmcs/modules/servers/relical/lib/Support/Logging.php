<?php

// SPDX-License-Identifier: GPL-3.0-or-later

declare(strict_types=1);

namespace WHMCS\Module\Server\Relical\Support;

/**
 * The one way the module writes WHMCS's module log (plan D5):
 * logModuleCall('relical', <operation>, <request>, <response>, <decoded>,
 * <replaceVars>). Every string in $replaceVars (the secret key) is replaced
 * by *** here, before WHMCS is given the entry, and WHMCS is also given
 * $replaceVars to scrub what it stores, so the key is masked whether or not
 * WHMCS's own masking runs. Outside WHMCS (no logModuleCall) nothing is
 * written.
 */
final class Logging
{
    private function __construct()
    {
    }

    /** @param list<string> $replaceVars */
    public static function moduleCall(string $action, string $request, string $response, mixed $processed, array $replaceVars): void
    {
        if (!function_exists('logModuleCall')) {
            return;
        }
        $masks = array_values(array_filter($replaceVars, static fn (string $value): bool => $value !== ''));
        usort($masks, static fn (string $a, string $b): int => strlen($b) <=> strlen($a));
        logModuleCall(
            Module::SERVER_MODULE,
            $action,
            self::mask($request, $masks),
            self::mask($response, $masks),
            self::mask($processed, $masks),
            $masks
        );
    }

    /**
     * @param list<string> $masks
     * @return mixed $value with every mask replaced by *** in every string, keys included
     */
    private static function mask(mixed $value, array $masks): mixed
    {
        if ($masks === []) {
            return $value;
        }
        if (is_string($value)) {
            return str_replace($masks, '***', $value);
        }
        if (is_array($value)) {
            $masked = [];
            foreach ($value as $key => $item) {
                $masked[is_string($key) ? str_replace($masks, '***', $key) : $key] = self::mask($item, $masks);
            }

            return $masked;
        }

        return $value;
    }
}
