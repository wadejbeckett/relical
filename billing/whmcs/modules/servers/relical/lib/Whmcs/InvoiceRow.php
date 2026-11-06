<?php

// SPDX-License-Identifier: GPL-3.0-or-later

declare(strict_types=1);

namespace WHMCS\Module\Server\Relical\Whmcs;

/** An invoice (tblinvoices); amounts in cents of the client's currency. */
final class InvoiceRow
{
    public function __construct(
        public readonly int $id,
        public readonly int $clientId,
        public readonly ?string $date,
        public readonly ?string $dueDate,
        public readonly ?string $datePaid,
        public readonly string $status,
        public readonly int $subtotalCents,
        public readonly int $creditCents,
        public readonly int $totalCents,
        public readonly string $paymentMethod,
    ) {
    }
}
