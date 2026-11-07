<?php

declare(strict_types=1);

namespace Relical\Whmcs\Tests\Unit\Whmcs;

use Illuminate\Database\Connection;
use Illuminate\Database\QueryException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Relical\Whmcs\Tests\Support\SqliteCapsule;
use Relical\Whmcs\Tests\Support\WhmcsTables;
use WHMCS\Module\Server\Relical\Whmcs\BindingRow;
use WHMCS\Module\Server\Relical\Whmcs\CapsuleRepository;
use WHMCS\Module\Server\Relical\Whmcs\GuidTakenException;
use WHMCS\Module\Server\Relical\Whmcs\Schema;

final class CapsuleRepositoryTest extends TestCase
{
    private const GUID_A = '00000000-0000-4000-8000-00000000000a';
    private const GUID_B = '00000000-0000-4000-8000-00000000000b';

    private Connection $db;
    private CapsuleRepository $repo;

    protected function setUp(): void
    {
        $this->db = SqliteCapsule::connection();
        Schema::install($this->db);
        $this->repo = new CapsuleRepository($this->db, static fn (): \DateTimeImmutable => new \DateTimeImmutable('2026-11-03 10:00:00'));
    }

    // ---- bindings and the GUID lock (plan D2.7) ----

    public function testABindingIsSavedWithItsLock(): void
    {
        $this->repo->saveBinding($this->binding(201, self::GUID_A, BindingRow::BOUND));
        $saved = $this->repo->binding(201);
        self::assertNotNull($saved);
        self::assertSame([201, 101, 301, 1, 5001, 'example.test', 6001, 'example.test', self::GUID_A, null, 'bound', 'admin', '2026-11-03 09:00:00', '2026-11-03 09:30:00', '2026-11-03 10:00:00'], [
            $saved->addonId, $saved->serviceId, $saved->clientId, $saved->serverId, $saved->subscriptionId,
            $saved->subscriptionName, $saved->domainId, $saved->domainName, $saved->domainGuid, $saved->archiveId,
            $saved->state, $saved->chosenBy, $saved->chosenAt, $saved->boundAt, $saved->updatedAt,
        ]);
        self::assertSame(201, $this->repo->guidHolder(self::GUID_A));
        self::assertSame('2026-11-03 10:00:00', $this->db->table('mod_relical_guid_locks')->value('taken_at'));
        self::assertNull($this->repo->binding(202));
    }

    public function testASecondLiveBindingForOneGuidIsRefused(): void
    {
        $this->repo->saveBinding($this->binding(201, self::GUID_A, BindingRow::BOUND));
        try {
            $this->repo->saveBinding($this->binding(202, self::GUID_A, BindingRow::CHOSEN));
            self::fail('a second live binding for one GUID was saved');
        } catch (GuidTakenException $e) {
            self::assertSame(self::GUID_A, $e->guid);
            self::assertSame(201, $e->holder);
        }
        self::assertNull($this->repo->binding(202));
        self::assertSame(201, $this->repo->guidHolder(self::GUID_A));
        self::assertSame(1, $this->db->table('mod_relical_guid_locks')->count());
    }

    public function testALockTakenMeanwhileByAnotherAddonIsRefused(): void
    {
        // Another process inserts the lock between this process's check and
        // its insert: the key itself refuses the second holder.
        $this->db->statement("CREATE TRIGGER race BEFORE INSERT ON mod_relical_guid_locks WHEN NEW.addon_id = 202 BEGIN INSERT INTO mod_relical_guid_locks (domain_guid, addon_id, taken_at) VALUES (NEW.domain_guid, 999, '2026-11-03 10:00:00'); END");
        try {
            $this->repo->saveBinding($this->binding(202, self::GUID_A, BindingRow::CHOSEN));
            self::fail('the lock was taken twice');
        } catch (GuidTakenException $e) {
            self::assertSame(self::GUID_A, $e->guid);
        }
        self::assertNull($this->repo->binding(202));
    }

    /**
     * @return array<string, array{string, bool}>
     */
    public static function states(): array
    {
        return [
            'chosen' => [BindingRow::CHOSEN, true],
            'bound' => [BindingRow::BOUND, true],
            'moved-away' => [BindingRow::MOVED_AWAY, true],
            'not-found' => [BindingRow::NOT_FOUND, true],
            'ended' => [BindingRow::ENDED, false],
            'released' => [BindingRow::RELEASED, false],
        ];
    }

    #[DataProvider('states')]
    public function testALockExistsExactlyWhileTheBindingIsLive(string $state, bool $live): void
    {
        $this->repo->saveBinding($this->binding(201, self::GUID_A, BindingRow::BOUND));
        $this->repo->saveBinding($this->binding(201, self::GUID_A, $state));
        self::assertSame($live, BindingRow::isLive($state));
        self::assertSame($live ? 201 : null, $this->repo->guidHolder(self::GUID_A));
        self::assertSame($state, $this->repo->binding(201)?->state);
    }

    public function testAReleasedBindingFreesItsGuid(): void
    {
        $this->repo->saveBinding($this->binding(201, self::GUID_A, BindingRow::CHOSEN));
        $this->repo->saveBinding($this->binding(201, self::GUID_A, BindingRow::RELEASED));
        self::assertNull($this->repo->guidHolder(self::GUID_A));
        $this->repo->saveBinding($this->binding(202, self::GUID_A, BindingRow::CHOSEN));
        self::assertSame(202, $this->repo->guidHolder(self::GUID_A));
        self::assertSame(BindingRow::RELEASED, $this->repo->binding(201)?->state);
    }

    public function testSavingAgainKeepsTheLock(): void
    {
        $this->repo->saveBinding($this->binding(201, self::GUID_A, BindingRow::CHOSEN));
        $later = new CapsuleRepository($this->db, static fn (): \DateTimeImmutable => new \DateTimeImmutable('2026-11-04 08:00:00'));
        $later->saveBinding($this->binding(201, self::GUID_A, BindingRow::BOUND));
        self::assertSame('2026-11-03 10:00:00', $this->db->table('mod_relical_guid_locks')->value('taken_at'));
        self::assertSame('2026-11-04 08:00:00', $this->repo->binding(201)?->updatedAt);
        self::assertSame(1, $this->db->table('mod_relical_bindings')->count());
    }

