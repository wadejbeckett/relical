<?php

declare(strict_types=1);

namespace Noiz\Relical\Tests;

use Exception;
use Noiz\Relical\Inventory;
use Noiz\Relical\PleskSource;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use SimpleXMLElement;

final class PleskSourceTest extends TestCase
{
    public function testASubdomainWithoutMailServiceIsNotAProblem(): void
    {
        // What Plesk 18.0.81 answers for a subdomain (Docker Plesk test).
        self::assertTrue(PleskSource::hasNoMailService('There is no DSMail service for domain with id = 2'));
        self::assertFalse(PleskSource::hasNoMailService('Mail service is temporarily unavailable'));
        self::assertFalse(PleskSource::hasNoMailService(''));
    }

    /** A pm_Domain stand-in whose getPlanItems() records that it was called. */
    private static function domain(int $id, string $name, int &$planCalls): object
    {
        return new class ($id, $name, $planCalls) {
            public function __construct(private int $id, private string $name, private int &$planCalls)
            {
            }

            public function getId(): int { return $this->id; }
            public function getName(): string { return $this->name; }
            public function getHomePath(): string { return '/var/www/vhosts/' . $this->name; }
            public function hasHosting(): bool { return false; }
            public function getSysUserLogin(): string { return ''; }

            /** @return list<string> */
            public function getPlanItems(): array
            {
                $this->planCalls++;

                return ['relical-mail'];
            }
        };
    }

    /** @return array{0: PleskSource, 1: callable(): int} */
    private static function source(): array
    {
        $planCalls = 0;
        $domains = [self::domain(1, 'a.example.test', $planCalls), self::domain(2, 'b.example.test', $planCalls)];
        $source = new PleskSource(
            static fn (): array => $domains,
            static fn (string $request): SimpleXMLElement => new SimpleXMLElement('<packet/>')
        );

        return [$source, static function () use (&$planCalls): int { return $planCalls; }];
    }

    public function testScopeAllNeverReadsPlanItems(): void
    {
        [$source, $calls] = self::source();

        $webspaces = $source->webspaces('all');

        self::assertSame(0, $calls());
        self::assertSame(['a.example.test', 'b.example.test'], array_column($webspaces, 'name'));
        self::assertSame([[], []], array_column($webspaces, 'plan_items'));
    }

    public function testScopePlanItemsReadsThem(): void
    {
        [$source, $calls] = self::source();

        $webspaces = $source->webspaces('plan-items');

        self::assertSame(2, $calls());
        self::assertSame([['relical-mail'], ['relical-mail']], array_column($webspaces, 'plan_items'));
    }

    public function testARequestLevelErrorFailsTheInventory(): void
    {
        $planCalls = 0;
        $source = new PleskSource(
            static fn (): array => [self::domain(1, 'a.example.test', $planCalls)],
            static fn (string $request): SimpleXMLElement => new SimpleXMLElement('<packet><system><status>error</status><errtext>boom</errtext></system></packet>')
        );

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Plesk API-RPC error: boom');
        $source->webspaces('all');
    }

    /** What Plesk Obsidian throws (PleskFatalException) from a pm_Domain call that needs physical hosting. */
    public const NO_HOSTING = 'Site without PhysicalHosting cannot be Webspace';

    /**
     * A pm_Domain stand-in that behaves as Plesk Obsidian does: on a
     * webspace without physical hosting (hosting type "none" or
     * forwarding) getHomePath() and getSysUserLogin() throw, while getId(),
     * getName(), hasHosting() and getPlanItems() answer.
     *
     * @param list<string>              $planItems
     * @param array<string, \Throwable> $throws    method name => what it throws instead of answering
     */
    private static function webspaceDomain(int $id, string $name, bool $hosting, array $planItems = [], array $throws = []): object
    {
        return new class ($id, $name, $hosting, $planItems, $throws) {
            /**
             * @param list<string>              $planItems
             * @param array<string, \Throwable> $throws
             */
            public function __construct(private int $id, private string $name, private bool $hosting, private array $planItems, private array $throws)
            {
            }

            private function answer(string $method, mixed $value): mixed
            {
                if (isset($this->throws[$method])) {
                    throw $this->throws[$method];
                }

                return $value;
            }

            public function getId(): int { return $this->answer('getId', $this->id); }
            public function getName(): string { return $this->answer('getName', $this->name); }
            public function hasHosting(): bool { return $this->answer('hasHosting', $this->hosting); }

            public function getHomePath(): string
            {
                if (!$this->hosting) {
                    throw new Exception(PleskSourceTest::NO_HOSTING);
                }

                return $this->answer('getHomePath', '/var/www/vhosts/' . $this->name);
            }

            public function getSysUserLogin(): string
            {
                if (!$this->hosting) {
                    throw new Exception(PleskSourceTest::NO_HOSTING);
                }

                return $this->answer('getSysUserLogin', 'exampleuser');
            }

            /** @return list<string> */
            public function getPlanItems(): array { return $this->answer('getPlanItems', $this->planItems); }
        };
    }

