<?php

// SPDX-License-Identifier: GPL-3.0-or-later

declare(strict_types=1);

namespace WHMCS\Module\Server\Relical\Whmcs;

/** One line of an invoice as GetInvoice gives it; the amount in cents. */
final class ApiInvoiceLine
{
    public function __construct(
        public readonly int $id,
        public readonly string $type,
        public readonly int $relId,
        public readonly string $description,
        public readonly int $amountCents,
        public readonly bool $taxed,
    ) {
    }
}
