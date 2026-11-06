<?php

// SPDX-License-Identifier: GPL-3.0-or-later

declare(strict_types=1);

namespace WHMCS\Module\Server\Relical\Api\Exception;

/**
 * Plesk answered with an error of its own: <status>error</status> with
 * <errcode> and <errtext>, either in the call's <result> (a pm_Exception code the
 * hook throws passes through, F49) or
 * at packet level in <system> before any hook ran (1001 a wrong password,
 * 11003 a key used from another address, F40 and F41). The control
 * interface's own refusals are JSON ("ok": false) and never arrive here,
 * except the permission refusal (PermissionDeniedException).
 */
class PleskErrorException extends ApiException
{
    public function __construct(
        private readonly int $pleskCode,
        private readonly string $pleskText,
    ) {
        parent::__construct(sprintf('Plesk refused the call (error %d: %s)', $pleskCode, $pleskText), $pleskCode);
    }

    public function pleskCode(): int
    {
        return $this->pleskCode;
    }

    public function pleskText(): string
    {
        return $this->pleskText;
    }
}