    public function testABindingThatChangesItsGuidMovesItsLock(): void
    {
        $this->repo->saveBinding($this->binding(201, self::GUID_A, BindingRow::CHOSEN));
        $this->repo->saveBinding($this->binding(201, self::GUID_B, BindingRow::CHOSEN));
        self::assertNull($this->repo->guidHolder(self::GUID_A));
        self::assertSame(201, $this->repo->guidHolder(self::GUID_B));
        $this->repo->saveBinding($this->binding(202, self::GUID_A, BindingRow::CHOSEN));
        self::assertSame(202, $this->repo->guidHolder(self::GUID_A));
    }

    public function testARefusedGuidChangeKeepsTheOldLock(): void
    {
        $this->repo->saveBinding($this->binding(201, self::GUID_A, BindingRow::BOUND));
        $this->repo->saveBinding($this->binding(202, self::GUID_B, BindingRow::BOUND));
        try {
            $this->repo->saveBinding($this->binding(202, self::GUID_A, BindingRow::BOUND));
            self::fail('a GUID held by another addon was taken');
        } catch (GuidTakenException) {
        }
        self::assertSame(202, $this->repo->guidHolder(self::GUID_B));
        self::assertSame(self::GUID_B, $this->repo->binding(202)?->domainGuid);
    }

    public function testTheBindingAndItsLockAreWrittenInOneTransaction(): void
    {
        try {
            $this->repo->transaction(function (): void {
                $this->repo->saveBinding($this->binding(201, self::GUID_A, BindingRow::CHOSEN));
                throw new \RuntimeException('the order failed');
            });
        } catch (\RuntimeException) {
        }
        self::assertNull($this->repo->binding(201));
        self::assertNull($this->repo->guidHolder(self::GUID_A));
    }

    public function testARefusedGuidChangeIsUndoneWithoutAnOuterTransaction(): void
    {
        // saveBinding is its own transaction: when the new lock cannot be
        // taken, the old lock it gave up is given back, so the binding that
        // still names GUID A keeps A locked and no other addon can take it.
        $this->repo->saveBinding($this->binding(201, self::GUID_A, BindingRow::BOUND));
        $this->db->statement("CREATE TRIGGER race BEFORE INSERT ON mod_relical_guid_locks WHEN NEW.domain_guid = '" . self::GUID_B . "' AND NEW.addon_id = 201 BEGIN INSERT INTO mod_relical_guid_locks (domain_guid, addon_id, taken_at) VALUES (NEW.domain_guid, 999, '2026-11-03 10:00:00'); END");
        try {
            $this->repo->saveBinding($this->binding(201, self::GUID_B, BindingRow::BOUND));
            self::fail('a GUID taken meanwhile was taken again');
        } catch (GuidTakenException $e) {
            self::assertSame(self::GUID_B, $e->guid);
        }
        self::assertSame(201, $this->repo->guidHolder(self::GUID_A));
        self::assertSame(self::GUID_A, $this->repo->binding(201)?->domainGuid);
        self::assertSame(0, $this->db->transactionLevel());
    }

    public function testASaveThatFindsItsOwnLockTakenMeanwhileGoesOn(): void
    {
        // Two saves of the same addon and GUID overlap (the converger and an
        // administrator's Create, D2.4): the other one inserts the lock
        // between this one's check and its insert. The lock is this addon's
        // own, so the binding is written and nothing is refused.
        $this->db->beforeExecuting(function (string $query): void {
            static $done = false;
            if (!$done && str_starts_with(strtolower($query), 'insert into "mod_relical_guid_locks"')) {
                $done = true;
                $this->db->getPdo()->exec("INSERT INTO mod_relical_guid_locks (domain_guid, addon_id, taken_at) VALUES ('" . self::GUID_A . "', 201, '2026-11-03 09:59:00')");
            }
        });
        $this->repo->saveBinding($this->binding(201, self::GUID_A, BindingRow::CHOSEN));
        self::assertSame(BindingRow::CHOSEN, $this->repo->binding(201)?->state);
        self::assertSame(201, $this->repo->guidHolder(self::GUID_A));
        self::assertSame('2026-11-03 09:59:00', $this->db->table('mod_relical_guid_locks')->value('taken_at'));
    }

    public function testAnOverlappingFirstSaveThatFindsItsOwnBindingWrittenMeanwhileGoesOn(): void
    {
        // The same overlap on a first save: the other save also wrote the
        // binding row after this one looked for it (under MariaDB's
        // REPEATABLE READ this save's plain read keeps not seeing it). The
        // binding is updated, not inserted a second time.
        $this->db->beforeExecuting(function (string $query): void {
            static $locked = false;
            static $bound = false;
            $q = strtolower($query);
            if (!$locked && str_starts_with($q, 'insert into "mod_relical_guid_locks"')) {
                $locked = true;
                $this->db->getPdo()->exec("INSERT INTO mod_relical_guid_locks (domain_guid, addon_id, taken_at) VALUES ('" . self::GUID_A . "', 201, '2026-11-03 09:59:00')");
            }
            if (!$bound && str_starts_with($q, 'insert into "mod_relical_bindings"')) {
                $bound = true;
                $this->db->getPdo()->exec("INSERT INTO mod_relical_bindings (addon_id, service_id, client_id, server_id, subscription_name, domain_name, domain_guid, state, updated_at) VALUES (201, 101, 301, 1, 'example.test', 'example.test', '" . self::GUID_A . "', 'chosen', '2026-11-03 09:59:00')");
            }
        });
        $this->repo->saveBinding($this->binding(201, self::GUID_A, BindingRow::BOUND));
        $saved = $this->repo->binding(201);
        self::assertSame([BindingRow::BOUND, 6001, '2026-11-03 10:00:00'], [$saved?->state, $saved?->domainId, $saved?->updatedAt]);
        self::assertSame(1, $this->db->table('mod_relical_bindings')->count());
        self::assertSame(201, $this->repo->guidHolder(self::GUID_A));
        self::assertSame(0, $this->db->transactionLevel());
    }

    public function testAnotherDatabaseErrorOnTheBindingIsNotTakenForAnOverlap(): void
    {
        $this->db->beforeExecuting(function (string $query, array $bindings): void {
            if (str_starts_with(strtolower($query), 'insert into "mod_relical_bindings"')) {
                throw new QueryException('mysql', $query, $bindings, self::pdoException('HY000', 1205, 'Lock wait timeout exceeded; try restarting transaction'));
            }
        });
        try {
            $this->repo->saveBinding($this->binding(201, self::GUID_A, BindingRow::CHOSEN));
            self::fail('a lock wait timeout on the binding was not reported');
        } catch (QueryException $e) {
            self::assertSame('HY000', $e->errorInfo[0] ?? null);
        }
        self::assertNull($this->repo->binding(201));
        self::assertNull($this->repo->guidHolder(self::GUID_A), 'the failed save was not rolled back');
    }

