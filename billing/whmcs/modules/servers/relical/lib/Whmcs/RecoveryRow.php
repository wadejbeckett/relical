<?php

// SPDX-License-Identifier: GPL-3.0-or-later

declare(strict_types=1);

namespace WHMCS\Module\Server\Relical\Whmcs;

/**
 * One row of mod_relical_recoveries: a recovery fee raised for a held
 * archive (plan D4). It opens the held-archive guard (plan D2.2) once it is
 * paid, for the client it was raised for and, when it names one, for that
 * Pending addon only; it is used by the addon whose create resumes the
 * archive. A recovery WHMCS will never ask the client to pay (its billable
 * item was never raised, was set not to be invoiced, or went only on
 * cancelled invoices) is void, with the reason. A paid fee the
 * administrator credited to the client (a fee paid twice, or paid after
 * Plesk let go of the archive) is credited: it opens no guard and stops no
 * other fee. The server record and the purge date are Plesk's when it was
 * raised. Times are 'Y-m-d H:i:s' in the WHMCS installation's time zone.
 */
final class RecoveryRow
{
    public function __construct(
        public readonly int $id,
        public readonly string $archiveId,
        public readonly string $domainGuid,
        public readonly string $domainName,
        public readonly int $clientId,
        public readonly ?int $pendingAddonId,
        public readonly ?int $billableId,
        public readonly ?int $invoiceId,
        public readonly int $amountCents,
        public readonly string $currencyCode,
        public readonly string $raisedBy,
        public readonly string $raisedAt,
        public readonly ?string $paidAt,
        public readonly ?string $usedAt,
        public readonly ?string $voidedAt = null,
        public readonly ?string $voidReason = null,
        public readonly ?int $serverId = null,
        public readonly ?string $purgeDue = null,
        public readonly ?string $creditedAt = null,
        public readonly ?string $creditedBy = null,
    ) {
    }

    /**
     * Whether this recovery stops another being raised for its archive
     * (Billing\Recovery): neither used nor credited, and either not void or
     * paid all the same (a void fee the client paid is a fee paid).
     */
    public function blocks(): bool
    {
        return $this->usedAt === null && $this->creditedAt === null
            && ($this->voidedAt === null || $this->paidAt !== null);
    }

    /** Whether the fee is paid and neither used nor credited: one that can still open the guard. */
    public function paidUnused(): bool
    {
        return $this->paidAt !== null && $this->usedAt === null && $this->creditedAt === null;
    }
}
