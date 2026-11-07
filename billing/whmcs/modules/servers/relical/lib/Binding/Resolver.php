<?php

// SPDX-License-Identifier: GPL-3.0-or-later

declare(strict_types=1);

namespace WHMCS\Module\Server\Relical\Binding;

use WHMCS\Module\Server\Relical\Api\ControlClient;
use WHMCS\Module\Server\Relical\Api\Exception\ControlRefusedException;
use WHMCS\Module\Server\Relical\Api\Result\Subscription;
use WHMCS\Module\Server\Relical\Api\Result\SubscriptionDomain;
use WHMCS\Module\Server\Relical\Api\Target;
use WHMCS\Module\Server\Relical\Support\ServiceProperties;
use WHMCS\Module\Server\Relical\Whmcs\AddonRow;
use WHMCS\Module\Server\Relical\Whmcs\BindingRow;
use WHMCS\Module\Server\Relical\Whmcs\GuidTakenException;
use WHMCS\Module\Server\Relical\Whmcs\Repository;
use WHMCS\Module\Server\Relical\Whmcs\ServiceRow;

/**
 * Which mail domain an addon archives (plan D2.1, D2.5, D2.7).
 *
 * At creation the domain is, in this order: (a) the one chosen for the
 * addon (a binding in state chosen, from the client page or the
 * administrator); (b) the parent service's domain, which is the Plesk
 * subscription's name, when no other live binding holds its GUID and no
 * order of the client page is under way on the service (the addon may be
 * that order's, created by WHMCS inside AddOrder before the page binds the
 * domain ordered); (c) none: the addon stays Pending until a domain is
 * chosen. Every domain is
 * checked against subscription-get of the service's own subscription (it
 * belongs to it and has mail) and bound by its GUID, never by its name; a
 * GUID is held by one live binding only (the repository's lock). The service
 * domain is sent to Plesk in punycode; without PHP's intl extension a
 * non-ASCII name is refused.
 *
 * A resolved binding is saved as chosen with every Plesk id, under the
 * binding's row lock and only while the row is as it was read; it becomes
 * bound when archiving is switched on (HeldGuard::enable). A chosen binding
 * whose order did not go ahead is released (D2.5) and gives up its GUID.
 */
final class Resolver
{
    /** chosen_by of a binding the create took from the service's domain (D2.1b). */
    public const CHOSEN_BY_CREATE = 'create';

    /** WHMCS's Suspend Days setting, which D2.5 adds to an unpaid order's due date. */
    public const SUSPEND_DAYS_SETTING = 'AutoSuspensionDays';

    private const NAME = '/^(?=.{1,253}$)[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?(?:\.[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?)*$/D';

    /** @var \Closure(): \DateTimeImmutable */
    private readonly \Closure $now;

    /** @var (\Closure(string): (string|false))|null */
    private readonly ?\Closure $toAscii;

    /** @var \Closure(string): void */
    private readonly \Closure $activity;

    /**
     * @param (\Closure(): \DateTimeImmutable)|null $now WHMCS's local time by default
     * @param (\Closure(string): (string|false))|false|null $toAscii converts a Unicode host name to punycode;
     *        null: intl's idn_to_ascii when the extension is loaded; false: none (a non-ASCII name is refused)
     * @param (\Closure(string): void)|null $activity writes one activity log line; WHMCS's logActivity() by default
     */
    public function __construct(
        private readonly Repository $whmcs,
        ?\Closure $now = null,
        \Closure|false|null $toAscii = null,
        ?\Closure $activity = null,
    ) {
        $this->now = $now ?? static fn (): \DateTimeImmutable => new \DateTimeImmutable('now');
        $this->toAscii = $toAscii === false ? null : ($toAscii ?? self::intlConverter());
        $this->activity = $activity ?? static function (string $message): void {
            if (function_exists('logActivity')) {
                logActivity($message);
            }
        };
    }