    /** @return iterable<string, array{string}> */
    public static function guidsNotInPlesksForm(): iterable
    {
        yield 'upper case' => [strtoupper(self::GUID_A)];
        yield 'mixed case' => ['00000000-0000-4000-8000-0000000000Aa'];
        yield 'trailing space' => [self::GUID_A . ' '];
        yield 'leading space' => [' ' . self::GUID_A];
        yield 'not hexadecimal' => ['00000000-0000-4000-8000-00000000000g'];
        yield 'leading hyphen' => ['-0000000-0000-4000-8000-00000000000a'];
        yield 'too short' => ['0000000'];
        yield 'too long' => [str_repeat('a', 65)];
    }

    #[DataProvider('guidsNotInPlesksForm')]
    public function testAGuidNotInPlesksFormIsRefused(string $guid): void
    {
        // MariaDB compares WHMCS's tables case-blind and space-padded, SQLite
        // and PHP's === exactly: only Plesk's one lower-case form is taken,
        // so a GUID matches the same rows on every database and in PHP.
        try {
            $this->binding(201, $guid, BindingRow::BOUND);
            self::fail("the binding took the GUID '$guid'");
        } catch (\InvalidArgumentException $e) {
            self::assertStringContainsString("Plesk's form", $e->getMessage());
        }
        try {
            $this->repo->guidHolder($guid);
            self::fail("the lock was looked up by the GUID '$guid'");
        } catch (\InvalidArgumentException $e) {
            self::assertStringContainsString("Plesk's form", $e->getMessage());
        }
    }

    public function testACaseOrSpaceVariantNeverReachesTheTables(): void
    {
        $this->repo->saveBinding($this->binding(201, self::GUID_A, BindingRow::BOUND));
        foreach ([strtoupper(self::GUID_A), self::GUID_A . ' '] as $variant) {
            try {
                $this->repo->saveBinding($this->binding(202, $variant, BindingRow::CHOSEN));
                self::fail("a variant '$variant' of a held GUID was saved");
            } catch (\InvalidArgumentException $e) {
                self::assertStringContainsString("Plesk's form", $e->getMessage());
            }
        }
        self::assertNull($this->repo->binding(202));
        self::assertSame(1, $this->db->table('mod_relical_guid_locks')->count());
    }

    public function testAnEndedBindingMayCarryNoGuid(): void
    {
        $this->repo->saveBinding($this->binding(201, '', BindingRow::ENDED));
        self::assertSame('', $this->repo->binding(201)?->domainGuid);
    }

    public function testALockConflictReportedAsAPlainQueryExceptionIsRefused(): void
    {
        // An illuminate/database older than 10.x reports MariaDB's duplicate
        // key (SQLSTATE 23000, error 1062) as a plain QueryException, not as
        // UniqueConstraintViolationException: it is still the lock taken.
        $this->db->beforeExecuting(function (string $query, array $bindings): void {
            if (str_starts_with(strtolower($query), 'insert into "mod_relical_guid_locks"')) {
                $this->db->getPdo()->exec("INSERT INTO mod_relical_guid_locks (domain_guid, addon_id, taken_at) VALUES ('" . self::GUID_A . "', 999, '2026-11-03 09:59:00')");
                throw new QueryException('mysql', $query, $bindings, self::pdoException('23000', 1062, "Duplicate entry '" . self::GUID_A . "' for key 'PRIMARY'"));
            }
        });
        try {
            $this->repo->saveBinding($this->binding(202, self::GUID_A, BindingRow::CHOSEN));
            self::fail('the lock was taken twice');
        } catch (GuidTakenException $e) {
            self::assertSame([self::GUID_A, 999], [$e->guid, $e->holder]);
        }
        self::assertNull($this->repo->binding(202));
        self::assertNull($this->repo->guidHolder(self::GUID_A), 'the refused save was not rolled back');
    }

    public function testAnotherDatabaseErrorOnTheLockIsNotReportedAsTheLockTaken(): void
    {
        $this->db->beforeExecuting(function (string $query, array $bindings): void {
            if (str_starts_with(strtolower($query), 'insert into "mod_relical_guid_locks"')) {
                throw new QueryException('mysql', $query, $bindings, self::pdoException('HY000', 1205, 'Lock wait timeout exceeded; try restarting transaction'));
            }
        });
        try {
            $this->repo->saveBinding($this->binding(202, self::GUID_A, BindingRow::CHOSEN));
            self::fail('a lock wait timeout was not reported');
        } catch (GuidTakenException) {
            self::fail('a lock wait timeout was reported as the domain archived by another add-on');
        } catch (QueryException $e) {
            self::assertSame('HY000', $e->errorInfo[0] ?? null);
        }
        self::assertNull($this->repo->binding(202));
    }

    public function testALiveBindingNeedsAGuid(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->repo->saveBinding($this->binding(201, '', BindingRow::CHOSEN));
    }

    public function testAnUnknownStateIsRefused(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->binding(201, self::GUID_A, 'active');
    }

    public function testTheBindingRowIsLockedOnlyInsideATransaction(): void
    {
        $this->repo->saveBinding($this->binding(201, self::GUID_A, BindingRow::BOUND));
        $locked = $this->repo->transaction(fn (): ?BindingRow => $this->repo->lockBinding(201));
        self::assertSame(self::GUID_A, $locked?->domainGuid);
        $this->expectException(\LogicException::class);
        $this->repo->lockBinding(201);
    }

    public function testBindingsAreFoundByService(): void
    {
        $this->repo->saveBinding($this->binding(202, self::GUID_B, BindingRow::BOUND));
        $this->repo->saveBinding($this->binding(201, self::GUID_A, BindingRow::RELEASED));
        self::assertSame([201, 202], array_map(static fn (BindingRow $b): int => $b->addonId, $this->repo->bindingsForService(101)));
        self::assertSame([], $this->repo->bindingsForService(102));
    }