    /**
     * API-RPC answers for a small server: webspace 1 example.test (web
     * hosting, database example_wp), 2 mailonly.example.test (no hosting,
     * with the addon domain other-mail.example.test, id 12), 3
     * mailweb.example.test (no hosting, but an old database is still listed
     * for it), 4 webonly.example.test (no hosting). Mail is on everywhere.
     */
    private static function rpc(string $request): SimpleXMLElement
    {
        if (str_starts_with($request, '<site><get>')) {
            return new SimpleXMLElement('<packet><site><get>'
                . '<result><status>ok</status><filter-id>2</filter-id><id>12</id><data><gen_info><ascii-name>other-mail.example.test</ascii-name><webspace-id>2</webspace-id></gen_info></data></result>'
                . '</get></site></packet>');
        }
        if (str_starts_with($request, '<mail><get_prefs>')) {
            $results = '';
            foreach ([1, 2, 3, 4, 12] as $siteId) {
                if (str_contains($request, '<site-id>' . $siteId . '</site-id>')) {
                    $results .= '<result><status>ok</status><site-id>' . $siteId . '</site-id><prefs><mailservice>true</mailservice></prefs></result>';
                }
            }

            return new SimpleXMLElement('<packet><mail><get_prefs>' . $results . '</get_prefs></mail></packet>');
        }
        if (str_starts_with($request, '<database><get-db>')) {
            $results = '';
            foreach ([1 => 'example_wp', 3 => 'mailweb_old'] as $webspaceId => $db) {
                if (str_contains($request, '<webspace-id>' . $webspaceId . '</webspace-id>')) {
                    $results .= '<result><status>ok</status><filter-id>' . $webspaceId . '</filter-id><webspace-id>' . $webspaceId . '</webspace-id><name>' . $db . '</name><type>mysql</type><db-server-id>1</db-server-id></result>';
                }
            }

            return new SimpleXMLElement('<packet><database><get-db>' . $results . '</get-db></database></packet>');
        }
        if (str_starts_with($request, '<db_server><get-local>')) {
            return new SimpleXMLElement('<packet><db_server><get-local><result><status>ok</status><id>1</id><type>mysql</type></result></get-local></db_server></packet>');
        }

        return new SimpleXMLElement('<packet/>');
    }

    /** @param list<object> $domains */
    private static function server(array $domains): PleskSource
    {
        return new PleskSource(
            static fn (): array => $domains,
            static fn (string $request): SimpleXMLElement => self::rpc($request),
            static fn (string $login) => $login === 'exampleuser' ? ['uid' => 10001, 'gid' => 1004] : false
        );
    }

    /** @return list<object> */
    private static function mixedServer(): array
    {
        return [
            self::webspaceDomain(1, 'example.test', true, ['relical-mail', 'relical-web']),
            self::webspaceDomain(2, 'mailonly.example.test', false, ['relical-mail']),
            self::webspaceDomain(3, 'mailweb.example.test', false, ['relical-mail', 'relical-web']),
            self::webspaceDomain(4, 'webonly.example.test', false, ['relical-web']),
        ];
    }

    /**
     * @param array<string, mixed> $inventory
     * @return array<string, array<string, mixed>> name => subscription
     */
    private static function byName(array $inventory): array
    {
        return array_column($inventory['subscriptions'], null, 'name');
    }