    /**
     * intl's UTS #46 conversion to punycode, or null without the intl
     * extension.
     *
     * @return (\Closure(string): (string|false))|null
     */
    public static function intlConverter(): ?\Closure
    {
        if (!function_exists('idn_to_ascii')) {
            return null;
        }

        return static fn (string $name): string|false => idn_to_ascii($name, IDNA_NONTRANSITIONAL_TO_ASCII, INTL_IDNA_VARIANT_UTS46);
    }

    /**
     * A host name as Plesk and the control interface take it: lower case,
     * punycode, without a trailing dot.
     *
     * @throws BindingRefusedException when it is empty, cannot be converted or is no host name
     */
    public function asciiName(string $name): string
    {
        $name = rtrim(trim($name), '.');
        if ($name === '') {
            throw new BindingRefusedException(BindingRefusedException::NAME, 'The service has no domain to look up in Plesk');
        }
        if (preg_match('/[^\x21-\x7e]/', $name) === 1) {
            if ($this->toAscii === null) {
                throw new BindingRefusedException(BindingRefusedException::NAME, sprintf(
                    '%s is not an ASCII name and PHP\'s intl extension, which converts it to punycode, is not loaded',
                    $name
                ));
            }
            $ascii = ($this->toAscii)($name);
            if (!is_string($ascii) || $ascii === '') {
                throw new BindingRefusedException(BindingRefusedException::NAME, sprintf('%s cannot be converted to punycode', $name));
            }
            $name = $ascii;
        }
        $name = strtolower($name);
        if (preg_match(self::NAME, $name) !== 1) {
            throw new BindingRefusedException(BindingRefusedException::NAME, sprintf('%s is not a host name Plesk can be asked for', $name));
        }

        return $name;
    }

    /**
     * The domain the addon archives, at its creation (D2.1). An addon
     * already bound is answered with its binding (the create is idempotent);
     * a chosen domain is checked again against Plesk; otherwise the
     * service's domain is taken when its GUID is free.
     *
     * @return BindingRow a live binding with every Plesk id: chosen, or already bound, moved-away or not-found
     * @throws BindingRefusedException the addon stays Pending; the message says why
     */
    public function resolve(ControlClient $client, AddonRow $addon, ServiceRow $service, int $serverId, ?ServiceProperties $properties = null): BindingRow
    {
        $this->checkAddonOfService($addon, $service);
        $existing = $this->whmcs->binding($addon->id);
        if ($existing !== null && $existing->live()) {
            if ($existing->serviceId !== $service->id || $existing->clientId !== $service->clientId) {
                throw new BindingRefusedException(BindingRefusedException::OTHER_SERVICE, sprintf(
                    'Add-on %d is bound to %s of service %d, but now belongs to service %d: release or end its binding first',
                    $addon->id,
                    $existing->domainName,
                    $existing->serviceId,
                    $service->id
                ));
            }
        }

        if ($existing !== null && $existing->live() && $existing->state !== BindingRow::CHOSEN) {
            $binding = $existing;
        } elseif ($existing !== null && $existing->state === BindingRow::CHOSEN) {
            $binding = $this->verifyChosen($client, $existing, $service, $serverId);
        } elseif ($this->whmcs->orderUnderWay($service->id)) {
            throw new BindingRefusedException(BindingRefusedException::ORDER_UNDER_WAY, sprintf(
                'An order for a domain of %s is being placed on the client page, so the domain this add-on archives is decided once the order is placed: the cron then creates the add-on when its invoice is paid',
                $service->domain
            ));
        } else {
            $binding = $this->mainDomain($client, $addon, $service, $serverId, $existing);
        }
        $properties?->write($binding);

        return $binding;
    }

    /**
     * Chooses which domain of the service's subscription the addon archives
     * (D2.3, D2.4): the client page and the administrator. The domain must
     * be one of the subscription's, have mail, and not be held by another
     * live binding; a choice made before is replaced, a bound domain is not.
     *
     * @throws BindingRefusedException
     */
    public function choose(ControlClient $client, AddonRow $addon, ServiceRow $service, int $serverId, string $domainName, string $chosenBy): BindingRow
    {
        $this->checkAddonOfService($addon, $service);
        $existing = $this->checkNotBound($addon);
        $name = $this->asciiName($domainName);

        return $this->chooseOn($this->subscriptionOf($client, $service, $addon->id, null), $addon, $service, $serverId, $name, $chosenBy, $existing);
    }

