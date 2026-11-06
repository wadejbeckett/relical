<?php

declare(strict_types=1);

namespace Noiz\Relical\Tests;

use InvalidArgumentException;
use Noiz\Relical\DomainSettings;
use Noiz\Relical\SettingsStore;
use Noiz\Relical\SubscriptionSettings;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * Frozen means frozen (plan 5.9 item 8): while an archive of the
 * subscription is frozen, by the administrator, by the control interface
 * or by the panel's suspension, the client's settings and switches are
 * refused as root (subscription-settings.php set-client and
 * set-client-domain), whoever acts, and the refusal is audited.
 */
final class SettingsFreezeTest extends TestCase
{
    private SettingsFakes $fakes;

    protected function setUp(): void
    {
        $this->fakes = new SettingsFakes();
        $this->fakes->global = ['client_may' => 'interval,mode,copies,domain_off'];
    }

    protected function tearDown(): void
    {
        $this->fakes->cleanUp();
    }

    /** @return array{rev: int, client: array<string, mixed>} */
    private static function clientPayload(int $rev): array
    {
        return SubscriptionSettings::clientPayload(SettingsFakes::json(['rev' => $rev, 'client' => SettingsFakes::client(['interval_hours' => 12])]));
    }

    /**
     * Both client writes, as $login: each refused with the frozen sentence
     * (and audited as refused), or each accepted.
     */
    private function assertClientWrites(bool $refused, string $login = 'cust1', string $label = ''): void
    {
        $store = $this->fakes->store();
        $rev = $store->subscription('17')['settings']['rev'];
        $domainRev = $store->domain(SettingsFakes::SHOP_GUID)['record']['rev'];
        $writes = [
            'set-client' => fn () => $store->setClient('17', $login, self::clientPayload($rev)),
            'set-client-domain' => fn () => $store->setClientDomain(SettingsFakes::SHOP_GUID, $login, DomainSettings::clientPayload(SettingsFakes::json(['rev' => $domainRev, 'client' => ['off' => true]]))),
        ];
        foreach ($writes as $kind => $write) {
            $before = count($this->fakes->auditLines());
            try {
                $write();
                self::assertFalse($refused, $label . ': ' . $kind . ' was written while frozen');
            } catch (InvalidArgumentException $e) {
                self::assertTrue($refused, $label . ': ' . $kind . ' refused: ' . $e->getMessage());
                self::assertSame(SettingsStore::FROZEN, $e->getMessage(), $label . ': ' . $kind);
                $lines = $this->fakes->auditLines();
                self::assertCount($before + 1, $lines);
                self::assertSame('refused: ' . SettingsStore::FROZEN, $lines[$before]['result']);
                self::assertSame($kind, $lines[$before]['kind']);
            }
        }
    }

    public function testNothingFrozenLetsTheClientWrite(): void
    {
        $this->assertClientWrites(false, 'cust1', 'nothing frozen');
    }

    public function testTheAdministratorsFreezeRefusesTheClientsChanges(): void
    {
        $store = $this->fakes->store();
        $store->setAdmin('17', 'admin', SubscriptionSettings::adminPayload(SettingsFakes::json(['rev' => 0, 'admin' => SettingsFakes::admin(['frozen' => true])])));
        $before = (string) file_get_contents($this->fakes->subscriptionFile('17'));

        $this->assertClientWrites(true, 'cust1', 'administrator freeze');
        $this->assertClientWrites(true, 'admin', 'administrator freeze, administrator acting');
        self::assertSame($before, (string) file_get_contents($this->fakes->subscriptionFile('17')), 'nothing was written');
        self::assertFileDoesNotExist($this->fakes->domainFile(SettingsFakes::SHOP_GUID));

        $store->setAdmin('17', 'admin', SubscriptionSettings::adminPayload(SettingsFakes::json(['rev' => 1, 'admin' => SettingsFakes::admin(['frozen' => false])])));
        $this->assertClientWrites(false, 'cust1', 'after the freeze was lifted');
    }

    /** A record of shop.example.test that the control interface froze. */
    private function apiFreeze(string $guid, string $account = '5'): void
    {
        $this->fakes->store()->setAdminDomain($guid, 'admin', DomainSettings::adminPayload('{"rev": 0, "admin": {"archive": "auto"}}'));
        $record = json_decode((string) file_get_contents($this->fakes->domainFile($guid)), true);
        $record['api'] = ['archive' => 'on', 'frozen' => true, 'since' => SettingsFakes::NOW, 'last_request' => null];
        $record['account_id'] = $account;
        file_put_contents($this->fakes->domainFile($guid), DomainSettings::encode(DomainSettings::decode((string) json_encode($record), $guid)));
    }

    public function testAFreezeOfTheControlInterfaceRefusesTheClientsChanges(): void
    {
        $this->apiFreeze(SettingsFakes::SUB_GUID);

        $this->assertClientWrites(true, 'cust1', 'control interface freeze of the main domain');
        $this->assertClientWrites(true, 'admin', 'control interface freeze, administrator acting');
    }

    public function testAFreezeOfAnotherDomainOfTheSubscriptionCounts(): void
    {
        $this->apiFreeze(SettingsFakes::SUB_GUID);
        // shop.example.test is not frozen itself, but its subscription's archive is.
        $this->assertClientWrites(true, 'cust1', 'a frozen domain of the subscription');
    }

