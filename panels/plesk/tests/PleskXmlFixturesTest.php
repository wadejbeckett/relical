<?php

declare(strict_types=1);

namespace Noiz\Relical\Tests;

use DOMDocument;
use DOMXPath;
use PHPUnit\Framework\TestCase;

/**
 * The XML that tests/docker/plesk-facts.sh exchanged with a real Plesk's
 * agent.php (fixtures/contract/api/plesk-xml/), checked for the facts the
 * bulk inventory reads and the control interface are built on, so a
 * fixture edited by hand cannot drift from what Plesk sent. The facts and
 * the plan's assumptions are in docs/contract/0.3.0-pinned-plesk.md.
 */
final class PleskXmlFixturesTest extends TestCase
{
    private const GUID = '/^[0-9a-f][0-9a-f-]{7,63}$/';
    private const NOT_UTF8 = 'extension-echo-non-ascii-response.xml';

    private static function dir(): string
    {
        return __DIR__ . '/fixtures/contract/api/plesk-xml';
    }

    private static function xpath(string $name): DOMXPath
    {
        $doc = new DOMDocument();
        self::assertTrue($doc->loadXML((string) file_get_contents(self::dir() . '/' . $name)), $name . ' is not XML');
        return new DOMXPath($doc);
    }

    private static function text(string $name, string $query): string
    {
        return (string) self::xpath($name)->evaluate('string(' . $query . ')');
    }

    private static function nodes(string $name, string $query): int
    {
        return (int) self::xpath($name)->evaluate('count(' . $query . ')');
    }

    public function testEveryRequestHasItsResponseAndEveryFileIsXml(): void
    {
        $files = array_map('basename', glob(self::dir() . '/*.xml') ?: []);
        self::assertGreaterThan(20, count($files));
        foreach ($files as $file) {
            self::assertMatchesRegularExpression('/-(request|response)\.xml$/', $file);
            $other = preg_replace_callback('/-(request|response)\.xml$/', fn ($m) => $m[1] === 'request' ? '-response.xml' : '-request.xml', $file);
            self::assertContains($other, $files, $file . ' has no partner');
            if ($file === self::NOT_UTF8) {
                continue;
            }
            self::assertTrue(mb_check_encoding((string) file_get_contents(self::dir() . '/' . $file), 'UTF-8'), $file);
            self::xpath($file);
        }
    }

    public function testANonAsciiRequestValueComesBackAsLatin1(): void
    {
        $raw = (string) file_get_contents(self::dir() . '/' . self::NOT_UTF8);
        self::assertFalse(mb_check_encoding($raw, 'UTF-8'));
        self::assertStringContainsString("<name>b\xFCcher</name>", $raw);
        self::assertStringContainsString("<other>\xC5\x82\xA4</other>", $raw);
    }

    public function testTheOwnerOfAWebspaceIsAnIdForACustomerAndALoginForTheAdministrator(): void
    {
        $g = '/packet/webspace/get/result/data/gen_info';
        self::assertSame(1, self::nodes('webspace-get-customer-owned-response.xml', $g . '/owner-id'));
        self::assertSame(0, self::nodes('webspace-get-customer-owned-response.xml', $g . '/owner-login'));
        self::assertSame(0, self::nodes('webspace-get-admin-owned-response.xml', $g . '/owner-id'));
        self::assertSame('admin', self::text('webspace-get-admin-owned-response.xml', $g . '/owner-login'));
    }

