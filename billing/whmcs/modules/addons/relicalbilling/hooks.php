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
