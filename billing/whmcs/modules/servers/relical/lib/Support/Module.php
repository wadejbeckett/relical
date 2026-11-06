<?php

// SPDX-License-Identifier: GPL-3.0-or-later

declare(strict_types=1);

namespace WHMCS\Module\Server\Relical\Support;

/**
 * The module's identity. VERSION is the one version of Relical for WHMCS;
 * whmcs.json, the addon module's _config and the changelog carry the same
 * value (VersionAgreesTest).
 */
final class Module
{
    public const VERSION = '0.1.0';

    /** The display name WHMCS shows for both modules. */
    public const DISPLAY_NAME = 'Relical for WHMCS';

    /** The server module's name: modules/servers/relical, relical_*(). */
    public const SERVER_MODULE = 'relical';

    /** The addon module's name: modules/addons/relicalbilling, relicalbilling_*(). */
    public const ADDON_MODULE = 'relicalbilling';

    private function __construct()
    {
    }
}
