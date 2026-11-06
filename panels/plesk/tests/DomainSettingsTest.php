<?php

declare(strict_types=1);

namespace Noiz\Relical\Tests;

use InvalidArgumentException;
use Noiz\Relical\DomainSettings;
use Noiz\Relical\SubscriptionSettings;
use PHPUnit\Framework\TestCase;

/**
 * The per-domain record (design 4.6): keyed by the domain's GUID, written
 * only as root for a live domain the caller may manage, with `account_id`
 * set to the domain's current owner on every write.
 */
final class DomainSettingsTest extends TestCase
{
    private const FIXTURE = __DIR__ . '/fixtures/contract/domain-settings.json';

    private SettingsFakes $fakes;

    protected function setUp(): void
    {
        $this->fakes = new SettingsFakes();
    }

    protected function tearDown(): void
    {
        $this->fakes->cleanUp();
    }

    public function testTheContractFixtureRoundTrips(): void
    {
        $json = (string) file_get_contents(self::FIXTURE);
        $record = DomainSettings::decode($json, SettingsFakes::SHOP_GUID);

        self::assertSame('5', $record['account_id']);
        self::assertSame(['archive' => 'on', 'frozen' => true, 'since' => '2026-11-05T08:00:00Z', 'last_request' => 'billing-55-freeze-20261105'], $record['api']);
        $encoded = DomainSettings::encode($record);
        self::assertSame(json_decode($json, true), json_decode($encoded, true));
        self::assertSame($record, DomainSettings::decode($encoded, SettingsFakes::SHOP_GUID));
        self::assertMatchesRegularExpression('/^[\x20-\x7e]*\n$/D', $encoded);
    }

    /** @return iterable<string, array{callable(array<string, mixed>): array<string, mixed>}> */
    public static function brokenRecords(): iterable
    {
        yield 'another GUID' => [static fn (array $r): array => ['guid' => SettingsFakes::OTHER_GUID] + $r];
        yield 'an upper-case GUID' => [static fn (array $r): array => ['guid' => strtoupper(SettingsFakes::SHOP_GUID)] + $r];
        yield 'an unknown key' => [static fn (array $r): array => $r + ['subscription_id' => '17']];
        yield 'no account' => [static function (array $r): array {
            unset($r['account_id']);
            return $r;
        }];
        yield 'an account that is not an id' => [static fn (array $r): array => ['account_id' => 'cust1'] + $r];
        yield 'an unknown switch' => [static function (array $r): array {
            $r['admin']['archive'] = 'yes';
            return $r;
        }];
        yield 'an administrator key beside the switch' => [static function (array $r): array {
            $r['admin']['frozen'] = true;
            return $r;
        }];
        yield 'off as a string' => [static function (array $r): array {
            $r['client']['off'] = 'false';
            return $r;
        }];
        yield 'an unknown control state' => [static function (array $r): array {
            $r['api']['archive'] = 'off';
            return $r;
        }];
        yield 'a request id starting with a dash' => [static function (array $r): array {
            $r['api']['last_request'] = '-x';
            return $r;
        }];
        yield 'another format' => [static fn (array $r): array => ['format' => 'relical-subscription-settings'] + $r];
    }

    /**
     * @dataProvider brokenRecords
     * @param callable(array<string, mixed>): array<string, mixed> $break
     */
    public function testARecordOutsideTheContractIsRefused(callable $break): void
    {
        $record = json_decode((string) file_get_contents(self::FIXTURE), true);
        $this->expectException(InvalidArgumentException::class);
        DomainSettings::decode(SettingsFakes::json($break($record)), SettingsFakes::SHOP_GUID);
    }

    public function testAMissingRecordReadsAsAutomatic(): void
    {
        $got = $this->fakes->store()->domain(SettingsFakes::SHOP_GUID);

        self::assertFalse($got['exists']);
        self::assertSame(0, $got['record']['rev']);
        self::assertSame(['archive' => 'auto'], $got['record']['admin']);
        self::assertSame(['off' => false], $got['record']['client']);
        self::assertSame(['archive' => 'none', 'frozen' => false, 'since' => null, 'last_request' => null], $got['record']['api']);
        self::assertTrue(DomainSettings::applies($got['record'], '6'), 'a missing record applies under any account');
    }

