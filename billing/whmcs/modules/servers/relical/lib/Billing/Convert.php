<?php

// SPDX-License-Identifier: GPL-3.0-or-later

declare(strict_types=1);

namespace WHMCS\Module\Server\Relical\Billing;

/**
 * A price in the installation's default currency converted with WHMCS's own
 * rate for another currency (`tblcurrencies.rate`, units of that currency per
 * unit of the default one; plan D3.2).
 *
 * The rate stays a decimal string and the product is exact integer
 * arithmetic; the result is rounded up to the cent, never down.
 */
final class Convert
{
    /** 10^0 .. 10^18: every power of ten that fits a 64-bit integer. */
    private const MAX_SCALE = 18;

    private function __construct()
    {
    }

    /**
     * ceil($defaultCents x $rate) in cents of the other currency:
     * 1000 x "0.05" -> 50, 33 x "0.05" -> 2 (1.65 rounded up).
     *
     * @throws \InvalidArgumentException on negative cents, or a rate that is
     *                                   not a positive plain decimal
     * @throws \OverflowException        when the product does not fit
     */
    public static function cents(int $defaultCents, string $rate): int
    {
        if ($defaultCents < 0) {
            throw new \InvalidArgumentException('An amount to convert cannot be negative: ' . $defaultCents);
        }
        [$numerator, $scale] = self::parseRate($rate);

        if ($defaultCents !== 0 && $numerator > intdiv(PHP_INT_MAX, $defaultCents)) {
            throw new \OverflowException('Converted amount too large: ' . $defaultCents . ' x ' . $rate);
        }
        $product = $defaultCents * $numerator;
        $divisor = 10 ** $scale;

        $cents = intdiv($product, $divisor);
        if ($product % $divisor !== 0) {
            $cents++;
        }

        return $cents;
    }

    /**
     * The rate as an integer numerator over 10^scale, trailing zeros of the
     * fraction removed ("0.05000" -> [5, 2]).
     *
     * @return array{int, int}
     */
    private static function parseRate(string $rate): array
    {
        if (preg_match('/^(0|[1-9][0-9]*)(?:\.([0-9]+))?$/D', $rate, $m) !== 1) {
            throw new \InvalidArgumentException('Not a plain decimal rate: "' . $rate . '"');
        }
        $fraction = rtrim($m[2] ?? '', '0');
        if (strlen($fraction) > self::MAX_SCALE) {
            throw new \InvalidArgumentException('Rate has more decimals than can be computed exactly: "' . $rate . '"');
        }
        $digits = ltrim($m[1] . $fraction, '0');
        if ($digits === '') {
            throw new \InvalidArgumentException('A rate must be above zero: "' . $rate . '"');
        }
        $max = (string) PHP_INT_MAX;
        if (strlen($digits) > strlen($max)
            || (strlen($digits) === strlen($max) && strcmp($digits, $max) > 0)) {
            throw new \OverflowException('Rate too large: "' . $rate . '"');
        }

        return [(int) $digits, strlen($fraction)];
    }
}
