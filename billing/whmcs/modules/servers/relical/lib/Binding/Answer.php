<?php

// SPDX-License-Identifier: GPL-3.0-or-later

declare(strict_types=1);

namespace WHMCS\Module\Server\Relical\Binding;

use WHMCS\Module\Server\Relical\Api\Result\ArchiveStatus;
use WHMCS\Module\Server\Relical\Whmcs\BindingRow;

/** What a call for a binding answered, and the binding as saved after it (renames and moves followed). */
final class Answer
{
    public function __construct(
        public readonly ArchiveStatus $status,
        public readonly BindingRow $binding,
    ) {
    }
}
