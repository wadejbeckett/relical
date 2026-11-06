<?php

// SPDX-License-Identifier: GPL-3.0-or-later

declare(strict_types=1);

namespace WHMCS\Module\Server\Relical\Whmcs;

/**
 * A product addon's definition (tbladdons). $packages is kept as WHMCS
 * stores it, because its list format is not yet confirmed (plan 5.3 item 15).
 */
final class AddonProductRow
{
    public function __construct(
        public readonly int $id,
        public readonly string $name,
        public readonly string $packages,
        public readonly string $billingCycle,
        public readonly bool $allowQty,
        public readonly bool $suspendProduct,
        public readonly string $type,
        public readonly string $module,
        public readonly bool $prorate,
        public readonly bool $hidden,
        public readonly bool $retired,
    ) {
    }
}