    public function testBindingsAreFoundByGuidLiveOrNotTheLatestChangedFirst(): void
    {
        $this->repo->saveBinding($this->binding(201, self::GUID_A, BindingRow::ENDED));
        $this->repo->saveBinding($this->binding(202, self::GUID_A, BindingRow::BOUND));
        $this->repo->saveBinding($this->binding(203, self::GUID_B, BindingRow::BOUND));
        self::assertSame([202, 201], array_map(static fn (BindingRow $b): int => $b->addonId, $this->repo->bindingsForGuid(self::GUID_A)));

        $this->db->table('mod_relical_bindings')->where('addon_id', 201)->update(['updated_at' => '2026-11-04 08:00:00']);
        self::assertSame([201, 202], array_map(static fn (BindingRow $b): int => $b->addonId, $this->repo->bindingsForGuid(self::GUID_A)));
        self::assertSame([], $this->repo->bindingsForGuid('00000000-0000-4000-8000-00000000000c'));
    }

    // ---- WHMCS tables, read only ----

    public function testServicesAreFoundByTheirExactDomain(): void
    {
        $first = WhmcsTables::insert($this->db, 'tblhosting', ['userid' => 301, 'packageid' => 3, 'server' => 2, 'domain' => 'example.test', 'domainstatus' => 'Terminated']);
        WhmcsTables::insert($this->db, 'tblhosting', ['userid' => 302, 'packageid' => 3, 'server' => 2, 'domain' => 'shop.example.test', 'domainstatus' => 'Active']);
        $second = WhmcsTables::insert($this->db, 'tblhosting', ['userid' => 303, 'packageid' => 3, 'server' => 2, 'domain' => 'example.test', 'domainstatus' => 'Active']);

        self::assertSame(
            [[$first, 301, 'Terminated'], [$second, 303, 'Active']],
            array_map(static fn ($s): array => [$s->id, $s->clientId, $s->status], $this->repo->servicesForDomain('example.test'))
        );
        self::assertSame([], $this->repo->servicesForDomain('other.example.test'));
    }

    public function testRelicalAddonsAreThoseOfAddonsWithTheModuleAndInScope(): void
    {
        $relical = WhmcsTables::insert($this->db, 'tbladdons', ['name' => 'Email archiving', 'module' => 'relical', 'type' => 'other', 'billingcycle' => 'recurring', 'packages' => '1,2', 'prorate' => 1]);
        $other = WhmcsTables::insert($this->db, 'tbladdons', ['name' => 'Something else', 'module' => '']);
        $a = WhmcsTables::insert($this->db, 'tblhostingaddons', ['hostingid' => 101, 'addonid' => $relical, 'userid' => 301, 'server' => 1, 'qty' => 1, 'recurring' => '85.00', 'billingcycle' => 'Monthly', 'status' => 'Active', 'regdate' => '2026-11-03', 'nextduedate' => '2026-12-03', 'nextinvoicedate' => '2026-12-03', 'paymentmethod' => 'banktransfer']);
        WhmcsTables::insert($this->db, 'tblhostingaddons', ['hostingid' => 101, 'addonid' => $other, 'userid' => 301]);
        $c = WhmcsTables::insert($this->db, 'tblhostingaddons', ['hostingid' => 102, 'addonid' => $relical, 'userid' => 302, 'status' => 'Pending']);

        self::assertSame([$a, $c], array_map(static fn ($r): int => $r->id, $this->repo->relicalAddons()));
        self::assertSame([$c], array_map(static fn ($r): int => $r->id, $this->repo->relicalAddons([302])));

        $addon = $this->repo->addon($a);
        self::assertNotNull($addon);
        self::assertSame([101, $relical, 301, 1, 1, 8500, 'Monthly', 'Active', '2026-11-03', '2026-12-03', '2026-12-03', null, null, 'banktransfer'], [
            $addon->serviceId, $addon->addonProductId, $addon->clientId, $addon->serverId, $addon->qty, $addon->recurringCents,
            $addon->billingCycle, $addon->status, $addon->regDate, $addon->nextDueDate, $addon->nextInvoiceDate,
            $addon->prorataDate, $addon->terminationDate, $addon->paymentMethod,
        ]);
        self::assertNull($this->repo->addon(9999));

        $product = $this->repo->addonProduct($relical);
        self::assertNotNull($product);
        self::assertSame(['Email archiving', 'relical', 'other', '1,2', true, false, false], [
            $product->name, $product->module, $product->type, $product->packages, $product->prorate, $product->allowQty, $product->hidden,
        ]);
    }

    public function testServiceAndServers(): void
    {
        $service = WhmcsTables::insert($this->db, 'tblhosting', ['userid' => 301, 'packageid' => 3, 'server' => 2, 'domain' => 'example.test', 'paymentmethod' => 'banktransfer', 'billingcycle' => 'Monthly', 'nextduedate' => '2026-12-01', 'domainstatus' => 'Active']);
        WhmcsTables::insert($this->db, 'tblservers', ['name' => 'Plesk', 'hostname' => 'panel.example.test', 'ipaddress' => '192.0.2.10', 'type' => 'plesk', 'secure' => 'on']);
        $relical = WhmcsTables::insert($this->db, 'tblservers', ['name' => 'Relical', 'hostname' => 'panel.example.test', 'ipaddress' => '192.0.2.10', 'type' => 'relical', 'password' => 'encrypted-value', 'secure' => 'on', 'port' => 8443]);

        $row = $this->repo->service($service);
        self::assertNotNull($row);
        self::assertSame([301, 3, 2, 'example.test', 'banktransfer', 'Monthly', '2026-12-01', 'Active'], [
            $row->clientId, $row->productId, $row->serverId, $row->domain, $row->paymentMethod, $row->billingCycle, $row->nextDueDate, $row->status,
        ]);
        self::assertSame([$relical], array_map(static fn ($s): int => $s->id, $this->repo->relicalServers()));
        $server = $this->repo->server($relical);
        self::assertNotNull($server);
        self::assertSame(['panel.example.test', '192.0.2.10', 'relical', 'encrypted-value', true, 8443, false], [
            $server->hostname, $server->ipAddress, $server->type, $server->encryptedPassword, $server->secure, $server->port, $server->disabled,
        ]);
        self::assertNull($this->repo->server(9999));
    }

    public function testAProductsGroupIsReadFromItsProduct(): void
    {
        $product = WhmcsTables::insert($this->db, 'tblproducts', ['type' => 'hostingaccount', 'gid' => 4, 'name' => 'Web hosting']);

        self::assertSame(4, $this->repo->productGroupId($product));
        self::assertNull($this->repo->productGroupId(9999));
    }

