<?php

// SPDX-License-Identifier: GPL-3.0-or-later

declare(strict_types=1);

namespace WHMCS\Module\Server\Relical\Billing;

/**
 * Money is integer cents throughout (plan 4.1). This is the only place a
 * decimal amount string becomes cents and cents become a decimal string.
 *
 * A setting with more than two decimals is refused, never rounded; any
 * product or sum that would not fit an integer is refused, never wrapped.
 */
final class Money
{
    private function __construct()
    {
    }

    /**
     * Cents for a non-negative decimal amount with at most two decimals:
     * "10", "10.0", "10.00" and "1320.00" are accepted; "10.005", "-1",
     * "1,320.00", "1e3", ".5", "10." and " 10" are refused.
     *
     * @throws \InvalidArgumentException when the string is not such an amount
     * @throws \OverflowException        when the amount does not fit
     */
    public static function parse(string $amount): int
    {
        if (preg_match('/^(0|[1-9][0-9]*)(?:\.([0-9]{1,2}))?$/D', $amount, $m) !== 1) {
            throw new \InvalidArgumentException(
                'Not an amount with at most two decimals: "' . $amount . '"'
            );
        }
        $whole = $m[1];
        $fraction = str_pad($m[2] ?? '', 2, '0');

        $maxWhole = (string) intdiv(PHP_INT_MAX, 100);
        $tooLarge = strlen($whole) > strlen($maxWhole)
            || (strlen($whole) === strlen($maxWhole) && strcmp($whole, $maxWhole) > 0)
            || ($whole === $maxWhole && (int) $fraction > PHP_INT_MAX % 100);
        if ($tooLarge) {
            throw new \OverflowException('Amount too large: "' . $amount . '"');
        }

        return ((int) $whole) * 100 + (int) $fraction;
    }

    /**
     * The decimal string WHMCS takes for an amount: 1000 -> "10.00",
     * 5 -> "0.05", -250 -> "-2.50".
     */
    public static function format(int $cents): string
    {
        if ($cents === PHP_INT_MIN) {
            throw new \OverflowException('Amount too small to format');
        }
        $sign = $cents < 0 ? '-' : '';
        $abs = abs($cents);

        return $sign . intdiv($abs, 100) . '.' . str_pad((string) ($abs % 100), 2, '0', STR_PAD_LEFT);
    }

    /**
     * $count units at $cents each.
     *
     * @throws \InvalidArgumentException on a negative price or count
     * @throws \OverflowException        when the product does not fit
     */
    public static function times(int $cents, int $count): int
    {
        if ($cents < 0 || $count < 0) {
            throw new \InvalidArgumentException('Price and count must not be negative');
        }
        if ($count !== 0 && $cents > intdiv(PHP_INT_MAX, $count)) {
            throw new \OverflowException('Amount too large: ' . $cents . ' x ' . $count);
        }

        return $cents * $count;
    }

    /**
     * The sum of non-negative amounts.
     *
     * @param list<int> $amounts
     *
     * @throws \InvalidArgumentException on a negative amount
     * @throws \OverflowException        when the sum does not fit
     */
    public static function sum(array $amounts): int
    {
        $total = 0;
        foreach ($amounts as $cents) {
            if ($cents < 0) {
                throw new \InvalidArgumentException('Amounts must not be negative: ' . $cents);
            }
            if ($cents > PHP_INT_MAX - $total) {
                throw new \OverflowException('Sum too large');
            }
            $total += $cents;
        }

        return $total;
    }
}
