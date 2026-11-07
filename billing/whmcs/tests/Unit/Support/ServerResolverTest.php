<?php

declare(strict_types=1);

namespace Relical\Whmcs\Tests\Unit\Support;

use Illuminate\Database\Connection;
use PHPUnit\Framework\TestCase;
use Relical\Whmcs\Tests\Stubs\LocalApi;
use Relical\Whmcs\Tests\Support\SqliteCapsule;
use Relical\Whmcs\Tests\Support\WhmcsTables;
use WHMCS\Module\Server\Relical\Support\ResolvedServer;
use WHMCS\Module\Server\Relical\Support\ServerResolutionException;
use WHMCS\Module\Server\Relical\Support\ServerResolver;
use WHMCS\Module\Server\Relical\Whmcs\CapsuleRepository;
use WHMCS\Module\Server\Relical\Whmcs\Schema;

/**
 * Plan D5 "Which server record": the addon's own Relical server, else the
 * one Relical server record whose host name is the parent service's
 * server's, else a refusal naming the host. The Plesk module's own record
 * is only ever read for its host name: its password is never used.
 */
final class ServerResolverTest extends TestCase
{
    private const PIN = 'aa00000000000000000000000000000000000000000000000000000000000001';

    private Connection $db;

    /** @var list<string> what the decrypter was given */
    private array $decrypted = [];

    protected function setUp(): void
    {
        LocalApi::reset();
        $this->db = SqliteCapsule::connection();
        Schema::install($this->db);
    }

    protected function tearDown(): void
    {
        LocalApi::reset();
    }

    /** @param array<string, string> $pins */
    private function resolver(array $pins = []): ServerResolver
    {
        return new ServerResolver(new CapsuleRepository($this->db), $pins, function (string $encrypted): string {
            $this->decrypted[] = $encrypted;
            return 'key-of-' . $encrypted;
        });
    }

    /** @param array<string, mixed> $values */
    private function server(array $values): int
    {
        return WhmcsTables::insert($this->db, 'tblservers', array_replace([
            'name' => 'Relical', 'hostname' => 'panel.example.test', 'ipaddress' => '192.0.2.10',
            'type' => 'relical', 'password' => 'enc-relical', 'secure' => 'on', 'port' => 8443, 'disabled' => 0,
        ], $values));
    }

    private function pleskServer(string $host = 'panel.example.test'): int
    {
        return $this->server(['name' => 'Plesk', 'hostname' => $host, 'type' => 'plesk', 'username' => 'reseller', 'password' => 'enc-plesk']);
    }

    private function addon(int $addonServer, int $parentServer): int
    {
        $service = WhmcsTables::insert($this->db, 'tblhosting', [
            'userid' => 301, 'packageid' => 3, 'server' => $parentServer, 'domain' => 'example.test',
            'paymentmethod' => 'banktransfer', 'billingcycle' => 'Monthly', 'nextduedate' => '2026-12-01', 'domainstatus' => 'Active',
        ]);
        return WhmcsTables::insert($this->db, 'tblhostingaddons', [
            'hostingid' => $service, 'addonid' => 7, 'userid' => 301, 'server' => $addonServer,
            'billingcycle' => 'Monthly', 'status' => 'Active', 'paymentmethod' => 'banktransfer',
        ]);
    }

    private static function refusal(\Closure $resolve): string
    {
        try {
            $resolve();
        } catch (ServerResolutionException $e) {
            return $e->getMessage();
        }
        self::fail('the resolver guessed a server instead of refusing');
    }

    public function testParametersPresentUseTheKeyWhmcsDecrypted(): void
    {
        $plesk = $this->pleskServer();
        $relical = $this->server([]);
        $addon = $this->addon($relical, $plesk);

        $server = $this->resolver()->forAddonCall([
            'addonId' => $addon, 'serverid' => $relical, 'serverhostname' => 'panel.example.test',
            'serverpassword' => 'example-admin-key',
        ]);

        self::assertSame($relical, $server->serverId);
        self::assertSame(ResolvedServer::FROM_PARAMS, $server->source);
        self::assertSame('KEY: example-admin-key', $server->credentials->keyHeader());
        self::assertSame('panel.example.test:8443', $server->credentials->serverKey());
        self::assertSame([], $this->decrypted);
    }

