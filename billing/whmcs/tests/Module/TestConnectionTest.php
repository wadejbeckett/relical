<?php

declare(strict_types=1);

namespace Relical\Whmcs\Tests\Module;

use Illuminate\Database\Connection;
use Relical\Whmcs\Tests\Stubs\ActivityLog;
use Relical\Whmcs\Tests\Stubs\ModuleCallLog;
use Relical\Whmcs\Tests\Support\FakeRelicalPlesk;
use Relical\Whmcs\Tests\Support\SqliteCapsule;
use Relical\Whmcs\Tests\Support\WhmcsTables;
use WHMCS\Module\Server\Relical\Api\Credentials;
use WHMCS\Module\Server\Relical\Api\Envelope;
use WHMCS\Module\Server\Relical\Api\Exception\TransportException;
use WHMCS\Module\Server\Relical\Api\HttpTransportInterface;
use WHMCS\Module\Server\Relical\Support\Factory;
use WHMCS\Module\Server\Relical\Support\Settings;

/**
 * relical_TestConnection, the button on a Relical for WHMCS server record
 * (plan D5, W9): it calls info with the values on the form and refuses a
 * server that speaks another control API version or lacks an operation.
 * Every refusal Plesk gives a wrong key is explained in words an
 * administrator can act on, and the key never reaches a log or a message.
 */
final class TestConnectionTest extends ModuleTestCase
{
    private Connection $db;

    protected function setUp(): void
    {
        parent::setUp();
        $this->db = SqliteCapsule::connection();
    }

    private function useFake(FakeRelicalPlesk $fake): void
    {
        Factory::$transportFactory = static fn (): HttpTransportInterface => $fake;
    }

    /**
     * @param array<string, mixed> $overrides
     * @return array<string, mixed>
     */
    private function serverParams(array $overrides = []): array
    {
        return array_replace([
            'serverid' => 1,
            'serverhostname' => 'panel.example.test',
            'serverip' => '192.0.2.10',
            'serversecure' => true,
            'serverusername' => '',
            'serverpassword' => FakeRelicalPlesk::ADMIN_KEY,
            'serveraccesshash' => '',
        ], $overrides);
    }

    /**
     * @param array<string, mixed> $params
     * @return array{success: bool, error: string}
     */
    private function test(array $params): array
    {
        $result = relical_TestConnection($params);
        foreach (ActivityLog::messages() as $line) {
            self::assertStringNotContainsString((string) $params['serverpassword'], $line);
        }
        foreach (ModuleCallLog::entries() as $index => $entry) {
            self::assertStringNotContainsString((string) $params['serverpassword'], ModuleCallLog::masked($index));
        }
        if ($params['serverpassword'] !== '') {
            self::assertStringNotContainsString((string) $params['serverpassword'], (string) $result['error']);
        }
        return $result;
    }

    /**
     * A transport answering info with $answer; its $seen keeps the
     * credentials of every call, in order.
     *
     * @param array<string, mixed> $answer
     * @return \ArrayObject<int, Credentials>
     */
    private function answering(array $answer): \ArrayObject
    {
        $seen = new \ArrayObject();
        Factory::$transportFactory = static fn (): HttpTransportInterface => new class ($answer, $seen) implements HttpTransportInterface {
            /**
             * @param array<string, mixed> $answer
             * @param \ArrayObject<int, Credentials> $seen
             */
            public function __construct(private readonly array $answer, private readonly \ArrayObject $seen)
            {
            }

            public function post(Credentials $credentials, string $packet): string
            {
                $this->seen->append($credentials);
                return Envelope::response('info', (string) json_encode($this->answer));
            }
        };

        return $seen;
    }

    /** @return array<string, mixed> */
    private static function infoAnswer(): array
    {
        $fixture = json_decode((string) file_get_contents(FakeRelicalPlesk::FIXTURES . '/api/info.json'), true, 512, JSON_THROW_ON_ERROR);
        return $fixture['response'];
    }

