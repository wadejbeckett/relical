<?php

// SPDX-License-Identifier: GPL-3.0-or-later

/*
 * Every hook of Relical for WHMCS is registered here, in the addon module:
 * WHMCS loads an active addon module's hooks.php, and every hook body runs
 * through Support\HookGuard so that a fault here never stops WHMCS. WHMCS
 * includes this file on its own, without relicalbilling.php or the server
 * module, so it requires the shared library's autoloader itself.
 * https://developers.whmcs.com/hooks/module-hooks/
 */

declare(strict_types=1);

if (!defined('WHMCS')) {
    die('This file cannot be accessed directly');
}

require_once __DIR__ . '/../../servers/relical/lib/autoload.php';

/*
 * DailyCronJob, priority 1, before every other daily hook of the module:
 * completes the module's tables. WHMCS may record a new version even when
 * relicalbilling_upgrade could not finish them, and Schema::install is
 * idempotent and cheap, so an incomplete schema lasts at most a day. This
 * hook alone has its own catch instead of Support\HookGuard: HookGuard
 * records a fault in mod_relical_differences, which may be the very table
 * that is missing. It logs one line and never throws.
 * https://developers.whmcs.com/hooks-reference/cron/
 */
add_hook('DailyCronJob', 1, static function (array $vars): void {
    $name = \WHMCS\Module\Server\Relical\Support\Module::DISPLAY_NAME;
    try {
        $done = \WHMCS\Module\Server\Relical\Whmcs\Schema::install(\WHMCS\Database\Capsule::connection());
        if ($done !== []) {
            logActivity($name . ': the daily cron completed its tables: ' . implode('; ', $done) . '.');
        }
    } catch (\Throwable $e) {
        try {
            logActivity($name . ': the daily cron could not complete its tables: ' . $e->getMessage());
        } catch (\Throwable) {
            // The activity log failed as well: nothing may reach WHMCS's cron.
        }
    }
});
