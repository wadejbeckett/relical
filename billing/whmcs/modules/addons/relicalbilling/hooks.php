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

/*
 * InvoiceCreation ("Executes when an invoice is first created ... Changes
 * can be made to line items at this point"): adds the storage lines of
 * every Relical addon line of the new invoice, and follows each billable
 * item it carries that a storage charge was raised as to its line
 * (Billing\InvoiceCharger, plan D3.3). It never calls Plesk: it bills the
 * readings the cron kept.
 * https://developers.whmcs.com/hooks-reference/invoices-and-quotes/
 */
add_hook('InvoiceCreation', 10, static function (array $vars): void {
    $invoiceId = (int) ($vars['invoiceid'] ?? 0);
    if ($invoiceId <= 0) {
        return;
    }
    \WHMCS\Module\Server\Relical\Support\HookGuard::forWhmcs()->run('InvoiceCreation', static function () use ($invoiceId): void {
        \WHMCS\Module\Server\Relical\Billing\InvoiceCharger::fromWhmcs()->onInvoiceCreation($invoiceId);
    });
});

/*
 * InvoiceCancelled, InvoiceRefunded and InvoiceSplit: the storage charges
 * whose items sit on the invoice (on both invoices of a split) are judged
 * again (Billing\ItemTracker, plan D3.4): void on a cancelled invoice, on a
 * reversed one whose period was invoiced again, or when the item is gone,
 * so they are charged again; a line WHMCS moved is followed. On
 * InvoiceRefunded, in a second guarded step, a recovery fee paid on an
 * invoice no longer Paid is no longer paid, and one already used to resume
 * the archive is mailed with its amount (Billing\Recovery).
 * https://developers.whmcs.com/hooks-reference/invoices-and-quotes/
 */
foreach (['InvoiceCancelled' => ['invoiceid'], 'InvoiceRefunded' => ['invoiceid'], 'InvoiceSplit' => ['originalinvoiceid', 'newinvoiceid']] as $relicalHook => $relicalKeys) {
    add_hook($relicalHook, 10, static function (array $vars) use ($relicalHook, $relicalKeys): void {
        $guard = \WHMCS\Module\Server\Relical\Support\HookGuard::forWhmcs();
        $guard->run($relicalHook, static function () use ($vars, $relicalKeys): void {
            $tracker = \WHMCS\Module\Server\Relical\Billing\InvoiceCharger::trackerFromWhmcs();
            foreach ($relicalKeys as $key) {
                $invoiceId = (int) ($vars[$key] ?? 0);
                if ($invoiceId > 0 && $tracker->invoiceInScope($invoiceId)) {
                    $tracker->checkInvoice($invoiceId);
                }
            }
        });
        $refunded = (int) ($vars['invoiceid'] ?? 0);
        if ($relicalHook === 'InvoiceRefunded' && $refunded > 0) {
            $guard->run($relicalHook, static function () use ($refunded): void {
                \WHMCS\Module\Server\Relical\Billing\Recovery::fromWhmcs()->onInvoiceRefunded($refunded);
            });
        }
    });
}
unset($relicalHook, $relicalKeys);

/*
 * InvoiceUnpaid ("Executes when an invoice is being marked as Unpaid"), two
 * guarded steps:
 * - the charges voided with the invoice when it was cancelled are live
 *   again, and a re-bill of them on an invoice still Unpaid is removed, so
 *   the client is asked once (Billing\ItemTracker, plan D3.4);
 * - a recovery fee paid on the invoice is no longer paid (one already used
 *   to resume the archive is mailed with its amount), and a void fee whose
 *   line it asks for again holds the archive's key again, or is mailed at
 *   once when another fee of the archive holds it (Billing\Recovery).
 * https://developers.whmcs.com/hooks-reference/invoices-and-quotes/
 */
add_hook('InvoiceUnpaid', 10, static function (array $vars): void {
    $invoiceId = (int) ($vars['invoiceid'] ?? 0);
    if ($invoiceId <= 0) {
        return;
    }
    $guard = \WHMCS\Module\Server\Relical\Support\HookGuard::forWhmcs();
    $guard->run('InvoiceUnpaid', static function () use ($invoiceId): void {
        $tracker = \WHMCS\Module\Server\Relical\Billing\InvoiceCharger::trackerFromWhmcs();
        if ($tracker->invoiceInScope($invoiceId)) {
            $tracker->restoreInvoice($invoiceId);
        }
    });
    $guard->run('InvoiceUnpaid', static function () use ($invoiceId): void {
        \WHMCS\Module\Server\Relical\Billing\Recovery::fromWhmcs()->onInvoiceUnpaid($invoiceId);
    });
});

