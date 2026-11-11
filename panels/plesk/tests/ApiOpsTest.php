<?php

declare(strict_types=1);

namespace Noiz\Relical\Tests;

use Noiz\Relical\ApiOps;
use PHPUnit\Framework\TestCase;

/**
 * The control interface answers every call of the contract's api/
 * fixtures exactly (docs/contract/0.3.0.md 7b.2), from the state the
 * contract's sample server is in at that point of its timeline, and the
 * rules behind them: idempotency by state, a freeze never switches
 * archiving on, an unfreeze leaves the panel's and the administrator's
 * freezes, the administrator's switch overrides, a domain moved within an
 * account answers with `moved_from` and to another account `moved`.
 */
final class ApiOpsTest extends TestCase
{
    private ApiWorld $world;

    protected function setUp(): void
    {
        $this->world = new ApiWorld();
    }

    protected function tearDown(): void
    {
        if ($this->holdLock !== null) {
            fclose($this->holdLock);
        }
        $this->world->cleanUp();
    }

    /** @return iterable<string, array{string}> */
    public static function fixtures(): iterable
    {
        foreach (glob(__DIR__ . '/fixtures/contract/api/*.json') ?: [] as $path) {
            yield basename($path, '.json') => [basename($path)];
        }
    }

    /** @dataProvider fixtures */
    public function testEachFixtureIsAnsweredExactly(string $file): void
    {
        $f = ApiWorld::load('api/' . $file);
        $this->arrange(basename($file, '.json'));

        $out = $this->world->call($f['operation'], $f['request']);

        self::assertSame(0, $out['code']);
        $want = $f['response'];
        if ($file === 'info.json') {
            // The fixture is the 0.3.0 sample server's answer, which the
            // billing module's tests replay as well; info reports this
            // package's own version (testTheVersionInInfoIsThePackages).
            self::assertSame('0.3.0-1', $want['extension_version']);
            $want['extension_version'] = ApiOps::EXTENSION_VERSION;
        }
        self::assertSame(self::json($want), self::json($out['answer']), $file);
    }

    public function testEveryFixtureIsArranged(): void
    {
        $names = array_map(static fn (array $a): string => basename($a[0], '.json'), iterator_to_array(self::fixtures()));
        sort($names);
        $arranged = array_merge(self::ARRANGED, ['archive-get', 'archive-unfreeze', 'error-bad-request', 'error-name-mismatch', 'error-not-found', 'info', 'subscription-get', 'usage', 'usage-domain', 'usage-subscription']);
        sort($arranged);
        self::assertSame($arranged, $names, 'every api fixture has its state in arrange()');
    }

    private const ARRANGED = [
        'archive-enable', 'archive-enable-repeated', 'archive-freeze', 'archive-end', 'archive-end-overridden',
        'archive-get-held', 'archive-enable-resumed', 'archive-get-moved-from', 'archive-get-moved', 'error-busy', 'error-internal',
    ];

    /** The state of the sample server before each fixture's call (the contract's timeline). */
    private function arrange(string $fixture): void
    {
        $w = $this->world;
        switch ($fixture) {
            case 'archive-enable-repeated':
                $w->call('archive-enable', ['subscription_id' => '17', 'domain_id' => '17', 'request_id' => 'billing-54-enable-20261106']);
                break;
            case 'archive-freeze':
            case 'archive-end':
                $w->writeRecord(ApiWorld::SUB_GUID, ['domain_id' => '17', 'name_at_write' => 'example.test', 'subscription_id_at_write' => '17', 'account_id' => '5',
                    'api' => ['archive' => 'on', 'frozen' => false, 'since' => ApiWorld::NOW, 'last_request' => 'billing-54-enable-20261106']]);
                break;
            case 'archive-get-held':
            case 'archive-enable-resumed':
                $w->writeRecord(ApiWorld::SUB_GUID, ['domain_id' => '17', 'name_at_write' => 'example.test', 'subscription_id_at_write' => '17', 'account_id' => '5', 'rev' => 3,
                    'api' => ['archive' => 'ended', 'frozen' => false, 'since' => '2026-11-06T13:30:00Z', 'last_request' => 'billing-54-end-20261106']]);
                $w->writeUsage(ApiWorld::usageAfterTheHold());
                break;
            case 'archive-get-moved-from':
                $w->subscriptions['17']['domains'] = [$w->subscriptions['17']['domains'][0]];
                $w->subscriptions['40'] = ApiWorld::subscription('40', 'second.example.test', ['id' => '5', 'login' => 'cust1', 'type' => 'customer'], false, [
                    ApiWorld::domain('40', ApiWorld::SECOND_GUID, 'second.example.test', true),
                    ApiWorld::domain('23', ApiWorld::SHOP_GUID, 'shop.example.test', false),
                ]);
                break;
            case 'archive-get-moved':
                $w->subscriptions['17']['domains'] = [$w->subscriptions['17']['domains'][0]];
                $w->subscriptions['50'] = ApiWorld::subscription('50', 'third.example.test', ['id' => '9', 'login' => 'cust9', 'type' => 'customer'], false, [
                    ApiWorld::domain('50', ApiWorld::SECOND_GUID, 'third.example.test', true),
                    ApiWorld::domain('23', ApiWorld::SHOP_GUID, 'shop.example.test', false),
                ]);
                break;
            case 'error-busy':
                $this->holdLock = fopen($w->recordPath(ApiWorld::SUB_GUID) . '.lock', 'c');
                self::assertTrue(flock($this->holdLock, LOCK_EX | LOCK_NB));
                $w->lockWait = 0.1;
                break;
            case 'error-internal':
                file_put_contents($w->usagePath(), '{"format": "relical-usage", "version": 1, "domains": [');
                break;
        }
    }