    /**
     * F60, recorded by tests/docker/reseller-plans.sh: a reseller's plan
     * and add-on plan answer 1013 to the administrator's reads by GUID
     * and ok, owner named by `<owner-id>`, with the reseller's id; the
     * reseller list names the reseller by its id and, on a server without
     * resellers, answers one ok result with neither an id nor data.
     */
    public function testAResellersPlansAreReadOnlyWithItsOwnerId(): void
    {
        foreach (['service-plan', 'service-plan-addon'] as $list) {
            $admin = 'reseller-' . $list . '-get-admin-response.xml';
            self::assertSame(2, self::nodes($admin, '/packet/' . $list . '/get/result'));
            self::assertSame(2, self::nodes($admin, '/packet/' . $list . '/get/result[errcode = "1013"]'));
            $owner = 'reseller-' . $list . '-get-owner-response.xml';
            self::assertStringContainsString('</filter><owner-id>2</owner-id></get>', (string) file_get_contents(self::dir() . '/reseller-' . $list . '-get-owner-request.xml'));
            self::assertSame(1, self::nodes($owner, '/packet/' . $list . '/get/result[status = "ok"]'));
            self::assertSame('2', self::text($owner, '/packet/' . $list . '/get/result[status = "ok"]/owner-id'));
            self::assertSame(0, self::nodes($owner, '/packet/' . $list . '/get/result/owner-login'));
            self::assertSame(1, self::nodes($owner, '/packet/' . $list . '/get/result[errcode = "1013"]'));
        }
        self::assertSame(2, self::nodes('reseller-service-plan-get-owner-response.xml', '//result[status = "ok"]/plan-items/item'));
        self::assertSame('2', self::text('reseller-get-response.xml', '/packet/reseller/get/result/id'));
        self::assertSame('res1', self::text('reseller-get-response.xml', '/packet/reseller/get/result/data/gen-info/login'));
        self::assertSame('2', self::text('reseller-webspace-get-response.xml', '/packet/webspace/get/result/data/gen_info/owner-id'));
        self::assertSame(1, self::nodes('reseller-get-none-response.xml', '/packet/reseller/get/result'));
        self::assertSame('ok', self::text('reseller-get-none-response.xml', '/packet/reseller/get/result/status'));
        self::assertSame(0, self::nodes('reseller-get-none-response.xml', '/packet/reseller/get/result/*[name() != "status"]'));
        self::assertSame(0, self::nodes('reseller-get-response.xml', '//password[. != "(removed)"]'), 'no password hash in a fixture');
    }

    /**
     * Task S4-E1, recorded by tests/docker/inventory-reads.sh sections 6
     * and 7: the webspace get with <permissions/> (after the other
     * datasets, in both scopes) gives the switch Backup with Relical as
     * a permission name and value beside Plesk's own, its answer puts
     * `permissions` before `plan-items`, and a subscription whose own
     * value was set is locked while synchronized stays true.
     */
    public function testTheSwitchIsAPermissionOfTheWebspaceGet(): void
    {
        $perm = 'ext_permission_relical_relical_backup';
        $cases = [
            'inventory-webspace-get-permissions' => ['<dataset><gen_info/><subscriptions/><plan-items/><permissions/></dataset>', 'true', 'false', ['gen_info', 'subscriptions', 'permissions', 'plan-items']],
            'inventory-webspace-get-permissions-locked' => ['<dataset><gen_info/><subscriptions/><plan-items/><permissions/></dataset>', 'false', 'true', ['gen_info', 'subscriptions', 'permissions', 'plan-items']],
            'inventory-webspace-get-permissions-all' => ['<dataset><gen_info/><subscriptions/><permissions/></dataset>', 'false', 'false', ['gen_info', 'subscriptions', 'permissions']],
        ];
        foreach ($cases as $name => [$dataset, $value, $locked, $children]) {
            self::assertStringContainsString('</filter>' . $dataset . '</get></webspace>', (string) file_get_contents(self::dir() . '/' . $name . '-request.xml'), $name);
            $r = $name . '-response.xml';
            $data = '/packet/webspace/get/result/data';
            self::assertSame('ok', self::text($r, '/packet/webspace/get/result/status'), $name);
            self::assertSame(1, self::nodes($r, $data . '/permissions/permission[name = "' . $perm . '"]'), $name);
            self::assertSame($value, self::text($r, $data . '/permissions/permission[name = "' . $perm . '"]/value'), $name);
            self::assertSame($locked, self::text($r, $data . '/subscriptions/subscription/locked'), $name);
            self::assertSame('true', self::text($r, $data . '/subscriptions/subscription/synchronized'), $name);
            self::assertGreaterThan(10, self::nodes($r, $data . '/permissions/permission'), $name . ': Plesk\'s own permissions are listed too');
            self::assertSame(0, self::nodes($r, $data . '/permissions/permission[not(name) or not(value)]'), $name);
            $names = [];
            foreach (self::xpath($r)->query($data . '/*') ?: [] as $node) {
                $names[] = $node->nodeName;
            }
            self::assertSame($children, $names, $name);
            self::assertMatchesRegularExpression(self::GUID, self::text($r, $data . '/gen_info/vendor-guid'), $name);
        }
    }

