<?php

// SPDX-License-Identifier: GPL-3.0-or-later

declare(strict_types=1);

namespace WHMCS\Module\Server\Relical\Support;

/**
 * No Relical for WHMCS server record can be used for a call, and none is
 * guessed (plan D5). The message is for the administrator (CreateAccount
 * returns it) and names records by id and host; it never carries a
 * password, encrypted or not.
 */
final class ServerResolutionException extends \RuntimeException
{
}
