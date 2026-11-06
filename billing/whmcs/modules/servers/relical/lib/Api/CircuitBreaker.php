<?php

// SPDX-License-Identifier: GPL-3.0-or-later

declare(strict_types=1);

namespace WHMCS\Module\Server\Relical\Api;

use WHMCS\Module\Server\Relical\Api\Exception\CircuitOpenException;
use WHMCS\Module\Server\Relical\Api\Exception\TransportException;

/**
 * One per Relical server per PHP process (plan D4), shared by the usage
 * reader, the converger, the lifecycle functions and the reconciliation:
 * after the first transport failure, every further call to that server in
 * the process is refused without being made, so one unreachable panel costs
 * one connect timeout per cron run, not one per addon.
 *
 * It opens on a TransportException only. An answer from Plesk, even an
 * error or a malformed one, proves the server reachable and leaves it
 * closed. Nothing closes it again: a WHMCS cron run or page request is one
 * process, and the next one starts closed.
 */
final class CircuitBreaker
{
    /** @var array<string, self> */
    private static array $breakers = [];

    private ?string $openedBy = null;

    private function __construct(private readonly string $server)
    {
    }

    /** @param string $server Credentials::serverKey() */
    public static function forServer(string $server): self
    {
        return self::$breakers[$server] ??= new self($server);
    }

    public function server(): string
    {
        return $this->server;
    }

    public function isOpen(): bool
    {
        return $this->openedBy !== null;
    }

    /** @throws CircuitOpenException when the breaker is open */
    public function guard(): void
    {
        if ($this->openedBy !== null) {
            throw new CircuitOpenException(sprintf(
                'calls to %s are skipped for the rest of this run after a transport failure: %s',
                $this->server,
                $this->openedBy
            ));
        }
    }

    public function recordFailure(TransportException $failure): void
    {
        $this->openedBy ??= $failure->getMessage();
    }

    /**
     * Runs $exchange unless the breaker is open; a TransportException from
     * it opens the breaker and is rethrown.
     *
     * @template T
     * @param callable(): T $exchange
     * @return T
     */
    public function call(callable $exchange): mixed
    {
        $this->guard();
        try {
            return $exchange();
        } catch (TransportException $failure) {
            $this->recordFailure($failure);
            throw $failure;
        }
    }
}
