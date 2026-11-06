<?php

declare(strict_types=1);

namespace Relical\Whmcs\Tests\Unit\Support;

use PHPUnit\Framework\TestCase;
use WHMCS\Module\Server\Relical\Api\Credentials;
use WHMCS\Module\Server\Relical\Api\CurlTransport;
use WHMCS\Module\Server\Relical\Api\HttpTransportInterface;
use WHMCS\Module\Server\Relical\Support\Factory;

final class FactoryTest extends TestCase
{
    protected function tearDown(): void
    {
        Factory::$transportFactory = null;
    }

    public function testTheRealTransportIsCurlWhenTheSeamIsUnset(): void
    {
        self::assertNull(Factory::$transportFactory);
        self::assertInstanceOf(CurlTransport::class, Factory::transport());
    }

    public function testTheSeamReplacesTheTransport(): void
    {
        $fake = new class () implements HttpTransportInterface {
            public function post(Credentials $credentials, string $packet): string
            {
                return '<packet/>';
            }
        };
        Factory::$transportFactory = static fn (): HttpTransportInterface => $fake;

        self::assertSame($fake, Factory::transport());
    }
}