    /** @var resource|null */
    private $holdLock = null;

    // ----- the rules behind the fixtures -----

    public function testEachControlCallIsIdempotentByState(): void
    {
        $w = $this->world;
        $ids = ['subscription_id' => '17', 'domain_id' => '17'];
        foreach (['archive-enable', 'archive-freeze', 'archive-unfreeze', 'archive-end'] as $i => $op) {
            $first = $w->call($op, $ids + ['request_id' => 'r-' . $i])['answer'];
            $rev = $w->record(ApiWorld::SUB_GUID)['rev'];
            $again = $w->call($op, $ids + ['request_id' => 'r-' . $i . '-again'])['answer'];
            self::assertTrue($first['request']['changed'], $op);
            self::assertFalse($again['request']['changed'], $op . ' repeated');
            self::assertSame($rev, $w->record(ApiWorld::SUB_GUID)['rev'], $op . ' repeated writes nothing');
            self::assertSame('r-' . $i, $w->record(ApiWorld::SUB_GUID)['api']['last_request'], $op . ' repeated keeps the first request');
            $copy = $again;
            $copy['request'] = $first['request'];
            self::assertSame(self::json($first), self::json($copy), $op . ' repeated answers the same state');
        }
    }

    public function testAFreezeNeverSwitchesArchivingOn(): void
    {
        // shop.example.test without a record: nothing switches it on.
        unlink($this->world->recordPath(ApiWorld::SHOP_GUID));
        $a = $this->world->call('archive-freeze', ['subscription_id' => '17', 'domain_id' => '23'])['answer'];
        self::assertTrue($a['request']['changed']);
        self::assertTrue($a['archive']['sources']['api_frozen']);
        self::assertFalse($a['archive']['on']);
        self::assertSame('off', $a['archive']['state']);
        self::assertSame([], $a['archive']['enabled_by']);
        self::assertSame([], $a['archive']['frozen_by']);
        self::assertSame('none', $this->world->record(ApiWorld::SHOP_GUID)['api']['archive']);

        // An ended archive stays ended when frozen and unfrozen.
        $this->world->call('archive-end', ['subscription_id' => '17', 'domain_id' => '17']);
        $this->world->call('archive-freeze', ['subscription_id' => '17', 'domain_id' => '17']);
        $a = $this->world->call('archive-unfreeze', ['subscription_id' => '17', 'domain_id' => '17'])['answer'];
        self::assertSame('off', $a['archive']['state']);
        self::assertSame('ended', $a['archive']['sources']['api']);
    }

    public function testAnUnfreezeLeavesThePanelsAndTheAdministratorsFreezes(): void
    {
        $w = $this->world;
        $settings = json_decode((string) file_get_contents($w->dir . '/etc/subscriptions/17.json'), true);
        $settings['admin']['frozen'] = true;
        file_put_contents($w->dir . '/etc/subscriptions/17.json', json_encode($settings, JSON_UNESCAPED_SLASHES));
        $w->subscriptions['17']['webspace_suspended'] = true;

        $a = $w->call('archive-unfreeze', ['subscription_id' => '17', 'domain_id' => '23'])['answer'];
        self::assertTrue($a['request']['changed']);
        self::assertFalse($a['archive']['sources']['api_frozen']);
        self::assertSame('frozen', $a['archive']['state']);
        self::assertSame(['panel', 'admin'], $a['archive']['frozen_by']);
        self::assertSame('suspended', $a['subscription']['panel_status']);
        self::assertTrue($settings['admin']['frozen'], 'the administrator\'s freeze is untouched');
        self::assertTrue(json_decode((string) file_get_contents($w->dir . '/etc/subscriptions/17.json'), true)['admin']['frozen']);
    }

    /** @return iterable<string, array{string, bool, bool, string}> */
    public static function suspensions(): iterable
    {
        // Amendment A3: Plesk can suspend the main domain alone; an archived
        // subdomain's own suspension counts too, a domain that does not archive does not.
        yield 'the webspace' => ['webspace', false, true, 'suspended'];
        yield 'the main domain alone' => ['main', false, true, 'suspended'];
        yield 'an archiving domain' => ['shop', false, true, 'suspended'];
        yield 'a domain that does not archive' => ['shop', true, false, 'active'];
    }

