<?php

// SPDX-License-Identifier: GPL-3.0-or-later

declare(strict_types=1);

namespace WHMCS\Module\Server\Relical\Support;

use WHMCS\Module\Server\Relical\Api\Credentials;

/**
 * The Relical for WHMCS server record a call goes to (ServerResolver): its
 * tblservers id, which the binding records, and the credentials built from
 * it. $source says which step of plan D5 found it.
 */
final class ResolvedServer
{
    /** The server* values WHMCS passed with the module call. */
    public const FROM_PARAMS = 'params';

    /** The addon's own server (tblhostingaddons.server), key decrypted. */
    public const FROM_ADDON_SERVER = 'addon-server';

    /** The one Relical record whose host is the parent service's server's. */
    public const FROM_HOST = 'host';

    /** A server record named by its id (the usage reader, the converger). */
    public const FROM_RECORD = 'record';

    public function __construct(
        public readonly int $serverId,
        public readonly Credentials $credentials,
        public readonly string $source,
    ) {
    }
}
