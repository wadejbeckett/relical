<?php

// SPDX-License-Identifier: GPL-3.0-or-later

declare(strict_types=1);

namespace WHMCS\Module\Server\Relical\Support;

use WHMCS\Module\Server\Relical\Api\CurlTransport;
use WHMCS\Module\Server\Relical\Api\HttpTransportInterface;

/**
 * Builds what an entry point needs to talk to Relical for Plesk.
 *
 * $transportFactory is the module's one test seam (plan D7): when it is set,
 * the module tests' transport is used in place of the real HTTP transport for
 * every call, so the real entry points run end to end against the fake
 * Relical for Plesk. Production code never assigns it; null, the default,
 * means the real transport.
 */
final class Factory
{
    /** @var (\Closure(): HttpTransportInterface)|null */
    public static ?\Closure $transportFactory = null;

    /** The transport every call to Relical for Plesk goes through. */
    public static function transport(): HttpTransportInterface
    {
        if (self::$transportFactory === null) {
            return new CurlTransport();
        }
        return (self::$transportFactory)();
    }

    private function __construct()
    {
    }
}