    public function testInvoicesAndTheirItemsInCents(): void
    {
        $invoice = WhmcsTables::insert($this->db, 'tblinvoices', ['userid' => 301, 'date' => '2026-11-26', 'duedate' => '2026-12-03', 'subtotal' => '125.00', 'credit' => '0.00', 'total' => '125.00', 'status' => 'Unpaid', 'paymentmethod' => 'banktransfer']);
        $base = WhmcsTables::insert($this->db, 'tblinvoiceitems', ['invoiceid' => $invoice, 'userid' => 301, 'type' => 'Addon', 'relid' => 201, 'description' => 'Email archiving - example.test (03/12/2026 - 02/01/2027)', 'amount' => '85.00', 'taxed' => 1, 'duedate' => '2026-12-03', 'paymentmethod' => 'banktransfer']);
        $storage = WhmcsTables::insert($this->db, 'tblinvoiceitems', ['invoiceid' => $invoice, 'userid' => 301, 'type' => '', 'relid' => 0, 'description' => 'Email archiving storage for example.test: 200 GB, 03/12/2026 - 02/01/2027', 'amount' => '20.10', 'taxed' => 1]);
        $discount = WhmcsTables::insert($this->db, 'tblinvoiceitems', ['invoiceid' => $invoice, 'userid' => 301, 'type' => 'AgencyDiscount', 'relid' => 0, 'description' => 'Discount', 'amount' => '-8.50']);
        // A hosting service with the same id as the addon: its line is not the addon's.
        $hosting = WhmcsTables::insert($this->db, 'tblinvoiceitems', ['invoiceid' => $invoice, 'userid' => 301, 'type' => 'Hosting', 'relid' => 201, 'description' => 'Hosting - example.test (03/12/2026 - 02/01/2027)', 'amount' => '28.40', 'taxed' => 1, 'duedate' => '2026-12-03', 'paymentmethod' => 'banktransfer']);

        $row = $this->repo->invoice($invoice);
        self::assertNotNull($row);
        self::assertSame([301, '2026-11-26', '2026-12-03', null, 'Unpaid', 12500, 0, 12500, 'banktransfer'], [
            $row->clientId, $row->date, $row->dueDate, $row->datePaid, $row->status, $row->subtotalCents, $row->creditCents, $row->totalCents, $row->paymentMethod,
        ]);
        $items = $this->repo->invoiceItems($invoice);
        self::assertSame([$base, $storage, $discount, $hosting], array_map(static fn ($i): int => $i->id, $items));
        self::assertSame([8500, 2010, -850, 2840], array_map(static fn ($i): int => $i->amountCents, $items));
        self::assertSame(['Addon', 201, true, '2026-12-03', false], [$items[0]->type, $items[0]->relId, $items[0]->taxed, $items[0]->dueDate, $items[0]->cancelled]);
        self::assertNull($items[1]->dueDate);
        self::assertSame($storage, $this->repo->invoiceItem($storage)?->id);
        self::assertNull($this->repo->invoiceItem(9999));
        self::assertSame([$base], array_map(static fn ($i): int => $i->id, $this->repo->addonInvoiceItems(201)));
        self::assertSame([], $this->repo->invoiceItems(9999));
    }

    public function testInvoicesAreReadByIdInOneQuery(): void
    {
        $first = WhmcsTables::insert($this->db, 'tblinvoices', ['userid' => 301, 'date' => '2026-11-26', 'duedate' => '2026-12-03', 'subtotal' => '85.00', 'credit' => '0.00', 'total' => '85.00', 'status' => 'Paid', 'paymentmethod' => 'banktransfer']);
        $second = WhmcsTables::insert($this->db, 'tblinvoices', ['userid' => 301, 'date' => '2026-12-26', 'duedate' => '2027-01-03', 'subtotal' => '95.00', 'credit' => '0.00', 'total' => '95.00', 'status' => 'Cancelled', 'paymentmethod' => 'banktransfer']);

        $this->db->enableQueryLog();
        $invoices = $this->repo->invoices([$second, $first, 9999, $first]);
        $queries = count($this->db->getQueryLog());
        $this->db->disableQueryLog();

        self::assertSame(1, $queries);
        self::assertSame([$first, $second], array_keys($invoices));
        self::assertSame(['Paid', 8500], [$invoices[$first]->status, $invoices[$first]->totalCents]);
        self::assertSame(['Cancelled', 9500], [$invoices[$second]->status, $invoices[$second]->totalCents]);
        self::assertSame([], $this->repo->invoices([]));
    }

    public function testBillableItem(): void
    {
        $id = WhmcsTables::insert($this->db, 'tblbillableitems', ['userid' => 301, 'description' => 'Email archive recovery for old.example.test', 'hours' => '1.00', 'amount' => '1320.00', 'invoiceaction' => 1, 'duedate' => '2026-09-01', 'invoicecount' => 0]);
        $item = $this->repo->billableItem($id);
        self::assertNotNull($item);
        self::assertSame([301, 'Email archive recovery for old.example.test', '1', 132000, 1, '2026-09-01', 0], [
            $item->clientId, $item->description, $item->quantity, $item->amountCents, $item->invoiceAction, $item->dueDate, $item->invoiceCount,
        ]);
        self::assertNull($this->repo->billableItem(9999));
    }

    public function testBillableInvoiceItemsAreTheItemLinesOfThatBillableItemOnly(): void
    {
        $billable = WhmcsTables::insert($this->db, 'tblbillableitems', ['userid' => 301, 'description' => 'Email archiving storage for example.test: additional 100 GB used to 26/07/2027', 'hours' => '1.00', 'amount' => '10.00', 'invoiceaction' => 1, 'duedate' => '2027-07-26', 'invoicecount' => 1]);
        $line = static fn (int $invoice, string $type, int $relid): array => [
            'invoiceid' => $invoice, 'userid' => 301, 'type' => $type, 'relid' => $relid, 'description' => 'line',
            'amount' => '10.00', 'taxed' => 0, 'paymentmethod' => 'banktransfer',
        ];
        $first = WhmcsTables::insert($this->db, 'tblinvoiceitems', $line(7, 'Item', $billable));
        WhmcsTables::insert($this->db, 'tblinvoiceitems', $line(7, 'Addon', $billable));
        WhmcsTables::insert($this->db, 'tblinvoiceitems', $line(7, 'Item', $billable + 1));
        $second = WhmcsTables::insert($this->db, 'tblinvoiceitems', $line(8, 'Item', $billable));

        self::assertSame([$first, $second], array_map(static fn ($i): int => $i->id, $this->repo->billableInvoiceItems($billable)));
        self::assertSame([7, 8], array_map(static fn ($i): int => $i->invoiceId, $this->repo->billableInvoiceItems($billable)));
        self::assertSame([], $this->repo->billableInvoiceItems(9999));
    }

