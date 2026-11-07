<?php

declare(strict_types=1);

namespace Relical\Whmcs\Tests\Module;

use Illuminate\Database\Connection;
use Relical\Whmcs\Tests\Stubs\ActivityLog;
use Relical\Whmcs\Tests\Stubs\LocalApi;
use Relical\Whmcs\Tests\Stubs\ModuleCallLog;
use Relical\Whmcs\Tests\Support\FakeRelicalPlesk;
use Relical\Whmcs\Tests\Support\SqliteCapsule;
use Relical\Whmcs\Tests\Support\WhmcsTables;
use WHMCS\Module\Server\Relical\Api\ControlClient;
use WHMCS\Module\Server\Relical\Api\Credentials;
use WHMCS\Module\Server\Relical\Api\Envelope;
use WHMCS\Module\Server\Relical\Api\Exception\TransportException;
use WHMCS\Module\Server\Relical\Api\HttpTransportInterface;
use WHMCS\Module\Server\Relical\Billing\FinalChargerInterface;
use WHMCS\Module\Server\Relical\Lifecycle\Actions;
use WHMCS\Module\Server\Relical\Lifecycle\IntentRow;
use WHMCS\Module\Server\Relical\Lifecycle\IntentStore;
use WHMCS\Module\Server\Relical\Support\Factory;
use WHMCS\Module\Server\Relical\Support\ServiceProperties;
use WHMCS\Module\Server\Relical\Whmcs\BindingRow;
use WHMCS\Module\Server\Relical\Whmcs\CapsuleRepository;
use WHMCS\Module\Server\Relical\Whmcs\Schema;

/**
 * The four lifecycle functions of the provisioning module (plan W11, D4),
 * called as WHMCS calls them for a product addon and played against the
 * fake Relical for Plesk. call() applies the status change WHMCS makes when
 * a module function answers "success" and leaves the status as it was on
 * any other answer, so every test can check the status WHMCS is left with.
 *
 * The scene: client 301 (ZAR) has the hosting service 101 for example.test;
 * Plesk has the subscription example.test (17) of account cust1 with the
 * further domain shop.example.test (23), and the subscription
 * other.example.test (50) of another account.
 */
final class LifecycleTest extends ModuleTestCase
{
    private const MAIN = '6f1c2d3e-4b5a-4c6d-8e7f-9a0b1c2d3e4f';

    private const SHOP = '0a1b2c3d-4e5f-4a6b-8c7d-9e0f1a2b3c4d';

    private const OTHER = '2f3a4b5c-6d7e-4f8a-9b0c-1d2e3f4a5b6c';

    private const ZONE = 'Europe/Berlin';

    private const SERVICE = 101;

    private const CLIENT = 301;

    /** WHMCS's status after a module function answered "success" (D4). */
    private const STATUS_AFTER = [
        'CreateAccount' => 'Active',
        'SuspendAccount' => 'Suspended',
        'UnsuspendAccount' => 'Active',
        'TerminateAccount' => 'Terminated',
    ];

    private static int $hosts = 0;

    private Connection $db;

    private CapsuleRepository $repo;

    private FakeRelicalPlesk $fake;

    private string $previousZone;

    private \DateTimeImmutable $now;

    private int $serverId = 0;

    private int $product = 0;

    /** @var array<int, \WHMCS\Service\Addon> the model WHMCS passes for each addon */
    private array $models = [];

    /** @var list<string> operations the transport answers busy for, twice (the call and its one retry) */
    private array $busyFor = [];

    /** @var list<string> operations whose answer is lost after Plesk carried them out */
    private array $lostAfter = [];

    /** @var list<array<string, mixed>> held_archives[] entries added to every usage answer */
    private array $extraHolds = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->previousZone = date_default_timezone_get();
        date_default_timezone_set(self::ZONE);
        $this->db = SqliteCapsule::connection();
        Schema::install($this->db);
        $this->repo = new CapsuleRepository($this->db);

        $zar = WhmcsTables::insert($this->db, 'tblcurrencies', ['code' => 'ZAR', 'rate' => '1.00000', 'default' => 1]);
        WhmcsTables::insert($this->db, 'tblcurrencies', ['code' => 'EUR', 'rate' => '0.05000', 'default' => 0]);
        WhmcsTables::insert($this->db, 'tblcurrencies', ['code' => 'XTS', 'rate' => '0.00000', 'default' => 0]);
        WhmcsTables::insert($this->db, 'tblclients', ['id' => self::CLIENT, 'currency' => $zar]);
        $this->setting('archive_block_price', '10.00');
        $host = 'lc' . ++self::$hosts . '.lifecycle.example.test';
        $this->serverId = WhmcsTables::insert($this->db, 'tblservers', [
            'name' => 'Relical ' . $host, 'hostname' => $host, 'ipaddress' => '192.0.2.10', 'type' => 'relical',
            'password' => 'enc-' . $host, 'secure' => 'on', 'port' => 8443, 'disabled' => 0,
        ]);
        $this->product = WhmcsTables::insert($this->db, 'tbladdons', [
            'name' => 'Email archiving', 'billingcycle' => 'recurring', 'type' => 'other', 'module' => 'relical',
        ]);
        WhmcsTables::insert($this->db, 'tblhosting', [
            'id' => self::SERVICE, 'userid' => self::CLIENT, 'packageid' => 3, 'server' => 0, 'domain' => 'example.test',
            'paymentmethod' => 'banktransfer', 'billingcycle' => 'Monthly', 'nextduedate' => '2026-12-01', 'domainstatus' => 'Active',
        ]);

