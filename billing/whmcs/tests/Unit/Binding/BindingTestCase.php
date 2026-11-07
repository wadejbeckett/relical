<?php

declare(strict_types=1);

namespace Relical\Whmcs\Tests\Unit\Binding;

use Illuminate\Database\Connection;
use PHPUnit\Framework\TestCase;
use Relical\Whmcs\Tests\Stubs\ActivityLog;
use Relical\Whmcs\Tests\Stubs\ModuleCallLog;
use Relical\Whmcs\Tests\Support\FakeRelicalPlesk;
use Relical\Whmcs\Tests\Support\RecordedDifferences;
use Relical\Whmcs\Tests\Support\SqliteCapsule;
use WHMCS\Module\Server\Relical\Api\ControlClient;
use WHMCS\Module\Server\Relical\Api\Credentials;
use WHMCS\Module\Server\Relical\Api\HttpTransportInterface;
use WHMCS\Module\Server\Relical\Binding\Binding;
use WHMCS\Module\Server\Relical\Whmcs\AddonRow;
use WHMCS\Module\Server\Relical\Whmcs\BindingRow;
use WHMCS\Module\Server\Relical\Whmcs\CapsuleRepository;
use WHMCS\Module\Server\Relical\Whmcs\Schema;
use WHMCS\Module\Server\Relical\Whmcs\ServiceRow;

/**
 * The scene the binding tests share: WHMCS's tables and the module's in
 * SQLite, and a fake Relical for Plesk with one account (5, cust1) holding
 * the subscription example.test (17) and its domain shop.example.test (23),
 * and another account (9, cust9) holding other.example.test (50). The
 * WHMCS service 101 of client 301 is example.test.
 */
abstract class BindingTestCase extends TestCase
{
    protected const MAIN = '6f1c2d3e-4b5a-4c6d-8e7f-9a0b1c2d3e4f';

    protected const SHOP = '0a1b2c3d-4e5f-4a6b-8c7d-9e0f1a2b3c4d';

    protected const SECOND_MAIN = '1e2f3a4b-5c6d-4e7f-8a9b-0c1d2e3f4a5b';

    protected const OTHER_MAIN = '2f3a4b5c-6d7e-4f8a-9b0c-1d2e3f4a5b6c';

    protected const NEW_GUID = '3a4b5c6d-7e8f-4a9b-8c0d-1e2f3a4b5c6d';

    protected const NOW = '2026-11-06 13:00:00';

    private static int $servers = 0;

    protected Connection $db;

    protected CapsuleRepository $repo;

    protected FakeRelicalPlesk $fake;

    protected RecordedDifferences $differences;

    protected string $now = self::NOW;

    protected function setUp(): void
    {
        ActivityLog::reset();
        ModuleCallLog::reset();
        $this->db = SqliteCapsule::connection();
        Schema::install($this->db);
        $this->repo = new CapsuleRepository($this->db, $this->clock());
        $this->differences = new RecordedDifferences();
        $this->fake = new FakeRelicalPlesk();
        $this->fake->addAccount('5', 'cust1');
        $this->fake->addSubscription('17', 'example.test', '5', self::MAIN);
        $this->fake->addDomain('17', '23', 'shop.example.test', self::SHOP);
        $this->fake->addAccount('9', 'cust9');
        $this->fake->addSubscription('50', 'other.example.test', '9', self::OTHER_MAIN);
    }

    /** @return \Closure(): \DateTimeImmutable */
    protected function clock(): \Closure
    {
        return fn (): \DateTimeImmutable => new \DateTimeImmutable($this->now);
    }

    /** A client of its own server: circuit breakers live for the whole PHP process. */
    protected function client(?HttpTransportInterface $fake = null): ControlClient
    {
        return new ControlClient(
            Credentials::create('b' . (++self::$servers) . '.binding.example.test', FakeRelicalPlesk::ADMIN_KEY),
            $fake ?? $this->fake,
            false,
            static function (int $seconds): void {
            },
            static fn (): \DateTimeImmutable => new \DateTimeImmutable('2026-11-06T13:00:00Z'),
        );
    }

    protected function binding(): Binding
    {
        return new Binding($this->repo, $this->differences);
    }

    protected function service(string $domain = 'example.test', int $id = 101, int $clientId = 301): ServiceRow
    {
        return new ServiceRow($id, $clientId, 3, 2, $domain, 'banktransfer', 'Monthly', '2026-12-01', 'Active');
    }

    protected function addon(int $id, int $serviceId = 101, int $clientId = 301, string $status = 'Pending'): AddonRow
    {
        return new AddonRow($id, $serviceId, 7, $clientId, 0, '', 1, 8500, 'Monthly', $status, '2026-11-06', '2026-11-06', '2026-11-06', null, null, 'banktransfer');
    }

    /** A live binding of the service's subscription 17, saved. */
    protected function saved(int $addonId, string $guid, int $domainId, string $name, string $state = BindingRow::BOUND, int $serverId = 1): BindingRow
    {
        $binding = new BindingRow(
            addonId: $addonId,
            serviceId: 101,
            clientId: 301,
            serverId: $serverId,
            subscriptionId: 17,
            subscriptionName: 'example.test',
            domainId: $domainId,
            domainName: $name,
            domainGuid: $guid,
            archiveId: null,
            state: $state,
            chosenBy: 'client',
            chosenAt: '2026-11-06 12:00:00',
            boundAt: $state === BindingRow::BOUND ? '2026-11-06 12:05:00' : null,
        );
        $this->repo->saveBinding($binding);

        return $this->repo->binding($addonId) ?? throw new \LogicException('not saved');
    }

    /** @return list<string> the operations that reached the fake, in order */
    protected function operations(): array
    {
        return array_column($this->fake->calls(), 'operation');
    }

    /** @return list<string> the kinds of the differences recorded, in order */
    protected function differenceKinds(): array
    {
        return array_column($this->differences->recorded, 'kind');
    }
}
