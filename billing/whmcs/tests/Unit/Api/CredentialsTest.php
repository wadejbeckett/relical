<?php

declare(strict_types=1);

namespace Relical\Whmcs\Tests\Unit\Api;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use WHMCS\Module\Server\Relical\Api\Credentials;
use WHMCS\Module\Server\Relical\Api\Exception\InvalidRequestException;

final class CredentialsTest extends TestCase
{
    private const KEY = 'a1b2c3d4-0000-4000-8000-5ecre7k3y000';

    public function testTheControlUrlIsHttpsOnPort8443ByDefault(): void
    {
        $credentials = Credentials::create('panel.example.test', self::KEY);

        self::assertSame('panel.example.test', $credentials->host());
        self::assertSame(8443, $credentials->port());
        self::assertSame(8443, Credentials::DEFAULT_PORT);
        self::assertSame('https://panel.example.test:8443/enterprise/control/agent.php', $credentials->url());
        self::assertSame('panel.example.test:8443', $credentials->serverKey());
        self::assertNull($credentials->pin());
    }

    public function testTheHostIsLowerCasedAndAnIpv6HostIsBracketed(): void
    {
        self::assertSame('panel.example.test', Credentials::create('Panel.Example.TEST', self::KEY)->host());
        self::assertSame('https://192.0.2.10:8443/enterprise/control/agent.php', Credentials::create('192.0.2.10', self::KEY)->url());
        self::assertSame('https://[2001:db8::10]:8443/enterprise/control/agent.php', Credentials::create('2001:db8::10', self::KEY)->url());
    }

    public function testTheOnlyHeaderIsKey(): void
    {
        $credentials = Credentials::create('panel.example.test', self::KEY);

        self::assertSame('KEY: ' . self::KEY, $credentials->keyHeader());
        self::assertSame([self::KEY], $credentials->replaceVars());
        self::assertSame('<KEY: ***>', $credentials->mask('<' . $credentials->keyHeader() . '>'));
    }

    public function testAPinIsNormalisedToLowerCaseHexWithoutColons(): void
    {
        $hex = str_repeat('AB', 32);
        $colons = implode(':', str_split($hex, 2));

        self::assertSame(strtolower($hex), Credentials::create('panel.example.test', self::KEY, $hex)->pin());
        self::assertSame(strtolower($hex), Credentials::create('panel.example.test', self::KEY, $colons)->pin());
        self::assertNull(Credentials::create('panel.example.test', self::KEY, '')->pin());
    }

    /** @return iterable<string, array{string}> */
    public static function badHosts(): iterable
    {
        yield 'empty' => [''];
        yield 'scheme' => ['https://panel.example.test'];
        yield 'path' => ['panel.example.test/enterprise'];
        yield 'port' => ['panel.example.test:8443'];
        yield 'user' => ['admin@panel.example.test'];
        yield 'space' => ['panel example.test'];
        yield 'new line' => ["panel.example.test\r\nKEY: x"];
        yield 'underscore' => ['panel_1.example.test'];
        yield 'trailing new line' => ["panel.example.test\n"];
    }

    #[DataProvider('badHosts')]
    public function testABadHostIsRefused(string $host): void
    {
        $this->expectException(InvalidRequestException::class);
        Credentials::create($host, self::KEY);
    }

    /** @return iterable<string, array{string}> */
    public static function badKeys(): iterable
    {
        yield 'empty' => [''];
        yield 'header injection' => ["abc\r\nX-Other: 1"];
        yield 'space' => ['abc def'];
        yield 'tab' => ["abc\tdef"];
        yield 'non-ascii' => ["abc\xc3\xa9"];
        yield 'nul' => ["abc\x00"];
        yield 'trailing new line' => ["abc\n"];
    }

    #[DataProvider('badKeys')]
    public function testABadKeyIsRefusedWithoutQuotingIt(string $key): void
    {
        try {
            Credentials::create('panel.example.test', $key);
            self::fail('a bad key was accepted');
        } catch (InvalidRequestException $e) {
            self::assertStringContainsString('secret key', $e->getMessage());
            if ($key !== '') {
                self::assertStringNotContainsString($key, $e->getMessage());
                self::assertStringNotContainsString('abc', $e->getMessage());
            }
        }
    }

    /** @return iterable<string, array{string}> */
    public static function badPins(): iterable
    {
        yield 'short' => [str_repeat('a', 63)];
        yield 'long' => [str_repeat('a', 66)];
        yield 'not hex' => [str_repeat('g', 64)];
        yield 'sha1' => [str_repeat('a', 40)];
        yield 'trailing new line' => [str_repeat('a', 64) . "\n"];
        yield 'base64 key pin' => ['sha256//AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA='];
    }

    #[DataProvider('badPins')]
    public function testABadPinIsRefused(string $pin): void
    {
        $this->expectException(InvalidRequestException::class);
        Credentials::create('panel.example.test', self::KEY, $pin);
    }

    public function testABadPortIsRefused(): void
    {
        foreach ([0, -1, 65536] as $port) {
            try {
                Credentials::create('panel.example.test', self::KEY, null, $port);
                self::fail('port ' . $port . ' was accepted');
            } catch (InvalidRequestException) {
                self::addToAssertionCount(1);
            }
        }
    }

    public function testTheKeyNeverShowsInDumpsExportsOrJson(): void
    {
        $credentials = Credentials::create('panel.example.test', self::KEY, str_repeat('ab', 32));

        self::assertStringNotContainsString(self::KEY, print_r($credentials, true));
        self::assertStringNotContainsString(self::KEY, (string) json_encode($credentials));
        self::assertStringNotContainsString(self::KEY, var_export($credentials, true));
        ob_start();
        var_dump($credentials);
        self::assertStringNotContainsString(self::KEY, (string) ob_get_clean());
        self::assertStringContainsString('panel.example.test', print_r($credentials, true));
    }

    public function testCredentialsCannotBeSerialised(): void
    {
        $credentials = Credentials::create('panel.example.test', self::KEY);

        try {
            serialize($credentials);
            self::fail('credentials were serialised');
        } catch (\LogicException $e) {
            self::assertStringNotContainsString(self::KEY, $e->getMessage());
        }
    }

    public function testTheKeyIsNotInTheTraceOfAFailedCreate(): void
    {
        try {
            Credentials::create('bad host', self::KEY);
            self::fail('a bad host was accepted');
        } catch (InvalidRequestException $e) {
            self::assertStringNotContainsString(self::KEY, $e->getMessage());
            self::assertStringNotContainsString(self::KEY, $e->getTraceAsString());
        }
    }
}
