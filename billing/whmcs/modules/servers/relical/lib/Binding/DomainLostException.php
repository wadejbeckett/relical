<?php

// SPDX-License-Identifier: GPL-3.0-or-later

declare(strict_types=1);

namespace WHMCS\Module\Server\Relical\Binding;

use WHMCS\Module\Server\Relical\Whmcs\BindingRow;

/**
 * The bound domain is no longer where this account can reach it (plan D2.10,
 * D2.11): moved to another account (`moved`) or removed (`not_found`, also
 * after the GUID was looked for in the subscription). The binding has been
 * saved as $binding, in state moved-away or not-found; it keeps its GUID
 * lock and the addon stays billed until a person decides (the
 * reconciliation lists it). The call was not carried out.
 */
final class DomainLostException extends \RuntimeException
{
    public function __construct(
        public readonly BindingRow $binding,
        public readonly string $errorCode,
    ) {
        parent::__construct(sprintf(
            '%s of add-on %d is %s in Plesk (%s)',
            $binding->domainName,
            $binding->addonId,
            $binding->state === BindingRow::MOVED_AWAY ? 'moved to another account' : 'not found',
            $errorCode
        ));
    }
}
