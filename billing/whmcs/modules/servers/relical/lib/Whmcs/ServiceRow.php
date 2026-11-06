<?php

// SPDX-License-Identifier: GPL-3.0-or-later

declare(strict_types=1);

namespace WHMCS\Module\Server\Relical\Whmcs;

/** A client's hosting service (tblhosting). */
final class ServiceRow
{
    public function __construct(
        public readonly int $id,
        public readonly int $clientId,
        public readonly int $productId,
        public readonly int $serverId,
        public readonly string $domain,
        public readonly string $paymentMethod,
        public readonly string $billingCycle,
        public readonly ?string $nextDueDate,
        public readonly string $status,
    ) {
    }
}