    public function testAnAdministratorSwitchIsStoredByGUIDWithTheCurrentOwner(): void
    {
        $store = $this->fakes->store();
        $record = $store->setAdminDomain(SettingsFakes::SHOP_GUID, 'admin', DomainSettings::adminPayload('{"rev": 0, "admin": {"archive": "on"}}'));

        self::assertSame(1, $record['rev']);
        self::assertSame(['archive' => 'on'], $record['admin']);
        self::assertSame(
            ['guid' => SettingsFakes::SHOP_GUID, 'domain_id' => '23', 'name_at_write' => 'shop.example.test', 'subscription_id_at_write' => '17', 'account_id' => '5'],
            array_intersect_key($record, array_flip(['guid', 'domain_id', 'name_at_write', 'subscription_id_at_write', 'account_id']))
        );
        self::assertSame($record, DomainSettings::decode((string) file_get_contents($this->fakes->domainFile(SettingsFakes::SHOP_GUID)), SettingsFakes::SHOP_GUID));
        self::assertSame(0600, fileperms($this->fakes->domainFile(SettingsFakes::SHOP_GUID)) & 0777);
        self::assertFileDoesNotExist($this->fakes->subscriptionFile('17'), 'a per-domain switch is never stored by subscription');
        self::assertSame(['domain:' . SettingsFakes::SHOP_GUID . '.json.lock'], $this->fakes->locks);

        $line = $this->fakes->auditLines()[0];
        self::assertSame('set-admin-domain', $line['kind']);
        self::assertSame(['id' => '17', 'name' => 'example.test'], $line['subscription']);
        self::assertSame(['guid' => SettingsFakes::SHOP_GUID, 'id' => '23', 'name' => 'shop.example.test'], $line['domain']);
        self::assertSame(['rev' => 0, 'account_id' => null, 'admin' => ['archive' => 'auto']], $line['before']);
        self::assertSame(['rev' => 1, 'account_id' => '5', 'admin' => ['archive' => 'on']], $line['after']);
    }

    public function testTheRecordFollowsTheDomainIntoAnotherSubscription(): void
    {
        $this->fakes->global = ['client_may' => 'interval,mode,copies,domain_off'];
        $store = $this->fakes->store();
        $store->setClientDomain(SettingsFakes::SHOP_GUID, 'cust1', DomainSettings::clientPayload('{"rev": 0, "client": {"off": true}}'));
        // Plesk moves the domain to another subscription of the same account.
        $this->fakes->subscriptions['19'] = ['id' => '19', 'name' => 'second.example.test', 'account_id' => '5'];
        $this->fakes->domains[SettingsFakes::SHOP_GUID]['subscription_id'] = '19';
        $this->fakes->standing['19'] = ['suspended' => false, 'domains' => [['guid' => SettingsFakes::SHOP_GUID, 'main' => false, 'suspended' => false]]];

        $got = $this->fakes->store()->domain(SettingsFakes::SHOP_GUID);
        self::assertTrue($got['record']['client']['off']);
        self::assertTrue(DomainSettings::applies($got['record'], '5'));
        $record = $this->fakes->store()->setClientDomain(SettingsFakes::SHOP_GUID, 'cust1', DomainSettings::clientPayload('{"rev": 1, "client": {"off": false}}'));
        self::assertSame('19', $record['subscription_id_at_write']);
        self::assertSame(['subscription:19.json.lock', 'domain:' . SettingsFakes::SHOP_GUID . '.json.lock'], array_slice($this->fakes->locks, 2));
    }

    public function testOnlyAnAdministratorSetsTheAdministratorSwitch(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('only an administrator');
        $this->fakes->store()->setAdminDomain(SettingsFakes::SHOP_GUID, 'cust1', DomainSettings::adminPayload('{"rev": 0, "admin": {"archive": "on"}}'));
    }

