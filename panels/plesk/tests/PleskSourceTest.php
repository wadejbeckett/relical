<?php

declare(strict_types=1);

namespace Noiz\Relical\Tests;

use Exception;
use Noiz\Relical\ArchiveSettings;
use Noiz\Relical\EffectiveSettings;
use Noiz\Relical\Inventory;
use Noiz\Relical\Paths;
use Noiz\Relical\PleskSource;
use Noiz\Relical\Settings;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use SimpleXMLElement;

final class PleskSourceTest extends TestCase
{
    private const ITEM_MAIL = 'urn:ext:relical:plan-item-sdk:relical-mail';
    private const ITEM_WEB = 'urn:ext:relical:plan-item-sdk:relical-web';
    private const G5 = '5a5a5a5a-0000-4000-8000-000000000005';
    private const G51 = '5b5b5b5b-0000-4000-8000-000000000051';

    public function testASubdomainWithoutMailServiceIsNotAProblem(): void
    {
        // What Plesk 18.0.81 answers for a subdomain (Docker Plesk test).
        self::assertTrue(PleskSource::hasNoMailService('There is no DSMail service for domain with id = 2'));
        self::assertFalse(PleskSource::hasNoMailService('Mail service is temporarily unavailable'));
        self::assertFalse(PleskSource::hasNoMailService(''));
    }

    private static function source(PleskStandIn $plesk): PleskSource
    {
        return new PleskSource(
            static fn (): array => $plesk->domains(),
            static fn (string $request): SimpleXMLElement => $plesk->rpc($request),
            static fn (string $login) => preg_match('/^u[0-9]+$/', $login) === 1 ? ['uid' => 10000 + (int) substr($login, 1), 'gid' => 1004] : false,
            static fn (string $by, string $value): object => $plesk->client($by, $value)
        );
    }

    /** The archive settings of a server where nothing is set: the plan item switches archiving on. */
    private static function archive(): ArchiveSettings
    {
        return new ArchiveSettings(EffectiveSettings::fromSettings(new Settings(static fn (string $name, ?string $default): ?string => $default)));
    }

    /**
     * The small server most tests use: webspace 1 example.test (web
     * hosting, database example_wp, the subdomain shop.example.test with
     * id 12), 2 mailonly.example.test (no hosting, the addon domain
     * other-mail.example.test with id 13), 3 mailweb.example.test (no
     * hosting, an old database still listed), 4 webonly.example.test (no
     * hosting). Mail is on everywhere.
     */
    private static function mixed(): PleskStandIn
    {
        return (new PleskStandIn())
            ->add(1, ['name' => 'example.test', 'hosting' => true, 'items' => [self::ITEM_MAIL, self::ITEM_WEB], 'databases' => ['example_wp'],
                'children' => [[12, 'shop.example.test', 'aedec7aa-4b4f-4b70-9528-2dd8d530837f', 0]]])
            ->add(2, ['name' => 'mailonly.example.test', 'items' => [self::ITEM_MAIL], 'children' => [[13, 'other-mail.example.test', 'bfefd8bb-5c50-4c81-8639-3ee9e641948a', 0]]])
            ->add(3, ['name' => 'mailweb.example.test', 'items' => [self::ITEM_MAIL, self::ITEM_WEB], 'databases' => ['mailweb_old']])
            ->add(4, ['name' => 'webonly.example.test', 'items' => [self::ITEM_WEB]]);
    }

    /**
     * @param array<string, mixed> $inventory
     * @return array<string, array<string, mixed>> name => subscription
     */
    private static function byName(array $inventory): array
    {
        return array_column($inventory['subscriptions'], null, 'name');
    }

    /** @return array<string, array{0: string}> */
    public static function scopeProvider(): array
    {
        return ['scope all' => ['all'], 'scope plan-items' => ['plan-items']];
    }

    /**
     * No pm_Domain::getPlanItems() in any scope: from the command line each
     * call logs two error lines in panel.log (the pilot's finding P1). The
     * plan items come from the bulk webspace read instead.
     *
     * @dataProvider scopeProvider
     */
    public function testNoPlanItemsAreReadPerWebspace(string $scope): void
    {
        $plesk = self::mixed();

        $webspaces = self::source($plesk)->webspaces($scope);

        self::assertSame(0, $plesk->planItemCalls);
        self::assertSame(['example.test', 'mailonly.example.test', 'mailweb.example.test', 'webonly.example.test'], array_column($webspaces, 'name'));
        self::assertSame(
            $scope === 'all' ? [[], [], [], []] : [['relical-mail', 'relical-web'], ['relical-mail'], ['relical-mail', 'relical-web'], ['relical-web']],
            array_column($webspaces, 'plan_items')
        );
        $planItems = array_values(array_filter($plesk->requests, static fn (string $r): bool => str_contains($r, '<plan-items/>')));
        self::assertCount($scope === 'all' ? 0 : 1, $planItems, 'the plan-items dataset only when the scope needs it');
    }

    /**
     * A few requests per 200 webspaces, whatever the number of webspaces:
     * one webspace read, two site reads, one read of the statistics of
     * the webspaces without additional domains (here all of them), the
     * plan lists, one mail read (per 200 domains), one database read and
     * the local server.
     */
    public function testTheReadsAreInBulk(): void
    {
        $plesk = new PleskStandIn();
        for ($id = 1; $id <= 450; $id++) {
            $plesk->add($id, ['items' => [self::ITEM_MAIL], 'owner' => ['id' => $id % 2 === 0 ? '5' : '6']]);
        }

        $webspaces = self::source($plesk)->webspaces('plan-items');

        self::assertCount(450, $webspaces);
        self::assertSame(0, $plesk->planItemCalls);
        self::assertSame(6, $plesk->count('webspace'));
        self::assertSame(6, $plesk->count('site'));
        self::assertSame(1, $plesk->count('service-plan'));
        self::assertSame(1, $plesk->count('service-plan-addon'));
        self::assertSame(3, $plesk->count('mail'));
        self::assertSame(3, $plesk->count('database'));
        self::assertSame(1, $plesk->count('db_server'));
        self::assertSame(['id:6', 'id:5'], $plesk->lookups, 'one account lookup per distinct owner');
        self::assertSame(0, $plesk->count('reseller'), 'no reseller read when every plan is read');
    }

    public function testEachWebspaceCarriesWhatArchivingNeeds(): void
    {
        $plesk = self::mixed();

        $webspaces = array_column(self::source($plesk)->webspaces('plan-items'), null, 'name');

        $w = $webspaces['example.test'];
        self::assertSame('00000001-0000-4000-8000-000000000001', $w['guid']);
        self::assertSame(0, $w['status']);
        self::assertSame(['id' => '5', 'login' => 'cust1', 'type' => 'customer'], $w['owner']);
        self::assertSame('', $w['owner_error']);
        self::assertSame([
            ['id' => 1, 'name' => 'example.test', 'guid' => '00000001-0000-4000-8000-000000000001', 'status' => 0, 'main' => true, 'mail' => true],
            ['id' => 12, 'name' => 'shop.example.test', 'guid' => 'aedec7aa-4b4f-4b70-9528-2dd8d530837f', 'status' => 0, 'main' => false, 'mail' => true],
        ], $w['domains']);
        self::assertSame(['example.test', 'shop.example.test'], $w['mail_domains']);
        self::assertSame([], self::source(self::mixed())->notes());
    }

    /**
     * A1: a customer's subscription names its owner by owner-id, the
     * administrator's by owner-login; both give the owner's client id,
     * and the type comes from the account.
     */
    public function testTheOwnerReadsTheSameThroughBothForms(): void
    {
        $byId = (new PleskStandIn())->add(1, ['owner' => ['id' => '5']]);
        $byLogin = (new PleskStandIn())->add(1, ['owner' => ['login' => 'cust1']]);
        $admin = (new PleskStandIn())->add(1, ['owner' => ['login' => 'admin']]);
        $reseller = (new PleskStandIn())->add(1, ['owner' => ['id' => '9']]);

        self::assertSame(['id' => '5', 'login' => 'cust1', 'type' => 'customer'], self::source($byId)->webspaces('all')[0]['owner']);
        self::assertSame(['id' => '5', 'login' => 'cust1', 'type' => 'customer'], self::source($byLogin)->webspaces('all')[0]['owner']);
        self::assertSame(['id' => '1', 'login' => 'admin', 'type' => 'admin'], self::source($admin)->webspaces('all')[0]['owner']);
        self::assertSame(['id' => '9', 'login' => 'res1', 'type' => 'reseller'], self::source($reseller)->webspaces('all')[0]['owner']);
        self::assertSame(['login:admin'], $admin->lookups);
    }

    /** F33, F34: a change of owner to the administrator and back keeps the GUIDs; the owner follows. */
    public function testAChangeOfOwnerToTheAdministratorAndBack(): void
    {
        $plesk = (new PleskStandIn())->add(1, ['children' => [[2, 'sub.example.test', 'aedec7aa-4b4f-4b70-9528-2dd8d530837f', 0]]]);
        $before = self::source($plesk)->webspaces('all')[0];
        $plesk->webspaces[1]['owner'] = ['login' => 'admin'];
        $admin = self::source($plesk)->webspaces('all')[0];
        $plesk->webspaces[1]['owner'] = ['id' => '5'];
        $back = self::source($plesk)->webspaces('all')[0];

        self::assertSame('5', $before['owner']['id']);
        self::assertSame('1', $admin['owner']['id']);
        self::assertSame('admin', $admin['owner']['type']);
        self::assertSame($before['owner'], $back['owner']);
        self::assertSame(array_column($before['domains'], 'guid'), array_column($admin['domains'], 'guid'));
    }

    public function testAnOwnerPleskCannotReportIsGivenWithItsReason(): void
    {
        $none = (new PleskStandIn())->add(1, ['owner' => []]);
        $unknown = (new PleskStandIn())->add(1, ['owner' => ['id' => '77']]);

        $a = self::source($none)->webspaces('all')[0];
        $b = self::source($unknown)->webspaces('all')[0];

        self::assertNull($a['owner']);
        self::assertSame('Plesk gave neither owner-id nor owner-login', $a['owner_error']);
        self::assertNull($b['owner']);
        self::assertSame('the account with id 77: no such account', $b['owner_error']);
    }

    /**
     * A subscription that follows its plans carries its own items and its
     * plans'; a customised one (locked, A2) only its own, though its plan
     * still carries the item removed from it by hand (F11, F12).
     */
    public function testPlanItemsOfSynchronisedAndCustomisedSubscriptions(): void
    {
        $plesk = (new PleskStandIn())
            ->add(1, ['items' => []])
            ->add(2, ['items' => [], 'locked' => true])
            ->add(3, ['items' => [], 'synchronized' => false])
            ->add(4, ['items' => [self::ITEM_WEB, 'urn:ext:other:plan-item-sdk:relical-mail']]);
        $plesk->addons[PleskStandIn::ADDON] = [self::ITEM_MAIL];
        $plesk->webspaces[1]['plans'] = [PleskStandIn::PLAN, PleskStandIn::ADDON];
        $plesk->webspaces[2]['plans'] = [PleskStandIn::PLAN, PleskStandIn::ADDON];
        $plesk->webspaces[3]['plans'] = [PleskStandIn::PLAN, PleskStandIn::ADDON];

        $items = array_column(self::source($plesk)->webspaces('plan-items'), 'plan_items', 'id');

        self::assertSame(['relical-mail'], $items[1], 'the add-on plan carries the item');
        self::assertSame([], $items[2], 'locked: its own items only');
        self::assertSame([], $items[3], 'not synchronised: its own items only');
        self::assertSame(['relical-web'], $items[4], "another extension's item of the same key is not Relical's");
        $planReads = array_values(array_filter($plesk->requests, static fn (string $r): bool => str_starts_with($r, '<service-plan')));
        self::assertSame([
            '<service-plan><get><filter><guid>' . PleskStandIn::PLAN . '</guid><guid>' . PleskStandIn::ADDON . '</guid></filter></get></service-plan>',
            '<service-plan-addon><get><filter><guid>' . PleskStandIn::PLAN . '</guid><guid>' . PleskStandIn::ADDON . '</guid></filter></get></service-plan-addon>',
        ], $planReads);
    }

    /**
     * A plan list that cannot be read even one GUID at a time leaves out
     * the subscriptions that follow that plan (their items are unknown),
     * naming their GUIDs; a customised subscription does not need it.
     */
    public function testAPlanThatCannotBeReadLeavesOutTheSubscriptionsOnIt(): void
    {
        $plesk = (new PleskStandIn())
            ->add(1, ['items' => [self::ITEM_MAIL]])
            ->add(2, ['items' => [self::ITEM_MAIL], 'locked' => true]);
        $plesk->fail = static fn (string $r): ?string => str_starts_with($r, '<service-plan-addon>') ? 'busy' : null;

        $source = self::source($plesk);

        self::assertSame([2], array_column($source->webspaces('plan-items'), 'id'));
        self::assertSame([[
            'name' => 'w1.example.test',
            'reason' => 'left out of the backup: Plesk could not report its plan items (the plan ' . PleskStandIn::PLAN . ': Plesk API-RPC error: busy)',
            'invalid' => true,
            'id' => '1',
            'guids' => ['00000001-0000-4000-8000-000000000001'],
        ]], $source->notes());
        self::assertSame(['00000001-0000-4000-8000-000000000001' => 'w1.example.test'], $source->domainNames());
    }

    /**
     * The webspace answer Plesk gave for a customised subscription (I2b,
     * F11): locked true, synchronized true. Asked without the plan-items
     * dataset, as I2b asked; with scope plan-items such an answer leaves
     * the webspace out, since its items are unknown.
     */
    public function testTheCustomisedAnswerOfTheImage(): void
    {
        $xml = (string) file_get_contents(__DIR__ . '/fixtures/contract/api/plesk-xml/webspace-get-customised-response.xml');
        $plesk = (new PleskStandIn())->add(1, ['name' => 'example.test', 'owner' => ['id' => '2']]);
        $plesk->accounts['id:2'] = ['id' => '2', 'login' => 'cust1', 'type' => 'customer'];
        $rpc = static fn (string $request): SimpleXMLElement => str_starts_with($request, '<webspace><get>') && !str_contains($request, '<stat/>') ? new SimpleXMLElement($xml) : $plesk->rpc($request);
        $source = static fn (): PleskSource => new PleskSource(static fn (): array => $plesk->domains(), $rpc, static fn () => false, static fn (string $by, string $v): object => $plesk->client($by, $v));

        $all = $source()->webspaces('all')[0];
        self::assertSame('9b034f3f-e725-481e-90c2-48960bd2916e', $all['guid']);
        self::assertSame(['id' => '2', 'login' => 'cust1', 'type' => 'customer'], $all['owner']);
        self::assertSame(0, $all['status']);

        $s = $source();
        try {
            $s->webspaces('plan-items');
            self::fail('the only webspace was left out, so the inventory fails');
        } catch (RuntimeException $e) {
            self::assertStringStartsWith('Plesk could not report any webspace (1 tried)', $e->getMessage());
        }
        self::assertSame([[
            'name' => 'example.test',
            'reason' => 'left out of the backup: Plesk could not report its plan items (the answer has no plan-items)',
            'invalid' => true,
            'id' => '1',
            'guids' => ['9b034f3f-e725-481e-90c2-48960bd2916e'],
        ]], $s->notes());
    }

