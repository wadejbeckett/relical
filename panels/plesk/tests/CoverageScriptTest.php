<?php

declare(strict_types=1);

namespace Noiz\Relical\Tests;

use Noiz\Relical\Command;
use Noiz\Relical\CoverageRead;
use Noiz\Relical\Process;
use PHPUnit\Framework\TestCase;

/**
 * What coverage.php answers (CoverageRead::answer, task S4-E4a): the
 * counts of every choice after Except, the list behind "Show them" and
 * the items of the pickers, over the server of CoverageReadTest::server();
 * and that the script refuses before it reads anything and writes
 * nothing.
 */
final class CoverageScriptTest extends TestCase
{
    /** A GUID Plesk does not have. */
    private const GONE = 'deadbeef-0000-4000-8000-00000000dead';

    /** @return array<string, mixed> */
    private static function answer(string ...$args): array
    {
        return CoverageRead::answer(Command::coverageArgs($args), CoverageReadTest::reader(CoverageReadTest::server()));
    }

    private static function g(int $id): string
    {
        return CoverageReadTest::guid($id);
    }

    public function testEachChoiceCountsWhatItTakesNow(): void
    {
        $webco = PleskStandIn::resellerGuid(CoverageReadTest::WEBCO);
        $answer = self::answer(
            'count', 'server',
            '--plan', CoverageReadTest::BASIC,
            '--client', $webco,
            '--subscription', self::g(2), '--subscription', self::g(3)
        );

        self::assertSame(['server' => 7, 'switched_on' => 3, 'plans' => 1, 'clients' => 2, 'subscriptions' => 2], $answer['counts']);
        self::assertSame(0, $answer['except']);
        self::assertSame(['plans' => [], 'clients' => [], 'subscriptions' => [], 'except' => []], $answer['unknown']);
        self::assertSame([], $answer['skipped']);

        // Default Domain takes example.test alone; cust1 takes example.test.
        $answer = self::answer('count', 'plans', '--plan', PleskStandIn::PLAN, '--client', 'c5c5c5c5-0000-4000-8000-000000000005');
        self::assertSame(1, $answer['counts']['plans']);
        self::assertSame(1, $answer['counts']['clients']);
        self::assertNull($answer['counts']['subscriptions']);

        // With no chip, a choice that needs them has no count.
        $answer = self::answer('count', 'server');
        self::assertSame(['server' => 7, 'switched_on' => 3, 'plans' => null, 'clients' => null, 'subscriptions' => null], $answer['counts']);
    }

    public function testExceptTakesOutOfEveryChoiceButOnlyTheseSubscriptions(): void
    {
        $answer = self::answer('count', 'server', '--except', self::g(2), '--subscription', self::g(2), '--subscription', self::g(3));
        self::assertSame(['server' => 6, 'switched_on' => 2, 'plans' => null, 'clients' => null, 'subscriptions' => 2], $answer['counts']);
        self::assertSame(1, $answer['except']);

        self::assertSame(1, self::answer('count', 'switched_on', '--except', self::g(2))['except']);
        // a.example.test is not on Hosting Plus: Except takes nothing out of it.
        self::assertSame(0, self::answer('count', 'plans', '--plan', CoverageReadTest::PLUS, '--except', self::g(2))['except']);
        self::assertSame(0, self::answer('count', 'subscriptions', '--subscription', self::g(2), '--except', self::g(2))['except']);
    }

