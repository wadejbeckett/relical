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
}
