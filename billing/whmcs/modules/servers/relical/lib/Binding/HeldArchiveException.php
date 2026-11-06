<?php

// SPDX-License-Identifier: GPL-3.0-or-later

declare(strict_types=1);

namespace WHMCS\Module\Server\Relical\Binding;

use WHMCS\Module\Server\Relical\Whmcs\BindingRow;

/**
 * The held-archive guard is closed (plan D2.2): an archive is held for the
 * domain's GUID and no paid recovery for it is there for this addon, so
 * archive-enable was not called. The message is CreateAccount's answer;
 * the addon stays Pending until the recovery fee is paid.
 */
final class HeldArchiveException extends \RuntimeException
{
    /** @param list<string> $archiveIds the held archives without a recovery ('' for one Plesk named no id for) */
    public function __construct(
        public readonly BindingRow $binding,
        public readonly array $archiveIds,
    ) {
        parent::__construct(sprintf(
            'A held archive exists for %s: raise the recovery fee (Addons > Relical for WHMCS > Pending)',
            $binding->domainName
        ));
    }
}