    public function testMissingParametersReadTheAddonsServerAndDecryptItsPassword(): void
    {
        // The forum case: a module call for an addon without server* values.
        $plesk = $this->pleskServer();
        $relical = $this->server(['port' => 8444]);
        $addon = $this->addon($relical, $plesk);

        $server = $this->resolver()->forAddonCall(['addonId' => $addon, 'serverid' => 0, 'serverpassword' => '']);

        self::assertSame($relical, $server->serverId);
        self::assertSame(ResolvedServer::FROM_ADDON_SERVER, $server->source);
        self::assertSame(['enc-relical'], $this->decrypted);
        self::assertSame('KEY: key-of-enc-relical', $server->credentials->keyHeader());
        self::assertSame('panel.example.test:8444', $server->credentials->serverKey());
    }

    public function testAnAddonWithoutAServerUsesTheRelicalRecordOfItsServicesHost(): void
    {
        $plesk = $this->pleskServer('Panel.Example.Test');
        $this->server(['hostname' => 'other.example.test', 'password' => 'enc-other']);
        $relical = $this->server([]);
        $addon = $this->addon(0, $plesk);

        $server = $this->resolver()->forAddon($addon);

        self::assertSame($relical, $server->serverId);
        self::assertSame(ResolvedServer::FROM_HOST, $server->source);
        self::assertSame(['enc-relical'], $this->decrypted);
    }

    public function testThePleskModulesRecordIsNeverUsedEvenWhenWhmcsPassesIt(): void
    {
        // WHMCS hands over the Plesk record's values (server type plesk):
        // its decrypted password must not become the key.
        $plesk = $this->pleskServer();
        $relical = $this->server([]);
        $addon = $this->addon($plesk, $plesk);

        $server = $this->resolver()->forAddonCall([
            'addonId' => $addon, 'serverid' => $plesk, 'serverhostname' => 'panel.example.test',
            'serverpassword' => 'plesk-reseller-password',
        ]);

        self::assertSame($relical, $server->serverId);
        self::assertSame(ResolvedServer::FROM_HOST, $server->source);
        self::assertSame('KEY: key-of-enc-relical', $server->credentials->keyHeader());
        self::assertNotContains('enc-plesk', $this->decrypted);
    }

    public function testNoRelicalServerForTheHostIsRefusedNamingTheHost(): void
    {
        $plesk = $this->pleskServer();
        $this->server(['hostname' => 'other.example.test']);
        $addon = $this->addon(0, $plesk);

        self::assertSame(
            'No Relical for WHMCS server record for panel.example.test',
            self::refusal(fn () => $this->resolver()->forAddon($addon))
        );
        self::assertSame([], $this->decrypted);
    }

    public function testTwoCandidatesAreRefusedRatherThanOneBeingPicked(): void
    {
        $plesk = $this->pleskServer();
        $first = $this->server([]);
        $second = $this->server(['name' => 'Relical copy', 'hostname' => 'PANEL.example.test']);
        $addon = $this->addon(0, $plesk);

        $message = self::refusal(fn () => $this->resolver()->forAddon($addon));

        self::assertStringContainsString('More than one Relical for WHMCS server record for panel.example.test', $message);
        self::assertStringContainsString('#' . $first, $message);
        self::assertStringContainsString('#' . $second, $message);
        self::assertSame([], $this->decrypted);
    }

    public function testADisabledCandidateIsNotUsed(): void
    {
        $plesk = $this->pleskServer();
        $disabled = $this->server(['disabled' => 1]);
        $addon = $this->addon(0, $plesk);

        $message = self::refusal(fn () => $this->resolver()->forAddon($addon));

        self::assertStringContainsString('#' . $disabled, $message);
        self::assertStringContainsString('disabled', $message);
        self::assertSame([], $this->decrypted);
    }

    public function testADisabledCandidateDoesNotMakeTheEnabledOneAmbiguous(): void
    {
        $plesk = $this->pleskServer();
        $this->server(['disabled' => 1, 'password' => 'enc-old']);
        $enabled = $this->server([]);
        $addon = $this->addon(0, $plesk);

        self::assertSame($enabled, $this->resolver()->forAddon($addon)->serverId);
        self::assertSame(['enc-relical'], $this->decrypted);
    }

    public function testTheAddonsOwnServerIsUsedEvenWhenDisabledForNewAccounts(): void
    {
        $plesk = $this->pleskServer();
        $relical = $this->server(['disabled' => 1]);
        $addon = $this->addon($relical, $plesk);

        self::assertSame($relical, $this->resolver()->forAddon($addon)->serverId);
    }

    public function testAnUnknownAddonAndAMissingServiceAreRefused(): void
    {
        self::assertSame('Addon #999 does not exist in WHMCS.', self::refusal(fn () => $this->resolver()->forAddon(999)));
        self::assertSame('The module call carries no addon id.', self::refusal(fn () => $this->resolver()->forAddonCall(['serverid' => 0])));

        $addon = WhmcsTables::insert($this->db, 'tblhostingaddons', ['hostingid' => 55, 'addonid' => 7, 'userid' => 301, 'server' => 0, 'status' => 'Active']);
        self::assertSame(
            'The hosting service #55 of addon #' . $addon . ' does not exist in WHMCS.',
            self::refusal(fn () => $this->resolver()->forAddon($addon))
        );
    }

