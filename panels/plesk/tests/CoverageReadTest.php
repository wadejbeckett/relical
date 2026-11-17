<?php

declare(strict_types=1);

namespace Noiz\Relical\Tests;

use Noiz\Relical\CoverageRead;
use Noiz\Relical\PleskSource;
use PHPUnit\Framework\TestCase;
use SimpleXMLElement;

/**
 * The one read of every subscription behind the live count of Add a job
 * (task S4-E4a): what each subscription carries, and that it reads Plesk
 * once, in bulk, and nothing a count does not need.
 */
final class CoverageReadTest extends TestCase
{
    public const UNLIMITED = 'a1a1a1a1-0000-4000-8000-0000000000a1';
    public const PLUS = 'a2a2a2a2-0000-4000-8000-0000000000a2';
    public const BASIC = 'b1b1b1b1-0000-4000-8000-0000000000b1';
    public const PRO = 'b2b2b2b2-0000-4000-8000-0000000000b2';
    public const WEBCO = 9;

    /**
     * The server of the brief's check (3): example.test of cust1 on
     * Default Domain with the switch off; a.example.test switched on by
     * an add-on plan; b.example.test switched on by its plan;
     * c.example.test locked with its own value true; d.example.test of
     * the reseller Webco on Webco's plan Basic; e.example.test of Webco's
     * customer cust2 (on Webco's plan Pro); f.example.test suspended, the
     * administrator's, on no plan.
     */
    public static function server(): PleskStandIn
    {
        $p = new PleskStandIn();
        $p->plans = [PleskStandIn::PLAN => [], self::UNLIMITED => [], self::PLUS => []];
        $p->addons = [PleskStandIn::ADDON => []];
        $p->planNames = [
            PleskStandIn::PLAN => 'Default Domain',
            self::UNLIMITED => 'Unlimited',
            self::PLUS => 'Hosting Plus',
            PleskStandIn::ADDON => 'Backup',
            self::BASIC => 'Basic',
            self::PRO => 'Pro',
        ];
        $p->resellers = [self::WEBCO => ['login' => 'Webco', 'plans' => [self::BASIC => [], self::PRO => []]]];
        $p->accounts['id:9'] = ['id' => '9', 'login' => 'Webco', 'type' => 'reseller'];
        $p->customers[6]['reseller'] = self::WEBCO;
        $admin = ['login' => 'admin'];
        $p->add(1, ['name' => 'example.test', 'owner' => ['id' => '5'], 'plans' => [PleskStandIn::PLAN], 'switch' => false]);
        $p->add(2, ['name' => 'a.example.test', 'owner' => $admin, 'plans' => [self::UNLIMITED, PleskStandIn::ADDON], 'switch' => true]);
        $p->add(3, ['name' => 'b.example.test', 'owner' => $admin, 'plans' => [self::PLUS], 'switch' => true]);
        $p->add(4, ['name' => 'c.example.test', 'owner' => $admin, 'plans' => [self::UNLIMITED], 'switch' => true, 'locked' => true]);
        $p->add(5, ['name' => 'd.example.test', 'owner' => ['id' => '9'], 'plans' => [self::BASIC], 'vendor' => PleskStandIn::resellerGuid(self::WEBCO)]);
        $p->add(6, ['name' => 'e.example.test', 'owner' => ['id' => '6'], 'plans' => [self::PRO], 'vendor' => PleskStandIn::resellerGuid(self::WEBCO)]);
        $p->add(7, ['name' => 'f.example.test', 'owner' => $admin, 'plans' => [], 'status' => 16]);

        return $p;
    }

    /** The GUID the stand-in gives the webspace of an id. */
    public static function guid(int $id): string
    {
        return sprintf('%08x-0000-4000-8000-%012x', $id, $id);
    }

    public static function reader(PleskStandIn $plesk): CoverageRead
    {
        return new CoverageRead(
            new PleskSource(
                static fn (): array => $plesk->domains(),
                static fn (string $request): SimpleXMLElement => $plesk->rpc($request),
                static fn (string $login) => false,
                static fn (string $by, string $value): object => $plesk->client($by, $value)
            ),
            static fn (): array => $plesk->domains()
        );
    }

    public function testEachSubscriptionCarriesItsWordsAndFacts(): void
    {
        $read = self::reader(self::server())->read();

        self::assertSame([], $read['skipped']);
        $rows = array_column($read['subscriptions'], null, 'name');
        self::assertCount(7, $rows);
        self::assertSame(
            [
                'example.test' => ['cust1', 'Default Domain', false],
                'a.example.test' => ['Administrator', 'Unlimited', false],
                'b.example.test' => ['Administrator', 'Hosting Plus', false],
                'c.example.test' => ['Administrator', 'Unlimited', true],
                'd.example.test' => ['Webco (reseller)', 'Basic (reseller Webco)', false],
                'e.example.test' => ['cust2 (customer of reseller Webco)', 'Pro (reseller Webco)', false],
                'f.example.test' => ['Administrator', '(Custom)', false],
            ],
            array_map(static fn (array $r): array => [$r['owner'], $r['plan'], $r['locked']], $rows)
        );
        $d = $rows['d.example.test'];
        self::assertSame(5, $d['id']);
        self::assertSame(self::guid(5), $d['guid']);
        self::assertSame(PleskStandIn::resellerGuid(self::WEBCO), $d['facts']['owner_guid']);
        self::assertSame(self::BASIC, $d['facts']['main_plan']['guid']);
        self::assertTrue($rows['a.example.test']['facts']['switch']);
        self::assertSame(PleskStandIn::resellerGuid(self::WEBCO), $rows['e.example.test']['facts']['reseller']['guid']);
    }

