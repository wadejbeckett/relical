<?php

// SPDX-License-Identifier: GPL-3.0-or-later

declare(strict_types=1);

namespace WHMCS\Module\Server\Relical\Whmcs;

/**
 * A currency (tblcurrencies). $rate is WHMCS's rate against the default
 * currency as an exact decimal string without trailing zeros ("0.05"), never
 * a float, so a converted price can be rounded up to the cent exactly.
 * $prefix, $suffix and $format are how WHMCS shows an amount in it (format
 * 1: 1234.56, 2: 1,234.56, 3: 1.234,56, 4: 1,234), for the client page;
 * $prefix and $suffix also in text for the administrator.
 */
final class CurrencyRow
{
    public function __construct(
        public readonly int $id,
        public readonly string $code,
        public readonly string $rate,
        public readonly bool $isDefault,
        public readonly string $prefix = '',
        public readonly string $suffix = '',
        public readonly int $format = 1,
    ) {
    }
}
