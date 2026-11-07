<?php

declare(strict_types=1);

namespace Relical\Whmcs\Tests\Unit\Whmcs;

use PHPUnit\Framework\TestCase;
use Relical\Whmcs\Tests\Stubs\LocalApi;
use WHMCS\Module\Server\Relical\Whmcs\AddonApi;

final class AddonApiTest extends TestCase
{
    protected function setUp(): void
    {
        LocalApi::reset();
    }

    protected function tearDown(): void
    {
        LocalApi::reset();
    }

    public function testTheStatusIsSetWithUpdateClientAddon(): void
    {
        LocalApi::answer('UpdateClientAddon', ['result' => 'success', 'id' => 201]);

        (new AddonApi())->setStatus(201, 'Suspended');

        self::assertSame([['command' => 'UpdateClientAddon', 'values' => ['id' => 201, 'status' => 'Suspended'], 'admin' => '']], LocalApi::calls());
    }

    public function testAnErrorFromWhmcsIsThrownWithItsMessage(): void
    {
        LocalApi::answer('UpdateClientAddon', ['result' => 'error', 'message' => 'Addon ID Not Found']);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('WHMCS did not set add-on 201 Active: Addon ID Not Found');
        (new AddonApi())->setStatus(201, 'Active');
    }

    public function testAStatusTheModuleNeverSetsIsRefusedBeforeWhmcsIsCalled(): void
    {
        try {
            (new AddonApi())->setStatus(201, 'Fraud');
            self::fail('a status the module never sets was sent');
        } catch (\InvalidArgumentException) {
            self::assertSame([], LocalApi::calls());
        }
    }
}