    /**
     * Task S4-E1, inventory-reads.sh section 7: a customer read by id
     * gives its guid, `owner-login` admin and the administrator's GUID
     * as `vendor-guid` (also the vendor-guid of its subscription
     * example.test); an id that does not exist answers 1013 with its
     * filter-id. The reseller list of a server without resellers is one
     * bare ok result. The empty-filter reads of choices() list every
     * customer and every service plan of the administrator. No password
     * hash is kept.
     */
    public function testTheOwnerAndChoicesReadsOfTheImage(): void
    {
        $c = '/packet/customer/get/result';
        self::assertSame('<packet><customer><get><filter><id>2</id></filter><dataset><gen_info/></dataset></get></customer></packet>', trim(preg_replace('/^<\?xml[^>]*>\s*/', '', (string) file_get_contents(self::dir() . '/inventory-customer-get-request.xml'))));
        foreach (['inventory-customer-get-response.xml', 'inventory-customer-get-all-response.xml'] as $r) {
            self::assertSame(1, self::nodes($r, $c), $r);
            self::assertSame('ok', self::text($r, $c . '/status'), $r);
            self::assertSame('2', self::text($r, $c . '/id'), $r);
            self::assertSame('cust1', self::text($r, $c . '/data/gen_info/login'), $r);
            self::assertMatchesRegularExpression(self::GUID, self::text($r, $c . '/data/gen_info/guid'), $r);
            self::assertSame('admin', self::text($r, $c . '/data/gen_info/owner-login'), $r);
            self::assertSame(0, self::nodes($r, $c . '/data/gen_info/owner-id'), $r);
            self::assertSame('(removed)', self::text($r, $c . '/data/gen_info/password'), $r . ': no password hash in a fixture');
        }
        self::assertSame(self::text('inventory-customer-get-response.xml', $c . '/data/gen_info/guid'), self::text('inventory-customer-get-all-response.xml', $c . '/data/gen_info/guid'));
        $vendor = self::text('inventory-customer-get-response.xml', $c . '/data/gen_info/vendor-guid');
        self::assertSame($vendor, self::text('inventory-webspace-get-permissions-response.xml', '/packet/webspace/get/result/data/gen_info/vendor-guid'), "the administrator's customer's subscription has the administrator as its vendor");
        self::assertStringContainsString('<filter/>', (string) file_get_contents(self::dir() . '/inventory-customer-get-all-request.xml'));
        self::assertSame('error', self::text('inventory-customer-get-missing-response.xml', $c . '[filter-id = "99999"]/status'));
        self::assertSame('1013', self::text('inventory-customer-get-missing-response.xml', $c . '[filter-id = "99999"]/errcode'));
        self::assertSame('ok', self::text('inventory-customer-get-missing-response.xml', $c . '[id = "2"]/status'));

        self::assertSame(1, self::nodes('inventory-reseller-get-response.xml', '/packet/reseller/get/result'));
        self::assertSame(0, self::nodes('inventory-reseller-get-response.xml', '/packet/reseller/get/result/*[name() != "status"]'));
        self::assertSame('370f3687-2725-4543-b476-f3ee902e2a25', self::text('reseller-get-response.xml', '/packet/reseller/get/result/data/gen-info/guid'));
        self::assertSame(self::text('reseller-get-response.xml', '/packet/reseller/get/result/data/gen-info/guid'), self::text('reseller-webspace-get-response.xml', '/packet/webspace/get/result/data/gen_info/vendor-guid'), "a reseller's own subscription has the reseller as its vendor");

        $p = '/packet/service-plan/get/result';
        self::assertStringContainsString('<service-plan><get><filter/></get></service-plan>', (string) file_get_contents(self::dir() . '/inventory-service-plan-get-all-request.xml'));
        self::assertSame(4, self::nodes('inventory-service-plan-get-all-response.xml', $p . '[status = "ok"]'));
        self::assertSame(4, self::nodes('inventory-service-plan-get-all-response.xml', $p . '[owner-login = "admin"][name != ""][guid != ""]'));
        self::assertSame(1, self::nodes('inventory-service-plan-get-all-response.xml', $p . '[name = "Default Domain"]'));
    }