    /** @dataProvider suspensions */
    public function testPanelStatusReadsTheMainAndTheArchivedDomains(string $what, bool $shopOff, bool $frozen, string $status): void
    {
        $w = $this->world;
        if ($shopOff) {
            unlink($w->recordPath(ApiWorld::SHOP_GUID));
        }
        match ($what) {
            'webspace' => $w->subscriptions['17']['webspace_suspended'] = true,
            'main' => $w->subscriptions['17']['domains'][0]['suspended'] = true,
            default => $w->subscriptions['17']['domains'][1]['suspended'] = true,
        };
        $a = $w->call('archive-get', ['subscription_id' => '17', 'domain_id' => '17'])['answer'];
        self::assertSame($status, $a['subscription']['panel_status']);
        self::assertSame($frozen ? ['panel'] : [], $a['archive']['frozen_by']);
        self::assertSame($frozen ? 'frozen' : 'active', $a['archive']['state']);
        $s = $w->call('subscription-get', ['subscription_id' => '17'])['answer'];
        self::assertSame($status, $s['subscription']['panel_status']);
    }

    public function testASuspendedMainDomainSuspendsTheSubscriptionEvenWhenItDoesNotArchive(): void
    {
        // Amendment A3: the main domain's own status counts whether or not it archives.
        $w = $this->world;
        $w->subscriptions['17']['plan_item'] = false;
        $w->subscriptions['17']['domains'][0]['suspended'] = true;
        $a = $w->call('archive-get', ['subscription_id' => '17', 'domain_id' => '23'])['answer'];
        self::assertSame('suspended', $a['subscription']['panel_status']);
        self::assertSame(['panel', 'api'], $a['archive']['frozen_by']);
        self::assertSame('off', $w->call('archive-get', ['subscription_id' => '17', 'domain_id' => '17'])['answer']['archive']['state']);
    }

    public function testTheAdministratorsSwitchOverridesAndTheCallIsStillRecorded(): void
    {
        $w = $this->world;
        $w->writeRecord(ApiWorld::SUB_GUID, ['domain_id' => '17', 'name_at_write' => 'example.test', 'subscription_id_at_write' => '17', 'account_id' => '5', 'admin' => ['archive' => 'on']]);
        $a = $w->call('archive-end', ['subscription_id' => '17', 'domain_id' => '17', 'request_id' => 'billing-58-end'])['answer'];
        self::assertTrue($a['overridden']);
        self::assertTrue($a['archive']['on']);
        self::assertSame(['admin'], $a['archive']['enabled_by'], 'the plan item would not switch it on after an end (row 4 before row 6)');
        self::assertSame('ended', $w->record(ApiWorld::SUB_GUID)['api']['archive'], 'the call is recorded');
        self::assertSame('billing-58-end', $w->record(ApiWorld::SUB_GUID)['api']['last_request']);
        self::assertSame('on', $w->record(ApiWorld::SUB_GUID)['admin']['archive'], 'the administrator\'s switch is untouched');
        self::assertFalse($w->call('archive-get', ['subscription_id' => '17', 'domain_id' => '17'])['answer']['overridden'], 'archive-get is never overridden');
    }

    public function testARecordSetUnderAnotherAccountNeverComesToApply(): void
    {
        // The record was written while the domain belonged to account 3.
        $w = $this->world;
        $w->writeRecord(ApiWorld::SUB_GUID, ['domain_id' => '17', 'name_at_write' => 'example.test', 'subscription_id_at_write' => '17', 'account_id' => '3', 'rev' => 4, 'admin' => ['archive' => 'off'], 'client' => ['off' => true],
            'api' => ['archive' => 'on', 'frozen' => true, 'since' => '2026-10-01T00:00:00Z', 'last_request' => 'old-1']]);
        $get = $w->call('archive-get', ['subscription_id' => '17', 'domain_id' => '17'])['answer'];
        self::assertSame('auto', $get['archive']['sources']['admin_switch']);
        self::assertSame('none', $get['archive']['sources']['api']);
        self::assertSame(['plan'], $get['archive']['enabled_by']);

        $a = $w->call('archive-freeze', ['subscription_id' => '17', 'domain_id' => '17', 'request_id' => 'new-1'])['answer'];
        self::assertTrue($a['request']['changed']);
        self::assertSame(['api'], $a['archive']['frozen_by']);
        $record = $w->record(ApiWorld::SUB_GUID);
        self::assertSame('5', $record['account_id']);
        self::assertSame(5, $record['rev']);
        self::assertSame(['archive' => 'auto'], $record['admin'], 'the other account\'s switch is not carried over');
        self::assertSame(['off' => false], $record['client']);
        self::assertSame(['archive' => 'none', 'frozen' => true, 'since' => ApiWorld::NOW, 'last_request' => 'new-1'], $record['api']);
        self::assertSame('admin', $record['updated_by']);
    }

