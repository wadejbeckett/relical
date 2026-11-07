<?php

// SPDX-License-Identifier: GPL-3.0-or-later

declare(strict_types=1);

namespace WHMCS\Module\Server\Relical\Support;

use WHMCS\Module\Server\Relical\Api\CurlTransport;
use WHMCS\Module\Server\Relical\Api\HttpTransportInterface;
use WHMCS\Module\Server\Relical\Billing\FinalChargerInterface;
use WHMCS\Module\Server\Relical\Billing\FinalCharger;

/**
 * Builds what an entry point needs to talk to Relical for Plesk, and the
 * time it runs at.
 *
 * $transportFactory is the module's test seam for Plesk (plan D7): when it
 * is set, the module tests' transport is used in place of the real HTTP
 * transport for every call, so the real entry points run end to end against
 * the fake Relical for Plesk. $clock is its seam for time: the module tests
 * play days of WHMCS cron runs through the real hooks (W13's acceptance,
 * example 4 of D3), which read the time from now(). $finalChargerFactory
 * is its seam for the final storage charge: the module functions, the
 * addon hooks, the status sweep and the overdue fallback hand every ending
 * addon to finalCharger(). Production code never assigns any of them;
 * null, the default, means the real transport, the real time and the
 * module's own final charger.
 */
final class Factory
{
    /** @var (\Closure(): HttpTransportInterface)|null */
    public static ?\Closure $transportFactory = null;

    /** @var (\Closure(): \DateTimeImmutable)|null */
    public static ?\Closure $clock = null;

    /** @var (\Closure(): FinalChargerInterface)|null */
    public static ?\Closure $finalChargerFactory = null;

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

    /**
     * The final charger every ending addon is handed to (plan D3.3 "The
     * end"): FinalCharger on WHMCS's own tables and API, unless a test set
     * another.
     */
    public static function finalCharger(): FinalChargerInterface
    {
        if (self::$finalChargerFactory === null) {
            return FinalCharger::fromWhmcs();
        }
        return (self::$finalChargerFactory)();
    }

    private function __construct()
    {
    }
}