    /** @return array<string, mixed> the hosted subscription as it must come out in every scope */
    private static function hosted(): array
    {
        return [
            'id' => '1',
            'name' => 'example.test',
            'renamed_from' => '',
            'sys_user' => 'exampleuser',
            'uid' => 10001,
            'gid' => 1004,
            'home' => '/var/www/vhosts/example.test',
            'features' => ['mail', 'files', 'db'],
            'mail_domains' => ['example.test'],
            'files' => ['/var/www/vhosts/example.test'],
            'file_excludes' => Inventory::DEFAULT_FILE_EXCLUDES,
            'databases' => [['type' => 'mysql', 'name' => 'example_wp']],
            'destination' => '',
            'retention' => null,
        ];
    }

    /**
     * A subscription without web hosting: backed up for mail and, when
     * Plesk still lists databases for it, for those.
     *
     * @param list<string>                             $mailDomains
     * @param list<array{type: string, name: string}> $databases
     * @return array<string, mixed>
     */
    private static function mailOnly(string $id, string $name, array $mailDomains, array $databases = []): array
    {
        return [
            'id' => $id,
            'name' => $name,
            'renamed_from' => '',
            'sys_user' => '',
            'uid' => 0,
            'gid' => 0,
            'home' => '',
            'features' => $databases === [] ? ['mail'] : ['mail', 'db'],
            'mail_domains' => $mailDomains,
            'files' => [],
            'file_excludes' => Inventory::DEFAULT_FILE_EXCLUDES,
            'databases' => $databases,
            'destination' => '',
            'retention' => null,
        ];
    }

    /**
     * A subscription without web hosting (a mail-only customer) is read
     * without any call that needs physical hosting: on a production Plesk
     * server getHomePath() threw for each of them and took the whole
     * inventory down.
     *
     * @dataProvider scopeProvider
     */
    public function testAWebspaceWithoutHostingIsReadWithoutAHomeOrSystemUser(string $scope): void
    {
        $source = self::server(self::mixedServer());

        $webspaces = array_column($source->webspaces($scope), null, 'name');

        self::assertSame(['example.test', 'mailonly.example.test', 'mailweb.example.test', 'webonly.example.test'], array_keys($webspaces));
        foreach (['mailonly.example.test', 'mailweb.example.test', 'webonly.example.test'] as $name) {
            self::assertSame('', $webspaces[$name]['home'], $name);
            self::assertSame('', $webspaces[$name]['sys_user'], $name);
            self::assertNull($webspaces[$name]['uid'], $name);
            self::assertNull($webspaces[$name]['gid'], $name);
        }
        self::assertSame(['mailonly.example.test', 'other-mail.example.test'], $webspaces['mailonly.example.test']['mail_domains']);
        self::assertSame('/var/www/vhosts/example.test', $webspaces['example.test']['home']);
        self::assertSame('exampleuser', $webspaces['example.test']['sys_user']);
        self::assertSame(10001, $webspaces['example.test']['uid']);
        self::assertSame([], $source->notes());
    }

    /** @return array<string, array{0: string}> */
    public static function scopeProvider(): array
    {
        return ['scope all' => ['all'], 'scope plan-items' => ['plan-items']];
    }

    public function testWithScopeAllAWebspaceWithoutHostingIsBackedUpForMailAndItsDatabases(): void
    {
        $source = self::server(self::mixedServer());

        $inventory = Inventory::build($source->webspaces('all'), 'all');
        $subscriptions = self::byName($inventory);

        self::assertSame(self::hosted(), $subscriptions['example.test']);
        self::assertSame(self::mailOnly('2', 'mailonly.example.test', ['mailonly.example.test', 'other-mail.example.test']), $subscriptions['mailonly.example.test']);
        // The database Plesk still lists without hosting is backed up.
        self::assertSame(self::mailOnly('3', 'mailweb.example.test', ['mailweb.example.test'], [['type' => 'mysql', 'name' => 'mailweb_old']]), $subscriptions['mailweb.example.test']);
        self::assertSame(self::mailOnly('4', 'webonly.example.test', ['webonly.example.test']), $subscriptions['webonly.example.test']);
        self::assertSame([], $inventory['skipped']);
    }

