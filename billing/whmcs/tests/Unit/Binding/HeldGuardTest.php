<?php

declare(strict_types=1);

namespace Relical\Whmcs\Tests\Unit\Binding;

use Relical\Whmcs\Tests\Support\FakeRelicalPlesk;
use Relical\Whmcs\Tests\Support\InterleavingTransport;
use WHMCS\Module\Server\Relical\Api\ControlClient;
use WHMCS\Module\Server\Relical\Api\Credentials;
use WHMCS\Module\Server\Relical\Api\Envelope;
use WHMCS\Module\Server\Relical\Api\Exception\TransportException;
use WHMCS\Module\Server\Relical\Api\HttpTransportInterface;
use WHMCS\Module\Server\Relical\Api\Result\Usage;
use WHMCS\Module\Server\Relical\Binding\Binding;
use WHMCS\Module\Server\Relical\Binding\BindingRefusedException;
use WHMCS\Module\Server\Relical\Binding\HeldArchiveException;
use WHMCS\Module\Server\Relical\Binding\HeldGuard;
use WHMCS\Module\Server\Relical\Binding\Resolver;
use WHMCS\Module\Server\Relical\Whmcs\BindingRow;

/**
 * The held-archive guard (plan D2.2): archive-enable resumes a held archive
 * of the same GUID, so it is sent only when no archive is held for the
 * domain or a paid recovery for it is there for this addon, and that
 * recovery opens the guard once.
 */
final class HeldGuardTest extends BindingTestCase
{
    /** The archive of shop.example.test, held since the core run of 15:00. */
    private string $held = '';

    private function guard(): HeldGuard
    {
        return new HeldGuard($this->repo, $this->binding(), $this->clock());
    }

    /**
     * shop.example.test was archived by addon 201, which was terminated:
     * the core holds its archive. Addon 202 has chosen the domain again.
     */
    private function heldScene(): BindingRow
    {
        $client = $this->client();
        $first = $this->saved(201, self::SHOP, 23, 'shop.example.test', BindingRow::CHOSEN);
        $this->guard()->enable($client, $first);
        $this->fake->coreRun('2026-11-06T14:00:00Z');
        $client->archiveEnd(Binding::target($first), 201);
        $this->fake->coreRun('2026-11-06T15:00:00Z');
        $this->repo->saveBinding($first->with(['state' => BindingRow::ENDED]));
        $held = $client->usage()->heldForGuid(self::SHOP);
        self::assertCount(1, $held);
        $this->held = $held[0]->archiveId;
        $this->now = '2026-11-06 16:00:00';
        $this->fake->setNow('2026-11-06T16:00:00Z');

        return $this->saved(202, self::SHOP, 23, 'shop.example.test', BindingRow::CHOSEN);
    }

    private function recovery(int $clientId = 301, ?int $pendingAddon = null, ?string $paidAt = '2026-11-06 15:30:00', ?string $usedAt = null): int
    {
        return (int) $this->db->table('mod_relical_recoveries')->insertGetId([
            'archive_id' => $this->held, 'domain_guid' => self::SHOP, 'domain_name' => 'shop.example.test', 'client_id' => $clientId,
            'pending_addon_id' => $pendingAddon, 'amount_cents' => 132000, 'currency_code' => 'ZAR', 'raised_by' => 'admin',
            'raised_at' => '2026-11-06 15:20:00', 'paid_at' => $paidAt, 'used_at' => $usedAt,
        ]);
    }

    private function closed(ControlClient $client, BindingRow $binding, ?Usage $usage = null): HeldArchiveException
    {
        $before = count($this->fake->calls());
        try {
            $this->guard()->enable($client, $binding, $usage);
        } catch (HeldArchiveException $closed) {
            $sent = array_column(array_slice($this->fake->calls(), $before), 'operation');
            self::assertNotContains('archive-enable', $sent, 'archive-enable was sent with the guard closed');
            return $closed;
        }
        self::fail('the guard was open');
    }