    public function testNoOperationRemovesAnything(): void
    {
        $w = $this->world;
        $before = self::files($w->dir . '/etc');
        $usage = (string) file_get_contents($w->usagePath());
        foreach (['archive-end', 'archive-freeze', 'archive-unfreeze', 'archive-enable', 'archive-end'] as $op) {
            foreach (['17', '23'] as $domain) {
                $a = $w->call($op, ['subscription_id' => '17', 'domain_id' => $domain])['answer'];
                self::assertTrue($a['ok'], $op);
            }
        }
        foreach ($before as $file) {
            self::assertFileExists($w->dir . '/etc/' . $file, 'kept: ' . $file);
        }
        self::assertSame($usage, file_get_contents($w->usagePath()), 'the usage document is only read');
        $shop = $w->record(ApiWorld::SHOP_GUID);
        self::assertSame(['archive' => 'auto'], $shop['admin']);
        self::assertSame(['off' => false], $shop['client']);

        // Nothing in the control interface's code can remove a file.
        foreach (['ApiOps', 'ApiHook', 'ApiCall', 'ControlPanel', 'UsageDocument', 'ApiError', 'ApiDenied'] as $class) {
            $source = (string) file_get_contents(__DIR__ . '/../plib/library/Relical/' . $class . '.php');
            foreach (['unlink(', 'rmdir(', 'rename(', 'Process::', 'proc_open', 'exec(', 'RESTIC_BIN', 'DOVEADM_BIN', 'RELICAL_BIN', 'Command::parse'] as $call) {
                self::assertStringNotContainsString($call, $source, $class . ' calls ' . $call);
            }
        }
    }

    public function testAMovedDomainNamedByOneFieldIsNotFound(): void
    {
        $w = $this->world;
        $w->subscriptions['17']['domains'] = [$w->subscriptions['17']['domains'][0]];
        $w->subscriptions['40'] = ApiWorld::subscription('40', 'second.example.test', ['id' => '5', 'login' => 'cust1', 'type' => 'customer'], false, [
            ApiWorld::domain('40', ApiWorld::SECOND_GUID, 'second.example.test', true),
            ApiWorld::domain('23', ApiWorld::SHOP_GUID, 'shop.example.test', false),
        ]);
        self::assertSame(['code' => 'not_found', 'message' => 'subscription 17 has no domain with id 23'], $w->call('archive-get', ['subscription_id' => '17', 'domain_id' => '23'])['answer']['error']);
        self::assertSame(['code' => 'not_found', 'message' => 'subscription 17 has no domain named shop.example.test'], $w->call('archive-get', ['subscription_id' => '17', 'domain_name' => 'shop.example.test'])['answer']['error']);

        // A control call that follows the move acts on the record of the same GUID.
        $a = $w->call('archive-unfreeze', ['subscription_id' => '17', 'subscription_name' => 'example.test', 'domain_id' => '23', 'domain_name' => 'shop.example.test'])['answer'];
        self::assertSame(['id' => '17', 'name' => 'example.test'], $a['moved_from']);
        self::assertSame('40', $a['subscription']['id']);
        self::assertTrue($a['request']['changed']);
        self::assertFalse($w->record(ApiWorld::SHOP_GUID)['api']['frozen']);
        self::assertSame('40', $w->record(ApiWorld::SHOP_GUID)['subscription_id_at_write']);
        self::assertSame(['ok', 'subscription', 'domain', 'archive', 'held_archive', 'applies', 'request', 'overridden', 'moved_from'], array_keys($a), 'moved_from comes last');
    }

    public function testADomainWhoseIdOrGuidChangedIsNeverBoundToTheOldRecord(): void
    {
        $w = $this->world;
        // Its id changed in the move (Plesk keeps it, F32, but the caller must not be misled if it did not).
        $w->subscriptions['17']['domains'][1]['id'] = '24';
        $a = $w->call('archive-get', ['subscription_id' => '17', 'subscription_name' => 'example.test', 'domain_id' => '23', 'domain_name' => 'shop.example.test'])['answer'];
        self::assertSame(['code' => 'not_found', 'message' => 'no domain with id 23'], $a['error']);

        // Its GUID changed: a new domain to every rule, without the old record's switches.
        $w->subscriptions['17']['domains'][1]['id'] = '23';
        $w->subscriptions['17']['domains'][1]['guid'] = '2b3c4d5e-6f7a-4b8c-9d0e-1f2a3b4c5d6e';
        $a = $w->call('archive-get', ['subscription_id' => '17', 'domain_id' => '23'])['answer'];
        self::assertSame('2b3c4d5e-6f7a-4b8c-9d0e-1f2a3b4c5d6e', $a['domain']['guid']);
        self::assertSame('none', $a['archive']['sources']['api']);
        self::assertFalse($a['archive']['on']);
        self::assertNull($a['archive']['archive_id'], 'the old GUID\'s archive is not this domain\'s');
    }

