<?php

declare(strict_types=1);

namespace Relical\Whmcs\Tests\Module;

use Illuminate\Database\Connection;
use Relical\Whmcs\Tests\Stubs\ActivityLog;
use Relical\Whmcs\Tests\Stubs\HookRegistry;
use Relical\Whmcs\Tests\Stubs\LocalApi;
use Relical\Whmcs\Tests\Stubs\ModuleCallLog;
use Relical\Whmcs\Tests\Support\FakeRelicalPlesk;
use Relical\Whmcs\Tests\Support\RecordingFinalCharger;
use Relical\Whmcs\Tests\Support\SqliteCapsule;
use Relical\Whmcs\Tests\Support\WhmcsTables;
use WHMCS\Module\Server\Relical\Api\Credentials;
use WHMCS\Module\Server\Relical\Api\HttpTransportInterface;
use WHMCS\Module\Server\Relical\Billing\FinalChargerInterface;
use WHMCS\Module\Server\Relical\Lifecycle\IntentRow;
use WHMCS\Module\Server\Relical\Lifecycle\IntentStore;
use WHMCS\Module\Server\Relical\Support\Factory;
use WHMCS\Module\Server\Relical\Whmcs\BindingRow;
use WHMCS\Module\Server\Relical\Whmcs\CapsuleRepository;
use WHMCS\Module\Server\Relical\Whmcs\Schema;

/**
 * The scene of the converger, status hook, status sweep and overdue
 * fallback tests (plan W12b): WHMCS's tables on SQLite, the fake Relical
 * for Plesk behind the module's transport, WHMCS's clock, and WHMCS's API
 * doubled where the module changes an addon's status (UpdateClientAddon
 * sets tblhostingaddons.status as WHMCS does) or opens a server's key.
 * Everything runs through the real hooks.php and module functions.
 *
 * Client 301 (ZAR) has the hosting service 101 for example.test; Plesk has
 * the subscription example.test (17) of account cust1 with the further
 * domain shop.example.test (23).
 */
abstract class LifecycleSceneTestCase extends ModuleTestCase
{
    protected const MAIN = '6f1c2d3e-4b5a-4c6d-8e7f-9a0b1c2d3e4f';

    protected const SHOP = '0a1b2c3d-4e5f-4a6b-8c7d-9e0f1a2b3c4d';

    protected const ZONE = 'Europe/Berlin';

    protected const SERVICE = 101;

    protected const CLIENT = 301;

    /** WHMCS's status after a module function answered "success" (D4). */
    private const STATUS_AFTER = [
        'CreateAccount' => 'Active',
        'SuspendAccount' => 'Suspended',
        'UnsuspendAccount' => 'Active',
        'TerminateAccount' => 'Terminated',
    ];

    private static int $hosts = 0;

    protected Connection $db;

    protected CapsuleRepository $repo;

    protected FakeRelicalPlesk $fake;

    protected \DateTimeImmutable $now;

    protected int $serverId = 0;

    protected int $product = 0;

    /** The final charger the hooks, the sweep and the fallback hand ended addons to. */
    protected RecordingFinalCharger $finals;

    /** @var array<int, string> the error UpdateClientAddon answers for an addon, once each */
    protected array $updateFails = [];

    private string $previousZone;

    private int $invoices = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->previousZone = date_default_timezone_get();
        date_default_timezone_set(self::ZONE);
        $this->db = SqliteCapsule::connection();
        Schema::install($this->db);
        $this->repo = new CapsuleRepository($this->db);

        $zar = WhmcsTables::insert($this->db, 'tblcurrencies', ['code' => 'ZAR', 'rate' => '1.00000', 'default' => 1]);
        WhmcsTables::insert($this->db, 'tblclients', ['id' => self::CLIENT, 'currency' => $zar]);
        $this->setting('archive_block_price', '10.00');
        $host = 'sc' . ++self::$hosts . '.scene.example.test';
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
        $fake = $this->fake;
        Factory::$transportFactory = static fn (): HttpTransportInterface => new class ($fake) implements HttpTransportInterface {
            public function __construct(private readonly FakeRelicalPlesk $fake)
            {
            }

            public function post(Credentials $credentials, string $packet): string
            {
                return $this->fake->post($credentials, $packet);
            }
        };
        $this->now = new \DateTimeImmutable('2026-11-06 13:00:00', new \DateTimeZone(self::ZONE));
        Factory::$clock = fn (): \DateTimeImmutable => $this->now;
        $this->finals = new RecordingFinalCharger();
        $finals = $this->finals;
        Factory::$finalChargerFactory = static fn (): FinalChargerInterface => $finals;

