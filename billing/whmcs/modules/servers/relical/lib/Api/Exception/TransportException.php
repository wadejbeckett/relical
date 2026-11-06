<?php

// SPDX-License-Identifier: GPL-3.0-or-later

declare(strict_types=1);

namespace WHMCS\Module\Server\Relical\Api\Exception;

/**
 * The server could not be reached or did not answer as HTTP 200: refused or
 * timed-out connection, a certificate that failed verification or its pin,
 * an HTTP error status, an answer above the size cap, or an open breaker.
 * The first one in a run opens the server's CircuitBreaker (plan D4).
 * Nothing about the call's effect is known: it may or may not have reached
 * the extension.
 */
class TransportException extends ApiException
{
}