    public function testCurrenciesKeepTheirRateExactly(): void
    {
        $zar = WhmcsTables::insert($this->db, 'tblcurrencies', ['code' => 'ZAR', 'prefix' => 'R', 'suffix' => ' ZAR', 'rate' => '1.00000', 'default' => 1]);
        $eur = WhmcsTables::insert($this->db, 'tblcurrencies', ['code' => 'EUR', 'prefix' => '€', 'rate' => '0.05000', 'default' => 0]);
        WhmcsTables::insert($this->db, 'tblclients', ['firstname' => 'Alice', 'lastname' => 'Example', 'email' => 'alice@example.test', 'currency' => $eur]);
        $currencies = $this->repo->currencies();
        self::assertSame([['ZAR', '1', true], ['EUR', '0.05', false]], array_map(static fn ($c): array => [$c->code, $c->rate, $c->isDefault], $currencies));
        self::assertSame([['R', ' ZAR'], ['€', '']], array_map(static fn ($c): array => [$c->prefix, $c->suffix], $currencies));
        self::assertSame([$zar, $eur], array_map(static fn ($c): int => $c->id, $currencies));
        self::assertSame('EUR', $this->repo->clientCurrency(1)?->code);
        self::assertNull($this->repo->clientCurrency(9999));
    }

    public function testAddonPriceByCurrencyAndCycle(): void
    {
        // The product with the same id comes first, so only the type picks the addon's row.
        WhmcsTables::insert($this->db, 'tblpricing', ['type' => 'product', 'currency' => 1, 'relid' => 7, 'monthly' => '999.00', 'annually' => '9990.00']);
        WhmcsTables::insert($this->db, 'tblpricing', ['type' => 'addon', 'currency' => 1, 'relid' => 7, 'monthly' => '85.00', 'quarterly' => '-1.00', 'annually' => '1020.00']);
        self::assertSame(8500, $this->repo->addonPriceCents(7, 1, 'Monthly'));
        self::assertSame(102000, $this->repo->addonPriceCents(7, 1, 'Annually'));
        self::assertNull($this->repo->addonPriceCents(7, 1, 'Quarterly'), 'a cycle WHMCS has switched off (-1.00) has no price');
        self::assertNull($this->repo->addonPriceCents(7, 2, 'Monthly'));
        self::assertNull($this->repo->addonPriceCents(8, 1, 'Monthly'));
        $this->expectException(\InvalidArgumentException::class);
        $this->repo->addonPriceCents(7, 1, 'One Time');
    }

    public function testConfigurationAndModuleSettings(): void
    {
        WhmcsTables::insert($this->db, 'tblconfiguration', ['setting' => 'DateFormat', 'value' => 'DD/MM/YYYY']);
        WhmcsTables::insert($this->db, 'tbladdonmodules', ['module' => 'relicalbilling', 'setting' => 'archive_block_price', 'value' => '10.00']);
        WhmcsTables::insert($this->db, 'tbladdonmodules', ['module' => 'relicalbilling', 'setting' => 'archive_prices_other', 'value' => 'EUR=0.50&amp;']);
        WhmcsTables::insert($this->db, 'tbladdonmodules', ['module' => 'othermodule', 'setting' => 'archive_block_price', 'value' => '1.00']);
        self::assertSame('DD/MM/YYYY', $this->repo->configuration('DateFormat'));
        self::assertNull($this->repo->configuration('NoSuchSetting'));
        self::assertSame(['archive_block_price' => '10.00', 'archive_prices_other' => 'EUR=0.50&amp;'], $this->repo->addonModuleSettings('relicalbilling'));
    }

    public function testAnAmountWithMoreThanTwoDecimalsIsRefusedNotRounded(): void
    {
        // A WHMCS amount column holds two decimals; anything else is not a
        // price this module may round.
        $this->db->getSchemaBuilder()->drop('tblinvoiceitems');
        $this->db->getSchemaBuilder()->create('tblinvoiceitems', static function ($t): void {
            $t->increments('id');
            foreach (['invoiceid', 'userid', 'relid', 'taxed', 'is_cancelled'] as $c) {
                $t->integer($c)->default(0);
            }
            foreach (['type', 'description', 'paymentmethod', 'notes'] as $c) {
                $t->text($c)->default('');
            }
            $t->string('amount');
            $t->date('duedate')->nullable();
        });
        $this->db->table('tblinvoiceitems')->insert(['invoiceid' => 1, 'amount' => '10.005']);
        $this->expectException(\UnexpectedValueException::class);
        $this->repo->invoiceItems(1);
    }

    /** A PDOException as a driver throws it, with its SQLSTATE and error info. */
    private static function pdoException(string $sqlState, int $driverCode, string $message): \PDOException
    {
        $e = new class ("SQLSTATE[$sqlState]: $driverCode $message") extends \PDOException {
            public function withState(string $sqlState): self
            {
                $this->code = $sqlState;
                return $this;
            }
        };
        $e->errorInfo = [$sqlState, $driverCode, $message];
        return $e->withState($sqlState);
    }

    public function testLiveBindingsListsOnlyLiveOnes(): void
    {
        $this->repo->saveBinding($this->binding(203, self::GUID_A, BindingRow::BOUND));
        $this->repo->saveBinding($this->binding(201, self::GUID_B, BindingRow::CHOSEN));
        $this->repo->saveBinding($this->binding(202, '', BindingRow::RELEASED));
        $this->repo->saveBinding($this->binding(204, '', BindingRow::ENDED));
        self::assertSame([201, 203], array_map(static fn (BindingRow $b): int => $b->addonId, $this->repo->liveBindings()));
    }

    public function testABindingCopyChecksItsRulesAgain(): void
    {
        $binding = $this->binding(201, self::GUID_A, BindingRow::BOUND);
        $moved = $binding->with(['subscriptionId' => 5002, 'subscriptionName' => 'second.example.test']);
        self::assertSame([5002, 'second.example.test', self::GUID_A, 'bound'], [$moved->subscriptionId, $moved->subscriptionName, $moved->domainGuid, $moved->state]);
        self::assertSame(5001, $binding->subscriptionId);
        try {
            $binding->with(['state' => 'gone']);
            self::fail('an unknown state was copied');
        } catch (\InvalidArgumentException) {
        }
        $this->expectException(\InvalidArgumentException::class);
        $binding->with(['guid' => self::GUID_B]);
    }

