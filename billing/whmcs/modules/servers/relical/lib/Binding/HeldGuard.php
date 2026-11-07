<?php

// SPDX-License-Identifier: GPL-3.0-or-later

declare(strict_types=1);

namespace WHMCS\Module\Server\Relical\Binding;

use WHMCS\Module\Server\Relical\Api\ControlClient;
use WHMCS\Module\Server\Relical\Api\Result\ArchiveStatus;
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
 * GUID, or one another addon ended that the core holds only at its next
 * run (the API flag ended while the core still records the archive active
 * or frozen, which archive-enable resumes all the same), keeps the guard
 * closed unless mod_relical_recoveries holds a paid
 * recovery for that archive, whose invoice is still Paid, raised for this addon's client and for no
 * other addon (or for one abandoned before its create: deleted, Cancelled,
 * Fraud, Terminated, Completed, or its choice released), and not used by
 * any other create. The recovery is marked used by this addon before
 * archive-enable is sent, in one transaction for every held archive and
 * under the binding's row lock, while the binding is still live with the
 * GUID it was read with; so it opens the guard for one addon and one hold only:
 * the same addon may repeat a create that failed for the same hold, and no
 * second route (another addon, another order, the same addon after a later
 * hold) can resume the archive with it.
 */
final class HeldGuard
{
    /** WHMCS statuses after which an addon is never created (D4: ended). */
    private const GONE_STATUSES = ['Cancelled', 'Fraud', 'Terminated', 'Completed'];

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

        // Under the row lock, before anything is sent: the copy read before
        // archive-get must still be this addon's live binding of the same
        // GUID (a cancelled order released meanwhile, a termination ended
        // it), and the recoveries are marked used in the same transaction.
        $at = ($this->now)()->format('Y-m-d H:i:s');
        /** @var array{bool, BindingRow|null} $checked */
        $checked = $this->whmcs->transaction(function () use ($use, $binding, $at): array {
            $now = $this->whmcs->lockBinding($binding->addonId);
            if (!self::stillHeld($now, $binding)) {
                return [false, $now];
            }
            foreach ($use as $recovery) {
                if ($recovery->usedAt !== null) {
                    continue;
                }
                $abandoned = null;
                if ($recovery->pendingAddonId !== null && $recovery->pendingAddonId !== $binding->addonId) {
                    // Raised for an addon that is gone: checked again under
                    // that addon's row lock, so a choice made for it
                    // meanwhile keeps its recovery.
                    $abandoned = $recovery->pendingAddonId;
                    if (!$this->abandoned($abandoned, $this->whmcs->lockBinding($abandoned))) {
                        throw new HeldArchiveException($binding, [$recovery->archiveId]);
                    }
                }
                if (!$this->whmcs->useRecovery($recovery->id, $binding->addonId, $at, $abandoned)) {
                    // Another create took it meanwhile: every mark is undone.
                    throw new HeldArchiveException($binding, [$recovery->archiveId]);
                }
            }

            return [true, $now];
        });
        [$live, $now] = $checked;
        if (!$live) {
            $this->binding->changedMeanwhile($binding, $now, 'archive-enable was not sent and no recovery was used');
            throw $this->binding->changed($binding);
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
        if (self::endedNotYetHeld($status, $answer->binding)) {
            // Ended by another addon, and held only at the core's next run:
            // archive-enable would resume it now just as it would once held.
            // The time the core last recorded its state stands in for the
            // hold's start, so only a recovery taken after it counts.
            $holds[(string) $status->archiveId] ??= $status->coreStateAt;
        }

        return [$answer->binding, $holds];
    }

    /**
     * Whether the domain's archive was ended through the API and the core
     * has not held it yet (the API flag is ended while the core still
     * records the archive active or frozen), for a binding that is only
     * chosen: a new create of the GUID, so another addon (or this one,
     * before it was ended and chosen again) ended the archive. A binding
     * still bound is the addon that sent the end itself (an end whose
     * answer was lost, then the addon set Active again), which may switch
     * its own archive back on.
     */
    private static function endedNotYetHeld(ArchiveStatus $status, BindingRow $binding): bool
    {
        return $binding->state === BindingRow::CHOSEN
            && $status->sources->api === 'ended'
            && $status->archiveId !== null && $status->archiveId !== ''
            && in_array($status->coreState, ['active', 'frozen'], true);
    }

    /**
     * Whether the binding read earlier is still the addon's live binding of
     * the same GUID: unchanged, or bound meanwhile by another create of the
     * same addon.
     */
    private static function stillHeld(?BindingRow $now, BindingRow $copy): bool
    {
        if ($now === null || !$now->live() || $now->domainGuid !== $copy->domainGuid) {
            return false;
        }

        return Binding::unchanged($now, $copy)
            || ($copy->state === BindingRow::CHOSEN && $now->state === BindingRow::BOUND);
    }

    /**
     * Whether the addon a recovery was raised for can no longer use it: the
     * addon is deleted, Cancelled, Fraud, Terminated or Completed, or its
     * binding is released or ended (D2.5), so it will never be created.
     */
    private function abandoned(int $addonId, ?BindingRow $binding): bool
    {
        $addon = $this->whmcs->addon($addonId);
        if ($addon === null || in_array($addon->status, self::GONE_STATUSES, true)) {
            return true;
        }

        return $binding !== null && !$binding->live();
    }

    /**
     * A recovery that opens the guard for this hold of the archive: paid,
     * not credited to the client, raised for the binding's client, for no
     * addon, this one or one that was abandoned, and either unused and
     * raised in this hold (not before the archive was held: a fee left over
     * from an earlier hold, one paid twice, say, resumes nothing later) or
     * used by this addon after the archive was held (a create of this addon
     * that failed after taking it).
     */
    private function usableRecovery(string|int $archiveId, BindingRow $binding, ?string $heldSince): ?RecoveryRow
    {
        $archiveId = (string) $archiveId;
        if ($archiveId === '') {
            return null;
        }
        foreach ($this->whmcs->recoveriesForArchive($archiveId) as $recovery) {
            if ($recovery->paidAt === null || $recovery->creditedAt !== null || $recovery->clientId !== $binding->clientId
                || !$this->stillPaid($recovery)) {
                continue;
            }
            $thisHold = $heldSince === null || self::notBefore($recovery->raisedAt, $heldSince);
            if ($recovery->pendingAddonId !== null && $recovery->pendingAddonId !== $binding->addonId) {
                if ($recovery->usedAt === null && $thisHold
                    && $this->abandoned($recovery->pendingAddonId, $this->whmcs->binding($recovery->pendingAddonId))) {
                    return $recovery;
                }
                continue;
            }
            if ($recovery->usedAt === null) {
                if ($thisHold) {
                    return $recovery;
                }
                continue;
            }
            if ($recovery->pendingAddonId === $binding->addonId && $heldSince !== null && self::notBefore($recovery->usedAt, $heldSince)) {
                return $recovery;
            }
        }

        return null;
    }

    /**
     * Whether the invoice the recovery was paid on is still Paid: a payment
     * taken back (the invoice Unpaid, Refunded or deleted again) opens
     * nothing, even before a hook or the cron recorded it.
     */
    private function stillPaid(RecoveryRow $recovery): bool
    {
        return $recovery->invoiceId !== null && $this->whmcs->invoice($recovery->invoiceId)?->status === 'Paid';
    }

    /** Whether time $at (WHMCS's time zone, or with its own offset) is not before $since. */
    private static function notBefore(string $at, string $since): bool
    {
        return (new \DateTimeImmutable($at))->getTimestamp() >= (new \DateTimeImmutable($since))->getTimestamp();
    }
}
