<?php

// SPDX-License-Identifier: GPL-3.0-or-later

declare(strict_types=1);

namespace WHMCS\Module\Server\Relical\Api;

use WHMCS\Module\Server\Relical\Api\Exception\TransportException;

/**
 * Carries one agent.php packet to a Relical for Plesk server and brings its
 * answer back. CurlTransport is the real one; the fake Relical for Plesk of
 * the tests implements this interface (Factory::$transportFactory).
 */
interface HttpTransportInterface
{
    /**
     * POSTs $packet to $credentials->url() with the KEY header and returns
     * the body of an HTTP 200 answer.
     *
     * @throws TransportException when the server was not reached, did not
     *         answer HTTP 200 in time, or answered more than the size cap
     */
    public function post(Credentials $credentials, string $packet): string;
}
