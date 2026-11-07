<?php

// SPDX-License-Identifier: GPL-3.0-or-later

declare(strict_types=1);

namespace WHMCS\Module\Server\Relical\Client;

/**
 * The client has used the client page's calls to Plesk for this minute
 * (CallBudget). Nothing was sent. It is not a transport failure, so it
 * never counts against the server's circuit breaker.
 */
final class BudgetExceededException extends \RuntimeException
{
}