    /**
     * choose() on a subscription-get answer of the service's subscription
     * the caller has just read live: the client page's order, which read it
     * before WHMCS created the addon (D2.3).
     *
     * @throws BindingRefusedException
     */
    public function chooseFrom(Subscription $subscription, AddonRow $addon, ServiceRow $service, int $serverId, string $domainName, string $chosenBy): BindingRow
    {
        $this->checkAddonOfService($addon, $service);

        return $this->chooseOn($subscription, $addon, $service, $serverId, $domainName, $chosenBy, $this->checkNotBound($addon));
    }

    /**
     * The choice saved as a compare-and-set against $existing, the binding
     * as it was read before Plesk was asked.
     */
    private function chooseOn(Subscription $subscription, AddonRow $addon, ServiceRow $service, int $serverId, string $domainName, string $chosenBy, ?BindingRow $existing): BindingRow
    {
        $name = $this->asciiName($domainName);
        $domain = $subscription->domainByName($name);
        if ($domain === null) {
            throw new BindingRefusedException(BindingRefusedException::NOT_IN_SUBSCRIPTION, sprintf(
                '%s is not a domain of %s',
                $name,
                $subscription->name
            ));
        }
        $this->requireMail($domain);

        return $this->saveChosen($existing, $this->chosen($addon, $service, $serverId, $subscription, $domain, $chosenBy), true);
    }

    /**
     * Releases a chosen binding and its GUID (D2.5): its addon was
     * cancelled, marked Fraud or deleted, its order failed, or its order
     * invoice stayed unpaid. A binding in any other state is left alone.
     * Returns whether it was released.
     */
    public function release(int $addonId, string $why): bool
    {
        $released = $this->whmcs->transaction(function () use ($addonId): ?BindingRow {
            $binding = $this->whmcs->lockBinding($addonId);
            if ($binding === null || $binding->state !== BindingRow::CHOSEN) {
                return null;
            }
            $released = $binding->with(['state' => BindingRow::RELEASED]);
            $this->whmcs->saveBinding($released);

            return $released;
        });
        if ($released === null) {
            return false;
        }
        ($this->activity)(sprintf(
            'Relical for WHMCS: add-on %d, %s: the chosen domain is released (%s)',
            $addonId,
            $released->domainName,
            $why
        ));

        return true;
    }

    /**
     * Releases every chosen binding whose addon is gone, Cancelled or Fraud,
     * or Pending with its order invoice unpaid past its due date plus
     * WHMCS's Suspend Days (D2.5).
     *
     * @return list<int> the addons released
     */
    public function releaseStale(): array
    {
        $today = ($this->now)()->format('Y-m-d');
        $released = [];
        foreach ($this->whmcs->liveBindings() as $binding) {
            if ($binding->state !== BindingRow::CHOSEN) {
                continue;
            }
            $addon = $this->whmcs->addon($binding->addonId);
            if ($addon === null) {
                $why = 'the add-on was deleted';
            } elseif ($addon->status === 'Cancelled' || $addon->status === 'Fraud') {
                $why = 'the add-on is ' . $addon->status;
            } elseif ($addon->status === 'Pending') {
                $why = $this->unpaidOrder($addon->id, $today);
            } else {
                $why = null;
            }
            if ($why !== null && $this->release($binding->addonId, $why)) {
                $released[] = $binding->addonId;
            }
        }

        return $released;
    }

    /** The addon's binding, refused when it already archives a domain. */
    private function checkNotBound(AddonRow $addon): ?BindingRow
    {
        $existing = $this->whmcs->binding($addon->id);
        if ($existing !== null && $existing->live() && $existing->state !== BindingRow::CHOSEN) {
            throw new BindingRefusedException(BindingRefusedException::ALREADY_BOUND, sprintf(
                'Add-on %d already archives %s',
                $addon->id,
                $existing->domainName
            ));
        }

        return $existing;
    }

