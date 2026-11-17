<?php

declare(strict_types=1);

namespace Noiz\Relical\Tests;

use Noiz\Relical\CoverageWords;
use Noiz\Relical\PleskSource;
use PHPUnit\Framework\TestCase;

/**
 * The words of the GUIDs a saved job keeps (SCREENS-4 5a, 6a; MODEL 4.2:
 * a record keeps only GUIDs), read from Plesk in the panel's own PHP, one
 * request per kind for the GUIDs the shown jobs name, never per item and
 * never when no shown job names an item. A GUID Plesk does not answer has
 * no words: the screens count it as no longer in Plesk.
 */
final class CoverageWordsTest extends TestCase
{
    private const BASIC = '9b9b0000-0000-4000-8000-000000000001';
    private const GONE_PLAN = '9b9b0000-0000-4000-8000-0000000000ff';
    private const GONE = '6f1c2d3e-0000-4000-8000-0000000000ff';

    private PleskStandIn $plesk;

    protected function setUp(): void
    {
        $this->plesk = new PleskStandIn();
        $this->plesk->planNames = [PleskStandIn::PLAN => 'Default Domain', self::BASIC => 'Basic'];
        $this->plesk->resellers = [9 => ['login' => 'res1', 'plans' => [self::BASIC => []]]];
        $this->plesk->customers[7] = ['login' => 'cust3', 'guid' => 'c7c7c7c7-0000-4000-8000-000000000007', 'reseller' => 9];
        $this->plesk->add(1, ['name' => 'example.test'])->add(2, ['name' => 'shop.example.test']);
    }

    private function words(): CoverageWords
    {
        return new CoverageWords([$this->plesk, 'rpc']);
    }

    /** @param list<string> $items @param list<string> $except */
    private static function job(string $kind, array $items = [], array $except = []): array
    {
        return ['id' => 'j1', 'covers' => ['kind' => $kind, 'items' => $items], 'except' => $except];
    }

    private function guid(int $id): string
    {
        return (string) $this->plesk->webspaces[$id]['guid'];
    }

    public function testNoShownJobNamingAnItemAsksNothing(): void
    {
        $read = $this->words()->read([self::job('server'), self::job('switched_on')]);

        self::assertSame(['plans' => [], 'clients' => [], 'subscriptions' => []], $read);
        self::assertSame([], $this->plesk->requests);
        self::assertSame(['plans' => [], 'clients' => [], 'subscriptions' => []], $this->words()->read([]));
        self::assertSame([], $this->plesk->requests);
    }

    public function testOneRequestPerKindForTheGuidsTheShownJobsName(): void
    {
        $read = $this->words()->read([
            self::job('plans', [PleskStandIn::PLAN, self::GONE_PLAN, self::BASIC]),
            self::job('clients', ['c5c5c5c5-0000-4000-8000-000000000005', PleskStandIn::resellerGuid(9), 'c7c7c7c7-0000-4000-8000-000000000007', 'c9c9c9c9-0000-4000-8000-000000000099']),
            self::job('subscriptions', [$this->guid(1), self::GONE]),
            self::job('switched_on', [], [$this->guid(2)]),
            self::job('server', [], [$this->guid(1)]),
        ]);

        self::assertSame([PleskStandIn::PLAN => 'Default Domain', self::BASIC => 'Basic (reseller res1)'], $read['plans']);
        self::assertSame([
            'c5c5c5c5-0000-4000-8000-000000000005' => ['type' => 'customer', 'login' => 'cust1', 'reseller' => null],
            PleskStandIn::resellerGuid(9) => ['type' => 'reseller', 'login' => 'res1', 'reseller' => null],
            'c7c7c7c7-0000-4000-8000-000000000007' => ['type' => 'customer', 'login' => 'cust3', 'reseller' => 'res1'],
        ], $read['clients']);
        self::assertSame([$this->guid(1) => 'example.test', $this->guid(2) => 'shop.example.test'], $read['subscriptions']);

        // The administrator's plan read, the reseller list (shared by the
        // plan read again for a reseller and the clients), that read for
        // res1, the customers by GUID, the subscriptions by GUID.
        self::assertSame(2, $this->plesk->count('service-plan'));
        self::assertSame(1, $this->plesk->count('reseller'));
        self::assertSame(1, $this->plesk->count('customer'));
        self::assertSame(1, $this->plesk->count('webspace'));
        self::assertCount(5, $this->plesk->requests);
        self::assertSame(0, $this->plesk->count('service-plan-addon'), 'an add-on plan is never a job\'s plan');
        self::assertStringContainsString('<guid>' . $this->guid(1) . '</guid><guid>' . self::GONE . '</guid><guid>' . $this->guid(2) . '</guid></filter>', $this->plesk->requests[4], 'each GUID once');
    }

