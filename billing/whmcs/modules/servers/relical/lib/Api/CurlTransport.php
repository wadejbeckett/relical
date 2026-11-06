<?php

// SPDX-License-Identifier: GPL-3.0-or-later

declare(strict_types=1);

namespace WHMCS\Module\Server\Relical\Api;

use WHMCS\Module\Server\Relical\Api\Exception\ResponseTooLargeException;
use WHMCS\Module\Server\Relical\Api\Exception\TransportException;

/**
 * The real transport (plan D5, W6): HTTPS POST to agent.php with the KEY
 * header and nothing else that authenticates, a 5-second connect timeout and
 * a 30-second total, an answer cap of 16 MiB, no redirects.
 *
 * Certificate verification is always on: the chain (VERIFYPEER) and the
 * host name (VERIFYHOST 2) are checked on every request, pinned or not.
 *
 * A pinned server (Credentials::pin(), from the tls_pins setting) may have
 * a self-signed certificate. Before anything is sent, a TLS handshake alone
 * (no HTTP, no key) fetches the server's certificate with PHP's own checks:
 * peer and name verified, a self-signed certificate allowed only through
 * peer_fingerprint, the SHA-256 fingerprint of its DER bytes equal to the
 * pin. The request then trusts that certificate alone as its CA (CAINFO) and
 * pins its public key (PINNEDPUBLICKEY), so it reaches the same server with
 * verification still on. A pinned certificate must therefore name the host
 * the module calls, like any other.
 */
final class CurlTransport implements HttpTransportInterface
{
    public const CONNECT_TIMEOUT_MS = 5000;

    public const TOTAL_TIMEOUT_MS = 30000;

    public const MAX_RESPONSE_BYTES = 16 * 1024 * 1024;

    /**
     * @param string|null $caFile a CA bundle used in place of the system's
     *        for servers without a pin; verification stays on
     */
    public function __construct(
        private readonly int $connectTimeoutMs = self::CONNECT_TIMEOUT_MS,
        private readonly int $totalTimeoutMs = self::TOTAL_TIMEOUT_MS,
        private readonly int $maxResponseBytes = self::MAX_RESPONSE_BYTES,
        private readonly ?string $caFile = null,
    ) {
    }

    public function post(Credentials $credentials, string $packet): string
    {
        $deadline = hrtime(true) + $this->totalTimeoutMs * 1_000_000;
        $server = $credentials->serverKey();
        $pinFile = null;

        try {
            $options = [
                CURLOPT_URL => $credentials->url(),
                CURLOPT_POST => true,
                CURLOPT_POSTFIELDS => $packet,
                CURLOPT_HTTPHEADER => [
                    $credentials->keyHeader(),
                    'Content-Type: text/xml; charset=UTF-8',
                    'Expect:',
                ],
                CURLOPT_HEADER => false,
                CURLOPT_FOLLOWLOCATION => false,
                CURLOPT_MAXREDIRS => 0,
                CURLOPT_SSL_VERIFYPEER => true,
                CURLOPT_SSL_VERIFYHOST => 2,
                CURLOPT_CONNECTTIMEOUT_MS => $this->connectTimeoutMs,
                CURLOPT_NOSIGNAL => true,
            ];

            $pin = $credentials->pin();
            if ($pin !== null) {
                [$pem, $publicKeyPin] = $this->pinnedCertificate($credentials, $pin, $deadline);
                $pinFile = tempnam(sys_get_temp_dir(), 'relical-pin-');
                if ($pinFile === false || file_put_contents($pinFile, $pem) === false) {
                    throw new TransportException('the pinned certificate of ' . $server . ' could not be written to a temporary file');
                }
                $options[CURLOPT_CAINFO] = $pinFile;
                $options[CURLOPT_PINNEDPUBLICKEY] = 'sha256//' . $publicKeyPin;
            } elseif ($this->caFile !== null) {
                $options[CURLOPT_CAINFO] = $this->caFile;
            }

            $options[CURLOPT_TIMEOUT_MS] = $this->remainingMs($deadline, $server);

            return $this->exchange($options, $server);
        } finally {
            if (is_string($pinFile) && is_file($pinFile)) {
                unlink($pinFile);
            }
        }
    }