    /**
     * Plesk failing in a lookup is `internal`, never `not_found` (which a
     * billing system takes for a domain whose id or GUID changed) and
     * never a silent fall-back to the usage document.
     */
    public function testAPleskThatFailsInALookupIsInternalNotNotFound(): void
    {
        $w = $this->world;
        $w->subscriptions['17']['domains'] = [$w->subscriptions['17']['domains'][0]];
        $w->subscriptions['40'] = ApiWorld::subscription('40', 'second.example.test', ['id' => '5', 'login' => 'cust1', 'type' => 'customer'], false, [
            ApiWorld::domain('40', ApiWorld::SECOND_GUID, 'second.example.test', true),
            ApiWorld::domain('23', ApiWorld::SHOP_GUID, 'shop.example.test', false),
        ]);
        $w->lookupsDown = true;
        $internal = ['code' => 'internal', 'message' => 'Plesk could not report the subscription'];
        self::assertSame($internal, $w->call('archive-get', ['subscription_id' => '17', 'domain_id' => '23', 'domain_name' => 'shop.example.test'])['answer']['error']);
        self::assertSame(
            'internal: Plesk could not report the subscription (Plesk SDK error: the database did not answer)',
            $w->auditLines()[0]['result']
        );
        $before = (string) file_get_contents($w->recordPath(ApiWorld::SHOP_GUID));
        self::assertSame($internal, $w->call('archive-end', ['subscription_id' => '17', 'domain_id' => '23', 'domain_name' => 'shop.example.test'])['answer']['error']);
        self::assertSame($before, file_get_contents($w->recordPath(ApiWorld::SHOP_GUID)));
        self::assertSame($internal, $w->call('subscription-get', ['subscription_name' => 'example.test'])['answer']['error']);
        self::assertSame($internal, $w->call('usage', ['subscription_id' => '9'])['answer']['error'], 'not answered from the document while Plesk fails');
        self::assertSame($internal, $w->call('usage', ['subscription_name' => 'old.example.test'])['answer']['error']);

        $w->lookupsDown = false;
        self::assertSame('40', $w->call('archive-get', ['subscription_id' => '17', 'domain_id' => '23', 'domain_name' => 'shop.example.test'])['answer']['subscription']['id']);
    }

    public function testAHeldArchiveOfAnEarlierDomainOfTheSameNameIsNotNamed(): void
    {
        $w = $this->world;
        $w->subscriptions['41'] = ApiWorld::subscription('41', 'old.example.test', ['id' => '7', 'login' => 'cust3', 'type' => 'customer'], true, [
            ApiWorld::domain('41', '5e6f7a8b-9c0d-4e1f-8a2b-3c4d5e6f7a8b', 'old.example.test', true),
        ]);
        $a = $w->call('archive-get', ['subscription_id' => '41', 'domain_id' => '41'])['answer'];
        self::assertNull($a['held_archive']);
        self::assertSame('a9c8b7d6e5f403127', $a['archive']['archive_id']);
        self::assertSame('active', $a['archive']['core_state']);
    }

    public function testABlockedDomainHasNoArchiveOfItsOwn(): void
    {
        $w = $this->world;
        $w->subscriptions['34'] = ApiWorld::subscription('34', 'twin.example.test', ['id' => '6', 'login' => 'cust2', 'type' => 'customer'], true, [
            ApiWorld::domain('34', '4d5e6f7a-8b9c-4d0e-9f1a-2b3c4d5e6f7a', 'twin.example.test', true),
        ]);
        $a = $w->call('archive-get', ['subscription_id' => '34', 'domain_id' => '34'])['answer'];
        self::assertTrue($a['archive']['on']);
        self::assertNull($a['archive']['archive_id']);
        self::assertNull($a['archive']['core_state']);
        self::assertNull($a['archive']['core_state_at']);
        self::assertNull($a['archive']['on_since']);
    }

    /** @return iterable<string, array{string, array<string, mixed>, string}> */
    public static function badRequests(): iterable
    {
        yield 'a request id with a leading "-"' => ['archive-get', ['subscription_id' => '17', 'domain_id' => '17', 'request_id' => '-x'], 'request_id must be letters, digits, ".", "_", ":" and "-", starting with a letter or digit, at most 128'];
        yield 'a request id that is too long' => ['archive-get', ['subscription_id' => '17', 'domain_id' => '17', 'request_id' => str_repeat('a', 129)], 'request_id must be letters, digits, ".", "_", ":" and "-", starting with a letter or digit, at most 128'];
        yield 'a leading zero' => ['archive-get', ['subscription_id' => '017', 'domain_id' => '17'], 'subscription_id must be a Plesk id (digits, no leading zero)'];
        yield 'an upper-case name' => ['subscription-get', ['subscription_name' => 'Example.test'], 'subscription_name must be a domain name in lower case (an IDN in its xn-- form)'];
        yield 'an unknown field' => ['archive-get', ['subscription_id' => '17', 'domain_id' => '17', 'force' => 'yes'], '"force" is not a field of the control interface'];
        yield 'a field the operation does not take' => ['subscription-get', ['subscription_id' => '17', 'domain_id' => '17'], 'subscription-get does not take domain_id'];
        yield 'info takes no field' => ['info', ['request_id' => 'r-1'], 'info does not take request_id'];
        yield 'no subscription' => ['archive-end', ['domain_id' => '17'], 'subscription_id or subscription_name is required'];
        yield 'usage of a domain without a subscription' => ['usage', ['domain_id' => '23'], 'domain_id or domain_name needs subscription_id or subscription_name'];
        yield 'an unknown operation' => ['archive-delete', ['subscription_id' => '17', 'domain_id' => '17'], '"archive-delete" is not an operation of the control interface'];
        yield 'a purge' => ['archive-purge', ['subscription_id' => '17', 'domain_id' => '17'], '"archive-purge" is not an operation of the control interface'];
        yield 'a value that is a list' => ['archive-get', ['subscription_id' => ['17', '18'], 'domain_id' => '17'], 'subscription_id must be a single text value'];
        yield 'an empty element' => ['archive-get', ['subscription_id' => '17', 'domain_id' => []], 'domain_id must be a single text value'];
        yield 'a value that is too long' => ['archive-get', ['subscription_id' => '17', 'domain_id' => '17', 'request_id' => str_repeat('a', 300)], 'request_id is too long'];
        yield 'a control character' => ['archive-get', ['subscription_id' => "17\n", 'domain_id' => '17'], 'subscription_id must be printable ASCII'];
    }

