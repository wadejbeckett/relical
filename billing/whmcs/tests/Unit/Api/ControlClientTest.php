<?php

// SPDX-License-Identifier: GPL-3.0-or-later

declare(strict_types=1);

namespace Relical\Whmcs\Tests\Unit\Api;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Relical\Whmcs\Tests\Stubs\ModuleCallLog;
use Relical\Whmcs\Tests\Support\FakeRelicalPlesk;
use WHMCS\Module\Server\Relical\Api\ControlClient;
use WHMCS\Module\Server\Relical\Api\Credentials;
use WHMCS\Module\Server\Relical\Api\Envelope;
use WHMCS\Module\Server\Relical\Api\Exception\CircuitOpenException;
use WHMCS\Module\Server\Relical\Api\Exception\ControlRefusedException;
use WHMCS\Module\Server\Relical\Api\Exception\InvalidRequestException;
use WHMCS\Module\Server\Relical\Api\Exception\MalformedResponseException;
use WHMCS\Module\Server\Relical\Api\Exception\PermissionDeniedException;
use WHMCS\Module\Server\Relical\Api\Exception\TransportException;
use WHMCS\Module\Server\Relical\Api\HttpTransportInterface;
use WHMCS\Module\Server\Relical\Api\Result\ArchiveStatus;
use WHMCS\Module\Server\Relical\Api\Result\Usage;
use WHMCS\Module\Server\Relical\Api\Target;
use WHMCS\Module\Server\Relical\Support\Factory;

/**
 * The control client against the fake Relical for Plesk (plan D7, level 3),
 * which answers from the shared contract fixtures: every fixture call made
 * through the client's typed methods, the busy retry, the module log, the
 * field patterns and the circuit breaker.
 *
 * Breakers live for the whole PHP process, so every client gets a server
 * name of its own.
 */
final class ControlClientTest extends TestCase
{
    private const API = FakeRelicalPlesk::FIXTURES . '/api';

    private const NOW = '2026-11-06T13:00:00Z';

    private const STAMP = '20261106130000';

    private const SHOP = '0a1b2c3d-4e5f-4a6b-8c7d-9e0f1a2b3c4d';

    private const MAIN = '6f1c2d3e-4b5a-4c6d-8e7f-9a0b1c2d3e4f';

    private const SECOND_MAIN = '1e2f3a4b-5c6d-4e7f-8a9b-0c1d2e3f4a5b';

    private const OTHER_MAIN = '2f3a4b5c-6d7e-4f8a-9b0c-1d2e3f4a5b6c';

    private static int $servers = 0;

    /** @var list<int> */
    private array $sleeps = [];

    protected function setUp(): void
    {
        ModuleCallLog::reset();
        $this->sleeps = [];
    }

    protected function tearDown(): void
    {
        Factory::$transportFactory = null;
    }

    private function client(HttpTransportInterface $transport, bool $verbose = false, string $key = FakeRelicalPlesk::ADMIN_KEY): ControlClient
    {
        $credentials = Credentials::create('c' . (++self::$servers) . '.control.example.test', $key);

        return new ControlClient(
            $credentials,
            $transport,
            $verbose,
            function (int $seconds): void {
                $this->sleeps[] = $seconds;
            },
            static fn (): \DateTimeImmutable => new \DateTimeImmutable(self::NOW),
        );
    }

    // ---- every fixture through the client -------------------------------

    /**
     * What happens on the sample server before each fixture's call, played
     * through the client where the scene is itself a control call (the
     * contract's timeline, as FakeRelicalPleskTest plays it).
     *
     * @return array<string, \Closure(FakeRelicalPlesk, ControlClient): void>
     */
    private static function scenes(): array
    {
        $nothing = static function (FakeRelicalPlesk $fake, ControlClient $client): void {
        };
        $enabled = static function (FakeRelicalPlesk $fake, ControlClient $client): void {
            $client->archiveEnable(Target::domain('17', null, '17', null), 54);
        };
        $held = static function (FakeRelicalPlesk $fake, ControlClient $client) use ($enabled): void {
            $enabled($fake, $client);
            $fake->setNow('2026-11-06T13:30:00Z');
            $client->archiveEnd(Target::domain('17', null, '17', null), 54);
            $fake->coreRun('2026-11-06T15:00:00Z');
            $fake->setNow('2026-11-06T15:10:00Z');
        };
        $moved = static function (FakeRelicalPlesk $fake, ControlClient $client): void {
            $fake->addSubscription('40', 'second.example.test', '5', self::SECOND_MAIN);
            $fake->moveDomain(self::SHOP, '40');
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
            'archive-get-moved-from' => $moved,
            'archive-get-moved' => static function (FakeRelicalPlesk $fake, ControlClient $client) use ($moved): void {
                $moved($fake, $client);
                $fake->addAccount('9', 'cust9');
                $fake->addSubscription('50', 'other.example.test', '9', self::OTHER_MAIN);
                $fake->moveDomain(self::SHOP, '50');
            },
            'error-not-found' => $nothing,
            'error-name-mismatch' => $nothing,
            'error-internal' => static function (FakeRelicalPlesk $fake, ControlClient $client): void {
                $fake->setUsageReadable(false);
            },
            'usage' => $nothing,
            'usage-subscription' => $nothing,
            'usage-domain' => $nothing,
        ];
    }

    /**
     * Fixtures the replay leaves to a test of their own: the client never
     * sends error-bad-request's request (a missing domain is refused before
     * sending), and error-busy is retried once.
     */
    private const OWN_TESTS = [
        'error-bad-request' => 'testAFieldOrPairTheOperationRefusesIsNeverSent',
        'error-busy' => 'testBusyIsRetriedOnceAfterTwoSeconds',
    ];