    /** @param array<int, mixed> $options */
    private function exchange(array $options, string $server): string
    {
        $handle = curl_init();
        if ($handle === false) {
            throw new TransportException('curl could not be started for ' . $server);
        }
        $received = '';
        $tooLarge = false;
        $limit = $this->maxResponseBytes;
        $options[CURLOPT_WRITEFUNCTION] = static function ($handle, string $data) use (&$received, &$tooLarge, $limit): int {
            if (strlen($received) + strlen($data) > $limit) {
                $tooLarge = true;

                return 0;
            }
            $received .= $data;

            return strlen($data);
        };
        if (!curl_setopt_array($handle, $options)) {
            throw new TransportException('curl refused the options for ' . $server);
        }

        curl_exec($handle);
        $errno = curl_errno($handle);
        $error = curl_error($handle);
        $status = (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE);

        if ($tooLarge) {
            throw new ResponseTooLargeException(sprintf(
                'the answer of %s passed %d bytes and was not read further',
                $server,
                $this->maxResponseBytes
            ));
        }
        if ($errno !== 0) {
            throw new TransportException('Plesk at ' . $server . ' could not be reached: ' . $error);
        }
        if ($status !== 200) {
            throw new TransportException('Plesk at ' . $server . ' answered HTTP ' . $status);
        }

        return $received;
    }

    /**
     * The server's certificate, checked against the pin by a handshake that
     * sends nothing: its PEM and the base64 SHA-256 of its public key.
     *
     * @return array{string, string}
     */
    private function pinnedCertificate(Credentials $credentials, string $pin, int $deadline): array
    {
        $server = $credentials->serverKey();
        $ssl = [
            'verify_peer' => true,
            'verify_peer_name' => true,
            'peer_name' => $credentials->host(),
            'allow_self_signed' => true,
            'peer_fingerprint' => ['sha256' => $pin],
            'capture_peer_cert' => true,
            'SNI_enabled' => true,
            'disable_compression' => true,
        ];
        if ($this->caFile !== null) {
            $ssl['cafile'] = $this->caFile;
        }
        $context = stream_context_create(['ssl' => $ssl]);

        $warnings = [];
        set_error_handler(static function (int $level, string $message) use (&$warnings): bool {
            $warnings[] = preg_replace('/^[a-z_]+\(\): /', '', $message) ?? $message;

            return true;
        });
        $socket = false;
        try {
            $socket = stream_socket_client(
                'tcp://' . $server,
                $errno,
                $errstr,
                $this->connectTimeoutMs / 1000,
                STREAM_CLIENT_CONNECT,
                $context
            );
            if ($socket === false) {
                throw new TransportException('Plesk at ' . $server . ' could not be reached: ' . ($errstr !== '' ? $errstr : implode('; ', $warnings)));
            }
            $remaining = $this->remainingMs($deadline, $server);
            stream_set_timeout($socket, intdiv($remaining, 1000), ($remaining % 1000) * 1000);
            $secured = stream_socket_enable_crypto(
                $socket,
                true,
                STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT | STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT
            );
            if ($secured !== true) {
                throw new TransportException(
                    'the certificate of ' . $server . ' failed verification against its pinned fingerprint: '
                    . ($warnings !== [] ? implode('; ', $warnings) : 'the handshake did not complete')
                );
            }
            $params = stream_context_get_params($socket);
            $certificate = $params['options']['ssl']['peer_certificate'] ?? null;
            if (!$certificate instanceof \OpenSSLCertificate || openssl_x509_fingerprint($certificate, 'sha256') !== $pin) {
                throw new TransportException('the certificate of ' . $server . ' does not match its pinned fingerprint');
            }
            if (!openssl_x509_export($certificate, $pem)) {
                throw new TransportException('the pinned certificate of ' . $server . ' could not be read');
            }
            $key = openssl_pkey_get_public($certificate);
            $details = $key === false ? false : openssl_pkey_get_details($key);
            if (!is_array($details) || !is_string($details['key'] ?? null)) {
                throw new TransportException('the public key of the pinned certificate of ' . $server . ' could not be read');
            }
            $der = base64_decode((string) preg_replace('/-----[A-Z ]+-----|\s+/', '', $details['key']), true);
            if ($der === false) {
                throw new TransportException('the public key of the pinned certificate of ' . $server . ' could not be read');
            }

            return [$pem, base64_encode(hash('sha256', $der, true))];
        } finally {
            restore_error_handler();
            if (is_resource($socket)) {
                fclose($socket);
            }
        }
    }

    private function remainingMs(int $deadline, string $server): int
    {
        $remaining = intdiv($deadline - hrtime(true), 1_000_000);
        if ($remaining <= 0) {
            throw new TransportException('Plesk at ' . $server . ' could not be reached: the total timeout of ' . $this->totalTimeoutMs . ' ms passed');
        }

        return $remaining;
    }
}
