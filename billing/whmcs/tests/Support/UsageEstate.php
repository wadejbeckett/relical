<?php

declare(strict_types=1);

namespace Relical\Whmcs\Tests\Support;

use Illuminate\Database\Connection;
use WHMCS\Module\Server\Relical\Api\Credentials;
use WHMCS\Module\Server\Relical\Api\Envelope;
use WHMCS\Module\Server\Relical\Api\Exception\TransportException;
use WHMCS\Module\Server\Relical\Api\HttpTransportInterface;
use WHMCS\Module\Server\Relical\Whmcs\BindingRow;
use WHMCS\Module\Server\Relical\Whmcs\CapsuleRepository;

/**
 * The WHMCS side of the usage reader's tests: Relical server records,
 * Email Archiving addons on hosting services, and their bindings, written
 * as WHMCS and the module write them; and a transport that answers usage
 * per host from a document the test edits (or fails), for cases the
 * behavioural fake does not script (a figure that breaks the contract, an
 * owner it does not know, a time after the read).
 *
 * Every circuit breaker lives for the whole PHP process (one WHMCS cron
 * run), keyed by host and port. newProcess() moves every server record to
 * the next port, so a test that plays several cron runs starts each with
 * closed breakers, as each real run does.
 */
final class UsageEstate implements HttpTransportInterface
{
    public const GUID_EXAMPLE = '6f1c2d3e-4b5a-4c6d-8e7f-9a0b1c2d3e4f';
    public const GUID_SHOP = '0a1b2c3d-4e5f-4a6b-8c7d-9e0f1a2b3c4d';
    public const GUID_TWIN = '4d5e6f7a-8b9c-4d0e-9f1a-2b3c4d5e6f7a';
    public const GUID_UNKNOWN = '7b8c9d0e-1f2a-4b3c-8d4e-5f6a7b8c9d0e';

    private static int $hosts = 0;

    private int $addonProduct = 0;

    /** @var array<string, array<string, mixed>|\Throwable> host => usage document, or the failure */
    private array $answers = [];

    /** @var list<string> the host of every call, in order */
    public array $calls = [];

    public function __construct(private readonly Connection $db)
    {
    }

    /** A host no other test has used, so its breaker is closed. */
    public static function freshHost(): string
    {
        return 'panel' . ++self::$hosts . '.usage.example.test';
    }

    /** A Relical for WHMCS server record; its Password is "enc-<host>". */
    public function server(string $host): int
    {
        return WhmcsTables::insert($this->db, 'tblservers', [
            'name' => 'Relical ' . $host, 'hostname' => $host, 'ipaddress' => '192.0.2.10', 'type' => 'relical',
            'password' => 'enc-' . $host, 'secure' => 'on', 'port' => 8443, 'disabled' => 0,
        ]);
    }

    /** An addon of the archiving addon product on its own hosting service, bound to the domain. */
    public function addon(
        int $serverId,
        string $guid,
        string $domain = 'example.test',
        int $clientId = 301,
        string $state = BindingRow::BOUND,
        ?string $archiveId = null,
    ): int {
        if ($this->addonProduct === 0) {
            $this->addonProduct = WhmcsTables::insert($this->db, 'tbladdons', [
                'name' => 'Email archiving', 'billingcycle' => 'recurring', 'type' => 'other', 'module' => 'relical',
            ]);
        }
        $service = WhmcsTables::insert($this->db, 'tblhosting', [
            'userid' => $clientId, 'packageid' => 3, 'server' => 0, 'domain' => $domain,
            'paymentmethod' => 'banktransfer', 'billingcycle' => 'Monthly', 'nextduedate' => '2026-12-01', 'domainstatus' => 'Active',
        ]);
        $addon = WhmcsTables::insert($this->db, 'tblhostingaddons', [
            'hostingid' => $service, 'addonid' => $this->addonProduct, 'userid' => $clientId, 'server' => $serverId,
            'billingcycle' => 'Monthly', 'status' => 'Active', 'paymentmethod' => 'banktransfer', 'nextduedate' => '2026-12-03',
        ]);
        (new CapsuleRepository($this->db))->saveBinding(new BindingRow(
            $addon,
            $service,
            $clientId,
            $serverId,
            17,
            $domain,
            17,
            $domain,
            $guid,
            $archiveId,
            $state,
        ));

        return $addon;
    }

    /** The next cron run: every server record on the next port, every breaker closed. */
    public function newProcess(): void
    {
        $this->db->table('tblservers')->increment('port');
    }

    /**
     * The contract's sample usage document (fixture usage.json), edited.
     *
     * @param (\Closure(array<string, mixed>): array<string, mixed>)|null $edit
     * @return array<string, mixed>
     */
    public static function document(?\Closure $edit = null): array
    {
        $doc = json_decode((string) file_get_contents(FakeRelicalPlesk::FIXTURES . '/usage.json'), true, 512, JSON_THROW_ON_ERROR);
        if (!is_array($doc)) {
            throw new \LogicException('the usage fixture is not an object');
        }
        /** @var array<string, mixed> $doc */
        return $edit === null ? $doc : $edit($doc);
    }

    /**
     * The sample document with one domain's archive fields replaced.
     *
     * @param array<string, mixed> $archive
     * @param array<string, mixed> $domain
     * @return array<string, mixed>
     */
    public static function withArchive(string $guid, array $archive, array $domain = []): array
    {
        return self::document(static function (array $doc) use ($guid, $archive, $domain): array {
            $found = false;
            foreach ($doc['domains'] as $i => $entry) {
                if ($entry['domain']['guid'] === $guid) {
                    $doc['domains'][$i]['archive'] = array_replace($entry['archive'], $archive);
                    $doc['domains'][$i]['domain'] = array_replace($entry['domain'], $domain);
                    $found = true;
                }
            }
            if (!$found) {
                throw new \LogicException('the sample document has no domain ' . $guid);
            }

            return $doc;
        });
    }

    /** @param array<string, mixed>|\Throwable $answer */
    public function answer(string $host, array|\Throwable $answer): void
    {
        $this->answers[$host] = $answer;
    }

    public function post(Credentials $credentials, string $packet): string
    {
        $host = explode(':', $credentials->serverKey())[0];
        $this->calls[] = $host;
        if (!str_contains($packet, '<usage')) {
            throw new \LogicException('the usage reader sent something other than usage');
        }
        $answer = $this->answers[$host] ?? throw new \LogicException('no usage scripted for ' . $host);
        if ($answer instanceof \Throwable) {
            throw $answer;
        }

        return Envelope::response('usage', json_encode(['ok' => true] + $answer, JSON_THROW_ON_ERROR));
    }

    public static function unreachable(string $host): TransportException
    {
        return new TransportException('Plesk at ' . $host . ' could not be reached: timed out');
    }
}
