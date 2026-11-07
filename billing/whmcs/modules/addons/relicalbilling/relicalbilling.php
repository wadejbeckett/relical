<?php

// SPDX-License-Identifier: GPL-3.0-or-later

/*
 * Relical for WHMCS: the addon module. It holds the settings, the tables, the
 * hooks (hooks.php), the administrator page and the client page; the
 * provisioning module modules/servers/relical carries the addon's lifecycle.
 * https://developers.whmcs.com/addon-modules/
 */

declare(strict_types=1);

if (!defined('WHMCS')) {
    die('This file cannot be accessed directly');
}

require_once __DIR__ . '/../../servers/relical/lib/autoload.php';

/**
 * The settings of plan 4.2; Support\Settings reads, validates and explains
 * them, and Billing\TermsStore freezes the prices, block size and floor into
 * terms.
 * https://developers.whmcs.com/addon-modules/configuration/
 *
 * @return array{name: string, description: string, version: string, author: string, fields: array<string, array<string, mixed>>}
 */
function relicalbilling_config(): array
{
    return [
        'name' => \WHMCS\Module\Server\Relical\Support\Module::DISPLAY_NAME,
        'description' => 'Sells Email Archiving as a product addon on hosting services in Plesk, '
            . 'bills the storage it uses, and switches archiving on, off and back with the addon. '
            . 'Needs Relical for Plesk 0.3.0 or later on each Plesk server.',
        'version' => \WHMCS\Module\Server\Relical\Support\Module::VERSION,
        'author' => 'Noiz',
        'fields' => \WHMCS\Module\Server\Relical\Support\Settings::fields(),
    ];
}

/**
 * Creates the module's tables (plan 4.1). Creating is idempotent, so
 * activating again after a deactivation finds every table and row as it was.
 * https://developers.whmcs.com/addon-modules/installation-uninstallation/
 *
 * @return array{status: string, description: string}
 */
function relicalbilling_activate(): array
{
    try {
        \WHMCS\Module\Server\Relical\Whmcs\Schema::install(\WHMCS\Database\Capsule::connection());
    } catch (\Throwable $e) {
        return [
            'status' => 'error',
            'description' => 'Relical for WHMCS could not create its tables: ' . $e->getMessage(),
        ];
    }
    return [
        'status' => 'success',
        'description' => 'Relical for WHMCS is active and its tables are ready. '
            . 'Set its prices and limits under Configure before you sell the Email Archiving add-on.',
    ];
}

/**
 * Deactivation keeps every table and record: the tables hold the charges
 * already billed and the domains bound to add-ons, which a later activation
 * needs to bill neither twice nor too little.
 * https://developers.whmcs.com/addon-modules/installation-uninstallation/
 *
 * @return array{status: string, description: string}
 */
function relicalbilling_deactivate(): array
{
    return [
        'status' => 'success',
        'description' => 'Relical for WHMCS is deactivated. Its tables and records are kept; '
            . 'activate it again to continue where it stopped.',
    ];
}

/**
 * Runs when WHMCS finds a newer version of the module than the one recorded:
 * creates the tables and columns the new version adds, and writes one line
 * to the activity log for what changed. A failure is logged, not thrown, so
 * that the WHMCS administration area still opens; the next daily cron
 * (hooks.php, DailyCronJob), upgrade or activation tries again.
 * https://developers.whmcs.com/addon-modules/upgrades/
 *
 * @param array<string, mixed> $vars carries 'version', the version before the upgrade
 */
function relicalbilling_upgrade(array $vars): void
{
    $from = is_scalar($vars['version'] ?? null) ? (string) $vars['version'] : 'unknown';
    try {
        $done = \WHMCS\Module\Server\Relical\Whmcs\Schema::install(\WHMCS\Database\Capsule::connection());
    } catch (\Throwable $e) {
        logActivity('Relical for WHMCS: upgrade from ' . $from . ' could not update its tables: ' . $e->getMessage());
        return;
    }
    if ($done !== []) {
        logActivity('Relical for WHMCS: upgrade from ' . $from . ': ' . implode('; ', $done) . '.');
    }
}