    public function testADomainWithoutAHeldArchiveIsSwitchedOnAndBound(): void
    {
        $chosen = $this->saved(201, self::SHOP, 23, 'shop.example.test', BindingRow::CHOSEN);
        $answer = $this->guard()->enable($this->client(), $chosen);
        self::assertSame(['archive-get', 'archive-enable'], $this->operations());
        self::assertTrue($answer->status->on);
        self::assertSame([BindingRow::BOUND, self::NOW], [$answer->binding->state, $answer->binding->boundAt]);
        self::assertSame(BindingRow::BOUND, $this->repo->binding(201)?->state);
        self::assertSame([], $this->guard()->closedBy($this->client(), $answer->binding));
    }

    public function testAHeldArchiveWithoutAPaidRecoveryClosesTheGuard(): void
    {
        $client = $this->client();
        $binding = $this->heldScene();
        self::assertSame([$this->held], $this->guard()->closedBy($client, $binding));
        $closed = $this->closed($client, $binding);
        self::assertSame([$this->held], $closed->archiveIds);
        self::assertSame('A held archive exists for shop.example.test: raise the recovery fee (Addons > Relical for WHMCS > Pending)', $closed->getMessage());
        self::assertSame(BindingRow::CHOSEN, $this->repo->binding(202)?->state);
    }

    public function testAnUnpaidRecoveryKeepsTheGuardClosed(): void
    {
        $binding = $this->heldScene();
        $this->recovery(301, null, null);
        $this->closed($this->client(), $binding);
    }

    public function testARecoveryOfAnotherClientOrForAnotherAddonKeepsTheGuardClosed(): void
    {
        $binding = $this->heldScene();
        $this->recovery(302);
        $this->recovery(301, 205);
        $this->closed($this->client(), $binding);
        self::assertSame(2, $this->db->table('mod_relical_recoveries')->whereNull('used_at')->count());
    }

    public function testAPaidUnusedRecoveryOpensTheGuardAndIsUsed(): void
    {
        $client = $this->client();
        $binding = $this->heldScene();
        $recovery = $this->recovery();

        $answer = $this->guard()->enable($client, $binding);
        self::assertSame('archive-enable', $this->operations()[count($this->operations()) - 1]);
        self::assertSame(BindingRow::BOUND, $answer->binding->state);
        $row = $this->db->table('mod_relical_recoveries')->where('id', $recovery)->first();
        self::assertNotNull($row);
        self::assertSame(['2026-11-06 16:00:00', 202], [$row->used_at, (int) $row->pending_addon_id]);

        // The core resumes the held archive at its next run.
        $this->fake->coreRun('2026-11-06T17:00:00Z');
        self::assertSame([], $client->usage()->heldForGuid(self::SHOP));
        self::assertSame($this->held, $client->usage()->domainByGuid(self::SHOP)?->archiveId);
    }

    public function testARecoveryRaisedForThisPendingAddonOpensTheGuard(): void
    {
        $binding = $this->heldScene();
        $this->recovery(301, 202);
        self::assertSame(BindingRow::BOUND, $this->guard()->enable($this->client(), $binding)->binding->state);
    }

    public function testARecoveryUsedByAnotherAddonCannotOpenTheGuardAgain(): void
    {
        // A second route: another addon of the same client on the same held archive.
        $binding = $this->heldScene();
        $this->recovery(301, 207, '2026-11-06 15:30:00', '2026-11-06 15:40:00');
        $this->closed($this->client(), $binding);
    }

    public function testTheSameAddonMayRepeatACreateThatFailedAfterTakingTheRecovery(): void
    {
        $binding = $this->heldScene();
        $recovery = $this->recovery();
        // The archive-get goes through; the archive-enable after it times out.
        $failing = $this->client(new class ($this->fake) implements HttpTransportInterface {
            public function __construct(private readonly FakeRelicalPlesk $fake)
            {
            }

            public function post(Credentials $credentials, string $packet): string
            {
                if (str_contains($packet, 'archive-enable')) {
                    throw new TransportException('timed out');
                }
                return $this->fake->post($credentials, $packet);
            }
        });
        try {
            $this->guard()->enable($failing, $binding);
            self::fail('the timeout was not passed on');
        } catch (TransportException) {
        }
        self::assertNotNull($this->db->table('mod_relical_recoveries')->where('id', $recovery)->value('used_at'));
        self::assertSame(BindingRow::CHOSEN, $this->repo->binding(202)?->state);

        $this->now = '2026-11-06 16:30:00';
        $answer = $this->guard()->enable($this->client(), $binding);
        self::assertSame(BindingRow::BOUND, $answer->binding->state);
        self::assertSame('2026-11-06 16:00:00', $this->db->table('mod_relical_recoveries')->where('id', $recovery)->value('used_at'));
    }

