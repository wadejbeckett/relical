<?php

// SPDX-License-Identifier: GPL-3.0-or-later

declare(strict_types=1);

namespace WHMCS\Module\Server\Relical\Binding;

use WHMCS\Module\Server\Relical\Api\ControlClient;
use WHMCS\Module\Server\Relical\Api\Exception\ControlRefusedException;
use WHMCS\Module\Server\Relical\Api\Result\ArchiveStatus;
use WHMCS\Module\Server\Relical\Api\Result\Usage;
use WHMCS\Module\Server\Relical\Api\Result\UsageArchive;
use WHMCS\Module\Server\Relical\Api\Target;
use WHMCS\Module\Server\Relical\Support\DifferenceRecorder;
use WHMCS\Module\Server\Relical\Support\ServiceProperties;
use WHMCS\Module\Server\Relical\Whmcs\BindingRow;
use WHMCS\Module\Server\Relical\Whmcs\GuidTakenException;
use WHMCS\Module\Server\Relical\Whmcs\Repository;

/**
 * A bound domain as Plesk changes it (plan D2.8-D2.12). The binding is keyed
 * by the domain's Plesk GUID: every call names all four ids and names, and
 * whatever Plesk answers is matched back by GUID, never by name, so a
 * renamed or moved domain is followed and a domain created again under an
 * old name (another GUID) is never taken for the old one.
 *
 * - name_mismatch (renamed in Plesk): the subscription is read by its id,
 *   the domain found by GUID, the new names and ids saved, an activity log
 *   line written, and the call made once more. Another GUID at the stored
 *   domain id stops with an alert.
 * - moved_from (moved to another subscription of the same account): the
 *   answer is about the domain where it now is; the binding takes the new
 *   subscription and billing goes on.
 * - moved (another account) and not_found (removed, also after the GUID was
 *   looked for): the binding becomes moved-away or not-found, keeps its lock
 *   and its addon stays billed until a person decides. A binding still in
 *   state chosen (its addon never archived) is refused and stays chosen, so
 *   the release rules of D2.5 still apply to it.
 *
 * Each of these is also recorded for the reconciliation (group 8). The
 * WHMCS service's own domain is never changed here.
 *
 * The binding a caller hands in is a copy read before a call to Plesk, and
 * another request may change the row meanwhile (a terminate, a choice, the
 * converger). Every change is therefore saved as a compare-and-set
 * (compareAndSet): under the row lock, and only while the row still has the
 * state and GUID of the copy; otherwise nothing is written over it and the
 * difference is recorded.
 */
final class Binding
{
    /** The reconciliation group of renamed, moved, moved-away and removed domains (D4). */
    public const GROUP_DOMAINS = 8;

    /** @var \Closure(string): void */
    private readonly \Closure $activity;

    /**
     * @param (\Closure(string): void)|null $activity writes one activity log line; WHMCS's logActivity() by default
     */
    public function __construct(
        private readonly Repository $whmcs,
        private readonly DifferenceRecorder $differences,
        ?\Closure $activity = null,
    ) {
        $this->activity = $activity ?? static function (string $message): void {
            if (function_exists('logActivity')) {
                logActivity($message);
            }
        };
    }

    /** The four fields of 7b.2 a call for this binding sends. */
    public static function target(BindingRow $binding): Target
    {
        if ($binding->subscriptionId === null || $binding->domainId === null || $binding->domainGuid === '') {
            throw new BindingRefusedException(
                BindingRefusedException::NO_IDS,
                sprintf('Add-on %d has no Plesk domain yet: create it first', $binding->addonId)
            );
        }

        return Target::domain((string) $binding->subscriptionId, $binding->subscriptionName, (string) $binding->domainId, $binding->domainName);
    }

