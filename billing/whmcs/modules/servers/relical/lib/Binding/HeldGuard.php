<?php

// SPDX-License-Identifier: GPL-3.0-or-later

declare(strict_types=1);

namespace WHMCS\Module\Server\Relical\Binding;

use WHMCS\Module\Server\Relical\Api\ControlClient;
use WHMCS\Module\Server\Relical\Api\Result\Usage;
use WHMCS\Module\Server\Relical\Api\Target;
use WHMCS\Module\Server\Relical\Support\ServiceProperties;
use WHMCS\Module\Server\Relical\Whmcs\BindingRow;
use WHMCS\Module\Server\Relical\Whmcs\RecoveryRow;
use WHMCS\Module\Server\Relical\Whmcs\Repository;

/**
 * The held-archive guard (plan D2.2) and the module's one way to switch
 * archiving on. archive-enable on a domain whose held archive has the same
 * GUID resumes that archive (contract 7b.2), so before it is sent the
 * domain is read with archive-get, and the usage document's held_archives[]
 * is consulted when the caller has one: an archive held for the domain's
 * GUID keeps the guard closed unless mod_relical_recoveries holds a paid
 * recovery for that archive, raised for this addon's client and for no
 * other addon, and not used by any other create. The recovery is marked
 * used by this addon before archive-enable is sent, in one transaction for
 * every held archive, so it opens the guard for one addon and one hold only:
 * the same addon may repeat a create that failed for the same hold, and no
 * second route (another addon, another order, the same addon after a later
 * hold) can resume the archive with it.
 */
final class HeldGuard
{
    /** @var \Closure(): \DateTimeImmutable */
    private readonly \Closure $now;

    /** @param (\Closure(): \DateTimeImmutable)|null $now WHMCS's local time by default */
    public function __construct(
        private readonly Repository $whmcs,
        private readonly Binding $binding,
        ?\Closure $now = null,
    ) {
        $this->now = $now ?? static fn (): \DateTimeImmutable => new \DateTimeImmutable('now');
    }

    /**
     * The held archives of the binding's GUID that no usable recovery
     * covers: empty when the guard is open.
     *
     * @return list<string> archive ids ('' for a hold Plesk named no archive id for)
     */
    public function closedBy(ControlClient $client, BindingRow $binding, ?Usage $usage = null): array
    {
        [, $holds] = $this->holds($client, $binding, $usage);
        $closed = [];
        foreach ($holds as $archiveId => $heldSince) {
            if ($this->usableRecovery($archiveId, $binding, $heldSince) === null) {
                $closed[] = (string) $archiveId;
            }
        }

        return $closed;
    }