    private function verifyChosen(ControlClient $client, BindingRow $chosen, ServiceRow $service, int $serverId): BindingRow
    {
        $subscription = $this->subscriptionOf($client, $service, $chosen->addonId, $chosen->subscriptionId);
        $domain = $subscription->domainByGuid($chosen->domainGuid);
        if ($domain === null) {
            foreach ($subscription->domains as $other) {
                if ($other->domain->name === $chosen->domainName || $other->domain->id === (string) $chosen->domainId) {
                    throw new BindingRefusedException(BindingRefusedException::GUID_MISMATCH, sprintf(
                        'Plesk has another domain where the chosen %s was (another GUID): choose the domain again',
                        $chosen->domainName
                    ));
                }
            }
            throw new BindingRefusedException(BindingRefusedException::NOT_IN_SUBSCRIPTION, sprintf(
                'The chosen %s is not a domain of %s in Plesk: choose the domain again',
                $chosen->domainName,
                $subscription->name
            ));
        }
        $this->requireMail($domain);

        $verified = $chosen->with([
            'serverId' => $serverId,
            'subscriptionId' => (int) $subscription->id,
            'subscriptionName' => $subscription->name,
            'domainId' => (int) $domain->domain->id,
            'domainName' => $domain->domain->name,
        ]);

        return $verified == $chosen ? $chosen : $this->saveChosen($chosen, $verified, false);
    }

    private function mainDomain(ControlClient $client, AddonRow $addon, ServiceRow $service, int $serverId, ?BindingRow $existing): BindingRow
    {
        $subscription = $this->subscriptionOf($client, $service, $addon->id, null);
        $main = null;
        foreach ($subscription->domains as $domain) {
            if ($domain->main && $domain->domain->name === $subscription->name) {
                $main = $domain;
            }
        }
        if ($main === null || !$main->mail) {
            throw $this->needsDomain($service);
        }
        $holder = $this->whmcs->guidHolder($main->domain->guid);
        if ($holder !== null && $holder !== $addon->id) {
            throw $this->needsDomain($service);
        }

        try {
            return $this->saveChosen($existing, $this->chosen($addon, $service, $serverId, $subscription, $main, self::CHOSEN_BY_CREATE), false);
        } catch (BindingRefusedException $taken) {
            if ($taken->reason !== BindingRefusedException::TAKEN) {
                throw $taken;
            }
            throw $this->needsDomain($service);
        }
    }

    /**
     * The service's subscription: by its domain, or, when Plesk knows no
     * subscription of that name and a choice recorded its id, by that id.
     */
    private function subscriptionOf(ControlClient $client, ServiceRow $service, int $addonId, ?int $knownId): Subscription
    {
        $name = $this->asciiName($service->domain);
        try {
            return $client->subscriptionGet(Target::subscription(null, $name), $addonId);
        } catch (ControlRefusedException $refusal) {
            if ($refusal->errorCode() !== ControlRefusedException::NOT_FOUND) {
                throw $refusal;
            }
        }
        if ($knownId !== null) {
            try {
                return $client->subscriptionGet(Target::subscription((string) $knownId), $addonId);
            } catch (ControlRefusedException $refusal) {
                if ($refusal->errorCode() !== ControlRefusedException::NOT_FOUND) {
                    throw $refusal;
                }
            }
        }
        throw new BindingRefusedException(BindingRefusedException::NO_SUBSCRIPTION, sprintf(
            '%s is not a subscription on this Plesk server',
            $name
        ));
    }