    /**
     * Makes a call of the archive-get shape for the binding, following a
     * rename, an id change or a move within the account, and saves what
     * changed.
     *
     * @param \Closure(Target): ArchiveStatus $operation the call, given the binding's target
     * @throws DomainLostException moved to another account, or not found
     * @throws BindingRefusedException another GUID where the domain was, names Plesk keeps refusing, a
     *         chosen domain moved away or not found (NOT_IN_SUBSCRIPTION), or the binding changed meanwhile (CHANGED)
     */
    public function call(ControlClient $client, BindingRow $binding, \Closure $operation, ?ServiceProperties $properties = null): Answer
    {
        $current = $binding;
        $followed = false;
        while (true) {
            try {
                $status = $operation(self::target($current));
                break;
            } catch (ControlRefusedException $refusal) {
                $code = $refusal->errorCode();
                if ($code === ControlRefusedException::MOVED) {
                    throw $this->lose($current, BindingRow::MOVED_AWAY, $code, 'moved to another Plesk account');
                }
                if ($code !== ControlRefusedException::NAME_MISMATCH && $code !== ControlRefusedException::NOT_FOUND) {
                    throw $refusal;
                }
                if ($followed) {
                    if ($code === ControlRefusedException::NOT_FOUND) {
                        throw $this->lose($current, BindingRow::NOT_FOUND, $code, 'not found in Plesk');
                    }
                    $this->differences->record(self::GROUP_DOMAINS, 'name-unresolved', sprintf(
                        '%s of add-on %d: Plesk still refuses its names after they were followed (%s)',
                        $current->domainName,
                        $current->addonId,
                        $refusal->errorMessage()
                    ), $current->addonId);
                    throw new BindingRefusedException(BindingRefusedException::UNRESOLVED, sprintf(
                        'Plesk refuses the names of %s after they were followed: check the domain in Plesk',
                        $current->domainName
                    ));
                }
                $followed = true;
                $next = $this->followByGuid($client, $current);
                if ($next === null) {
                    throw $this->lose($current, BindingRow::NOT_FOUND, $code, 'not found in Plesk');
                }
                $current = $next;
            }
        }

        if ($status->domain->guid !== $current->domainGuid) {
            throw $this->guidMismatch($current, $status->domain->guid);
        }
        $current = $this->align($current, $status);
        $properties?->write($current);

        return new Answer($status, $current);
    }

