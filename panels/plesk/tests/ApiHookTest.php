<?php

declare(strict_types=1);

namespace Noiz\Relical\Tests;

use Noiz\Relical\ApiCall;
use Noiz\Relical\ApiDenied;
use Noiz\Relical\ApiOps;
use Noiz\Relical\PanelAudit;
use PHPUnit\Framework\TestCase;

/**
 * The ApiRpc hook's part (contract 7b.1): what Plesk really hands it
 * (I2b's XML under fixtures/contract/api/plesk-xml/) reaches root whole,
 * is refused as `bad_request` and audited without a raw byte (amendment
 * A8); anyone who is not an administrator gets Plesk's 1006 and is still
 * audited; the answer is one JSON string in `<json>` under the operation;
 * a changed domain record is submitted to the Action Log.
 */
final class ApiHookTest extends TestCase
{
    private ApiWorld $world;

    protected function setUp(): void
    {
        $this->world = new ApiWorld();
    }

    protected function tearDown(): void
    {
        $this->world->cleanUp();
    }

    public function testTheAnswerIsOneJsonStringUnderTheOperation(): void
    {
        $out = $this->world->hook()->call(['archive-get' => ['subscription_id' => '17', 'domain_id' => '23']], true, 'admin', ApiWorld::ADDRESS);
        self::assertSame(['archive-get'], array_keys($out));
        self::assertSame(['json'], array_keys($out['archive-get']));
        self::assertIsString($out['archive-get']['json']);
        $want = ApiWorld::load('api/archive-get.json')['response'];
        self::assertSame(
            json_encode($want, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
            $out['archive-get']['json']
        );
    }

    /**
     * F46: `<echo><a><b>1</b></a><list>x</list><list>y</list><empty/></echo>`
     * reached call() as {"a":{"b":"1"},"list":"y","empty":[]}, read here from
     * the recorded response.
     */
    public function testANestedRequestIsRefusedAndAuditedAsSent(): void
    {
        $xml = (string) file_get_contents(ApiWorld::fixture('api/plesk-xml/extension-echo-nested-request-response.xml'));
        self::assertSame(1, preg_match('#<given_json>(.*)</given_json>#', $xml, $m));
        $given = json_decode(html_entity_decode($m[1], ENT_QUOTES | ENT_XML1), true, 8, JSON_THROW_ON_ERROR)['echo'];
        self::assertSame(['a' => ['b' => '1'], 'list' => 'y', 'empty' => []], $given);

        $out = $this->world->hook()->call(['archive-get' => ['subscription_id' => '17', 'domain_id' => '17'] + $given], true, 'admin', ApiWorld::ADDRESS);
        self::assertSame(['ok' => false, 'error' => ['code' => 'bad_request', 'message' => 'a must be a single text value']], json_decode($out['archive-get']['json'], true));

        $line = $this->world->auditLines()[0];
        self::assertSame('bad_request: a must be a single text value', $line['result']);
        self::assertSame(['id' => '17'], $line['subscription']);
        self::assertSame([['a', ['refused' => 'not-a-string']], ['list', 'y'], ['empty', ['refused' => 'not-a-string']]], $line['other_fields']);
    }

    /**
     * F50: the UTF-8 values `ü`, `ł€` reached call() as the bytes fc, then
     * c5 82 a4 (Latin-1 where Plesk could, UTF-8 where it could not), read
     * here from the recorded response's <given>.
     */
    public function testNonAsciiValuesAreRefusedAndAuditedAsTheirBytes(): void
    {
        $xml = (string) file_get_contents(ApiWorld::fixture('api/plesk-xml/extension-echo-non-ascii-response.xml'));
        self::assertSame(1, preg_match('#<given><name>(.*?)</name><other>(.*?)</other></given>#s', $xml, $m));
        [$name, $other] = [$m[1], $m[2]];
        self::assertSame('62fc63686572', bin2hex($name));
        self::assertSame('c582a4', bin2hex($other));

        $out = $this->world->hook()->call(['archive-get' => ['subscription_id' => '17', 'domain_name' => $name, 'request_id' => $other]], true, 'admin', ApiWorld::ADDRESS);
        self::assertSame(['ok' => false, 'error' => ['code' => 'bad_request', 'message' => 'domain_name must be printable ASCII']], json_decode($out['archive-get']['json'], true));

        $raw = (string) file_get_contents($this->world->auditPath());
        self::assertSame(1, preg_match('//u', $raw), 'the audit is valid UTF-8');
        self::assertSame(1, preg_match('/^[\x20-\x7e\n]*$/D', $raw), 'no raw byte reached the audit');
        $line = $this->world->auditLines()[0];
        self::assertSame(['name' => ['refused' => 'not-ascii', 'hex' => '62fc63686572', 'bytes' => 6]], $line['domain']);
        self::assertSame(['refused' => 'not-ascii', 'hex' => 'c582a4', 'bytes' => 3], $line['request_id']);

        // The same bytes as field names, and an operation name that is not ASCII.
        $this->world->hook()->call(["archive-g\xfct" => [$name => '1', 'subscription_id' => $other]], true, 'admin', ApiWorld::ADDRESS);
        $line = $this->world->auditLines()[1];
        self::assertSame(['refused' => 'not-ascii', 'hex' => '617263686976652d67fc74', 'bytes' => 11], $line['op']);
        self::assertSame([[['refused' => 'not-ascii', 'hex' => '62fc63686572', 'bytes' => 6], '1']], $line['other_fields']);
        self::assertSame(['id' => ['refused' => 'not-ascii', 'hex' => 'c582a4', 'bytes' => 3]], $line['subscription']);
        self::assertSame('bad_request: "archive-g?t" is not an operation of the control interface', $line['result']);
    }

    public function testAValueTooLongToPassIsAuditedByItsLength(): void
    {
        $this->world->hook()->call(['archive-get' => ['subscription_id' => '17', 'domain_id' => '17', 'request_id' => str_repeat("\xfc", 5000)]], true, 'admin', ApiWorld::ADDRESS);
        $line = $this->world->auditLines()[0];
        self::assertSame(['refused' => 'too-long', 'bytes' => 5000], $line['request_id']);
        self::assertSame('bad_request: request_id is too long', $line['result']);
    }

    public function testACustomerIsRefusedWith1006AndAudited(): void
    {
        $w = $this->world;
        try {
            $w->hook()->call(['archive-end' => ['subscription_id' => '17', 'domain_id' => '17']], false, 'cust1', ApiWorld::ADDRESS);
            self::fail('a customer\'s call was answered');
        } catch (ApiDenied $e) {
            self::assertSame('Permission denied', $e->getMessage());
        }
        self::assertFileDoesNotExist($w->recordPath(ApiWorld::SUB_GUID));
        self::assertSame([], $w->auditLines(), 'a refusal stays out of the audit of real records');
        $line = $w->deniedLines()[0];
        self::assertSame(['archive-end', 'cust1', false, ApiWorld::ADDRESS, 2, 'permission_denied'], [$line['op'], $line['caller_login'], $line['caller_admin'], $line['source_address'], $line['fields'], $line['result']]);
        self::assertSame([], $w->actionLog);
    }

    /**
     * Refusals never push real records out of the audit: a customer who
     * floods the control interface with refused calls, each as large as
     * the hook carries, leaves an earlier settings line and an earlier
     * administrator's control call where they were, and the refusals
     * themselves stay bounded.
     */
    public function testRefusedCallsNeverRotateTheAuditOfRealRecords(): void
    {
        $w = $this->world;
        $w->auditMaxBytes = 4096;
        $w->auditKeep = 1;
        (new PanelAudit($w->auditPath(), static fn (): string => ApiWorld::NOW))->append([
            'actor' => 'cust1', 'kind' => 'set-client', 'subscription' => '17', 'domain' => null,
            'before' => ['mode' => 'copy'], 'after' => ['mode' => 'copy-delete'], 'request' => null, 'source_address' => ApiWorld::ADDRESS, 'result' => 'ok',
        ]);
        $w->hook()->call(['archive-freeze' => ['subscription_id' => '17', 'domain_id' => '17', 'request_id' => 'billing-54-freeze-20261106']], true, 'admin', ApiWorld::ADDRESS);

        $fields = [];
        for ($i = 0; $i < ApiCall::MAX_FIELDS; $i++) {
            $fields[str_repeat("\xfc", ApiCall::MAX_NAME_BYTES - 2) . sprintf('%02d', $i)] = str_repeat("\xfc", ApiCall::MAX_VALUE_BYTES);
        }
        for ($i = 0; $i < 60; $i++) {
            try {
                $w->hook()->call(["archive-end\xfc" => $fields], false, 'cust2', ApiWorld::ADDRESS);
                self::fail('a customer\'s call was answered');
            } catch (ApiDenied $e) {
                self::assertSame('Permission denied', $e->getMessage());
            }
        }

        clearstatcache();
        self::assertFileDoesNotExist($w->auditPath() . '.1', 'refusals rotated the audit');
        $lines = $w->auditLines();
        self::assertCount(2, $lines);
        self::assertSame(['set-client', 'ok'], [$lines[0]['kind'], $lines[0]['result']]);
        self::assertSame(['archive-freeze', 'admin', 'ok'], [$lines[1]['op'], $lines[1]['caller_login'], $lines[1]['result']]);

        $denied = $w->deniedLines();
        self::assertNotSame([], $denied);
        self::assertSame([
            'time' => ApiWorld::NOW, 'op' => ['refused' => 'not-ascii', 'hex' => '617263686976652d656e64fc', 'bytes' => 12],
            'caller_login' => 'cust2', 'caller_admin' => false, 'source_address' => ApiWorld::ADDRESS,
            'fields' => ApiCall::MAX_FIELDS, 'more' => false, 'bytes' => ApiCall::MAX_FIELDS * (ApiCall::MAX_NAME_BYTES + ApiCall::MAX_VALUE_BYTES),
            'result' => 'permission_denied',
        ], end($denied));
        foreach (glob($w->deniedPath() . '*') ?: [] as $file) {
            self::assertLessThan(4096 + 512, filesize($file), basename($file) . ' is bounded');
        }
        self::assertLessThan(512, strlen((string) file_get_contents($w->deniedPath())) / max(1, count($denied)), 'a refusal is written without its values');
    }

    public function testRootRefusesALoginThatIsNotAnAdministratorWhateverTheHookSays(): void
    {
        $w = $this->world;
        $this->expectException(ApiDenied::class);
        try {
            $w->hook()->call(['archive-enable' => ['subscription_id' => '17', 'domain_id' => '17']], true, 'cust1', ApiWorld::ADDRESS);
        } finally {
            self::assertFileDoesNotExist($w->recordPath(ApiWorld::SUB_GUID));
            self::assertSame([], $w->auditLines());
            self::assertSame(['cust1', true, 'permission_denied'], [$w->deniedLines()[0]['caller_login'], $w->deniedLines()[0]['caller_admin'], $w->deniedLines()[0]['result']]);
        }
    }

    public function testAnAdministratorWhoseSessionSaysOtherwiseIsRefused(): void
    {
        $this->expectException(ApiDenied::class);
        $this->world->hook()->call(['info' => []], false, 'admin', ApiWorld::ADDRESS);
    }

    /**
     * The session's verdict reaches root: a call whose session is not an
     * administrator's changes nothing and is audited as refused, even when
     * its login is an administrator's.
     */
    public function testRootRefusesACallWhoseSessionIsNotAnAdministratorsWhateverTheLogin(): void
    {
        $w = $this->world;
        try {
            $w->hook()->call(['archive-end' => ['subscription_id' => '17', 'domain_id' => '17', 'domain_name' => 'example.test']], false, 'admin', ApiWorld::ADDRESS);
            self::fail('a call whose session is not an administrator\'s was answered');
        } catch (ApiDenied $e) {
            self::assertSame('Permission denied', $e->getMessage());
        }
        self::assertFileDoesNotExist($w->recordPath(ApiWorld::SUB_GUID));
        self::assertSame([], $w->auditLines());
        $lines = $w->deniedLines();
        self::assertCount(1, $lines);
        self::assertSame(['archive-end', 'admin', false, 'permission_denied'], [$lines[0]['op'], $lines[0]['caller_login'], $lines[0]['caller_admin'], $lines[0]['result']]);
        self::assertSame([], $w->actionLog);

        // Root reads the verdict from the argument, whoever made it.
        $out = $w->ops()->handle(ApiCall::fromArgs(['--call', ApiCall::fromPlesk(['archive-freeze' => ['subscription_id' => '17', 'domain_id' => '17']], false, 'admin', ApiWorld::ADDRESS)->toArg()]));
        self::assertSame(['code' => ApiOps::EXIT_DENIED, 'answer' => null], $out);
        self::assertFileDoesNotExist($w->recordPath(ApiWorld::SUB_GUID));
        self::assertSame('permission_denied', $w->deniedLines()[1]['result']);
    }

    public function testAChangeIsSubmittedToTheActionLogOnce(): void
    {
        $w = $this->world;
        $hook = $w->hook();
        $hook->call(['archive-freeze' => ['subscription_id' => '17', 'domain_id' => '17', 'request_id' => 'billing-54-freeze-20261106']], true, 'admin', ApiWorld::ADDRESS);
        $hook->call(['archive-freeze' => ['subscription_id' => '17', 'domain_id' => '17']], true, 'admin', ApiWorld::ADDRESS);
        $hook->call(['archive-get' => ['subscription_id' => '17', 'domain_id' => '17']], true, 'admin', ApiWorld::ADDRESS);
        $hook->call(['archive-end' => ['subscription_id' => '17']], true, 'admin', ApiWorld::ADDRESS);
        self::assertSame([[
            'relical_archive_frozen', 17, [],
            ['domain' => 'example.test', 'subscription' => 'example.test', 'archiving' => 'frozen', 'request_id' => 'billing-54-freeze-20261106'],
        ]], $w->actionLog);
    }

    public function testAnActionLogThatRefusesDoesNotChangeTheAnswer(): void
    {
        $w = $this->world;
        $hook = new \Noiz\Relical\ApiHook(
            function (array $args) use ($w): array {
                $out = $w->ops()->handle(ApiCall::fromArgs($args));
                $json = json_encode($out['answer'], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);

                return ['code' => 0, 'data' => $out['answer'], 'stdout' => $json, 'stderr' => '', 'timed_out' => false];
            },
            static function (): void {
                throw new \RuntimeException('the event is not registered');
            }
        );
        $out = $hook->call(['archive-enable' => ['subscription_id' => '17', 'domain_id' => '17']], true, 'admin', ApiWorld::ADDRESS);
        self::assertTrue(json_decode($out['archive-enable']['json'], true)['request']['changed']);
    }

    /** @return iterable<string, array{array<string, mixed>, string}> */
    public static function failures(): iterable
    {
        yield 'the script failed' => [['code' => 1, 'data' => ['error' => 'control: could not open /var/lib/relical/panel/audit.jsonl'], 'stdout' => '{"error": "control: could not open /var/lib/relical/panel/audit.jsonl"}', 'stderr' => "control: could not open /var/lib/relical/panel/audit.jsonl\n", 'timed_out' => false], 'the request could not be carried out: control: could not open /var/lib/relical/panel/audit.jsonl'];
        yield 'the script timed out' => [['code' => -1, 'data' => null, 'stdout' => '', 'stderr' => '', 'timed_out' => true], 'the request could not be carried out: the server did not finish in time'];
        yield 'the arguments were refused' => [['code' => 2, 'data' => null, 'stdout' => '{"error": "refused: x"}', 'stderr' => 'refused: x', 'timed_out' => false], 'the request could not be carried out: refused: x'];
        yield 'not JSON' => [['code' => 0, 'data' => null, 'stdout' => 'Fatal error', 'stderr' => '', 'timed_out' => false], 'the request could not be carried out: exit 0'];
    }

    /**
     * @dataProvider failures
     * @param array<string, mixed> $result
     */
    public function testAnythingElseIsAnsweredInternal(array $result, string $message): void
    {
        $hook = new \Noiz\Relical\ApiHook(static fn (): array => $result, static function (): void {
        });
        $out = $hook->call(['archive-enable' => ['subscription_id' => '17', 'domain_id' => '17']], true, 'admin', ApiWorld::ADDRESS);
        self::assertSame(['ok' => false, 'error' => ['code' => 'internal', 'message' => $message]], json_decode($out['archive-enable']['json'], true));
    }

    public function testTheHookHandsEverythingToRootAsOneAsciiArgument(): void
    {
        $seen = [];
        $hook = new \Noiz\Relical\ApiHook(function (array $args) use (&$seen): array {
            $seen = $args;

            return ['code' => 0, 'data' => null, 'stdout' => '{"ok": true}', 'stderr' => '', 'timed_out' => false];
        }, static function (): void {
        });
        $hook->call(['usage' => ['subscription_id' => "1\x007", 'x' => ['y' => 'z']]], true, 'admin', '2001:db8::1');
        self::assertSame('--call', $seen[0]);
        self::assertCount(2, $seen);
        self::assertSame(1, preg_match('/^[\x20-\x7e]+$/D', $seen[1]));
        $call = ApiCall::fromArg($seen[1]);
        self::assertTrue($call->callerAdmin());
        self::assertSame('admin', $call->callerLogin());
        self::assertSame('2001:db8::1', $call->sourceAddress());
        self::assertSame([[['text', 'subscription_id'], ['text', "1\x007"]], [['text', 'x'], ['nested']]], $call->fields());
    }

    public function testTheHookAndTheScriptsAreWiredAsTheContractSays(): void
    {
        $hook = (string) file_get_contents(__DIR__ . '/../plib/hooks/ApiRpc.php');
        self::assertStringContainsString('class Modules_Relical_ApiRpc extends pm_Hook_ApiRpc', $hook);
        self::assertStringContainsString("throw new pm_Exception('Permission denied', 1006);", $hook);
        self::assertStringContainsString('pm_Session::getClient()', $hook);
        $log = (string) file_get_contents(__DIR__ . '/../plib/hooks/ActionLog.php');
        self::assertStringContainsString('class Modules_Relical_ActionLog extends pm_Hook_ActionLog', $log);
        $control = (string) file_get_contents(__DIR__ . '/../plib/scripts/control.php');
        self::assertStringContainsString("ApiCall::fromArgs(Command::scriptArgs('control.php', array_slice(\$argv, 1)))", $control);
        self::assertStringContainsString("ScriptIO::requireRoot('control.php')", $control);
        self::assertStringNotContainsString('RootArgs::decode', $control);
        self::assertLessThan(strpos($control, 'requireRoot'), strpos($control, 'scriptArgs'), 'the arguments are checked before root is asked');
        self::assertSame(3, ApiOps::EXIT_DENIED);
        $usage = (string) file_get_contents(__DIR__ . '/../plib/scripts/usage.php');
        self::assertStringContainsString("Command::scriptArgs('usage.php', array_slice(\$argv, 1))", $usage);
        self::assertStringNotContainsString('RootArgs::decode', $usage);
        self::assertLessThan(strpos($usage, 'requireRoot'), strpos($usage, 'scriptArgs'));
    }
}
