<?php

// SPDX-License-Identifier: GPL-3.0-or-later

declare(strict_types=1);

namespace Relical\Whmcs\Tests\Unit\Fake;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Relical\Whmcs\Tests\Support\FakeRelicalPlesk;
use WHMCS\Module\Server\Relical\Api\Credentials;
use WHMCS\Module\Server\Relical\Api\Envelope;
use WHMCS\Module\Server\Relical\Api\Exception\MalformedResponseException;
use WHMCS\Module\Server\Relical\Api\Exception\PermissionDeniedException;
use WHMCS\Module\Server\Relical\Api\Exception\PleskErrorException;
use WHMCS\Module\Server\Relical\Api\Exception\ResponseTooLargeException;
use WHMCS\Module\Server\Relical\Api\Exception\TransportException;

/**
 * The fake Relical for Plesk against the shared contract (plan D7, level 3):
 * every call under panels/plesk/tests/fixtures/contract/api/ is replayed at
 * its moment of the contract's timeline and must be answered exactly as the
 * fixture says, and the rules of contract 4.6 and 7b.2 that no single
 * fixture shows are checked case by case.
 */
final class FakeRelicalPleskTest extends TestCase
{
    private const SHOP = '0a1b2c3d-4e5f-4a6b-8c7d-9e0f1a2b3c4d';

    private const MAIN = '6f1c2d3e-4b5a-4c6d-8e7f-9a0b1c2d3e4f';

    private const SECOND_MAIN = '1e2f3a4b-5c6d-4e7f-8a9b-0c1d2e3f4a5b';

    private const OTHER_MAIN = '2f3a4b5c-6d7e-4f8a-9b0c-1d2e3f4a5b6c';

    /**
     * What happens on the sample server before each fixture's call, by the
     * contract's timeline. A fixture without a scene fails
     * testEveryFixtureHasAScene, so a new fixture is never silently skipped.
     *
     * @return array<string, \Closure(FakeRelicalPlesk): void>
     */
    private static function scenes(): array
    {
        $nothing = static function (FakeRelicalPlesk $fake): void {
        };
        $enabled = static function (FakeRelicalPlesk $fake): void {
            self::call($fake, 'archive-enable', ['subscription_id' => '17', 'domain_id' => '17', 'request_id' => 'billing-54-enable-20261106']);
        };
        $held = static function (FakeRelicalPlesk $fake) use ($enabled): void {
            $enabled($fake);
            $fake->setNow('2026-11-06T13:30:00Z');
            self::call($fake, 'archive-end', ['subscription_id' => '17', 'domain_id' => '17', 'request_id' => 'billing-54-end-20261106']);
            $fake->coreRun('2026-11-06T15:00:00Z');
            $fake->setNow('2026-11-06T15:10:00Z');
        };

        return [
            'info' => $nothing,
            'subscription-get' => $nothing,
            'archive-get' => $nothing,
            'archive-enable' => $nothing,
            'archive-enable-repeated' => $enabled,
            'archive-freeze' => $enabled,
            'archive-unfreeze' => $nothing,
            'archive-end' => $enabled,
            'archive-end-overridden' => $nothing,
            'archive-get-held' => $held,
            'archive-enable-resumed' => $held,
            'archive-get-moved-from' => static function (FakeRelicalPlesk $fake): void {
                $fake->addSubscription('40', 'second.example.test', '5', self::SECOND_MAIN);
                $fake->moveDomain(self::SHOP, '40');
            },
            'archive-get-moved' => static function (FakeRelicalPlesk $fake): void {
                $fake->addSubscription('40', 'second.example.test', '5', self::SECOND_MAIN);
                $fake->moveDomain(self::SHOP, '40');
                $fake->addAccount('9', 'cust9');
                $fake->addSubscription('50', 'other.example.test', '9', self::OTHER_MAIN);
                $fake->moveDomain(self::SHOP, '50');
            },
            'error-not-found' => $nothing,
            'error-name-mismatch' => $nothing,
            'error-bad-request' => $nothing,
            'error-busy' => static function (FakeRelicalPlesk $fake): void {
                $fake->failNext(FakeRelicalPlesk::FAULT_BUSY);
            },
            'error-internal' => static function (FakeRelicalPlesk $fake): void {
                $fake->setUsageReadable(false);
            },
            'usage' => $nothing,
            'usage-subscription' => $nothing,
            'usage-domain' => $nothing,
        ];
    }

    /** @return iterable<string, array{string}> */
    public static function fixtures(): iterable
    {
        foreach (self::fixtureFiles() as $file) {
            yield basename($file, '.json') => [$file];
        }
    }

    public function testEveryFixtureHasAScene(): void
    {
        $names = array_map(static fn (string $file): string => basename($file, '.json'), self::fixtureFiles());
        $scenes = array_keys(self::scenes());
        sort($names);
        sort($scenes);
        self::assertSame($names, $scenes);
    }

    #[DataProvider('fixtures')]
    public function testEveryFixtureRequestIsAnsweredWithItsFixtureResponse(string $file): void
    {
        $call = self::fixture($file);
        $fake = FakeRelicalPlesk::sampleServer();
        self::scenes()[basename($file, '.json')]($fake);

        self::assertSame($call['response'], self::call($fake, $call['operation'], $call['request']));
    }