    public function testRecoveriesAreReadByArchive(): void
    {
        $paid = $this->recovery('a5d07c3e9b1f24861', 301, null, '2026-11-02 10:00:00', null);
        $this->recovery('a1b2c3d4e5f607189', 301, null, null, null);
        $later = $this->recovery('a5d07c3e9b1f24861', 302, 207, null, null);
        $rows = $this->repo->recoveriesForArchive('a5d07c3e9b1f24861');
        self::assertSame([$paid, $later], array_map(static fn ($r): int => $r->id, $rows));
        self::assertSame(['a5d07c3e9b1f24861', self::GUID_A, 'old.example.test', 301, null, 132000, 'ZAR', 'admin', '2026-11-01 09:00:00', '2026-11-02 10:00:00', null], [
            $rows[0]->archiveId, $rows[0]->domainGuid, $rows[0]->domainName, $rows[0]->clientId, $rows[0]->pendingAddonId,
            $rows[0]->amountCents, $rows[0]->currencyCode, $rows[0]->raisedBy, $rows[0]->raisedAt, $rows[0]->paidAt, $rows[0]->usedAt,
        ]);
        self::assertSame(207, $rows[1]->pendingAddonId);
        self::assertSame([], $this->repo->recoveriesForArchive('a0000000000000000'));
    }

    public function testARecoveryIsUsedOnceOnlyWhenPaid(): void
    {
        $unpaid = $this->recovery('a5d07c3e9b1f24861', 301, null, null, null);
        self::assertFalse($this->repo->useRecovery($unpaid, 201, '2026-11-03 10:00:00'));

        $paid = $this->recovery('a5d07c3e9b1f24861', 301, null, '2026-11-02 10:00:00', null);
        self::assertTrue($this->repo->useRecovery($paid, 201, '2026-11-03 10:00:00'));
        self::assertFalse($this->repo->useRecovery($paid, 202, '2026-11-03 10:05:00'));
        self::assertFalse($this->repo->useRecovery($paid, 201, '2026-11-03 10:05:00'));
        $row = $this->repo->recoveriesForArchive('a5d07c3e9b1f24861')[1];
        self::assertSame(['2026-11-03 10:00:00', 201], [$row->usedAt, $row->pendingAddonId]);

        $forAnother = $this->recovery('a5d07c3e9b1f24861', 301, 205, '2026-11-02 10:00:00', null);
        self::assertFalse($this->repo->useRecovery($forAnother, 201, '2026-11-03 10:00:00'));
        self::assertTrue($this->repo->useRecovery($forAnother, 205, '2026-11-03 10:00:00'));
    }

    public function testARecoveryOfAnAbandonedAddonIsTakenOverOnlyWhenNamed(): void
    {
        // The guard found addon 205 gone and names it: addon 202 takes its
        // paid, unused recovery over; one raised for addon 207 it did not
        // name stays 207's.
        $abandoned = $this->recovery('a5d07c3e9b1f24861', 301, 205, '2026-11-02 10:00:00', null);
        $waiting = $this->recovery('a5d07c3e9b1f24861', 301, 207, '2026-11-02 10:00:00', null);
        self::assertFalse($this->repo->useRecovery($waiting, 202, '2026-11-03 10:00:00', 205));
        self::assertTrue($this->repo->useRecovery($abandoned, 202, '2026-11-03 10:00:00', 205));
        self::assertFalse($this->repo->useRecovery($abandoned, 203, '2026-11-03 10:05:00', 205));
        $rows = $this->repo->recoveriesForArchive('a5d07c3e9b1f24861');
        self::assertSame([['2026-11-03 10:00:00', 202], [null, 207]], [[$rows[0]->usedAt, $rows[0]->pendingAddonId], [$rows[1]->usedAt, $rows[1]->pendingAddonId]]);
    }

    public function testPaidRecoveriesAwaitingTheCreateOfTheirPendingAddon(): void
    {
        $this->recovery('a5d07c3e9b1f24861', 301, 205, null, null);
        $this->recovery('a5d07c3e9b1f24861', 301, null, '2026-11-02 10:00:00', null);
        $this->recovery('a5d07c3e9b1f24861', 301, 206, '2026-11-02 10:00:00', '2026-11-02 11:00:00');
        $waiting = $this->recovery('a1b2c3d4e5f607189', 302, 207, '2026-11-02 10:00:00', null);

        $rows = $this->repo->paidRecoveriesAwaitingCreate();

        self::assertSame([[$waiting, 207, 302]], array_map(static fn ($r): array => [$r->id, $r->pendingAddonId, $r->clientId], $rows));
    }