    /** The answers of inventory-reads.sh: the plan-items dataset of a synchronised and of a locked subscription. */
    public function testThePlanItemsAnswersOfTheImage(): void
    {
        $dir = __DIR__ . '/fixtures/contract/api/plesk-xml/';
        $synced = new SimpleXMLElement((string) file_get_contents($dir . 'inventory-webspace-get-response.xml'));
        $locked = new SimpleXMLElement((string) file_get_contents($dir . 'inventory-webspace-get-locked-response.xml'));

        self::assertSame(['urn:ext:relicalfacts:plan-item-sdk:facts-item'], array_map('strval', $synced->xpath('//data/plan-items/item/name')));
        self::assertSame('false', (string) $synced->xpath('//subscription/locked')[0]);
        self::assertSame([], $locked->xpath('//data/plan-items/item'));
        self::assertCount(1, $locked->xpath('//data/plan-items'), 'an empty plan-items element, not none');
        self::assertSame('true', (string) $locked->xpath('//subscription/locked')[0]);
        $parent = new SimpleXMLElement((string) file_get_contents($dir . 'inventory-site-get-parent-response.xml'));
        $main = new SimpleXMLElement((string) file_get_contents($dir . 'inventory-site-get-main-response.xml'));
        $webspaceId = (string) $synced->xpath('//result/id')[0];
        self::assertNotContains($webspaceId, array_map('strval', $parent->xpath('//result/id')), 'a parent-id read does not list the main domain');
        self::assertSame([$webspaceId], array_map('strval', $main->xpath('//result/id')));
        self::assertSame((string) $synced->xpath('//gen_info/guid')[0], (string) $main->xpath('//gen_info/guid')[0]);
    }

    /**
     * The image's own answers to the webspace, site and mail reads bind
     * its subdomain to its webspace (`filter-id` and `webspace-id` agree),
     * and its "no DSMail service" answer, which has no site-id, reads as
     * mail off and no problem.
     */
    public function testTheInventoryReadsOfTheImage(): void
    {
        $dir = __DIR__ . '/fixtures/contract/api/plesk-xml/';
        $plesk = (new PleskStandIn())->add(1, ['name' => 'example.test', 'owner' => ['id' => '2']]);
        $plesk->accounts['id:2'] = ['id' => '2', 'login' => 'cust1', 'type' => 'customer'];
        $answers = [
            '<webspace><get>' => 'inventory-webspace-get-response.xml',
            '<site><get><filter><parent-id>' => 'inventory-site-get-parent-response.xml',
            '<site><get><filter><id>' => 'inventory-site-get-main-response.xml',
            '<mail><get_prefs>' => 'inventory-mail-get-prefs-response.xml',
        ];
        $rpc = static function (string $request) use ($plesk, $answers, $dir): SimpleXMLElement {
            foreach ($answers as $start => $file) {
                if (str_starts_with($request, $start)) {
                    return new SimpleXMLElement((string) file_get_contents($dir . $file));
                }
            }

            return $plesk->rpc($request);
        };
        $source = new PleskSource(static fn (): array => $plesk->domains(), $rpc, static fn () => false, static fn (string $by, string $v): object => $plesk->client($by, $v));

        $webspaces = $source->webspaces('all');

        self::assertCount(1, $webspaces);
        self::assertSame([
            ['id' => 1, 'name' => 'example.test', 'guid' => 'c92832c0-a9f7-490d-927a-7e69c32a7406', 'status' => 0, 'main' => true, 'mail' => true],
            ['id' => 2, 'name' => 'sub.example.test', 'guid' => '669dbe3f-73d7-4fe6-8db0-2b8b9b40b030', 'status' => 0, 'main' => false, 'mail' => false],
        ], $webspaces[0]['domains']);
        self::assertSame(['example.test'], $webspaces[0]['mail_domains']);
        self::assertSame([], $source->notes());
    }

    /**
     * A3: the main domain's own site status is read with the domains; a
     * webspace at 0 with its main domain at 16 or a subdomain at 2 shows
     * both, and a main domain Plesk did not answer for has no status.
     */
    public function testSiteStatusesAreRead(): void
    {
        $plesk = (new PleskStandIn())
            ->add(1, ['main_status' => 16, 'children' => [[2, 'sub.w1.example.test', 'aedec7aa-4b4f-4b70-9528-2dd8d530837f', 2]]])
            ->add(3, ['main_status' => null]);

        $source = self::source($plesk);
        $webspaces = array_column($source->webspaces('all'), null, 'id');

        self::assertSame(0, $webspaces[1]['status']);
        self::assertSame([16, 2], array_column($webspaces[1]['domains'], 'status'));
        self::assertNull($webspaces[3]['domains'][0]['status']);
        self::assertSame([['name' => 'w3.example.test', 'reason' => 'Plesk did not report the status of the domain; its email archiving is frozen until it does']], $source->notes());
    }

    /** Were a parent-id read to list the main domain too, it would still be listed once, as the main domain. */
    public function testTheMainDomainIsListedOnce(): void
    {
        $plesk = (new PleskStandIn())->add(1, ['main_status' => 16, 'children' => [[2, 'sub.w1.example.test', 'aedec7aa-4b4f-4b70-9528-2dd8d530837f', 0]]]);
        $plesk->parentListsMain = true;

        $domains = self::source($plesk)->webspaces('all')[0]['domains'];

        self::assertSame([[1, true, 16], [2, false, 0]], array_map(static fn (array $d): array => [$d['id'], $d['main'], $d['status']], $domains));
    }

    /**
     * Ruling 4: a chunk whose request fails is read again one id at a
     * time; a webspace that still cannot be read is left out with a
     * failure entry with its id and no GUIDs, and the others are kept.
     */
    public function testAFailedChunkIsReadAgainOneByOne(): void
    {
        $plesk = new PleskStandIn();
        for ($id = 1; $id <= 5; $id++) {
            $plesk->add($id, []);
        }
        $plesk->fail = static fn (string $r): ?string => str_starts_with($r, '<webspace><get>') && !str_contains($r, '<stat/>') && (substr_count($r, '<id>') > 1 || str_contains($r, '<id>3</id>')) ? 'internal error' : null;

        $source = self::source($plesk);
        $webspaces = $source->webspaces('all');

        self::assertSame([1, 2, 4, 5], array_column($webspaces, 'id'));
        self::assertSame([[
            'name' => 'w3.example.test',
            'reason' => 'left out of the backup: Plesk could not report it (Plesk API-RPC error: internal error)',
            'invalid' => true,
            'id' => '3',
        ]], $source->notes());
        $reads = array_filter($plesk->requests, static fn (string $r): bool => str_starts_with($r, '<webspace><get>') && !str_contains($r, '<stat/>'));
        self::assertCount(6, $reads, 'the chunk, then each of its five ids');
    }

    public function testAWebspaceWhoseDomainsCannotBeReadIsLeftOutWithoutGuids(): void
    {
        $plesk = (new PleskStandIn())->add(1, [])->add(2, []);
        $plesk->fail = static fn (string $r): ?string => str_contains($r, '<parent-id>2</parent-id>') ? 'busy' : null;

        $source = self::source($plesk);

        self::assertSame([1], array_column($source->webspaces('all'), 'id'));
        self::assertSame([[
            'name' => 'w2.example.test',
            'reason' => 'left out of the backup: Plesk could not report its additional domains (Plesk API-RPC error: busy)',
            'invalid' => true,
            'id' => '2',
        ]], $source->notes());
    }

    /**
     * A per-result error other than "not found" (1013) in the bulk
     * webspace read is a failure for that webspace alone, naming its id
     * and no GUIDs, so the core holds none of its domains' archives.
     */
    public function testAWebspaceTheBulkReadAnswersWithAnErrorIsLeftOutWithoutGuids(): void
    {
        $plesk = (new PleskStandIn())->add(1, [])->add(2, ['error' => ['1000', 'Internal error']])->add(3, []);

        $source = self::source($plesk);

        self::assertSame([1, 3], array_column($source->webspaces('all'), 'id'));
        self::assertSame([[
            'name' => 'w2.example.test',
            'reason' => 'left out of the backup: Plesk could not report it (Internal error)',
            'invalid' => true,
            'id' => '2',
        ]], $source->notes());
    }

    /**
     * A per-result error other than "not found" (1013) in the site read by
     * parent-id leaves its webspace out, naming its id and no GUIDs: an
     * additional domain must never be dropped from the inventory while
     * the rest of its webspace is listed.
     */
    public function testAWebspaceWhoseDomainReadAnswersWithAnErrorIsLeftOutWithoutGuids(): void
    {
        $plesk = (new PleskStandIn())
            ->add(17, ['name' => 'example.test', 'children' => [[23, 'shop.example.test', 'aedec7aa-4b4f-4b70-9528-2dd8d530837f', 0]], 'site_error' => ['1000', 'Internal error']])
            ->add(30, ['children' => [[31, 'sub.w30.example.test', 'bfefd8bb-5c50-4c81-8639-3ee9e641948a', 0]]]);

        $source = self::source($plesk);
        $webspaces = $source->webspaces('all');

        self::assertSame([30], array_column($webspaces, 'id'));
        self::assertSame(['w30.example.test', 'sub.w30.example.test'], array_column($webspaces[0]['domains'], 'name'));
        self::assertSame([[
            'name' => 'example.test',
            'reason' => 'left out of the backup: Plesk could not report its additional domains (Internal error)',
            'invalid' => true,
            'id' => '17',
        ]], $source->notes());
    }

    /**
     * @return array<string, array{0: string|int, 1: list<int>, 2: list<array<string, mixed>>}>
     */
    public static function unboundSiteAnswerProvider(): array
    {
        $out = static fn (string $id, string $name, string $why): array => ['name' => $name, 'reason' => 'left out of the backup: Plesk could not report its additional domains (' . $why . ')', 'invalid' => true, 'id' => $id];

        return [
            'no webspace-id' => ['no webspace-id', [30], [$out('17', 'example.test', 'Plesk gave the domain shop.example.test under the webspace id ""')]],
            'another webspace' => [30, [30], [$out('17', 'example.test', 'Plesk gave the domain shop.example.test under the webspace id "30"')]],
            'neither id' => ['neither', [], []],
            'no filter-id' => ['no filter-id', [17, 30], []],
        ];
    }

    /**
     * Every domain the site read by parent-id gives is bound to the
     * webspace it was asked for (its `filter-id`, which must equal its
     * `webspace-id`). A webspace that got no answer, or an answer that
     * cannot be bound to it, is left out without GUIDs instead of being
     * listed without its additional domains; a domain that names neither
     * id leaves out every webspace of the read (and so fails the
     * inventory). Without `filter-id`, `webspace-id` binds it.
     *
     * @dataProvider unboundSiteAnswerProvider
     * @param list<int>                  $listed
     * @param list<array<string, mixed>> $notes
     */
    public function testADomainAnswerThatCannotBeBoundLeavesItsWebspaceOut(string|int $answer, array $listed, array $notes): void
    {
        $plesk = (new PleskStandIn())
            ->add(17, ['name' => 'example.test', 'children' => [[23, 'shop.example.test', 'aedec7aa-4b4f-4b70-9528-2dd8d530837f', 0]], 'site_answer' => $answer])
            ->add(30, ['children' => [[31, 'sub.w30.example.test', 'bfefd8bb-5c50-4c81-8639-3ee9e641948a', 0]]]);
        $source = self::source($plesk);

        if ($listed === []) {
            $this->expectException(RuntimeException::class);
            $this->expectExceptionMessage('Plesk could not report any webspace (2 tried); the first: example.test left out of the backup: Plesk could not report its additional domains (Plesk gave the domain shop.example.test without the webspace it belongs to)');
        }
        $webspaces = array_column($source->webspaces('all'), null, 'id');

        self::assertSame($listed, array_keys($webspaces));
        self::assertSame(['w30.example.test', 'sub.w30.example.test'], array_column($webspaces[30]['domains'], 'name'));
        if (isset($webspaces[17])) {
            self::assertSame(['example.test', 'shop.example.test'], array_column($webspaces[17]['domains'], 'name'));
        }
        self::assertSame($notes, $source->notes());
    }

    /**
     * Plesk answers a site read by parent-id with no result at all for a
     * webspace that has no additional domains (with or without web hosting:
     * fixture inventory-site-get-parent-none-response.xml, recorded by
     * tests/docker/run.sh). Such a webspace is listed with its main domain
     * alone: a mail-only customer without subdomains, or any subscription
     * without them, is not left out of the backup.
     */
    public function testAWebspaceWithoutAdditionalDomainsIsListedWithItsMainDomain(): void
    {
        $plesk = (new PleskStandIn())
            ->add(17, ['name' => 'example.test', 'hosting' => false])
            ->add(30, []);
        $source = self::source($plesk);

        $webspaces = array_column($source->webspaces('all'), null, 'id');

        self::assertSame([17, 30], array_keys($webspaces));
        self::assertSame(['example.test'], array_column($webspaces[17]['domains'], 'name'));
        self::assertSame(['w30.example.test'], array_column($webspaces[30]['domains'], 'name'));
        self::assertSame([], $source->notes());
    }

    /**
     * Silence in the site read by parent-id is "no additional domains"
     * only when the webspace's statistics count no subdomain and no
     * domain besides the main one. A webspace Plesk leaves out of that
     * answer while it has a subdomain, or whose statistics cannot be read,
     * is left out without GUIDs (as before amendment A12), so its
     * subdomain is never read as no longer live.
     *
     * @dataProvider silentParentProvider
     * @param array<string, mixed> $webspace
     */
    public function testSilenceByParentIdIsCheckedAgainstTheWebspaceStatistics(array $webspace, ?string $why): void
    {
        $plesk = (new PleskStandIn())
            ->add(17, ['name' => 'example.test', 'site_answer' => 'missing'] + $webspace)
            ->add(30, []);
        $source = self::source($plesk);

        $webspaces = array_column($source->webspaces('all'), null, 'id');

        if ($why === null) {
            self::assertSame([17, 30], array_keys($webspaces));
            self::assertSame(['example.test'], array_column($webspaces[17]['domains'], 'name'));
            self::assertSame([], $source->notes());

            return;
        }
        self::assertSame([30], array_keys($webspaces));
        self::assertSame([['name' => 'example.test', 'reason' => 'left out of the backup: Plesk could not report its additional domains (' . $why . ')', 'invalid' => true, 'id' => '17']], $source->notes());
    }

