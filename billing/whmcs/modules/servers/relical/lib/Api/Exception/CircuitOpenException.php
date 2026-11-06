<?php

// SPDX-License-Identifier: GPL-3.0-or-later

declare(strict_types=1);

namespace WHMCS\Module\Server\Relical\Api\Exception;

/**
 * No call was made: an earlier transport failure in this process opened the
 * server's CircuitBreaker. A TransportException, so callers treat it as a
 * server that could not be reached (intents stay recorded, plan D4).
 */
final class CircuitOpenException extends TransportException
{
}
