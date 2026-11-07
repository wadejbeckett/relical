<?php

// SPDX-License-Identifier: GPL-3.0-or-later

/*
 * Relical for WHMCS: the provisioning module, attached to a product addon of
 * type Independent Product. WHMCS calls relical_*() for the addon; the
 * settings, hooks and pages live in the addon module relicalbilling.
 * https://developers.whmcs.com/provisioning-modules/
 */

declare(strict_types=1);

if (!defined('WHMCS')) {
    die('This file cannot be accessed directly');
}

require_once __DIR__ . '/lib/autoload.php';

/**
 * https://developers.whmcs.com/provisioning-modules/meta-data-params/
 *
 * @return array{DisplayName: string, APIVersion: string, RequiresServer: bool}
 */
function relical_MetaData(): array
{
    return [
        'DisplayName' => \WHMCS\Module\Server\Relical\Support\Module::DISPLAY_NAME,
        'APIVersion' => '1.1',
        'RequiresServer' => true,
    ];
}

/**
 * https://developers.whmcs.com/provisioning-modules/config-options/
 * The addon needs no options of its own: what it archives and how it is
 * billed come from the addon module's settings.
 *
 * @return array<string, array<string, mixed>>
 */
function relical_ConfigOptions(): array
{
    return [];
}

/**
 * The Test Connection button of a Relical for WHMCS server record
 * (https://developers.whmcs.com/provisioning-modules/supported-functions/):
 * calls info on the Plesk server with the values on the form and passes
 * only a server that speaks control API version 1 and offers every
 * operation the module calls (plan D5). The certificate pins come from the
 * addon module's settings. Nothing here may stop the page, so every fault
 * becomes the error WHMCS shows.
 *
 * @param array<string, mixed> $params
 * @return array{success: bool, error: string}
 */
function relical_TestConnection(array $params): array
{
    try {
        $pins = \WHMCS\Module\Server\Relical\Support\Settings::load(
            \WHMCS\Module\Server\Relical\Whmcs\CapsuleRepository::fromWhmcs()
        )->tlsPins();
    } catch (\Throwable $e) {
        return ['success' => false, 'error' => 'The settings of the addon module could not be read: ' . $e->getMessage()];
    }

    try {
        return \WHMCS\Module\Server\Relical\Support\ConnectionTest::run($params, $pins);
    } catch (\Throwable $e) {
        $key = $params['serverpassword'] ?? null;
        $message = $e->getMessage();

        return ['success' => false, 'error' => is_string($key) && $key !== '' ? str_replace($key, '***', $message) : $message];
    }
}

/**
 * The addon was ordered and paid, or an administrator pressed Create: binds
 * its domain and switches archiving on. Any failure is an error and the
 * addon stays Pending (plan D4).
 * https://developers.whmcs.com/provisioning-modules/supported-functions/
 *
 * @param array<string, mixed> $params
 */
function relical_CreateAccount(array $params): string
{
    return \WHMCS\Module\Server\Relical\Lifecycle\Actions::moduleCall('create', $params);
}

/**
 * The addon was suspended: archiving is frozen. "success" once the desired
 * state is recorded, whether or not Plesk could be reached (plan D4).
 *
 * @param array<string, mixed> $params
 */
function relical_SuspendAccount(array $params): string
{
    return \WHMCS\Module\Server\Relical\Lifecycle\Actions::moduleCall('suspend', $params);
}

/**
 * The addon was unsuspended: the API's freeze is lifted. "success" once the
 * desired state is recorded (plan D4).
 *
 * @param array<string, mixed> $params
 */
function relical_UnsuspendAccount(array $params): string
{
    return \WHMCS\Module\Server\Relical\Lifecycle\Actions::moduleCall('unsuspend', $params);
}

/**
 * The addon was terminated: archiving ends, Plesk holds the archive, and
 * the last storage is charged. "success" once the desired state is
 * recorded, so a termination is never blocked by Plesk (plan D4).
 *
 * @param array<string, mixed> $params
 */
function relical_TerminateAccount(array $params): string
{
    return \WHMCS\Module\Server\Relical\Lifecycle\Actions::moduleCall('terminate', $params);
}

/**
 * The custom buttons on the addon's admin page (plan D6):
 * https://developers.whmcs.com/provisioning-modules/custom-functions/
 * Each label calls relical_<value>($params). Neither changes billing.
 *
 * @return array<string, string>
 */
function relical_AdminCustomButtonArray(): array
{
    return \WHMCS\Module\Server\Relical\Admin\AddonView::buttons();
}

/**
 * "Check state": asks Plesk for the domain's archive state (archive-get)
 * and keeps the answer for the admin fields and the module page. Writes
 * nothing that is billed and nothing to the addon's notes.
 *
 * @param array<string, mixed> $params
 */
function relical_CheckState(array $params): string
{
    return \WHMCS\Module\Server\Relical\Admin\AddonView::checkStateCall($params);
}

/**
 * "Read usage now": reads the addon's usage from Plesk by the cron's own
 * rules (the day keeps its highest figure; a failure carries the last one).
 * Raises no charge.
 *
 * @param array<string, mixed> $params
 */
function relical_ReadUsageNow(array $params): string
{
    return \WHMCS\Module\Server\Relical\Admin\AddonView::readUsageCall($params);
}

/**
 * The fields of the addon's admin tab (plan D6), from the module's own
 * tables, never from a call to Plesk:
 * https://developers.whmcs.com/provisioning-modules/admin-area-functions/
 * Whether WHMCS renders them for a product addon is settled by the licensed
 * run (plan 5.3 item 13); the module page shows the same facts.
 *
 * @param array<string, mixed> $params
 * @return array<string, string> field label => HTML
 */
function relical_AdminServicesTabFields(array $params): array
{
    return \WHMCS\Module\Server\Relical\Admin\AddonView::tabFieldsCall($params);
}