    /**
     * @dataProvider badRequests
     * @param array<string, mixed> $fields
     */
    public function testBadRequestsAreRefusedAndAudited(string $op, array $fields, string $message): void
    {
        $out = $this->world->call($op, $fields);
        self::assertSame(['ok' => false, 'error' => ['code' => 'bad_request', 'message' => $message]], $out['answer']);
        $line = $this->world->auditLines()[0];
        self::assertSame('bad_request: ' . $message, $line['result']);
        self::assertNull($line['before']);
        self::assertNull($line['after']);
        self::assertFileDoesNotExist($this->world->recordPath(ApiWorld::SUB_GUID), 'nothing was written');
    }

    public function testTheCallsThatAreNotOneOperationAreRefused(): void
    {
        $w = $this->world;
        self::assertSame('send exactly one operation', $w->callParams([])['answer']['error']['message']);
        self::assertSame('send exactly one operation', $w->callParams(['info' => [], 'usage' => []])['answer']['error']['message']);
        self::assertSame('the info element must hold fields, not text', $w->callParams(['info' => 'text'])['answer']['error']['message']);
        $many = [];
        for ($i = 0; $i < 20; $i++) {
            $many['f' . $i] = 'x';
        }
        self::assertSame('the request has more fields than any operation takes', $w->callParams(['archive-get' => $many])['answer']['error']['message']);
        self::assertSame('a name of 100 bytes is not an operation of the control interface', $w->callParams([str_repeat('x', 100) => []])['answer']['error']['message']);
        self::assertSame('"archive-g?t" is not an operation of the control interface', $w->callParams(["archive-g\xe9t" => []])['answer']['error']['message']);
        self::assertTrue($w->callParams(['info' => ''])['answer']['ok'], 'an empty element holds no field');
    }

    public function testReadsAndRefusalsAreAuditedWithTheValuesAsSent(): void
    {
        $w = $this->world;
        $w->call('archive-get', ['subscription_id' => '17', 'domain_name' => 'shop.example.test', 'request_id' => 'billing-60-get']);
        $w->call('subscription-get', ['subscription_id' => '99']);
        $w->call('archive-freeze', ['subscription_id' => '17', 'domain_id' => '17', 'request_id' => 'billing-61-freeze']);

        $lines = $w->auditLines();
        self::assertCount(3, $lines);
        $keys = ['time', 'op', 'subscription', 'domain', 'request_id', 'caller_login', 'source_address', 'result', 'before', 'after', 'other_fields'];
        foreach ($lines as $line) {
            self::assertSame($keys, array_keys($line));
            self::assertSame(ApiWorld::NOW, $line['time']);
            self::assertSame('admin', $line['caller_login']);
            self::assertSame(ApiWorld::ADDRESS, $line['source_address']);
        }
        self::assertSame(['archive-get', ['id' => '17'], ['name' => 'shop.example.test'], 'billing-60-get', 'ok', null, null], [$lines[0]['op'], $lines[0]['subscription'], $lines[0]['domain'], $lines[0]['request_id'], $lines[0]['result'], $lines[0]['before'], $lines[0]['after']]);
        self::assertSame(['subscription-get', ['id' => '99'], null, null, 'not_found: no subscription with id 99'], [$lines[1]['op'], $lines[1]['subscription'], $lines[1]['domain'], $lines[1]['request_id'], $lines[1]['result']]);
        self::assertSame('ok', $lines[2]['result']);
        self::assertSame(['archive' => 'none', 'frozen' => false, 'since' => null, 'last_request' => null], $lines[2]['before']);
        self::assertSame(['archive' => 'none', 'frozen' => true, 'since' => ApiWorld::NOW, 'last_request' => 'billing-61-freeze'], $lines[2]['after']);
    }

    public function testAnInternalFailureIsAnsweredWithoutItsReasonAndAuditedWithIt(): void
    {
        $this->world->pleskDown = true;
        $out = $this->world->call('archive-get', ['subscription_id' => '17', 'domain_id' => '17']);
        self::assertSame(['ok' => false, 'error' => ['code' => 'internal', 'message' => 'Plesk could not report the subscription']], $out['answer']);
        self::assertSame('internal: Plesk could not report the subscription (Plesk API-RPC error: the panel did not answer)', $this->world->auditLines()[0]['result']);

        // A record that cannot be read is never written over.
        $this->world->pleskDown = false;
        file_put_contents($this->world->recordPath(ApiWorld::SUB_GUID), '{"format":');
        $out = $this->world->call('archive-enable', ['subscription_id' => '17', 'domain_id' => '17']);
        self::assertSame('internal', $out['answer']['error']['code']);
        self::assertSame('{"format":', file_get_contents($this->world->recordPath(ApiWorld::SUB_GUID)));
    }