        LocalApi::answer('SendAdminEmail', ['result' => 'success']);
        LocalApi::answer('DecryptPassword', ['result' => 'success', 'password' => FakeRelicalPlesk::ADMIN_KEY]);
        LocalApi::answer('UpdateClientAddon', function (array $values): array {
            $id = (int) $values['id'];
            if (isset($this->updateFails[$id])) {
                $message = $this->updateFails[$id];
                unset($this->updateFails[$id]);

                return ['result' => 'error', 'message' => $message];
            }
            $this->db->table('tblhostingaddons')->where('id', $id)->update(['status' => $values['status']]);

            return ['result' => 'success', 'id' => $id];
        });
        $this->loadHooks();
    }

    protected function tearDown(): void
    {
        date_default_timezone_set($this->previousZone);
        parent::tearDown();
    }

    // ---- the scene -----------------------------------------------------

    protected function setting(string $name, string $value): void
    {
        $this->db->table('tbladdonmodules')->where('module', 'relicalbilling')->where('setting', $name)->delete();
        WhmcsTables::insert($this->db, 'tbladdonmodules', ['module' => 'relicalbilling', 'setting' => $name, 'value' => $value]);
    }

    /** A general WHMCS setting (tblconfiguration), as the automation settings page saves it. */
    protected function configuration(string $setting, string $value): void
    {
        $this->db->table('tblconfiguration')->where('setting', $setting)->delete();
        WhmcsTables::insert($this->db, 'tblconfiguration', ['setting' => $setting, 'value' => $value]);
    }

    /** @param array<string, mixed> $values */
    protected function addon(int $id, array $values = []): int
    {
        return WhmcsTables::insert($this->db, 'tblhostingaddons', array_replace([
            'id' => $id, 'hostingid' => self::SERVICE, 'addonid' => $this->product, 'userid' => self::CLIENT,
            'server' => $this->serverId, 'qty' => 1, 'recurring' => '85.00', 'billingcycle' => 'Monthly', 'status' => 'Pending',
            'regdate' => '2026-11-06', 'nextduedate' => '2026-12-06', 'paymentmethod' => 'banktransfer',
        ], $values));
    }

    /** A domain chosen for the addon before its creation (D2.1a): the client page or the administrator. */
    protected function chosen(int $addonId, string $guid, int $domainId, string $name): void
    {
        $this->repo->saveBinding(new BindingRow(
            $addonId, self::SERVICE, self::CLIENT, $this->serverId, 17, 'example.test', $domainId, $name, $guid, null,
            BindingRow::CHOSEN, 'client', '2026-11-06 12:00:00',
        ));
    }

    /**
     * An invoice of the client carrying the addon's line, with its status
     * and due date; returns the invoice id.
     */
    protected function invoice(int $addonId, string $status, string $dueDate, bool $cancelledLine = false): int
    {
        $id = 7000 + ++$this->invoices;
        WhmcsTables::insert($this->db, 'tblinvoices', [
            'id' => $id, 'userid' => self::CLIENT, 'date' => $dueDate, 'duedate' => $dueDate,
            'datepaid' => $status === 'Paid' ? $dueDate . ' 10:00:00' : '0000-00-00 00:00:00',
            'subtotal' => '85.00', 'total' => '85.00', 'status' => $status, 'paymentmethod' => 'banktransfer',
        ]);
        WhmcsTables::insert($this->db, 'tblinvoiceitems', [
            'invoiceid' => $id, 'userid' => self::CLIENT, 'type' => 'Addon', 'relid' => $addonId,
            'description' => 'Email archiving (' . $dueDate . ')', 'amount' => '85.00', 'taxed' => 0, 'duedate' => $dueDate,
            'paymentmethod' => 'banktransfer', 'is_cancelled' => $cancelledLine ? 1 : 0,
        ]);

        return $id;
    }

    /** A Paid invoice of the client: the invoice a recovery fee recorded as paid was paid on. */
    protected function paidInvoice(string $paidAt): int
    {
        $day = substr($paidAt, 0, 10);

        return WhmcsTables::insert($this->db, 'tblinvoices', [
            'userid' => self::CLIENT, 'date' => $day, 'duedate' => $day, 'datepaid' => $paidAt, 'status' => 'Paid',
            'subtotal' => '1320.00', 'total' => '1320.00', 'paymentmethod' => 'banktransfer',
        ]);
    }

    protected function setInvoiceStatus(int $invoiceId, string $status): void
    {
        $this->db->table('tblinvoices')->where('id', $invoiceId)->update(['status' => $status]);
    }

    /**
     * Calls relical_<function> as WHMCS does for the addon and, on
     * "success", sets the addon's status as WHMCS then does.
     */
    protected function call(string $function, int $addonId): string
    {
        $params = $this->addonParams([
            'addonId' => $addonId,
            'serverid' => $this->serverId,
            'serverhostname' => (string) $this->db->table('tblservers')->where('id', $this->serverId)->value('hostname'),
            'serverpassword' => FakeRelicalPlesk::ADMIN_KEY,
        ]);
        $result = ('relical_' . $function)($params);
        self::assertIsString($result);
        if ($result === 'success') {
            $this->setStatus($addonId, self::STATUS_AFTER[$function]);
        }

        return $result;
    }

    /** Addon $id created and Active, archiving example.test (or the domain chosen for it). */
    protected function created(int $id = 201): void
    {
        if ($this->repo->addon($id) === null) {
            $this->addon($id);
        }
        self::assertSame('success', $this->call('CreateAccount', $id));
        self::assertSame('Active', $this->addonStatus($id));
    }

    /** The status set in WHMCS without a module call (by hand, or by WHMCS itself). */
    protected function setStatus(int $addonId, string $status): void
    {
        $this->db->table('tblhostingaddons')->where('id', $addonId)->update(['status' => $status]);
    }

    protected function addonStatus(int $addonId): string
    {
        return (string) $this->db->table('tblhostingaddons')->where('id', $addonId)->value('status');
    }

    /** One WHMCS cron call: AfterCronJob, in a new process (every circuit breaker closed). */
    protected function cron(): void
    {
        $this->newProcess();
        self::assertSame([null], HookRegistry::fire('AfterCronJob', []));
    }

    /** WHMCS's daily automation, ending with DailyCronJob, in a new process. */
    protected function dailyCron(): void
    {
        $this->newProcess();
        HookRegistry::fire('DailyCronJob', []);
    }

    /**
     * An addon hook as WHMCS fires it: id, userid, serviceid, addonid
     * (AddonDeleted carries only id).
     */
    protected function addonHook(string $hook, int $addonId): void
    {
        $vars = $hook === 'AddonDeleted'
            ? ['id' => $addonId]
            : ['id' => $addonId, 'userid' => self::CLIENT, 'serviceid' => self::SERVICE, 'addonid' => $this->product];
        self::assertSame([null], HookRegistry::fire($hook, $vars));
    }

    /** The next WHMCS cron run or page request: a new PHP process, so every circuit breaker is closed. */
    protected function newProcess(): void
    {
        $this->db->table('tblservers')->increment('port');
    }

    protected function later(string $modify): void
    {
        $this->now = $this->now->modify($modify);
    }

    protected function intent(int $addonId): ?IntentRow
    {
        return (new IntentStore($this->db))->get($addonId);
    }

    /** @return array{string, string, bool}|null desired, reason, open */
    protected function intentState(int $addonId): ?array
    {
        $intent = $this->intent($addonId);

        return $intent === null ? null : [$intent->desired, $intent->reason, $intent->isOpen()];
    }

    /** @return list<string> the operations that reached the fake, in order */
    protected function operations(): array
    {
        return array_column($this->fake->calls(), 'operation');
    }

    /** @return list<string> the operations that reached the fake since $before of them */
    protected function operationsSince(int $before): array
    {
        return array_slice($this->operations(), $before);
    }

    /** @return list<string> group:kind of every difference recorded for the addon */
    protected function differences(int $addonId): array
    {
        $out = [];
        foreach ($this->db->table('mod_relical_differences')->where('addon_id', $addonId)->orderBy('id')->get() as $row) {
            $out[] = $row->group . ':' . $row->kind;
        }

        return $out;
    }

    /** @return list<string> the subjects of the administrator mails sent */
    protected function mails(): array
    {
        return array_map(static fn (array $call): string => (string) $call['values']['customsubject'], LocalApi::callsOf('SendAdminEmail'));
    }

    /** @return list<array{int, string}> the addon id and status of every UpdateClientAddon call */
    protected function statusUpdates(): array
    {
        return array_map(
            static fn (array $call): array => [(int) $call['values']['id'], (string) $call['values']['status']],
            LocalApi::callsOf('UpdateClientAddon')
        );
    }

    /** @return array{account_id: string, admin: string, client_off: bool, api: string, api_frozen: bool, since: ?string, last_request: ?string} */
    protected function record(string $guid): array
    {
        return $this->fake->domainRecord($guid) ?? self::fail('the fake holds no domain record for ' . $guid);
    }

    protected function assertNoKeyLeaked(): void
    {
        foreach (ActivityLog::messages() as $line) {
            self::assertStringNotContainsString(FakeRelicalPlesk::ADMIN_KEY, $line);
        }
        foreach (array_keys(ModuleCallLog::entries()) as $index) {
            self::assertStringNotContainsString(FakeRelicalPlesk::ADMIN_KEY, ModuleCallLog::masked($index));
        }
        foreach (LocalApi::callsOf('SendAdminEmail') as $call) {
            self::assertStringNotContainsString(FakeRelicalPlesk::ADMIN_KEY, (string) $call['values']['custommessage']);
        }
    }
}

