<?php

// SPDX-License-Identifier: GPL-3.0-or-later

declare(strict_types=1);

namespace WHMCS\Module\Server\Relical\Whmcs;

/**
 * What the scope guard reads of an invoice line before it has passed it
 * (plan D8): its id, its type, its relid and its client; never its text or
 * amount.
 */
final class InvoiceLineRef
{
    public function __construct(
        public readonly int $id,
        public readonly string $type,
        public readonly int $relId,
        public readonly int $clientId,
    ) {
    }
}