    public function testAFreezeWrittenUnderAnotherAccountDoesNotApply(): void
    {
        $this->apiFreeze(SettingsFakes::SUB_GUID, '6');
        $store = $this->fakes->store();
        $store->setClient('17', 'cust1', self::clientPayload(0));
        self::assertSame(12, $store->subscription('17')['settings']['client']['interval_hours']);
    }

    public function testThePanelsSuspensionRefusesTheClientsChanges(): void
    {
        $this->fakes->standing['17']['suspended'] = true;
        $this->assertClientWrites(true, 'cust1', 'webspace suspended');

        $this->fakes->standing['17']['suspended'] = false;
        $this->fakes->standing['17']['domains'][0]['suspended'] = true;
        $this->assertClientWrites(true, 'cust1', 'main domain suspended (amendment A3)');
    }

    public function testASuspendedDomainCountsOnlyWhenItIsArchived(): void
    {
        $this->fakes->standing['17']['domains'][1]['suspended'] = true;
        $store = $this->fakes->store();
        // shop.example.test has no record and no plan item: it is not archived.
        $store->setClient('17', 'cust1', self::clientPayload(0));

        $store->setAdminDomain(SettingsFakes::SHOP_GUID, 'admin', DomainSettings::adminPayload('{"rev": 0, "admin": {"archive": "on"}}'));
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage(SettingsStore::FROZEN);
        $store->setClient('17', 'cust1', self::clientPayload(1));
    }

    public function testAPanelThatCannotSayRefusesAsAFailure(): void
    {
        unset($this->fakes->standing['17']);
        try {
            $this->fakes->store()->setClient('17', 'cust1', self::clientPayload(0));
            self::fail('written without knowing whether the subscription is suspended');
        } catch (RuntimeException $e) {
            self::assertStringContainsString('whether subscription 17 is suspended', $e->getMessage());
        }
        self::assertFileDoesNotExist($this->fakes->subscriptionFile('17'));
        self::assertStringStartsWith('failed: ', $this->fakes->auditLines()[0]['result']);
    }

    /**
     * What restore-run.php asks as root before an archive restore
     * (ArchiveRequest::frozenCheck()): the same freeze the client's writes
     * are refused on, read now, without a write.
     */
    public function testFrozenAnswersEveryFreezeTheClientsWritesAreRefusedOn(): void
    {
        $store = $this->fakes->store();
        self::assertFalse($store->frozen('17'), 'nothing frozen');

        $store->setAdmin('17', 'admin', SubscriptionSettings::adminPayload(SettingsFakes::json(['rev' => 0, 'admin' => SettingsFakes::admin(['frozen' => true])])));
        self::assertTrue($store->frozen('17'), 'the administrator\'s freeze');
        self::assertFalse($store->frozen('18'), 'another subscription');
        $store->setAdmin('17', 'admin', SubscriptionSettings::adminPayload(SettingsFakes::json(['rev' => 1, 'admin' => SettingsFakes::admin(['frozen' => false])])));
        self::assertFalse($store->frozen('17'), 'after the freeze was lifted');

        $this->fakes->standing['17']['suspended'] = true;
        self::assertTrue($store->frozen('17'), 'webspace suspended');
        $this->fakes->standing['17']['suspended'] = false;
        $this->fakes->standing['17']['domains'][0]['suspended'] = true;
        self::assertTrue($store->frozen('17'), 'main domain suspended');
        $this->fakes->standing['17']['domains'][0]['suspended'] = false;
        $this->fakes->standing['17']['domains'][1]['suspended'] = true;
        self::assertFalse($store->frozen('17'), 'a suspended domain that is not archived');
        $this->fakes->standing['17']['domains'][1]['suspended'] = false;

        $this->apiFreeze(SettingsFakes::SUB_GUID, '6');
        self::assertFalse($store->frozen('17'), 'a control interface freeze under another account');
        $this->apiFreeze(SettingsFakes::SHOP_GUID);
        $lines = count($this->fakes->auditLines());
        self::assertTrue($store->frozen('17'), 'the control interface\'s freeze of another domain of the subscription');
        self::assertCount($lines, $this->fakes->auditLines(), 'a read writes no audit line');
    }

    public function testFrozenFailsWhenItCannotTell(): void
    {
        $store = $this->fakes->store();
        unset($this->fakes->standing['17']);
        try {
            $store->frozen('17');
            self::fail('answered without knowing whether the subscription is suspended');
        } catch (RuntimeException $e) {
            self::assertStringContainsString('whether subscription 17 is suspended', $e->getMessage());
        }
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('there is no subscription with id 99');
        $store->frozen('99');
    }

    public function testTheAdministratorsOwnWritesStayOpenWhileFrozen(): void
    {
        $store = $this->fakes->store();
        $store->setAdmin('17', 'admin', SubscriptionSettings::adminPayload(SettingsFakes::json(['rev' => 0, 'admin' => SettingsFakes::admin(['frozen' => true])])));
        $this->fakes->standing['17']['suspended'] = true;

        // The administrator lifts the freeze and sets the switches on the administrator's own page.
        $store->setAdminDomain(SettingsFakes::SHOP_GUID, 'admin', DomainSettings::adminPayload('{"rev": 0, "admin": {"archive": "off"}}'));
        $doc = $store->setAdmin('17', 'admin', SubscriptionSettings::adminPayload(SettingsFakes::json(['rev' => 1, 'admin' => SettingsFakes::admin(['frozen' => false])])));
        self::assertFalse($doc['admin']['frozen']);
    }
}
