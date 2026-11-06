<?php

// SPDX-License-Identifier: GPL-3.0-or-later

declare(strict_types=1);

namespace WHMCS\Module\Server\Relical\Api\Exception;

/**
 * The module refused to build a request or credentials, so nothing was
 * sent: a name or value the agent.php envelope cannot carry intact (7b.1,
 * amendment A8), or a host, key, port or pin that is not valid.
 */
final class InvalidRequestException extends ApiException
{
}
