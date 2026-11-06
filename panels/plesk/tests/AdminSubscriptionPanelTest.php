<?php

declare(strict_types=1);

namespace Noiz\Relical\Tests;

use Noiz\Relical\AdminSubscriptionPanel;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use SimpleXMLElement;

require_once __DIR__ . '/stubs/pm_Exception.php';

/**
 * The Plesk reads of the administrator's subscription page, against the
 * answers Plesk gave in the Docker image (tests/fixtures/contract/api/
 * plesk-xml, recorded by task I2b): one subscription's webspace, its main
 * domain as a site, its other domains and their mail service.
 */
final class AdminSubscriptionPanelTest extends TestCase
{
    private const XML = __DIR__ . '/fixtures/contract/api/plesk-xml/';
    private const MAIN_GUID = '9b034f3f-e725-481e-90c2-48960bd2916e';
    private const SUB_GUID = 'aedec7aa-4b4f-4b70-9528-2dd8d530837f';

    /** The <result> elements of a recorded response. */
    private static function results(string $fixture): string
    {
        $xml = new SimpleXMLElement((string) file_get_contents(self::XML . $fixture . '-response.xml'));
        $out = '';
        foreach ($xml->xpath('//result') ?: [] as $result) {
            $out .= $result->asXML();
        }

        return $out;
    }

    /**
     * A Plesk that answers with the recorded responses.
     *
     * @param list<string> $requests every request, in order
     * @param array<string, string> $answers kind => the <result> elements
     */
    private static function rpc(array &$requests, array $answers): callable
    {
        return static function (string $request) use (&$requests, $answers): SimpleXMLElement {
            $requests[] = $request;
            foreach (['webspace' => '<webspace><get>', 'site-id' => '<site><get><filter><id>', 'site-parent' => '<site><get><filter><parent-id>'] as $kind => $prefix) {
                if (str_starts_with($request, $prefix)) {
                    [$outer, $inner] = $kind === 'webspace' ? ['webspace', 'get'] : ['site', 'get'];

                    return new SimpleXMLElement('<packet><' . $outer . '><' . $inner . '>' . $answers[$kind] . '</' . $inner . '></' . $outer . '></packet>');
                }
            }
            if (str_starts_with($request, '<mail><get_prefs>')) {
                return new SimpleXMLElement('<packet><mail><get_prefs>' . $answers['mail'] . '</get_prefs></mail></packet>');
            }
            throw new RuntimeException('unexpected request ' . $request);
        };
    }

    private static function sdk(array $over = []): callable
    {
        return static fn (string $id): ?array => $id === '1'
            ? array_replace(['id' => '1', 'name' => 'example.test', 'account_id' => '2', 'account_login' => 'cust1', 'plan_items' => ['relical-mail']], $over)
            : null;
    }

    private static function mail(array $on): string
    {
        $out = '';
        foreach ($on as $siteId => $service) {
            $out .= $service === null
                ? '<result><status>error</status><errcode>1002</errcode><errtext>There is no DSMail service for domain with id = ' . $siteId . '</errtext></result>'
                : '<result><status>ok</status><site-id>' . $siteId . '</site-id><prefs><mailservice>' . ($service ? 'true' : 'false') . '</mailservice></prefs></result>';
        }

        return $out;
    }

    public function testOneSubscriptionIsReadInFourRequests(): void
    {
        $requests = [];
        $panel = new AdminSubscriptionPanel(self::sdk(), self::rpc($requests, [
            'webspace' => self::results('webspace-get-domain-suspended'),
            'site-id' => self::results('site-get-main-domain-on'),
            'site-parent' => self::results('site-get-main-domain-on') . self::results('site-get-subdomain'),
            'mail' => self::mail([1 => true, 2 => null]),
        ]));
        $facts = $panel->read('1');

        self::assertSame([
            'id' => '1',
            'name' => 'example.test',
            'account' => ['id' => '2', 'login' => 'cust1'],
            'webspace_suspended' => false,
            'plan_item' => true,
            'domains' => [
                ['id' => '1', 'guid' => self::MAIN_GUID, 'name' => 'example.test', 'main' => true, 'mail' => true, 'suspended' => false],
                ['id' => '2', 'guid' => self::SUB_GUID, 'name' => 'sub.example.test', 'main' => false, 'mail' => false, 'suspended' => false],
            ],
            'notes' => [],
            'unanswered' => [],
        ], $facts);
        self::assertCount(4, $requests, 'one subscription, never the whole server');
        self::assertStringContainsString('<site-id>1</site-id><site-id>2</site-id>', $requests[3]);
    }

    /** Amendment A3: the main domain suspended alone shows only in its site status. */
    public function testSuspensionsAreReadFromTheSites(): void
    {
        $requests = [];
        $facts = (new AdminSubscriptionPanel(self::sdk(['plan_items' => []]), self::rpc($requests, [
            'webspace' => self::results('webspace-get-domain-suspended'),
            'site-id' => self::results('site-get-main-domain-suspended'),
            'site-parent' => self::results('site-get-sub-suspended'),
            'mail' => self::mail([1 => true, 2 => true]),
        ])))->read('1');

        self::assertFalse($facts['webspace_suspended'], 'the webspace status stays 0');
        self::assertSame([true, true], array_column($facts['domains'], 'suspended'));
        self::assertFalse($facts['plan_item']);

        $suspended = (new AdminSubscriptionPanel(self::sdk(), self::rpc($requests, [
            'webspace' => self::results('webspace-get-suspended'),
            'site-id' => self::results('site-get-main-suspended'),
            'site-parent' => '<result><status>error</status><errcode>1013</errcode><errtext>Site does not exist</errtext></result>',
            'mail' => self::mail([1 => true]),
        ])))->read('1');
        self::assertTrue($suspended['webspace_suspended']);
        self::assertCount(1, $suspended['domains']);
        self::assertSame([], $suspended['notes'], 'no add-on domain is not a problem');
        self::assertSame([], $suspended['unanswered']);
    }

