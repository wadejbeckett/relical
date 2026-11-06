<?php

// SPDX-License-Identifier: GPL-3.0-or-later

declare(strict_types=1);

namespace WHMCS\Module\Server\Relical\Whmcs;

/**
 * One invoice line (tblinvoiceitems). For a product addon's line $type is
 * "Addon", $relId the tblhostingaddons id and $dueDate the period start
 * (plan 5.2); $amountCents is negative on a discount line.
 */
final class InvoiceItemRow
{
    public function __construct(
        public readonly int $id,
        public readonly int $invoiceId,
        public readonly int $clientId,
        public readonly string $type,
        public readonly int $relId,
        public readonly string $description,
        public readonly int $amountCents,
        public readonly bool $taxed,
        public readonly ?string $dueDate,
        public readonly string $paymentMethod,
        public readonly bool $cancelled,
    ) {
    }
}
