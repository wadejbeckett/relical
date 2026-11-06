<?php

// SPDX-License-Identifier: GPL-3.0-or-later

declare(strict_types=1);

namespace WHMCS\Module\Server\Relical\Whmcs;

/**
 * A billable item (tblbillableitems): $quantity is the hours or quantity
 * column as an exact decimal string, $invoiceAction WHMCS's stored code for
 * the AddBillableItem invoiceaction.
 */
final class BillableItemRow
{
    public function __construct(
        public readonly int $id,
        public readonly int $clientId,
        public readonly string $description,
        public readonly string $quantity,
        public readonly int $amountCents,
        public readonly int $invoiceAction,
        public readonly ?string $dueDate,
        public readonly int $invoiceCount,
    ) {
    }
}
