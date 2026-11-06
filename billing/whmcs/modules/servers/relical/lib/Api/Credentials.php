<?php

// SPDX-License-Identifier: GPL-3.0-or-later

declare(strict_types=1);

namespace WHMCS\Module\Server\Relical\Api;

use WHMCS\Module\Server\Relical\Api\Exception\InvalidRequestException;

/**
 * Where one Relical for Plesk server is and how the module proves itself to
 * it (plan D5): the panel's host and port, a Plesk secret key of the Plesk
 * administrator sent as the KEY header (the only authentication the module
 * sends), and optionally the SHA-256 fingerprint of the panel's certificate
 * (the tls_pins setting, for a self-signed panel).
 *
 * The key is kept inside a closure, so print_r, var_dump, var_export and
 * json_encode of this object never show it, and serialising it fails.
 */
final class Credentials
{
    public const DEFAULT_PORT = 8443;

    public const PATH = '/enterprise/control/agent.php';

    /** @var \Closure(): string */
    private readonly \Closure $secret;

    private function __construct(
        private readonly string $host,
        private readonly int $port,
        #[\SensitiveParameter] string $secretKey,
        private readonly ?string $pin,
    ) {
        $this->secret = static fn (): string => $secretKey;
    }

    /**
     * @param string $host the panel's host name or IP address, nothing else
     * @param string $secretKey created with plesk bin secret_key --create
     * @param string|null $pin the certificate's SHA-256 fingerprint in hex,
     *        with or without colons; null or empty for none
     */
    public static function create(
        string $host,
        #[\SensitiveParameter] string $secretKey,
        ?string $pin = null,
        int $port = self::DEFAULT_PORT,
    ): self {
        $host = strtolower($host);
        $isIp = filter_var($host, FILTER_VALIDATE_IP) !== false;
        if (!$isIp && (
            preg_match('/^[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?(?:\.[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?)*$/D', $host) !== 1
            || strlen($host) > 253
        )) {
            throw new InvalidRequestException('the Plesk host must be a host name or an IP address, without scheme, port or path');
        }
        if ($port < 1 || $port > 65535) {
            throw new InvalidRequestException('the Plesk port must be between 1 and 65535');
        }
        if ($secretKey === '') {
            throw new InvalidRequestException('the Plesk secret key is empty');
        }
        if (preg_match('/^[\x21-\x7e]+$/D', $secretKey) !== 1) {
            throw new InvalidRequestException('the Plesk secret key holds characters that an HTTP header cannot carry');
        }
        $normalised = null;
        if ($pin !== null && $pin !== '') {
            $normalised = strtolower(str_replace(':', '', $pin));
            if (preg_match('/^[0-9a-f]{64}$/D', $normalised) !== 1) {
                throw new InvalidRequestException('a certificate pin must be a SHA-256 fingerprint: 64 hexadecimal digits');
            }
        }

        return new self($host, $port, $secretKey, $normalised);
    }

    public function host(): string
    {
        return $this->host;
    }

    public function port(): int
    {
        return $this->port;
    }

    /** The pinned SHA-256 fingerprint of the panel's certificate, lower-case hex, or null. */
    public function pin(): ?string
    {
        return $this->pin;
    }

    /** host:port, the name of the server's CircuitBreaker and of the server in messages. */
    public function serverKey(): string
    {
        return $this->hostForUrl() . ':' . $this->port;
    }

    public function url(): string
    {
        return 'https://' . $this->serverKey() . self::PATH;
    }

    /** The one header that authenticates the module. Only the transport sends it. */
    public function keyHeader(): string
    {
        return 'KEY: ' . ($this->secret)();
    }

    /**
     * The strings logModuleCall must mask ($replaceVars, plan D5).
     *
     * @return list<string>
     */
    public function replaceVars(): array
    {
        return [($this->secret)()];
    }

    /** $text with every occurrence of the secret key replaced by ***. */
    public function mask(string $text): string
    {
        return str_replace(($this->secret)(), '***', $text);
    }

    private function hostForUrl(): string
    {
        return str_contains($this->host, ':') ? '[' . $this->host . ']' : $this->host;
    }

    /** @return array<string, mixed> */
    public function __debugInfo(): array
    {
        return ['host' => $this->host, 'port' => $this->port, 'pin' => $this->pin, 'secretKey' => '***'];
    }

    /** @return array<string, mixed> */
    public function __serialize(): array
    {
        throw new \LogicException('Relical for WHMCS credentials are never serialised');
    }
}