    public function testOneRecoveryPerArchiveIsOpenUntilItIsUsedOrVoid(): void
    {
        $first = $this->repo->addRecovery('a5d07c3e9b1f24861', self::GUID_A, 'old.example.test', 301, null, 132000, 'ZAR', 'admin:1', '2026-11-03 10:00:00');
        self::assertNotNull($first);
        self::assertNull($this->repo->addRecovery('a5d07c3e9b1f24861', self::GUID_A, 'old.example.test', 301, null, 132000, 'ZAR', 'admin:2', '2026-11-03 10:00:00'));
        self::assertNotNull($this->repo->addRecovery('a1b2c3d4e5f607189', self::GUID_B, 'other.example.test', 301, null, 132000, 'ZAR', 'admin:2', '2026-11-03 10:00:00'));
        self::assertTrue($this->repo->recovery($first)?->blocks());
        self::assertSame(2, count($this->repo->unpaidRecoveries()));

        // Billable item recorded once; paid once.
        self::assertTrue($this->repo->setRecoveryBillable($first, 41));
        self::assertFalse($this->repo->setRecoveryBillable($first, 42));
        self::assertSame($first, $this->repo->recoveryForBillable(41)?->id);
        self::assertTrue($this->repo->markRecoveryPaid($first, 7001, '2026-11-04 10:00:00'));
        self::assertFalse($this->repo->markRecoveryPaid($first, 7002, '2026-11-04 11:00:00'));
        self::assertSame(['2026-11-04 10:00:00', 7001], [$this->repo->recovery($first)?->paidAt, $this->repo->recovery($first)?->invoiceId]);
        self::assertFalse($this->repo->voidRecovery($first, 'a paid recovery is never void', '2026-11-04 12:00:00'));
        self::assertTrue($this->repo->recovery($first)?->blocks(), 'paid and unused, it still stops a second fee');
        self::assertNull($this->repo->addRecovery('a5d07c3e9b1f24861', self::GUID_A, 'old.example.test', 301, null, 132000, 'ZAR', 'admin:2', '2026-11-04 12:00:00'));

        // Named for a Pending addon only while it names the one expected.
        self::assertFalse($this->repo->attachRecoveryAddon($first, 205, 202));
        self::assertTrue($this->repo->attachRecoveryAddon($first, null, 202));
        self::assertSame(202, $this->repo->recovery($first)?->pendingAddonId);

        // Used: the archive's key is free for a later hold.
        self::assertTrue($this->repo->useRecovery($first, 202, '2026-11-04 13:00:00'));
        self::assertFalse($this->repo->recovery($first)?->blocks());
        $later = $this->repo->addRecovery('a5d07c3e9b1f24861', self::GUID_A, 'old.example.test', 301, null, 132000, 'ZAR', 'admin:2', '2026-11-05 10:00:00');
        self::assertNotNull($later);

        // Void: the key is free; paid all the same, it takes the key back
        // only when no other recovery holds it.
        self::assertTrue($this->repo->voidRecovery($later, 'its invoice #7003 was cancelled', '2026-11-05 11:00:00'));
        self::assertFalse($this->repo->voidRecovery($later, 'again', '2026-11-05 12:00:00'));
        self::assertSame(['2026-11-05 11:00:00', 'its invoice #7003 was cancelled', false], [
            $this->repo->recovery($later)?->voidedAt, $this->repo->recovery($later)?->voidReason, $this->repo->recovery($later)?->blocks(),
        ]);
        $third = $this->repo->addRecovery('a5d07c3e9b1f24861', self::GUID_A, 'old.example.test', 301, null, 132000, 'ZAR', 'admin:2', '2026-11-05 12:00:00');
        self::assertNotNull($third);
        self::assertTrue($this->repo->markRecoveryPaid($later, 7003, '2026-11-05 13:00:00'));
        self::assertFalse($this->repo->reopenRecovery($later));
        self::assertTrue($this->repo->voidRecovery($third, 'its invoice #7004 was cancelled', '2026-11-05 14:00:00'));
        self::assertTrue($this->repo->reopenRecovery($later));
        self::assertNull($this->repo->addRecovery('a5d07c3e9b1f24861', self::GUID_A, 'old.example.test', 301, null, 132000, 'ZAR', 'admin:2', '2026-11-05 15:00:00'));
        self::assertSame([], array_map(static fn ($r): int => $r->id, array_filter($this->repo->unpaidRecoveries(), static fn ($r): bool => $r->archiveId === 'a5d07c3e9b1f24861')));
    }

    public function testAPaidRecoveryCreditedToTheClientOpensNothingAndFreesTheKey(): void
    {
        $id = $this->repo->addRecovery('a5d07c3e9b1f24861', self::GUID_A, 'old.example.test', 301, 205, 132000, 'ZAR', 'admin:1', '2026-11-03 10:00:00', 12, '2027-11-01 09:00:00');
        self::assertNotNull($id);
        self::assertSame([12, '2027-11-01 09:00:00', null, null], [
            $this->repo->recovery($id)?->serverId, $this->repo->recovery($id)?->purgeDue, $this->repo->recovery($id)?->creditedAt, $this->repo->recovery($id)?->creditedBy,
        ]);
        self::assertFalse($this->repo->creditRecovery($id, 'admin:2', '2026-11-03 11:00:00'), 'an unpaid fee was credited');
        self::assertTrue($this->repo->markRecoveryPaid($id, 7001, '2026-11-04 10:00:00'));
        self::assertSame([$id], array_map(static fn ($r): int => $r->id, $this->repo->paidUnusedRecoveries()));
        self::assertTrue($this->repo->recovery($id)?->paidUnused());

        self::assertTrue($this->repo->creditRecovery($id, 'admin:2', '2026-11-04 11:00:00'));
        self::assertFalse($this->repo->creditRecovery($id, 'admin:3', '2026-11-04 12:00:00'));

        $row = $this->repo->recovery($id);
        self::assertSame(['2026-11-04 11:00:00', 'admin:2', false, false], [$row?->creditedAt, $row?->creditedBy, $row?->blocks(), $row?->paidUnused()]);
        self::assertSame([], $this->repo->paidUnusedRecoveries());
        self::assertSame([], $this->repo->paidRecoveriesAwaitingCreate());
        self::assertFalse($this->repo->useRecovery($id, 205, '2026-11-04 13:00:00'), 'a credited fee was used');
        self::assertFalse($this->repo->reopenRecovery($id));
        self::assertNotNull($this->repo->addRecovery('a5d07c3e9b1f24861', self::GUID_A, 'old.example.test', 301, null, 132000, 'ZAR', 'admin:2', '2026-11-05 10:00:00'));
    }

    private function recovery(string $archiveId, int $clientId, ?int $pendingAddon, ?string $paidAt, ?string $usedAt): int
    {
        return (int) $this->db->table('mod_relical_recoveries')->insertGetId([
            'archive_id' => $archiveId, 'domain_guid' => self::GUID_A, 'domain_name' => 'old.example.test', 'client_id' => $clientId,
            'pending_addon_id' => $pendingAddon, 'billable_id' => null, 'invoice_id' => null, 'amount_cents' => 132000,
            'currency_code' => 'ZAR', 'raised_by' => 'admin', 'raised_at' => '2026-11-01 09:00:00', 'paid_at' => $paidAt, 'used_at' => $usedAt,
        ]);
    }

    private function binding(int $addonId, string $guid, string $state): BindingRow
    {
        return new BindingRow(
            addonId: $addonId,
            serviceId: 101,
            clientId: 301,
            serverId: 1,
            subscriptionId: 5001,
            subscriptionName: 'example.test',
            domainId: 6001,
            domainName: 'example.test',
            domainGuid: $guid,
            archiveId: null,
            state: $state,
            chosenBy: 'admin',
            chosenAt: '2026-11-03 09:00:00',
            boundAt: '2026-11-03 09:30:00',
        );
    }
}
