<?php

// SPDX-License-Identifier: GPL-3.0-or-later

declare(strict_types=1);

namespace WHMCS\Module\Server\Relical\Api\Exception;

/**
 * Plesk error 1006: the key does not belong to a Plesk administrator. The
 * hook refuses every caller that is not one (7b.1, F38 and F39).
 */
final class PermissionDeniedException extends PleskErrorException
{
    public const CODE = 1006;
}