    public function testGuidsKeepAcrossRenamesAndAChangeOfOwner(): void
    {
        $g = '/packet/webspace/get/result/data/gen_info/guid';
        $s = '/packet/site/get/result/data/gen_info/guid';
        $ws = self::text('webspace-get-customer-owned-response.xml', $g);
        $sub = self::text('site-get-subdomain-response.xml', $s);
        self::assertMatchesRegularExpression(self::GUID, $ws);
        self::assertMatchesRegularExpression(self::GUID, $sub);
        self::assertNotSame($ws, $sub);
        foreach (['webspace-get-renamed', 'webspace-get-idn', 'webspace-get-admin-owned'] as $name) {
            self::assertSame($ws, self::text($name . '-response.xml', $g), $name);
        }
        self::assertSame($ws, self::text('site-get-main-response.xml', $s));
        foreach (['site-get-subdomain-renamed', 'site-get-subdomain-parent-renamed', 'site-get-subdomain-admin-owned'] as $name) {
            self::assertSame($sub, self::text($name . '-response.xml', $s), $name);
        }
        self::assertSame('xn--bcher-kva.test', self::text('webspace-get-idn-response.xml', '/packet/webspace/get/result/data/gen_info/ascii-name'));
    }

    public function testPlanGuidsAreTheMainPlanThenTheAddOnAndCustomisingLocks(): void
    {
        $plans = '/packet/webspace/get/result/data/subscriptions/subscription/plan/plan-guid';
        $x = self::xpath('webspace-get-customer-owned-response.xml');
        self::assertSame(self::text('service-plan-get-response.xml', '/packet/service-plan/get/result/guid'), $x->evaluate('string((' . $plans . ')[1])'));
        self::assertSame(self::text('service-plan-addon-get-response.xml', '/packet/service-plan-addon/get/result/guid'), $x->evaluate('string((' . $plans . ')[2])'));
        $sub = '/packet/webspace/get/result/data/subscriptions/subscription';
        self::assertSame('false/true', self::text('webspace-get-customer-owned-response.xml', 'concat(' . $sub . '/locked, "/", ' . $sub . '/synchronized)'));
        self::assertSame('true/true', self::text('webspace-get-customised-response.xml', 'concat(' . $sub . '/locked, "/", ' . $sub . '/synchronized)'));
    }

    public function testStatusIsZeroOnlyWhileTheWebspaceIsOn(): void
    {
        $g = '/packet/webspace/get/result/data/gen_info/status';
        self::assertSame('0', self::text('webspace-get-customer-owned-response.xml', $g));
        self::assertSame('1', self::text('webspace-get-suspended-response.xml', $g));
        self::assertSame('0', self::text('webspace-get-domain-suspended-response.xml', $g));
        self::assertSame('16', self::text('site-get-main-domain-suspended-response.xml', '/packet/site/get/result/data/gen_info/status'));
    }

    public function testTheHookAnswerAndItsRefusal(): void
    {
        $r = '/packet/extension/call/result';
        self::assertSame('ok', self::text('extension-echo-admin-response.xml', $r . '/status'));
        self::assertSame(1, self::nodes('extension-echo-admin-response.xml', $r . '/relicalfacts/echo'));
        foreach (['cust', 'cust-key'] as $who) {
            self::assertSame('cust1', self::text('extension-echo-' . $who . '-response.xml', $r . '/relicalfacts/echo/caller/login'));
            self::assertSame('', self::text('extension-echo-' . $who . '-response.xml', $r . '/relicalfacts/echo/caller/is_admin'));
            self::assertSame('error/1006/Permission denied', self::text('extension-admin-check-' . $who . '-response.xml', 'concat(' . $r . '/status, "/", ' . $r . '/errcode, "/", ' . $r . '/errtext)'));
        }
        foreach (['admin', 'admin-key'] as $who) {
            self::assertSame('1', self::text('extension-echo-' . $who . '-response.xml', $r . '/relicalfacts/echo/caller/is_admin'));
        }
        self::assertSame('11003', self::text('extension-echo-far-key-response.xml', '/packet/system/errcode'));
        self::assertSame('1001', self::text('extension-echo-wrong-password-response.xml', '/packet/system/errcode'));
    }