    /**
     * Another domain's record that cannot be read refuses a control call
     * before anything is written, so the answer, the audit and the domain
     * record never disagree and a retry is answered the same way.
     */
    public function testAControlCallWritesNothingWhenAnotherDomainsRecordCannotBeRead(): void
    {
        $w = $this->world;
        file_put_contents($w->recordPath(ApiWorld::SHOP_GUID), '{"format":');
        $hook = $w->hook();
        for ($i = 0; $i < 2; $i++) {
            $out = $hook->call(['archive-freeze' => ['subscription_id' => '17', 'domain_id' => '17', 'request_id' => 'billing-54-freeze-20261106']], true, 'admin', ApiWorld::ADDRESS);
            self::assertSame(
                ['ok' => false, 'error' => ['code' => 'internal', 'message' => 'the archiving settings could not be read']],
                json_decode($out['archive-freeze']['json'], true)
            );
        }
        self::assertFileDoesNotExist($w->recordPath(ApiWorld::SUB_GUID), 'nothing is written');
        self::assertSame('{"format":', file_get_contents($w->recordPath(ApiWorld::SHOP_GUID)));
        self::assertSame([], $w->actionLog);
        foreach ($w->auditLines() as $line) {
            self::assertStringStartsWith('internal: the archiving settings could not be read', $line['result']);
            self::assertSame([null, null], [$line['before'], $line['after']]);
        }

        // Once it can be read again the call is carried out and logged once.
        copy(ApiWorld::fixture('domain-settings.json'), $w->recordPath(ApiWorld::SHOP_GUID));
        $out = json_decode($hook->call(['archive-freeze' => ['subscription_id' => '17', 'domain_id' => '17', 'request_id' => 'billing-54-freeze-20261106']], true, 'admin', ApiWorld::ADDRESS)['archive-freeze']['json'], true);
        self::assertSame([true, true, true], [$out['ok'], $out['request']['changed'], $out['archive']['sources']['api_frozen']]);
        self::assertCount(1, $w->actionLog);
    }

    /**
     * A subscription Plesk read only in part (an add-on listing or a mail
     * service it could not report) is Plesk not answering: never a domain
     * left out and answered not_found, never mail read as false.
     */
    public function testASubscriptionPleskReadOnlyInPartIsInternal(): void
    {
        $w = $this->world;
        $w->subscriptions['17']['domains'] = [$w->subscriptions['17']['domains'][0]];
        $w->subscriptions['17']['unanswered'] = ['Plesk could not list a domain of example.test: internal'];
        $internal = ['ok' => false, 'error' => ['code' => 'internal', 'message' => 'Plesk could not report the subscription']];
        self::assertSame($internal, $w->call('subscription-get', ['subscription_id' => '17'])['answer']);
        self::assertSame($internal, $w->call('archive-get', ['subscription_id' => '17', 'domain_id' => '23', 'domain_name' => 'shop.example.test'])['answer']);
        self::assertSame($internal, $w->call('archive-get', ['subscription_id' => '17', 'domain_id' => '17'])['answer']);
        $before = (string) file_get_contents($w->recordPath(ApiWorld::SHOP_GUID));
        self::assertSame($internal, $w->call('archive-end', ['subscription_id' => '17', 'domain_id' => '23', 'domain_name' => 'shop.example.test'])['answer']);
        self::assertSame($before, file_get_contents($w->recordPath(ApiWorld::SHOP_GUID)));
        self::assertFileDoesNotExist($w->recordPath(ApiWorld::SUB_GUID));
        self::assertSame(
            'internal: Plesk could not report the subscription (Plesk could not report all of subscription 17: Plesk could not list a domain of example.test: internal)',
            $w->auditLines()[0]['result']
        );

        $w->subscriptions['17']['unanswered'] = 'not a list';
        self::assertSame($internal, $w->call('subscription-get', ['subscription_id' => '17'])['answer']);
    }

    /** @return iterable<string, array{string}> */
    public static function unreadableUsage(): iterable
    {
        yield 'not JSON' => ['not json'];
        $usage = ApiWorld::load('usage.json');
        $usage['version'] = 2;
        yield 'another version' => [(string) json_encode($usage)];
    }