    public function testWithScopePlanItemsAWebspaceWithoutHostingFollowsItsPlanItems(): void
    {
        $source = self::server(self::mixedServer());

        $inventory = Inventory::build($source->webspaces('plan-items'), 'plan-items');
        $subscriptions = self::byName($inventory);

        self::assertSame(['example.test', 'mailonly.example.test', 'mailweb.example.test'], array_keys($subscriptions));
        self::assertSame(self::hosted(), $subscriptions['example.test']);
        // A mail item gives mail.
        self::assertSame(self::mailOnly('2', 'mailonly.example.test', ['mailonly.example.test', 'other-mail.example.test']), $subscriptions['mailonly.example.test']);
        // A web item on a subscription without hosting gives no files, but
        // its databases.
        self::assertSame(self::mailOnly('3', 'mailweb.example.test', ['mailweb.example.test'], [['type' => 'mysql', 'name' => 'mailweb_old']]), $subscriptions['mailweb.example.test']);
        self::assertSame([
            ['name' => 'webonly.example.test', 'reason' => 'nothing to back up: the subscription has no system user (no web hosting)'],
        ], $inventory['skipped']);
    }

    /**
     * @return array<string, array{0: string, 1: object, 2: array{name: string, reason: string, invalid: true}}>
     */
    public static function unreadableProvider(): array
    {
        $boom = static fn (): RuntimeException => new RuntimeException('boom');

        return [
            'hosting' => ['all', self::webspaceDomain(5, 'broken.example.test', true, [], ['hasHosting' => $boom()]),
                ['name' => 'broken.example.test', 'reason' => 'left out of the backup: Plesk could not report whether it has web hosting (boom)', 'invalid' => true]],
            'plan items' => ['plan-items', self::webspaceDomain(5, 'broken.example.test', false, [], ['getPlanItems' => $boom()]),
                ['name' => 'broken.example.test', 'reason' => 'left out of the backup: Plesk could not report its plan items (boom)', 'invalid' => true]],
            'name' => ['all', self::webspaceDomain(5, 'broken.example.test', true, [], ['getName' => $boom()]),
                ['name' => '', 'reason' => 'the webspace with Plesk id 5 is left out of the backup: Plesk could not report its name (boom)', 'invalid' => true]],
            'id' => ['all', self::webspaceDomain(5, 'broken.example.test', true, [], ['getId' => new \Error('no id')]),
                ['name' => '', 'reason' => 'a webspace is left out of the backup: Plesk could not report its id (no id)', 'invalid' => true]],
        ];
    }

    /**
     * One webspace Plesk cannot report no longer takes the whole inventory
     * down: it is left out and listed in the inventory's skipped list,
     * marked invalid, so the core fails the run for it (exit 1, a failed
     * report row, a failure notice) instead of quietly no longer backing
     * it up; every other subscription is still backed up.
     *
     * @dataProvider unreadableProvider
     * @param array{name: string, reason: string, invalid: true} $note
     */
    public function testAWebspacePleskCannotReportIsLeftOutAndTheRestAreListed(string $scope, object $broken, array $note): void
    {
        $domains = self::mixedServer();
        array_splice($domains, 1, 0, [$broken]);
        $source = self::server($domains);

        $webspaces = $source->webspaces($scope);

        self::assertSame(['example.test', 'mailonly.example.test', 'mailweb.example.test', 'webonly.example.test'], array_column($webspaces, 'name'));
        self::assertSame([$note], $source->notes());
        $inventory = Inventory::build($webspaces, $scope);
        self::assertSame(self::hosted(), self::byName($inventory)['example.test']);
        self::assertSame(self::mailOnly('2', 'mailonly.example.test', ['mailonly.example.test', 'other-mail.example.test']), self::byName($inventory)['mailonly.example.test']);
    }

    /** @return array<string, array{0: string, 1: string}> */
    public static function webCallProvider(): array
    {
        return [
            'system user' => ['getSysUserLogin', 'its system user'],
            'home' => ['getHomePath', 'its home directory'],
        ];
    }