    public function testASoundServerPassesAndItsVersionIsShown(): void
    {
        $fake = FakeRelicalPlesk::sampleServer();
        $fake->setExtensionVersion('0.3.4-1');
        $this->useFake($fake);

        $result = $this->test($this->serverParams());

        self::assertSame(['success' => true, 'error' => ''], $result);
        self::assertSame(['info'], array_column($fake->calls(), 'operation'));
        self::assertSame(['info'], array_column(ModuleCallLog::entries(), 'action'));
        $lines = ActivityLog::messages();
        self::assertCount(1, $lines);
        self::assertStringContainsString('panel.example.test:8443', $lines[0]);
        self::assertStringContainsString('Relical for Plesk 0.3.4-1', $lines[0]);
        self::assertStringContainsString('control API version 1', $lines[0]);
    }

    public function testACustomersKeyIsExplained1006(): void
    {
        $fake = FakeRelicalPlesk::sampleServer();
        $fake->addKey('example-customer-key', FakeRelicalPlesk::KEY_CUSTOMER);
        $this->useFake($fake);

        $result = $this->test($this->serverParams(['serverpassword' => 'example-customer-key']));

        self::assertFalse($result['success']);
        self::assertStringContainsString('1006', $result['error']);
        self::assertStringContainsString('the key must belong to a Plesk administrator', $result['error']);
        self::assertSame([], ActivityLog::messages());
    }

    public function testAKeyBoundToAnotherAddressIsExplained(): void
    {
        $fake = FakeRelicalPlesk::sampleServer();
        $fake->addKey('example-far-key', FakeRelicalPlesk::KEY_OTHER_ADDRESS);
        $this->useFake($fake);

        $result = $this->test($this->serverParams(['serverpassword' => 'example-far-key']));

        self::assertFalse($result['success']);
        self::assertStringContainsString('11003', $result['error']);
        self::assertStringContainsString('bound to another address', $result['error']);
        self::assertStringContainsString('plesk bin secret_key --create -ip-address', $result['error']);
    }

    public function testAKeyPleskDoesNotKnowIsExplained(): void
    {
        $this->useFake(FakeRelicalPlesk::sampleServer());

        $result = $this->test($this->serverParams(['serverpassword' => 'example-unknown-key']));

        self::assertFalse($result['success']);
        self::assertStringContainsString('1001', $result['error']);
        self::assertStringContainsString('does not know this key', $result['error']);
    }

    public function testAnotherControlApiVersionIsRefused(): void
    {
        $answer = self::infoAnswer();
        $answer['api_version'] = 2;
        $this->answering($answer);

        $result = $this->test($this->serverParams());

        self::assertFalse($result['success']);
        self::assertStringContainsString('control API version 2', $result['error']);
        self::assertStringContainsString('version 1', $result['error']);
        self::assertSame([], ActivityLog::messages());
    }

    public function testAMissingOperationIsRefusedNamingIt(): void
    {
        $answer = self::infoAnswer();
        $answer['operations'] = array_values(array_diff($answer['operations'], ['archive-end', 'usage']));
        $this->answering($answer);

        $result = $this->test($this->serverParams());

        self::assertFalse($result['success']);
        self::assertStringContainsString('archive-end, usage', $result['error']);
        self::assertSame([], ActivityLog::messages());
    }

    public function testThePinOfTheHostAndThePortOfTheFormAreUsed(): void
    {
        $pin = str_repeat('c', 64);
        WhmcsTables::insert($this->db, 'tbladdonmodules', ['module' => Settings::MODULE, 'setting' => 'tls_pins', 'value' => 'panel.example.test=' . $pin]);
        $seen = $this->answering(self::infoAnswer());

        $result = $this->test($this->serverParams(['serverport' => '8444']));

        self::assertTrue($result['success']);
        self::assertCount(1, $seen);
        self::assertSame($pin, $seen[0]->pin());
        self::assertSame('panel.example.test:8444', $seen[0]->serverKey());
    }