    /**
     * Matches the usage document's entries to the live bindings, by GUID
     * alone (D2.12). A changed domain id or name is saved with an activity
     * log line, and the archive id is filled in or updated; an entry under
     * another subscription is listed (a control call, which says whether
     * the account is still the same, follows it), and so is a bound GUID
     * that appears on another Relical server than the binding's.
     *
     * @param list<BindingRow> $bindings the live bindings of every server
     * @return array<int, UsageArchive> by addon id, the entries of this server's bindings found in the document
     */
    public function matchUsage(Usage $usage, int $serverId, array $bindings): array
    {
        $matched = [];
        foreach ($bindings as $binding) {
            if (!$binding->live() || $binding->domainGuid === '') {
                continue;
            }
            $entry = $usage->domainByGuid($binding->domainGuid);
            if ($entry === null) {
                continue;
            }
            if ($binding->serverId !== $serverId) {
                $this->differences->record(self::GROUP_DOMAINS, 'other-server', sprintf(
                    '%s of add-on %d is archived on Relical server %d (%s), not on its own server %d',
                    $binding->domainName,
                    $binding->addonId,
                    $serverId,
                    $usage->serverId,
                    $binding->serverId
                ), $binding->addonId);
                continue;
            }

            $changes = [];
            $notes = [];
            if ($entry->subscription->id === (string) $binding->subscriptionId) {
                if ($entry->domain->id !== (string) $binding->domainId) {
                    $changes['domainId'] = (int) $entry->domain->id;
                    $notes[] = sprintf('domain id %s is now %s', (string) $binding->domainId, $entry->domain->id);
                }
                if ($entry->domain->name !== $binding->domainName) {
                    $changes['domainName'] = $entry->domain->name;
                    $notes[] = sprintf('renamed from %s to %s', $binding->domainName, $entry->domain->name);
                }
                if ($entry->subscription->name !== $binding->subscriptionName) {
                    $changes['subscriptionName'] = $entry->subscription->name;
                    $notes[] = sprintf('subscription renamed from %s to %s', $binding->subscriptionName, $entry->subscription->name);
                }
            } else {
                $this->differences->record(self::GROUP_DOMAINS, 'moved', sprintf(
                    '%s of add-on %d is under the Plesk subscription %s (%s), not %s (%s)',
                    $binding->domainName,
                    $binding->addonId,
                    $entry->subscription->id,
                    $entry->subscription->name,
                    (string) $binding->subscriptionId,
                    $binding->subscriptionName
                ), $binding->addonId);
            }
            if ($entry->archiveId !== null && $entry->archiveId !== $binding->archiveId) {
                $changes['archiveId'] = $entry->archiveId;
                if ($binding->archiveId !== null) {
                    $notes[] = sprintf('archive %s is now %s', $binding->archiveId, $entry->archiveId);
                }
            }
            if ($changes !== []) {
                $before = $binding;
                try {
                    $saved = $this->compareAndSet($binding, $changes, 'the usage document\'s ' . implode(', ', array_keys($changes)));
                } catch (GuidTakenException $taken) {
                    $this->differences->record(self::GROUP_DOMAINS, 'guid-taken', sprintf(
                        '%s of add-on %d: its GUID %s is locked by add-on %s, so its usage entry was not matched',
                        $binding->domainName,
                        $binding->addonId,
                        $binding->domainGuid,
                        $taken->holder === null ? 'another' : (string) $taken->holder
                    ), $binding->addonId);
                    continue;
                }
                if ($saved === null) {
                    // Changed meanwhile: the entry is still this addon's
                    // while its binding is live on the same GUID and server.
                    $now = $this->whmcs->binding($binding->addonId);
                    if ($now !== null && $now->live() && $now->domainGuid === $binding->domainGuid && $now->serverId === $serverId) {
                        $matched[$binding->addonId] = $entry;
                    }
                    continue;
                }
                $binding = $saved;
                if ($notes !== []) {
                    $this->log($binding, implode('; ', $notes));
                }
                if (isset($changes['domainName'])) {
                    $this->differences->record(self::GROUP_DOMAINS, 'renamed', sprintf(
                        '%s of add-on %d was renamed in Plesk from %s',
                        $binding->domainName,
                        $binding->addonId,
                        $before->domainName
                    ), $binding->addonId);
                }
            }
            $matched[$binding->addonId] = $entry;
        }

        return $matched;
    }

    /**
     * After name_mismatch or not_found: the subscription read by its id and
     * the domain found in it by GUID. Returns the binding with Plesk's
     * names and ids, saved, or null when the subscription or the GUID is
     * gone.
     */
    private function followByGuid(ControlClient $client, BindingRow $binding): ?BindingRow
    {
        try {
            $subscription = $client->subscriptionGet(Target::subscription((string) $binding->subscriptionId), $binding->addonId);
        } catch (ControlRefusedException $refusal) {
            if ($refusal->errorCode() === ControlRefusedException::NOT_FOUND) {
                return null;
            }
            throw $refusal;
        }
        $domain = $subscription->domainByGuid($binding->domainGuid);
        if ($domain === null) {
            foreach ($subscription->domains as $other) {
                if ($other->domain->id === (string) $binding->domainId) {
                    throw $this->guidMismatch($binding, $other->domain->guid);
                }
            }
            return null;
        }

        $followed = $binding->with([
            'subscriptionId' => (int) $subscription->id,
            'subscriptionName' => $subscription->name,
            'domainId' => (int) $domain->domain->id,
            'domainName' => $domain->domain->name,
        ]);
        if ($followed == $binding) {
            // Plesk refused the very ids and names it lists: nothing to follow.
            $this->differences->record(self::GROUP_DOMAINS, 'name-unresolved', sprintf(
                '%s of add-on %d: Plesk refuses the ids and names it lists for it',
                $binding->domainName,
                $binding->addonId
            ), $binding->addonId);
            throw new BindingRefusedException(BindingRefusedException::UNRESOLVED, sprintf(
                'Plesk refuses the names of %s although it lists them: check the domain in Plesk',
                $binding->domainName
            ));
        }
        $followed = $this->compareAndSet($binding, [
            'subscriptionId' => $followed->subscriptionId,
            'subscriptionName' => $followed->subscriptionName,
            'domainId' => $followed->domainId,
            'domainName' => $followed->domainName,
        ], 'the names and ids followed in Plesk') ?? throw $this->changed($binding);
        $this->log($followed, sprintf(
            'followed in Plesk: %s (%s) of subscription %s (%s) is now %s (%s) of %s (%s)',
            $binding->domainName,
            (string) $binding->domainId,
            $binding->subscriptionName,
            (string) $binding->subscriptionId,
            $followed->domainName,
            (string) $followed->domainId,
            $followed->subscriptionName,
            (string) $followed->subscriptionId
        ));
        if ($followed->domainName !== $binding->domainName || $followed->subscriptionName !== $binding->subscriptionName) {
            $this->differences->record(self::GROUP_DOMAINS, 'renamed', sprintf(
                '%s of add-on %d was renamed in Plesk from %s',
                $followed->domainName,
                $followed->addonId,
                $binding->domainName
            ), $followed->addonId);
        }

        return $followed;
    }

