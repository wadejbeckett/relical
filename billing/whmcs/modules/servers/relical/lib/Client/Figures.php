<?php

// SPDX-License-Identifier: GPL-3.0-or-later

declare(strict_types=1);

namespace WHMCS\Module\Server\Relical\Client;

use WHMCS\Module\Server\Relical\Billing\Blocks;
use WHMCS\Module\Server\Relical\Whmcs\CurrencyRow;

/**
 * Amounts and sizes as the client area shows them. An amount is shown to
 * the cent in the currency's own prefix, suffix and separators, never
 * rounded; space used is cut, never raised, to one decimal of a GB, and
 * space billed is shown exactly.
 */
final class Figures
{
    private function __construct()
    {
    }

    /** `R1,250.00`, `€8.00`, `12.50 EUR` (without prefix or suffix: the code before the figure). */
    public static function money(int $cents, CurrencyRow $currency): string
    {
        if ($cents < 0) {
            throw new \InvalidArgumentException('A price shown to a client is never negative');
        }
        [$thousands, $decimal] = match ($currency->format) {
            2, 4 => [',', '.'],
            3 => ['.', ','],
            default => ['', '.'],
        };
        $whole = number_format(intdiv($cents, 100), 0, '', $thousands);
        $figure = $whole . $decimal . str_pad((string) ($cents % 100), 2, '0', STR_PAD_LEFT);
        if ($currency->prefix === '' && $currency->suffix === '') {
            return $currency->code . ' ' . $figure;
        }

        return $currency->prefix . $figure . $currency->suffix;
    }

    /** Bytes as GB with one decimal, cut: `141.7`. */
    public static function usedGb(int $bytes): string
    {
        $tenths = intdiv(max(0, $bytes), Blocks::BYTES_PER_GB / 10);

        return intdiv($tenths, 10) . '.' . ($tenths % 10);
    }

    /** Bytes as GB, exactly, without trailing zeros: `200`, `0.5`. */
    public static function exactGb(int $bytes): string
    {
        $whole = intdiv($bytes, Blocks::BYTES_PER_GB);
        $rest = $bytes % Blocks::BYTES_PER_GB;
        if ($rest === 0) {
            return (string) $whole;
        }

        return $whole . '.' . rtrim(str_pad((string) $rest, 9, '0', STR_PAD_LEFT), '0');
    }
}