    public function testAnAdministratorWriteTakesARecordOverForTheCurrentOwner(): void
    {
        $store = $this->fakes->store();
        $store->setAdminDomain(SettingsFakes::SHOP_GUID, 'admin', DomainSettings::adminPayload('{"rev": 0, "admin": {"archive": "on"}}'));
        // The subscription changes hands to account 6.
        $this->fakes->subscriptions['17']['account_id'] = '6';
        $this->fakes->domains[SettingsFakes::SHOP_GUID]['account_id'] = '6';
        $got = $store->domain(SettingsFakes::SHOP_GUID);
        self::assertFalse(DomainSettings::applies($got['record'], '6'), 'ignored under another account');

        $record = $store->setAdminDomain(SettingsFakes::SHOP_GUID, 'admin', DomainSettings::adminPayload('{"rev": 1, "admin": {"archive": "off"}}'));
        self::assertSame('6', $record['account_id']);
        self::assertTrue(DomainSettings::applies($record, '6'));
    }

    public function testAClientSwitchesItsOwnDomainOffWhereAllowed(): void
    {
        $this->fakes->global = ['client_may' => 'interval,mode,copies,domain_off'];
        $store = $this->fakes->store();
        $record = $store->setClientDomain(SettingsFakes::SHOP_GUID, 'cust1', DomainSettings::clientPayload('{"rev": 0, "client": {"off": true}}'));

        self::assertTrue($record['client']['off']);
        self::assertSame(['archive' => 'auto'], $record['admin']);
        self::assertSame('5', $record['account_id']);
        self::assertSame('cust1', $record['updated_by']);
        self::assertSame(['subscription:17.json.lock', 'domain:' . SettingsFakes::SHOP_GUID . '.json.lock'], $this->fakes->locks, 'the subscription lock first, then the domain lock');
        self::assertFileDoesNotExist($this->fakes->subscriptionFile('17'), 'the subscription file is read, not written');
        $line = $this->fakes->auditLines()[0];
        self::assertSame(['rev' => 0, 'account_id' => null, 'client' => ['off' => false]], $line['before']);
        self::assertSame(['rev' => 1, 'account_id' => '5', 'client' => ['off' => true]], $line['after']);
    }

    public function testAClientCannotSwitchADomainOffWhereNotAllowed(): void
    {
        $this->fakes->global = ['client_may' => 'interval,mode,copies'];
        try {
            $this->fakes->store()->setClientDomain(SettingsFakes::SHOP_GUID, 'cust1', DomainSettings::clientPayload('{"rev": 0, "client": {"off": true}}'));
            self::fail('switched off without domain_off in client_may');
        } catch (InvalidArgumentException $e) {
            self::assertStringContainsString('set by your provider', $e->getMessage());
        }

        $this->fakes->global = ['client_may' => 'interval,mode,copies,domain_off'];
        $store = $this->fakes->store();
        $store->setAdmin('17', 'admin', SubscriptionSettings::adminPayload(SettingsFakes::json(['rev' => 0, 'admin' => SettingsFakes::admin(['locks' => ['domain_off']])])));
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('set by your provider');
        try {
            $store->setClientDomain(SettingsFakes::SHOP_GUID, 'cust1', DomainSettings::clientPayload('{"rev": 0, "client": {"off": true}}'));
        } finally {
            self::assertFileDoesNotExist($this->fakes->domainFile(SettingsFakes::SHOP_GUID));
        }
    }

    public function testADomainOfAnotherCustomersSubscriptionIsRefused(): void
    {
        $this->fakes->global = ['client_may' => 'interval,mode,copies,domain_off'];
        try {
            $this->fakes->store()->setClientDomain(SettingsFakes::OTHER_GUID, 'cust1', DomainSettings::clientPayload('{"rev": 0, "client": {"off": true}}'));
            self::fail('a customer switched off another customer\'s domain');
        } catch (InvalidArgumentException $e) {
            self::assertSame('you may not change the settings of subscription 18', $e->getMessage());
        }
        self::assertFileDoesNotExist($this->fakes->domainFile(SettingsFakes::OTHER_GUID));
        $line = $this->fakes->auditLines()[0];
        self::assertSame('cust1', $line['actor']);
        self::assertSame(['guid' => SettingsFakes::OTHER_GUID, 'id' => '18', 'name' => 'other.example.test'], $line['domain']);
        self::assertSame('refused: you may not change the settings of subscription 18', $line['result']);
        self::assertSame([], $this->fakes->locks, 'refused before any lock');
    }