    public function testARecoveryUsedForAnEarlierHoldDoesNotOpenALaterOne(): void
    {
        $client = $this->client();
        $binding = $this->heldScene();
        $this->recovery();
        $bound = $this->guard()->enable($client, $binding)->binding;
        $this->fake->coreRun('2026-11-06T17:00:00Z');

        // Addon 202 is terminated and the archive held again; the same addon is created again.
        $client->archiveEnd(Binding::target($bound), 202);
        $this->fake->coreRun('2026-11-08T03:00:00Z');
        $this->now = '2026-11-09 10:00:00';
        $this->closed($client, $bound);
    }

    public function testAHoldInTheUsageDocumentClosesTheGuard(): void
    {
        // Plesk's archive-get names no hold for shop.example.test, but the
        // usage document the caller read does.
        $elsewhere = new FakeRelicalPlesk();
        $elsewhere->addAccount('5', 'cust1');
        $elsewhere->addSubscription('17', 'example.test', '5', self::MAIN);
        $elsewhere->addDomain('17', '23', 'shop.example.test', self::SHOP);
        $other = $this->client($elsewhere);
        $earlier = $this->saved(209, self::SHOP, 23, 'shop.example.test', BindingRow::CHOSEN);
        $other->archiveEnable(Binding::target($earlier), 209);
        $elsewhere->coreRun('2026-11-06T14:00:00Z');
        $other->archiveEnd(Binding::target($earlier), 209);
        $elsewhere->coreRun('2026-11-06T15:00:00Z');
        $usage = $other->usage();
        $this->repo->saveBinding($earlier->with(['state' => BindingRow::ENDED]));

        $binding = $this->saved(202, self::SHOP, 23, 'shop.example.test', BindingRow::CHOSEN);
        $closed = $this->closed($this->client(), $binding, $usage);
        self::assertSame([$usage->heldForGuid(self::SHOP)[0]->archiveId], $closed->archiveIds);
        self::assertSame([], $this->guard()->closedBy($this->client(), $binding));
    }

    public function testACoreStateHeldAloneClosesTheGuard(): void
    {
        // archive-get says the core holds the domain's archive while its
        // held_archive is not filled in (the usage document not yet written).
        $binding = $this->heldScene();
        $client = $this->client(new class ($this->fake) implements HttpTransportInterface {
            public function __construct(private readonly FakeRelicalPlesk $fake)
            {
            }

            public function post(Credentials $credentials, string $packet): string
            {
                $body = $this->fake->post($credentials, $packet);
                if (!str_contains($packet, 'archive-get')) {
                    return $body;
                }
                $answer = json_decode(Envelope::parseResponseJson($body, 'archive-get'), true, 512, JSON_THROW_ON_ERROR);
                if (!is_array($answer) || !is_array($answer['archive'] ?? null) || ($answer['archive']['core_state'] ?? null) !== 'held') {
                    throw new \LogicException('the scene has no held archive');
                }
                $answer['held_archive'] = null;
                return Envelope::response('archive-get', json_encode($answer, JSON_THROW_ON_ERROR));
            }
        });
        self::assertSame([$this->held], $this->closed($client, $binding)->archiveIds);
        $this->recovery();
        self::assertSame(BindingRow::BOUND, $this->guard()->enable($client, $binding)->binding->state);
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('coreStatesBesideAHold')]
    public function testAHeldArchiveNamedOnlyInHeldArchiveClosesTheGuard(?string $coreState): void
    {
        // archive-get names the hold in held_archive alone: the domain record
        // was created again with the same GUID while the old archive is held,
        // and the core says nothing (or something else) about the domain.
        $binding = $this->heldScene();
        $client = $this->client(new class ($this->fake, $coreState) implements HttpTransportInterface {
            public function __construct(private readonly FakeRelicalPlesk $fake, private readonly ?string $coreState)
            {
            }

            public function post(Credentials $credentials, string $packet): string
            {
                $body = $this->fake->post($credentials, $packet);
                if (!str_contains($packet, 'archive-get')) {
                    return $body;
                }
                $answer = json_decode(Envelope::parseResponseJson($body, 'archive-get'), true, 512, JSON_THROW_ON_ERROR);
                if (!is_array($answer) || !is_array($answer['held_archive'] ?? null) || !is_array($answer['archive'] ?? null)) {
                    throw new \LogicException('the scene has no held archive');
                }
                $answer['archive']['core_state'] = $this->coreState;
                $answer['archive']['core_state_at'] = $this->coreState === null ? null : '2026-11-06T15:30:00Z';
                $answer['archive']['archive_id'] = null;
                $answer['archive']['held_since'] = null;
                return Envelope::response('archive-get', json_encode($answer, JSON_THROW_ON_ERROR));
            }
        });
        self::assertSame([$this->held], $this->guard()->closedBy($client, $binding));
        self::assertSame([$this->held], $this->closed($client, $binding)->archiveIds);
        self::assertSame(BindingRow::CHOSEN, $this->repo->binding(202)?->state);
    }