    /**
     * The system user and home are needed for website files only. When
     * Plesk cannot report one of them for a hosted webspace, its mail and
     * databases are still backed up, and the website files are a failure
     * (the core fails the run for it), not a reason to drop the mail too.
     *
     * @dataProvider webCallProvider
     */
    public function testAHostedWebspaceWithoutItsSystemUserOrHomeKeepsMailAndDatabases(string $method, string $what): void
    {
        $source = self::server([
            self::webspaceDomain(1, 'example.test', true, ['relical-mail', 'relical-web'], [$method => new RuntimeException('boom')]),
            self::webspaceDomain(2, 'mailonly.example.test', false, ['relical-mail']),
        ]);

        foreach (['all', 'plan-items'] as $scope) {
            $webspaces = $source->webspaces($scope);
            self::assertSame(['example.test', 'mailonly.example.test'], array_column($webspaces, 'name'), $scope);
            self::assertSame(['', null, null, ''], [$webspaces[0]['sys_user'], $webspaces[0]['uid'], $webspaces[0]['gid'], $webspaces[0]['home']], $scope);

            $inventory = Inventory::build($webspaces, $scope);
            $subscription = self::byName($inventory)['example.test'];
            self::assertSame(['mail', 'db'], $subscription['features'], $scope);
            self::assertSame(['example.test'], $subscription['mail_domains'], $scope);
            self::assertSame([['type' => 'mysql', 'name' => 'example_wp']], $subscription['databases'], $scope);
            self::assertSame([], $subscription['files'], $scope);
            self::assertSame([
                ['name' => 'example.test', 'reason' => 'website files: not backed up: Plesk could not report ' . $what . ' (boom)', 'invalid' => true],
            ], $inventory['skipped'], $scope);
        }
        // The failure is the inventory's to give, which knows whether the
        // subscription's website files are covered at all.
        self::assertSame([], $source->notes());
    }

    /**
     * With scope plan-items, a hosted webspace whose plan does not cover
     * website files (a mail-only plan, or no Relical item) is not failed
     * for website files Plesk cannot report: they were never to be backed
     * up, and a failure would fail every nightly run for nothing.
     *
     * @dataProvider webCallProvider
     */
    public function testWebsiteFilesNotInThePlanAreNoFailureWhenPleskCannotReportThem(string $method, string $what): void
    {
        $source = self::server([
            self::webspaceDomain(1, 'example.test', true, ['relical-mail'], [$method => new RuntimeException('boom')]),
            self::webspaceDomain(2, 'nothing.example.test', true, [], [$method => new RuntimeException('boom')]),
            self::webspaceDomain(3, 'mailonly.example.test', false, ['relical-mail']),
        ]);

        $inventory = Inventory::build($source->webspaces('plan-items'), 'plan-items');

        $subscriptions = self::byName($inventory);
        self::assertSame(['example.test', 'mailonly.example.test'], array_keys($subscriptions));
        self::assertSame(['mail'], $subscriptions['example.test']['features']);
        self::assertSame([], $inventory['skipped'], $what);
        self::assertSame([], $source->notes(), $what);
    }

    public function testNoApiRpcCallNamesAWebspaceThatWasLeftOut(): void
    {
        $requests = [];
        $source = new PleskSource(
            static fn (): array => [
                self::webspaceDomain(1, 'example.test', true),
                self::webspaceDomain(5, 'broken.example.test', true, [], ['hasHosting' => new RuntimeException('boom')]),
            ],
            static function (string $request) use (&$requests): SimpleXMLElement {
                $requests[] = $request;

                return self::rpc($request);
            },
            static fn (string $login) => ['uid' => 10001, 'gid' => 1004]
        );

        self::assertSame(['example.test'], array_column($source->webspaces('all'), 'name'));
        self::assertNotSame([], $requests);
        foreach ($requests as $request) {
            self::assertStringNotContainsString('>5<', $request);
        }
    }

    public function testWhenNoWebspaceCanBeReportedTheInventoryFails(): void
    {
        $source = new PleskSource(
            static fn (): array => [self::webspaceDomain(5, 'broken.example.test', true, [], ['hasHosting' => new RuntimeException('boom')])],
            static function (string $request): SimpleXMLElement {
                throw new RuntimeException('no API-RPC call is needed');
            }
        );

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Plesk could not report any webspace (1 tried); the first: broken.example.test left out of the backup: Plesk could not report whether it has web hosting (boom)');
        $source->webspaces('all');
    }

    public function testAServerWithoutWebspacesStillGivesAnEmptyInventory(): void
    {
        $source = new PleskSource(
            static fn (): array => [],
            static function (string $request): SimpleXMLElement {
                throw new RuntimeException('no API-RPC call is needed');
            }
        );

        self::assertSame([], $source->webspaces('all'));
        self::assertSame([], $source->notes());
    }
}
