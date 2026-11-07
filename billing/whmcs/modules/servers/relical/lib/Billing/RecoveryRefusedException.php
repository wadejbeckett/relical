<?php

// SPDX-License-Identifier: GPL-3.0-or-later

declare(strict_types=1);

namespace WHMCS\Module\Server\Relical\Billing;

/**
 * A recovery fee that is not raised (plan D4, W18): the message says why,
 * to the administrator, and nothing was raised in WHMCS.
 */
final class RecoveryRefusedException extends \RuntimeException
{
}