    /**
     * SCREENS-4 0a-quinquies X3: the count answer carries
     * `switched_on_all`, the subscriptions with Relical switched on
     * before Except, so the page tells "0 by Except" from "none switched
     * on".
     */
    public function testTheCountSaysHowManyAreSwitchedOnBeforeExcept(): void
    {
        $answer = self::answer('count', 'server');
        self::assertSame(3, $answer['counts']['switched_on']);
        self::assertSame(3, $answer['switched_on_all']);

        // Except takes all three switched-on subscriptions out: the count is 0, the number before Except stays 3.
        $answer = self::answer('count', 'switched_on', '--except', self::g(2), '--except', self::g(3), '--except', self::g(4));
        self::assertSame(0, $answer['counts']['switched_on']);
        self::assertSame(3, $answer['switched_on_all']);
        self::assertSame(3, $answer['except']);

        // The key stands with every kind, as the switched-on count does.
        self::assertSame(3, self::answer('count', 'subscriptions', '--subscription', self::g(1), '--except', self::g(2))['switched_on_all']);

        // Nothing switched on: 0 before Except.
        $p = new PleskStandIn();
        $p->plans = [PleskStandIn::PLAN => []];
        $p->planNames = [PleskStandIn::PLAN => 'Default Domain'];
        $p->add(1, ['name' => 'example.test', 'owner' => ['id' => '5'], 'plans' => [PleskStandIn::PLAN], 'switch' => false]);
        $answer = CoverageRead::answer(Command::coverageArgs(['count', 'switched_on']), CoverageReadTest::reader($p));
        self::assertSame(0, $answer['counts']['switched_on']);
        self::assertSame(0, $answer['switched_on_all']);
    }

    public function testAGuidPleskNoLongerHasIsUnknownAndCountsNothing(): void
    {
        $answer = self::answer('count', 'server', '--plan', self::GONE, '--client', self::GONE, '--subscription', self::GONE, '--except', self::GONE);

        self::assertSame(['plans' => [self::GONE], 'clients' => [self::GONE], 'subscriptions' => [self::GONE], 'except' => [self::GONE]], $answer['unknown']);
        self::assertSame(['server' => 7, 'switched_on' => 3, 'plans' => 0, 'clients' => 0, 'subscriptions' => 0], $answer['counts']);
        self::assertSame(0, $answer['except']);
        // An add-on plan is never a choice of the service plans.
        self::assertSame([PleskStandIn::ADDON], self::answer('count', 'plans', '--plan', PleskStandIn::ADDON)['unknown']['plans']);
    }

    /**
     * A GUID of a webspace Plesk could not report now is not named as no
     * longer in Plesk (S4-E5a refuses such a GUID at Save): unknown names
     * subscriptions only when every webspace was read, and the webspace
     * is named in skipped instead.
     */
    public function testAGuidOfAWebspacePleskCouldNotReportIsNotUnknown(): void
    {
        $plesk = CoverageReadTest::server();
        $plesk->webspaces[3]['error'] = ['1001', 'Internal error'];
        $args = Command::coverageArgs(['count', 'server', '--subscription', self::g(3), '--subscription', self::g(2), '--except', self::g(3)]);

        $answer = CoverageRead::answer($args, CoverageReadTest::reader($plesk));

        self::assertSame(['plans' => [], 'clients' => [], 'subscriptions' => [], 'except' => []], $answer['unknown']);
        self::assertSame([['name' => 'b.example.test', 'reason' => 'Plesk could not report it (Internal error)']], $answer['skipped']);
        self::assertSame(1, $answer['counts']['subscriptions']);
        self::assertSame(6, $answer['counts']['server']);
    }

    /**
     * When every webspace fails, coverage.php answers no count: answer()
     * throws, and the script turns that into exit 1 with "the
     * subscriptions could not be read from Plesk: ...".
     */
    public function testWhenNoWebspaceIsReportedThereIsNoAnswer(): void
    {
        foreach ([['count', 'server'], ['count', 'switched_on'], ['list', 'server'], ['choices', 'subscriptions'], ['choices', 'except', 'server']] as $args) {
            $plesk = CoverageReadTest::server();
            foreach (array_keys($plesk->webspaces) as $id) {
                $plesk->webspaces[$id]['error'] = ['1001', 'Internal error'];
            }
            try {
                CoverageRead::answer(Command::coverageArgs($args), CoverageReadTest::reader($plesk));
                self::fail(implode(' ', $args) . ' answered with nothing read');
            } catch (\RuntimeException $e) {
                self::assertStringStartsWith('Plesk could not report any subscription (7 tried)', $e->getMessage(), implode(' ', $args));
            }
        }

        $script = (string) file_get_contents(__DIR__ . '/../plib/scripts/coverage.php');
        self::assertMatchesRegularExpression(
            '/\$answer = CoverageRead::answer\(\$args, CoverageRead::fromPlesk\(\)\);\s*\} catch \(Throwable \$e\) \{\s*ScriptIO::fail\(\'the subscriptions could not be read from Plesk: \' \. trim\(\$e->getMessage\(\)\), 1\);/',
            $script
        );
    }

