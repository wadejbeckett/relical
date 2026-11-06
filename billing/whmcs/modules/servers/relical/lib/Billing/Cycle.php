<?php

// SPDX-License-Identifier: GPL-3.0-or-later

declare(strict_types=1);

namespace WHMCS\Module\Server\Relical\Billing;

/**
 * Months in a WHMCS recurring billing cycle (`tblhostingaddons.billingcycle`).
 *
 * One-time and free addons have no recurring period to carry storage and
 * are refused (plan D3.3, Cycles); so is any cycle this table does not know.
 */
final class Cycle
{
    /** @var array<string, int> keyed by the cycle name in lower case, letters only */
    private const MONTHS = [
        'monthly' => 1,
        'quarterly' => 3,
        'semiannually' => 6,
        'annually' => 12,
        'biennially' => 24,
        'triennially' => 36,
    ];

    /** @var list<string> */
    private const NOT_RECURRING = ['onetime', 'free', 'freeaccount'];

    private function __construct()
    {
    }

    /**
     * "Monthly" -> 1, "Quarterly" -> 3, "Semi-Annually" -> 6, "Annually" -> 12,
     * "Biennially" -> 24, "Triennially" -> 36. Case, spaces and hyphens are
     * ignored ("semiannually" is how WHMCS's pricing keys spell it).
     *
     * @throws \InvalidArgumentException for one-time, free or unknown cycles
     */
    public static function months(string $cycle): int
    {
        $key = strtolower((string) preg_replace('/[\s-]+/', '', $cycle));
        if (isset(self::MONTHS[$key])) {
            return self::MONTHS[$key];
        }
        if (in_array($key, self::NOT_RECURRING, true)) {
            throw new \InvalidArgumentException(
                'A one-time or free billing cycle cannot carry the storage charge: "' . $cycle . '"'
            );
        }

        throw new \InvalidArgumentException('Unknown billing cycle: "' . $cycle . '"');
    }
}