    /** @return array<string, array{0: array<string, mixed>, 1: ?string}> */
    public static function silentParentProvider(): array
    {
        $sub = [[23, 'sub.example.test', 'aedec7aa-4b4f-4b70-9528-2dd8d530837f', 0]];
        $silent = 'the site read gave none, but Plesk counts %s';

        return [
            'no additional domains' => [[], null],
            'a subdomain left out of the answer' => [['children' => $sub], sprintf($silent, '1 subdomains and 1 domains')],
            'an add-on domain left out of the answer' => [['stat' => [0, 2]], sprintf($silent, '0 subdomains and 2 domains')],
            'no domain at all' => [['stat' => [0, 0]], null],
            'statistics missing from the answer' => [['stat' => 'missing'], 'the site read gave none, and its statistics are missing from the answer'],
            'a result without statistics' => [['stat' => 'no stat'], 'the site read gave none, and its statistics have no subdom or domains'],
            'statistics refused' => [['stat' => ['1000', 'Internal error', 'error']], 'the site read gave none, and its statistics could not be read: Internal error'],
        ];
    }

    /** The statistics are read in bulk, and only for the webspaces the site read was silent about. */
    public function testTheStatisticsAreReadOnlyForSilentWebspaces(): void
    {
        $plesk = (new PleskStandIn())
            ->add(17, ['children' => [[23, 'sub.w17.example.test', 'aedec7aa-4b4f-4b70-9528-2dd8d530837f', 0]]])
            ->add(30, [])
            ->add(31, []);

        self::assertCount(3, self::source($plesk)->webspaces('all'));

        $stats = array_values(array_filter($plesk->requests, static fn (string $r): bool => str_contains($r, '<stat/>')));
        self::assertSame(['<webspace><get><filter><id>30</id><id>31</id></filter><dataset><stat/></dataset></get></webspace>'], $stats);
    }

    /** A statistics request that fails as a whole is read again per webspace; one that still fails is left out alone. */
    public function testAFailedStatisticsReadLeavesOutOnlyItsWebspace(): void
    {
        $plesk = (new PleskStandIn())->add(30, [])->add(31, []);
        $plesk->fail = static fn (string $r): ?string => str_contains($r, '<stat/>') && str_contains($r, '<id>31</id>') ? 'busy' : null;
        $source = self::source($plesk);

        self::assertSame([30], array_column($source->webspaces('all'), 'id'));
        self::assertSame([['name' => 'w31.example.test', 'reason' => 'left out of the backup: Plesk could not report its additional domains (the site read gave none, and its statistics could not be read: Plesk API-RPC error: busy)', 'invalid' => true, 'id' => '31']], $source->notes());
    }

    public function testAWebspaceDeletedDuringTheReadIsANote(): void
    {
        $plesk = (new PleskStandIn())->add(1, [])->add(2, []);
        $rpc = static function (string $request) use ($plesk): SimpleXMLElement {
            if (str_starts_with($request, '<webspace><get>')) {
                unset($plesk->webspaces[2]);
            }

            return $plesk->rpc($request);
        };
        $source = new PleskSource(static fn (): array => $plesk->domains(), $rpc, static fn () => false, static fn (string $by, string $v): object => $plesk->client($by, $v));

        self::assertSame([1], array_column($source->webspaces('all'), 'id'));
        self::assertSame([['name' => 'w2.example.test', 'reason' => 'left out of the backup: Plesk no longer lists the webspace (Webspace does not exist)']], $source->notes());
    }

    /**
     * Mail is off only when Plesk says so: `mailservice` false, or its "no
     * DSMail service" answer naming the domain. An error result (which
     * Plesk gives without a site-id) and a domain missing from the answer
     * leave the status unknown (null), with a note.
     */
    public function testMailStatusesPerDomain(): void
    {
        $plesk = (new PleskStandIn())->add(1, ['children' => [
            [2, 'a.w1.example.test', 'aedec7aa-4b4f-4b70-9528-2dd8d530837f', 0],
            [3, 'b.w1.example.test', 'bfefd8bb-5c50-4c81-8639-3ee9e641948a', 0],
            [4, 'c.w1.example.test', 'c0f0e9cc-6d61-4d92-974a-4ff0f752a59b', 0],
            [5, 'd.w1.example.test', 'd1a1f0dd-7e72-4ea3-a85c-5a01a863b6ad', 0],
        ], 'mail' => [2 => false, 3 => 'error', 4 => 'none', 5 => 'missing']]);

        $source = self::source($plesk);
        $w = $source->webspaces('all')[0];

        self::assertSame([true, false, null, false, null], array_column($w['domains'], 'mail'));
        self::assertSame(['w1.example.test'], $w['mail_domains']);
        self::assertSame([
            ['name' => 'b.w1.example.test', 'reason' => 'mail status: Plesk did not report it (the answer has errors that name no domain: Mail service is temporarily unavailable)'],
            ['name' => 'd.w1.example.test', 'reason' => 'mail status: Plesk did not report it (the answer has errors that name no domain: Mail service is temporarily unavailable)'],
        ], $source->notes());
    }

    /** A domain missing from an answer without errors is unknown too. */
    public function testADomainMissingFromTheMailAnswerIsUnknown(): void
    {
        $plesk = (new PleskStandIn())->add(1, ['mail' => [1 => 'missing']]);

        $source = self::source($plesk);
        $w = $source->webspaces('all')[0];

        self::assertNull($w['domains'][0]['mail']);
        self::assertSame([], $w['mail_domains']);
        self::assertSame([['name' => 'w1.example.test', 'reason' => 'mail status: Plesk did not report it (it is missing from the answer)']], $source->notes());
    }

    /**
     * An ok result without `mailservice` does not say mail is off, and an
     * error result whose text names the domain, other than "no DSMail
     * service", does not either: both leave the status unknown with a note.
     */
    public function testMailIsOffOnlyWhenPleskSaysSo(): void
    {
        $plesk = (new PleskStandIn())->add(1, ['children' => [
            [2, 'a.w1.example.test', 'aedec7aa-4b4f-4b70-9528-2dd8d530837f', 0],
            [3, 'b.w1.example.test', 'bfefd8bb-5c50-4c81-8639-3ee9e641948a', 0],
            [4, 'c.w1.example.test', 'c0f0e9cc-6d61-4d92-974a-4ff0f752a59b', 0],
        ], 'mail' => [2 => 'no mailservice', 3 => 'error with id', 4 => 'none']]);

        $source = self::source($plesk);
        $w = $source->webspaces('all')[0];

        self::assertSame([true, null, null, false], array_column($w['domains'], 'mail'));
        self::assertSame([
            ['name' => 'a.w1.example.test', 'reason' => 'mail status: Plesk did not report it (the answer has no mailservice)'],
            ['name' => 'b.w1.example.test', 'reason' => 'mail status: Plesk did not report it: Mail service is temporarily unavailable for domain with id = 3'],
        ], $source->notes());
    }

    /** @return array<string, array{0: string}> */
    public static function unknownMailProvider(): array
    {
        return [
            'an error result' => ['error'],
            'an error result naming the domain' => ['error with id'],
            'an ok result without mailservice' => ['no mailservice'],
            'no result' => ['missing'],
        ];
    }

    /**
     * An archived domain whose mail status Plesk did not give is a
     * failure (the nightly and hourly units report it), not the plain
     * note of a domain that has no mail service.
     *
     * @dataProvider unknownMailProvider
     */
    public function testAnArchivedDomainWhoseMailStatusIsUnknownIsAFailure(string $answer): void
    {
        $plesk = (new PleskStandIn())->add(1, ['items' => [self::ITEM_MAIL], 'mail' => [1 => $answer]]);

        $inventory = Inventory::build(self::source($plesk)->webspaces('plan-items'), 'plan-items', ['/var/www/vhosts'], self::archive());

        $lines = array_values(array_filter($inventory['skipped'], static fn (array $l): bool => $l['name'] === 'w1.example.test'));
        self::assertCount(1, $lines);
        self::assertSame('email archiving: not run: archiving is on but Plesk did not report whether the domain has mail service', $lines[0]['reason']);
        self::assertTrue($lines[0]['invalid'] ?? false);
    }

    public function testARequestLevelErrorOfTheMailReadFailsTheInventory(): void
    {
        $plesk = (new PleskStandIn())->add(1, []);
        $plesk->fail = static fn (string $r): ?string => str_starts_with($r, '<mail>') ? 'boom' : null;

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Plesk API-RPC error: boom');
        self::source($plesk)->webspaces('all');
    }

