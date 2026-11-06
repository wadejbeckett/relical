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

/*
 * AdminAreaPage on the addon modules page (configaddonmods.php): freezes
 * the saved settings into terms (Billing\TermsStore, plan D3.2). WHMCS
 * offers no documented hook for an addon module's settings save and shows
 * this page again after one, so a save is frozen within seconds of it and
 * a slot that starts later that day takes the new terms. An unchanged
 * setting costs a few reads and writes nothing. saved_by is admin:<id> from
 * WHMCS's admin session, or admin when the session carries none. The body
 * has its own catch, like the schema repair above: no recorder of
 * differences exists outside a hook body run by Support\HookGuard yet, and
 * a fault here logs one line and never stops the page.
 * https://developers.whmcs.com/hooks-reference/admin-area/#adminareapage
 */
add_hook('AdminAreaPage', 1, static function (array $vars): array {
    if (($vars['filename'] ?? null) !== 'configaddonmods') {
        return [];
    }
    $name = \WHMCS\Module\Server\Relical\Support\Module::DISPLAY_NAME;
    try {
        $db = \WHMCS\Database\Capsule::connection();
        $adminId = $_SESSION['adminid'] ?? null;
        $savedBy = (is_int($adminId) || (is_string($adminId) && ctype_digit($adminId))) && (int) $adminId > 0
            ? 'admin:' . (int) $adminId
            : 'admin';
        (new \WHMCS\Module\Server\Relical\Billing\TermsStore(
            $db,
            new \WHMCS\Module\Server\Relical\Whmcs\CapsuleRepository($db),
        ))->sync($savedBy);
    } catch (\Throwable $e) {
        try {
            logActivity($name . ': could not freeze the saved settings into terms: ' . $e->getMessage());
        } catch (\Throwable) {
            // The activity log failed as well: nothing may reach the page.
        }
    }

    return [];
});

/*
 * PreCronJob ("Runs before the daily automation cron execution"): reads
 * every Relical server's usage once and keeps one reading per addon per
 * local day (Billing\UsageReader, plan D3.1), before WHMCS generates the
 * day's invoices, so invoice creation never calls Plesk. A server that
 * cannot be reached costs one connect timeout (its circuit breaker), and
 * its addons carry their last figures.
 * https://developers.whmcs.com/hooks-reference/cron/
 */
add_hook('PreCronJob', 10, static function (array $vars): void {
    \WHMCS\Module\Server\Relical\Support\HookGuard::forWhmcs()->run('PreCronJob', static function (): void {
        \WHMCS\Module\Server\Relical\Billing\UsageReader::fromWhmcs()->readAll();
    });
});

/*
 * PreInvoicingGenerateInvoiceItems ("Executes prior to invoice generation
 * to allow for manipulation of stored data prior to aggregation of due
 * items"): reads again the servers whose addons have no measured figure
 * for today, or one read more than six hours ago (plan D3.1).
 * https://developers.whmcs.com/hooks-reference/invoices-and-quotes/
 */
add_hook('PreInvoicingGenerateInvoiceItems', 10, static function (array $vars): void {
    \WHMCS\Module\Server\Relical\Support\HookGuard::forWhmcs()->run('PreInvoicingGenerateInvoiceItems', static function (): void {
        \WHMCS\Module\Server\Relical\Billing\UsageReader::fromWhmcs()->refresh();
    });
});