    /** The parent-id answer may hold a site of another subscription; it is never listed with this one's switches. */
    public function testADomainOfAnotherSubscriptionIsNotListed(): void
    {
        $requests = [];
        $foreign = str_replace(
            ['<id>2</id>', '<webspace-id>1</webspace-id>', self::SUB_GUID, 'sub.example.test'],
            ['<id>5</id>', '<webspace-id>4</webspace-id>', 'c0ffee00-1234-4abc-8def-0123456789ab', 'other.example.test'],
            self::results('site-get-subdomain')
        );
        $facts = (new AdminSubscriptionPanel(self::sdk(), self::rpc($requests, [
            'webspace' => self::results('webspace-get-domain-on'),
            'site-id' => self::results('site-get-main-domain-on'),
            'site-parent' => self::results('site-get-subdomain') . $foreign,
            'mail' => self::mail([1 => true, 2 => true]),
        ])))->read('1');

        self::assertSame(['example.test', 'sub.example.test'], array_column($facts['domains'], 'name'));
        self::assertSame([], $facts['notes']);
        self::assertStringNotContainsString('<site-id>5</site-id>', $requests[3], 'its mail service is not even asked');
    }

    public function testADomainWithoutAValidGUIDIsLeftOutAndNoted(): void
    {
        $requests = [];
        $broken = str_replace(self::SUB_GUID, 'not a guid', self::results('site-get-subdomain'));
        $facts = (new AdminSubscriptionPanel(self::sdk(), self::rpc($requests, [
            'webspace' => self::results('webspace-get-customer-owned'),
            'site-id' => self::results('site-get-main-domain-on'),
            'site-parent' => $broken . '<result><status>error</status><errcode>1015</errcode><errtext>internal</errtext></result>',
            'mail' => self::mail([1 => true]) . '<result><status>error</status><errcode>1023</errcode><site-id>1</site-id><errtext>busy</errtext></result>',
        ])))->read('1');

        self::assertSame(['example.test'], array_column($facts['domains'], 'name'));
        self::assertSame([
            'Plesk reported a domain of example.test (id 2) without a valid name or GUID; it is not shown',
            'Plesk could not list a domain of example.test: internal',
            'Plesk could not say whether example.test has mail service: busy',
        ], $facts['notes']);
        self::assertSame([
            'Plesk could not list a domain of example.test: internal',
            'Plesk could not say whether example.test has mail service: busy',
        ], $facts['unanswered'], 'what Plesk did not answer, apart from what failed validation');
    }

    public function testNotASubscriptionReadsAsNone(): void
    {
        $requests = [];
        $panel = new AdminSubscriptionPanel(self::sdk(), self::rpc($requests, []));
        self::assertNull($panel->read('2'), 'a domain inside a subscription, or no domain');
        self::assertNull($panel->read('01'));
        self::assertNull($panel->read('1; drop'));
        $missing = new AdminSubscriptionPanel(static function (string $id): array {
            throw new \pm_Exception('Can not find domain by id ' . $id);
        }, self::rpc($requests, []));
        self::assertNull($missing->read('7'), 'Plesk\'s own "not found"');
        self::assertSame([], $requests);
    }

    public function testASubscriptionPleskCannotLookUpIsNotNone(): void
    {
        $requests = [];
        $failing = new AdminSubscriptionPanel(static function (): array {
            throw new RuntimeException('DB query failed: (2002) SQLSTATE[HY000] [2002] No such file or directory');
        }, self::rpc($requests, []));
        try {
            $failing->read('7');
            self::fail('a failed lookup read as no subscription');
        } catch (RuntimeException $e) {
            self::assertSame('Plesk could not look up subscription 7: DB query failed: (2002) SQLSTATE[HY000] [2002] No such file or directory', $e->getMessage());
        }
        self::assertSame([], $requests);
    }

    public function testAnswersThatDoNotFitAreRefused(): void
    {
        $requests = [];
        foreach ([
            'the main domain missing' => [self::sdk(), ['webspace' => self::results('webspace-get-domain-on'), 'site-id' => '', 'site-parent' => '', 'mail' => '']],
            'the webspace refused' => [self::sdk(), ['webspace' => '<result><status>error</status><errcode>1013</errcode><errtext>Webspace does not exist</errtext></result>', 'site-id' => '', 'site-parent' => '', 'mail' => '']],
            'an owner without an id' => [self::sdk(['account_id' => '']), []],
            'a renamed main domain' => [self::sdk(['name' => 'renamed.example.test']), ['webspace' => self::results('webspace-get-domain-on'), 'site-id' => self::results('site-get-main-domain-on'), 'site-parent' => '', 'mail' => '']],
        ] as $case => [$sdk, $answers]) {
            try {
                (new AdminSubscriptionPanel($sdk, self::rpc($requests, $answers)))->read('1');
                self::fail('accepted: ' . $case);
            } catch (RuntimeException $e) {
                self::assertStringStartsWith('Plesk ', $e->getMessage(), $case);
            }
        }
    }
}
