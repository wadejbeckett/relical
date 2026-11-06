<?php

declare(strict_types=1);

namespace Relical\Whmcs\Tests\Support;

use WHMCS\Module\Server\Relical\Api\Credentials;
use WHMCS\Module\Server\Relical\Api\HttpTransportInterface;

/**
 * The fake Relical for Plesk with a second request run in the middle of a
 * first: once the fake has answered the first call of $operation, $between
 * runs (another page or the converger doing its work), and only then is
 * the answer handed back to the caller. It stands for two WHMCS requests
 * that read the same binding, each call Plesk, and save.
 */
final class InterleavingTransport implements HttpTransportInterface
{
    private bool $ran = false;

    /** @param \Closure(): void $between */
    public function __construct(
        private readonly FakeRelicalPlesk $fake,
        private readonly string $operation,
        private readonly \Closure $between,
    ) {
    }

    public function post(Credentials $credentials, string $packet): string
    {
        $before = count($this->fake->calls());
        $body = $this->fake->post($credentials, $packet);
        $calls = $this->fake->calls();
        if (!$this->ran && count($calls) > $before && $calls[count($calls) - 1]['operation'] === $this->operation) {
            $this->ran = true;
            ($this->between)();
        }

        return $body;
    }

    public function ran(): bool
    {
        return $this->ran;
    }
}