/**
 * The administrator page, Addons > Relical for WHMCS (plan D6):
 * Admin\AdminPage draws its six tabs. Who may open it is WHMCS's own
 * access control for addon modules. Every load freezes the saved settings
 * into terms as admin:<id>. A POST is acted on only after WHMCS's CSRF check
 * (check_token('WHMCS.admin.default'), which stops a request whose token is
 * wrong) and only when it carries a token at all; a GET changes nothing
 * else. A fault is shown on the page, never thrown into WHMCS's.
 * https://developers.whmcs.com/addon-modules/admin-area-output/
 *
 * @param array<string, mixed> $vars the module's settings and modulelink, as WHMCS passes them
 */
function relicalbilling_output(array $vars): void
{
    $link = is_string($vars['modulelink'] ?? null) && $vars['modulelink'] !== ''
        ? $vars['modulelink']
        : 'addonmodules.php?module=' . \WHMCS\Module\Server\Relical\Support\Module::ADDON_MODULE;
    $isPost = ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST';
    $tokenValid = false;
    if ($isPost && function_exists('check_token')) {
        // check_token stops the request when the token is wrong.
        check_token('WHMCS.admin.default');
        $tokenValid = is_string($_POST['token'] ?? null) && $_POST['token'] !== '';
    }
    $adminId = $_SESSION['adminid'] ?? null;
    $actor = (is_int($adminId) || (is_string($adminId) && ctype_digit($adminId))) && (int) $adminId > 0
        ? 'admin:' . (int) $adminId
        : 'admin';
    try {
        $token = function_exists('generate_token') ? (string) generate_token('plain') : '';
        echo \WHMCS\Module\Server\Relical\Admin\AdminPage::fromWhmcs()->render(
            $_GET,
            $isPost ? $_POST : null,
            $tokenValid,
            $actor,
            $link,
            $token
        );
    } catch (\Throwable $e) {
        echo '<div class="alert alert-danger">'
            . htmlspecialchars(\WHMCS\Module\Server\Relical\Support\Module::DISPLAY_NAME . ' could not show this page: ' . $e->getMessage(), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8')
            . '</div>';
    }
}

/**
 * The client page, index.php?m=relicalbilling (plan D2.3, D2.4, D6):
 * Client\ClientPage checks that the logged-in client (WHMCS's session uid)
 * owns the service and addon named and that the logged-in user may order
 * or manage products on the account (Client\UserRights), then lists the service's domains that
 * can be archived with their price, orders the archiving addon for one, or
 * chooses the domain of a Pending addon. A POST is acted on only with
 * WHMCS's CSRF token (check_token). The templates escape every value.
 * https://developers.whmcs.com/addon-modules/client-area-output/
 *
 * @param array<string, mixed> $vars the module's settings, as WHMCS passes them
 * @return array{pagetitle: string, breadcrumb: array<string, string>, templatefile: string, requirelogin: bool, forcessl: bool, vars: array<string, mixed>}
 */
function relicalbilling_clientarea(array $vars): array
{
    $clientId = isset($_SESSION['uid']) && is_numeric($_SESSION['uid']) ? (int) $_SESSION['uid'] : 0;
    $isPost = ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST';
    $tokenValid = false;
    if ($isPost && function_exists('check_token')) {
        // check_token stops the request when the token is wrong.
        check_token('WHMCS.default');
        $tokenValid = true;
    }
    $page = \WHMCS\Module\Server\Relical\Client\ClientPage::fromWhmcs();
    $rights = \WHMCS\Module\Server\Relical\Client\UserRights::fromWhmcs($clientId);
    $result = $page->handle($clientId, $_GET, $isPost ? $_POST : null, $tokenValid, $rights);
    $title = is_string($result['vars']['title'] ?? null) ? $result['vars']['title'] : '';
    $result['vars']['token'] = function_exists('generate_token') ? (string) generate_token('plain') : '';

    return [
        'pagetitle' => $title,
        'breadcrumb' => ['index.php?m=relicalbilling' => $title],
        'templatefile' => 'templates/client/' . $result['view'],
        'requirelogin' => true,
        'forcessl' => false,
        'vars' => $result['vars'],
    ];
}
