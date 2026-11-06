<?php

// SPDX-License-Identifier: GPL-3.0-or-later

declare(strict_types=1);

namespace WHMCS\Module\Server\Relical\Api\Result;

/**
 * One held_archives[] entry of the usage document (contract 4.5): an archive
 * that is kept but no longer archives, with the domain, subscription and
 * account it last belonged to, why and since when it is held, when it is
 * due to be purged, and its sizes in bytes.
 */
final class HeldArchive
{
    private function __construct(
        public readonly string $archiveId,
        public readonly DomainRef $lastDomain,
        public readonly NamedRef $lastSubscription,
        public readonly Account $lastAccount,
        public readonly string $heldReason,
        public readonly string $heldSince,
        public readonly string $purgeDue,
        public readonly string $destinationOwner,
        public readonly int $archivedBytes,
        public readonly int $storedBytes,
        public readonly int $bytesAtProvider,
    ) {
    }

    public static function read(Reader $entry): self
    {
        return new self(
            $entry->string('archive'),
            DomainRef::read($entry->object('last_domain')),
            NamedRef::read($entry->object('last_subscription')),
            Account::read($entry->object('last_account')),
            $entry->string('held_reason'),
            $entry->time('held_since'),
            $entry->time('purge_due'),
            $entry->string('destination_owner'),
            $entry->count('archived_bytes'),
            $entry->count('stored_bytes'),
            $entry->count('bytes_at_provider'),
        );
    }
}