    /**
     * Switches archiving on for the binding's domain (archive-enable), if
     * the guard is open, and marks the binding bound: under the row lock,
     * and only while the row is still a live binding of the same GUID.
     *
     * @throws HeldArchiveException the guard is closed; nothing was sent
     * @throws DomainLostException
     * @throws BindingRefusedException CHANGED when another request changed the binding meanwhile (recorded, group 8)
     */
    public function enable(ControlClient $client, BindingRow $binding, ?Usage $usage = null, ?ServiceProperties $properties = null): Answer
    {
        [$binding, $holds] = $this->holds($client, $binding, $usage);
        $use = [];
        $closed = [];
        foreach ($holds as $archiveId => $heldSince) {
            $recovery = $this->usableRecovery($archiveId, $binding, $heldSince);
            if ($recovery === null) {
                $closed[] = (string) $archiveId;
            } else {
                $use[] = $recovery;
            }
        }
        if ($closed !== []) {
            throw new HeldArchiveException($binding, $closed);
        }

        if ($use !== []) {
            $at = ($this->now)()->format('Y-m-d H:i:s');
            $this->whmcs->transaction(function () use ($use, $binding, $at): void {
                foreach ($use as $recovery) {
                    if ($recovery->usedAt === null && !$this->whmcs->useRecovery($recovery->id, $binding->addonId, $at)) {
                        // Another create took it meanwhile: every mark is undone.
                        throw new HeldArchiveException($binding, [$recovery->archiveId]);
                    }
                }
            });
        }

        $addonId = $binding->addonId;
        $answer = $this->binding->call(
            $client,
            $binding,
            static fn (Target $target) => $client->archiveEnable($target, $addonId),
            $properties
        );
        $sent = $answer->binding;
        $boundAt = ($this->now)()->format('Y-m-d H:i:s');
        /** @var array{BindingRow|null, BindingRow|null} $result */
        $result = $this->whmcs->transaction(function () use ($sent, $boundAt): array {
            $now = $this->whmcs->lockBinding($sent->addonId);
            if ($now === null || !$now->live() || $now->domainGuid !== $sent->domainGuid) {
                return [null, $now];
            }
            if ($now->state !== BindingRow::CHOSEN) {
                // Bound already (another create of the same addon), or marked
                // moved-away or not-found by a call: nothing to change.
                return [$now, $now];
            }
            $bound = $now->with(['state' => BindingRow::BOUND, 'boundAt' => $boundAt]);
            $this->whmcs->saveBinding($bound);

            return [$bound, $now];
        });
        [$bound, $now] = $result;
        if ($bound === null) {
            // Archiving is on in Plesk for a domain this addon no longer
            // holds: the administrator is told, and the create fails.
            $this->binding->changedMeanwhile($sent, $now, sprintf(
                'archive-enable was sent for %s; switch it off in Plesk or bind it again, and its state bound',
                $sent->domainName
            ));
            throw $this->binding->changed($sent);
        }

        return new Answer($answer->status, $bound);
    }

    /**
     * The binding as archive-get left it, and the archives held for its
     * GUID with when each was held (null when Plesk did not say).
     *
     * @return array{BindingRow, array<string, ?string>}
     */
    private function holds(ControlClient $client, BindingRow $binding, ?Usage $usage): array
    {
        $addonId = $binding->addonId;
        $answer = $this->binding->call(
            $client,
            $binding,
            static fn (Target $target) => $client->archiveGet($target, $addonId)
        );
        $status = $answer->status;
        $holds = [];
        if ($status->heldArchive !== null) {
            $holds[$status->heldArchive->id] = $status->heldArchive->heldSince;
        }
        if ($status->coreState === 'held') {
            $holds[$status->archiveId ?? ''] ??= $status->heldSince;
        }
        if ($usage !== null) {
            foreach ($usage->heldForGuid($answer->binding->domainGuid) as $held) {
                $holds[$held->archiveId] ??= $held->heldSince;
            }
        }

        return [$answer->binding, $holds];
    }

    /**
     * A recovery that opens the guard for this hold of the archive: paid,
     * raised for the binding's client, for no addon or this one, and either
     * unused or used by this addon after the archive was held (a create of
     * this addon that failed after taking it).
     */
    private function usableRecovery(string|int $archiveId, BindingRow $binding, ?string $heldSince): ?RecoveryRow
    {
        $archiveId = (string) $archiveId;
        if ($archiveId === '') {
            return null;
        }
        foreach ($this->whmcs->recoveriesForArchive($archiveId) as $recovery) {
            if ($recovery->paidAt === null || $recovery->clientId !== $binding->clientId) {
                continue;
            }
            if ($recovery->pendingAddonId !== null && $recovery->pendingAddonId !== $binding->addonId) {
                continue;
            }
            if ($recovery->usedAt === null) {
                return $recovery;
            }
            if ($recovery->pendingAddonId === $binding->addonId && $heldSince !== null
                && (new \DateTimeImmutable($recovery->usedAt))->getTimestamp() >= (new \DateTimeImmutable($heldSince))->getTimestamp()) {
                return $recovery;
            }
        }

        return null;
    }
}