    public function testTheSuspendedSubscriptionIsCountedLikeTheRest(): void
    {
        $answer = self::answer('count', 'subscriptions', '--subscription', self::g(7));
        self::assertSame(1, $answer['counts']['subscriptions']);
        self::assertContains('f.example.test', array_column(self::answer('list', 'server')['rows'], 'name'));
    }

    public function testTheListIsByNameWithTheWordsOfTheScreens(): void
    {
        $answer = self::answer('list', 'server');

        self::assertSame('server', $answer['kind']);
        self::assertSame(7, $answer['total']);
        self::assertSame([
            ['id' => 6, 'name' => 'e.example.test', 'owner' => 'cust2 (customer of reseller Webco)', 'plan' => 'Pro (reseller Webco)', 'locked' => false],
            ['id' => 1, 'name' => 'example.test', 'owner' => 'cust1', 'plan' => 'Default Domain', 'locked' => false],
        ], array_slice($answer['rows'], 4, 2));
        self::assertSame(['a.example.test', 'b.example.test', 'c.example.test', 'd.example.test', 'e.example.test', 'example.test', 'f.example.test'], array_column($answer['rows'], 'name'));
        self::assertSame(['Administrator', 'Administrator', 'Administrator', 'Webco (reseller)'], array_column(array_slice($answer['rows'], 0, 4), 'owner'));
        self::assertSame('(Custom)', $answer['rows'][6]['plan']);

        $on = self::answer('list', 'switched_on', '--except', self::g(3));
        self::assertSame(['a.example.test', 'c.example.test'], array_column($on['rows'], 'name'));
        self::assertSame([false, true], array_column($on['rows'], 'locked'));
        self::assertSame(2, $on['total']);

        $webco = self::answer('list', 'clients', '--client', PleskStandIn::resellerGuid(CoverageReadTest::WEBCO));
        self::assertSame(['d.example.test', 'e.example.test'], array_column($webco['rows'], 'name'));

        self::assertSame(['kind' => 'plans', 'rows' => [], 'total' => 0], self::answer('list', 'plans'));
    }

    public function testTheListStopsAtAHundredRowsAndTheTotalCountsAll(): void
    {
        $plesk = new PleskStandIn();
        for ($id = 1; $id <= 150; $id++) {
            $plesk->add($id, ['name' => sprintf('s%03d.example.test', 151 - $id)]);
        }
        $answer = CoverageRead::answer(Command::coverageArgs(['list', 'server']), CoverageReadTest::reader($plesk));

        self::assertSame(150, $answer['total']);
        self::assertCount(CoverageRead::LIST_ROWS, $answer['rows']);
        self::assertSame(100, CoverageRead::LIST_ROWS);
        self::assertSame('s001.example.test', $answer['rows'][0]['name']);
        self::assertSame('s100.example.test', $answer['rows'][99]['name']);
    }

