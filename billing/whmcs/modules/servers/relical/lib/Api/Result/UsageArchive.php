<?php

// SPDX-License-Identifier: GPL-3.0-or-later

declare(strict_types=1);

namespace WHMCS\Module\Server\Relical\Api\Result;

use WHMCS\Module\Server\Relical\Api\Exception\MalformedResponseException;

/**
 * One domains[] entry of the usage document (contract 4.5): a domain whose
 * archive is active or frozen, or blocked (two archives carry its binding:
 * no archive id, zero sizes, null times, until an administrator resolves it).
 *
 * Sizes are bytes. $storedBytes is the space the archive occupies at its
 * destination, $archivedBytes the size of the distinct messages in it, and
 * $bytesAtProvider equals $storedBytes when the destination owner is the
 * provider, else 0. A measured time is null while nothing was measured.
 */
final class UsageArchive
{
    /**
     * @param list<string> $enabledBy
     * @param list<string> $frozenBy
     */
    private function __construct(
        public readonly DomainRef $domain,
        public readonly NamedRef $subscription,
        public readonly Account $account,
        public readonly ?string $archiveId,
        public readonly string $state,
        public readonly ?string $blockedReason,
        public readonly array $enabledBy,
        public readonly array $frozenBy,
        public readonly string $mode,
        public readonly string $destinationOwner,
        public readonly int $archivedBytes,
        public readonly ?string $archivedBytesMeasuredAt,
        public readonly int $storedBytes,
        public readonly ?string $storedBytesMeasuredAt,
        public readonly int $bytesAtProvider,
        public readonly ?string $lastRun,
        public readonly ?string $lastSuccess,
    ) {
    }

    public static function read(Reader $entry): self
    {
        $archive = $entry->object('archive');
        $state = $archive->oneOf('state', 'active', 'frozen', 'blocked');
        $id = $archive->nullableString('id');
        if ($id === null && $state !== 'blocked') {
            throw new MalformedResponseException('a usage entry in state ' . $state . ' has no archive id');
        }
        $raw = $archive->raw();

        return new self(
            DomainRef::read($entry->object('domain')),
            NamedRef::read($entry->object('subscription')),
            Account::read($entry->object('account')),
            $id,
            $state,
            $state === 'blocked' && array_key_exists('blocked_reason', $raw) ? $archive->string('blocked_reason') : null,
            $archive->strings('enabled_by'),
            $archive->strings('frozen_by'),
            $archive->string('mode'),
            $archive->string('destination_owner'),
            $archive->count('archived_bytes'),
            $archive->nullableTime('archived_bytes_measured_at'),
            $archive->count('stored_bytes'),
            $archive->nullableTime('stored_bytes_measured_at'),
            $archive->count('bytes_at_provider'),
            $archive->nullableTime('last_run'),
            $archive->nullableTime('last_success'),
        );
    }
}
