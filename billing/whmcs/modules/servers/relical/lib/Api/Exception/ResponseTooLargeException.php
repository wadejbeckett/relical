<?php

// SPDX-License-Identifier: GPL-3.0-or-later

declare(strict_types=1);

namespace WHMCS\Module\Server\Relical\Api\Exception;

/** The answer passed CurlTransport::MAX_RESPONSE_BYTES and was not read further. */
final class ResponseTooLargeException extends TransportException
{
}
