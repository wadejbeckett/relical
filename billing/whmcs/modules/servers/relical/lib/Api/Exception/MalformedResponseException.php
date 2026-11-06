<?php

// SPDX-License-Identifier: GPL-3.0-or-later

declare(strict_types=1);

namespace WHMCS\Module\Server\Relical\Api\Exception;

/**
 * HTTP 200, but the body is not the answer 7b.1 describes: not XML, a
 * DOCTYPE, another extension or operation, Plesk's nested mapping instead
 * of the one JSON string in <json> (which loses types, F44 and F45), or JSON
 * that is not an object. Nothing in it is read.
 */
final class MalformedResponseException extends ApiException
{
}
