<?php

// SPDX-License-Identifier: GPL-3.0-or-later

declare(strict_types=1);

namespace WHMCS\Module\Server\Relical\Api\Exception;

/**
 * Every failure of an exchange with Relical for Plesk. No message carries a
 * header, the secret key or the packet: messages reach the activity log and
 * the administrator's mail as they are (HookGuard, the reconciliation).
 */
abstract class ApiException extends \RuntimeException
{
}
