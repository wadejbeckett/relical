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
        'fields' => [],
    ];
}