    /**
     * The binding with the ids and names of a successful answer: a move
     * within the account (moved_from) is taken and listed; a binding that
     * was moved-away or not-found and is answered again is bound again.
     */
    private function align(BindingRow $binding, ArchiveStatus $status): BindingRow
    {
        $changes = [];
        if ($status->subscription->id !== (string) $binding->subscriptionId) {
            $changes['subscriptionId'] = (int) $status->subscription->id;
        }
        if ($status->subscription->name !== $binding->subscriptionName) {
            $changes['subscriptionName'] = $status->subscription->name;
        }
        if ($status->domain->id !== (string) $binding->domainId) {
            $changes['domainId'] = (int) $status->domain->id;
        }
        if ($status->domain->name !== $binding->domainName) {
            $changes['domainName'] = $status->domain->name;
        }
        $foundAgain = in_array($binding->state, [BindingRow::MOVED_AWAY, BindingRow::NOT_FOUND], true);
        if ($foundAgain) {
            $changes['state'] = BindingRow::BOUND;
        }
        if ($changes === []) {
            return $binding;
        }

        $aligned = $this->compareAndSet($binding, $changes, 'the names and ids Plesk answered with') ?? throw $this->changed($binding);
        if ($status->movedFrom !== null) {
            $detail = sprintf(
                '%s of add-on %d moved in Plesk from subscription %s (%s) to %s (%s)',
                $aligned->domainName,
                $aligned->addonId,
                $status->movedFrom->name,
                $status->movedFrom->id,
                $aligned->subscriptionName,
                (string) $aligned->subscriptionId
            );
            $this->differences->record(self::GROUP_DOMAINS, 'moved', $detail, $aligned->addonId);
            $this->log($aligned, 'moved within the account to subscription ' . $aligned->subscriptionName);
        } else {
            $this->log($aligned, sprintf(
                'Plesk now names it %s (%s) of %s (%s)',
                $aligned->domainName,
                (string) $aligned->domainId,
                $aligned->subscriptionName,
                (string) $aligned->subscriptionId
            ));
        }
        if ($foundAgain) {
            $this->differences->record(self::GROUP_DOMAINS, 'found-again', sprintf(
                '%s of add-on %d, %s before, is answered by Plesk again',
                $aligned->domainName,
                $aligned->addonId,
                $binding->state
            ), $aligned->addonId);
        }

        return $aligned;
    }

    private function lose(BindingRow $binding, string $state, string $code, string $what): DomainLostException|BindingRefusedException
    {
        if ($binding->state === BindingRow::CHOSEN) {
            // Never archived and never billed: it stays a choice, which the
            // D2.5 rules release, and the client or administrator chooses again.
            $this->differences->record(self::GROUP_DOMAINS, 'chosen-lost', sprintf(
                '%s, chosen for add-on %d, is %s (%s): nothing was archived; choose the domain again',
                $binding->domainName,
                $binding->addonId,
                $what,
                $code
            ), $binding->addonId);

            return new BindingRefusedException(BindingRefusedException::NOT_IN_SUBSCRIPTION, sprintf(
                'The chosen %s is %s: choose the domain again',
                $binding->domainName,
                $what
            ));
        }
        $lost = $binding;
        if ($binding->state !== $state) {
            $lost = $this->compareAndSet($binding, ['state' => $state], 'the state ' . $state);
            if ($lost === null) {
                return $this->changed($binding);
            }
            $this->log($lost, $what . '; the add-on stays billed until it is terminated or the archive adopted in Plesk');
        }
        $this->differences->record(self::GROUP_DOMAINS, $state, sprintf(
            '%s of add-on %d is %s (%s): terminate the add-on, or adopt the archive in Plesk',
            $lost->domainName,
            $lost->addonId,
            $what,
            $code
        ), $lost->addonId);

        return new DomainLostException($lost, $code);
    }

