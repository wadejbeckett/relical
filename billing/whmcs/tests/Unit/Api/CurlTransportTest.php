<?php

declare(strict_types=1);

namespace Relical\Whmcs\Tests\Unit\Api;

use PHPUnit\Framework\TestCase;
use Relical\Whmcs\Tests\Support\TlsTestServer;
use WHMCS\Module\Server\Relical\Api\CurlTransport;
use WHMCS\Module\Server\Relical\Api\Credentials;
use WHMCS\Module\Server\Relical\Api\Exception\ResponseTooLargeException;
use WHMCS\Module\Server\Relical\Api\Exception\TransportException;

/**
 * The real transport against a real TLS server on 127.0.0.1 (TlsTestServer),
 * whose certificate is self-signed and names "localhost" only.
 */
final class CurlTransportTest extends TestCase
{
    private const KEY = 'c0ffee00-1234-4abc-8def-5ecre7k3y999';

    private const PACKET = '<packet><extension><call><relical><info/></relical></call></extension></packet>';

    private ?TlsTestServer $server = null;

    protected function tearDown(): void
    {
        $this->server?->stop();
        $this->server = null;
    }

    /** @param array<string, mixed> $script */
    private function serve(array $script = ['mode' => 'answer', 'status' => 200, 'body' => '<packet/>']): TlsTestServer
    {
        $this->server = TlsTestServer::start($script);

        return $this->server;
    }

    private function credentials(TlsTestServer $server, ?string $pin = null, string $host = 'localhost'): Credentials
    {
        return Credentials::create($host, self::KEY, $pin, $server->port);
    }

    private static function assertNoSecret(\Throwable $e): void
    {
        for ($cause = $e; $cause !== null; $cause = $cause->getPrevious()) {
            self::assertStringNotContainsString(self::KEY, $cause->getMessage());
            self::assertStringNotContainsString('KEY:', $cause->getMessage());
            self::assertStringNotContainsString(self::KEY, $cause->getTraceAsString());
        }
    }

    private static function failure(\Closure $call): TransportException
    {
        try {
            $call();
        } catch (TransportException $e) {
            self::assertNoSecret($e);

            return $e;
        }
        self::fail('the call did not fail');
    }

    public function testTheLimitsAreThoseOfThePlan(): void
    {
        self::assertSame(5000, CurlTransport::CONNECT_TIMEOUT_MS);
        self::assertSame(30000, CurlTransport::TOTAL_TIMEOUT_MS);
        self::assertSame(16 * 1024 * 1024, CurlTransport::MAX_RESPONSE_BYTES);
    }

    public function testASelfSignedPanelIsRefusedWithoutAPin(): void
    {
        $server = $this->serve();

        $e = self::failure(fn () => (new CurlTransport())->post($this->credentials($server), self::PACKET));

        self::assertStringContainsString('localhost:' . $server->port, $e->getMessage());
        self::assertSame([], $server->requests(), 'the key was sent to an unverified server');
    }

    public function testATrustedPanelGetsThePacketWithTheKeyHeaderOnly(): void
    {
        $server = $this->serve(['mode' => 'answer', 'status' => 200, 'body' => '<packet>answer</packet>']);

        $answer = (new CurlTransport(caFile: $server->certificateFile()))->post($this->credentials($server), self::PACKET);

        self::assertSame('<packet>answer</packet>', $answer);
        $requests = $server->requests();
        self::assertCount(1, $requests);
        self::assertStringStartsWith("POST /enterprise/control/agent.php HTTP/1.1\r\n", $requests[0]['head']);
        self::assertMatchesRegularExpression('/^KEY: ' . preg_quote(self::KEY, '/') . '\r?$/m', $requests[0]['head']);
        self::assertMatchesRegularExpression('/^Content-Type: text\/xml; charset=UTF-8\r?$/mi', $requests[0]['head']);
        self::assertDoesNotMatchRegularExpression('/^(HTTP_AUTH_LOGIN|HTTP_AUTH_PASSWD|Authorization|Cookie):/mi', $requests[0]['head']);
        self::assertSame(self::PACKET, $requests[0]['body']);
    }

    public function testAPinnedSelfSignedPanelIsReached(): void
    {
        $server = $this->serve(['mode' => 'answer', 'status' => 200, 'body' => '<packet>pinned</packet>']);
        $before = glob(sys_get_temp_dir() . '/relical-pin-*') ?: [];

        $answer = (new CurlTransport())->post($this->credentials($server, $server->fingerprint()), self::PACKET);

        self::assertSame('<packet>pinned</packet>', $answer);
        self::assertCount(1, $server->requests());
        self::assertSame($before, glob(sys_get_temp_dir() . '/relical-pin-*') ?: [], 'the pinned certificate file was left behind');
    }

