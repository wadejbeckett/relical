<?php

// SPDX-License-Identifier: GPL-3.0-or-later

declare(strict_types=1);

namespace WHMCS\Module\Server\Relical\Whmcs;

/**
 * A WHMCS server record (tblservers). $encryptedPassword is the Password
 * field as WHMCS stores it, encrypted; only WHMCS's DecryptPassword opens it
 * (plan D5), and it is never logged.
 */
final class ServerRow
{
    public function __construct(
        public readonly int $id,
        public readonly string $name,
        public readonly string $hostname,
        public readonly string $ipAddress,
        public readonly string $type,
        public readonly string $username,
        public readonly string $encryptedPassword,
        public readonly bool $secure,
        public readonly ?int $port,
        public readonly bool $disabled,
    ) {
    }

    /** Keeps the encrypted password out of var_dump and print_r. */
    public function __debugInfo(): array
    {
        $info = get_object_vars($this);
        $info['encryptedPassword'] = '***';
        return $info;
    }
}