    public function testTheAddressIsUsedWhenTheRecordHasNoHostName(): void
    {
        $seen = $this->answering(self::infoAnswer());

        self::assertTrue($this->test($this->serverParams(['serverhostname' => '']))['success']);
        self::assertSame('192.0.2.10:8443', $seen[0]->serverKey());
    }

    public function testAnEmptyPasswordFieldIsRefusedWithoutACall(): void
    {
        $seen = $this->answering(self::infoAnswer());

        $result = $this->test($this->serverParams(['serverpassword' => '']));

        self::assertFalse($result['success']);
        self::assertStringContainsString('Password field', $result['error']);
        self::assertCount(0, $seen);
    }

    public function testARecordWithoutHostIsRefusedWithoutACall(): void
    {
        $seen = $this->answering(self::infoAnswer());

        $result = $this->test($this->serverParams(['serverhostname' => '', 'serverip' => '']));

        self::assertFalse($result['success']);
        self::assertStringContainsString('host name', $result['error']);
        self::assertCount(0, $seen);
    }

    public function testAKeyInATransportFaultIsMaskedByTheConnectionTest(): void
    {
        $key = FakeRelicalPlesk::ADMIN_KEY;
        Factory::$transportFactory = static fn (): HttpTransportInterface => new class ($key) implements HttpTransportInterface {
            public function __construct(private readonly string $key)
            {
            }

            public function post(Credentials $credentials, string $packet): string
            {
                throw new TransportException('request header KEY: ' . $this->key . ' was refused');
            }
        };

        // Its own host: the failure opens that server's breaker for the
        // rest of the PHP process, which the other tests share.
        $result = $this->test($this->serverParams(['serverhostname' => 'faulty.example.test']));

        self::assertFalse($result['success']);
        self::assertStringContainsString('request header KEY: *** was refused', $result['error']);
    }

    public function testAKeyInAFaultThatEscapesTheConnectionTestIsMasked(): void
    {
        $this->answering(self::infoAnswer());
        ActivityLog::failNext(new \RuntimeException('the activity log refused a line holding ' . FakeRelicalPlesk::ADMIN_KEY));

        $result = $this->test($this->serverParams());

        self::assertFalse($result['success']);
        self::assertSame('the activity log refused a line holding ***', $result['error']);
    }

    public function testThePinIsFoundForAHostNameInCapitals(): void
    {
        $pin = str_repeat('d', 64);
        WhmcsTables::insert($this->db, 'tbladdonmodules', ['module' => Settings::MODULE, 'setting' => 'tls_pins', 'value' => 'panel.example.test=' . $pin]);
        $seen = $this->answering(self::infoAnswer());

        $result = $this->test($this->serverParams(['serverhostname' => 'Panel.Example.Test']));

        self::assertTrue($result['success']);
        self::assertCount(1, $seen);
        self::assertSame($pin, $seen[0]->pin());
    }

    public function testUnreadableSettingsFailTheTestWithoutACall(): void
    {
        $this->db->getSchemaBuilder()->drop('tbladdonmodules');
        $seen = $this->answering(self::infoAnswer());

        $result = $this->test($this->serverParams());

        self::assertFalse($result['success']);
        self::assertStringContainsString('The settings of the addon module could not be read', $result['error']);
        self::assertCount(0, $seen);
        self::assertSame([], ModuleCallLog::entries());
    }

    public function testAnUnreachableServerIsReported(): void
    {
        $fake = FakeRelicalPlesk::sampleServer();
        $fake->failNext(FakeRelicalPlesk::FAULT_TIMEOUT);
        $this->useFake($fake);

        $result = $this->test($this->serverParams(['serverhostname' => 'unreachable.example.test']));

        self::assertFalse($result['success']);
        self::assertStringContainsString('unreachable.example.test:8443', $result['error']);
        self::assertStringContainsString('could not be reached', $result['error']);
    }
}