    public function testAGUIDThatIsNotALiveDomainIsRefused(): void
    {
        foreach (['admin' => 'setAdminDomain', 'cust1' => 'setClientDomain'] as $actor => $method) {
            $payload = $method === 'setAdminDomain'
                ? DomainSettings::adminPayload('{"rev": 0, "admin": {"archive": "on"}}')
                : DomainSettings::clientPayload('{"rev": 0, "client": {"off": true}}');
            try {
                $this->fakes->store()->$method('1a2b3c4d-0000-4000-8000-000000000000', $actor, $payload);
                self::fail($method . ' wrote a record for a GUID that is no live domain');
            } catch (InvalidArgumentException $e) {
                self::assertStringContainsString('no live domain', $e->getMessage());
            }
        }
        self::assertDirectoryDoesNotExist(dirname($this->fakes->domainFile(SettingsFakes::SHOP_GUID)));
    }

    public function testAClientCannotWriteARecordSetUnderAnotherAccount(): void
    {
        $this->fakes->global = ['client_may' => 'interval,mode,copies,domain_off'];
        $this->fakes->store()->setAdminDomain(SettingsFakes::SHOP_GUID, 'admin', DomainSettings::adminPayload('{"rev": 0, "admin": {"archive": "on"}}'));
        $this->fakes->subscriptions['17']['account_id'] = '6';
        $this->fakes->domains[SettingsFakes::SHOP_GUID]['account_id'] = '6';
        $before = (string) file_get_contents($this->fakes->domainFile(SettingsFakes::SHOP_GUID));

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('another account');
        try {
            $this->fakes->store()->setClientDomain(SettingsFakes::SHOP_GUID, 'cust2', DomainSettings::clientPayload('{"rev": 1, "client": {"off": true}}'));
        } finally {
            self::assertSame($before, (string) file_get_contents($this->fakes->domainFile(SettingsFakes::SHOP_GUID)), 'the old account\'s switches are neither adopted nor lost');
        }
    }

    public function testAStaleDomainWriteIsRefused(): void
    {
        $store = $this->fakes->store();
        $store->setAdminDomain(SettingsFakes::SHOP_GUID, 'admin', DomainSettings::adminPayload('{"rev": 0, "admin": {"archive": "on"}}'));
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('changed since');
        $store->setAdminDomain(SettingsFakes::SHOP_GUID, 'admin', DomainSettings::adminPayload('{"rev": 0, "admin": {"archive": "off"}}'));
    }

    public function testDomainPayloadsAreStrict(): void
    {
        foreach ([
            '{"rev": 0, "admin": {"archive": "on", "frozen": true}}',
            '{"rev": 0, "admin": {"archive": "On"}}',
            '{"rev": 0, "client": {"off": true}}',
            '{"rev": 0, "admin": {"archive": "on"}, "client": {"off": true}}',
            '{"rev": 0, "api": {"archive": "on", "frozen": false, "since": null, "last_request": null}}',
        ] as $payload) {
            try {
                DomainSettings::adminPayload($payload);
                self::fail('accepted as an administrator payload: ' . $payload);
            } catch (InvalidArgumentException $e) {
                self::assertDoesNotMatchRegularExpression('/[^\x20-\x7e]/', $e->getMessage());
            }
        }
        foreach (['{"rev": 0, "client": {"off": 1}}', '{"rev": 0, "client": {"off": true, "archive": "on"}}', '{"rev": 0, "admin": {"archive": "off"}}'] as $payload) {
            try {
                DomainSettings::clientPayload($payload);
                self::fail('accepted as a client payload: ' . $payload);
            } catch (InvalidArgumentException $e) {
                self::assertDoesNotMatchRegularExpression('/[^\x20-\x7e]/', $e->getMessage());
            }
        }
    }
}
