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
