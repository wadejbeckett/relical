<?php

declare(strict_types=1);

namespace Relical\Whmcs\Tests\Unit\Client;

use Illuminate\Database\Connection;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Relical\Whmcs\Tests\Support\SqliteCapsule;
use WHMCS\Module\Server\Relical\Client\OrderReservations;
use WHMCS\Module\Server\Relical\Whmcs\BindingRow;
use WHMCS\Module\Server\Relical\Whmcs\CapsuleRepository;
use WHMCS\Module\Server\Relical\Whmcs\Schema;

/**
 * The hold the client page puts on a domain while it orders the addon for
 * it (plan D2.3): one order per GUID at a time, none while a live binding
 * holds the GUID, and a hold that lapses after OrderReservations::MINUTES.
 */
#[CoversClass(OrderReservations::class)]
final class OrderReservationsTest extends TestCase
{
    private const SHOP = '0a1b2c3d-4e5f-4a6b-8c7d-9e0f1a2b3c4d';

    private const BLOG = '2c3d4e5f-6a7b-4c8d-9e0f-1a2b3c4d5e6f';

    private Connection $db;

    private CapsuleRepository $repo;

    private \DateTimeImmutable $now;

    protected function setUp(): void
    {
        $this->db = SqliteCapsule::connection();
        Schema::install($this->db);
        $this->now = new \DateTimeImmutable('2026-11-06 13:00:00', new \DateTimeZone('Europe/Berlin'));
        $this->repo = new CapsuleRepository($this->db, fn (): \DateTimeImmutable => $this->now);
    }

    private function holds(): OrderReservations
    {
        return new OrderReservations($this->db, $this->repo, fn (): \DateTimeImmutable => $this->now);
    }

    public function testASecondTakeIsRefusedWhileTheHoldIsLive(): void
    {
        self::assertTrue($this->holds()->take(self::SHOP, 301, 101));
        self::assertTrue($this->holds()->held(self::SHOP));
        self::assertFalse($this->holds()->take(self::SHOP, 301, 101), 'a second click');
        self::assertFalse($this->holds()->take(self::SHOP, 302, 102), 'another client');
        self::assertTrue($this->holds()->take(self::BLOG, 301, 101), 'another domain is held on its own');
    }

    public function testATakeIsRefusedWhileALiveBindingHoldsTheGuid(): void
    {
        $this->repo->saveBinding(new BindingRow(
            201, 101, 301, 1, 17, 'example.test', 23, 'shop.example.test', self::SHOP, null, BindingRow::CHOSEN, 'client:301', '2026-11-06 12:00:00',
        ));
        self::assertFalse($this->holds()->take(self::SHOP, 301, 101));
        self::assertFalse($this->holds()->held(self::SHOP), 'nothing was held');
    }

    public function testALapsedHoldCanBeTakenAgain(): void
    {
        self::assertTrue($this->holds()->take(self::SHOP, 301, 101));
        $this->now = $this->now->modify('+' . OrderReservations::MINUTES . ' minutes -1 second');
        self::assertFalse($this->holds()->take(self::SHOP, 301, 101));
        $this->now = $this->now->modify('+1 second');
        self::assertFalse($this->holds()->held(self::SHOP));
        self::assertTrue($this->holds()->take(self::SHOP, 301, 101));
        self::assertTrue($this->holds()->held(self::SHOP));
    }

    public function testAReleasedHoldCanBeTakenAgain(): void
    {
        self::assertTrue($this->holds()->take(self::SHOP, 301, 101));
        $this->holds()->release(self::SHOP);
        self::assertFalse($this->holds()->held(self::SHOP));
        self::assertTrue($this->holds()->take(self::SHOP, 301, 101));
    }

    public function testAHoldIsAnOrderUnderWayOnItsServiceOnly(): void
    {
        self::assertFalse($this->repo->orderUnderWay(101));
        self::assertTrue($this->holds()->take(self::SHOP, 301, 101));
        self::assertTrue($this->repo->orderUnderWay(101));
        self::assertFalse($this->repo->orderUnderWay(102));

        $this->now = $this->now->modify('+' . OrderReservations::MINUTES . ' minutes');
        self::assertFalse($this->repo->orderUnderWay(101), 'a lapsed hold');

        self::assertTrue($this->holds()->take(self::BLOG, 301, 101));
        $this->holds()->release(self::BLOG);
        self::assertFalse($this->repo->orderUnderWay(101), 'a released hold');
    }
}
