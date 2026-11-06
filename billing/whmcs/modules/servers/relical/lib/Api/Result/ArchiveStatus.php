<?php

// SPDX-License-Identifier: GPL-3.0-or-later

declare(strict_types=1);

namespace WHMCS\Module\Server\Relical\Api\Result;

use WHMCS\Module\Server\Relical\Api\Exception\MalformedResponseException;

/**
 * The answer of the archive-get shape (contract 7b.2): the answer to
 * archive-get and to every control call (archive-enable, archive-freeze,
 * archive-unfreeze, archive-end).
 *
 * $state is the extension's resolution now; $coreState what the core last
 * recorded (active, frozen, held, or null for a domain that never had an
 * archive); they differ until the next archive run. $changed says whether
 * this call changed the domain record (always false for archive-get), and
 * $overridden whether an administrator switch decided the effective state.
 * $movedFrom is the subscription the call named when the domain now belongs
 * to another subscription of the same account; the answer is about the
 * domain where it now is.
 */
final class ArchiveStatus
{
    /**
     * @param list<string> $enabledBy
     * @param list<string> $frozenBy
     * @param array<array-key, mixed> $raw
     */
    private function __construct(
        public readonly string $operation,
        public readonly NamedRef $subscription,
        public readonly string $panelStatus,
        public readonly DomainRef $domain,
        public readonly bool $on,
        public readonly string $state,
        public readonly array $enabledBy,
        public readonly array $frozenBy,
        public readonly Sources $sources,
        public readonly string $mode,
        public readonly string $destinationOwner,
        public readonly ?string $archiveId,
        public readonly ?string $coreState,
        public readonly ?string $coreStateAt,
        public readonly ?string $onSince,
        public readonly ?string $frozenSince,
        public readonly ?string $heldSince,
        public readonly ?string $lastRun,
        public readonly ?string $lastSuccess,
        public readonly ?HeldArchiveRef $heldArchive,
        public readonly string $applies,
        public readonly ?string $requestId,
        public readonly bool $changed,
        public readonly bool $overridden,
        public readonly ?NamedRef $movedFrom,
        private readonly array $raw,
    ) {
    }

    /** @param array<array-key, mixed> $answer */
    public static function fromAnswer(string $operation, array $answer): self
    {
        $object = Reader::of($answer, 'the answer to ' . $operation);
        $subscription = $object->object('subscription');
        $archive = $object->object('archive');
        $request = $object->object('request');
        $heldArchive = $object->nullableObject('held_archive');
        $movedFrom = $object->optionalObject('moved_from');
        $coreState = $archive->nullableString('core_state');
        if ($coreState !== null && !in_array($coreState, ['active', 'frozen', 'held'], true)) {
            throw new MalformedResponseException('the answer to ' . $operation . ' has an unknown core_state');
        }

        return new self(
            $operation,
            NamedRef::read($subscription),
            $subscription->oneOf('panel_status', 'active', 'suspended'),
            DomainRef::read($object->object('domain')),
            $archive->bool('on'),
            $archive->oneOf('state', 'active', 'frozen', 'off'),
            $archive->strings('enabled_by'),
            $archive->strings('frozen_by'),
            Sources::read($archive->object('sources')),
            $archive->string('mode'),
            $archive->string('destination_owner'),
            $archive->nullableString('archive_id'),
            $coreState,
            $archive->nullableTime('core_state_at'),
            $archive->nullableTime('on_since'),
            $archive->nullableTime('frozen_since'),
            $archive->nullableTime('held_since'),
            $archive->nullableTime('last_run'),
            $archive->nullableTime('last_success'),
            $heldArchive === null ? null : HeldArchiveRef::read($heldArchive),
            $object->string('applies'),
            $request->nullableString('request_id'),
            $request->bool('changed'),
            $object->bool('overridden'),
            $movedFrom === null ? null : NamedRef::read($movedFrom),
            $answer,
        );
    }

    /**
     * Whether an archive of this domain (same GUID) is held: the core
     * recorded it held, or a held archive names this domain last (plan D2,
     * the recovery guard).
     */
    public function isHeld(): bool
    {
        return $this->coreState === 'held' || $this->heldArchive !== null;
    }

    /** @return array<array-key, mixed> the answer as decoded */
    public function raw(): array
    {
        return $this->raw;
    }
}