    /**
     * Billing keeps control of archiving whatever state the core's
     * document is in: a control call is carried out, answered with the
     * core's fields as for a document not written yet, and audited with
     * the reason; a read (archive-get, usage) answers internal.
     *
     * @dataProvider unreadableUsage
     */
    public function testAControlCallIsCarriedOutWhenTheUsageDocumentCannotBeRead(string $content): void
    {
        $w = $this->world;
        file_put_contents($w->usagePath(), $content);
        foreach (['archive-freeze' => true, 'archive-end' => true] as $op => $_) {
            $a = $w->call($op, ['subscription_id' => '17', 'domain_id' => '17', 'domain_name' => 'example.test'])['answer'];
            self::assertTrue($a['ok'], $op);
            self::assertTrue($a['request']['changed'], $op);
            foreach (['archive_id', 'core_state', 'core_state_at', 'on_since', 'frozen_since', 'held_since', 'last_run', 'last_success'] as $key) {
                self::assertNull($a['archive'][$key], $op . ' ' . $key);
            }
            self::assertNull($a['held_archive']);
        }
        $record = $w->record(ApiWorld::SUB_GUID);
        self::assertSame(['ended', true], [$record['api']['archive'], $record['api']['frozen']]);
        $lines = $w->auditLines();
        self::assertCount(2, $lines);
        foreach ($lines as $line) {
            self::assertStringStartsWith('ok; the usage document could not be read (', $line['result']);
        }
        self::assertNotSame($lines[1]['before'], $lines[1]['after']);
        self::assertSame(['code' => 'internal', 'message' => 'the usage document could not be read'], $w->call('archive-get', ['subscription_id' => '17', 'domain_id' => '17'])['answer']['error']);
        self::assertSame(['code' => 'internal', 'message' => 'the usage document could not be read'], $w->call('usage', [])['answer']['error']);
    }

    public function testAControlCallWithoutAUsageDocumentAnswersNoArchive(): void
    {
        // A server whose core has not written the document yet answers with no archive.
        unlink($this->world->usagePath());
        $a = $this->world->call('archive-enable', ['subscription_id' => '17', 'domain_id' => '17'])['answer'];
        self::assertTrue($a['ok']);
        self::assertNull($a['archive']['archive_id']);
        self::assertSame('internal', $this->world->call('usage', [])['answer']['error']['code']);
    }

    public function testUsageOfARemovedSubscriptionComesFromTheDocument(): void
    {
        $w = $this->world;
        $a = $w->call('usage', ['subscription_id' => '9'])['answer'];
        self::assertTrue($a['ok']);
        self::assertSame([], $a['domains']);
        self::assertSame('a1b2c3d4e5f607189', $a['held_archives'][0]['archive']);
        self::assertSame($a, $w->call('usage', ['subscription_name' => 'old.example.test', 'subscription_id' => '9'])['answer']);
        self::assertSame(['code' => 'not_found', 'message' => 'no subscription with id 98'], $w->call('usage', ['subscription_id' => '98'])['answer']['error']);
        self::assertSame(['code' => 'name_mismatch', 'message' => 'subscription 17 is example.test, not other.example.test'], $w->call('usage', ['subscription_id' => '17', 'subscription_name' => 'other.example.test'])['answer']['error']);
        self::assertSame(['code' => 'name_mismatch', 'message' => 'domain 23 is shop.example.test, not other.example.test'], $w->call('usage', ['subscription_id' => '17', 'domain_id' => '23', 'domain_name' => 'other.example.test'])['answer']['error']);
        $byName = $w->call('usage', ['subscription_name' => 'example.test', 'domain_name' => 'shop.example.test'])['answer'];
        self::assertSame(self::json(ApiWorld::load('api/usage-domain.json')['response']), self::json($byName));
    }

    public function testTheDomainIsMatchedByNameAndIdTogether(): void
    {
        $w = $this->world;
        $a = $w->call('archive-get', ['subscription_id' => '17', 'domain_id' => '23', 'domain_name' => 'example.test'])['answer'];
        self::assertSame(['code' => 'name_mismatch', 'message' => 'domain 23 is shop.example.test, not example.test'], $a['error']);
        $a = $w->call('archive-get', ['subscription_name' => 'example.test', 'domain_name' => 'shop.example.test'])['answer'];
        self::assertSame('23', $a['domain']['id']);
        self::assertSame(['code' => 'not_found', 'message' => 'no subscription named nothing.example.test'], $w->call('subscription-get', ['subscription_name' => 'nothing.example.test'])['answer']['error']);
    }

    public function testTheVersionInInfoIsThePackages(): void
    {
        $meta = simplexml_load_file(__DIR__ . '/../meta.xml');
        self::assertSame((string) $meta->version . '-' . (string) $meta->release, ApiOps::EXTENSION_VERSION);
    }

    public function testEveryControlCallHasItsActionLogEvent(): void
    {
        self::assertSame(ApiOps::CONTROL, array_keys(ApiOps::EVENTS));
        $hook = (string) file_get_contents(__DIR__ . '/../plib/hooks/ActionLog.php');
        foreach (ApiOps::CONTROL as $op) {
            self::assertStringContainsString("'" . $op . "' => '", $hook);
        }
    }

    /** @param mixed $value */
    private static function json($value): string
    {
        return json_encode($value, JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR);
    }

    /** @return list<string> */
    private static function files(string $dir): array
    {
        $out = [];
        $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS));
        foreach ($it as $file) {
            $out[] = substr($file->getPathname(), strlen($dir) + 1);
        }

        return $out;
    }
}