    public function testWithoutAResellersPlanThePlanListIsReadOnce(): void
    {
        $read = $this->words()->read([self::job('plans', [PleskStandIn::PLAN])]);

        self::assertSame([PleskStandIn::PLAN => 'Default Domain'], $read['plans']);
        self::assertSame(['<service-plan><get><filter><guid>' . PleskStandIn::PLAN . '</guid></filter></get></service-plan>'], $this->plesk->requests);
    }

    public function testResellersAreReadOnlyForAResellerOrACustomer(): void
    {
        $this->words()->read([self::job('subscriptions', [$this->guid(2)])]);

        self::assertSame(['<webspace><get><filter><guid>' . $this->guid(2) . '</guid></filter><dataset><gen_info/></dataset></get></webspace>'], $this->plesk->requests);
    }

    /** A read that fails gives no words for its kind (the screens then count those items as no longer in Plesk); the other kinds keep theirs. */
    public function testAFailedReadGivesNoWordsForItsKindOnly(): void
    {
        $this->plesk->fail = static fn (string $request): ?string => str_starts_with($request, '<webspace>') ? 'Plesk is busy' : null;

        $read = $this->words()->read([self::job('plans', [PleskStandIn::PLAN]), self::job('subscriptions', [$this->guid(1)])]);

        self::assertSame([PleskStandIn::PLAN => 'Default Domain'], $read['plans']);
        self::assertSame([], $read['subscriptions']);
    }

    public function testManyGuidsAreAskedInChunks(): void
    {
        $guids = [];
        for ($i = 1; $i <= PleskSource::CHUNK + 1; $i++) {
            $guids[] = sprintf('6f1c2d3e-0000-4000-8000-%012d', 1000 + $i);
        }
        $this->words()->read([self::job('subscriptions', $guids)]);

        self::assertSame(2, $this->plesk->count('webspace'));
    }

    /** The words of 3c for one item, by kind. */
    public function testTheWordsOfAnItem(): void
    {
        self::assertSame('Basic (reseller res1)', CoverageWords::itemWords(['plans' => [self::BASIC => 'Basic (reseller res1)'], 'clients' => [], 'subscriptions' => []], 'plans', self::BASIC));
        $clients = ['plans' => [], 'subscriptions' => [], 'clients' => [
            'a' => ['type' => 'customer', 'login' => 'cust1', 'reseller' => null],
            'b' => ['type' => 'reseller', 'login' => 'Webco', 'reseller' => null],
            'c' => ['type' => 'customer', 'login' => 'cust2', 'reseller' => 'Webco'],
        ]];
        self::assertSame(['cust1', 'Webco (reseller)', 'cust2 (customer of reseller Webco)'], [
            CoverageWords::itemWords($clients, 'clients', 'a'),
            CoverageWords::itemWords($clients, 'clients', 'b'),
            CoverageWords::itemWords($clients, 'clients', 'c'),
        ]);
        self::assertNull(CoverageWords::itemWords($clients, 'clients', 'd'));
        self::assertSame('example.test', CoverageWords::itemWords(['plans' => [], 'clients' => [], 'subscriptions' => ['s' => 'example.test']], 'except', 's'));
    }
}