    /** @return list<string> */
    private static function fixtureFiles(): array
    {
        $files = glob(self::API . '/*.json');
        self::assertIsArray($files);
        self::assertNotSame([], $files);

        return $files;
    }

    /** @return array{operation: string, request: array<string, string>, response: array<string, mixed>} */
    private static function fixture(string $name): array
    {
        $text = file_get_contents(self::API . '/' . $name . '.json');
        self::assertIsString($text);
        $fixture = json_decode($text, true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($fixture);

        /** @var array{operation: string, request: array<string, string>, response: array<string, mixed>} $fixture */
        return $fixture;
    }

    public function testEveryFixtureIsCallableThroughTheClient(): void
    {
        $names = array_map(static fn (string $file): string => basename($file, '.json'), self::fixtureFiles());
        $covered = array_merge(array_keys(self::scenes()), array_keys(self::OWN_TESTS));
        sort($names);
        sort($covered);
        self::assertSame($names, $covered);
        foreach (self::OWN_TESTS as $test) {
            self::assertTrue(method_exists($this, $test), $test);
        }
    }

    /** @return iterable<string, array{string}> */
    public static function replayed(): iterable
    {
        foreach (array_keys(self::scenes()) as $name) {
            yield $name => [$name];
        }
    }

    /**
     * The fixture's request, made through the typed method of its
     * operation, reaches the hook with the fixture's fields (the request id
     * of plan 4.3 in place of the fixture's), and the answer the client
     * read and logged is the fixture's response.
     */
    #[DataProvider('replayed')]
    public function testEveryFixtureCallMadeThroughTheClientGetsItsFixtureAnswer(string $name): void
    {
        $fixture = self::fixture($name);
        $fake = FakeRelicalPlesk::sampleServer();
        $client = $this->client($fake, true);
        self::scenes()[$name]($fake, $client);
        $before = count($fake->calls());
        ModuleCallLog::reset();

        $request = $fixture['request'];
        $addonId = null;
        $expectedFields = $request;
        if (isset($request['request_id'])) {
            self::assertSame(1, preg_match('/^billing-([0-9]+)-/', $request['request_id'], $m));
            $addonId = (int) $m[1];
            $expectedFields['request_id'] = 'whmcs-' . $addonId . '-' . $fixture['operation'] . '-' . self::STAMP;
        }
        $target = Target::domain(
            $request['subscription_id'] ?? null,
            $request['subscription_name'] ?? null,
            $request['domain_id'] ?? null,
            $request['domain_name'] ?? null,
        );

        $refusal = null;
        try {
            $result = match ($fixture['operation']) {
                'info' => $client->info(),
                'subscription-get' => $client->subscriptionGet($target, $addonId),
                'archive-get' => $client->archiveGet($target, $addonId),
                'archive-enable' => $client->archiveEnable($target, (int) $addonId),
                'archive-freeze' => $client->archiveFreeze($target, (int) $addonId),
                'archive-unfreeze' => $client->archiveUnfreeze($target, (int) $addonId),
                'archive-end' => $client->archiveEnd($target, (int) $addonId),
                'usage' => $client->usage($target->namesSubscription() ? $target : null, $addonId),
                default => throw new \LogicException('no client method for ' . $fixture['operation']),
            };
        } catch (ControlRefusedException $e) {
            $refusal = $e;
            $result = null;
        }

        $calls = array_slice($fake->calls(), $before);
        self::assertCount(1, $calls, 'one call, no retry');
        self::assertSame($fixture['operation'], $calls[0]['operation']);
        self::assertSame($expectedFields, $calls[0]['fields']);
        self::assertSame([], $this->sleeps);

        $expected = $fixture['response'];
        if (isset($expectedFields['request_id']) && is_array($expected['request'] ?? null)) {
            $expected['request']['request_id'] = $expectedFields['request_id'];
        }
        $entries = ModuleCallLog::entries();
        self::assertCount(1, $entries);
        self::assertSame('relical', $entries[0]['module']);
        self::assertSame($fixture['operation'], $entries[0]['action']);
        self::assertSame($expected, $entries[0]['processed']);

        if ($expected['ok'] === false) {
            self::assertNotNull($refusal);
            self::assertIsArray($expected['error']);
            self::assertSame($expected['error']['code'], $refusal->errorCode());
            self::assertSame($expected['error']['message'], $refusal->errorMessage());
            self::assertSame($fixture['operation'], $refusal->operation());

            return;
        }
        self::assertNull($refusal);
        if ($result instanceof ArchiveStatus) {
            self::assertSame($expected, $result->raw());
        }
    }

    // ---- the typed answers --------------------------------------------

    public function testInfoIsTyped(): void
    {
        $info = $this->client(FakeRelicalPlesk::sampleServer())->info();
        $fixture = self::fixture('info')['response'];

        self::assertSame($fixture['api_version'], $info->apiVersion);
        self::assertSame('0.3.0-1', $info->extensionVersion);
        self::assertSame('host.example.test', $info->serverId);
        self::assertSame(ControlClient::OPERATIONS, $info->operations);
        self::assertSame([], $info->missingOperations(ControlClient::OPERATIONS));
        self::assertSame(['archive', 'backup'], $info->functions);
        self::assertSame('relical-mail', $info->planItem);
    }

    public function testSubscriptionGetIsTyped(): void
    {
        $subscription = $this->client(FakeRelicalPlesk::sampleServer())->subscriptionGet(Target::subscription(null, 'example.test'));

        self::assertSame('17', $subscription->id);
        self::assertSame('example.test', $subscription->name);
        self::assertSame('active', $subscription->panelStatus);
        self::assertSame(['5', 'cust1', 'customer'], [$subscription->account->id, $subscription->account->login, $subscription->account->type]);
        self::assertCount(2, $subscription->domains);
        $shop = $subscription->domainByGuid(self::SHOP);
        self::assertNotNull($shop);
        self::assertSame(['23', 'shop.example.test', false, true, 'frozen'], [$shop->domain->id, $shop->domain->name, $shop->main, $shop->mail, $shop->archive]);
        self::assertSame($shop, $subscription->domainByName('shop.example.test'));
        self::assertTrue($subscription->domainByGuid(self::MAIN)?->main);
        self::assertNull($subscription->domainByGuid('no-such-guid'));
    }

    public function testArchiveGetIsTyped(): void
    {
        $status = $this->client(FakeRelicalPlesk::sampleServer())->archiveGet(Target::domain('17', 'example.test', '23', 'shop.example.test'));

        self::assertSame('archive-get', $status->operation);
        self::assertSame(['17', 'example.test', 'active'], [$status->subscription->id, $status->subscription->name, $status->panelStatus]);
        self::assertSame(['23', 'shop.example.test', self::SHOP], [$status->domain->id, $status->domain->name, $status->domain->guid]);
        self::assertTrue($status->on);
        self::assertSame('frozen', $status->state);
        self::assertSame(['api'], $status->enabledBy);
        self::assertSame(['api'], $status->frozenBy);
        self::assertSame('on', $status->sources->api);
        self::assertTrue($status->sources->apiFrozen);
        self::assertSame('auto', $status->sources->adminSwitch);
        self::assertSame('provider', $status->destinationOwner);
        self::assertSame('a5d07c3e9b1f24861', $status->archiveId);
        self::assertSame('frozen', $status->coreState);
        self::assertSame('2026-11-05T09:00:00Z', $status->frozenSince);
        self::assertNull($status->heldArchive);
        self::assertFalse($status->isHeld());
        self::assertNull($status->requestId);
        self::assertFalse($status->changed);
        self::assertFalse($status->overridden);
        self::assertNull($status->movedFrom);
    }

    public function testControlCallsCarryChangedOverriddenHeldAndMovedFrom(): void
    {
        $fake = FakeRelicalPlesk::sampleServer();
        $client = $this->client($fake);
        $main = Target::domain('17', 'example.test', '17', 'example.test');

        $enabled = $client->archiveEnable($main, 54);
        self::assertTrue($enabled->changed);
        self::assertSame('whmcs-54-archive-enable-' . self::STAMP, $enabled->requestId);
        self::assertFalse($client->archiveEnable($main, 54)->changed, 'idempotent by state');

        self::assertTrue($client->archiveFreeze($main, 54)->changed);
        self::assertSame(['api'], $client->archiveGet($main)->frozenBy);
        self::assertTrue($client->archiveUnfreeze($main, 54)->changed);

        $overridden = $client->archiveEnd(Target::domain('31', null, '31', null), 56);
        self::assertTrue($overridden->overridden);

        $ended = $client->archiveEnd($main, 54);
        self::assertTrue($ended->changed);
        $fake->coreRun('2026-11-06T15:00:00Z');
        $held = $client->archiveGet($main);
        self::assertTrue($held->isHeld());
        self::assertSame('held', $held->coreState);
        self::assertNotNull($held->heldArchive);
        self::assertSame('a3f9c2e17b4d5a608', $held->heldArchive->id);
        self::assertSame('2026-11-06T15:00:00Z', $held->heldArchive->heldSince);

        $resumed = $client->archiveEnable($main, 57);
        self::assertSame('active', $resumed->state);
        self::assertSame('held', $resumed->coreState);

        $fake->addSubscription('40', 'second.example.test', '5', self::SECOND_MAIN);
        $fake->moveDomain(self::SHOP, '40');
        $moved = $client->archiveFreeze(Target::domain('17', 'example.test', '23', 'shop.example.test'), 55);
        self::assertNotNull($moved->movedFrom);
        self::assertSame('17', $moved->movedFrom->id);
        self::assertSame('example.test', $moved->movedFrom->name);
        self::assertSame('40', $moved->subscription->id);
    }

    public function testUsageIsTypedForTheServerASubscriptionAndADomain(): void
    {
        $client = $this->client(FakeRelicalPlesk::sampleServer());

        $all = $client->usage();
        self::assertSame('2026-11-06T04:00:00Z', $all->generated);
        self::assertSame('host.example.test', $all->serverId);
        self::assertCount(5, $all->domains);
        self::assertCount(1, $all->heldArchives);
        self::assertCount(5, $all->subscriptions);
        $main = $all->domainByGuid(self::MAIN);
        self::assertNotNull($main);
        self::assertSame('a3f9c2e17b4d5a608', $main->archiveId);
        self::assertSame(141733920768, $main->storedBytes);
        self::assertSame(165000000000, $main->archivedBytes);
        self::assertSame(141733920768, $main->bytesAtProvider);
        self::assertSame('2026-11-06T03:41:12Z', $main->storedBytesMeasuredAt);
        self::assertSame(['17', 'example.test'], [$main->subscription->id, $main->subscription->name]);
        self::assertSame('5', $main->account->id);
        $blocked = $all->domainByGuid('4d5e6f7a-8b9c-4d0e-9f1a-2b3c4d5e6f7a');
        self::assertNotNull($blocked);
        self::assertSame('blocked', $blocked->state);
        self::assertNull($blocked->archiveId);
        self::assertSame('duplicate-binding', $blocked->blockedReason);
        $held = $all->heldForGuid('9f0a1b2c-3d4e-4f5a-8b6c-7d8e9f0a1b2c');
        self::assertCount(1, $held);
        self::assertSame('a1b2c3d4e5f607189', $held[0]->archiveId);
        self::assertSame('off', $held[0]->heldReason);
        self::assertSame(1073741824, $held[0]->storedBytes);
        self::assertSame([], $all->heldForGuid(self::MAIN));

        $subscription = $client->usage(Target::subscription('17'), 54);
        self::assertSame([self::MAIN, self::SHOP], array_map(static fn ($e): string => $e->domain->guid, $subscription->domains));

        $domain = $client->usage(Target::domain('17', null, '23', null), 54);
        self::assertSame([self::SHOP], array_map(static fn ($e): string => $e->domain->guid, $domain->domains));
        self::assertSame(1932735283, $domain->domains[0]->storedBytes);
    }

    // ---- request ids and fields ---------------------------------------

    public function testRequestIdsFollowPlan43AndAreSentOnlyWithAnAddon(): void
    {
        $fake = FakeRelicalPlesk::sampleServer();
        $client = $this->client($fake);

        $client->info();
        $client->subscriptionGet(Target::subscription('17'));
        $client->subscriptionGet(Target::subscription('17'), 54);
        $client->archiveFreeze(Target::domain('17', 'example.test', '17', 'example.test'), 54);
        $client->usage();

        $calls = $fake->calls();
        self::assertSame([], $calls[0]['fields']);
        self::assertSame(['subscription_id' => '17'], $calls[1]['fields']);
        self::assertSame(['subscription_id' => '17', 'request_id' => 'whmcs-54-subscription-get-' . self::STAMP], $calls[2]['fields']);
        self::assertSame([
            'subscription_id' => '17', 'subscription_name' => 'example.test', 'domain_id' => '17', 'domain_name' => 'example.test',
            'request_id' => 'whmcs-54-archive-freeze-' . self::STAMP,
        ], $calls[3]['fields']);
        self::assertSame([], $calls[4]['fields']);
        self::assertMatchesRegularExpression('/^[A-Za-z0-9][A-Za-z0-9._:-]{0,127}$/', $client->requestId(PHP_INT_MAX, 'archive-unfreeze'));
    }

    public function testTheRequestIdIsInUtc(): void
    {
        $client = new ControlClient(
            Credentials::create('utc.control.example.test', FakeRelicalPlesk::ADMIN_KEY),
            FakeRelicalPlesk::sampleServer(),
            false,
            static function (int $seconds): void {
            },
            static fn (): \DateTimeImmutable => new \DateTimeImmutable('2026-11-06T15:00:00+02:00'),
        );

        self::assertSame('whmcs-7-archive-end-' . self::STAMP, $client->requestId(7, 'archive-end'));
    }

    /** @return iterable<string, array{\Closure(ControlClient): mixed}> */
    public static function refusedBeforeSending(): iterable
    {
        $domain = static fn (?string $sid, ?string $sname, ?string $did, ?string $dname): Target => Target::domain($sid, $sname, $did, $dname);
        yield 'subscription id zero' => [static fn (ControlClient $c): mixed => $c->subscriptionGet(Target::subscription('0'))];
        yield 'subscription id with a leading zero' => [static fn (ControlClient $c): mixed => $c->subscriptionGet(Target::subscription('017'))];
        yield 'subscription id not a number' => [static fn (ControlClient $c): mixed => $c->subscriptionGet(Target::subscription('17 '))];
        yield 'subscription id too long' => [static fn (ControlClient $c): mixed => $c->subscriptionGet(Target::subscription('12345678901'))];
        yield 'subscription id empty' => [static fn (ControlClient $c): mixed => $c->subscriptionGet(Target::subscription(''))];
        yield 'subscription name upper case' => [static fn (ControlClient $c): mixed => $c->subscriptionGet(Target::subscription(null, 'Example.test'))];
        yield 'subscription name not punycode' => [static fn (ControlClient $c): mixed => $c->subscriptionGet(Target::subscription(null, "b\u{00fc}cher.example.test"))];
        yield 'subscription name with markup' => [static fn (ControlClient $c): mixed => $c->subscriptionGet(Target::subscription(null, 'example.test</subscription_name><domain_id>1'))];
        yield 'domain id negative' => [static fn (ControlClient $c): mixed => $c->archiveGet($domain('17', null, '-23', null))];
        yield 'domain name with a space' => [static fn (ControlClient $c): mixed => $c->archiveEnable($domain('17', null, null, 'shop example.test'), 54)];
        yield 'domain name with a trailing dot' => [static fn (ControlClient $c): mixed => $c->archiveFreeze($domain('17', null, null, 'shop.example.test.'), 54)];
        yield 'domain name too long' => [static fn (ControlClient $c): mixed => $c->archiveEnd($domain('17', null, null, str_repeat('a.', 127) . 'test'), 54)];
        yield 'addon id zero' => [static fn (ControlClient $c): mixed => $c->archiveEnable($domain('17', null, '17', null), 0)];
        yield 'addon id negative' => [static fn (ControlClient $c): mixed => $c->archiveUnfreeze($domain('17', null, '17', null), -54)];
        yield 'subscription id with a trailing new line' => [static fn (ControlClient $c): mixed => $c->subscriptionGet(Target::subscription("17\n"))];
        yield 'subscription name with a trailing new line' => [static fn (ControlClient $c): mixed => $c->subscriptionGet(Target::subscription(null, "example.test\n"))];
        yield 'domain id with a trailing new line' => [static fn (ControlClient $c): mixed => $c->archiveGet($domain('17', null, "23\n", null))];
        yield 'domain name with a trailing new line' => [static fn (ControlClient $c): mixed => $c->archiveEnd($domain('17', null, null, "shop.example.test\n"), 54)];
    }

    /** @param \Closure(ControlClient): mixed $call */
    #[DataProvider('refusedBeforeSending')]
    public function testAFieldFailingItsPatternIsNeverSent(\Closure $call): void
    {
        $fake = FakeRelicalPlesk::sampleServer();

        try {
            $call($this->client($fake));
            self::fail('the request was not refused');
        } catch (InvalidRequestException $e) {
            self::assertStringNotContainsString(FakeRelicalPlesk::ADMIN_KEY, $e->getMessage());
        }
        self::assertSame([], $fake->calls());
        self::assertSame([], ModuleCallLog::entries());
    }

    public function testAFieldOrPairTheOperationRefusesIsNeverSent(): void
    {
        $fake = FakeRelicalPlesk::sampleServer();
        $client = $this->client($fake);
        $bad = self::fixture('error-bad-request');
        self::assertSame('archive-enable', $bad['operation']);
        $refused = [
            'archive-enable without a domain (error-bad-request)' => static fn (): mixed => $client->archiveEnable(Target::subscription($bad['request']['subscription_id']), 54),
            'archive-get without a domain' => static fn (): mixed => $client->archiveGet(Target::subscription('17')),
            'archive-get without a subscription' => static fn (): mixed => $client->archiveGet(Target::domain(null, null, '23', null)),
            'subscription-get with a domain' => static fn (): mixed => $client->subscriptionGet(Target::domain('17', null, '23', null)),
            'subscription-get without a subscription' => static fn (): mixed => $client->subscriptionGet(Target::subscription(null)),
            'usage with a domain only' => static fn (): mixed => $client->usage(Target::domain(null, null, '23', null)),
        ];
        foreach ($refused as $case => $call) {
            try {
                $call();
                self::fail($case . ' was sent');
            } catch (InvalidRequestException) {
            }
        }
        self::assertSame([], $fake->calls());
        self::assertSame([], ModuleCallLog::entries());
    }

    // ---- busy ----------------------------------------------------------

    public function testBusyIsRetriedOnceAfterTwoSeconds(): void
    {
        $busy = self::fixture('error-busy');
        $fake = FakeRelicalPlesk::sampleServer();
        $client = $this->client($fake);
        $client->archiveEnable(Target::domain('17', null, '17', null), 54);
        $before = count($fake->calls());
        $fake->failNext(FakeRelicalPlesk::FAULT_BUSY);
        ModuleCallLog::reset();

        $status = $client->archiveFreeze(Target::domain($busy['request']['subscription_id'], null, $busy['request']['domain_id'], null), 54);

        self::assertTrue($status->changed);
        self::assertSame(['api'], $status->frozenBy);
        self::assertSame([ControlClient::BUSY_RETRY_SECONDS], $this->sleeps);
        self::assertSame(2, ControlClient::BUSY_RETRY_SECONDS);
        $calls = array_slice($fake->calls(), $before);
        self::assertCount(2, $calls);
        self::assertSame($calls[0], $calls[1], 'the same request is sent again');
        $entries = ModuleCallLog::entries();
        self::assertCount(2, $entries);
        self::assertSame($busy['response'], $entries[0]['processed']);
    }

    public function testBusyTwiceIsAnError(): void
    {
        $fake = FakeRelicalPlesk::sampleServer();
        $client = $this->client($fake);
        $record = $fake->domainRecord(self::MAIN);
        $fake->failNext(FakeRelicalPlesk::FAULT_BUSY, 2);

        try {
            $client->archiveEnable(Target::domain('17', null, '17', null), 54);
            self::fail('busy twice was not an error');
        } catch (ControlRefusedException $e) {
            self::assertSame(ControlRefusedException::BUSY, $e->errorCode());
        }
        self::assertCount(2, $fake->calls());
        self::assertSame([2], $this->sleeps);
        self::assertSame($record, $fake->domainRecord(self::MAIN), 'nothing changed');
    }

    /** @return iterable<string, array{string, string}> */
    public static function finalRefusals(): iterable
    {
        yield 'not_found' => ['error-not-found', ControlRefusedException::NOT_FOUND];
        yield 'name_mismatch' => ['error-name-mismatch', ControlRefusedException::NAME_MISMATCH];
        yield 'moved' => ['archive-get-moved', ControlRefusedException::MOVED];
        yield 'internal' => ['error-internal', ControlRefusedException::INTERNAL];
    }

    #[DataProvider('finalRefusals')]
    public function testABusinessRefusalOtherThanBusyIsNeverRetried(string $name, string $code): void
    {
        $fixture = self::fixture($name);
        self::assertSame($code, $fixture['response']['error']['code'] ?? null);
        $fake = FakeRelicalPlesk::sampleServer();
        $client = $this->client($fake);
        self::scenes()[$name]($fake, $client);
        $before = count($fake->calls());
        $request = $fixture['request'];
        $target = Target::domain($request['subscription_id'] ?? null, $request['subscription_name'] ?? null, $request['domain_id'] ?? null, $request['domain_name'] ?? null);

        try {
            match ($fixture['operation']) {
                'subscription-get' => $client->subscriptionGet($target),
                'archive-get' => $client->archiveGet($target),
                'usage' => $client->usage(),
                default => throw new \LogicException('no case for ' . $fixture['operation']),
            };
            self::fail('no refusal');
        } catch (ControlRefusedException $e) {
            self::assertSame($code, $e->errorCode());
        }
        self::assertCount(1, array_slice($fake->calls(), $before));
        self::assertSame([], $this->sleeps);
    }

    public function testAControlCallThatIsRefusedInternallyIsNotRetried(): void
    {
        $fake = FakeRelicalPlesk::sampleServer();
        $client = $this->client($fake);
        $fake->failNext(FakeRelicalPlesk::FAULT_INTERNAL);

        try {
            $client->archiveEnd(Target::domain('17', null, '17', null), 54);
            self::fail('no refusal');
        } catch (ControlRefusedException $e) {
            self::assertSame(ControlRefusedException::INTERNAL, $e->errorCode());
        }
        self::assertCount(1, $fake->calls());
        self::assertSame([], $this->sleeps);
    }

    public function testAPermissionRefusalIsNotRetried(): void
    {
        $fake = FakeRelicalPlesk::sampleServer();
        $fake->addKey('example-customer-key', FakeRelicalPlesk::KEY_CUSTOMER);
        $client = $this->client($fake, false, 'example-customer-key');

        $this->expectException(PermissionDeniedException::class);
        try {
            $client->info();
        } finally {
            self::assertCount(1, $fake->calls());
            self::assertSame([], $this->sleeps);
            self::assertCount(1, ModuleCallLog::entries());
        }
    }

    // ---- the circuit breaker ------------------------------------------

    public function testATransportFailureIsNotRetriedAndAnOpenBreakerMeansNoCall(): void
    {
        $fake = FakeRelicalPlesk::sampleServer();
        $client = $this->client($fake);
        $fake->failNext(FakeRelicalPlesk::FAULT_TIMEOUT_AFTER_CHANGE);

        try {
            $client->archiveEnable(Target::domain('17', null, '23', null), 54);
            self::fail('no transport failure');
        } catch (TransportException $e) {
            self::assertNotInstanceOf(CircuitOpenException::class, $e);
        }
        self::assertCount(1, $fake->calls());
        self::assertCount(1, ModuleCallLog::entries());
        self::assertStringStartsWith('no answer: ', (string) ModuleCallLog::entries()[0]['response']);

        foreach ([
            static fn (): mixed => $client->info(),
            static fn (): mixed => $client->archiveGet(Target::domain('17', null, '23', null)),
            static fn (): mixed => $client->usage(),
        ] as $call) {
            try {
                $call();
                self::fail('a call was made through an open breaker');
            } catch (CircuitOpenException) {
            }
        }
        self::assertCount(1, $fake->calls(), 'no call through an open breaker');
        self::assertCount(1, ModuleCallLog::entries());
        self::assertSame([], $this->sleeps);
    }

    public function testTheBreakerIsSharedByEveryClientOfTheServer(): void
    {
        $fake = FakeRelicalPlesk::sampleServer();
        $credentials = Credentials::create('shared.control.example.test', FakeRelicalPlesk::ADMIN_KEY);
        $fake->failNext(FakeRelicalPlesk::FAULT_TIMEOUT);
        try {
            (new ControlClient($credentials, $fake))->info();
            self::fail('no transport failure');
        } catch (TransportException) {
        }

        $this->expectException(CircuitOpenException::class);
        (new ControlClient(Credentials::create('shared.control.example.test', FakeRelicalPlesk::ADMIN_KEY), $fake))->usage();
    }

    // ---- the module log -----------------------------------------------

    public function testTheModuleLogHoldsNoKey(): void
    {
        $fake = FakeRelicalPlesk::sampleServer();
        $client = $this->client($fake, true);
        $main = Target::domain('17', 'example.test', '17', 'example.test');
        $client->info();
        $client->subscriptionGet(Target::subscription('17'), 54);
        $client->archiveGet($main, 54);
        $client->archiveEnable($main, 54);
        $client->archiveFreeze($main, 54);
        $client->archiveUnfreeze($main, 54);
        $client->archiveEnd($main, 54);
        $client->usage();
        $fake->failNext(FakeRelicalPlesk::FAULT_PERMISSION_DENIED);
        try {
            $client->info();
        } catch (PermissionDeniedException) {
        }
        $fake->failNext(FakeRelicalPlesk::FAULT_TIMEOUT);
        try {
            $client->info();
        } catch (TransportException) {
        }

        $entries = ModuleCallLog::entries();
        self::assertSame(
            ['info', 'subscription-get', 'archive-get', 'archive-enable', 'archive-freeze', 'archive-unfreeze', 'archive-end', 'usage', 'info', 'info'],
            array_column($entries, 'action')
        );
        foreach ($entries as $i => $entry) {
            self::assertSame([FakeRelicalPlesk::ADMIN_KEY], $entry['replaceVars']);
            self::assertStringNotContainsString(FakeRelicalPlesk::ADMIN_KEY, print_r([$entry['request'], $entry['response'], $entry['processed']], true));
            self::assertStringNotContainsString(FakeRelicalPlesk::ADMIN_KEY, ModuleCallLog::masked($i));
            self::assertIsString($entry['request']);
            self::assertStringContainsString("KEY: ***\n", $entry['request']);
            self::assertStringContainsString('<packet><extension><call><relical><' . $entry['action'], $entry['request']);
        }
    }

    public function testAKeyEchoedInAnAnswerIsMaskedInTheLog(): void
    {
        $key = 'example-echoed-key';
        $echo = new class ($key) implements HttpTransportInterface {
            public function __construct(private readonly string $key)
            {
            }

            public function post(Credentials $credentials, string $packet): string
            {
                return Envelope::response('archive-get', json_encode(['ok' => false, 'error' => ['code' => 'internal', 'message' => 'saw ' . $this->key]], JSON_THROW_ON_ERROR));
            }
        };

        try {
            $this->client($echo, false, $key)->archiveGet(Target::domain('17', null, '17', null));
            self::fail('no refusal');
        } catch (ControlRefusedException) {
        }
        $entry = ModuleCallLog::entries()[0];
        self::assertStringNotContainsString($key, print_r([$entry['request'], $entry['response'], $entry['processed']], true));
        self::assertStringContainsString('saw ***', (string) $entry['response']);
    }

    public function testAFullUsageDocumentIsNeverInTheLogByDefault(): void
    {
        $fake = FakeRelicalPlesk::sampleServer();
        $client = $this->client($fake);

        $usage = $client->usage();
        $client->usage(Target::subscription('17'), 54);

        $entries = ModuleCallLog::entries();
        self::assertCount(2, $entries);
        $logged = print_r([$entries[0]['response'], $entries[0]['processed']], true);
        foreach (['cust1', 'cust2', 'mailonly.example.test', 'shop.example.test', 'a3f9c2e17b4d5a608', self::MAIN, 'retention'] as $private) {
            self::assertStringNotContainsString($private, $logged);
        }
        self::assertSame($usage->summary(), $entries[0]['processed']);
        self::assertSame([
            'generated' => '2026-11-06T04:00:00Z', 'server_id' => 'host.example.test', 'domains' => 5, 'blocked' => 1, 'held_archives' => 1,
            'stored_bytes' => 141733920768 + 1932735283 + 4724464025 + 0 + 650117120,
            'archived_bytes' => 165000000000 + 2147483648 + 5368709120 + 0 + 734003200,
            'bytes_at_provider' => 141733920768 + 1932735283 + 4724464025 + 0 + 650117120,
        ], $entries[0]['processed']);
        self::assertStringContainsString('"domains":5', (string) $entries[0]['response']);
        self::assertStringNotContainsString('cust1', print_r([$entries[1]['response'], $entries[1]['processed']], true));
    }

    public function testVerboseUsageLogKeepsTheWholeDocument(): void
    {
        $this->client(FakeRelicalPlesk::sampleServer(), true)->usage();

        $entry = ModuleCallLog::entries()[0];
        self::assertStringContainsString('mailonly.example.test', (string) $entry['response']);
        self::assertIsArray($entry['processed']);
        self::assertSame(true, $entry['processed']['ok']);
        self::assertCount(5, $entry['processed']['domains']);
    }

    public function testAUsageAnswerThatCannotBeReadIsNotLoggedWhole(): void
    {
        $document = json_decode((string) file_get_contents(FakeRelicalPlesk::FIXTURES . '/usage.json'), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($document);
        $document['domains'][0]['archive']['stored_bytes'] = '141733920768';
        $transport = self::answering('usage', ['ok' => true] + $document);

        try {
            $this->client($transport)->usage();
            self::fail('a usage answer with a size as a string was read');
        } catch (MalformedResponseException $e) {
            self::assertStringContainsString('stored_bytes', $e->getMessage());
        }
        $entry = ModuleCallLog::entries()[0];
        self::assertStringNotContainsString('cust1', print_r([$entry['response'], $entry['processed']], true));
        self::assertStringContainsString('not read', (string) $entry['response']);
    }

    // ---- answers that are not read -------------------------------------

    /** @return iterable<string, array{\Closure(array<string, mixed>): array<string, mixed>}> */
    public static function brokenUsage(): iterable
    {
        yield 'a size missing' => [static function (array $d): array {
            unset($d['domains'][1]['archive']['stored_bytes']);
            return $d;
        }];
        yield 'a size as a fraction' => [static function (array $d): array {
            $d['domains'][1]['archive']['stored_bytes'] = 1.5;
            return $d;
        }];
        yield 'a size below zero' => [static function (array $d): array {
            $d['domains'][1]['archive']['bytes_at_provider'] = -1;
            return $d;
        }];
        yield 'a size null' => [static function (array $d): array {
            $d['held_archives'][0]['stored_bytes'] = null;
            return $d;
        }];
        yield 'an active archive without id' => [static function (array $d): array {
            $d['domains'][0]['archive']['id'] = null;
            return $d;
        }];
        yield 'an unknown state' => [static function (array $d): array {
            $d['domains'][0]['archive']['state'] = 'paused';
            return $d;
        }];
        yield 'a measured time that is not a time' => [static function (array $d): array {
            $d['domains'][0]['archive']['stored_bytes_measured_at'] = 'yesterday';
            return $d;
        }];
        yield 'a measured time with a trailing new line' => [static function (array $d): array {
            $d['domains'][0]['archive']['stored_bytes_measured_at'] = "2026-11-06T04:00:00Z\n";
            return $d;
        }];
        yield 'another format' => [static function (array $d): array {
            $d['format'] = 'other';
            return $d;
        }];
        yield 'another version' => [static function (array $d): array {
            $d['version'] = 2;
            return $d;
        }];
        yield 'domains not a list' => [static function (array $d): array {
            $d['domains'] = ['x' => $d['domains'][0]];
            return $d;
        }];
    }

    /** @param \Closure(array<string, mixed>): array<string, mixed> $break */
    #[DataProvider('brokenUsage')]
    public function testAUsageAnswerWithAFieldMissingOrMistypedIsRefusedWhole(\Closure $break): void
    {
        $document = json_decode((string) file_get_contents(FakeRelicalPlesk::FIXTURES . '/usage.json'), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($document);
        /** @var array<string, mixed> $document */
        $transport = self::answering('usage', ['ok' => true] + $break($document));

        $this->expectException(MalformedResponseException::class);
        $this->client($transport)->usage();
    }

    /** @return iterable<string, array{string, \Closure(array<string, mixed>): array<string, mixed>}> */
    public static function brokenAnswers(): iterable
    {
        $archive = self::fixture('archive-get')['response'];
        $subscription = self::fixture('subscription-get')['response'];
        $info = self::fixture('info')['response'];
        yield 'archive-get without overridden' => ['archive-get', static function () use ($archive): array {
            unset($archive['overridden']);
            return $archive;
        }];
        yield 'archive-get with changed as 1' => ['archive-get', static function () use ($archive): array {
            $archive['request']['changed'] = 1;
            return $archive;
        }];
        yield 'archive-get with an unknown state' => ['archive-get', static function () use ($archive): array {
            $archive['archive']['state'] = 'maybe';
            return $archive;
        }];
        yield 'archive-get with an unknown core_state' => ['archive-get', static function () use ($archive): array {
            $archive['archive']['core_state'] = 'blocked';
            return $archive;
        }];
        yield 'archive-get with a time with a trailing new line' => ['archive-get', static function () use ($archive): array {
            $archive['archive']['core_state_at'] = "2026-11-05T09:00:00Z\n";
            return $archive;
        }];
        yield 'archive-get with a guid missing' => ['archive-get', static function () use ($archive): array {
            unset($archive['domain']['guid']);
            return $archive;
        }];
        yield 'archive-get without held_archive' => ['archive-get', static function () use ($archive): array {
            unset($archive['held_archive']);
            return $archive;
        }];
        yield 'subscription-get with mail as a string' => ['subscription-get', static function () use ($subscription): array {
            $subscription['subscription']['domains'][0]['mail'] = 'true';
            return $subscription;
        }];
        yield 'info with operations as an object' => ['info', static function () use ($info): array {
            $info['operations'] = ['a' => 'info'];
            return $info;
        }];
        yield 'an answer without ok' => ['info', static function () use ($info): array {
            unset($info['ok']);
            return $info;
        }];
        yield 'a refusal without a code' => ['info', static fn (): array => ['ok' => false, 'error' => ['message' => 'no code']]];
    }

    /** @param \Closure(): array<string, mixed> $answer */
    #[DataProvider('brokenAnswers')]
    public function testAnAnswerWithAFieldMissingOrMistypedIsRefused(string $operation, \Closure $answer): void
    {
        $client = $this->client(self::answering($operation, $answer()));

        $this->expectException(MalformedResponseException::class);
        match ($operation) {
            'info' => $client->info(),
            'subscription-get' => $client->subscriptionGet(Target::subscription('17')),
            'archive-get' => $client->archiveGet(Target::domain('17', null, '23', null)),
            default => throw new \LogicException('no case for ' . $operation),
        };
    }

    /** @return iterable<string, array{?string, bool, bool}> */
    public static function heldOrNot(): iterable
    {
        yield 'held_archive names this domain while core_state is still null' => [null, true, true];
        yield 'core_state held without a held_archive' => ['held', false, true];
        yield 'core_state active without a held_archive' => ['active', false, false];
        yield 'core_state null without a held_archive' => [null, false, false];
    }

    /** The recovery guard of plan D2 reads either sign of a held archive. */
    #[DataProvider('heldOrNot')]
    public function testAnArchiveIsHeldWhenTheCoreSaysSoOrAHeldArchiveNamesTheDomain(?string $coreState, bool $heldArchive, bool $held): void
    {
        $answer = self::fixture('archive-get-held')['response'];
        $answer['archive']['core_state'] = $coreState;
        if (!$heldArchive) {
            $answer['held_archive'] = null;
        }

        $status = $this->client(self::answering('archive-get', $answer))->archiveGet(Target::domain('17', null, '23', null));

        self::assertSame($coreState, $status->coreState);
        self::assertSame($heldArchive, $status->heldArchive !== null);
        self::assertSame($held, $status->isHeld());
    }

    public function testForServerUsesTheModulesTransport(): void
    {
        $fake = FakeRelicalPlesk::sampleServer();
        Factory::$transportFactory = static fn (): HttpTransportInterface => $fake;

        $info = ControlClient::forServer(Credentials::create('factory.control.example.test', FakeRelicalPlesk::ADMIN_KEY))->info();

        self::assertSame(1, $info->apiVersion);
        self::assertCount(1, $fake->calls());
    }

    /** @param array<string, mixed> $answer */
    private static function answering(string $operation, array $answer): HttpTransportInterface
    {
        return new class ($operation, $answer) implements HttpTransportInterface {
            /** @param array<string, mixed> $answer */
            public function __construct(private readonly string $operation, private readonly array $answer)
            {
            }

            public function post(Credentials $credentials, string $packet): string
            {
                return Envelope::response($this->operation, json_encode($this->answer, JSON_THROW_ON_ERROR));
            }
        };
    }
}