    /** @return list<string> the names of the element children of the one node $query finds */
    private static function children(string $name, string $query): array
    {
        $found = self::xpath($name)->query($query);
        self::assertNotFalse($found);
        self::assertSame(1, $found->length, $name . ': ' . $query);
        $names = [];
        foreach ($found->item(0)->childNodes as $child) {
            if ($child->nodeType === XML_ELEMENT_NODE) {
                $names[] = $child->nodeName;
            }
        }
        return $names;
    }

    public function testTheHookIsGivenStringsKeyedByTheOperation(): void
    {
        $j = '/packet/extension/call/result/relicalfacts/echo/given_json';
        self::assertSame(
            '{"echo":{"subscription_id":"17","domain_name":"example.test","request_id":"r-1"}}',
            self::text('extension-echo-admin-response.xml', $j)
        );
    }

    public function testARepeatedRequestElementKeepsItsLastValueAndAnEmptyOneIsAnArray(): void
    {
        $request = '/packet/extension/call/relicalfacts/echo';
        self::assertSame('x/y', self::text('extension-echo-nested-request-request.xml', 'concat((' . $request . '/list)[1], "/", (' . $request . '/list)[2])'));
        self::assertSame(1, self::nodes('extension-echo-nested-request-request.xml', $request . '/empty[not(node())]'));
        self::assertSame(
            '{"echo":{"a":{"b":"1"},"list":"y","empty":[]}}',
            self::text('extension-echo-nested-request-response.xml', '/packet/extension/call/result/relicalfacts/echo/given_json')
        );
    }

    public function testASubdomainNamesItsSubscriptionByIdAndGuid(): void
    {
        $site = '/packet/site/get/result/data/gen_info';
        $ws = '/packet/webspace/get/result';
        self::assertSame(self::text('webspace-get-customer-owned-response.xml', $ws . '/id'), self::text('site-get-subdomain-response.xml', $site . '/webspace-id'));
        self::assertSame(self::text('webspace-get-customer-owned-response.xml', $ws . '/data/gen_info/guid'), self::text('site-get-subdomain-response.xml', $site . '/webspace-guid'));
        self::assertNotSame(self::text('site-get-subdomain-response.xml', '/packet/site/get/result/id'), self::text('site-get-subdomain-response.xml', $site . '/webspace-id'));
    }

    public function testTheEnvelopePutsStatusBeforeTheHookAnswer(): void
    {
        $r = '/packet/extension/call/result';
        self::assertSame(['status', 'relicalfacts'], self::children('extension-echo-admin-response.xml', $r));
        self::assertSame(['echo'], self::children('extension-echo-admin-response.xml', $r . '/relicalfacts'));
        self::assertSame(['status', 'relicalfacts'], self::children('extension-json-response.xml', $r));
    }

    public function testAnotherExceptionCodePassesThrough(): void
    {
        $r = '/packet/extension/call/result';
        self::assertSame(['status', 'errcode', 'errtext'], self::children('extension-unknown-op-response.xml', $r));
        self::assertSame('error/1014/unknown operation: archive-get', self::text('extension-unknown-op-response.xml', 'concat(' . $r . '/status, "/", ' . $r . '/errcode, "/", ' . $r . '/errtext)'));
        self::assertSame(1, self::nodes('extension-unknown-op-request.xml', '/packet/extension/call/relicalfacts/archive-get'));
    }

    public function testANestedAnswerLosesTypesButAJsonStringDoesNot(): void
    {
        $n = '/packet/extension/call/result/relicalfacts/echo/nested';
        self::assertSame(2, self::nodes('extension-echo-admin-response.xml', $n . '/list'));
        self::assertSame('1', self::text('extension-echo-admin-response.xml', $n . '/flag'));
        self::assertSame('', self::text('extension-echo-admin-response.xml', $n . '/none'));
        $json = json_decode(self::text('extension-json-response.xml', '/packet/extension/call/result/relicalfacts/json/json'), true, 512, JSON_THROW_ON_ERROR);
        self::assertTrue($json['ok']);
        self::assertSame(['first', 'second'], $json['nested']['list']);
        self::assertSame("a<b & \"c\" 'd' \u{00DC} \u{2028}", $json['text']);
        self::assertFalse($json['caller']['is_reseller']);
    }