    /** @return array<string, array{?string}> */
    public static function coreStatesBesideAHold(): array
    {
        return ['no core state' => [null], 'core state active' => ['active']];
    }

    public function testABindingChangedWhileArchivingIsSwitchedOnIsNotOverwritten(): void
    {
        // While the converger switches archiving on for shop.example.test,
        // the client page chooses example.test for the same addon.
        $chosen = $this->saved(201, self::SHOP, 23, 'shop.example.test', BindingRow::CHOSEN);
        $resolver = new Resolver($this->repo, $this->clock());
        $page = $this->client();
        $transport = new InterleavingTransport($this->fake, 'archive-enable', function () use ($resolver, $page): void {
            $resolver->choose($page, $this->addon(201), $this->service(), 1, 'example.test', 'client');
        });
        try {
            $this->guard()->enable($this->client($transport), $chosen);
            self::fail('the changed binding was overwritten');
        } catch (BindingRefusedException $changed) {
            self::assertSame(BindingRefusedException::CHANGED, $changed->reason);
        }
        self::assertTrue($transport->ran());
        $saved = $this->repo->binding(201);
        self::assertSame([BindingRow::CHOSEN, self::MAIN], [$saved?->state, $saved?->domainGuid]);
        self::assertSame(201, $this->repo->guidHolder(self::MAIN));
        self::assertNull($this->repo->guidHolder(self::SHOP));
        // The administrator is told that shop.example.test is archived without a binding.
        self::assertSame(['changed'], $this->differenceKinds());
        self::assertSame(Binding::GROUP_DOMAINS, $this->differences->recorded[0]['group']);
        self::assertStringContainsString('shop.example.test', $this->differences->recorded[0]['detail']);
    }

    public function testTwoCreatesOfOneAddonBothBindIt(): void
    {
        $chosen = $this->saved(201, self::SHOP, 23, 'shop.example.test', BindingRow::CHOSEN);
        $other = $this->client();
        $transport = new InterleavingTransport($this->fake, 'archive-enable', function () use ($other, $chosen): void {
            $this->guard()->enable($other, $chosen);
        });
        $answer = $this->guard()->enable($this->client($transport), $chosen);
        self::assertTrue($transport->ran());
        self::assertSame([BindingRow::BOUND, self::SHOP], [$answer->binding->state, $answer->binding->domainGuid]);
        self::assertSame(BindingRow::BOUND, $this->repo->binding(201)?->state);
        self::assertSame([], $this->differenceKinds());
    }

    public function testOnlyTheGuardSwitchesArchivingOn(): void
    {
        // A second route to archive-enable would bypass the guard: the
        // module's library calls it in HeldGuard alone.
        $lib = dirname(__DIR__, 3) . '/modules';
        $callers = [];
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($lib, \FilesystemIterator::SKIP_DOTS));
        foreach ($files as $file) {
            if ($file instanceof \SplFileInfo && $file->getExtension() === 'php'
                && preg_match('/->archiveEnable\s*\(/', (string) file_get_contents($file->getPathname())) === 1) {
                $callers[] = substr($file->getPathname(), strlen($lib) + 1);
            }
        }
        self::assertSame(['servers/relical/lib/Binding/HeldGuard.php'], $callers);
    }
}
