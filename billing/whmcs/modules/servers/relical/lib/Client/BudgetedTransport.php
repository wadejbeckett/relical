<?php

// SPDX-License-Identifier: GPL-3.0-or-later

declare(strict_types=1);

namespace WHMCS\Module\Server\Relical\Client;

use WHMCS\Module\Server\Relical\Api\Credentials;
use WHMCS\Module\Server\Relical\Api\HttpTransportInterface;

/**
 * The transport of the client page: every request to Plesk is taken from
 * the client's CallBudget before it is sent, so the limit counts real
 * calls, a retry included.
 */
final class BudgetedTransport implements HttpTransportInterface
{
    public function __construct(
        private readonly HttpTransportInterface $inner,
        private readonly CallBudget $budget,
        private readonly int $clientId,
    ) {
    }

    public function post(Credentials $credentials, string $packet): string
    {
        if (!$this->budget->take($this->clientId)) {
            throw new BudgetExceededException(sprintf(
                'Client %d has made %d calls to Plesk from the client page within %d seconds',
                $this->clientId,
                CallBudget::LIMIT,
                CallBudget::WINDOW
            ));
        }

        return $this->inner->post($credentials, $packet);
    }
}