/*
 * AfterCronJob ("after all scheduled tasks finish", each cron call), three
 * guarded steps in one hook, so a fault in one leaves the others to run:
 * - the storage rows left `adding` for more than 30 minutes (a crash
 *   between the ledger and the invoice) are confirmed with the line found
 *   on the invoice, or released when it is not there (plan D3.3);
 * - the recovery fees not yet paid are judged again (Billing\Recovery):
 *   one whose line is on a Paid invoice the InvoicePaid hook missed is
 *   marked paid, before the converger runs the create it opens, and one
 *   WHMCS will never ask for is void;
 * - the converger (Lifecycle\Converger, plan D4): every open intent that
 *   is due is sent to Plesk after the addon's status is read again, the
 *   creates the module owes run, and an intent open for an hour is mailed,
 *   then daily.
 * https://developers.whmcs.com/hooks-reference/cron/
 */
add_hook('AfterCronJob', 10, static function (array $vars): void {
    $guard = \WHMCS\Module\Server\Relical\Support\HookGuard::forWhmcs();
    $guard->run('AfterCronJob', static function (): void {
        \WHMCS\Module\Server\Relical\Billing\InvoiceCharger::trackerFromWhmcs()->resolveAdding();
    });
    $guard->run('AfterCronJob', static function (): void {
        \WHMCS\Module\Server\Relical\Billing\Recovery::fromWhmcs()->settleOpen();
    });
    $guard->run('AfterCronJob', static function (): void {
        \WHMCS\Module\Server\Relical\Lifecycle\Converger::fromWhmcs()->run();
    });
});

/*
 * DailyCronJob, priority 20, after the schema repair ("at the very end of
 * the daily automation cron execution", so after WHMCS's own suspensions
 * and terminations): the overdue fallback (plan D4 "Non-payment
 * automation") suspends and terminates the overdue archiving addons WHMCS
 * left alone, at WHMCS's own days and only while its switches are on, and
 * makes Active again a paid addon it suspended that is still Suspended; then
 * the daily status sweep sets every addon's intent from its status (Fraud
 * and Completed fire no hook) and hands every ended addon to the final
 * charger. The converger sends what they recorded at the next AfterCronJob.
 * https://developers.whmcs.com/hooks-reference/cron/
 */
add_hook('DailyCronJob', 20, static function (array $vars): void {
    $guard = \WHMCS\Module\Server\Relical\Support\HookGuard::forWhmcs();
    $guard->run('DailyCronJob', static function (): void {
        \WHMCS\Module\Server\Relical\Lifecycle\OverdueFallback::fromWhmcs()->run();
    });
    $guard->run('DailyCronJob', static function (): void {
        \WHMCS\Module\Server\Relical\Lifecycle\StatusSweep::fromWhmcs()->sweep();
    });
});

/*
 * The addon status hooks (AddonActivated, AddonSuspended, AddonUnsuspended,
 * AddonTerminated, AddonCancelled with id, userid, serviceid, addonid;
 * AddonDeleted with id only): the addon's status as WHMCS now has it is
 * recorded as its intent (Lifecycle\StatusSweep::followOne, plan D4), so a
 * status set by hand reaches Plesk through the converger; an addon that
 * ends is handed to the final charger.
 * https://developers.whmcs.com/hooks-reference/addon/
 */
foreach (['AddonActivated', 'AddonSuspended', 'AddonUnsuspended', 'AddonTerminated', 'AddonCancelled', 'AddonDeleted'] as $relicalHook) {
    add_hook($relicalHook, 10, static function (array $vars) use ($relicalHook): void {
        $addonId = (int) ($vars['id'] ?? 0);
        if ($addonId <= 0) {
            return;
        }
        \WHMCS\Module\Server\Relical\Support\HookGuard::forWhmcs()->run($relicalHook, static function () use ($addonId): void {
            \WHMCS\Module\Server\Relical\Lifecycle\StatusSweep::fromWhmcs()->followOne($addonId);
        }, null, $addonId);
    });
}
unset($relicalHook);

