<?php

// SPDX-License-Identifier: GPL-3.0-or-later

declare(strict_types=1);

namespace WHMCS\Module\Server\Relical\Whmcs;

/**
 * A product addon on a client's service (tblhostingaddons). Amounts are in
 * cents of the client's currency; a date WHMCS leaves empty (0000-00-00) is
 * null.
 */
final class AddonRow
{
    public function __construct(
        public readonly int $id,
        public readonly int $serviceId,
        public readonly int $addonProductId,
        public readonly int $clientId,
        public readonly int $serverId,
        public readonly string $name,
        public readonly int $qty,
        public readonly int $recurringCents,
        public readonly string $billingCycle,
        public readonly string $status,
        public readonly ?string $regDate,
        public readonly ?string $nextDueDate,
        public readonly ?string $nextInvoiceDate,
        public readonly ?string $prorataDate,
        public readonly ?string $terminationDate,
        public readonly string $paymentMethod,
    ) {
    }
}