    public function testThePickersOfferTheirItemsWithTheirWords(): void
    {
        $webco = PleskStandIn::resellerGuid(CoverageReadTest::WEBCO);
        self::assertSame([
            'picker' => 'plans',
            'items' => [
                ['guid' => CoverageReadTest::BASIC, 'words' => 'Basic (reseller Webco)'],
                ['guid' => PleskStandIn::PLAN, 'words' => 'Default Domain'],
                ['guid' => CoverageReadTest::PLUS, 'words' => 'Hosting Plus'],
                ['guid' => CoverageReadTest::PRO, 'words' => 'Pro (reseller Webco)'],
                ['guid' => CoverageReadTest::UNLIMITED, 'words' => 'Unlimited'],
            ],
            'total' => 5,
        ], self::answer('choices', 'plans'));

        self::assertSame([
            'picker' => 'clients',
            'items' => [
                ['guid' => 'c5c5c5c5-0000-4000-8000-000000000005', 'words' => 'cust1'],
                ['guid' => 'c6c6c6c6-0000-4000-8000-000000000006', 'words' => 'cust2 (customer of reseller Webco)'],
                ['guid' => $webco, 'words' => 'Webco (reseller)'],
            ],
            'total' => 3,
        ], self::answer('choices', 'clients'));

        $subscriptions = self::answer('choices', 'subscriptions');
        self::assertSame(7, $subscriptions['total']);
        self::assertSame(['guid' => self::g(2), 'words' => 'a.example.test'], $subscriptions['items'][0]);
        self::assertSame(['guid' => self::g(1), 'words' => 'example.test'], $subscriptions['items'][5]);
    }

    public function testThePlanAndClientPickersReadNoSubscription(): void
    {
        $plesk = CoverageReadTest::server();
        CoverageRead::answer(Command::coverageArgs(['choices', 'plans']), CoverageReadTest::reader($plesk));
        CoverageRead::answer(Command::coverageArgs(['choices', 'clients']), CoverageReadTest::reader($plesk));

        self::assertSame(0, $plesk->count('webspace'));
        self::assertSame([], $plesk->lookups);
    }

    public function testExceptOffersWhatTheChoiceTakesBeforeExcept(): void
    {
        $answer = self::answer('choices', 'except', 'switched_on', '--except', self::g(2));
        self::assertSame('except', $answer['picker']);
        self::assertSame([
            ['guid' => self::g(2), 'words' => 'a.example.test'],
            ['guid' => self::g(3), 'words' => 'b.example.test'],
            ['guid' => self::g(4), 'words' => 'c.example.test'],
        ], $answer['items']);
        self::assertSame(3, $answer['total']);

        $plans = self::answer('choices', 'except', 'plans', '--plan', CoverageReadTest::UNLIMITED);
        self::assertSame(['a.example.test', 'c.example.test'], array_column($plans['items'], 'words'));
    }

    /**
     * The script checks its arguments first (exit 2 as the panel user,
     * before anything is read or root is asked for), reads Plesk through
     * CoverageRead, and writes, locks and runs nothing.
     */
    public function testTheScriptRefusesFirstAndWritesNothing(): void
    {
        $script = (string) file_get_contents(__DIR__ . '/../plib/scripts/coverage.php');
        $args = strpos($script, "Command::scriptArgs('coverage.php', RootArgs::decode(array_slice(\$argv, 1)))");
        $root = strpos($script, "ScriptIO::requireRoot('coverage.php')");
        $read = strpos($script, 'CoverageRead::answer(');
        self::assertNotFalse($args);
        self::assertNotFalse($root);
        self::assertNotFalse($read);
        self::assertLessThan($root, $args);
        self::assertLessThan($read, $root);
        foreach (['file_put_contents', 'RootFile', 'flock', 'RunLocks', 'Process::', 'unlink', 'rename(', 'mkdir', 'restic', "'cli.php'"] as $absent) {
            self::assertStringNotContainsString($absent, $script, $absent);
        }
        $library = (string) file_get_contents(__DIR__ . '/../plib/library/Relical/CoverageRead.php');
        foreach (['file_put_contents', 'RootFile', 'flock', 'Process::', 'unlink', 'mkdir'] as $absent) {
            self::assertStringNotContainsString($absent, $library, $absent);
        }

        foreach ([[], ['count', 'plan_item'], ['count', 'server', '--all']] as $refused) {
            $result = Process::capture(array_merge([PHP_BINARY, __DIR__ . '/../plib/scripts/coverage.php'], $refused), 10);
            self::assertSame(2, $result['code'], implode(' ', $refused));
            self::assertStringStartsWith('{"error":"refused: coverage.php ', $result['stdout']);
        }
    }
}
