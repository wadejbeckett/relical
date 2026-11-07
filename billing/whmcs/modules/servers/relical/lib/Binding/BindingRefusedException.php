<?php

// SPDX-License-Identifier: GPL-3.0-or-later

declare(strict_types=1);

namespace WHMCS\Module\Server\Relical\Binding;

/**
 * A domain could not be bound, chosen or followed (plan D2); nothing was
 * bound. The message is written for the administrator and is what
 * CreateAccount answers, so the addon stays Pending with the reason shown;
 * $reason is one of the constants, for the code that acts on it.
 */
final class BindingRefusedException extends \RuntimeException
{
    /** No domain is chosen and the main domain cannot be taken (D2.1c). */
    public const NEEDS_DOMAIN = 'needs-domain';

    /** The service's domain is not a subscription on the Plesk server. */
    public const NO_SUBSCRIPTION = 'no-subscription';

    /** The domain named is not one of the service's subscription. */
    public const NOT_IN_SUBSCRIPTION = 'not-in-subscription';

    public const NO_MAIL = 'no-mail';

    /** Another live binding holds the domain's GUID. */
    public const TAKEN = 'taken';

    /** Plesk has another GUID where the binding's domain was: never bound by name (D2.8). */
    public const GUID_MISMATCH = 'guid-mismatch';

    /** A name that cannot be sent to Plesk (no punycode for it). */
    public const NAME = 'name';

    /** The addon already archives a domain; a choice cannot replace it. */
    public const ALREADY_BOUND = 'already-bound';

    /** The binding belongs to another service or client than the addon does now. */
    public const OTHER_SERVICE = 'other-service';

    /** The binding has no Plesk ids yet, so no call can name its domain. */
    public const NO_IDS = 'no-ids';

    /** Plesk kept refusing the names after they were followed once. */
    public const UNRESOLVED = 'unresolved';

    /**
     * Another request changed the binding (its state or its GUID) between
     * this one's read and its save: nothing was saved over it.
     */
    public const CHANGED = 'changed';

    /**
     * The client page is placing an order for a domain of the service: the
     * addon being created may be that order's, whose domain the page binds
     * once AddOrder answers, so the service's domain is not taken for it.
     */
    public const ORDER_UNDER_WAY = 'order-under-way';

    public function __construct(public readonly string $reason, string $message)
    {
        parent::__construct($message);
    }
}
