<?php

// SPDX-License-Identifier: GPL-3.0-or-later

declare(strict_types=1);

namespace WHMCS\Module\Server\Relical\Support;

use WHMCS\Module\Server\Relical\Api\CurlTransport;
use WHMCS\Module\Server\Relical\Api\HttpTransportInterface;

/**
 * Builds what an entry point needs to talk to Relical for Plesk, and the
 * time it runs at.
 *
 * $transportFactory is the module's test seam for Plesk (plan D7): when it
 * is set, the module tests' transport is used in place of the real HTTP
 * transport for every call, so the real entry points run end to end against
 * the fake Relical for Plesk. $clock is its seam for time: the module tests
 * play days of WHMCS cron runs through the real hooks (W13's acceptance,
 * example 4 of D3), which read the time from now(). Production code never
 * assigns either; null, the default, means the real transport and the real
 * time.
 */
final class Factory
{
    /** @var (\Closure(): HttpTransportInterface)|null */
    public static ?\Closure $transportFactory = null;

    /** @var (\Closure(): \DateTimeImmutable)|null */
    public static ?\Closure $clock = null;

    /** The transport every call to Relical for Plesk goes through. */
    public static function transport(): HttpTransportInterface
    {
        if (self::$transportFactory === null) {
            return new CurlTransport();
        }
        return (self::$transportFactory)();
    }

    /** The time an entry point runs at: now, unless a test set the clock. */
    public static function now(): \DateTimeImmutable
    {
        if (self::$clock === null) {
            return new \DateTimeImmutable('now');
        }
        return (self::$clock)();
    }

    private function __construct()
    {
    }
}
