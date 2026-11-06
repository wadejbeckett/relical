<?php

// SPDX-License-Identifier: GPL-3.0-or-later

declare(strict_types=1);

namespace WHMCS\Module\Server\Relical\Whmcs;

/** An invoice as GetInvoice gives it: its status and its lines. */
final class ApiInvoice
{
    public const PAID = 'Paid';

    /**
     * @param list<ApiInvoiceLine> $lines
     */
    public function __construct(
        public readonly int $id,
        public readonly string $status,
        public readonly array $lines,
    ) {
    }

    public function isPaid(): bool
    {
        return $this->status === self::PAID;
    }

    /** @return list<int> */
    public function lineIds(): array
    {
        return array_map(static fn (ApiInvoiceLine $l): int => $l->id, $this->lines);
    }

    public function hasLine(int $itemId): bool
    {
        return in_array($itemId, $this->lineIds(), true);
    }
}