    /** @return array<string, mixed> the hosted subscription as it must come out in every scope, before archiving */
    private static function hosted(array $features): array
    {
        return [
            'id' => '1',
            'name' => 'example.test',
            'renamed_from' => '',
            'sys_user' => 'u1',
            'uid' => 10001,
            'gid' => 1004,
            'home' => '/var/www/vhosts/example.test',
            'features' => $features,
            'mail_domains' => ['example.test', 'shop.example.test'],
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
     * @param list<string>                             $features
     * @param list<string>                             $mailDomains
     * @param list<array{type: string, name: string}> $databases
     * @return array<string, mixed>
     */
    private static function noHosting(string $id, string $name, array $features, array $mailDomains, array $databases = []): array
    {
        return [
            'id' => $id,
            'name' => $name,
            'renamed_from' => '',
            'sys_user' => '',
            'uid' => 0,
            'gid' => 0,
            'home' => '',
            'features' => $features,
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
        $source = self::source(self::mixed());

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
        self::assertSame('u1', $webspaces['example.test']['sys_user']);
        self::assertSame(10001, $webspaces['example.test']['uid']);
        self::assertSame([], $source->notes());
    }

    public function testWithScopeAllAWebspaceWithoutHostingIsBackedUpForMailAndItsDatabases(): void
    {
        $inventory = Inventory::build(self::source(self::mixed())->webspaces('all'), 'all');
        $subscriptions = self::byName($inventory);

        self::assertSame(self::hosted(['mail', 'files', 'db']), $subscriptions['example.test']);
        self::assertSame(self::noHosting('2', 'mailonly.example.test', ['mail'], ['mailonly.example.test', 'other-mail.example.test']), $subscriptions['mailonly.example.test']);
        // The database Plesk still lists without hosting is backed up.
        self::assertSame(self::noHosting('3', 'mailweb.example.test', ['mail', 'db'], ['mailweb.example.test'], [['type' => 'mysql', 'name' => 'mailweb_old']]), $subscriptions['mailweb.example.test']);
        self::assertSame(self::noHosting('4', 'webonly.example.test', ['mail'], ['webonly.example.test']), $subscriptions['webonly.example.test']);
        self::assertSame([], $inventory['skipped']);
    }

    /**
     * With scope plan-items the mail item gives no backup feature since
     * 0.3.0 (it switches archiving on); the web item gives website files
     * and databases, without hosting the databases only.
     */
    public function testWithScopePlanItemsAWebspaceWithoutHostingFollowsItsPlanItems(): void
    {
        $inventory = Inventory::build(self::source(self::mixed())->webspaces('plan-items'), 'plan-items');
        $subscriptions = self::byName($inventory);

        self::assertSame(['example.test', 'mailweb.example.test'], array_keys($subscriptions));
        self::assertSame(self::hosted(['files', 'db']), $subscriptions['example.test']);
        self::assertSame(self::noHosting('3', 'mailweb.example.test', ['db'], ['mailweb.example.test'], [['type' => 'mysql', 'name' => 'mailweb_old']]), $subscriptions['mailweb.example.test']);
        self::assertSame([
            ['name' => 'webonly.example.test', 'reason' => 'nothing to back up: the subscription has no system user (no web hosting)'],
        ], $inventory['skipped']);
    }

    /**
     * @return array<string, array{0: string, 1: string, 2: array<string, mixed>}>
     */
    public static function unreadableProvider(): array
    {
        return [
            'hosting' => ['all', 'hasHosting', ['name' => 'broken.example.test', 'reason' => 'left out of the backup: Plesk could not report whether it has web hosting (boom)', 'invalid' => true, 'id' => '5', 'guids' => [self::G5, self::G51]]],
            'name' => ['all', 'getName', ['name' => '', 'reason' => 'the webspace with Plesk id 5 is left out of the backup: Plesk could not report its name (boom)', 'invalid' => true, 'id' => '5', 'guids' => [self::G5, self::G51]]],
            'id' => ['plan-items', 'getId', ['name' => '', 'reason' => 'a webspace is left out of the backup: Plesk could not report its id (boom)', 'invalid' => true]],
        ];
    }

    /**
     * One webspace Plesk cannot report no longer takes the whole inventory
     * down: it is left out and listed in the inventory's skipped list,
     * marked invalid, so the core fails the run for it (exit 1, a failed
     * report row, a failure notice) instead of quietly no longer backing
     * it up; every other subscription is still backed up. When its id is
     * known, the bulk webspace and site reads still ask for it, so its
     * entry names the GUIDs of its domains and blocks only their holds.
     *
     * @dataProvider unreadableProvider
     * @param array<string, mixed> $note
     */
    public function testAWebspacePleskCannotReportIsLeftOutAndTheRestAreListed(string $scope, string $method, array $note): void
    {
        $plesk = self::mixed()->add(5, ['name' => 'broken.example.test', 'hosting' => true, 'guid' => self::G5, 'children' => [[51, 'sub.broken.example.test', self::G51, 0]], 'throws' => [$method => 'boom']]);
        $source = self::source($plesk);

        $webspaces = $source->webspaces($scope);

        self::assertSame(['example.test', 'mailonly.example.test', 'mailweb.example.test', 'webonly.example.test'], array_column($webspaces, 'name'));
        self::assertSame([$note], $source->notes());
        self::assertSame(isset($note['guids']) ? [self::G5 => 'broken.example.test', self::G51 => 'sub.broken.example.test'] : [], $source->domainNames(), 'the names of the domains its GUIDs name; without its own name, the one of the webspace read');
        foreach ($plesk->requests as $request) {
            if (str_starts_with($request, '<mail>') || str_starts_with($request, '<database>')) {
                self::assertStringNotContainsString('>5<', $request, 'no mail or database read names a webspace that was left out');
                self::assertStringNotContainsString('>51<', $request, 'no mail read names a domain of a webspace that was left out');
            }
        }
    }

    /**
     * The GUIDs of a webspace left out before the bulk reads are given
     * only when both reads answer for it and every one of its domains has
     * a usable GUID; otherwise its entry names none, and blocks every hold.
     *
     * @return array<string, array{0: array<string, mixed>, 1: ?callable(string): ?string}>
     */
    public static function leftOutWithoutGuidsProvider(): array
    {
        return [
            'webspace read fails' => [[], static fn (string $r): ?string => str_starts_with($r, '<webspace><get>') && str_contains($r, '<id>5</id>') ? 'busy' : null],
            'site read fails' => [[], static fn (string $r): ?string => str_contains($r, '<parent-id>5</parent-id>') ? 'busy' : null],
            'webspace read answers an error' => [['error' => ['1000', 'Internal error']], null],
            'site read answers an error' => [['site_error' => ['1000', 'Internal error']], null],
            'site read binds a domain elsewhere' => [['site_answer' => 1], null],
            'main domain GUID empty' => [['guid' => ''], null],
            'subdomain GUID malformed' => [['children' => [[51, 'sub.broken.example.test', 'NOT-A-GUID', 0]]], null],
        ];
    }

    /**
     * @dataProvider leftOutWithoutGuidsProvider
     * @param array<string, mixed> $webspace
     */
    public function testAWebspaceLeftOutBeforeTheBulkReadsNamesNoGuidsUnlessAllAreKnown(array $webspace, ?callable $fail): void
    {
        $plesk = self::mixed()->add(5, $webspace + ['name' => 'broken.example.test', 'hosting' => true, 'guid' => self::G5, 'children' => [[51, 'sub.broken.example.test', self::G51, 0]], 'throws' => ['hasHosting' => 'boom']]);
        if ($fail !== null) {
            $plesk->fail = $fail;
        }
        $source = self::source($plesk);

        self::assertSame(['example.test', 'mailonly.example.test', 'mailweb.example.test', 'webonly.example.test'], array_column($source->webspaces('plan-items'), 'name'));
        self::assertSame([['name' => 'broken.example.test', 'reason' => 'left out of the backup: Plesk could not report whether it has web hosting (boom)', 'invalid' => true, 'id' => '5']], $source->notes());
    }

    /** A webspace left out for its plan items names its GUIDs only when every one of its domains has a usable GUID. */
    public function testAWebspaceLeftOutForItsPlanItemsNamesNoGuidsUnlessAllAreKnown(): void
    {
        $plesk = (new PleskStandIn())
            ->add(1, ['items' => [self::ITEM_MAIL], 'children' => [[11, 'sub.w1.example.test', 'NOT-A-GUID', 0]]])
            ->add(2, ['items' => [self::ITEM_MAIL], 'locked' => true]);
        $plesk->fail = static fn (string $r): ?string => str_starts_with($r, '<service-plan-addon>') ? 'busy' : null;

        $source = self::source($plesk);

        self::assertSame([2], array_column($source->webspaces('plan-items'), 'id'));
        self::assertSame([[
            'name' => 'w1.example.test',
            'reason' => 'left out of the backup: Plesk could not report its plan items (the plan ' . PleskStandIn::PLAN . ': Plesk API-RPC error: busy)',
            'invalid' => true,
            'id' => '1',
        ]], $source->notes());
    }

    private const G_UNKNOWN_PLAN = 'e1e1e1e1-0000-4000-8000-0000000000e1';

    /** @return array<string, array{0: array<string, mixed>, 1: list<string>, 2: string}> */
    public static function unreadPlanProvider(): array
    {
        $addon = PleskStandIn::ADDON;

        return [
            'the add-on list answers an error' => [['service-plan-addon ' . $addon => ['1000', 'Internal error']], [PleskStandIn::PLAN, $addon], 'the plan ' . $addon . ': Internal error'],
            'the service plan list answers an error' => [['service-plan ' . PleskStandIn::PLAN => ['1000', 'Internal error']], [PleskStandIn::PLAN, $addon], 'the plan ' . PleskStandIn::PLAN . ': Internal error'],
            'neither list knows it' => [[], [PleskStandIn::PLAN, self::G_UNKNOWN_PLAN], 'the plan ' . self::G_UNKNOWN_PLAN . ': neither plan list knows it'],
            'one list does not know it, the other gives no result' => [['service-plan-addon ' . $addon => 'missing'], [PleskStandIn::PLAN, $addon], 'the plan ' . $addon . ': it is missing from the answer'],
            'no list gives a result' => [['service-plan ' . $addon => 'missing', 'service-plan-addon ' . $addon => 'missing'], [PleskStandIn::PLAN, $addon], 'the plan ' . $addon . ': it is missing from the answer'],
        ];
    }

    /**
     * A plan the subscription follows that no plan list answers ok for (an
     * error result other than 1013, 1013 from both lists, or no result) is
     * a plan whose items are unknown, as when its read fails as a whole:
     * the subscription is left out naming its GUIDs, never read as one
     * whose plans carry nothing.
     *
     * @dataProvider unreadPlanProvider
     * @param array<string, mixed> $answers
     * @param list<string>         $plans
     */
    public function testAPlanNoListAnswersOkForLeavesOutTheSubscriptionsOnIt(array $answers, array $plans, string $why): void
    {
        $plesk = (new PleskStandIn())
            ->add(1, ['items' => []])
            ->add(2, ['items' => [self::ITEM_MAIL], 'locked' => true]);
        $plesk->addons[PleskStandIn::ADDON] = [self::ITEM_MAIL];
        $plesk->webspaces[1]['plans'] = $plans;
        $plesk->webspaces[2]['plans'] = $plans;
        $plesk->planAnswers = $answers;

        $source = self::source($plesk);

        self::assertSame([2], array_column($source->webspaces('plan-items'), 'id'));
        self::assertSame([[
            'name' => 'w1.example.test',
            'reason' => 'left out of the backup: Plesk could not report its plan items (' . $why . ')',
            'invalid' => true,
            'id' => '1',
            'guids' => ['00000001-0000-4000-8000-000000000001'],
        ]], $source->notes());
    }

    /** A plan one list answers ok for is read, whatever the other list answers for it. */
    public function testAPlanOneListAnswersOkForIsRead(): void
    {
        $plesk = (new PleskStandIn())->add(1, ['items' => []]);
        $plesk->addons[PleskStandIn::ADDON] = [self::ITEM_MAIL];
        $plesk->webspaces[1]['plans'] = [PleskStandIn::PLAN, PleskStandIn::ADDON];
        $plesk->planAnswers = ['service-plan ' . PleskStandIn::ADDON => ['1000', 'Internal error']];

        $source = self::source($plesk);

        self::assertSame([['relical-mail']], array_column($source->webspaces('plan-items'), 'plan_items'));
        self::assertSame([], $source->notes());
    }

    private const G_SOLO = 'd1d1d1d1-0000-4000-8000-0000000000d1';
    private const G_R9_SOLO = 'd9d9d9d9-0000-4000-8000-0000000000d9';
    private const G_R9_PLAN = 'a9a9a9a9-0000-4000-8000-0000000000a9';
    private const G_R9_ADDON = 'a9a9a9a9-0000-4000-8000-0000000009ad';
    private const G_R10_PLAN = 'b0b0b0b0-0000-4000-8000-0000000000b0';
    private const RESELLER_LIST = '<reseller><get><filter><all/></filter><dataset><gen-info/></dataset></get></reseller>';

    /**
     * A server where webspace 1 follows reseller 9's service plan and its
     * add-on plan, 2 follows reseller 10's service plan of the same name,
     * and 3 follows the administrator's plan. The subscriptions are owned
     * by the customers 5 and 6, never by a reseller (F60: a reseller's
     * customer's subscription follows the reseller's plan).
     */
    private static function resold(): PleskStandIn
    {
        $plesk = (new PleskStandIn())
            ->add(1, ['items' => [], 'plans' => [self::G_R9_PLAN, self::G_R9_ADDON]])
            ->add(2, ['items' => [], 'plans' => [self::G_R10_PLAN], 'owner' => ['id' => '6']])
            ->add(3, ['items' => []]);
        $plesk->plans[PleskStandIn::PLAN] = [self::ITEM_WEB];
        $plesk->resellers = [
            9 => ['login' => 'res1', 'plans' => [self::G_R9_PLAN => [self::ITEM_MAIL]], 'addons' => [self::G_R9_ADDON => [self::ITEM_WEB]]],
            10 => ['login' => 'res2', 'plans' => [self::G_R10_PLAN => []]],
        ];
        $plesk->planNames = [self::G_R9_PLAN => 'Hosting', self::G_R10_PLAN => 'Hosting'];

        return $plesk;
    }

    /**
     * The elements at $path of a response real Plesk gave
     * (fixtures/contract/api/plesk-xml/, recorded by
     * tests/docker/reseller-plans.sh), each as XML.
     *
     * @return list<string>
     */
    private static function observedResults(string $file, string $path): array
    {
        $xml = simplexml_load_file(__DIR__ . '/fixtures/contract/api/plesk-xml/' . $file);
        self::assertNotFalse($xml, $file);

        return array_map(static fn (SimpleXMLElement $e): string => (string) $e->asXML(), $xml->xpath($path) ?: []);
    }

    /** @return list<string> the owner-id of every plan read that names one */
    private static function planOwners(PleskStandIn $plesk): array
    {
        $owners = [];
        foreach ($plesk->requests as $request) {
            if (str_starts_with($request, '<service-plan') && preg_match('#<owner-id>([^<]*)</owner-id>#', $request, $m) === 1) {
                $owners[] = $m[1];
            }
        }

        return $owners;
    }

    /**
     * A plan the administrator's reads do not know (1013 from both lists)
     * is read again for each reseller with its <owner-id> (F60): every
     * subscription that follows a reseller's plan is inventoried with that
     * plan's items. Two resellers' plans of the same name are each read
     * for their own subscriptions, by GUID, and only resellers are named
     * as owners, never the customers that own the subscriptions.
     */
    public function testResellersPlansAreReadWithTheirOwner(): void
    {
        $plesk = self::resold();

        $source = self::source($plesk);
        $webspaces = $source->webspaces('plan-items');

        self::assertSame([1, 2, 3], array_column($webspaces, 'id'));
        self::assertSame([['relical-mail', 'relical-web'], [], ['relical-web']], array_column($webspaces, 'plan_items'));
        self::assertSame([], $source->notes());
        self::assertSame(1, $plesk->count('reseller'));
        self::assertContains(self::RESELLER_LIST, $plesk->requests);
        $unread = '<guid>' . self::G_R9_PLAN . '</guid><guid>' . self::G_R9_ADDON . '</guid><guid>' . self::G_R10_PLAN . '</guid>';
        foreach (['service-plan', 'service-plan-addon'] as $list) {
            foreach (['9', '10'] as $reseller) {
                self::assertContains('<' . $list . '><get><filter>' . $unread . '</filter><owner-id>' . $reseller . '</owner-id></get></' . $list . '>', $plesk->requests);
            }
        }
        self::assertSame(['9', '9', '10', '10'], self::planOwners($plesk), 'one read per list and reseller, and no customer named as owner');
    }

    /**
     * The plan reads and the reseller list answered with what real Plesk
     * gave for a reseller's service plan (relical-mail and relical-web)
     * and add-on plan (no item), recorded by tests/docker/reseller-plans.sh:
     * the subscription that follows both is inventoried with the plan's
     * items and no note, from exactly the requests recorded there.
     */
    public function testTheRecordedAnswersOfARealResellersPlansAreRead(): void
    {
        $dir = __DIR__ . '/fixtures/contract/api/plesk-xml/';
        $plan = '051efb65-0e56-5180-3660-536e5088e83b';
        $addon = '2e989e41-c5a6-8f93-7b91-ea70dea3ce6f';
        $plesk = (new PleskStandIn())->add(1, ['plans' => [$plan, $addon], 'owner' => ['id' => '2']]);
        $plesk->accounts['id:2'] = ['id' => '2', 'login' => 'res1', 'type' => 'reseller'];
        $recorded = [];
        foreach (['reseller-get', 'reseller-service-plan-get-admin', 'reseller-service-plan-addon-get-admin', 'reseller-service-plan-get-owner', 'reseller-service-plan-addon-get-owner'] as $name) {
            $request = (string) preg_replace('#^.*<packet>(.*)</packet>\s*$#s', '$1', (string) file_get_contents($dir . $name . '-request.xml'));
            $recorded[$request] = $name;
        }
        $sent = [];
        $source = new PleskSource(
            static fn (): array => $plesk->domains(),
            static function (string $request) use ($plesk, $recorded, $dir, &$sent): SimpleXMLElement {
                if (isset($recorded[$request])) {
                    $sent[] = $recorded[$request];
                    $xml = simplexml_load_file($dir . $recorded[$request] . '-response.xml');
                    self::assertNotFalse($xml);

                    return $xml;
                }
                self::assertDoesNotMatchRegularExpression('#^<(reseller|service-plan)#', $request, 'a plan or reseller read that was not recorded');

                return $plesk->rpc($request);
            },
            static fn (string $login) => ['uid' => 10001, 'gid' => 1004],
            static fn (string $by, string $value): object => $plesk->client($by, $value)
        );

        $webspaces = $source->webspaces('plan-items');

        self::assertSame([1], array_column($webspaces, 'id'));
        self::assertSame([['relical-mail', 'relical-web']], array_column($webspaces, 'plan_items'));
        self::assertSame([], $source->notes());
        self::assertSame(['reseller-service-plan-get-admin', 'reseller-service-plan-addon-get-admin', 'reseller-get', 'reseller-service-plan-get-owner', 'reseller-service-plan-addon-get-owner'], $sent);
    }

    /** The plan items each reseller's plan of the same name carries go to its own subscriptions only. */
    public function testTwoResellersPlansOfTheSameNameAreNotConfused(): void
    {
        $plesk = self::resold();
        $plesk->resellers[10]['plans'][self::G_R10_PLAN] = [self::ITEM_WEB];
        $plesk->resellers[9]['addons'] = [self::G_R9_ADDON => []];

        $webspaces = self::source($plesk)->webspaces('plan-items');

        self::assertSame([['relical-mail'], ['relical-web'], ['relical-web']], array_column($webspaces, 'plan_items'));
    }

    /**
     * A server whose plans the administrator's reads all answer makes no
     * reseller request and no further plan read, resellers or not: the
     * request count is what it was before reseller plans were read.
     *
     * @dataProvider scopeProvider
     */
    public function testNoResellerRequestWhenEveryPlanIsRead(string $scope): void
    {
        $plesk = self::mixed();
        $plesk->resellers = [9 => ['login' => 'res1', 'plans' => [self::G_R9_PLAN => [self::ITEM_MAIL]]]];

        self::source($plesk)->webspaces($scope);

        self::assertSame(0, $plesk->count('reseller'));
        self::assertSame($scope === 'all' ? 0 : 1, $plesk->count('service-plan'));
        self::assertSame($scope === 'all' ? 0 : 1, $plesk->count('service-plan-addon'));
        self::assertSame([], self::planOwners($plesk));
    }

    /**
     * A plan no reseller knows either keeps the note it had before
     * resellers were asked; a server without resellers, whose reseller
     * list answers one ok result with no id and no data (as real Plesk
     * does, fixture reseller-get-none-response.xml), reads none of its
     * plans again.
     */
    public function testAPlanNoResellerKnowsKeepsItsNote(): void
    {
        $observed = self::observedResults('reseller-get-none-response.xml', '//reseller/get/result');
        self::assertSame([PleskStandIn::NO_RESELLER], $observed, 'the stand-in answers as Plesk did');
        foreach ([[], [9 => ['login' => 'res1', 'plans' => [self::G_R9_PLAN => [self::ITEM_MAIL]]]]] as $resellers) {
            $plesk = (new PleskStandIn())->add(1, ['plans' => [self::G_UNKNOWN_PLAN]])->add(2, []);
            $plesk->resellers = $resellers;

            $source = self::source($plesk);

            self::assertSame([2], array_column($source->webspaces('plan-items'), 'id'));
            self::assertSame(['left out of the backup: Plesk could not report its plan items (the plan ' . self::G_UNKNOWN_PLAN . ': neither plan list knows it)'], array_column($source->notes(), 'reason'));
            self::assertSame(1, $plesk->count('reseller'));
            self::assertSame(1 + count($resellers), $plesk->count('service-plan'));
            self::assertSame(1 + count($resellers), $plesk->count('service-plan-addon'));
        }
    }

    /**
     * A GUID every reader that answered for it answered 1013 for, but one
     * reseller's read left out, is "missing from the answer", never
     * "neither plan list knows it": that reseller never said it does not
     * know the plan (A14).
     */
    public function testAGuidOneResellersReadLeavesOutIsMissingNotUnknown(): void
    {
        $plesk = (new PleskStandIn())->add(1, ['plans' => [self::G_UNKNOWN_PLAN]])->add(2, []);
        $plesk->resellers = [
            9 => ['login' => 'res1', 'plans' => [self::G_R9_PLAN => [self::ITEM_MAIL]]],
            10 => ['login' => 'res2', 'plans' => [self::G_R10_PLAN => []]],
        ];
        $plesk->resellerErrors = ['service-plan-addon 10 ' . self::G_UNKNOWN_PLAN => 'missing'];

        $source = self::source($plesk);

        self::assertSame([2], array_column($source->webspaces('plan-items'), 'id'));
        self::assertSame(['left out of the backup: Plesk could not report its plan items (the plan ' . self::G_UNKNOWN_PLAN . ': it is missing from the answer)'], array_column($source->notes(), 'reason'));
        self::assertSame(3, $plesk->count('service-plan'));
        self::assertSame(3, $plesk->count('service-plan-addon'));
    }

    /** @return array<string, array{0: callable(PleskStandIn): void, 1: string}> */
    public static function failedResellerListProvider(): array
    {
        return [
            'the request fails' => [static function (PleskStandIn $p): void {
                $p->fail = static fn (string $r): ?string => str_starts_with($r, '<reseller>') ? 'busy' : null;
            }, 'the resellers could not be read: Plesk API-RPC error: busy'],
            'an error result' => [static function (PleskStandIn $p): void {
                $p->resellerAnswer = ['<result><status>ok</status><id>9</id><data><gen-info><login>res1</login></gen-info></data></result>', '<result><status>error</status><errcode>1000</errcode><errtext>Internal error</errtext></result>'];
            }, 'the resellers could not be read: Internal error'],
            'a result without an id' => [static function (PleskStandIn $p): void {
                $p->resellerAnswer = ['<result><status>ok</status><data><gen-info><login>res2</login></gen-info></data></result>'];
            }, 'the resellers could not be read: Plesk gave a reseller without its id'],
            'a bare ok result beside a reseller' => [static function (PleskStandIn $p): void {
                $p->resellerAnswer = ['<result><status>ok</status><id>9</id><data><gen-info><login>res1</login></gen-info></data></result>', PleskStandIn::NO_RESELLER];
            }, 'the resellers could not be read: Plesk gave a reseller without its id'],
        ];
    }

    /**
     * A reseller list that cannot be read leaves out only the
     * subscriptions whose plans were still unread, with the reason; the
     * others stay in the inventory. It is never read as "no plan list
     * knows it".
     *
     * @dataProvider failedResellerListProvider
     * @param callable(PleskStandIn): void $break
     */
    public function testAFailedResellerListLeavesOutOnlyTheSubscriptionsItWasFor(callable $break, string $why): void
    {
        $plesk = self::resold();
        $plesk->webspaces[1]['plans'] = [self::G_R10_PLAN];
        $break($plesk);

        $source = self::source($plesk);

        self::assertSame([3], array_column($source->webspaces('plan-items'), 'id'));
        self::assertSame([
            'left out of the backup: Plesk could not report its plan items (the plan ' . self::G_R10_PLAN . ': ' . $why . ')',
            'left out of the backup: Plesk could not report its plan items (the plan ' . self::G_R10_PLAN . ': ' . $why . ')',
        ], array_column($source->notes(), 'reason'));
        self::assertSame(['1', '2'], array_column($source->notes(), 'id'));
        if ($plesk->resellerAnswer !== null && !str_contains(implode('', $plesk->resellerAnswer), '<id>')) {
            self::assertSame([], self::planOwners($plesk), 'no plan read for a reseller whose id is unknown');
        }
    }

    /**
     * A plan read for one reseller that fails (the request, even one GUID
     * at a time) leaves out the subscriptions on the plans no reseller
     * answered for, with the failure, never as an unknown plan; the
     * plans another reseller answered for are read.
     */
    public function testAFailedPlanReadForOneResellerLeavesOutOnlyItsUnreadPlans(): void
    {
        $plesk = self::resold();
        $plesk->fail = static fn (string $r): ?string => str_contains($r, '<owner-id>9</owner-id>') ? 'busy' : null;

        $source = self::source($plesk);

        self::assertSame([2, 3], array_column($source->webspaces('plan-items'), 'id'));
        self::assertSame(['left out of the backup: Plesk could not report its plan items (the plan ' . self::G_R9_PLAN . ': Plesk API-RPC error: busy)'], array_column($source->notes(), 'reason'));
        self::assertSame(['1'], array_column($source->notes(), 'id'));
    }

    /**
     * A plan read for a reseller that answers an error result other than
     * 1013 for a GUID no other reader knows names that error.
     */
    public function testAResellersErrorResultIsTheReason(): void
    {
        $plesk = self::resold();
        $plesk->resellerErrors = ['service-plan 9 ' . self::G_R9_PLAN => ['1000', 'Internal error']];

        $source = self::source($plesk);

        self::assertSame([2, 3], array_column($source->webspaces('plan-items'), 'id'));
        self::assertSame(['left out of the backup: Plesk could not report its plan items (the plan ' . self::G_R9_PLAN . ': Internal error)'], array_column($source->notes(), 'reason'));
    }

    /**
     * Two domains the site read gives without their site id are not one
     * domain: the webspace is left out without GUIDs, so neither drops out
     * of the inventory unseen.
     */
    public function testDomainsWithoutTheirSiteIdLeaveTheirWebspaceOut(): void
    {
        $plesk = (new PleskStandIn())
            ->add(17, ['name' => 'example.test', 'children' => [
                [null, 'a.example.test', 'aedec7aa-4b4f-4b70-9528-2dd8d530837f', 0],
                [null, 'b.example.test', 'bfefd8bb-5c50-4c81-8639-3ee9e641948a', 0],
            ]])
            ->add(30, []);

        $source = self::source($plesk);

        self::assertSame([30], array_column($source->webspaces('all'), 'id'));
        self::assertSame([[
            'name' => 'example.test',
            'reason' => 'left out of the backup: Plesk could not report its additional domains (Plesk gave the domain b.example.test without its site id)',
            'invalid' => true,
            'id' => '17',
        ]], $source->notes());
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
        $plesk = (new PleskStandIn())
            ->add(1, ['name' => 'example.test', 'hosting' => true, 'items' => [self::ITEM_WEB], 'databases' => ['example_wp'], 'throws' => [$method => 'boom']]);
        $source = self::source($plesk);

        foreach (['all' => ['mail', 'db'], 'plan-items' => ['db']] as $scope => $features) {
            $webspaces = $source->webspaces($scope);
            self::assertSame(['', null, null, ''], [$webspaces[0]['sys_user'], $webspaces[0]['uid'], $webspaces[0]['gid'], $webspaces[0]['home']], $scope);

            $inventory = Inventory::build($webspaces, $scope);
            $subscription = self::byName($inventory)['example.test'];
            self::assertSame($features, $subscription['features'], $scope);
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
     * website files (the mail item only, or no Relical item) is not failed
     * for website files Plesk cannot report: they were never to be backed
     * up, and a failure would fail every nightly run for nothing. Its
     * main domain is still archived; a webspace with nothing on is
     * omitted.
     *
     * @dataProvider webCallProvider
     */
    public function testWebsiteFilesNotInThePlanAreNoFailureWhenPleskCannotReportThem(string $method, string $what): void
    {
        $plesk = (new PleskStandIn())
            ->add(1, ['name' => 'example.test', 'hosting' => true, 'items' => [self::ITEM_MAIL], 'throws' => [$method => 'boom']])
            ->add(2, ['name' => 'nothing.example.test', 'hosting' => true, 'items' => [], 'throws' => [$method => 'boom']])
            ->add(3, ['name' => 'mailonly.example.test', 'items' => [self::ITEM_MAIL]]);
        $source = self::source($plesk);

        $inventory = Inventory::build($source->webspaces('plan-items'), 'plan-items', ['/var/www/vhosts'], self::archive());

        $subscriptions = self::byName($inventory);
        self::assertSame(['example.test', 'mailonly.example.test'], array_keys($subscriptions), $what);
        self::assertSame([], $subscriptions['example.test']['features'], $what);
        self::assertSame('', $subscriptions['example.test']['sys_user'], $what);
        self::assertSame([[
            'id' => '1',
            'guid' => '00000001-0000-4000-8000-000000000001',
            'name' => 'example.test',
            'state' => 'active',
            'enabled_by' => ['plan'],
            'frozen_by' => [],
        ]], $subscriptions['example.test']['archive']['domains'], $what);
        self::assertSame([], $inventory['skipped'], $what);
        self::assertSame([], $source->notes(), $what);
    }

    public function testWhenNoWebspaceCanBeReportedTheInventoryFails(): void
    {
        $plesk = (new PleskStandIn())->add(5, ['name' => 'broken.example.test', 'hosting' => true, 'throws' => ['hasHosting' => 'boom']]);
        $plesk->fail = static fn (string $r): ?string => 'no API-RPC call is needed';

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Plesk could not report any webspace (1 tried); the first: broken.example.test left out of the backup: Plesk could not report whether it has web hosting (boom)');
        self::source($plesk)->webspaces('all');
    }

    public function testWhenTheBulkReadFailsForEveryWebspaceTheInventoryFails(): void
    {
        $plesk = (new PleskStandIn())->add(1, [])->add(2, []);
        $plesk->fail = static fn (string $r): ?string => str_starts_with($r, '<webspace>') ? 'down' : null;

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Plesk could not report any webspace (2 tried); the first: w1.example.test left out of the backup: Plesk could not report it (Plesk API-RPC error: down)');
        self::source($plesk)->webspaces('all');
    }

    /**
     * Task S4-E1, check (1): with no fact asked, the requests, every
     * webspace array and the inventory built from them are exactly those
     * of the trunk this task started from (55f1737; pinned in
     * fixtures/plesk-source-no-facts.json before the change), in both
     * scopes. This keeps a server without jobs on 0.3.0's reads.
     *
     * The second stand-in adds a customised subscription alone on its
     * own plan (pinned in fixtures/plesk-source-no-facts-locked.json from
     * the trunk 55f1737): in scope plan-items 0.3.0 never reads the plan
     * of a customised subscription, so a change that reads every plan
     * GUID with no fact asked changes its requests.
     *
     * Task S4-C1a then added server.subscription_config_command to every
     * inventory; both fixtures gained that key and nothing else.
     *
     * @dataProvider noFactsStandInProvider
     */
    public function testWithNoFactAskedTheReadsAndTheInventoryAreThoseOfTheTrunk(string $stand, string $fixture): void
    {
        $out = [];
        foreach (['all', 'plan-items'] as $scope) {
            $plesk = self::$stand();
            $source = self::source($plesk);
            $webspaces = $source->webspaces($scope);
            $inventory = Inventory::withNotes(Inventory::build($webspaces, $scope, [Paths::FILES_ROOT], self::archive()), $source->notes(), $source->domainNames());
            $out[$scope] = ['requests' => $plesk->requests, 'lookups' => $plesk->lookups, 'webspaces' => $webspaces, 'inventory' => $inventory];
        }

        self::assertSame(
            (string) file_get_contents(__DIR__ . '/fixtures/' . $fixture),
            json_encode($out, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n"
        );
        self::assertSame(0, self::source(self::mixed())->webspaces('all', [])[0]['status'], 'an empty list of facts is no fact');
    }

    /**
     * Task S4-E3b, checks (3) and (6): inventory.php asks PleskSource for
     * InventoryJobs::facts() of its job records. With none, with a server
     * job, or with a job of "only these subscriptions" (the GUID is
     * always read) that is no fact, so the requests are exactly those of
     * the pin above, in both scopes; a switched-on job adds the switch.
     */
    public function testTheFactsOfServerJobsOrNoJobKeepTheRequestsOfThe030Inventory(): void
    {
        $pinned = json_decode((string) file_get_contents(__DIR__ . '/fixtures/plesk-source-no-facts.json'), true, 512, JSON_THROW_ON_ERROR);
        $only = array_replace(ConfigWriterTest::jobRecord(), ['id' => 'j2', 'covers' => ['kind' => 'subscriptions', 'items' => ['6f1c2d3e-0000-4000-8000-000000000001']]]);
        foreach ([[], [ConfigWriterTest::jobRecord()], [ConfigWriterTest::jobRecord(), $only]] as $jobs) {
            self::assertSame([], \Noiz\Relical\InventoryJobs::facts($jobs));
            foreach (['all', 'plan-items'] as $scope) {
                $plesk = self::mixed();
                $webspaces = self::source($plesk)->webspaces($scope, \Noiz\Relical\InventoryJobs::facts($jobs));
                self::assertSame($pinned[$scope]['requests'], $plesk->requests, $scope);
                self::assertSame($pinned[$scope]['webspaces'], json_decode(json_encode($webspaces, JSON_THROW_ON_ERROR), true), $scope);
            }
        }

        $switched = array_replace(ConfigWriterTest::jobRecord(), ['id' => 'j2', 'covers' => ['kind' => 'switched_on', 'items' => []]]);
        $plesk = self::mixed();
        $webspaces = self::source($plesk)->webspaces('all', \Noiz\Relical\InventoryJobs::facts([$switched]));
        self::assertNotSame($pinned['all']['requests'], $plesk->requests);
        self::assertArrayHasKey('switch', $webspaces[0]);
    }

    /** @return array<string, array{0: string, 1: string}> */
    public static function noFactsStandInProvider(): array
    {
        return [
            'the small server' => ['mixed', 'plesk-source-no-facts.json'],
            'a customised subscription alone on its plan' => ['mixedWithALockedPlan', 'plesk-source-no-facts-locked.json'],
        ];
    }

    /**
     * mixed() and the customised (locked) subscription 5
     * locked.example.test, alone on the administrator's service plan
     * G_SOLO, with mail as its own plan item and web on the plan.
     */
    private static function mixedWithALockedPlan(): PleskStandIn
    {
        $plesk = self::mixed()->add(5, ['name' => 'locked.example.test', 'plans' => [self::G_SOLO], 'locked' => true, 'items' => [self::ITEM_MAIL]]);
        $plesk->plans[self::G_SOLO] = [self::ITEM_WEB];

        return $plesk;
    }

    public function testAFactPleskSourceCannotReadIsRefused(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('PleskSource cannot read the fact "jobs"');
        self::source(self::mixed())->webspaces('all', ['jobs']);
    }

    /** @return array<string, array{0: string, 1: string}> */
    public static function switchDatasetProvider(): array
    {
        return [
            'scope all' => ['all', '<dataset><gen_info/><subscriptions/><permissions/></dataset>'],
            'scope plan-items' => ['plan-items', '<dataset><gen_info/><subscriptions/><plan-items/><permissions/></dataset>'],
        ];
    }

    /**
     * Check (2): the switch is read in the webspace get the inventory
     * makes anyway, one per 200 ids, with <permissions/> after the other
     * datasets in the order S3-L1 sent them; no other request is added.
     *
     * @dataProvider switchDatasetProvider
     */
    public function testTheSwitchIsReadInTheBulkWebspaceGet(string $scope, string $dataset): void
    {
        $plesk = new PleskStandIn();
        for ($id = 1; $id <= 450; $id++) {
            $plesk->add($id, ['switch' => $id % 3 === 0, 'children' => [[1000 + $id, 'sub.w' . $id . '.example.test', sprintf('%08x-2222-4000-8000-%012x', $id, $id), 0]]]);
        }
        $without = clone $plesk;

        $webspaces = self::source($plesk)->webspaces($scope, [PleskSource::FACT_SWITCH]);
        self::source($without)->webspaces($scope);

        $gets = array_values(array_filter($plesk->requests, static fn (string $r): bool => str_starts_with($r, '<webspace><get>')));
        self::assertCount(3, $gets, 'one webspace get per 200 ids');
        foreach ($gets as $get) {
            self::assertStringEndsWith('</filter>' . $dataset . '</get></webspace>', $get);
        }
        self::assertSame(count($without->requests), count($plesk->requests), 'no request added');
        self::assertSame(str_replace('<permissions/>', '', $plesk->requests), $without->requests);
        self::assertSame([false, false, true], array_column(array_slice($webspaces, 0, 3), 'switch'));
        self::assertSame(['', '', ''], array_column(array_slice($webspaces, 0, 3), 'switch_error'));
        self::assertSame(150, count(array_filter(array_column($webspaces, 'switch'))));
    }

    /**
     * Check (2): S3-L1's seven cases (docs/build/v2/S3-L1.json part_b),
     * each answered as the lab recorded it: the value Plesk gives is the
     * switch, and locked comes from `locked` alone (Plesk keeps
     * synchronized true while a permission is customised, S3-L1 open
     * point 3).
     *
     * @return array<string, array{0: bool, 1: bool, 2: bool}>
     */
    public static function s3l1CaseProvider(): array
    {
        return [
            '0, as installed' => [false, false, true],
            '1, plan off, add-on Backup attached' => [true, false, true],
            '2, plan on, no add-on' => [true, false, true],
            '3, plan off, add-on removed' => [false, false, true],
            '4a, plan off, add-on attached' => [true, false, true],
            '4b, own value false, then plan on: locked' => [false, true, true],
            '4c, unlocked and synchronised' => [true, false, true],
            'not synchronised alone is not locked' => [true, false, false],
        ];
    }

    /** @dataProvider s3l1CaseProvider */
    public function testTheSwitchAndTheLockOfS3l1sCases(bool $switch, bool $locked, bool $synchronized): void
    {
        foreach (['all', 'plan-items'] as $scope) {
            $plesk = (new PleskStandIn())->add(1, ['switch' => $switch, 'locked' => $locked, 'synchronized' => $synchronized]);
            $source = self::source($plesk);

            $w = $source->webspaces($scope, [PleskSource::FACT_SWITCH])[0];

            self::assertSame($switch, $w['switch'], $scope);
            self::assertSame('', $w['switch_error'], $scope);
            self::assertSame($locked, $w['locked'], $scope);
            self::assertSame([], $source->notes(), $scope);
        }
    }

    /**
     * The webspace gets the lab recorded with <permissions/> (task S4-E1,
     * inventory-reads.sh section 6): case 1 (switched on by the add-on
     * plan Backup, scope plan-items), case 4b (the subscription's own
     * value false: locked, synchronized still true) and case 0 in the
     * dataset of scope all. The stand-in answers in the same shape.
     */
    public function testTheRecordedPermissionsAnswersAreRead(): void
    {
        $dir = __DIR__ . '/fixtures/contract/api/plesk-xml/';
        $cases = [
            ['inventory-webspace-get-permissions', 'plan-items', true, false],
            ['inventory-webspace-get-permissions-locked', 'plan-items', false, true],
            ['inventory-webspace-get-permissions-all', 'all', false, false],
        ];
        foreach ($cases as [$name, $scope, $switch, $locked]) {
            $recorded = new SimpleXMLElement((string) file_get_contents($dir . $name . '-response.xml'));
            $id = (int) $recorded->xpath('//webspace/get/result/id')[0];
            $guids = array_map('strval', $recorded->xpath('//subscription/plan/plan-guid'));
            $plesk = (new PleskStandIn())->add($id, ['name' => 'example.test', 'owner' => ['id' => '2']]);
            $plesk->accounts['id:2'] = ['id' => '2', 'login' => 'cust1', 'type' => 'customer'];
            // The recorded subscription's first plan is its service plan
            // (Default Domain) and the second the add-on plan Backup.
            $plesk->plans = [$guids[0] => []];
            $plesk->addons = array_fill_keys(array_slice($guids, 1), []);
            $sent = [];
            $rpc = static function (string $request) use ($plesk, $recorded, &$sent): SimpleXMLElement {
                if (str_starts_with($request, '<webspace><get>') && !str_contains($request, '<stat/>')) {
                    $sent[] = $request;

                    return $recorded;
                }

                return $plesk->rpc($request);
            };
            $source = new PleskSource(static fn (): array => $plesk->domains(), $rpc, static fn () => false, static fn (string $by, string $v): object => $plesk->client($by, $v));

            $w = $source->webspaces($scope, [PleskSource::FACT_SWITCH])[0];

            self::assertSame([$switch, '', $locked], [$w['switch'], $w['switch_error'], $w['locked']], $name);
            $request = (string) file_get_contents($dir . $name . '-request.xml');
            self::assertStringContainsString(substr($sent[0], strpos($sent[0], '</filter>')), $request, $name . ': the request PleskSource sends is the one recorded');
            $standIn = (new PleskStandIn())->add(1, [])->rpc(str_replace('<id>' . $id . '</id>', '<id>1</id>', $sent[0]));
            self::assertSame(
                array_map(static fn (SimpleXMLElement $e): string => $e->getName(), $recorded->xpath('//webspace/get/result/data/*')),
                array_map(static fn (SimpleXMLElement $e): string => $e->getName(), $standIn->xpath('//webspace/get/result/data/*')),
                $name . ': the stand-in gives the datasets in the recorded order'
            );
            self::assertSame(['name', 'value'], array_map(static fn (SimpleXMLElement $e): string => $e->getName(), $recorded->xpath('//permissions/permission[1]/*')));
        }
    }

    /** @return array<string, array{0: mixed, 1: string}> */
    public static function unreadSwitchProvider(): array
    {
        return [
            'no such permission' => ['missing', 'the answer has no permission ext_permission_relical_relical_backup'],
            'no permissions element' => ['no permissions', 'the answer has no permissions'],
            'a value neither true nor false' => ['maybe', 'the answer gives the permission ext_permission_relical_relical_backup the value "maybe"'],
            'an empty value' => ['', 'the answer gives the permission ext_permission_relical_relical_backup the value ""'],
            'the permission given twice with different values' => [[true, false], 'the answer gives the permission ext_permission_relical_relical_backup more than one value'],
        ];
    }

    /**
     * Check (2): an ok result without the permission, or with a value
     * that is neither true nor false, gives switch null with its reason;
     * the subscription is still listed and no note is written (S4-E3
     * decides what an unread fact means for a job).
     *
     * @dataProvider unreadSwitchProvider
     */
    public function testASwitchPleskGaveNoValueForIsNullWithItsReason(mixed $answer, string $why): void
    {
        $plesk = (new PleskStandIn())->add(1, ['switch' => $answer])->add(2, ['switch' => true]);
        $source = self::source($plesk);

        $webspaces = $source->webspaces('all', [PleskSource::FACT_SWITCH]);

        self::assertSame([1, 2], array_column($webspaces, 'id'));
        self::assertSame([null, $why, false], [$webspaces[0]['switch'], $webspaces[0]['switch_error'], $webspaces[0]['locked']]);
        self::assertSame([true, ''], [$webspaces[1]['switch'], $webspaces[1]['switch_error']]);
        self::assertSame([], $source->notes());
    }

    /**
     * A server with an administrator's plan and add-on plan, and the
     * reseller 9 (res1) with its own service plan: subscription 1 on the
     * plan with the add-on plan, 2 the same but customised (locked), 3 on
     * the reseller's plan (owned by the reseller's customer 6), 4 on the
     * add-on plan alone.
     */
    private static function planned(): PleskStandIn
    {
        $plesk = (new PleskStandIn())
            ->add(1, ['plans' => [PleskStandIn::PLAN, PleskStandIn::ADDON]])
            ->add(2, ['plans' => [PleskStandIn::ADDON, PleskStandIn::PLAN], 'locked' => true])
            ->add(3, ['plans' => [self::G_R9_PLAN], 'owner' => ['id' => '6'], 'vendor' => PleskStandIn::resellerGuid(9)])
            ->add(4, ['plans' => [PleskStandIn::ADDON]]);
        $plesk->resellers = [9 => ['login' => 'res1', 'plans' => [self::G_R9_PLAN => []]]];
        $plesk->planNames = [PleskStandIn::PLAN => 'Default Domain', PleskStandIn::ADDON => 'Backup', self::G_R9_PLAN => 'Basic'];

        return $plesk;
    }

    /**
     * Check (3): in both scopes the main plan is the GUID the service-plan
     * list answers ok, never the add-on plan; a customised subscription
     * still gets it; a reseller's plan is read with <owner-id> and carries
     * the reseller; a subscription on an add-on plan alone follows no
     * service plan (main_plan null, no error).
     *
     * @dataProvider scopeProvider
     */
    public function testTheMainPlanIsTheOneTheServicePlanListAnswers(string $scope): void
    {
        $plesk = self::planned();
        $source = self::source($plesk);

        $webspaces = array_column($source->webspaces($scope, [PleskSource::FACT_PLANS]), null, 'id');

        $default = ['guid' => PleskStandIn::PLAN, 'name' => 'Default Domain', 'reseller' => null];
        self::assertSame([PleskStandIn::PLAN, PleskStandIn::ADDON], $webspaces[1]['plan_guids']);
        self::assertSame($default, $webspaces[1]['main_plan']);
        self::assertSame('', $webspaces[1]['main_plan_error']);
        self::assertSame($default, $webspaces[2]['main_plan'], 'a customised subscription still has its main plan');
        self::assertSame(['guid' => self::G_R9_PLAN, 'name' => 'Basic', 'reseller' => ['id' => '9', 'login' => 'res1', 'guid' => PleskStandIn::resellerGuid(9)]], $webspaces[3]['main_plan']);
        self::assertSame([null, ''], [$webspaces[4]['main_plan'], $webspaces[4]['main_plan_error']], 'an add-on plan is never the main plan');
        self::assertSame([], $source->notes());
        self::assertSame(1, $plesk->count('reseller'), 'the reseller list is read once');
        self::assertSame(['9', '9'], self::planOwners($plesk));
        $adminRead = '<filter><guid>' . PleskStandIn::PLAN . '</guid><guid>' . PleskStandIn::ADDON . '</guid><guid>' . self::G_R9_PLAN . '</guid></filter>';
        self::assertContains('<service-plan><get>' . $adminRead . '</get></service-plan>', $plesk->requests, 'every GUID of every subscription, the customised one included');
        if ($scope === 'plan-items') {
            self::assertSame([[], [], [], []], array_column($webspaces, 'plan_items'));
        } else {
            self::assertArrayNotHasKey('switch', $webspaces[1]);
            self::assertArrayNotHasKey('owner_guid', $webspaces[1]);
        }
    }

    /**
     * Check (3): a plan neither list can read gives main_plan null with
     * its reason; in scope all the subscription is never left out. In
     * scope plan-items the leave-out rule is unchanged: it looks only at
     * subscriptions that follow their plans, so the customised one stays.
     */
    public function testAPlanNoListCanReadGivesNoMainPlanAndInScopeAllLeavesNothingOut(): void
    {
        foreach (['all', 'plan-items'] as $scope) {
            $plesk = self::planned();
            $plesk->planAnswers = ['service-plan ' . PleskStandIn::PLAN => ['1000', 'Internal error'], 'service-plan-addon ' . PleskStandIn::PLAN => ['1013', 'There is no such a service plan']];
            $source = self::source($plesk);

            $webspaces = array_column($source->webspaces($scope, [PleskSource::FACT_PLANS]), null, 'id');

            $why = 'the plan ' . PleskStandIn::PLAN . ': Internal error';
            if ($scope === 'all') {
                self::assertSame([1, 2, 3, 4], array_keys($webspaces));
                self::assertSame([null, $why], [$webspaces[1]['main_plan'], $webspaces[1]['main_plan_error']]);
                self::assertSame([], $source->notes());
            } else {
                self::assertSame([2, 3, 4], array_keys($webspaces), 'the leave-out of the plan items is unchanged');
                self::assertSame('left out of the backup: Plesk could not report its plan items (' . $why . ')', $source->notes()[0]['reason']);
            }
            self::assertSame([null, $why], [$webspaces[2]['main_plan'], $webspaces[2]['main_plan_error']], $scope . ': the customised subscription keeps no main plan, with the reason');
            self::assertSame('Basic', $webspaces[3]['main_plan']['name']);
        }
    }

    /**
     * A reseller's plan the reseller reads cannot reach (the reseller list
     * fails): no main plan, the reason given, the subscription kept.
     */
    public function testAResellersPlanThatCannotBeReadGivesItsReason(): void
    {
        $plesk = self::planned();
        $plesk->fail = static fn (string $r): ?string => str_starts_with($r, '<reseller>') ? 'busy' : null;
        $source = self::source($plesk);

        $w = array_column($source->webspaces('all', [PleskSource::FACT_PLANS]), null, 'id')[3];

        self::assertNull($w['main_plan']);
        self::assertSame('the plan ' . self::G_R9_PLAN . ': the resellers could not be read: Plesk API-RPC error: busy', $w['main_plan_error']);
    }

    /**
     * Check (3), a customised (locked) subscription alone on its service
     * plan: the administrator's plan G_SOLO for subscription 2, reseller
     * 9's plan G_R9_SOLO for subscription 3, which no subscription that
     * follows its plans shares. With FACT_PLANS both are read and give
     * the main plan in both scopes; without it no request names them, so
     * the reads stay 0.3.0's.
     *
     * @dataProvider scopeProvider
     */
    public function testALockedSubscriptionAloneOnItsPlanStillGetsItsMainPlan(string $scope): void
    {
        $make = static function (): PleskStandIn {
            $plesk = (new PleskStandIn())
                ->add(1, [])
                ->add(2, ['plans' => [self::G_SOLO], 'locked' => true])
                ->add(3, ['plans' => [self::G_R9_SOLO], 'locked' => true, 'owner' => ['id' => '6'], 'vendor' => PleskStandIn::resellerGuid(9)]);
            $plesk->plans[self::G_SOLO] = [];
            $plesk->resellers = [9 => ['login' => 'res1', 'plans' => [self::G_R9_SOLO => []]]];
            $plesk->planNames = [PleskStandIn::PLAN => 'Default Domain', self::G_SOLO => 'Solo', self::G_R9_SOLO => 'Reseller solo'];

            return $plesk;
        };
        $plesk = $make();
        $source = self::source($plesk);

        $webspaces = array_column($source->webspaces($scope, [PleskSource::FACT_PLANS]), null, 'id');

        self::assertSame([1, 2, 3], array_keys($webspaces));
        self::assertSame([['guid' => self::G_SOLO, 'name' => 'Solo', 'reseller' => null], ''], [$webspaces[2]['main_plan'], $webspaces[2]['main_plan_error']], "a locked subscription alone on the administrator's plan");
        self::assertSame([['guid' => self::G_R9_SOLO, 'name' => 'Reseller solo', 'reseller' => ['id' => '9', 'login' => 'res1', 'guid' => PleskStandIn::resellerGuid(9)]], ''], [$webspaces[3]['main_plan'], $webspaces[3]['main_plan_error']], "a locked subscription alone on a reseller's plan");
        self::assertSame([], $source->notes());
        $planReads = array_values(array_filter($plesk->requests, static fn (string $r): bool => str_starts_with($r, '<service-plan>')));
        self::assertNotSame([], array_filter($planReads, static fn (string $r): bool => str_contains($r, '<guid>' . self::G_SOLO . '</guid>')));
        self::assertNotSame([], array_filter($planReads, static fn (string $r): bool => str_contains($r, '<guid>' . self::G_R9_SOLO . '</guid>') && str_contains($r, '<owner-id>9</owner-id>')));

        foreach ([[], [PleskSource::FACT_SWITCH, PleskSource::FACT_OWNERS]] as $facts) {
            $plain = $make();
            self::source($plain)->webspaces($scope, $facts);
            foreach ($plain->requests as $request) {
                self::assertStringNotContainsString(self::G_SOLO, $request, 'facts: ' . implode(', ', $facts));
                self::assertStringNotContainsString(self::G_R9_SOLO, $request, 'facts: ' . implode(', ', $facts));
            }
        }
    }

    /**
     * Check (3): a subscription for which Plesk gives two GUIDs that both
     * answer as service plans has no main plan, with the reason; it is
     * kept, and the other subscription on one of them keeps its plan.
     *
     * @dataProvider scopeProvider
     */
    public function testTwoServicePlansGiveNoMainPlan(string $scope): void
    {
        $plesk = (new PleskStandIn())->add(1, ['plans' => [PleskStandIn::PLAN, self::G_SOLO]])->add(2, []);
        $plesk->plans[self::G_SOLO] = [];
        $plesk->planNames = [PleskStandIn::PLAN => 'Default Domain', self::G_SOLO => 'Solo'];
        $source = self::source($plesk);

        $webspaces = array_column($source->webspaces($scope, [PleskSource::FACT_PLANS]), null, 'id');

        self::assertSame([1, 2], array_keys($webspaces));
        self::assertSame([null, 'Plesk gave 2 service plans for the subscription (' . PleskStandIn::PLAN . ', ' . self::G_SOLO . ')'], [$webspaces[1]['main_plan'], $webspaces[1]['main_plan_error']]);
        self::assertSame('Default Domain', $webspaces[2]['main_plan']['name']);
    }

    /**
     * Check (4): the customers' GUIDs from one <customer><get> per 200
     * distinct customer ids (not per subscription), a reseller's own
     * subscription's owner GUID and reseller from the reseller list, the
     * administrator's subscription with neither.
     */
    public function testTheOwnersGuidsAreReadInBulk(): void
    {
        $plesk = new PleskStandIn();
        $plesk->resellers = [9 => ['login' => 'res1']];
        for ($id = 1; $id <= 450; $id++) {
            $customer = 100 + intdiv($id - 1, 2);
            $plesk->customers[$customer] = ['login' => 'c' . $customer, 'guid' => sprintf('c0c0c0c0-0000-4000-8000-%012d', $customer), 'reseller' => null];
            $plesk->accounts['id:' . $customer] = ['id' => (string) $customer, 'login' => 'c' . $customer, 'type' => 'customer'];
            $plesk->add($id, ['owner' => ['id' => (string) $customer]]);
        }
        $plesk->add(451, ['owner' => ['id' => '9'], 'vendor' => PleskStandIn::resellerGuid(9)]);
        $plesk->add(452, ['owner' => ['login' => 'admin']]);

        $webspaces = array_column(self::source($plesk)->webspaces('all', [PleskSource::FACT_OWNERS]), null, 'id');

        self::assertSame(2, $plesk->count('customer'), '225 distinct customers: two reads of up to 200');
        self::assertSame(1, $plesk->count('reseller'));
        self::assertSame(['c0c0c0c0-0000-4000-8000-000000000100', null, ''], [$webspaces[1]['owner_guid'], $webspaces[1]['reseller'], $webspaces[1]['owner_facts_error']]);
        self::assertSame($webspaces[1]['owner_guid'], $webspaces[2]['owner_guid'], 'two subscriptions of one customer');
        self::assertSame('c0c0c0c0-0000-4000-8000-000000000324', $webspaces[450]['owner_guid']);
        $res1 = ['id' => '9', 'login' => 'res1', 'guid' => PleskStandIn::resellerGuid(9)];
        self::assertSame([PleskStandIn::resellerGuid(9), $res1, ''], [$webspaces[451]['owner_guid'], $webspaces[451]['reseller'], $webspaces[451]['owner_facts_error']]);
        self::assertSame([null, null, ''], [$webspaces[452]['owner_guid'], $webspaces[452]['reseller'], $webspaces[452]['owner_facts_error']], "the administrator's subscription");
        self::assertSame(227, count(array_unique($plesk->lookups)), 'one pm_Client lookup per distinct owner');
        self::assertCount(227, $plesk->lookups);
        $customerReads = array_values(array_filter($plesk->requests, static fn (string $r): bool => str_starts_with($r, '<customer>')));
        self::assertStringStartsWith('<customer><get><filter><id>100</id><id>101</id>', $customerReads[0]);
        self::assertStringEndsWith('</filter><dataset><gen_info/></dataset></get></customer>', $customerReads[0]);
    }

    /**
     * Check (4), inferred, not shown by the lab (the image's trial
     * licence allows one client account): a customer's subscription
     * whose vendor-guid is a reseller's GUID belongs to that reseller, as
     * a reseller's own subscription's vendor-guid is the reseller's GUID
     * (fixtures reseller-webspace-get-response.xml, reseller-get-response.xml).
     * A customer of the administrator (vendor-guid the administrator's
     * GUID, inventory-reads.sh section 7) has no reseller.
     */
    public function testInferredACustomerSubscriptionWhoseVendorIsAResellerBelongsToThatReseller(): void
    {
        $plesk = (new PleskStandIn())
            ->add(1, ['owner' => ['id' => '6'], 'vendor' => PleskStandIn::resellerGuid(9)])
            ->add(2, ['owner' => ['id' => '5']]);
        $plesk->resellers = [9 => ['login' => 'res1'], 10 => ['login' => 'res2']];

        $webspaces = array_column(self::source($plesk)->webspaces('all', [PleskSource::FACT_OWNERS]), null, 'id');

        self::assertSame(['c6c6c6c6-0000-4000-8000-000000000006', ['id' => '9', 'login' => 'res1', 'guid' => PleskStandIn::resellerGuid(9)], ''], [$webspaces[1]['owner_guid'], $webspaces[1]['reseller'], $webspaces[1]['owner_facts_error']]);
        self::assertSame(['c5c5c5c5-0000-4000-8000-000000000005', null, ''], [$webspaces[2]['owner_guid'], $webspaces[2]['reseller'], $webspaces[2]['owner_facts_error']]);
        self::assertSame(['customer' => 1, 'reseller' => 1], ['customer' => $plesk->count('customer'), 'reseller' => $plesk->count('reseller')]);
    }

    /** @return array<string, array{0: callable(PleskStandIn): void, 1: int, 2: ?string, 3: ?array<string, string>, 4: string}> */
    public static function failedOwnerReadProvider(): array
    {
        $res = ['id' => '9', 'login' => 'res1', 'guid' => PleskStandIn::resellerGuid(9)];

        return [
            'the customer read fails' => [static function (PleskStandIn $p): void {
                $p->fail = static fn (string $r): ?string => str_starts_with($r, '<customer>') ? 'busy' : null;
            }, 1, null, null, 'the customer with id 5: Plesk API-RPC error: busy'],
            'the customer read answers an error' => [static function (PleskStandIn $p): void {
                $p->customerAnswers[5] = ['1000', 'Internal error'];
            }, 1, null, null, 'the customer with id 5: Internal error'],
            'the customer is missing from the answer' => [static function (PleskStandIn $p): void {
                $p->customerAnswers[5] = 'missing';
            }, 1, null, null, 'the customer with id 5: it is missing from the answer'],
            'the customer has no guid' => [static function (PleskStandIn $p): void {
                $p->customerAnswers[5] = 'no guid';
            }, 1, null, null, 'the customer with id 5: Plesk gave the customer without its guid'],
            'the reseller list fails, a customer' => [static function (PleskStandIn $p): void {
                $p->fail = static fn (string $r): ?string => str_starts_with($r, '<reseller>') ? 'busy' : null;
            }, 1, 'c5c5c5c5-0000-4000-8000-000000000005', null, 'the resellers could not be read: Plesk API-RPC error: busy'],
            'the reseller list fails, a reseller' => [static function (PleskStandIn $p): void {
                $p->fail = static fn (string $r): ?string => str_starts_with($r, '<reseller>') ? 'busy' : null;
            }, 2, null, null, 'the resellers could not be read: Plesk API-RPC error: busy'],
            'the reseller list does not name the owner' => [static function (PleskStandIn $p): void {
                $p->resellers = [];
            }, 2, null, null, 'the reseller list does not name the reseller with id 9'],
            'no vendor-guid' => [static function (PleskStandIn $p): void {
                $p->webspaces[1]['vendor'] = null;
            }, 1, 'c5c5c5c5-0000-4000-8000-000000000005', null, 'the answer has no vendor-guid, so its reseller is unknown'],
            'the owner is unknown' => [static function (PleskStandIn $p): void {
                $p->webspaces[1]['owner'] = ['id' => '77'];
            }, 1, null, null, 'the owner is unknown: the account with id 77: no such account'],
            'a reseller without its guid, a customer whose vendor-guid names no reseller' => [static function (PleskStandIn $p): void {
                $p->resellers[10] = ['login' => 'res2', 'guid' => ''];
                $p->webspaces[1]['vendor'] = PleskStandIn::resellerGuid(10);
            }, 1, 'c5c5c5c5-0000-4000-8000-000000000005', null, 'Plesk gave the reseller res2 without its guid, so the reseller is unknown'],
            'the reseller is read' => [static function (PleskStandIn $p): void {
            }, 2, PleskStandIn::resellerGuid(9), $res, ''],
        ];
    }

    /**
     * Check (4): a read that fails gives its reason in owner_facts_error,
     * leaves the fact null and keeps the subscription, and adds no note.
     *
     * @dataProvider failedOwnerReadProvider
     * @param ?array<string, string> $reseller
     */
    public function testAnOwnerFactThatCannotBeReadGivesItsReason(callable $break, int $id, ?string $guid, ?array $reseller, string $why): void
    {
        $plesk = (new PleskStandIn())->add(1, ['owner' => ['id' => '5']])->add(2, ['owner' => ['id' => '9'], 'vendor' => PleskStandIn::resellerGuid(9)]);
        $plesk->resellers = [9 => ['login' => 'res1']];
        $break($plesk);
        $source = self::source($plesk);

        $webspaces = array_column($source->webspaces('all', [PleskSource::FACT_OWNERS]), null, 'id');

        self::assertSame([1, 2], array_keys($webspaces));
        self::assertSame([$guid, $reseller, $why], [$webspaces[$id]['owner_guid'], $webspaces[$id]['reseller'], $webspaces[$id]['owner_facts_error']]);
        self::assertSame([], $source->notes());
    }

    /**
     * Check (5), 1,000 subscriptions with every fact asked: each owned by
     * its own customer (1,000 distinct customers), the first 900 on one of
     * the administrator's three plans, every third of them with its
     * add-on plan too, and the last 100 on one of two resellers' plans
     * (customers of those resellers). Each subscription has one
     * subdomain, so the statistics read is not needed.
     *
     * The requests, whatever the number of subscriptions, are a few per
     * 200: webspace 5 (the gets, <permissions/> in them), site 10 (5 by
     * parent-id, 5 for the main domains), service-plan 3 and
     * service-plan-addon 3 (one by GUID as the administrator, then one per
     * reseller with <owner-id>, since the resellers' plans answer 1013 to
     * the administrator), reseller 1, customer 5, mail 10 (2,000 domains),
     * database 5, db_server 1: 43 in all, none per subscription. Without
     * the facts the same server takes 31 (the customer and reseller reads
     * and four plan reads are the facts' own; scope all reads no plan
     * otherwise). The pm_Client lookups are one per distinct owner, here
     * 1,000, as for 0.3.0's inventory (they read the panel's own objects,
     * not API-RPC).
     *
     * The time, worked out (a stand-in cannot time Plesk): S3-L1 measured
     * one subscription's webspace get with <permissions/> at 0.607 s at
     * the slowest of ten, and the inventory's webspace get at 1.479 s at
     * the slowest (median 0.575 s). Five gets at 0.607 s and the other 38
     * requests at 1.479 s give 3.0 + 56.2 = 59.2 s, above
     * Inventory::MAX_SECONDS (50 s); at the median, 43 x 0.575 s = 24.7 s.
     * The 31 requests the inventory already makes without the facts give
     * 45.8 s at the slowest; the facts add 12 requests, 17.7 s at the
     * slowest and 6.9 s at the median. One subscription shows the cost of
     * a call, not how it grows with 200 ids in it (S3-L1), so the lab's
     * single-subscription times are a floor; S4-E4's count reads only
     * the webspace gets, the plans and the customers (17 requests:
     * 3.0 + 12 x 1.479 = 20.8 s at the slowest). The lab's own times of
     * the new reads (inventory-reads.sh section 7, slowest of ten) are
     * far below 1.479 s: a customer get 0.069 s, the reseller list
     * 0.071 s, the service plans with an empty filter 0.301 s.
     */
    public function testAThousandSubscriptionsWithEveryFactAreReadInAFewRequests(): void
    {
        $plans = ['e1e1e1e1-0000-4000-8000-000000000001', 'e1e1e1e1-0000-4000-8000-000000000002', 'e1e1e1e1-0000-4000-8000-000000000003'];
        $r1 = 'f1f1f1f1-0000-4000-8000-000000000001';
        $r2 = 'f2f2f2f2-0000-4000-8000-000000000002';
        $plesk = new PleskStandIn();
        $plesk->plans = array_fill_keys($plans, []);
        $plesk->resellers = [7 => ['login' => 'res1', 'plans' => [$r1 => []]], 8 => ['login' => 'res2', 'plans' => [$r2 => []]]];
        for ($id = 1; $id <= 1000; $id++) {
            $customer = 10000 + $id;
            $reseller = $id > 900 ? ($id % 2 === 0 ? 7 : 8) : null;
            $plesk->customers[$customer] = ['login' => 'c' . $id, 'guid' => sprintf('c0c0c0c0-0000-4000-8000-%012d', $customer), 'reseller' => $reseller];
            $plesk->accounts['id:' . $customer] = ['id' => (string) $customer, 'login' => 'c' . $id, 'type' => 'customer'];
            $plesk->add($id, [
                'owner' => ['id' => (string) $customer],
                'plans' => $reseller === null ? ($id % 3 === 0 ? [$plans[$id % 3], PleskStandIn::ADDON] : [$plans[$id % 3]]) : [$reseller === 7 ? $r1 : $r2],
                'vendor' => $reseller === null ? PleskStandIn::ADMIN_GUID : PleskStandIn::resellerGuid($reseller),
                'switch' => $id % 2 === 0,
                'children' => [[100000 + $id, 'sub.w' . $id . '.example.test', sprintf('%08x-3333-4000-8000-%012x', $id, $id), 0]],
            ]);
        }

        $source = self::source($plesk);
        $webspaces = $source->webspaces('all', [PleskSource::FACT_SWITCH, PleskSource::FACT_PLANS, PleskSource::FACT_OWNERS]);

        self::assertCount(1000, $webspaces);
        self::assertSame([], $source->notes());
        $counts = [];
        foreach (['webspace', 'site', 'service-plan', 'service-plan-addon', 'reseller', 'customer', 'mail', 'database', 'db_server'] as $operator) {
            $counts[$operator] = $plesk->count($operator);
        }
        self::assertSame(['webspace' => 5, 'site' => 10, 'service-plan' => 3, 'service-plan-addon' => 3, 'reseller' => 1, 'customer' => 5, 'mail' => 10, 'database' => 5, 'db_server' => 1], $counts);
        self::assertCount(43, $plesk->requests, 'nothing else is asked');
        self::assertCount(1000, $plesk->lookups, 'one pm_Client lookup per distinct owner');
        self::assertSame(0, $plesk->planItemCalls);
        $w = array_column($webspaces, null, 'id');
        self::assertSame([false, $plans[0], [$plans[0], PleskStandIn::ADDON], null], [$w[3]['switch'], $w[3]['main_plan']['guid'], $w[3]['plan_guids'], $w[3]['reseller']]);
        self::assertSame([true, $plans[1], 'c0c0c0c0-0000-4000-8000-000000010004'], [$w[4]['switch'], $w[4]['main_plan']['guid'], $w[4]['owner_guid']]);
        self::assertSame(['res1', $r1], [$w[902]['reseller']['login'], $w[902]['main_plan']['guid']]);
        self::assertSame('res1', $w[902]['main_plan']['reseller']['login']);
        self::assertSame('c0c0c0c0-0000-4000-8000-000000010902', $w[902]['owner_guid']);
        foreach ($w as $one) {
            self::assertSame(['', '', ''], [$one['switch_error'], $one['main_plan_error'], $one['owner_facts_error']], (string) $one['id']);
        }

        $without = clone $plesk;
        $without->requests = [];
        self::source($without)->webspaces('all');
        self::assertCount(31, $without->requests, 'the same server without the facts');
    }

    /**
     * Check (6): one call lists every service plan (the administrator's,
     * then each reseller's with its <owner-id>), never an add-on plan;
     * every reseller; every customer, with the words of SCREENS-4 3c. A
     * reseller's customer (gen_info owner-id) is Plesk's documented
     * answer, pinned on the stand-in: the lab cannot create one.
     */
    public function testChoicesListEveryPlanCustomerAndReseller(): void
    {
        $plesk = new PleskStandIn();
        $plesk->plans = [PleskStandIn::PLAN => [], self::G5 => []];
        $plesk->planNames = [PleskStandIn::PLAN => 'Default Domain', self::G5 => 'Unlimited', self::G_R9_PLAN => 'Basic', PleskStandIn::ADDON => 'Backup', self::G_R9_ADDON => 'Extra'];
        $plesk->resellers = [9 => ['login' => 'Webco', 'plans' => [self::G_R9_PLAN => []], 'addons' => [self::G_R9_ADDON => []]], 10 => ['login' => 'res2']];
        $plesk->customers[7] = ['login' => 'alice', 'guid' => 'c7c7c7c7-0000-4000-8000-000000000007', 'reseller' => 9];

        $choices = self::source($plesk)->choices();

        $webco = ['id' => '9', 'login' => 'Webco', 'guid' => PleskStandIn::resellerGuid(9)];
        self::assertSame([
            ['guid' => self::G_R9_PLAN, 'name' => 'Basic', 'reseller' => $webco, 'words' => 'Basic (reseller Webco)'],
            ['guid' => PleskStandIn::PLAN, 'name' => 'Default Domain', 'reseller' => null, 'words' => 'Default Domain'],
            ['guid' => self::G5, 'name' => 'Unlimited', 'reseller' => null, 'words' => 'Unlimited'],
        ], $choices['plans']);
        self::assertSame([
            ['guid' => 'c7c7c7c7-0000-4000-8000-000000000007', 'id' => '7', 'login' => 'alice', 'type' => 'customer', 'reseller' => $webco, 'words' => 'alice (customer of reseller Webco)'],
            ['guid' => 'c5c5c5c5-0000-4000-8000-000000000005', 'id' => '5', 'login' => 'cust1', 'type' => 'customer', 'reseller' => null, 'words' => 'cust1'],
            ['guid' => 'c6c6c6c6-0000-4000-8000-000000000006', 'id' => '6', 'login' => 'cust2', 'type' => 'customer', 'reseller' => null, 'words' => 'cust2'],
            ['guid' => PleskStandIn::resellerGuid(10), 'id' => '10', 'login' => 'res2', 'type' => 'reseller', 'reseller' => null, 'words' => 'res2 (reseller)'],
            ['guid' => PleskStandIn::resellerGuid(9), 'id' => '9', 'login' => 'Webco', 'type' => 'reseller', 'reseller' => null, 'words' => 'Webco (reseller)'],
        ], $choices['clients']);
        self::assertSame([
            self::RESELLER_LIST,
            '<service-plan><get><filter/></get></service-plan>',
            '<service-plan><get><filter/><owner-id>9</owner-id></get></service-plan>',
            '<service-plan><get><filter/><owner-id>10</owner-id></get></service-plan>',
            '<customer><get><filter/><dataset><gen_info/></dataset></get></customer>',
        ], $plesk->requests);
    }

    /** A server without resellers or customers: the administrator's plans alone. */
    public function testChoicesOfAServerWithoutCustomers(): void
    {
        $plesk = new PleskStandIn();
        $plesk->customers = [];
        $plesk->planNames = [PleskStandIn::PLAN => 'Default Domain'];

        $choices = self::source($plesk)->choices();

        self::assertSame(['Default Domain'], array_column($choices['plans'], 'words'));
        self::assertSame([], $choices['clients']);
    }

    /**
     * A reseller Plesk gave without its login is no match for a customer
     * whose gen_info has no owner-login: that customer, whose vendor-guid
     * is the administrator's, belongs to no reseller.
     */
    public function testChoicesMatchNoResellerByAnEmptyLogin(): void
    {
        $plesk = new PleskStandIn();
        $plesk->resellers = [10 => ['login' => '']];
        $plesk->customers = [5 => ['login' => 'cust1', 'guid' => 'c5c5c5c5-0000-4000-8000-000000000005', 'reseller' => null, 'no_owner_login' => true]];

        $clients = array_column(self::source($plesk)->choices()['clients'], null, 'guid');

        self::assertSame([null, 'cust1'], [$clients['c5c5c5c5-0000-4000-8000-000000000005']['reseller'], $clients['c5c5c5c5-0000-4000-8000-000000000005']['words']]);
    }

    /** A list read that fails fails the whole call: a picker that misses items is not offered. */
    public function testChoicesFailWhenAListCannotBeRead(): void
    {
        foreach (['<reseller>' => 'Plesk could not list the resellers: Plesk API-RPC error: busy', '<customer>' => 'Plesk API-RPC error: busy', '<service-plan>' => 'Plesk API-RPC error: busy'] as $start => $message) {
            $plesk = new PleskStandIn();
            $plesk->fail = static fn (string $r): ?string => str_starts_with($r, $start) ? 'busy' : null;
            try {
                self::source($plesk)->choices();
                self::fail($start . ' failed and choices() answered');
            } catch (RuntimeException $e) {
                self::assertSame($message, $e->getMessage());
            }
        }
    }

    /**
     * The empty-filter answers the lab recorded (inventory-reads.sh
     * section 7): every service plan of the administrator and the only
     * customer, read by choices().
     */
    public function testTheRecordedChoicesAnswersAreRead(): void
    {
        $dir = __DIR__ . '/fixtures/contract/api/plesk-xml/';
        $answers = [
            '<service-plan><get><filter/></get></service-plan>' => 'inventory-service-plan-get-all',
            '<customer><get><filter/><dataset><gen_info/></dataset></get></customer>' => 'inventory-customer-get-all',
            self::RESELLER_LIST => 'inventory-reseller-get',
        ];
        $rpc = static function (string $request) use ($answers, $dir): SimpleXMLElement {
            self::assertArrayHasKey($request, $answers);
            self::assertStringContainsString($request, (string) file_get_contents($dir . $answers[$request] . '-request.xml'));

            return new SimpleXMLElement((string) file_get_contents($dir . $answers[$request] . '-response.xml'));
        };
        $source = new PleskSource(static fn (): array => [], $rpc, static fn () => false, static fn (string $by, string $v): object => throw new RuntimeException('no lookup'));

        $choices = $source->choices();

        $recorded = new SimpleXMLElement((string) file_get_contents($dir . 'inventory-service-plan-get-all-response.xml'));
        $names = array_map('strval', $recorded->xpath('//result/name'));
        sort($names);
        self::assertSame($names, array_column($choices['plans'], 'words'));
        self::assertContains('Default Domain', array_column($choices['plans'], 'words'));
        self::assertSame(['cust1'], array_column($choices['clients'], 'words'));
        $customer = new SimpleXMLElement((string) file_get_contents($dir . 'inventory-customer-get-all-response.xml'));
        self::assertSame((string) $customer->xpath('//gen_info/guid')[0], $choices['clients'][0]['guid']);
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

    /** The pm_Domain stand-in of an older test: an exception from Plesk that is not a RuntimeException is caught too. */
    public function testAnyThrowableFromPleskLeavesTheWebspaceOut(): void
    {
        $plesk = (new PleskStandIn())->add(1, []);
        $domains = $plesk->domains();
        $broken = new class () {
            public function getId(): int { throw new Exception('gone'); }
        };
        $source = new PleskSource(static fn (): array => [$broken, ...$domains], static fn (string $r): SimpleXMLElement => $plesk->rpc($r), static fn () => false, static fn (string $by, string $v): object => $plesk->client($by, $v));

        self::assertSame([1], array_column($source->webspaces('all'), 'id'));
        self::assertSame('a webspace is left out of the backup: Plesk could not report its id (gone)', $source->notes()[0]['reason']);
    }
}