    /**
     * Whether the binding row as it is now is still the one a copy was read
     * from: both absent, or the same state and GUID.
     */
    public static function unchanged(?BindingRow $now, ?BindingRow $copy): bool
    {
        if ($now === null || $copy === null) {
            return $now === $copy;
        }

        return $now->state === $copy->state && $now->domainGuid === $copy->domainGuid;
    }

    /**
     * Saves changes to a binding read earlier as a compare-and-set: in one
     * transaction the row is locked, and the changed fields are written onto
     * it only while it still has the copy's state and GUID. Otherwise
     * nothing is written, the difference is recorded (group 8) and null
     * returned.
     *
     * @param array<string, int|string|null> $changes property name => value
     * @param string $what what would have been saved, for the record
     * @return BindingRow|null the binding as saved
     * @throws GuidTakenException another addon holds the GUID; nothing was written
     */
    public function compareAndSet(BindingRow $copy, array $changes, string $what): ?BindingRow
    {
        /** @var array{BindingRow|null, BindingRow|null} $result */
        $result = $this->whmcs->transaction(function () use ($copy, $changes): array {
            $now = $this->whmcs->lockBinding($copy->addonId);
            if ($now === null || !self::unchanged($now, $copy)) {
                return [null, $now];
            }
            $saved = $now->with($changes);
            $this->whmcs->saveBinding($saved);

            return [$saved, $now];
        });
        [$saved, $now] = $result;
        if ($saved === null) {
            $this->changedMeanwhile($copy, $now, $what);
        }

        return $saved;
    }

    /** Records (group 8) that a change to the binding was not saved because the row changed meanwhile. */
    public function changedMeanwhile(BindingRow $copy, ?BindingRow $now, string $what): void
    {
        $this->differences->record(self::GROUP_DOMAINS, 'changed', sprintf(
            '%s of add-on %d was %s (GUID %s) when read and is %s now: %s was not saved over it',
            $copy->domainName,
            $copy->addonId,
            $copy->state,
            $copy->domainGuid,
            $now === null ? 'gone' : sprintf('%s %s (GUID %s)', $now->state, $now->domainName, $now->domainGuid),
            $what
        ), $copy->addonId);
    }

    /** The refusal of a request whose binding another request changed meanwhile. */
    public function changed(BindingRow $copy): BindingRefusedException
    {
        return new BindingRefusedException(BindingRefusedException::CHANGED, sprintf(
            'The binding of add-on %d (%s) was changed by another request meanwhile: nothing was saved over it; try again',
            $copy->addonId,
            $copy->domainName
        ));
    }

    private function guidMismatch(BindingRow $binding, string $found): BindingRefusedException
    {
        $this->differences->record(self::GROUP_DOMAINS, 'guid-mismatch', sprintf(
            'Add-on %d archives %s (GUID %s), but Plesk has the domain with GUID %s there: nothing was bound to it',
            $binding->addonId,
            $binding->domainName,
            $binding->domainGuid,
            $found
        ), $binding->addonId);

        return new BindingRefusedException(BindingRefusedException::GUID_MISMATCH, sprintf(
            'Plesk has another domain where %s was (another GUID): check the domain in Plesk',
            $binding->domainName
        ));
    }

    private function log(BindingRow $binding, string $what): void
    {
        ($this->activity)(sprintf('Relical for WHMCS: add-on %d, %s: %s', $binding->addonId, $binding->domainName, $what));
    }
}