    /**
     * The control interface of the real package through agent.php, as
     * tests/docker/run.sh step 14 records it and compares it byte for byte:
     * Plesk's status, then the operation under the extension id, holding
     * one JSON string that decodes to the hook's own info answer; and a
     * customer's call refused before any answer with 1006.
     */
    public function testTheRelicalEnvelopeIsOneJsonStringUnderTheOperation(): void
    {
        $r = '/packet/extension/call/result';
        self::assertSame(1, self::nodes('relical-info-request.xml', '/packet/extension/call/relical/info[not(node())]'));
        self::assertSame(['status', 'relical'], self::children('relical-info-response.xml', $r));
        self::assertSame('ok', self::text('relical-info-response.xml', $r . '/status'));
        self::assertSame(['info'], self::children('relical-info-response.xml', $r . '/relical'));
        self::assertSame(['json'], self::children('relical-info-response.xml', $r . '/relical/info'));
        $answer = json_decode(self::text('relical-info-response.xml', $r . '/relical/info/json'), true, 512, JSON_THROW_ON_ERROR);
        $fixture = json_decode((string) file_get_contents(__DIR__ . '/fixtures/contract/api/info.json'), true, 512, JSON_THROW_ON_ERROR)['response'];
        self::assertSame('plesk.example.test', $answer['server_id']);
        $fixture['server_id'] = $answer['server_id'];
        self::assertSame($fixture, $answer);
    }

    public function testACustomersCallOfTheRealPackageIsRefusedWith1006(): void
    {
        $r = '/packet/extension/call/result';
        self::assertSame(1, self::nodes('relical-info-customer-request.xml', '/packet/extension/call/relical/info'));
        self::assertSame(['status', 'errcode', 'errtext'], self::children('relical-info-customer-response.xml', $r));
        self::assertSame('error/1006/Permission denied', self::text('relical-info-customer-response.xml', 'concat(' . $r . '/status, "/", ' . $r . '/errcode, "/", ' . $r . '/errtext)'));
    }

    /**
     * A site read by parent-id of a webspace without additional domains
     * has no result at all: no "not found" (1013). tests/docker/run.sh
     * step 16 sends this request through agent.php for such a webspace,
     * with web hosting and without, and compares the answer with this
     * response byte for byte. PleskSource reads silence for a parent as
     * "no additional domains" only when the webspace's statistics agree
     * (next test).
     */
    public function testAWebspaceWithoutAdditionalDomainsGetsNoResultByParentId(): void
    {
        self::assertSame(1, self::nodes('inventory-site-get-parent-none-request.xml', '/packet/site/get/filter/parent-id'));
        self::assertSame(1, self::nodes('inventory-site-get-parent-none-response.xml', '/packet/site/get'));
        self::assertSame(0, self::nodes('inventory-site-get-parent-none-response.xml', '/packet/site/get/*'));
    }

    /**
     * The statistics of that webspace (a webspace read with the `stat`
     * dataset; step 16 of tests/docker/run.sh compares Plesk's answer
     * with this response byte for byte, with web hosting and without):
     * `subdom` counts its subdomains (0) and `domains` its domains, the
     * main one included (1).
     */
    public function testTheStatisticsOfAWebspaceWithoutAdditionalDomainsCountNone(): void
    {
        $r = '/packet/webspace/get/result';
        self::assertSame(1, self::nodes('inventory-webspace-get-stat-request.xml', '/packet/webspace/get/dataset/stat'));
        self::assertSame('1', self::text('inventory-webspace-get-stat-request.xml', '/packet/webspace/get/filter/id'));
        self::assertSame('ok/1/0/1', self::text('inventory-webspace-get-stat-response.xml', 'concat(' . $r . '/status, "/", ' . $r . '/id, "/", ' . $r . '/data/stat/subdom, "/", ' . $r . '/data/stat/domains)'));
    }
}