        $this->fake = new FakeRelicalPlesk();
        $this->fake->addAccount('5', 'cust1');
        $this->fake->addSubscription('17', 'example.test', '5', self::MAIN);
        $this->fake->addDomain('17', '23', 'shop.example.test', self::SHOP);
        $this->fake->addAccount('9', 'cust9');
        $this->fake->addSubscription('50', 'other.example.test', '9', self::OTHER);
        $test = $this;
        Factory::$transportFactory = static fn (): HttpTransportInterface => new class ($test) implements HttpTransportInterface {
            public function __construct(private readonly LifecycleTest $test)
            {
            }

            public function post(Credentials $credentials, string $packet): string
            {
                return $this->test->exchange($credentials, $packet);
            }
        };
        $this->now = new \DateTimeImmutable('2026-11-06 13:00:00', new \DateTimeZone(self::ZONE));
        Factory::$clock = fn (): \DateTimeImmutable => $this->now;
        LocalApi::answer('SendAdminEmail', ['result' => 'success']);
        LocalApi::answer('AddBillableItem', function (array $values): array {
            return ['result' => 'success', 'billableid' => (string) WhmcsTables::insert($this->db, 'tblbillableitems', [
                'userid' => (int) $values['clientid'], 'description' => (string) $values['description'], 'hours' => '1.00',
                'amount' => (string) $values['amount'], 'invoiceaction' => 1, 'duedate' => $this->now->format('Y-m-d'),
            ])];
        });
    }

    protected function tearDown(): void
    {
        date_default_timezone_set($this->previousZone);
        parent::tearDown();
    }

    /**
     * The fake Relical for Plesk behind the module's transport, with the
     * scripted faults of this test: busy for the operations in $busyFor,
     * and an answer lost after Plesk carried out an operation in $lostAfter.
     */
    public function exchange(Credentials $credentials, string $packet): string
    {
        foreach ($this->busyFor as $operation) {
            if (str_contains($packet, '<' . $operation . '>')) {
                $this->fake->failNext(FakeRelicalPlesk::FAULT_BUSY, 2);
                $this->busyFor = [];
            }
        }
        foreach ($this->lostAfter as $i => $operation) {
            if (str_contains($packet, '<' . $operation . '>')) {
                unset($this->lostAfter[$i]);
                $this->fake->post($credentials, $packet);
                throw new TransportException('Plesk at ' . $credentials->serverKey() . ' could not be reached: timed out');
            }
        }

        $answer = $this->fake->post($credentials, $packet);
        if ($this->extraHolds !== [] && str_contains($packet, '<usage>')) {
            $usage = Envelope::parseResponse($answer, 'usage');
            $usage['held_archives'] = array_merge(is_array($usage['held_archives'] ?? null) ? $usage['held_archives'] : [], $this->extraHolds);
            $answer = Envelope::response('usage', json_encode($usage, JSON_THROW_ON_ERROR));
        }

        return $answer;
    }

    // ---- the scene -----------------------------------------------------

    private function setting(string $name, string $value): void
    {
        $this->db->table('tbladdonmodules')->where('module', 'relicalbilling')->where('setting', $name)->delete();
        WhmcsTables::insert($this->db, 'tbladdonmodules', ['module' => 'relicalbilling', 'setting' => $name, 'value' => $value]);
    }

    /** @param array<string, mixed> $values */
    private function addon(int $id, array $values = []): int
    {
        return WhmcsTables::insert($this->db, 'tblhostingaddons', array_replace([
            'id' => $id, 'hostingid' => self::SERVICE, 'addonid' => $this->product, 'userid' => self::CLIENT,
            'server' => $this->serverId, 'qty' => 1, 'recurring' => '85.00', 'billingcycle' => 'Monthly', 'status' => 'Pending',
            'regdate' => '2026-11-06', 'nextduedate' => '2026-12-06', 'paymentmethod' => 'banktransfer',
        ], $values));
    }

    /** A domain chosen for the addon before its creation (D2.1a): the client page or the administrator. */
    private function chosen(int $addonId, string $guid, int $domainId, string $name): void
    {
        $this->repo->saveBinding(new BindingRow(
            $addonId, self::SERVICE, self::CLIENT, $this->serverId, 17, 'example.test', $domainId, $name, $guid, null,
            BindingRow::CHOSEN, 'client', '2026-11-06 12:00:00',
        ));
    }

    /**
     * $params of a module call for the addon, as WHMCS passes them.
     *
     * @return array<string, mixed>
     */
    private function params(int $addonId): array
    {
        return $this->addonParams([
            'addonId' => $addonId,
            'serverid' => $this->serverId,
            'serverhostname' => (string) $this->db->table('tblservers')->where('id', $this->serverId)->value('hostname'),
            'serverpassword' => FakeRelicalPlesk::ADMIN_KEY,
            'model' => $this->models[$addonId] ??= new \WHMCS\Service\Addon(),
        ]);
    }

    /**
     * Calls relical_<function> as WHMCS does for the addon and, on
     * "success", sets the addon's status as WHMCS then does.
     *
     * @phpstan-impure
     */
    private function call(string $function, int $addonId): string
    {
        $params = $this->params($addonId);
        $result = ('relical_' . $function)($params);
        self::assertIsString($result);
        if ($result === 'success') {
            $this->db->table('tblhostingaddons')->where('id', $addonId)->update(['status' => self::STATUS_AFTER[$function]]);
        }
        $this->assertNoKeyLeaked($result);

        return $result;
    }

    private function assertNoKeyLeaked(string $result): void
    {
        self::assertStringNotContainsString(FakeRelicalPlesk::ADMIN_KEY, $result);
        foreach (ActivityLog::messages() as $line) {
            self::assertStringNotContainsString(FakeRelicalPlesk::ADMIN_KEY, $line);
        }
        foreach (array_keys(ModuleCallLog::entries()) as $index) {
            self::assertStringNotContainsString(FakeRelicalPlesk::ADMIN_KEY, ModuleCallLog::masked($index));
        }
    }

    /** The next WHMCS cron run or page request: a new PHP process, so every circuit breaker is closed. */
    private function newProcess(): void
    {
        $this->db->table('tblservers')->increment('port');
    }

    private function addonStatus(int $addonId): string
    {
        return (string) $this->db->table('tblhostingaddons')->where('id', $addonId)->value('status');
    }

    private function intent(int $addonId): ?IntentRow
    {
        return (new IntentStore($this->db))->get($addonId);
    }

    /** @return list<string> the operations that reached the fake, in order */
    private function operations(): array
    {
        return array_column($this->fake->calls(), 'operation');
    }

    /** @return list<string> group:kind of every difference recorded for the addon */
    private function differences(int $addonId): array
    {
        $out = [];
        foreach ($this->db->table('mod_relical_differences')->where('addon_id', $addonId)->orderBy('id')->get() as $row) {
            $out[] = $row->group . ':' . $row->kind;
        }

        return $out;
    }

    /** @return array{billed_bytes: int, destination_owner: string, source: string}|null the addon's only reading */
    private function reading(int $addonId): ?array
    {
        $rows = $this->db->table('mod_relical_readings')->where('addon_id', $addonId)->get();
        self::assertLessThanOrEqual(1, count($rows));
        if (count($rows) === 0) {
            return null;
        }
        $row = (array) $rows[0];

        return [
            'billed_bytes' => (int) $row['billed_bytes'],
            'destination_owner' => (string) $row['destination_owner'],
            'source' => (string) $row['source'],
        ];
    }

    /** @return list<string> the subjects of the administrator mails sent */
    private function mails(): array
    {
        return array_map(static fn (array $call): string => (string) $call['values']['customsubject'], LocalApi::callsOf('SendAdminEmail'));
    }

    /** @return array{account_id: string, admin: string, client_off: bool, api: string, api_frozen: bool, since: ?string, last_request: ?string} */
    private function record(string $guid): array
    {
        return $this->fake->domainRecord($guid) ?? self::fail('the fake holds no domain record for ' . $guid);
    }

    /** Addon 201 created and Active, archiving example.test. */
    private function created(int $addonId = 201): void
    {
        $this->addon($addonId);
        self::assertSame('success', $this->call('CreateAccount', $addonId));
        self::assertSame('Active', $this->addonStatus($addonId));
    }

    private function actions(FinalChargerInterface $finals): Actions
    {
        return Actions::fromWhmcs($finals);
    }

    // ---- CreateAccount -------------------------------------------------

    public function testCreateBindsTheMainDomainSwitchesArchivingOnAndStoresOneAssumedBlock(): void
    {
        $this->addon(201);

        self::assertSame('success', $this->call('CreateAccount', 201));

        self::assertSame('Active', $this->addonStatus(201));
        self::assertSame(['subscription-get', 'usage', 'archive-get', 'archive-enable'], $this->operations());
        $binding = $this->repo->binding(201);
        self::assertNotNull($binding);
        self::assertSame([BindingRow::BOUND, self::MAIN, 'example.test', $this->serverId], [$binding->state, $binding->domainGuid, $binding->domainName, $binding->serverId]);
        self::assertSame(201, $this->repo->guidHolder(self::MAIN));
        self::assertSame('on', $this->record(self::MAIN)['api']);
        self::assertSame(['billed_bytes' => 1, 'destination_owner' => 'provider', 'source' => 'assumed'], $this->reading(201));
        $intent = $this->intent(201);
        self::assertNotNull($intent);
        self::assertSame([IntentStore::ON, false], [$intent->desired, $intent->isOpen()]);
        self::assertSame('example.test', $this->models[201]->serviceProperties->get(ServiceProperties::DOMAIN));
        self::assertSame('17', $this->models[201]->serviceProperties->get(ServiceProperties::DOMAIN_ID));
        self::assertContains('Relical for WHMCS: add-on 201, example.test: archiving switched on in Plesk', ActivityLog::messages());
        self::assertSame([], $this->mails());
    }

    public function testCreateOnTheClientsOwnDestinationStoresNoStorage(): void
    {
        $this->fake->setDestinationOwner(self::MAIN, 'client');
        $this->addon(201);

        self::assertSame('success', $this->call('CreateAccount', 201));

        self::assertSame(['billed_bytes' => 0, 'destination_owner' => 'client', 'source' => 'assumed'], $this->reading(201));
    }

    public function testARepeatedCreateChangesNothingInPleskAndSucceeds(): void
    {
        $this->created();
        $since = $this->record(self::MAIN)['since'];
        $this->fake->setNow('2026-11-06T14:00:00Z');

        self::assertSame('success', $this->call('CreateAccount', 201));

        self::assertSame('Active', $this->addonStatus(201));
        self::assertSame($since, $this->record(self::MAIN)['since'], 'the repeat changed the domain record');
        self::assertContains('Relical for WHMCS: add-on 201, example.test: archiving was already on in Plesk', ActivityLog::messages());
        self::assertSame(1, $this->db->table('mod_relical_readings')->where('addon_id', 201)->count());
    }

    public function testCreateWithPleskUnreachableFailsAndTheAddonStaysPending(): void
    {
        $this->addon(201);
        $this->fake->failNext(FakeRelicalPlesk::FAULT_TIMEOUT);

        $result = $this->call('CreateAccount', 201);

        self::assertStringContainsString('could not be reached', $result);
        self::assertSame('Pending', $this->addonStatus(201));
        self::assertNull($this->repo->binding(201));
        self::assertNull($this->reading(201));
        self::assertNull($this->intent(201));
        self::assertSame(['2:create-failed'], $this->differences(201));
        self::assertSame(['Relical for WHMCS: add-on 201 could not be created'], $this->mails());
    }

    public function testCreateWhoseAnswerIsLostFailsAndARetrySucceeds(): void
    {
        $this->addon(201);
        $this->lostAfter = ['archive-enable'];

        $result = $this->call('CreateAccount', 201);

        self::assertStringContainsString('could not be reached', $result);
        self::assertSame('Pending', $this->addonStatus(201));
        self::assertSame('on', $this->record(self::MAIN)['api'], 'the fake did not carry out the call');
        self::assertNull($this->reading(201));

        $this->newProcess();
        self::assertSame('success', $this->call('CreateAccount', 201));
        self::assertSame('Active', $this->addonStatus(201));
        self::assertSame(BindingRow::BOUND, $this->repo->binding(201)?->state);
        self::assertSame(['billed_bytes' => 1, 'destination_owner' => 'provider', 'source' => 'assumed'], $this->reading(201));
    }

    public function testCreateWhilePleskStaysBusyFailsAndTheAddonStaysPending(): void
    {
        $this->addon(201);
        $this->busyFor = ['archive-enable'];

        $result = $this->call('CreateAccount', 201);

        self::assertStringContainsString('busy', $result);
        self::assertSame('Pending', $this->addonStatus(201));
        self::assertSame(['subscription-get', 'usage', 'archive-get', 'archive-enable', 'archive-enable'], $this->operations());
        self::assertNull($this->reading(201));
        self::assertSame(['2:create-failed'], $this->differences(201));
    }

    public function testCreateOverriddenByTheAdministratorsSwitchFailsAndIsListed(): void
    {
        $this->fake->setAdminSwitch(self::MAIN, 'off');
        $this->addon(201);

        $result = $this->call('CreateAccount', 201);

        self::assertSame(
            'Plesk did not switch archiving on for example.test: the Plesk administrator\'s switch decides it (Off); '
            . 'set it to Auto in Plesk, then press Create again',
            $result
        );
        self::assertSame('Pending', $this->addonStatus(201));
        self::assertNull($this->reading(201));
        self::assertSame(['7:overridden', '2:create-failed'], $this->differences(201));
        $this->assertCreateLeftForTheConverger(201);
    }

    public function testCreateOfADomainTheClientSwitchedOffFailsAndIsLeftForTheConverger(): void
    {
        $this->fake->setClientMayDomainOff('17', true);
        $this->fake->setClientOff(self::MAIN, true);
        $this->addon(201);

        $result = $this->call('CreateAccount', 201);

        self::assertSame(
            'Plesk did not switch archiving on for example.test (the client switched it off): check the domain in Plesk, then press Create again',
            $result
        );
        self::assertSame('Pending', $this->addonStatus(201));
        self::assertSame('on', $this->record(self::MAIN)['api']);
        self::assertNull($this->reading(201));
        self::assertSame(['2:create-failed'], $this->differences(201));
        $this->assertCreateLeftForTheConverger(201);

        // The client switches archiving on again in Plesk: the create the
        // converger (or the administrator) runs then succeeds.
        $this->fake->setClientOff(self::MAIN, false);
        $this->newProcess();
        self::assertSame('success', $this->call('CreateAccount', 201));
        self::assertSame('Active', $this->addonStatus(201));
        self::assertSame([IntentStore::ON, false], [$this->intent(201)?->desired, $this->intent(201)?->isOpen()]);
    }

    /**
     * A create that failed after archive-enable was sent: the binding is
     * bound and Plesk's API flag is on while WHMCS keeps the addon Pending,
     * so an open "on" intent with the reason "chosen" is left for the
     * converger (W12b) to run the create again.
     */
    private function assertCreateLeftForTheConverger(int $addonId): void
    {
        self::assertSame(BindingRow::BOUND, $this->repo->binding($addonId)?->state);
        $intent = $this->intent($addonId);
        self::assertNotNull($intent, 'nothing is left for the converger to retry');
        self::assertSame([IntentStore::ON, IntentStore::REASON_CHOSEN, true], [$intent->desired, $intent->reason, $intent->isOpen()]);
    }

    /**
     * The intent a failed create left is a create to run again, not a state
     * to confirm: an unfreeze sent for it would leave Plesk archiving while
     * WHMCS keeps the addon Pending and invoices nothing.
     */
    public function testTheOnIntentAFailedCreateLeftIsNotConfirmedWhileTheAddonIsPending(): void
    {
        $this->fake->setClientMayDomainOff('17', true);
        $this->fake->setClientOff(self::MAIN, true);
        $this->addon(201);
        self::assertNotSame('success', $this->call('CreateAccount', 201));
        $this->assertCreateLeftForTheConverger(201);
        // The client switches archiving on in Plesk; the next cron run
        // sends the open intent.
        $this->fake->setClientOff(self::MAIN, false);
        $this->newProcess();
        $addon = $this->repo->addon(201);
        $intent = $this->intent(201);
        self::assertNotNull($addon);
        self::assertNotNull($intent);
        $before = count($this->operations());

        self::assertFalse(Actions::fromWhmcs()->apply($addon, $intent, $this->params(201)));

        self::assertSame([], array_slice($this->operations(), $before), 'a flag was sent for a Pending addon');
        self::assertSame('Pending', $this->addonStatus(201));
        $open = $this->intent(201);
        self::assertNotNull($open);
        self::assertSame([IntentStore::ON, IntentStore::REASON_CHOSEN, true], [$open->desired, $open->reason, $open->isOpen()]);
        self::assertStringContainsString('Pending', (string) $open->lastError);
        self::assertContains('2:create-awaited', $this->differences(201));

        // The create then runs, makes the addon Active and confirms it.
        self::assertSame('success', $this->call('CreateAccount', 201));
        self::assertSame('Active', $this->addonStatus(201));
        self::assertSame([IntentStore::ON, false], [$this->intent(201)?->desired, $this->intent(201)?->isOpen()]);
        self::assertSame(['billed_bytes' => 1, 'destination_owner' => 'provider', 'source' => 'assumed'], $this->reading(201));
    }

    /**
     * An Active addon whose archive Plesk ended (a termination whose answer
     * was lost, then the status set back to Active by hand): "on" is
     * confirmed only once archive-enable has set the API flag on again.
     */
    public function testAnOnIntentSwitchesArchivingOnAgainWhenPleskEndedIt(): void
    {
        $this->created();
        $this->fake->coreRun('2026-11-06T14:00:00Z');
        $this->lostAfter = ['archive-end'];
        self::assertSame('success', $this->call('TerminateAccount', 201));
        self::assertSame('ended', $this->record(self::MAIN)['api']);
        self::assertSame(BindingRow::BOUND, $this->repo->binding(201)?->state);
        $this->db->table('tblhostingaddons')->where('id', 201)->update(['status' => 'Active']);
        $intent = (new IntentStore($this->db))->record(201, IntentStore::ON, IntentStore::REASON_STATUS);
        $addon = $this->repo->addon(201);
        self::assertNotNull($addon);
        $this->newProcess();

        self::assertTrue(Actions::fromWhmcs()->apply($addon, $intent, $this->params(201)));

        self::assertSame('on', $this->record(self::MAIN)['api']);
        self::assertContains('archive-enable', array_slice($this->operations(), -3));
        self::assertSame([IntentStore::ON, false], [$this->intent(201)?->desired, $this->intent(201)?->isOpen()]);
    }

    public function testCreateOfASuspendedAddonLiftsTheApiFreeze(): void
    {
        $this->created();
        self::assertSame('success', $this->call('SuspendAccount', 201));
        self::assertTrue($this->record(self::MAIN)['api_frozen']);

        // The administrator presses Create on the Suspended addon.
        self::assertSame('success', $this->call('CreateAccount', 201));

        self::assertSame('Active', $this->addonStatus(201));
        self::assertFalse($this->record(self::MAIN)['api_frozen'], 'an Active addon left frozen by the API');
        self::assertSame(['archive-enable', 'archive-unfreeze'], array_slice($this->operations(), -2));
        self::assertSame([IntentStore::ON, false], [$this->intent(201)?->desired, $this->intent(201)?->isOpen()]);
    }

    public function testASecondAddonWithoutAChosenDomainStaysPending(): void
    {
        $this->created(201);
        $this->addon(202);

        $result = $this->call('CreateAccount', 202);

        self::assertSame('Choose which domain of example.test this add-on archives (Addons > Relical for WHMCS, or the client\'s service page)', $result);
        self::assertSame('Pending', $this->addonStatus(202));
        self::assertNull($this->repo->binding(202));
        self::assertSame(['Relical for WHMCS: add-on 202 could not be created'], $this->mails());
    }

    public function testAChosenDomainIsArchived(): void
    {
        $this->addon(201);
        $this->chosen(201, self::SHOP, 23, 'shop.example.test');

        self::assertSame('success', $this->call('CreateAccount', 201));

        self::assertSame('Active', $this->addonStatus(201));
        self::assertSame([BindingRow::BOUND, self::SHOP], [$this->repo->binding(201)?->state, $this->repo->binding(201)?->domainGuid]);
        self::assertSame('on', $this->record(self::SHOP)['api']);
    }

    public function testACallForAProductIsRefused(): void
    {
        $params = $this->params(201);
        unset($params['addonId']);

        foreach (['CreateAccount', 'SuspendAccount', 'UnsuspendAccount', 'TerminateAccount'] as $function) {
            $result = ('relical_' . $function)($params);
            self::assertSame('Relical for WHMCS runs on product addons only: this call names no addon', $result, $function);
        }
        self::assertSame([], $this->operations());
    }

    /** @return iterable<string, array{array<string, mixed>, string}> */
    public static function refusedAddons(): iterable
    {
        yield 'a quantity above one' => [['qty' => 2], 'Add-on 201 has a quantity of 2: one Email archiving add-on archives one domain, so its quantity must be 1'];
        yield 'one-time' => [['billingcycle' => 'One Time'], 'Add-on 201 is billed One Time: the storage charge needs a recurring billing cycle'];
        yield 'free' => [['billingcycle' => 'Free Account'], 'Add-on 201 is billed Free Account: the storage charge needs a recurring billing cycle'];
    }

    /** @param array<string, mixed> $values */
    #[\PHPUnit\Framework\Attributes\DataProvider('refusedAddons')]
    public function testCreateRefusesWhatCannotBeBilled(array $values, string $message): void
    {
        $this->addon(201, $values);

        self::assertSame($message, $this->call('CreateAccount', 201));

        self::assertSame('Pending', $this->addonStatus(201));
        self::assertSame([], $this->operations());
        self::assertNull($this->repo->binding(201));
    }

    public function testCreateRefusesACurrencyWithNeitherAPriceNorARate(): void
    {
        $currency = (int) $this->db->table('tblcurrencies')->where('code', 'XTS')->value('id');
        $this->db->table('tblclients')->where('id', self::CLIENT)->update(['currency' => $currency]);
        $this->addon(201);

        $result = $this->call('CreateAccount', 201);

        self::assertSame(
            'The client\'s currency XTS has neither a block price in the settings of Relical for WHMCS nor a WHMCS exchange rate: set one, then press Create again',
            $result
        );
        self::assertSame('Pending', $this->addonStatus(201));
        self::assertSame([], $this->operations());
    }

    public function testACurrencyPricedAtItsRateIsCreated(): void
    {
        $currency = (int) $this->db->table('tblcurrencies')->where('code', 'EUR')->value('id');
        $this->db->table('tblclients')->where('id', self::CLIENT)->update(['currency' => $currency]);
        $this->addon(201);

        self::assertSame('success', $this->call('CreateAccount', 201));
    }

    public function testCreateRefusesAClientOutsideTheScopeGuard(): void
    {
        $this->setting('scope_client_ids', '999');
        $this->addon(201);

        self::assertSame('Relical for WHMCS is limited to test clients', $this->call('CreateAccount', 201));

        self::assertSame('Pending', $this->addonStatus(201));
        self::assertSame([], $this->operations());
        self::assertNull($this->repo->binding(201));
    }

    public function testAnAddonOutsideTheScopeGuardThatArchivesNothingChangesStatusAndNothingIsSent(): void
    {
        $this->setting('scope_client_ids', '999');
        $this->addon(201, ['status' => 'Active']);

        foreach (['SuspendAccount' => IntentStore::FROZEN, 'UnsuspendAccount' => IntentStore::ON, 'TerminateAccount' => IntentStore::ENDED] as $function => $desired) {
            self::assertSame('success', $this->call($function, 201), $function);
            self::assertSame(self::STATUS_AFTER[$function], $this->addonStatus(201));
            self::assertSame([$desired, false], [$this->intent(201)?->desired, $this->intent(201)?->isOpen()], $function);
        }

        self::assertSame([], $this->operations());
        self::assertSame(['11:out-of-scope', '11:out-of-scope', '11:out-of-scope'], $this->differences(201));
    }

    public function testAnAddonCreatedBeforeTheScopeWasNarrowedIsStillSuspendedAndEnded(): void
    {
        $this->created();
        $this->setting('scope_client_ids', '999');

        self::assertSame('success', $this->call('SuspendAccount', 201));
        self::assertTrue($this->record(self::MAIN)['api_frozen']);
        self::assertSame('success', $this->call('UnsuspendAccount', 201));
        self::assertFalse($this->record(self::MAIN)['api_frozen']);
        self::assertSame('success', $this->call('TerminateAccount', 201));

        self::assertSame('Terminated', $this->addonStatus(201));
        self::assertSame('ended', $this->record(self::MAIN)['api']);
        self::assertSame(BindingRow::ENDED, $this->repo->binding(201)?->state);
        self::assertSame([IntentStore::ENDED, false], [$this->intent(201)?->desired, $this->intent(201)?->isOpen()]);
    }

    public function testAScopeThatCannotBeReadStopsCreateButNotTheEndOfABoundAddon(): void
    {
        $charger = new class () implements FinalChargerInterface {
            /** @var list<int> */
            public array $settled = [];

            public function settle(int $addonId, \DateTimeImmutable $endedAt): void
            {
                $this->settled[] = $addonId;
            }

            public function liveAgain(int $addonId, bool $checkStatus): void
            {
            }
        };
        $this->created(201);
        $this->addon(202);
        $this->setting('scope_client_ids', '301, a test client');
        $calls = count($this->operations());

        $result = $this->call('CreateAccount', 202);

        self::assertStringStartsWith('Relical for WHMCS acts for no client until its setting Only these clients is corrected: ', $result);
        self::assertSame('Pending', $this->addonStatus(202));
        self::assertSame($calls, count($this->operations()));
        self::assertNull($this->intent(202));

        self::assertSame('success', $this->call('SuspendAccount', 201));
        self::assertTrue($this->record(self::MAIN)['api_frozen']);
        self::assertSame('success', $this->actions($charger)->terminate($this->params(201)));
        self::assertSame('ended', $this->record(self::MAIN)['api']);
        self::assertSame(BindingRow::ENDED, $this->repo->binding(201)?->state);
        self::assertSame([IntentStore::ENDED, false], [$this->intent(201)?->desired, $this->intent(201)?->isOpen()]);
        self::assertSame([201], $charger->settled);

        // The Pending addon that archives nothing: its termination stands,
        // nothing is sent, and the setting is listed.
        $calls = count($this->operations());
        self::assertSame('success', $this->call('TerminateAccount', 202));
        self::assertSame('Terminated', $this->addonStatus(202));
        self::assertSame($calls, count($this->operations()));
        self::assertSame([IntentStore::ENDED, false], [$this->intent(202)?->desired, $this->intent(202)?->isOpen()]);
        self::assertContains('11:out-of-scope', $this->differences(202));
    }

    // ---- the held archive ----------------------------------------------

    /** Addon 201 archived example.test and was terminated; the core holds its archive. */
    private function heldArchive(): string
    {
        $this->created(201);
        $this->fake->coreRun('2026-11-06T14:00:00Z');
        self::assertSame('success', $this->call('TerminateAccount', 201));
        $this->fake->coreRun('2026-11-06T15:00:00Z');
        $this->now = new \DateTimeImmutable('2026-11-06 17:00:00', new \DateTimeZone(self::ZONE));
        $this->fake->setNow('2026-11-06T16:00:00Z');
        self::assertSame(BindingRow::ENDED, $this->repo->binding(201)?->state);
        $reader = new ControlClient(
            Credentials::create('reader.lifecycle.example.test', FakeRelicalPlesk::ADMIN_KEY),
            $this->fake,
            false,
            static function (int $seconds): void {
            },
        );
        $held = $reader->usage()->heldForGuid(self::MAIN);
        self::assertCount(1, $held, 'the core holds no archive of example.test');

        return $held[0]->archiveId;
    }

    public function testAReorderAfterTerminationStaysPendingUntilTheRecoveryIsPaid(): void
    {
        $held = $this->heldArchive();
        $this->addon(202);
        $before = count($this->operations());

        $result = $this->call('CreateAccount', 202);

        self::assertSame('A held archive exists for example.test: raise the recovery fee (Addons > Relical for WHMCS > Pending)', $result);
        self::assertSame('Pending', $this->addonStatus(202));
        self::assertNotContains('archive-enable', array_slice($this->operations(), $before));
        self::assertSame('ended', $this->record(self::MAIN)['api']);
        self::assertNull($this->reading(202));

        $recovery = (int) $this->db->table('mod_relical_recoveries')->insertGetId([
            'archive_id' => $held, 'domain_guid' => self::MAIN, 'domain_name' => 'example.test', 'client_id' => self::CLIENT,
            'pending_addon_id' => 202, 'amount_cents' => 132000, 'currency_code' => 'ZAR', 'raised_by' => 'admin',
            'raised_at' => '2026-11-06 17:10:00', 'paid_at' => '2026-11-06 17:20:00', 'invoice_id' => $this->feeInvoice('2026-11-06 17:20:00'),
        ]);
        $this->now = new \DateTimeImmutable('2026-11-06 17:30:00', new \DateTimeZone(self::ZONE));

        self::assertSame('success', $this->call('CreateAccount', 202));

        self::assertSame('Active', $this->addonStatus(202));
        self::assertSame('on', $this->record(self::MAIN)['api']);
        self::assertSame('2026-11-06 17:30:00', $this->db->table('mod_relical_recoveries')->where('id', $recovery)->value('used_at'));
        self::assertSame(BindingRow::BOUND, $this->repo->binding(202)?->state);
    }

    /**
     * A re-order created after the termination but before the core's next
     * run, which is when Plesk holds the ended archive: archive-enable would
     * still resume it for the base price, so the guard stays closed until
     * the recovery is paid.
     */
    public function testAReorderBeforeTheCoreHoldsTheEndedArchiveStaysPendingUntilTheRecoveryIsPaid(): void
    {
        $this->created(201);
        $this->fake->coreRun('2026-11-06T14:00:00Z');
        self::assertSame('success', $this->call('TerminateAccount', 201));
        self::assertSame(BindingRow::ENDED, $this->repo->binding(201)?->state);
        $reader = new ControlClient(
            Credentials::create('reader.lifecycle.example.test', FakeRelicalPlesk::ADMIN_KEY),
            $this->fake,
            false,
            static function (int $seconds): void {
            },
        );
        $usage = $reader->usage();
        self::assertSame([], $usage->heldForGuid(self::MAIN), 'the core already holds the archive');
        $archiveId = $usage->domainByGuid(self::MAIN)?->archiveId;
        self::assertIsString($archiveId);
        $this->addon(202);
        $before = count($this->operations());

        $result = $this->call('CreateAccount', 202);

        self::assertSame('A held archive exists for example.test: raise the recovery fee (Addons > Relical for WHMCS > Pending)', $result);
        self::assertSame('Pending', $this->addonStatus(202));
        self::assertNotContains('archive-enable', array_slice($this->operations(), $before));
        self::assertSame('ended', $this->record(self::MAIN)['api']);

        $recovery = (int) $this->db->table('mod_relical_recoveries')->insertGetId([
            'archive_id' => $archiveId, 'domain_guid' => self::MAIN, 'domain_name' => 'example.test', 'client_id' => self::CLIENT,
            'pending_addon_id' => 202, 'amount_cents' => 132000, 'currency_code' => 'ZAR', 'raised_by' => 'admin',
            'raised_at' => '2026-11-06 16:10:00', 'paid_at' => '2026-11-06 16:20:00', 'invoice_id' => $this->feeInvoice('2026-11-06 16:20:00'),
        ]);
        $this->now = new \DateTimeImmutable('2026-11-06 16:30:00', new \DateTimeZone(self::ZONE));
        $this->newProcess();
        // The first create with the recovery fails after taking it; the
        // same addon's next create may use it again for the same end.
        $this->busyFor = ['archive-enable'];
        self::assertStringContainsString('busy', $this->call('CreateAccount', 202));
        self::assertSame('Pending', $this->addonStatus(202));
        $this->now = new \DateTimeImmutable('2026-11-06 16:40:00', new \DateTimeZone(self::ZONE));
        $this->newProcess();

        self::assertSame('success', $this->call('CreateAccount', 202));

        self::assertSame('Active', $this->addonStatus(202));
        self::assertSame('on', $this->record(self::MAIN)['api']);
        self::assertSame('2026-11-06 16:30:00', $this->db->table('mod_relical_recoveries')->where('id', $recovery)->value('used_at'));

        // A later re-order cannot resume the archive with the same recovery.
        $this->newProcess();
        self::assertSame('success', $this->call('TerminateAccount', 202));
        $this->addon(203);
        self::assertSame('A held archive exists for example.test: raise the recovery fee (Addons > Relical for WHMCS > Pending)', $this->call('CreateAccount', 203));
        self::assertSame('ended', $this->record(self::MAIN)['api']);
    }

    public function testAHoldOnlyTheUsageDocumentNamesKeepsTheAddonPending(): void
    {
        // An earlier archive of the same domain, held under the subscription
        // and named by held_archives[] only (archive-get names one hold).
        $this->extraHolds = [[
            'archive' => 'a5c6d7e8f9a0b1c2d', 'last_domain' => ['id' => '17', 'name' => 'example.test', 'guid' => self::MAIN],
            'last_subscription' => ['id' => '17', 'name' => 'example.test'], 'last_account' => ['id' => '5', 'login' => 'cust1', 'type' => 'customer'],
            'state' => 'held', 'held_reason' => 'off', 'held_since' => '2026-10-20T02:00:00Z', 'purge_due' => '2027-10-20T02:00:00Z',
            'destination_owner' => 'provider', 'archived_bytes' => 1300000000, 'stored_bytes' => 1073741824, 'bytes_at_provider' => 1073741824,
        ]];
        $this->addon(201);

        $result = $this->call('CreateAccount', 201);

        self::assertSame('A held archive exists for example.test: raise the recovery fee (Addons > Relical for WHMCS > Pending)', $result);
        self::assertSame('Pending', $this->addonStatus(201));
        self::assertNotContains('archive-enable', $this->operations());
    }

    // ---- SuspendAccount and UnsuspendAccount ---------------------------

    public function testSuspendFreezesTheArchive(): void
    {
        $this->created();

        self::assertSame('success', $this->call('SuspendAccount', 201));

        self::assertSame('Suspended', $this->addonStatus(201));
        self::assertTrue($this->record(self::MAIN)['api_frozen']);
        self::assertSame('archive-freeze', $this->operations()[count($this->operations()) - 1]);
        self::assertSame([IntentStore::FROZEN, false], [$this->intent(201)?->desired, $this->intent(201)?->isOpen()]);
        self::assertContains('Relical for WHMCS: add-on 201, example.test: archiving frozen in Plesk', ActivityLog::messages());
    }

    public function testARepeatedSuspendChangesNothingAndSucceeds(): void
    {
        $this->created();
        self::assertSame('success', $this->call('SuspendAccount', 201));
        $since = $this->record(self::MAIN)['since'];
        $this->fake->setNow('2026-11-06T14:00:00Z');

        self::assertSame('success', $this->call('SuspendAccount', 201));

        self::assertSame('Suspended', $this->addonStatus(201));
        self::assertSame($since, $this->record(self::MAIN)['since']);
        self::assertContains('Relical for WHMCS: add-on 201, example.test: archiving was already frozen in Plesk', ActivityLog::messages());
    }

    public function testSuspendWithPleskUnreachableSucceedsAndKeepsTheIntentOpen(): void
    {
        $this->created();
        $this->fake->failNext(FakeRelicalPlesk::FAULT_TIMEOUT);
        $calls = count(ModuleCallLog::entries());

        self::assertSame('success', $this->call('SuspendAccount', 201));

        self::assertSame('Suspended', $this->addonStatus(201));
        self::assertFalse($this->record(self::MAIN)['api_frozen']);
        self::assertCount($calls + 1, ModuleCallLog::entries(), 'Plesk was called more than once');
        $intent = $this->intent(201);
        self::assertNotNull($intent);
        self::assertSame([IntentStore::FROZEN, true, 1], [$intent->desired, $intent->isOpen(), $intent->attempts]);
        self::assertStringContainsString('could not be reached', (string) $intent->lastError);
        self::assertSame(['10:intent-not-applied'], $this->differences(201));

        // The same process: the breaker is open, nothing is sent, and the
        // unsuspension is recorded all the same.
        self::assertSame('success', $this->call('UnsuspendAccount', 201));
        self::assertSame('Active', $this->addonStatus(201));
        self::assertSame([IntentStore::ON, true], [$this->intent(201)?->desired, $this->intent(201)?->isOpen()]);
        self::assertCount($calls + 1, ModuleCallLog::entries());
    }

    public function testSuspendWhilePleskStaysBusySucceedsAndKeepsTheIntentOpen(): void
    {
        $this->created();
        $this->busyFor = ['archive-freeze'];

        self::assertSame('success', $this->call('SuspendAccount', 201));

        self::assertSame('Suspended', $this->addonStatus(201));
        self::assertSame([IntentStore::FROZEN, true], [$this->intent(201)?->desired, $this->intent(201)?->isOpen()]);
        self::assertStringContainsString('busy', (string) $this->intent(201)?->lastError);
    }

    public function testUnsuspendLiftsTheApiFreeze(): void
    {
        $this->created();
        self::assertSame('success', $this->call('SuspendAccount', 201));

        self::assertSame('success', $this->call('UnsuspendAccount', 201));

        self::assertSame('Active', $this->addonStatus(201));
        self::assertFalse($this->record(self::MAIN)['api_frozen']);
        self::assertSame('archive-unfreeze', $this->operations()[count($this->operations()) - 1]);
        self::assertSame([IntentStore::ON, false], [$this->intent(201)?->desired, $this->intent(201)?->isOpen()]);
    }

    public function testSuspendFollowsADomainRenamedInPlesk(): void
    {
        $this->addon(201);
        $this->chosen(201, self::SHOP, 23, 'shop.example.test');
        self::assertSame('success', $this->call('CreateAccount', 201));
        $this->fake->renameDomain(self::SHOP, 'store.example.test');

        self::assertSame('success', $this->call('SuspendAccount', 201));

        self::assertSame('Suspended', $this->addonStatus(201));
        self::assertTrue($this->record(self::SHOP)['api_frozen']);
        self::assertSame('store.example.test', $this->repo->binding(201)?->domainName);
        self::assertSame('store.example.test', $this->models[201]->serviceProperties->get(ServiceProperties::DOMAIN));
        self::assertContains('8:renamed', $this->differences(201));
        self::assertFalse($this->intent(201)?->isOpen());
    }

    /** @return iterable<string, array{string, string}> */
    public static function lostDomains(): iterable
    {
        foreach (['SuspendAccount', 'UnsuspendAccount'] as $function) {
            yield $function . ', removed' => [$function, BindingRow::NOT_FOUND];
            yield $function . ', moved to another account' => [$function, BindingRow::MOVED_AWAY];
        }
    }

    /**
     * A domain removed in Plesk or moved to another account stays bound to
     * the addon (D2.10: Active and billed until a person decides): a freeze
     * or an unfreeze confirms its state and ends nothing.
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('lostDomains')]
    public function testSuspendAndUnsuspendOfALostDomainSucceedAndKeepTheBinding(string $function, string $state): void
    {
        $this->addon(201);
        $this->chosen(201, self::SHOP, 23, 'shop.example.test');
        self::assertSame('success', $this->call('CreateAccount', 201));
        if ($function === 'UnsuspendAccount') {
            self::assertSame('success', $this->call('SuspendAccount', 201));
        }
        if ($state === BindingRow::NOT_FOUND) {
            $this->fake->removeDomain(self::SHOP);
        } else {
            $this->fake->moveDomain(self::SHOP, '50');
        }

        self::assertSame('success', $this->call($function, 201));

        self::assertSame(self::STATUS_AFTER[$function], $this->addonStatus(201));
        $intent = $this->intent(201);
        self::assertNotNull($intent);
        self::assertSame([$function === 'SuspendAccount' ? IntentStore::FROZEN : IntentStore::ON, false], [$intent->desired, $intent->isOpen()]);
        $binding = $this->repo->binding(201);
        self::assertNotNull($binding);
        self::assertSame($state, $binding->state);
        self::assertTrue($binding->live());
        self::assertSame(201, $this->repo->guidHolder(self::SHOP), 'the lost domain\'s GUID lock was released');
        self::assertContains('8:' . $state, $this->differences(201));
    }

    public function testSuspendOfAnAddonThatArchivesNothingYetSucceeds(): void
    {
        $this->addon(201, ['status' => 'Active']);

        self::assertSame('success', $this->call('SuspendAccount', 201));

        self::assertSame('Suspended', $this->addonStatus(201));
        self::assertSame([], $this->operations());
        self::assertSame([IntentStore::FROZEN, false], [$this->intent(201)?->desired, $this->intent(201)?->isOpen()]);
    }

    public function testAnIntentThatCannotBeWrittenIsAnError(): void
    {
        $this->created();
        $this->db->getSchemaBuilder()->drop('mod_relical_intents');

        $result = $this->call('SuspendAccount', 201);

        self::assertStringStartsWith('The desired state of add-on 201 could not be recorded: ', $result);
        self::assertSame('Active', $this->addonStatus(201));
        self::assertFalse($this->record(self::MAIN)['api_frozen']);
    }

    // ---- TerminateAccount ----------------------------------------------

    public function testTerminateEndsTheArchiveAndFreesTheDomain(): void
    {
        $this->created();
        self::assertSame('success', $this->call('SuspendAccount', 201));

        self::assertSame('success', $this->call('TerminateAccount', 201));

        self::assertSame('Terminated', $this->addonStatus(201));
        self::assertSame('ended', $this->record(self::MAIN)['api']);
        self::assertSame(BindingRow::ENDED, $this->repo->binding(201)?->state);
        self::assertNull($this->repo->guidHolder(self::MAIN));
        self::assertSame([IntentStore::ENDED, false], [$this->intent(201)?->desired, $this->intent(201)?->isOpen()]);
        self::assertContains('Relical for WHMCS: add-on 201, example.test: archiving ended in Plesk; the archive is held', ActivityLog::messages());
    }

    public function testTerminateWithPleskUnreachableSucceedsAndKeepsTheDomainLocked(): void
    {
        $this->created();
        $this->fake->failNext(FakeRelicalPlesk::FAULT_TIMEOUT);

        self::assertSame('success', $this->call('TerminateAccount', 201));

        self::assertSame('Terminated', $this->addonStatus(201));
        self::assertSame('on', $this->record(self::MAIN)['api']);
        self::assertSame(BindingRow::BOUND, $this->repo->binding(201)?->state);
        self::assertSame(201, $this->repo->guidHolder(self::MAIN), 'another addon could take a domain Plesk still archives for this one');
        self::assertSame([IntentStore::ENDED, true], [$this->intent(201)?->desired, $this->intent(201)?->isOpen()]);
        self::assertSame(['10:intent-not-applied'], $this->differences(201));
    }

    public function testTerminateWhilePleskStaysBusySucceeds(): void
    {
        $this->created();
        $this->busyFor = ['archive-end'];

        self::assertSame('success', $this->call('TerminateAccount', 201));

        self::assertSame('Terminated', $this->addonStatus(201));
        self::assertSame([IntentStore::ENDED, true], [$this->intent(201)?->desired, $this->intent(201)?->isOpen()]);
    }

    public function testTerminateOfADomainRemovedInPleskSucceedsAndIsListed(): void
    {
        $this->addon(201);
        $this->chosen(201, self::SHOP, 23, 'shop.example.test');
        self::assertSame('success', $this->call('CreateAccount', 201));
        $this->fake->removeDomain(self::SHOP);

        self::assertSame('success', $this->call('TerminateAccount', 201));

        self::assertSame('Terminated', $this->addonStatus(201));
        self::assertSame(BindingRow::ENDED, $this->repo->binding(201)?->state);
        self::assertNull($this->repo->guidHolder(self::SHOP));
        self::assertContains('8:not-found', $this->differences(201));
        self::assertFalse($this->intent(201)?->isOpen());
    }

    public function testTerminateOfADomainMovedToAnotherAccountSucceedsAndIsListed(): void
    {
        $this->addon(201);
        $this->chosen(201, self::SHOP, 23, 'shop.example.test');
        self::assertSame('success', $this->call('CreateAccount', 201));
        $this->fake->moveDomain(self::SHOP, '50');

        self::assertSame('success', $this->call('TerminateAccount', 201));

        self::assertSame('Terminated', $this->addonStatus(201));
        self::assertSame(BindingRow::ENDED, $this->repo->binding(201)?->state);
        self::assertContains('8:moved-away', $this->differences(201));
        self::assertFalse($this->intent(201)?->isOpen());
    }

    public function testTerminateFollowsADomainMovedWithinTheAccount(): void
    {
        $this->fake->addSubscription('60', 'second.example.test', '5', '1e2f3a4b-5c6d-4e7f-8a9b-0c1d2e3f4a5b');
        $this->addon(201);
        $this->chosen(201, self::SHOP, 23, 'shop.example.test');
        self::assertSame('success', $this->call('CreateAccount', 201));
        $this->fake->moveDomain(self::SHOP, '60');

        self::assertSame('success', $this->call('TerminateAccount', 201));

        self::assertSame('ended', $this->record(self::SHOP)['api']);
        self::assertSame([BindingRow::ENDED, 60], [$this->repo->binding(201)?->state, $this->repo->binding(201)?->subscriptionId]);
        self::assertContains('8:moved', $this->differences(201));
    }

    public function testTerminateOfAPendingAddonReleasesItsChoiceWithoutCallingPlesk(): void
    {
        $this->addon(201);
        $this->chosen(201, self::SHOP, 23, 'shop.example.test');

        self::assertSame('success', $this->call('TerminateAccount', 201));

        self::assertSame('Terminated', $this->addonStatus(201));
        self::assertSame([], $this->operations());
        self::assertSame(BindingRow::RELEASED, $this->repo->binding(201)?->state);
        self::assertNull($this->repo->guidHolder(self::SHOP));
    }

    /**
     * The Plesk administrator's switch On keeps the domain archived whatever
     * WHMCS's status says (D4: overridden is reported, not fought): the
     * termination stands, the binding ends, and the override is listed so
     * the administrator learns that Plesk archives a domain no addon bills.
     */
    public function testTerminateOverriddenByTheAdministratorsSwitchEndsTheBindingAndIsListed(): void
    {
        $this->created();
        $this->fake->setAdminSwitch(self::MAIN, 'on');

        self::assertSame('success', $this->call('TerminateAccount', 201));

        self::assertSame('Terminated', $this->addonStatus(201));
        self::assertSame('ended', $this->record(self::MAIN)['api']);
        self::assertSame(BindingRow::ENDED, $this->repo->binding(201)?->state);
        self::assertSame([IntentStore::ENDED, false], [$this->intent(201)?->desired, $this->intent(201)?->isOpen()]);
        self::assertContains('7:overridden', $this->differences(201));
    }

    /** @return iterable<string, array{string, string}> */
    public static function overriddenChanges(): iterable
    {
        yield 'a freeze' => ['SuspendAccount', IntentStore::FROZEN];
        yield 'an unfreeze' => ['UnsuspendAccount', IntentStore::ON];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('overriddenChanges')]
    public function testAFreezeOrUnfreezeOverriddenByTheAdministratorsSwitchIsConfirmedAndListed(string $function, string $desired): void
    {
        $this->created();
        if ($function === 'UnsuspendAccount') {
            self::assertSame('success', $this->call('SuspendAccount', 201));
        }
        $this->fake->setAdminSwitch(self::MAIN, 'on');

        self::assertSame('success', $this->call($function, 201));

        self::assertSame(self::STATUS_AFTER[$function], $this->addonStatus(201));
        self::assertSame($function === 'SuspendAccount', $this->record(self::MAIN)['api_frozen']);
        self::assertSame([$desired, false], [$this->intent(201)?->desired, $this->intent(201)?->isOpen()]);
        self::assertContains('7:overridden', $this->differences(201));
    }

    /**
     * Outside the scope guard the state is recorded and confirmed with
     * nothing sent; a confirmation that cannot be written is listed, and
     * the call still answers "success" (D4: an error only when the intent
     * could not be written).
     */
    public function testAConfirmationThatCannotBeWrittenOutsideTheScopeStillSucceeds(): void
    {
        $this->setting('scope_client_ids', '999');
        $this->addon(201, ['status' => 'Active']);
        $this->db->statement(
            'CREATE TRIGGER relical_test_no_confirm BEFORE UPDATE ON mod_relical_intents '
            . 'BEGIN SELECT RAISE(ABORT, \'the intents table is read-only\'); END'
        );

        self::assertSame('success', $this->call('TerminateAccount', 201));

        self::assertSame('Terminated', $this->addonStatus(201));
        self::assertSame([IntentStore::ENDED, true], [$this->intent(201)?->desired, $this->intent(201)?->isOpen()]);
        self::assertSame(['11:out-of-scope', '10:intent-not-recorded'], $this->differences(201));
        self::assertSame([], $this->operations());
    }

    public function testARepeatedTerminateSucceedsWithoutCallingPleskAgain(): void
    {
        $this->created();
        self::assertSame('success', $this->call('TerminateAccount', 201));
        $calls = count($this->operations());

        self::assertSame('success', $this->call('TerminateAccount', 201));

        self::assertSame($calls, count($this->operations()));
        self::assertSame([IntentStore::ENDED, false], [$this->intent(201)?->desired, $this->intent(201)?->isOpen()]);
    }

    public function testTerminateHandsTheAddonToTheFinalChargerWhateverPleskAnswers(): void
    {
        $charger = new class () implements FinalChargerInterface {
            /** @var list<array{int, string}> */
            public array $settled = [];

            public function settle(int $addonId, \DateTimeImmutable $endedAt): void
            {
                $this->settled[] = [$addonId, $endedAt->format('Y-m-d H:i:s')];
            }

            public function liveAgain(int $addonId, bool $checkStatus): void
            {
            }
        };
        $this->created();
        $this->fake->failNext(FakeRelicalPlesk::FAULT_TIMEOUT);

        self::assertSame('success', $this->actions($charger)->terminate($this->params(201)));

        self::assertSame([[201, '2026-11-06 13:00:00']], $charger->settled);
    }

    public function testTerminateRaisesTheFinalChargeAndTheHookAndTheDailyRunRaiseNothingMore(): void
    {
        $this->created();
        $this->now = new \DateTimeImmutable('2026-11-20 10:00:00', new \DateTimeZone(self::ZONE));

        self::assertSame('success', $this->call('TerminateAccount', 201));
        $this->db->table('tblhostingaddons')->where('id', 201)->update(['termination_date' => '2026-11-20']);
        // The AddonTerminated hook and the next daily run hand it over again.
        $this->newProcess();
        \WHMCS\Module\Server\Relical\Billing\FinalCharger::fromWhmcs()->settle(201, $this->now->modify('+1 minute'));
        $this->now = new \DateTimeImmutable('2026-11-21 09:00:00', new \DateTimeZone(self::ZONE));
        \WHMCS\Module\Server\Relical\Billing\CatchUp::fromWhmcs()->run();

        $raised = LocalApi::callsOf('AddBillableItem');
        self::assertCount(1, $raised, 'one final charge');
        self::assertSame(
            ['clientid' => self::CLIENT, 'description' => 'Email archiving storage for example.test: additional 100 GB used to 2026-11-20', 'amount' => '10.00'],
            array_intersect_key($raised[0]['values'], ['clientid' => 0, 'description' => 0, 'amount' => 0]),
            'the floor of one block for the month the assumed size stood for'
        );
        self::assertSame('ended', $this->record(self::MAIN)['api']);
        self::assertNotContains('3:final-not-raised', $this->differences(201));
    }

    public function testAFinalChargeThatCannotBeRecordedIsListedAndTheTerminationStands(): void
    {
        $charger = new class () implements FinalChargerInterface {
            public function settle(int $addonId, \DateTimeImmutable $endedAt): void
            {
                throw new \RuntimeException('the ledger could not be written');
            }

            public function liveAgain(int $addonId, bool $checkStatus): void
            {
                throw new \RuntimeException('the ledger could not be written');
            }
        };
        $this->created();

        self::assertSame('success', $this->actions($charger)->terminate($this->params(201)));

        self::assertSame('ended', $this->record(self::MAIN)['api']);
        self::assertContains('3:final-not-raised', $this->differences(201));
    }

    public function testCreateAndUnsuspendTellTheFinalChargerTheAddonIsLiveAgain(): void
    {
        $charger = new class () implements FinalChargerInterface {
            /** @var list<array{int, bool}> */
            public array $live = [];

            public function settle(int $addonId, \DateTimeImmutable $endedAt): void
            {
            }

            public function liveAgain(int $addonId, bool $checkStatus): void
            {
                $this->live[] = [$addonId, $checkStatus];
            }
        };
        $this->addon(201);
        $actions = $this->actions($charger);

        self::assertSame('success', $actions->create($this->params(201)));
        self::assertSame([[201, false]], $charger->live, 'whatever status WHMCS has until the call returns');
        self::assertSame('success', $actions->suspend($this->params(201)));
        self::assertSame('success', $actions->unsuspend($this->params(201)));
        self::assertSame('success', $actions->terminate($this->params(201)));

        self::assertSame([[201, false], [201, false]], $charger->live);
    }

    public function testAFinalChargerThatCannotForgetTheEndIsListedAndTheCreateStands(): void
    {
        $charger = new class () implements FinalChargerInterface {
            public function settle(int $addonId, \DateTimeImmutable $endedAt): void
            {
            }

            public function liveAgain(int $addonId, bool $checkStatus): void
            {
                throw new \RuntimeException('the ledger could not be written');
            }
        };
        $this->addon(201);

        self::assertSame('success', $this->actions($charger)->create($this->params(201)));

        self::assertSame('on', $this->record(self::MAIN)['api']);
        self::assertContains('3:final-end-not-cleared', $this->differences(201));
    }

    /** A Paid invoice of the client: the invoice a recovery fee recorded as paid was paid on. */
    private function feeInvoice(string $paidAt): int
    {
        $day = substr($paidAt, 0, 10);

        return WhmcsTables::insert($this->db, 'tblinvoices', [
            'userid' => self::CLIENT, 'date' => $day, 'duedate' => $day, 'datepaid' => $paidAt, 'status' => 'Paid',
            'subtotal' => '1320.00', 'total' => '1320.00', 'paymentmethod' => 'banktransfer',
        ]);
    }
}