/*
 * InvoicePaid ("Executes when an invoice is Paid"), two guarded steps:
 * - an archiving addon on the invoice that the overdue fallback suspended
 *   is made Active again when WHMCS's Enable Unsuspension is on and no
 *   other invoice of it is overdue by Suspend Days
 *   (Lifecycle\OverdueFallback, plan D4);
 * - a recovery fee whose billable item's line is on the invoice, not
 *   cancelled and of the whole fee, is marked paid, once; the Pending
 *   add-on waiting for it is left to the converger's create, which resumes
 *   the held archive, and otherwise the administrator is mailed (to credit
 *   it, when another fee of the hold is paid or Plesk no longer holds the
 *   archive) (Billing\Recovery, plan D4).
 * https://developers.whmcs.com/hooks-reference/invoices-and-quotes/
 */
add_hook('InvoicePaid', 10, static function (array $vars): void {
    $invoiceId = (int) ($vars['invoiceid'] ?? 0);
    if ($invoiceId <= 0) {
        return;
    }
    $guard = \WHMCS\Module\Server\Relical\Support\HookGuard::forWhmcs();
    $guard->run('InvoicePaid', static function () use ($invoiceId): void {
        \WHMCS\Module\Server\Relical\Lifecycle\OverdueFallback::fromWhmcs()->onInvoicePaid($invoiceId);
    });
    $guard->run('InvoicePaid', static function () use ($invoiceId): void {
        \WHMCS\Module\Server\Relical\Billing\Recovery::fromWhmcs()->onInvoicePaid($invoiceId);
    });
});

/*
 * DailyCronJob ("at the very end of the daily automation cron execution"),
 * after the schema repair: the storage no invoice picked up. A month whose
 * extra space has gone uncharged for the catch-up days is raised as a
 * billable item, and every add-on that has ended is settled to its end by
 * the final charger, which raises nothing twice (Billing\CatchUp, plan
 * D3.3). It never calls Plesk: it bills the readings the cron kept.
 * https://developers.whmcs.com/hooks-reference/cron/
 */
add_hook('DailyCronJob', 20, static function (array $vars): void {
    \WHMCS\Module\Server\Relical\Support\HookGuard::forWhmcs()->run('DailyCronJob', static function (): void {
        \WHMCS\Module\Server\Relical\Billing\CatchUp::fromWhmcs()->run();
    });
});

/*
 * DailyCronJob, priority 90, after every other daily hook of the module
 * (the overdue fallback, the status sweep and the catch-up, so what they
 * did today is seen): the daily reconciliation (Reconcile\Reconciler, plan
 * D4). It syncs the terms first, reads every Relical server's usage once,
 * compares every addon in scope with Plesk and every archived domain with
 * WHMCS, keeps the differences in the fourteen groups with the amount at
 * stake, and mails them to the administrators once a day when there are
 * any. It repairs nothing but the API flags that match WHMCS's status,
 * which the converger re-sends.
 * https://developers.whmcs.com/hooks-reference/cron/
 */
add_hook('DailyCronJob', 90, static function (array $vars): void {
    \WHMCS\Module\Server\Relical\Support\HookGuard::forWhmcs()->run('DailyCronJob', static function (): void {
        \WHMCS\Module\Server\Relical\Reconcile\Reconciler::fromWhmcs()->run();
    });
});

/*
 * ClientAreaProductDetailsOutput ("Allows returning of output for display
 * in the client area product details page", parameter service): one panel
 * per archiving addon of the service, for the client who owns it, with
 * "Choose the domain" and "Archive another domain" (Client\ClientPanel,
 * plan D6). It reads the module's tables only and never calls Plesk. The
 * logged-in client is WHMCS's session uid.
 * https://developers.whmcs.com/hooks-reference/output/
 */
add_hook('ClientAreaProductDetailsOutput', 10, static function (array $vars): string {
    $service = $vars['service'] ?? null;
    $serviceId = is_object($service) && isset($service->id) ? (int) $service->id : (is_numeric($service) ? (int) $service : 0);
    $clientId = isset($_SESSION['uid']) && is_numeric($_SESSION['uid']) ? (int) $_SESSION['uid'] : 0;
    if ($serviceId <= 0 || $clientId <= 0) {
        return '';
    }

    return \WHMCS\Module\Server\Relical\Support\HookGuard::forWhmcs()->run('ClientAreaProductDetailsOutput', static function () use ($serviceId, $clientId): string {
        return \WHMCS\Module\Server\Relical\Client\ClientPanel::fromWhmcs()->render(
            $serviceId,
            $clientId,
            \WHMCS\Module\Server\Relical\Client\UserRights::fromWhmcs($clientId),
        );
    }, '');
});
