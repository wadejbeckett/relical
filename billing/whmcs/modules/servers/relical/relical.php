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