    /**
     * Check (5): reads only. One read asks for no site, mail or
     * database, and the webspace get is one request per PleskSource::CHUNK
     * subscriptions, for 1 as for 1,000.
     */
    public function testOneReadAsksPleskInBulkAndForNothingACountDoesNotNeed(): void
    {
        foreach ([1 => 1, 1000 => intdiv(1000 + PleskSource::CHUNK - 1, PleskSource::CHUNK)] as $n => $webspaceRequests) {
            $plesk = new PleskStandIn();
            for ($id = 1; $id <= $n; $id++) {
                $plesk->add($id, ['switch' => $id % 2 === 0]);
            }
            $read = self::reader($plesk)->read();
            self::assertCount($n, $read['subscriptions']);
            foreach (['site', 'mail', 'database', 'db_server'] as $operator) {
                self::assertSame(0, $plesk->count($operator), $n . ': ' . $operator);
            }
            self::assertSame($webspaceRequests, $plesk->count('webspace'), (string) $n);
            self::assertSame(0, $plesk->planItemCalls);
            foreach ($plesk->requests as $request) {
                if (str_starts_with($request, '<webspace>')) {
                    self::assertStringContainsString('<dataset><gen_info/><subscriptions/><permissions/></dataset>', $request);
                }
            }
            // One lookup per distinct owner, not per subscription.
            self::assertSame(['id:5'], $plesk->lookups);
        }
    }

    public function testAThousandSubscriptionsAreReadWithinFiveSeconds(): void
    {
        $plesk = new PleskStandIn();
        for ($id = 1; $id <= 1000; $id++) {
            $plesk->add($id, ['switch' => $id % 3 === 0, 'owner' => $id % 2 === 0 ? ['id' => '5'] : ['id' => '6']]);
        }
        $start = microtime(true);
        $read = self::reader($plesk)->read();
        $seconds = microtime(true) - $start;

        self::assertCount(1000, $read['subscriptions']);
        self::assertLessThan(5.0, $seconds, sprintf('%.2f s', $seconds));
    }

    /**
     * A webspace Plesk cannot report is left out of the read and named in
     * `skipped`; one Plesk no longer lists is gone and named nowhere.
     */
    public function testAWebspacePleskCannotReportIsSkipped(): void
    {
        $plesk = self::server();
        $plesk->webspaces[3]['error'] = ['1001', 'Internal error'];
        $plesk->webspaces[4]['error'] = ['1013', 'Webspace does not exist'];
        $plesk->webspaces[5]['throws'] = ['getName' => 'no name'];

        $read = self::reader($plesk)->read();

        self::assertSame(['example.test', 'a.example.test', 'e.example.test', 'f.example.test'], array_column($read['subscriptions'], 'name'));
        self::assertSame([
            ['name' => 'the webspace with Plesk id 5', 'reason' => 'Plesk could not report its name (no name)'],
            ['name' => 'b.example.test', 'reason' => 'Plesk could not report it (Internal error)'],
        ], $read['skipped']);
    }

    /**
     * When every webspace Plesk lists fails, the read fails: it never
     * answers as though the server had no subscription (the page would
     * then show "0 subscriptions" although nothing was read). Webspaces
     * Plesk no longer lists (1013) are gone, and a server of only those
     * has none.
     */
    public function testWhenNoWebspaceIsReportedTheReadFails(): void
    {
        $plesk = self::server();
        foreach (array_keys($plesk->webspaces) as $id) {
            $plesk->webspaces[$id]['error'] = ['1001', 'Internal error'];
        }

        try {
            self::reader($plesk)->read();
            self::fail('a read of no webspace answered');
        } catch (\RuntimeException $e) {
            self::assertSame('Plesk could not report any subscription (7 tried); the first: example.test Plesk could not report it (Internal error)', $e->getMessage());
        }

        $gone = self::server();
        foreach (array_keys($gone->webspaces) as $id) {
            $gone->webspaces[$id]['error'] = ['1013', 'Webspace does not exist'];
        }
        self::assertSame(['subscriptions' => [], 'skipped' => []], self::reader($gone)->read());
    }

    /**
     * A fact Plesk did not report leaves its words null (the page then
     * shows no words for that cell); the subscription is still read.
     */
    public function testAFactPleskDidNotReportHasNoWords(): void
    {
        $plesk = self::server();
        unset($plesk->accounts['id:6']);
        $plesk->resellerAnswer = ['<result><status>error</status><errcode>1</errcode><errtext>busy</errtext></result>'];

        $rows = array_column(self::reader($plesk)->read()['subscriptions'], null, 'name');

        // No account: no owner.
        self::assertNull($rows['e.example.test']['owner']);
        // A reseller's own subscription needs no reseller list; its plan does.
        self::assertSame('Webco (reseller)', $rows['d.example.test']['owner']);
        self::assertNull($rows['d.example.test']['plan']);
        // Whether cust1 is a reseller's customer is not known without the list.
        self::assertNull($rows['example.test']['owner']);
        self::assertSame('Default Domain', $rows['example.test']['plan']);
        self::assertSame('Administrator', $rows['a.example.test']['owner']);
    }
}