    public function testTheFakeReadsTheContractFixturesInPlace(): void
    {
        $contract = realpath(__DIR__ . '/../../../../../panels/plesk/tests/fixtures/contract');
        self::assertIsString($contract);
        self::assertSame($contract, realpath(FakeRelicalPlesk::FIXTURES));

        $fixtures = [];
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($contract, \FilesystemIterator::SKIP_DOTS)) as $file) {
            if ($file instanceof \SplFileInfo && $file->isFile()) {
                $fixtures[hash_file('sha256', $file->getPathname())] = $file->getPathname();
            }
        }
        $tests = realpath(__DIR__ . '/../..');
        self::assertIsString($tests);
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($tests, \FilesystemIterator::SKIP_DOTS)) as $file) {
            if ($file instanceof \SplFileInfo && $file->isFile()) {
                $hash = hash_file('sha256', $file->getPathname());
                self::assertArrayNotHasKey($hash, $fixtures, $file->getPathname() . ' is a copy of ' . ($fixtures[$hash] ?? ''));
            }
        }
    }

    /** The contract's day in one fake: each call answers as its fixture, in order. */
    public function testTheTimelineOfTheFixturesInOneServer(): void
    {
        $fake = FakeRelicalPlesk::sampleServer();
        foreach (['archive-get', 'archive-enable', 'archive-enable-repeated', 'archive-freeze', 'archive-unfreeze'] as $name) {
            $this->assertFixture($fake, $name);
        }
        $fake->setNow('2026-11-06T13:20:00Z');
        $unfreeze = self::call($fake, 'archive-unfreeze', ['subscription_id' => '17', 'domain_id' => '17']);
        self::assertSame(['request_id' => null, 'changed' => true], $unfreeze['request']);
        $fake->setNow('2026-11-06T13:30:00Z');
        $this->assertFixture($fake, 'archive-end');

        $fake->coreRun('2026-11-06T15:00:00Z');
        $this->assertFixture($fake, 'archive-get-held');
        $this->assertFixture($fake, 'archive-enable-resumed');

        $fake->coreRun('2026-11-07T03:00:00Z');
        $after = self::call($fake, 'archive-get', ['subscription_id' => '17', 'domain_id' => '17']);
        self::assertSame('active', $after['archive']['core_state']);
        self::assertSame('2026-11-07T03:00:00Z', $after['archive']['core_state_at']);
        self::assertSame('2026-11-07T03:00:00Z', $after['archive']['on_since']);
        self::assertSame('a3f9c2e17b4d5a608', $after['archive']['archive_id'], 'the same archive resumes');
        self::assertNull($after['archive']['held_since']);
        self::assertNull($after['held_archive']);
        $usage = self::call($fake, 'usage', ['subscription_id' => '17', 'domain_id' => '17']);
        self::assertSame([], $usage['held_archives']);
        self::assertSame('a3f9c2e17b4d5a608', $usage['domains'][0]['archive']['id']);
        self::assertSame(141733920768, $usage['domains'][0]['archive']['stored_bytes'], 'sizes survive the hold');
    }

    /**
     * Contract 4.6, rows 1-7 and the freezes, on the non-main domain
     * shop.example.test (no plan row) and the main domain example.test.
     *
     * @return iterable<string, array{\Closure(FakeRelicalPlesk): void, string, bool, string, list<string>, list<string>}>
     */
    public static function precedence(): iterable
    {
        yield 'row 1: the administrator off wins over the api and the plan' => [
            static function (FakeRelicalPlesk $f): void {
                $f->setAdminSwitch(self::MAIN, 'off');
                self::call($f, 'archive-enable', ['subscription_id' => '17', 'domain_id' => '17']);
            },
            self::MAIN, false, 'off', [], [],
        ];
        yield 'row 2: the administrator on, with the others that would also switch it on' => [
            static function (FakeRelicalPlesk $f): void {
                $f->setAdminSwitch(self::MAIN, 'on');
                self::call($f, 'archive-enable', ['subscription_id' => '17', 'domain_id' => '17']);
            },
            self::MAIN, true, 'active', ['admin', 'api', 'plan'], [],
        ];
        yield 'row 2: the administrator on wins over the api end' => [
            static function (FakeRelicalPlesk $f): void {
                $f->setAdminSwitch(self::SHOP, 'on');
                self::call($f, 'archive-end', ['subscription_id' => '17', 'domain_id' => '23']);
            },
            self::SHOP, true, 'frozen', ['admin'], ['api'],
        ];
        yield 'row 3: the client off where the subscription allows it' => [
            static function (FakeRelicalPlesk $f): void {
                $f->setClientMayDomainOff('17', true);
                $f->setClientOff(self::SHOP, true);
            },
            self::SHOP, false, 'off', [], [],
        ];
        yield 'row 3 does not hold where the client may not switch a domain off' => [
            static function (FakeRelicalPlesk $f): void {
                $f->setClientOff(self::SHOP, true);
            },
            self::SHOP, true, 'frozen', ['api'], ['api'],
        ];
        yield 'row 4: the api end wins over the plan' => [
            static function (FakeRelicalPlesk $f): void {
                self::call($f, 'archive-end', ['subscription_id' => '17', 'domain_id' => '17']);
            },
            self::MAIN, false, 'off', [], [],
        ];
        yield 'row 5: the api on alone' => [
            static function (FakeRelicalPlesk $f): void {
            },
            self::SHOP, true, 'frozen', ['api'], ['api'],
        ];
        yield 'row 6: the plan alone' => [
            static function (FakeRelicalPlesk $f): void {
            },
            self::MAIN, true, 'active', ['plan'], [],
        ];
        yield 'row 7: a main domain whose plan lost the item' => [
            static function (FakeRelicalPlesk $f): void {
                $f->setPlanItem('17', false);
            },
            self::MAIN, false, 'off', [], [],
        ];
        yield 'a panel suspension freezes' => [
            static function (FakeRelicalPlesk $f): void {
                $f->setPanelStatus('17', 'suspended');
            },
            self::MAIN, true, 'frozen', ['plan'], ['panel'],
        ];
        yield 'the freezes in the order panel, admin, api' => [
            static function (FakeRelicalPlesk $f): void {
                $f->setPanelStatus('17', 'suspended');
                $f->setAdminFrozen('17', true);
            },
            self::SHOP, true, 'frozen', ['api'], ['panel', 'admin', 'api'],
        ];
        yield 'an unfreeze clears only its own flag' => [
            static function (FakeRelicalPlesk $f): void {
                $f->setAdminFrozen('17', true);
                self::call($f, 'archive-unfreeze', ['subscription_id' => '17', 'domain_id' => '23']);
            },
            self::SHOP, true, 'frozen', ['api'], ['admin'],
        ];
        yield 'a freeze never turns archiving on' => [
            static function (FakeRelicalPlesk $f): void {
                $f->setPlanItem('17', false);
                self::call($f, 'archive-freeze', ['subscription_id' => '17', 'domain_id' => '17']);
            },
            self::MAIN, false, 'off', [], [],
        ];
        yield 'a record of another account does not apply' => [
            static function (FakeRelicalPlesk $f): void {
                $f->addAccount('9', 'cust9');
                $f->addSubscription('50', 'other.example.test', '9', self::OTHER_MAIN);
                $f->moveDomain(self::SHOP, '50');
            },
            self::SHOP, false, 'off', [], [],
        ];
    }

    /**
     * @param \Closure(FakeRelicalPlesk): void $scene
     * @param list<string> $enabledBy
     * @param list<string> $frozenBy
     */
    #[DataProvider('precedence')]
    public function testThePrecedenceTable(\Closure $scene, string $guid, bool $on, string $state, array $enabledBy, array $frozenBy): void
    {
        $fake = FakeRelicalPlesk::sampleServer();
        $scene($fake);
        $subscription = $fake->subscriptionOf($guid);
        $domain = $guid === self::MAIN ? '17' : '23';

        $answer = self::call($fake, 'archive-get', ['subscription_id' => $subscription, 'domain_id' => $domain]);
        self::assertSame([$on, $state, $enabledBy, $frozenBy], [
            $answer['archive']['on'], $answer['archive']['state'], $answer['archive']['enabled_by'], $answer['archive']['frozen_by'],
        ]);
        self::assertFalse($answer['overridden'], 'archive-get is never overridden');

        $listing = self::call($fake, 'subscription-get', ['subscription_id' => $subscription]);
        $states = array_column($listing['subscription']['domains'], 'archive', 'guid');
        self::assertSame($state, $states[$guid]);
    }

    public function testAnAdministratorSwitchMakesAControlCallOverridden(): void
    {
        $fake = FakeRelicalPlesk::sampleServer();
        $fake->setAdminSwitch(self::SHOP, 'on');
        $answer = self::call($fake, 'archive-end', ['subscription_id' => '17', 'domain_id' => '23', 'request_id' => 'r-1']);
        self::assertTrue($answer['overridden']);
        self::assertSame(['request_id' => 'r-1', 'changed' => true], $answer['request']);
        self::assertSame('ended', $answer['archive']['sources']['api'], 'the call is recorded');
        self::assertSame('on', $answer['archive']['sources']['admin_switch']);
        self::assertTrue($answer['archive']['on']);

        $fake->setAdminSwitch(self::SHOP, 'auto');
        $after = self::call($fake, 'archive-enable', ['subscription_id' => '17', 'domain_id' => '23']);
        self::assertFalse($after['overridden']);
        self::assertTrue($after['request']['changed']);
    }

    /** @return iterable<string, array{string, string}> */
    public static function controlOperations(): iterable
    {
        yield 'enable' => ['archive-enable', '17'];
        yield 'freeze' => ['archive-freeze', '17'];
        yield 'unfreeze' => ['archive-unfreeze', '23'];
        yield 'end' => ['archive-end', '17'];
    }

    #[DataProvider('controlOperations')]
    public function testARepeatedControlCallChangesNothing(string $operation, string $domain): void
    {
        $fake = FakeRelicalPlesk::sampleServer();
        $guid = $domain === '17' ? self::MAIN : self::SHOP;
        $fields = ['subscription_id' => '17', 'domain_id' => $domain, 'request_id' => 'billing-1-x'];
        $first = self::call($fake, $operation, $fields);
        self::assertTrue($first['request']['changed']);
        $record = $fake->domainRecord($guid);
        self::assertNotNull($record);
        self::assertSame('2026-11-06T13:00:00Z', $record['since']);
        self::assertSame('billing-1-x', $record['last_request']);

        $fake->setNow('2026-11-06T14:00:00Z');
        $fields['request_id'] = 'billing-1-y';
        $second = self::call($fake, $operation, $fields);
        self::assertSame(['request_id' => 'billing-1-y', 'changed' => false], $second['request']);
        self::assertSame($first['archive'], $second['archive']);
        self::assertSame($record, $fake->domainRecord($guid), 'an unchanged state writes nothing');
    }

    public function testAControlCallWithoutRequestIdLeavesTheRequestNull(): void
    {
        $fake = FakeRelicalPlesk::sampleServer();
        $answer = self::call($fake, 'archive-freeze', ['subscription_id' => '17', 'domain_id' => '17']);
        self::assertSame(['request_id' => null, 'changed' => true], $answer['request']);
        $record = $fake->domainRecord(self::MAIN);
        self::assertNotNull($record);
        self::assertArrayHasKey('last_request', $record);
        self::assertNull($record['last_request']);
    }

    public function testAMoveWithinTheAccountIsFollowedByControlCalls(): void
    {
        $fake = FakeRelicalPlesk::sampleServer();
        $fake->addSubscription('40', 'second.example.test', '5', self::SECOND_MAIN);
        $fake->moveDomain(self::SHOP, '40');
        $all = ['subscription_id' => '17', 'subscription_name' => 'example.test', 'domain_id' => '23', 'domain_name' => 'shop.example.test'];

        $end = self::call($fake, 'archive-end', $all + ['request_id' => 'billing-55-end']);
        self::assertSame(['id' => '17', 'name' => 'example.test'], $end['moved_from']);
        self::assertSame('moved_from', array_key_last($end), 'moved_from comes last');
        self::assertSame(['id' => '40', 'name' => 'second.example.test', 'panel_status' => 'active'], $end['subscription']);
        self::assertSame('ended', $fake->domainRecord(self::SHOP)['api'] ?? null, 'the record follows the GUID');

        $usage = self::call($fake, 'usage', $all);
        self::assertSame(['id' => '17', 'name' => 'example.test'], $usage['moved_from']);

        self::assertSame(
            ['ok' => false, 'error' => ['code' => 'not_found', 'message' => 'subscription 17 has no domain with id 23']],
            self::call($fake, 'archive-get', ['subscription_id' => '17', 'domain_id' => '23']),
            'one field of the pair does not follow a move'
        );
        self::assertSame(
            ['ok' => false, 'error' => ['code' => 'not_found', 'message' => 'subscription 17 has no domain named shop.example.test']],
            self::call($fake, 'archive-get', ['subscription_id' => '17', 'domain_name' => 'shop.example.test'])
        );
        $now = self::call($fake, 'archive-get', ['subscription_id' => '40', 'domain_id' => '23']);
        self::assertArrayNotHasKey('moved_from', $now);
    }

    public function testAMoveToAnotherAccountIsMovedForEveryOperation(): void
    {
        $fake = FakeRelicalPlesk::sampleServer();
        $fake->addAccount('9', 'cust9');
        $fake->addSubscription('50', 'other.example.test', '9', self::OTHER_MAIN);
        $fake->moveDomain(self::SHOP, '50');
        $all = ['subscription_id' => '17', 'subscription_name' => 'example.test', 'domain_id' => '23', 'domain_name' => 'shop.example.test'];
        $moved = ['ok' => false, 'error' => ['code' => 'moved', 'message' => 'the domain now belongs to another account']];
        foreach (['archive-get', 'archive-enable', 'archive-freeze', 'archive-unfreeze', 'archive-end', 'usage'] as $operation) {
            self::assertSame($moved, self::call($fake, $operation, $all), $operation);
        }
        self::assertSame('on', $fake->domainRecord(self::SHOP)['api'] ?? null, 'a refused call writes nothing');
    }

    /** Open fact O1: a domain whose id or GUID changed in a move is a new domain. */
    public function testADomainWhoseIdChangedInAMoveIsNotFound(): void
    {
        $fake = FakeRelicalPlesk::sampleServer();
        $fake->addSubscription('40', 'second.example.test', '5', self::SECOND_MAIN);
        $fake->moveDomain(self::SHOP, '40', '44');
        $all = ['subscription_id' => '17', 'subscription_name' => 'example.test', 'domain_id' => '23', 'domain_name' => 'shop.example.test'];
        self::assertSame(
            ['ok' => false, 'error' => ['code' => 'not_found', 'message' => 'no domain with id 23']],
            self::call($fake, 'archive-get', $all)
        );
    }

    public function testADomainWhoseGuidChangedInAMoveLeavesItsRecordBehind(): void
    {
        $fake = FakeRelicalPlesk::sampleServer();
        $fake->addSubscription('40', 'second.example.test', '5', self::SECOND_MAIN);
        $fresh = '3a4b5c6d-7e8f-4a9b-8c0d-1e2f3a4b5c6d';
        $fake->moveDomain(self::SHOP, '40', null, $fresh);
        $answer = self::call($fake, 'archive-get', ['subscription_id' => '40', 'domain_id' => '23']);
        self::assertSame($fresh, $answer['domain']['guid']);
        self::assertSame('none', $answer['archive']['sources']['api']);
        self::assertFalse($answer['archive']['on']);
        self::assertNull($answer['archive']['archive_id'], 'never bound to the old archive');
        self::assertNull($answer['archive']['core_state']);
    }

    public function testARenameIsFollowedByIdAndRefusedByTheOldName(): void
    {
        $fake = FakeRelicalPlesk::sampleServer();
        $fake->renameDomain(self::SHOP, 'store.example.test');
        $byId = self::call($fake, 'archive-get', ['subscription_id' => '17', 'domain_id' => '23']);
        self::assertSame(['id' => '23', 'name' => 'store.example.test', 'guid' => self::SHOP], $byId['domain']);
        self::assertSame(
            ['ok' => false, 'error' => ['code' => 'name_mismatch', 'message' => 'domain 23 is store.example.test, not shop.example.test']],
            self::call($fake, 'archive-get', ['subscription_id' => '17', 'domain_id' => '23', 'domain_name' => 'shop.example.test'])
        );

        $fake->renameSubscription('17', 'renamed.example.test');
        $main = self::call($fake, 'archive-get', ['subscription_name' => 'renamed.example.test', 'domain_name' => 'renamed.example.test']);
        self::assertSame(['id' => '17', 'name' => 'renamed.example.test', 'panel_status' => 'active'], $main['subscription']);
        self::assertSame('a3f9c2e17b4d5a608', $main['archive']['archive_id']);

        $fake->coreRun('2026-11-07T03:00:00Z');
        $usage = self::call($fake, 'usage', ['subscription_id' => '17']);
        self::assertSame(['renamed.example.test', 'store.example.test'], array_map(
            static fn (array $entry): string => $entry['domain']['name'],
            $usage['domains']
        ));
        self::assertSame(['renamed.example.test', 'store.example.test'], $usage['subscriptions'][0]['archived_domains']);
    }

    public function testARemovedDomainIsNotFoundAndItsArchiveIsHeld(): void
    {
        $fake = FakeRelicalPlesk::sampleServer();
        $fake->removeDomain(self::SHOP);
        self::assertSame(
            ['ok' => false, 'error' => ['code' => 'not_found', 'message' => 'subscription 17 has no domain with id 23']],
            self::call($fake, 'archive-get', ['subscription_id' => '17', 'domain_id' => '23'])
        );
        $fake->coreRun('2026-11-07T03:00:00Z');
        $usage = self::call($fake, 'usage', ['subscription_id' => '17']);
        self::assertSame(['example.test'], array_map(static fn (array $e): string => $e['domain']['name'], $usage['domains']));
        self::assertSame('a5d07c3e9b1f24861', $usage['held_archives'][0]['archive']);
        self::assertSame('off', $usage['held_archives'][0]['held_reason']);
        self::assertSame('2027-11-07T03:00:00Z', $usage['held_archives'][0]['purge_due']);

        $fake->removeSubscription('17');
        self::assertSame(
            ['ok' => false, 'error' => ['code' => 'not_found', 'message' => 'no subscription with id 17']],
            self::call($fake, 'subscription-get', ['subscription_id' => '17'])
        );
    }

    public function testAMoveToAnotherAccountHoldsTheArchiveForTheNewOwner(): void
    {
        $fake = FakeRelicalPlesk::sampleServer();
        $fake->addAccount('9', 'cust9');
        $fake->addSubscription('50', 'other.example.test', '9', self::OTHER_MAIN);
        $fake->setPlanItem('50', true);
        $fake->moveDomain(self::SHOP, '50');
        $fake->setAdminSwitch(self::SHOP, 'on');
        $fake->coreRun('2026-11-07T03:00:00Z');
        $usage = self::call($fake, 'usage', []);
        $held = array_column($usage['held_archives'], 'held_reason', 'archive');
        self::assertSame('owner-changed', $held['a5d07c3e9b1f24861']);
        self::assertNotContains(self::SHOP, array_map(static fn (array $e): string => $e['domain']['guid'], $usage['domains']));
    }

    public function testTheHeldArchiveOfAnEarlierDomainOfTheSameNameIsNotNamed(): void
    {
        $fake = FakeRelicalPlesk::sampleServer();
        $answer = self::call($fake, 'archive-get', ['subscription_id' => '41', 'domain_id' => '41']);
        self::assertNull($answer['held_archive']);
        $usage = self::call($fake, 'usage', []);
        self::assertSame('a1b2c3d4e5f607189', $usage['held_archives'][0]['archive']);
    }

    public function testUsageFiltersHeldArchivesByTheirLastSubscription(): void
    {
        $fake = FakeRelicalPlesk::sampleServer();
        $fake->addSubscription('9', 'nine.example.test', '7', '9f0a1b2c-3d4e-4f5a-8b6c-7d8e9f0a1b2d');
        $nine = self::call($fake, 'usage', ['subscription_id' => '9']);
        self::assertSame([], $nine['domains']);
        self::assertSame(['a1b2c3d4e5f607189'], array_column($nine['held_archives'], 'archive'));
        $seventeen = self::call($fake, 'usage', ['subscription_name' => 'example.test']);
        self::assertSame([], $seventeen['held_archives']);
        self::assertSame(['17'], array_column($seventeen['subscriptions'], 'id'));
    }

    public function testSizesSetOnTheCoreReachTheUsageDocument(): void
    {
        $fake = FakeRelicalPlesk::sampleServer();
        $fake->setSizes(self::MAIN, 170000000000, 150000000000, '2026-11-07T03:41:00Z');
        $usage = self::call($fake, 'usage', ['subscription_id' => '17', 'domain_id' => '17']);
        $archive = $usage['domains'][0]['archive'];
        self::assertSame(
            [170000000000, '2026-11-07T03:41:00Z', 150000000000, '2026-11-07T03:41:00Z', 150000000000],
            [$archive['archived_bytes'], $archive['archived_bytes_measured_at'], $archive['stored_bytes'], $archive['stored_bytes_measured_at'], $archive['bytes_at_provider']]
        );
    }

    /** @return iterable<string, array{string, array<string, string>, string}> */
    public static function badRequests(): iterable
    {
        yield 'an unknown field' => ['archive-get', ['subscription_id' => '17', 'domain_id' => '17', 'colour' => 'red'], 'unknown field colour'];
        yield 'a field the operation does not take' => ['info', ['request_id' => 'r-1'], 'info does not take request_id'];
        yield 'a domain on subscription-get' => ['subscription-get', ['subscription_id' => '17', 'domain_id' => '17'], 'subscription-get does not take domain_id'];
        yield 'a malformed id' => ['archive-get', ['subscription_id' => '017', 'domain_id' => '17'], 'subscription_id is malformed'];
        yield 'a malformed request id' => ['archive-enable', ['subscription_id' => '17', 'domain_id' => '17', 'request_id' => '-r'], 'request_id is malformed'];
        yield 'a malformed name' => ['archive-get', ['subscription_name' => 'Example Test', 'domain_id' => '17'], 'subscription_name is malformed'];
        yield 'no subscription' => ['archive-get', ['domain_id' => '17'], 'subscription_id or subscription_name is required'];
        yield 'a usage domain without its subscription' => ['usage', ['domain_id' => '17'], 'domain_id or domain_name needs subscription_id or subscription_name'];
    }

    /**
     * A value ending in a new line is refused like Plesk's own field check
     * (PCRE "$" without D would let it through). The client never builds
     * such a packet, so this one is written by hand.
     */
    public function testAValueWithATrailingNewLineIsABadRequest(): void
    {
        $fake = FakeRelicalPlesk::sampleServer();
        $packet = Envelope::request('archive-get', ['subscription_id' => '17', 'domain_id' => '17']);
        $packet = str_replace('<subscription_id>17<', "<subscription_id>17\n<", $packet, $replaced);
        self::assertSame(1, $replaced);

        $answer = self::post($fake, $packet, 'archive-get');

        self::assertSame('bad_request', $answer['error']['code'] ?? null);
        self::assertNull($fake->domainRecord(self::MAIN));
    }

    /** @param array<string, string> $fields */
    #[DataProvider('badRequests')]
    public function testABadRequestIsRefusedAndChangesNothing(string $operation, array $fields, string $message): void
    {
        $fake = FakeRelicalPlesk::sampleServer();
        self::assertSame(
            ['ok' => false, 'error' => ['code' => 'bad_request', 'message' => $message]],
            self::call($fake, $operation, $fields)
        );
        self::assertNull($fake->domainRecord(self::MAIN));
    }

    /**
     * What Plesk gives the hook (amendment A8): a nested or empty element is
     * an array and a non-ASCII value not UTF-8, both bad_request; a repeated
     * element arrives as its last value.
     */
    public function testTheHookSeesTheFieldsAsPleskPassesThem(): void
    {
        $fake = FakeRelicalPlesk::sampleServer();
        $packet = static fn (string $inner): string => '<packet><extension><call><relical><archive-get>' . $inner
            . '</archive-get></relical></call></extension></packet>';
        $bad = static fn (string $message): array => ['ok' => false, 'error' => ['code' => 'bad_request', 'message' => $message]];

        self::assertSame($bad('field domain_id is not a string'), self::post($fake, $packet('<subscription_id>17</subscription_id><domain_id><x>17</x></domain_id>'), 'archive-get'));
        self::assertSame($bad('field domain_id is not a string'), self::post($fake, $packet('<subscription_id>17</subscription_id><domain_id/>'), 'archive-get'));
        self::assertSame($bad('field domain_name is not printable ASCII'), self::post($fake, $packet('<subscription_id>17</subscription_id><domain_name>bücher.example.test</domain_name>'), 'archive-get'));

        $repeated = self::post($fake, $packet('<subscription_id>99</subscription_id><subscription_id>17</subscription_id><domain_id>23</domain_id>'), 'archive-get');
        self::assertSame('shop.example.test', $repeated['domain']['name']);
        $calls = $fake->calls();
        self::assertCount(4, $calls, 'every call that reached the hook is recorded');
        self::assertSame(['subscription_id' => '17', 'domain_id' => null], $calls[0]['fields'], 'a value that is not a string is recorded as null');
        self::assertSame(['subscription_id' => '17', 'domain_id' => '23'], $calls[3]['fields']);
    }

    public function testNotFoundAndNameMismatchNameWhatWasAsked(): void
    {
        $fake = FakeRelicalPlesk::sampleServer();
        $error = static fn (string $code, string $message): array => ['ok' => false, 'error' => ['code' => $code, 'message' => $message]];
        self::assertSame($error('not_found', 'no subscription named none.example.test'), self::call($fake, 'subscription-get', ['subscription_name' => 'none.example.test']));
        self::assertSame($error('not_found', 'subscription 17 has no domain with id 30'), self::call($fake, 'archive-get', ['subscription_id' => '17', 'domain_id' => '30']));
        self::assertSame($error('not_found', 'no domain with id 99'), self::call($fake, 'archive-get', ['subscription_id' => '17', 'domain_id' => '99', 'domain_name' => 'shop.example.test']));
        self::assertSame($error('name_mismatch', 'domain 23 is shop.example.test, not other.example.test'), self::call($fake, 'archive-get', ['subscription_id' => '17', 'domain_id' => '23', 'domain_name' => 'other.example.test']));
        $byName = self::call($fake, 'archive-get', ['subscription_name' => 'example.test', 'domain_name' => 'shop.example.test']);
        self::assertSame('23', $byName['domain']['id']);
    }

    public function testBusyChangesNothingAndTheCallAfterItSucceeds(): void
    {
        $fake = FakeRelicalPlesk::sampleServer();
        $fake->failNext(FakeRelicalPlesk::FAULT_BUSY, 2);
        $fields = ['subscription_id' => '17', 'domain_id' => '17'];
        $first = self::call($fake, 'archive-freeze', $fields);
        $second = self::call($fake, 'archive-freeze', $fields);
        self::assertSame(['busy', 'busy'], [$first['error']['code'], $second['error']['code']]);
        self::assertNull($fake->domainRecord(self::MAIN));
        $third = self::call($fake, 'archive-freeze', $fields);
        self::assertTrue($third['request']['changed']);
    }

    public function testBusyIsOnlyInjectedWhereTheSettingsLockIsTaken(): void
    {
        $fake = FakeRelicalPlesk::sampleServer();
        $fake->failNext(FakeRelicalPlesk::FAULT_BUSY);
        $this->expectException(\LogicException::class);
        self::call($fake, 'archive-get', ['subscription_id' => '17', 'domain_id' => '17']);
    }

    public function testAnInjectedInternalErrorIsAJsonError(): void
    {
        $fake = FakeRelicalPlesk::sampleServer();
        $fake->failNext(FakeRelicalPlesk::FAULT_INTERNAL);
        $failed = self::call($fake, 'info', []);
        self::assertSame(
            ['ok' => false, 'error' => ['code' => 'internal', 'message' => 'the request could not be completed']],
            $failed
        );
        $next = self::call($fake, 'info', []);
        self::assertTrue($next['ok']);
    }

    public function testAnUnreadableUsageDocumentFailsEveryReadOfTheCore(): void
    {
        $fake = FakeRelicalPlesk::sampleServer();
        $fake->setUsageReadable(false);
        $internal = ['ok' => false, 'error' => ['code' => 'internal', 'message' => 'the usage document could not be read']];
        self::assertSame($internal, self::call($fake, 'archive-get', ['subscription_id' => '17', 'domain_id' => '17']));
        self::assertSame($internal, self::call($fake, 'archive-enable', ['subscription_id' => '17', 'domain_id' => '17']));
        self::assertNull($fake->domainRecord(self::MAIN), 'nothing is written when the answer cannot be given');
        self::assertTrue(self::call($fake, 'subscription-get', ['subscription_id' => '17'])['ok']);
    }

    public function testACustomerKeyIsRefusedByTheHookWith1006(): void
    {
        $fake = FakeRelicalPlesk::sampleServer();
        $fake->addKey('example-customer-key', FakeRelicalPlesk::KEY_CUSTOMER);
        try {
            self::call($fake, 'info', [], Credentials::create('panel.example.test', 'example-customer-key'));
            self::fail('a customer key was answered');
        } catch (PermissionDeniedException $e) {
            self::assertSame([1006, 'Permission denied'], [$e->pleskCode(), $e->pleskText()]);
        }
    }

    /** @return iterable<string, array{string|null, int}> */
    public static function refusedKeys(): iterable
    {
        yield 'a key bound to another address' => [FakeRelicalPlesk::KEY_OTHER_ADDRESS, 11003];
        yield 'a key Plesk does not know' => [null, 1001];
    }

    #[DataProvider('refusedKeys')]
    public function testPleskRefusesAKeyBeforeTheHook(?string $role, int $code): void
    {
        $fake = FakeRelicalPlesk::sampleServer();
        if ($role !== null) {
            $fake->addKey('example-refused-key', $role);
        }
        try {
            self::call($fake, 'info', [], Credentials::create('panel.example.test', 'example-refused-key'));
            self::fail('the key was answered');
        } catch (PleskErrorException $e) {
            self::assertNotInstanceOf(PermissionDeniedException::class, $e);
            self::assertSame($code, $e->pleskCode());
        }
        self::assertSame([], $fake->calls(), 'the hook never ran');
    }

    public function testAnInjected1006ReachesTheCaller(): void
    {
        $fake = FakeRelicalPlesk::sampleServer();
        $fake->failNext(FakeRelicalPlesk::FAULT_PERMISSION_DENIED);
        $this->expectException(PermissionDeniedException::class);
        self::call($fake, 'info', []);
    }

    /** @return iterable<string, array{string, class-string<\Throwable>}> */
    public static function transportFaults(): iterable
    {
        yield 'a timeout' => [FakeRelicalPlesk::FAULT_TIMEOUT, TransportException::class];
        yield 'an oversize answer' => [FakeRelicalPlesk::FAULT_OVERSIZE, ResponseTooLargeException::class];
        yield 'a malformed answer' => [FakeRelicalPlesk::FAULT_MALFORMED, MalformedResponseException::class];
        yield 'an answer that is not JSON' => [FakeRelicalPlesk::FAULT_NOT_JSON, MalformedResponseException::class];
    }

    /** @param class-string<\Throwable> $exception */
    #[DataProvider('transportFaults')]
    public function testAnInjectedFaultFailsOneCallOnly(string $fault, string $exception): void
    {
        $fake = FakeRelicalPlesk::sampleServer();
        $fake->failNext($fault);
        try {
            self::call($fake, 'archive-enable', ['subscription_id' => '17', 'domain_id' => '17']);
            self::fail('the fault did not happen');
        } catch (\Throwable $e) {
            self::assertInstanceOf($exception, $e);
        }
        self::assertTrue(self::call($fake, 'info', [])['ok']);
    }

    public function testAnAnswerLostAfterTheChangeLeavesTheChangeMade(): void
    {
        $fake = FakeRelicalPlesk::sampleServer();
        $fake->failNext(FakeRelicalPlesk::FAULT_TIMEOUT_AFTER_CHANGE);
        $fields = ['subscription_id' => '17', 'domain_id' => '17'];
        try {
            self::call($fake, 'archive-freeze', $fields);
            self::fail('the answer was not lost');
        } catch (TransportException) {
        }
        self::assertTrue($fake->domainRecord(self::MAIN)['api_frozen'] ?? false);
        self::assertFalse(self::call($fake, 'archive-freeze', $fields)['request']['changed'], 'the retry finds it done');
    }

    public function testEveryCallIsRecordedWithItsFields(): void
    {
        $fake = FakeRelicalPlesk::sampleServer();
        self::call($fake, 'info', []);
        self::call($fake, 'usage', ['subscription_id' => '17']);
        self::assertSame([
            ['operation' => 'info', 'fields' => []],
            ['operation' => 'usage', 'fields' => ['subscription_id' => '17']],
        ], $fake->calls());
    }

    public function testAnOperationTheContractDoesNotHaveIsAFailureOfTheTest(): void
    {
        $fake = FakeRelicalPlesk::sampleServer();
        $this->expectException(\LogicException::class);
        self::call($fake, 'archive-delete', ['subscription_id' => '17', 'domain_id' => '17']);
    }

    public function testCoreStateTheContractDoesNotDefineIsAFailureOfTheTest(): void
    {
        $fake = FakeRelicalPlesk::sampleServer();
        $this->expectException(\LogicException::class);
        self::call($fake, 'archive-get', ['subscription_id' => '34', 'domain_id' => '34']);
    }

    /** @return iterable<string, array{list<string>, string, bool}> */
    public static function controlCallsOnARecordOfAnotherAccount(): iterable
    {
        yield 'a freeze' => [['archive-freeze'], 'none', true];
        yield 'an unfreeze after a freeze' => [['archive-freeze', 'archive-unfreeze'], 'none', false];
        yield 'an end' => [['archive-end'], 'ended', false];
    }

    /**
     * Contract 4.6 and 7b.2: the old owner's switches (here the
     * administrator's on and the api on and frozen of shop.example.test)
     * never come to apply to the new owner through a control call.
     *
     * @param list<string> $operations
     */
    #[DataProvider('controlCallsOnARecordOfAnotherAccount')]
    public function testAControlCallOnARecordOfAnotherAccountNeverTurnsArchivingOn(array $operations, string $api, bool $apiFrozen): void
    {
        $fake = FakeRelicalPlesk::sampleServer();
        $fake->setAdminSwitch(self::SHOP, 'on');
        $fake->setClientMayDomainOff('17', true);
        $fake->setClientOff(self::SHOP, true);
        $fake->addAccount('9', 'cust9');
        $fake->addSubscription('50', 'other.example.test', '9', self::OTHER_MAIN);
        $fake->moveDomain(self::SHOP, '50');
        $fields = ['subscription_id' => '50', 'domain_id' => '23', 'request_id' => 'billing-90-x'];
        self::assertFalse(self::call($fake, 'archive-get', $fields)['archive']['on']);

        $answer = [];
        foreach ($operations as $operation) {
            $answer = self::call($fake, $operation, $fields);
            self::assertTrue($answer['request']['changed'], $operation);
        }
        self::assertSame([false, 'off', [], []], [
            $answer['archive']['on'], $answer['archive']['state'], $answer['archive']['enabled_by'], $answer['archive']['frozen_by'],
        ]);
        self::assertSame(
            ['plan_item' => false, 'admin_switch' => 'auto', 'client_off' => false, 'api' => $api, 'api_frozen' => $apiFrozen, 'admin_frozen' => false],
            $answer['archive']['sources']
        );
        self::assertFalse($answer['overridden']);
        $record = $fake->domainRecord(self::SHOP);
        self::assertNotNull($record);
        self::assertSame(['9', 'auto', false, $api, $apiFrozen], [$record['account_id'], $record['admin'], $record['client_off'], $record['api'], $record['api_frozen']]);

        $fake->coreRun('2026-11-07T03:00:00Z');
        $usage = self::call($fake, 'usage', []);
        self::assertNotContains(self::SHOP, array_map(static fn (array $e): string => $e['domain']['guid'], $usage['domains']));
    }

    public function testUsageAfterAMoveWithinTheAccountAnswersForTheDomainWhereItIsNow(): void
    {
        $fake = FakeRelicalPlesk::sampleServer();
        $fake->addSubscription('40', 'second.example.test', '5', self::SECOND_MAIN);
        $fake->moveDomain(self::SHOP, '40');
        $fake->coreRun('2026-11-07T03:00:00Z');
        $all = ['subscription_id' => '17', 'subscription_name' => 'example.test', 'domain_id' => '23', 'domain_name' => 'shop.example.test'];

        $usage = self::call($fake, 'usage', $all);
        self::assertSame(['id' => '17', 'name' => 'example.test'], $usage['moved_from']);
        self::assertCount(1, $usage['domains']);
        self::assertSame(self::SHOP, $usage['domains'][0]['domain']['guid']);
        self::assertSame(['id' => '40', 'name' => 'second.example.test'], $usage['domains'][0]['subscription']);
        self::assertSame('a5d07c3e9b1f24861', $usage['domains'][0]['archive']['id'], 'the archive follows the domain');
        self::assertSame(1932735283, $usage['domains'][0]['archive']['stored_bytes']);
        self::assertSame(1932735283, $usage['domains'][0]['archive']['bytes_at_provider']);
        self::assertSame(['40'], array_column($usage['subscriptions'], 'id'));
        self::assertSame(['shop.example.test'], $usage['subscriptions'][0]['archived_domains']);
    }

    public function testBytesAtProviderFollowTheDestinationOwner(): void
    {
        $fake = FakeRelicalPlesk::sampleServer();
        $main = ['subscription_id' => '17', 'domain_id' => '17'];
        $fake->setDestinationOwner(self::MAIN, 'client');
        self::assertSame('client', self::call($fake, 'archive-get', $main)['archive']['destination_owner']);
        $fake->coreRun('2026-11-07T03:00:00Z');
        $archive = self::call($fake, 'usage', $main)['domains'][0]['archive'];
        self::assertSame(['client', 141733920768, 0], [$archive['destination_owner'], $archive['stored_bytes'], $archive['bytes_at_provider']]);

        $fake->setSizes(self::MAIN, 170000000000, 150000000000, '2026-11-07T03:41:00Z');
        $archive = self::call($fake, 'usage', $main)['domains'][0]['archive'];
        self::assertSame(['client', 150000000000, 0], [$archive['destination_owner'], $archive['stored_bytes'], $archive['bytes_at_provider']]);

        $fake->setDestinationOwner(self::MAIN, 'provider');
        $fake->coreRun('2026-11-08T03:00:00Z');
        $archive = self::call($fake, 'usage', $main)['domains'][0]['archive'];
        self::assertSame(['provider', 150000000000, 150000000000], [$archive['destination_owner'], $archive['stored_bytes'], $archive['bytes_at_provider']]);
    }

    public function testAHoldKeepsTheSizesAndUsesTheHoldPeriod(): void
    {
        $fake = FakeRelicalPlesk::sampleServer();
        $fake->setHoldDays(30);
        $fake->setSizes(self::SHOP, 2500000000, 2000000000, '2026-11-06T02:00:00Z');
        self::call($fake, 'archive-end', ['subscription_id' => '17', 'domain_id' => '23']);
        $fake->coreRun('2026-11-07T03:00:00Z');

        $held = self::call($fake, 'usage', ['subscription_id' => '17'])['held_archives'];
        self::assertSame([[
            'archive' => 'a5d07c3e9b1f24861',
            'last_domain' => ['id' => '23', 'name' => 'shop.example.test', 'guid' => self::SHOP],
            'last_subscription' => ['id' => '17', 'name' => 'example.test'],
            'last_account' => ['id' => '5', 'login' => 'cust1', 'type' => 'customer'],
            'state' => 'held', 'held_reason' => 'off', 'held_since' => '2026-11-07T03:00:00Z', 'purge_due' => '2026-12-07T03:00:00Z',
            'destination_owner' => 'provider', 'archived_bytes' => 2500000000, 'stored_bytes' => 2000000000, 'bytes_at_provider' => 2000000000,
        ]], $held);
        $answer = self::call($fake, 'archive-get', ['subscription_id' => '17', 'domain_id' => '23']);
        self::assertSame(['id' => 'a5d07c3e9b1f24861', 'held_since' => '2026-11-07T03:00:00Z', 'purge_due' => '2026-12-07T03:00:00Z'], $answer['held_archive']);
    }

    public function testAHoldOfAnArchiveAtTheClientsDestinationHoldsNothingAtTheProvider(): void
    {
        $fake = FakeRelicalPlesk::sampleServer();
        $fake->setDestinationOwner(self::SHOP, 'client');
        $fake->coreRun('2026-11-07T03:00:00Z');
        self::call($fake, 'archive-end', ['subscription_id' => '17', 'domain_id' => '23']);
        $fake->coreRun('2026-11-07T04:00:00Z');

        $held = self::call($fake, 'usage', ['subscription_id' => '17'])['held_archives'][0];
        self::assertSame(['client', 1932735283, 0], [$held['destination_owner'], $held['stored_bytes'], $held['bytes_at_provider']]);
    }

    public function testABlockedEntryIsKeptAcrossRuns(): void
    {
        $fake = FakeRelicalPlesk::sampleServer();
        $fake->coreRun('2026-11-07T03:00:00Z');
        $fake->coreRun('2026-11-07T04:00:00Z');
        $usage = self::call($fake, 'usage', ['subscription_id' => '34']);
        self::assertCount(1, $usage['domains']);
        self::assertSame('4d5e6f7a-8b9c-4d0e-9f1a-2b3c4d5e6f7a', $usage['domains'][0]['domain']['guid']);
        self::assertSame([null, 'blocked', 'duplicate-binding'], [
            $usage['domains'][0]['archive']['id'], $usage['domains'][0]['archive']['state'], $usage['domains'][0]['archive']['blocked_reason'],
        ]);
        self::assertSame(['twin.example.test'], $usage['subscriptions'][0]['archived_domains']);
    }

    public function testADomainWithoutMailGetsNoArchive(): void
    {
        $fake = FakeRelicalPlesk::sampleServer();
        $noMail = '7a8b9c0d-1e2f-4a3b-8c4d-5e6f7a8b9c0d';
        $withMail = '8b9c0d1e-2f3a-4b4c-9d5e-6f7a8b9c0d1e';
        $fake->addDomain('17', '24', 'nomail.example.test', $noMail, false);
        $fake->addDomain('17', '25', 'mail.example.test', $withMail, true);
        self::call($fake, 'archive-enable', ['subscription_id' => '17', 'domain_id' => '24']);
        self::call($fake, 'archive-enable', ['subscription_id' => '17', 'domain_id' => '25']);
        $fake->coreRun('2026-11-07T03:00:00Z');

        $guids = array_map(static fn (array $e): string => $e['domain']['guid'], self::call($fake, 'usage', ['subscription_id' => '17'])['domains']);
        self::assertContains($withMail, $guids);
        self::assertNotContains($noMail, $guids);
        $answer = self::call($fake, 'archive-get', ['subscription_id' => '17', 'domain_id' => '24']);
        self::assertTrue($answer['archive']['on']);
        self::assertNull($answer['archive']['archive_id']);
        self::assertNull($answer['archive']['core_state']);
    }

    public function testTheSwitchesAndFreezesOfAnArchiveFollowThePanelAtTheRun(): void
    {
        $fake = FakeRelicalPlesk::sampleServer();
        $main = ['subscription_id' => '17', 'domain_id' => '17'];
        $fake->setAdminSwitch(self::MAIN, 'on');
        $fake->setPanelStatus('17', 'suspended');
        $fake->coreRun('2026-11-07T03:00:00Z');
        $archive = self::call($fake, 'usage', $main)['domains'][0]['archive'];
        self::assertSame(['frozen', ['admin', 'plan'], ['panel'], '2026-11-07T03:00:00Z'], [
            $archive['state'], $archive['enabled_by'], $archive['frozen_by'], $archive['frozen_since'],
        ]);
    }

    public function testTheFreezeAndUnfreezeTimesAcrossRuns(): void
    {
        $fake = FakeRelicalPlesk::sampleServer();
        $main = ['subscription_id' => '17', 'domain_id' => '17'];
        self::call($fake, 'archive-freeze', $main);
        $fake->coreRun('2026-11-07T03:00:00Z');
        $fake->coreRun('2026-11-07T04:00:00Z');
        $archive = self::call($fake, 'usage', $main)['domains'][0]['archive'];
        self::assertSame(['frozen', ['api'], '2026-11-07T03:00:00Z'], [$archive['state'], $archive['frozen_by'], $archive['frozen_since']], 'a freeze keeps its first time');
        $answer = self::call($fake, 'archive-get', $main);
        self::assertSame(['frozen', '2026-11-07T03:00:00Z'], [$answer['archive']['core_state'], $answer['archive']['core_state_at']]);

        self::call($fake, 'archive-unfreeze', $main);
        $fake->coreRun('2026-11-07T05:00:00Z');
        $archive = self::call($fake, 'usage', $main)['domains'][0]['archive'];
        self::assertSame(['active', [], null], [$archive['state'], $archive['frozen_by'], $archive['frozen_since']]);
    }

    public function testAHeldArchiveDoesNotResumeForAnotherAccount(): void
    {
        $fake = FakeRelicalPlesk::sampleServer();
        self::call($fake, 'archive-end', ['subscription_id' => '17', 'domain_id' => '23']);
        $fake->coreRun('2026-11-07T03:00:00Z');
        $fake->addAccount('9', 'cust9');
        $fake->addSubscription('50', 'other.example.test', '9', self::OTHER_MAIN);
        $fake->moveDomain(self::SHOP, '50');
        self::assertTrue(self::call($fake, 'archive-enable', ['subscription_id' => '50', 'domain_id' => '23'])['archive']['on']);
        $fake->coreRun('2026-11-07T04:00:00Z');

        $usage = self::call($fake, 'usage', []);
        self::assertNotContains(self::SHOP, array_map(static fn (array $e): string => $e['domain']['guid'], $usage['domains']));
        self::assertContains('a5d07c3e9b1f24861', array_column($usage['held_archives'], 'archive'));
        self::assertSame(
            ['5', '17'],
            [$usage['held_archives'][1]['last_account']['id'], $usage['held_archives'][1]['last_subscription']['id']],
            'the held archive keeps the account it was held under'
        );
    }

    private function assertFixture(FakeRelicalPlesk $fake, string $name): void
    {
        $call = self::fixture(FakeRelicalPlesk::FIXTURES . '/api/' . $name . '.json');
        self::assertSame($call['response'], self::call($fake, $call['operation'], $call['request']), $name);
    }

    /**
     * @param array<string, string> $fields
     * @return array<string, mixed>
     */
    private static function call(FakeRelicalPlesk $fake, string $operation, array $fields, ?Credentials $credentials = null): array
    {
        return self::post($fake, Envelope::request($operation, $fields), $operation, $credentials);
    }

    /** @return array<string, mixed> */
    private static function post(FakeRelicalPlesk $fake, string $packet, string $operation, ?Credentials $credentials = null): array
    {
        $credentials ??= Credentials::create('panel.example.test', FakeRelicalPlesk::ADMIN_KEY);

        return Envelope::parseResponse($fake->post($credentials, $packet), $operation);
    }

    /** @return list<string> */
    private static function fixtureFiles(): array
    {
        $files = glob(FakeRelicalPlesk::FIXTURES . '/api/*.json');
        if ($files === false || $files === []) {
            throw new \RuntimeException('no contract fixtures under ' . FakeRelicalPlesk::FIXTURES . '/api');
        }

        return $files;
    }

    /** @return array{operation: string, request: array<string, string>, response: array<string, mixed>} */
    private static function fixture(string $file): array
    {
        $text = file_get_contents($file);
        self::assertIsString($text);
        $call = json_decode($text, true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($call);
        self::assertIsString($call['operation']);
        self::assertIsArray($call['request']);
        self::assertIsArray($call['response']);

        /** @var array{operation: string, request: array<string, string>, response: array<string, mixed>} $call */
        return $call;
    }
}
