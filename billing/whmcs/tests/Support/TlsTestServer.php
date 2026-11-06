<?php

declare(strict_types=1);

namespace Relical\Whmcs\Tests\Support;

/**
 * Runs tls-server.php as a child PHP process on 127.0.0.1 with a freshly
 * made self-signed certificate, so CurlTransport is tested against a real
 * TLS handshake and a real HTTP exchange without leaving the machine.
 *
 * The certificate names "localhost" only (subjectAltName DNS:localhost), so
 * a request to https://localhost:<port>/ matches it and one to
 * https://127.0.0.1:<port>/ does not.
 *
 * With "later" in the script the server changes certificate after the first
 * connection, as a second server behind the same name would: "other" serves
 * an unrelated self-signed certificate (another key, also naming
 * localhost), "signed" makes the first certificate a CA and serves a leaf
 * certificate it signed (another key, also naming localhost).
 */
final class TlsTestServer
{
    /** @var resource */
    private $process;

    /** @var array<int, resource> */
    private array $pipes;

    private bool $stopped = false;

    /**
     * @param resource $process
     * @param array<int, resource> $pipes
     */
    private function __construct(
        public readonly string $directory,
        public readonly int $port,
        $process,
        array $pipes,
    ) {
        $this->process = $process;
        $this->pipes = $pipes;
    }

    /**
     * @param array<string, mixed> $script the answer, as tls-server.php describes
     */
    public static function start(array $script): self
    {
        $directory = sys_get_temp_dir() . '/relical-whmcs-tls-' . bin2hex(random_bytes(6));
        if (!mkdir($directory, 0700)) {
            throw new \RuntimeException('cannot create ' . $directory);
        }
        $later = $script['later'] ?? null;
        if ($later === 'signed') {
            [$ca, $caKey] = self::makeCertificate($directory, 'cert.pem', 'key.pem', true);
            self::makeCertificate($directory, 'later-cert.pem', 'later-key.pem', false, $ca, $caKey);
        } else {
            self::makeCertificate($directory, 'cert.pem', 'key.pem', false);
            if ($later === 'other') {
                self::makeCertificate($directory, 'later-cert.pem', 'later-key.pem', false);
            } elseif ($later !== null) {
                throw new \InvalidArgumentException('later must be "other" or "signed"');
            }
        }
        file_put_contents($directory . '/script.json', json_encode($script, JSON_THROW_ON_ERROR));

        $process = proc_open(
            [PHP_BINARY, __DIR__ . '/tls-server.php', $directory],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['file', $directory . '/stderr.log', 'a']],
            $pipes
        );
        if (!is_resource($process)) {
            throw new \RuntimeException('cannot start tls-server.php');
        }
        $line = fgets($pipes[1]);
        if ($line === false || preg_match('/^\d+$/', trim($line)) !== 1) {
            proc_terminate($process);
            throw new \RuntimeException('tls-server.php did not start: ' . (string) @file_get_contents($directory . '/stderr.log'));
        }

        return new self($directory, (int) trim($line), $process, $pipes);
    }

    /**
     * A certificate naming localhost and its key, written to $certFile and
     * $keyFile: self-signed, or signed by $issuer and $issuerKey.
     *
     * @return array{\OpenSSLCertificate, \OpenSSLAsymmetricKey}
     */
    private static function makeCertificate(
        string $directory,
        string $certFile,
        string $keyFile,
        bool $isCa,
        ?\OpenSSLCertificate $issuer = null,
        ?\OpenSSLAsymmetricKey $issuerKey = null,
    ): array {
        $config = $directory . '/openssl.cnf';
        file_put_contents($config, implode("\n", [
            '[req]',
            'distinguished_name = dn',
            '[dn]',
            '[server]',
            'subjectAltName = DNS:localhost',
            'basicConstraints = critical,CA:FALSE',
            'keyUsage = critical,digitalSignature,keyEncipherment',
            'extendedKeyUsage = serverAuth',
            '[ca]',
            'subjectAltName = DNS:localhost',
            'basicConstraints = critical,CA:TRUE',
            'keyUsage = critical,digitalSignature,keyEncipherment,keyCertSign',
            'extendedKeyUsage = serverAuth',
            '',
        ]));
        $options = ['config' => $config, 'digest_alg' => 'sha256', 'private_key_type' => OPENSSL_KEYTYPE_RSA, 'private_key_bits' => 2048];
        $key = openssl_pkey_new($options);
        if ($key === false) {
            throw new \RuntimeException('cannot make a key: ' . (string) openssl_error_string());
        }
        // A certificate whose subject equals its issuer's reads as self-signed,
        // so a signed one carries a name of its own.
        $request = openssl_csr_new(['commonName' => $issuer === null ? 'Plesk' : 'Plesk leaf'], $key, $options);
        if (!$request instanceof \OpenSSLCertificateSigningRequest) {
            throw new \RuntimeException('cannot make a request: ' . (string) openssl_error_string());
        }
        $certificate = openssl_csr_sign(
            $request,
            $issuer,
            $issuerKey ?? $key,
            2,
            $options + ['x509_extensions' => $isCa ? 'ca' : 'server'],
            random_int(1, PHP_INT_MAX)
        );
        if ($certificate === false) {
            throw new \RuntimeException('cannot sign: ' . (string) openssl_error_string());
        }
        openssl_x509_export($certificate, $pem);
        openssl_pkey_export($key, $keyPem, null, $options);
        file_put_contents($directory . '/' . $certFile, $pem);
        file_put_contents($directory . '/' . $keyFile, $keyPem);
        chmod($directory . '/' . $keyFile, 0600);

        return [$certificate, $key];
    }

    public function url(string $host = 'localhost'): string
    {
        return 'https://' . $host . ':' . $this->port . '/enterprise/control/agent.php';
    }

    public function certificateFile(): string
    {
        return $this->directory . '/cert.pem';
    }

    /** The SHA-256 fingerprint of the certificate's DER bytes, lower-case hex. */
    public function fingerprint(): string
    {
        return openssl_x509_fingerprint((string) file_get_contents($this->certificateFile()), 'sha256') ?: '';
    }

    /** @return list<array{head: string, body: string}> */
    public function requests(): array
    {
        $file = $this->directory . '/requests.jsonl';
        if (!is_file($file)) {
            return [];
        }
        $requests = [];
        foreach (file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
            /** @var array{head: string, body: string} $request */
            $request = json_decode($line, true, 512, JSON_THROW_ON_ERROR);
            $requests[] = $request;
        }

        return $requests;
    }

    public function stop(): void
    {
        if ($this->stopped) {
            return;
        }
        $this->stopped = true;
        foreach ($this->pipes as $pipe) {
            fclose($pipe);
        }
        proc_terminate($this->process, 9);
        proc_close($this->process);
        foreach (glob($this->directory . '/*') ?: [] as $file) {
            unlink($file);
        }
        rmdir($this->directory);
    }

    public function __destruct()
    {
        $this->stop();
    }
}