    private function chosen(AddonRow $addon, ServiceRow $service, int $serverId, Subscription $subscription, SubscriptionDomain $domain, string $chosenBy): BindingRow
    {
        return new BindingRow(
            addonId: $addon->id,
            serviceId: $service->id,
            clientId: $service->clientId,
            serverId: $serverId,
            subscriptionId: (int) $subscription->id,
            subscriptionName: $subscription->name,
            domainId: (int) $domain->domain->id,
            domainName: $domain->domain->name,
            domainGuid: $domain->domain->guid,
            archiveId: null,
            state: BindingRow::CHOSEN,
            chosenBy: $chosenBy,
            chosenAt: ($this->now)()->format('Y-m-d H:i:s'),
        );
    }

    /**
     * Saves a chosen binding as a compare-and-set: under the row lock, and
     * only while the row is still as it was read ($read: absent, or the
     * same state and GUID), so a binding bound, released or chosen again by
     * another request meanwhile is never overwritten. Another live binding
     * on the GUID refuses it.
     *
     * @throws BindingRefusedException TAKEN, or CHANGED when the row changed meanwhile
     */
    private function saveChosen(?BindingRow $read, BindingRow $binding, bool $log): BindingRow
    {
        try {
            $changed = $this->whmcs->transaction(function () use ($read, $binding): bool {
                if (!Binding::unchanged($this->whmcs->lockBinding($binding->addonId), $read)) {
                    return true;
                }
                $this->whmcs->saveBinding($binding);

                return false;
            });
        } catch (GuidTakenException $taken) {
            throw new BindingRefusedException(BindingRefusedException::TAKEN, sprintf(
                '%s is already archived by another add-on',
                $binding->domainName
            ));
        }
        if ($changed) {
            throw new BindingRefusedException(BindingRefusedException::CHANGED, sprintf(
                'The binding of add-on %d was changed by another request meanwhile: nothing was saved over it; try again',
                $binding->addonId
            ));
        }
        if ($log) {
            ($this->activity)(sprintf(
                'Relical for WHMCS: add-on %d, %s: chosen by %s',
                $binding->addonId,
                $binding->domainName,
                (string) $binding->chosenBy
            ));
        }

        return $binding;
    }

    private function checkAddonOfService(AddonRow $addon, ServiceRow $service): void
    {
        if ($addon->serviceId !== $service->id || $addon->clientId !== $service->clientId) {
            throw new BindingRefusedException(BindingRefusedException::OTHER_SERVICE, sprintf(
                'Add-on %d does not belong to service %d of client %d',
                $addon->id,
                $service->id,
                $service->clientId
            ));
        }
    }

    private function requireMail(SubscriptionDomain $domain): void
    {
        if (!$domain->mail) {
            throw new BindingRefusedException(BindingRefusedException::NO_MAIL, sprintf(
                '%s has no mail service in Plesk',
                $domain->domain->name
            ));
        }
    }

    private function needsDomain(ServiceRow $service): BindingRefusedException
    {
        return new BindingRefusedException(BindingRefusedException::NEEDS_DOMAIN, sprintf(
            'Choose which domain of %s this add-on archives (Addons > Relical for WHMCS, or the client\'s service page)',
            $service->domain
        ));
    }

    /** Why a Pending addon's chosen domain is released for an unpaid order, or null while it may still be paid. */
    private function unpaidOrder(int $addonId, string $today): ?string
    {
        $items = $this->whmcs->addonInvoiceItems($addonId);
        if ($items === []) {
            return null;
        }
        $invoice = $this->whmcs->invoice($items[0]->invoiceId);
        if ($invoice === null || $invoice->status !== 'Unpaid' || $invoice->dueDate === null) {
            return null;
        }
        $setting = trim((string) $this->whmcs->configuration(self::SUSPEND_DAYS_SETTING));
        $days = preg_match('/^\d{1,4}$/D', $setting) === 1 ? (int) $setting : 0;
        $last = (new \DateTimeImmutable($invoice->dueDate))->modify('+' . $days . ' days')->format('Y-m-d');
        if ($today <= $last) {
            return null;
        }

        return sprintf('its order invoice %d, due %s, is unpaid after %d suspend days', $invoice->id, $invoice->dueDate, $days);
    }
}