    public function testAServiceWithoutAnAddonUsesTheRelicalRecordOfItsHost(): void
    {
        $plesk = $this->pleskServer('Panel.Example.Test');
        $relical = $this->server([]);
        $repo = new CapsuleRepository($this->db);
        $service = $repo->service((int) $repo->addon($this->addon(0, $plesk))?->serviceId);
        self::assertNotNull($service);

        $server = $this->resolver()->forService($service);

        self::assertSame($relical, $server->serverId);
        self::assertSame(ResolvedServer::FROM_HOST, $server->source);

        $bare = $repo->service((int) $repo->addon($this->addon(0, 0))?->serviceId);
        self::assertNotNull($bare);
        self::assertSame(
            sprintf('The hosting service #%d has no server with a host name, so its Relical for WHMCS server record cannot be found.', $bare->id),
            self::refusal(fn () => $this->resolver()->forService($bare)),
        );
    }

    public function testAServiceWithoutAServerIsRefused(): void
    {
        $this->server([]);
        $addon = $this->addon(0, 0);

        $message = self::refusal(fn () => $this->resolver()->forAddon($addon));

        self::assertStringContainsString('has no server', $message);
        self::assertSame([], $this->decrypted);
    }

    public function testAnEmptyPasswordFieldIsExplained(): void
    {
        $plesk = $this->pleskServer();
        $relical = $this->server([]);
        $addon = $this->addon($relical, $plesk);
        $resolver = new ServerResolver(new CapsuleRepository($this->db), [], static fn (string $encrypted): string => '');

        self::assertSame(
            'The Relical for WHMCS server record #' . $relical . ' (Relical) has no Plesk secret key in its Password field.',
            self::refusal(static fn () => $resolver->forAddon($addon))
        );
    }

    public function testTheCertificatePinOfTheHostIsApplied(): void
    {
        $relical = $this->server([]);

        $server = $this->resolver(['panel.example.test' => self::PIN, 'other.example.test' => str_repeat('b', 64)])->forServer($relical);

        self::assertSame(self::PIN, $server->credentials->pin());
        self::assertNull($this->resolver()->forServer($relical)->credentials->pin());
    }

    public function testARecordWithoutHostNameUsesItsAddressAndTheDefaultPort(): void
    {
        $relical = $this->server(['hostname' => '', 'port' => null]);

        self::assertSame('192.0.2.10:8443', $this->resolver()->forServer($relical)->credentials->serverKey());
    }

    public function testForServerRefusesARecordOfAnotherModule(): void
    {
        $plesk = $this->pleskServer();

        self::assertSame(
            'Server record #' . $plesk . ' is not a Relical for WHMCS server record.',
            self::refusal(fn () => $this->resolver()->forServer($plesk))
        );
        self::assertSame([], $this->decrypted);
    }

    public function testTheDefaultDecrypterAsksWhmcsDecryptPassword(): void
    {
        LocalApi::answer('DecryptPassword', static fn (array $values): array => ['result' => 'success', 'password' => 'opened-' . $values['password2']]);
        $relical = $this->server([]);
        $resolver = new ServerResolver(new CapsuleRepository($this->db), []);

        $server = $resolver->forServer($relical);

        self::assertSame('KEY: opened-enc-relical', $server->credentials->keyHeader());
        self::assertSame([['command' => 'DecryptPassword', 'values' => ['password2' => 'enc-relical'], 'admin' => '']], LocalApi::calls());
    }

    public function testAFailedDecryptionIsRefusedAndNeverGuessed(): void
    {
        LocalApi::answer('DecryptPassword', ['result' => 'error', 'message' => 'Invalid input']);
        $relical = $this->server([]);
        $resolver = new ServerResolver(new CapsuleRepository($this->db), []);

        self::assertSame(
            'WHMCS could not decrypt the Password field of server record #' . $relical . ': Invalid input',
            self::refusal(static fn () => $resolver->forServer($relical))
        );
    }

    public function testAnUnusableHostIsRefusedWithTheRecordNamed(): void
    {
        $relical = $this->server(['hostname' => 'https://panel.example.test/']);

        $message = self::refusal(fn () => $this->resolver()->forServer($relical));

        self::assertStringStartsWith('The Relical for WHMCS server record #' . $relical . ' (Relical) cannot be used: ', $message);
        self::assertStringNotContainsString('key-of-', $message);
    }
}