    public function testAWrongPinIsRefusedBeforeAnythingIsSent(): void
    {
        $server = $this->serve();
        $wrong = strrev($server->fingerprint());

        $e = self::failure(fn () => (new CurlTransport())->post($this->credentials($server, $wrong), self::PACKET));

        self::assertStringContainsString('pinned', $e->getMessage());
        self::assertSame([], $server->requests());
    }

    public function testAPinDoesNotSwitchOffTheNameCheck(): void
    {
        $server = $this->serve();

        // Refused by the pinned handshake itself, before curl is started.
        $pinned = self::failure(fn () => (new CurlTransport())->post($this->credentials($server, $server->fingerprint(), '127.0.0.1'), self::PACKET));
        self::assertStringContainsString('failed verification against its pinned fingerprint', $pinned->getMessage());
        self::assertStringContainsString('did not match', $pinned->getMessage());

        self::failure(fn () => (new CurlTransport(caFile: $server->certificateFile()))->post($this->credentials($server, null, '127.0.0.1'), self::PACKET));

        self::assertSame([], $server->requests());
    }

    public function testAnAnswerOfExactlyTheCapIsRead(): void
    {
        $server = $this->serve(['mode' => 'answer', 'status' => 200, 'bodyBytes' => CurlTransport::MAX_RESPONSE_BYTES]);

        $answer = (new CurlTransport(caFile: $server->certificateFile()))->post($this->credentials($server), self::PACKET);

        self::assertSame(CurlTransport::MAX_RESPONSE_BYTES, strlen($answer));
    }

    public function testAnAnswerAboveTheCapIsRefused(): void
    {
        $server = $this->serve(['mode' => 'answer', 'status' => 200, 'bodyBytes' => CurlTransport::MAX_RESPONSE_BYTES + 1]);

        $e = self::failure(fn () => (new CurlTransport(caFile: $server->certificateFile()))->post($this->credentials($server), self::PACKET));

        self::assertInstanceOf(ResponseTooLargeException::class, $e);
        self::assertStringContainsString('16777216', $e->getMessage());
    }

    public function testAnHttpErrorIsATransportFailure(): void
    {
        $server = $this->serve(['mode' => 'answer', 'status' => 500, 'body' => 'internal error']);

        $e = self::failure(fn () => (new CurlTransport(caFile: $server->certificateFile()))->post($this->credentials($server), self::PACKET));

        self::assertStringContainsString('HTTP 500', $e->getMessage());
    }

    public function testARedirectIsNotFollowed(): void
    {
        $server = $this->serve(['mode' => 'answer', 'status' => 302, 'headers' => ['Location: /elsewhere'], 'body' => '']);

        $e = self::failure(fn () => (new CurlTransport(caFile: $server->certificateFile()))->post($this->credentials($server), self::PACKET));

        self::assertStringContainsString('HTTP 302', $e->getMessage());
        self::assertCount(1, $server->requests());
    }

    public function testAStalledAnswerTimesOut(): void
    {
        $server = $this->serve(['mode' => 'hang']);
        $started = microtime(true);

        self::failure(fn () => (new CurlTransport(totalTimeoutMs: 800, caFile: $server->certificateFile()))->post($this->credentials($server), self::PACKET));

        self::assertLessThan(5.0, microtime(true) - $started);
    }

    public function testAConnectionClosedWithoutAnAnswerIsATransportFailure(): void
    {
        $server = $this->serve(['mode' => 'close']);

        self::failure(fn () => (new CurlTransport(caFile: $server->certificateFile()))->post($this->credentials($server), self::PACKET));
    }

    public function testAClosedPortIsATransportFailure(): void
    {
        $socket = stream_socket_server('tcp://127.0.0.1:0');
        self::assertIsResource($socket);
        $name = (string) stream_socket_get_name($socket, false);
        $port = (int) substr($name, (int) strrpos($name, ':') + 1);
        fclose($socket);

        foreach ([null, str_repeat('ab', 32)] as $pin) {
            $e = self::failure(fn () => (new CurlTransport())->post(Credentials::create('localhost', self::KEY, $pin, $port), self::PACKET));
            self::assertStringContainsString('localhost:' . $port, $e->getMessage());
        }
    }
}
