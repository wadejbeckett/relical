<?php

declare(strict_types=1);

namespace Relical\Whmcs\Tests\Module;

use Illuminate\Database\Connection;
use Relical\Whmcs\Tests\Stubs\ModuleCallLog;
use Relical\Whmcs\Tests\Support\FakeRelicalPlesk;
use Relical\Whmcs\Tests\Support\RecordedDifferences;
use Relical\Whmcs\Tests\Support\SqliteCapsule;
use Relical\Whmcs\Tests\Support\UsageEstate;
use Relical\Whmcs\Tests\Support\WhmcsTables;
use WHMCS\Module\Server\Relical\Api\HttpTransportInterface;
use WHMCS\Module\Server\Relical\Billing\Blocks;
use WHMCS\Module\Server\Relical\Billing\Reading;
use WHMCS\Module\Server\Relical\Billing\ReadingStore;
use WHMCS\Module\Server\Relical\Billing\UsageReader;
use WHMCS\Module\Server\Relical\Billing\UsageRun;
use WHMCS\Module\Server\Relical\Support\DifferenceRecorder;
use WHMCS\Module\Server\Relical\Support\Factory;
use WHMCS\Module\Server\Relical\Support\ServerResolver;
use WHMCS\Module\Server\Relical\Support\Settings;
use WHMCS\Module\Server\Relical\Whmcs\BindingRow;
use WHMCS\Module\Server\Relical\Whmcs\CapsuleRepository;
use WHMCS\Module\Server\Relical\Whmcs\Schema;

/**
 * Plan W13: one reading per addon per local day, never zero by failure
 * (D3.1). The reader runs on WHMCS-shaped tables in SQLite with the real
 * server resolution and control client; only the HTTP transport is
 * replaced, by the behavioural fake of Relical for Plesk or, where a test
 * needs a document the fake does not write, by UsageEstate's scripted one.
 */
final class UsageReaderTest extends ModuleTestCase
{
    private const GB = 1_000_000_000;

    /** example.test in the sample document: stored_bytes, measured 2026-11-06T03:41:12Z. */
    private const SAMPLE_STORED = 141_733_920_768;

    private Connection $db;

    private \DateTimeZone $zone;

    private \DateTimeImmutable $now;

    private UsageEstate $estate;

    private ReadingStore $store;

    private RecordedDifferences $differences;

    /** @var list<string> */
    private array $log = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->db = SqliteCapsule::connection();
        Schema::install($this->db);
        $this->zone = new \DateTimeZone('Europe/Berlin');
        $this->estate = new UsageEstate($this->db);
        $this->store = new ReadingStore($this->db, $this->zone);
        $this->differences = new RecordedDifferences();
        $this->at('2026-11-06 09:00');
    }

    private function at(string $local): void
    {
        $this->now = new \DateTimeImmutable($local, $this->zone);
    }

    private function reader(?DifferenceRecorder $differences = null): UsageReader
    {
        $whmcs = new CapsuleRepository($this->db);

        return new UsageReader(
            $whmcs,
            $this->store,
            $differences ?? $this->differences,
            new ServerResolver($whmcs, [], static fn (string $encrypted): string => FakeRelicalPlesk::ADMIN_KEY),
            $this->zone,
            fn (): \DateTimeImmutable => $this->now,
            function (string $line): void {
                $this->log[] = $line;
            },
        );
    }

    private function useTransport(HttpTransportInterface $transport): void
    {
        Factory::$transportFactory = static fn (): HttpTransportInterface => $transport;
    }

    /**
     * A server answering through the scripted transport, and one addon on it.
     *
     * @return array{string, int, int} the host, the server record id, the addon id
     */
    private function scripted(string $guid = UsageEstate::GUID_EXAMPLE, ?string $archiveId = null): array
    {
        $host = UsageEstate::freshHost();
        $server = $this->estate->server($host);
        $addon = $this->estate->addon($server, $guid, archiveId: $archiveId);
        $this->useTransport($this->estate);

        return [$host, $server, $addon];
    }

    private function setting(string $key, string $value): void
    {
        WhmcsTables::insert($this->db, 'tbladdonmodules', ['module' => Settings::MODULE, 'setting' => $key, 'value' => $value]);
    }

    /** @return array<string, array{int, string, string}> day => [bytes, source, owner] */
    private function rows(int $addonId): array
    {
        $out = [];
        foreach ($this->store->series($addonId)->all() as $reading) {
            $out[$reading->day()] = [$reading->billedBytes(), $reading->source(), $reading->owner()];
        }

        return $out;
    }

    /** @return list<string> the kinds recorded, in order */
    private function kinds(): array
    {
        return array_column($this->differences->recorded, 'kind');
    }

    // ---- the cases of the task ----

    public function testANormalDayRecordsTheMeasuredFigureOnItsLocalDay(): void
    {
        $fake = FakeRelicalPlesk::sampleServer();
        $this->useTransport($fake);
        $server = $this->estate->server(UsageEstate::freshHost());
        $addon = $this->estate->addon($server, UsageEstate::GUID_EXAMPLE);

        $run = $this->reader()->readAll();

        self::assertSame([$server], $run->serversRead);
        self::assertSame([$addon], $run->measured);
        self::assertSame([], $run->carried);
        self::assertSame(['2026-11-06' => [self::SAMPLE_STORED, 'read', 'provider']], $this->rows($addon));
        $row = (array) $this->db->table('mod_relical_readings')->first();
        self::assertSame('2026-11-06 04:41:12', $row['measured_at'], 'the measured time, in the installation\'s zone');
        self::assertSame('2026-11-06 09:00:00', $row['read_at']);
        self::assertSame(['usage'], array_column($fake->calls(), 'operation'));
        self::assertSame([], $fake->calls()[0]['fields'], 'one call for the whole server, no request id');
        self::assertSame([], $this->differences->recorded);
        self::assertSame(1, $this->store->series($addon)->blocksOn('2026-11-06', Blocks::bytesForGb(200), 1));
        self::assertCount(1, ModuleCallLog::entries());
    }

    public function testOneCallPerServerForEveryAddonOnIt(): void
    {
        [$host, $server, $example] = $this->scripted();
        $shop = $this->estate->addon($server, UsageEstate::GUID_SHOP, 'shop.example.test');
        $this->estate->answer($host, UsageEstate::document());

        $this->reader()->readAll();

        self::assertSame([$host], $this->estate->calls);
        self::assertSame(['2026-11-06' => [self::SAMPLE_STORED, 'read', 'provider']], $this->rows($example));
        self::assertSame(['2026-11-05' => [1_932_735_283, 'read', 'provider'], '2026-11-06' => [1_932_735_283, 'carried', 'provider']], $this->rows($shop));
    }

    public function testAServerThatIsDownCarriesTheLastFigureAndIsCalledOnce(): void
    {
        [$host, $server, $addon] = $this->scripted();
        $second = $this->estate->addon($server, UsageEstate::GUID_SHOP, 'shop.example.test');
        $this->estate->answer($host, UsageEstate::document());
        $this->reader()->readAll();

        $this->at('2026-11-07 09:00');
        $this->estate->newProcess();
        $this->estate->answer($host, UsageEstate::unreachable($host));
        $run = $this->reader()->readAll();
        $again = $this->reader()->readAll();

        self::assertSame([$host, $host], $this->estate->calls, 'the breaker stops the second run of the process');
        self::assertArrayHasKey($server, $run->serversFailed);
        self::assertArrayHasKey($server, $again->serversFailed);
        self::assertSame([
            '2026-11-06' => [self::SAMPLE_STORED, 'read', 'provider'],
            '2026-11-07' => [self::SAMPLE_STORED, 'carried', 'provider'],
        ], $this->rows($addon));
        $carried = $this->store->onDay($addon, '2026-11-07');
        self::assertNotNull($carried);
        self::assertEquals(new \DateTimeImmutable('2026-11-06T03:41:12Z'), $carried->measuredAt(), 'carried with the time it was measured');
        self::assertSame('2026-11-07', array_key_last($this->rows($second)));
        self::assertSame([UsageReader::KIND_READ_FAILED, UsageReader::KIND_READ_FAILED], $this->kinds());
        self::assertNull($this->differences->recorded[0]['addonId']);
        self::assertStringContainsString('#' . $server, $this->differences->recorded[0]['detail']);
        self::assertCount(2, $this->log);
        self::assertStringContainsString('carry their last sizes', $this->log[0]);
    }

    public function testARecoveryIsPlacedOnItsMeasuredDayAndNeverBackfilled(): void
    {
        [$host, , $addon] = $this->scripted();
        $this->estate->answer($host, UsageEstate::document());
        $this->reader()->readAll();

        foreach (['2026-11-07', '2026-11-08'] as $day) {
            $this->at($day . ' 09:00');
            $this->estate->newProcess();
            $this->estate->answer($host, UsageEstate::unreachable($host));
            $this->reader()->readAll();
        }

        $this->at('2026-11-09 09:00');
        $this->estate->newProcess();
        $this->estate->answer($host, UsageEstate::withArchive(UsageEstate::GUID_EXAMPLE, [
            'stored_bytes' => 312 * self::GB, 'bytes_at_provider' => 312 * self::GB, 'stored_bytes_measured_at' => '2026-11-09T02:40:00Z',
        ]));
        $this->reader()->readAll();

        self::assertSame([
            '2026-11-06' => [self::SAMPLE_STORED, 'read', 'provider'],
            '2026-11-07' => [self::SAMPLE_STORED, 'carried', 'provider'],
            '2026-11-08' => [self::SAMPLE_STORED, 'carried', 'provider'],
            '2026-11-09' => [312 * self::GB, 'read', 'provider'],
        ], $this->rows($addon));
    }

    public function testAFigureMeasuredDuringTheOutageIsPlacedOnItsDayAndCarriedAfter(): void
    {
        [$host, , $addon] = $this->scripted();
        $this->estate->answer($host, UsageEstate::document());
        $this->reader()->readAll();
        foreach (['2026-11-07', '2026-11-08'] as $day) {
            $this->at($day . ' 09:00');
            $this->estate->newProcess();
            $this->estate->answer($host, UsageEstate::unreachable($host));
            $this->reader()->readAll();
        }

        // Plesk is back on the 9th, but its last measurement is of the 7th.
        $this->at('2026-11-09 09:00');
        $this->estate->newProcess();
        $this->estate->answer($host, UsageEstate::withArchive(UsageEstate::GUID_EXAMPLE, [
            'stored_bytes' => 205 * self::GB, 'bytes_at_provider' => 205 * self::GB, 'stored_bytes_measured_at' => '2026-11-07T02:40:00Z',
        ]));
        $this->reader()->readAll();

        self::assertSame([
            '2026-11-06' => [self::SAMPLE_STORED, 'read', 'provider'],
            '2026-11-07' => [205 * self::GB, 'read', 'provider'],
            '2026-11-08' => [205 * self::GB, 'carried', 'provider'],
            '2026-11-09' => [205 * self::GB, 'carried', 'provider'],
        ], $this->rows($addon));
    }

    public function testADomainMissingFromTheDocumentCarriesAndBeforeAnyReadingNothingIsWritten(): void
    {
        [$host, , $addon] = $this->scripted(UsageEstate::GUID_UNKNOWN);
        $this->estate->answer($host, UsageEstate::document());

        $run = $this->reader()->readAll();
        self::assertSame([], $this->rows($addon), 'nothing measured: no figure, never zero');
        self::assertSame([], $run->carried);

        $this->store->keep($addon, Reading::measured(40 * self::GB, Blocks::OWNER_PROVIDER, $this->now->modify('-1 day'), $this->now->modify('-1 day'), $this->zone));
        $run = $this->reader()->readAll();
        self::assertSame([$addon], $run->carried);
        self::assertSame([
            '2026-11-05' => [40 * self::GB, 'read', 'provider'],
            '2026-11-06' => [40 * self::GB, 'carried', 'provider'],
        ], $this->rows($addon));
    }

    public function testTheClientsOwnDestinationIsRecordedAsZero(): void
    {
        [$host, , $addon] = $this->scripted();
        $this->estate->answer($host, UsageEstate::withArchive(UsageEstate::GUID_EXAMPLE, [
            'destination_owner' => 'client', 'bytes_at_provider' => 0,
        ]));

        $this->reader()->readAll();

        self::assertSame(['2026-11-06' => [0, 'read', 'client']], $this->rows($addon));
        self::assertSame(0, $this->store->series($addon)->blocksOn('2026-11-06', Blocks::bytesForGb(100), 1));
        self::assertSame([], $this->differences->recorded);
    }

    public function testTheClientsOwnDestinationNeverMeasuredCountsFromTheDocument(): void
    {
        [$host, , $addon] = $this->scripted();
        $this->estate->answer($host, UsageEstate::withArchive(UsageEstate::GUID_EXAMPLE, [
            'destination_owner' => 'client', 'bytes_at_provider' => 0, 'stored_bytes' => 0, 'stored_bytes_measured_at' => null,
        ]));

        $this->reader()->readAll();

        $reading = $this->store->onDay($addon, '2026-11-06');
        self::assertNotNull($reading);
        self::assertSame([0, 'client'], [$reading->billedBytes(), $reading->owner()]);
        self::assertEquals(new \DateTimeImmutable('2026-11-06T04:00:00Z'), $reading->measuredAt(), 'the document\'s time');
    }

    public function testTheProvidersStorageNeverMeasuredRecordsNothing(): void
    {
        [$host, , $addon] = $this->scripted();
        $this->estate->answer($host, UsageEstate::withArchive(UsageEstate::GUID_EXAMPLE, [
            'stored_bytes' => 0, 'bytes_at_provider' => 0, 'stored_bytes_measured_at' => null,
        ]));

        $this->reader()->readAll();

        self::assertSame([], $this->rows($addon), 'an unmeasured archive is not billed as zero');
    }

    public function testTwoServersOneDown(): void
    {
        $up = UsageEstate::freshHost();
        $down = UsageEstate::freshHost();
        $upServer = $this->estate->server($up);
        $downServer = $this->estate->server($down);
        $onUp = $this->estate->addon($upServer, UsageEstate::GUID_EXAMPLE);
        $onDown = $this->estate->addon($downServer, UsageEstate::GUID_SHOP, 'shop.example.test');
        $this->useTransport($this->estate);
        $this->estate->answer($up, UsageEstate::document());
        $this->estate->answer($down, UsageEstate::document());
        $this->reader()->readAll();

        $this->at('2026-11-07 09:00');
        $this->estate->newProcess();
        $this->estate->answer($up, UsageEstate::withArchive(UsageEstate::GUID_EXAMPLE, [
            'stored_bytes' => 150 * self::GB, 'bytes_at_provider' => 150 * self::GB, 'stored_bytes_measured_at' => '2026-11-07T02:40:00Z',
        ]));
        $this->estate->answer($down, UsageEstate::unreachable($down));
        $run = $this->reader()->readAll();

        self::assertSame([$upServer], $run->serversRead);
        self::assertSame([$downServer], array_keys($run->serversFailed));
        self::assertSame([150 * self::GB, 'read', 'provider'], $this->rows($onUp)['2026-11-07']);
        self::assertSame([1_932_735_283, 'carried', 'provider'], $this->rows($onDown)['2026-11-07']);
    }

    public function testTwoReadsOnADayKeepTheHigherWhenTheSecondIsLower(): void
    {
        [$host, , $addon] = $this->scripted();
        $this->estate->answer($host, UsageEstate::document());
        $this->reader()->readAll();

        $this->at('2026-11-06 18:00');
        $this->estate->answer($host, UsageEstate::withArchive(UsageEstate::GUID_EXAMPLE, [
            'stored_bytes' => 120 * self::GB, 'bytes_at_provider' => 120 * self::GB, 'stored_bytes_measured_at' => '2026-11-06T15:00:00Z',
        ]));
        $run = $this->reader()->readAll();

        self::assertSame([], $run->measured);
        self::assertSame(['2026-11-06' => [self::SAMPLE_STORED, 'read', 'provider']], $this->rows($addon));
        $kept = $this->store->onDay($addon, '2026-11-06');
        self::assertNotNull($kept);
        self::assertEquals(new \DateTimeImmutable('2026-11-06T03:41:12Z'), $kept->measuredAt());
    }

    public function testADomainWhoseIdAndNameChangedIsStillFoundByItsGuid(): void
    {
        [$host, , $addon] = $this->scripted();
        $this->estate->answer($host, UsageEstate::withArchive(
            UsageEstate::GUID_EXAMPLE,
            [],
            ['id' => '99', 'name' => 'renamed.example.test'],
        ));

        $this->reader()->readAll();

        self::assertSame(['2026-11-06' => [self::SAMPLE_STORED, 'read', 'provider']], $this->rows($addon));
    }

    public function testADomainOfTheSameNameAndIdUnderAnotherGuidIsNeverTaken(): void
    {
        [$host, , $addon] = $this->scripted();
        // The bound domain is gone; a new domain took its name and id.
        $this->estate->answer($host, UsageEstate::withArchive(UsageEstate::GUID_EXAMPLE, [], ['guid' => UsageEstate::GUID_UNKNOWN]));

        $this->reader()->readAll();

        self::assertSame([], $this->rows($addon));
        $binding = (new CapsuleRepository($this->db))->binding($addon);
        self::assertNotNull($binding);
        self::assertNull($binding->archiveId, 'nor its archive id');
    }

    public function testTheArchiveIdIsFilledFromTheEntry(): void
    {
        [$host, , $addon] = $this->scripted();
        $this->estate->answer($host, UsageEstate::document());

        $this->reader()->readAll();

        $binding = (new CapsuleRepository($this->db))->binding($addon);
        self::assertNotNull($binding);
        self::assertSame('a3f9c2e17b4d5a608', $binding->archiveId);
        self::assertSame(BindingRow::BOUND, $binding->state);
        self::assertSame(UsageEstate::GUID_EXAMPLE, $binding->domainGuid);
        self::assertSame($addon, (new CapsuleRepository($this->db))->guidHolder(UsageEstate::GUID_EXAMPLE), 'the lock is kept');
    }

    public function testADifferentArchiveIdIsRecordedNotWrittenOver(): void
    {
        [$host, , $addon] = $this->scripted(archiveId: 'a0000000000000001');
        $this->estate->answer($host, UsageEstate::document());

        $this->reader()->readAll();

        $binding = (new CapsuleRepository($this->db))->binding($addon);
        self::assertNotNull($binding);
        self::assertSame('a0000000000000001', $binding->archiveId);
        self::assertSame([UsageReader::KIND_ARCHIVE_CHANGED], $this->kinds());
        self::assertSame(UsageReader::GROUP_DOMAINS, $this->differences->recorded[0]['group']);
        self::assertSame(['2026-11-06' => [self::SAMPLE_STORED, 'read', 'provider']], $this->rows($addon), 'the GUID still bills');
    }

    public function testABlockedEntryCarriesItsLastFigure(): void
    {
        [$host, , $addon] = $this->scripted(UsageEstate::GUID_TWIN);
        $this->store->keep($addon, Reading::measured(40 * self::GB, Blocks::OWNER_PROVIDER, $this->now->modify('-1 day'), $this->now->modify('-1 day'), $this->zone));
        $this->estate->answer($host, UsageEstate::document());

        $this->reader()->readAll();

        self::assertSame([
            '2026-11-05' => [40 * self::GB, 'read', 'provider'],
            '2026-11-06' => [40 * self::GB, 'carried', 'provider'],
        ], $this->rows($addon), 'its zero sizes are never billed');
        $binding = (new CapsuleRepository($this->db))->binding($addon);
        self::assertNotNull($binding);
        self::assertNull($binding->archiveId);
    }

    public function testABlockedEntryOnTheClientsOwnDestinationCarriesTheLastFigure(): void
    {
        [$host, , $addon] = $this->scripted(UsageEstate::GUID_TWIN);
        $this->store->keep($addon, Reading::measured(40 * self::GB, Blocks::OWNER_PROVIDER, $this->now->modify('-1 day'), $this->now->modify('-1 day'), $this->zone));
        $this->estate->answer($host, UsageEstate::withArchive(UsageEstate::GUID_TWIN, ['destination_owner' => 'client']));

        $run = $this->reader()->readAll();

        self::assertSame([], $run->measured);
        self::assertSame([
            '2026-11-05' => [40 * self::GB, 'read', 'provider'],
            '2026-11-06' => [40 * self::GB, 'carried', 'provider'],
        ], $this->rows($addon), 'no zero is written for a blocked archive');
    }

    public function testABlockedEntryWithAMeasuredSizeCarriesTheLastFigure(): void
    {
        [$host, , $addon] = $this->scripted(UsageEstate::GUID_TWIN);
        $this->store->keep($addon, Reading::measured(40 * self::GB, Blocks::OWNER_PROVIDER, $this->now->modify('-1 day'), $this->now->modify('-1 day'), $this->zone));
        $this->estate->answer($host, UsageEstate::withArchive(UsageEstate::GUID_TWIN, [
            'stored_bytes' => 7 * self::GB, 'bytes_at_provider' => 7 * self::GB, 'stored_bytes_measured_at' => '2026-11-06T02:00:00Z',
        ]));

        $run = $this->reader()->readAll();

        self::assertSame([], $run->measured);
        self::assertSame([40 * self::GB, 'carried', 'provider'], $this->rows($addon)['2026-11-06']);
    }

    public function testAFigureMeasuredBeforeTheAddonsAssumptionBillsFromTheAssumptionsDay(): void
    {
        // Created on the 6th; the archive was last measured on the 5th and
        // stays frozen, so Plesk gives that figure every day.
        [$host, , $addon] = $this->scripted();
        $this->store->keep($addon, Reading::assumed(Blocks::OWNER_PROVIDER, new \DateTimeImmutable('2026-11-06 08:00', $this->zone), $this->zone));
        $days = ['2026-11-06', '2026-11-07', '2026-11-08', '2026-11-09', '2026-11-10', '2026-11-11'];
        foreach ($days as $day) {
            $this->at($day . ' 09:00');
            $this->estate->newProcess();
            $this->estate->answer($host, UsageEstate::withArchive(UsageEstate::GUID_EXAMPLE, [
                'stored_bytes' => 500 * self::GB, 'bytes_at_provider' => 500 * self::GB, 'stored_bytes_measured_at' => '2026-11-05T10:00:00Z',
            ]));
            $this->reader()->readAll();
        }

        $series = $this->store->series($addon);
        self::assertSame([500 * self::GB, 'read', 'provider'], $this->rows($addon)['2026-11-05']);
        foreach ($days as $day) {
            self::assertSame([500 * self::GB, 'carried', 'provider'], $this->rows($addon)[$day], $day);
            self::assertSame(5, $series->blocksOn($day, Blocks::bytesForGb(100), 1), $day);
        }
        $stale = array_values(array_filter($this->differences->recorded, static fn (array $d): bool => $d['kind'] === UsageReader::KIND_STALE));
        self::assertNotSame([], $stale);
        self::assertStringContainsString('last measured on 2026-11-05, 6 days ago', $stale[array_key_last($stale)]['detail']);
    }

    public function testAnAssumptionMadeAfterTheFigureWasReadNeverReplacesIt(): void
    {
        // The domain was archived before the addon: the 5th's read finds
        // 500 GB, frozen from then on. The addon is created on the 6th
        // before that day's cron, and every later read repeats the 5th.
        [$host, , $addon] = $this->scripted();
        $frozen = UsageEstate::withArchive(UsageEstate::GUID_EXAMPLE, [
            'stored_bytes' => 500 * self::GB, 'bytes_at_provider' => 500 * self::GB, 'stored_bytes_measured_at' => '2026-11-05T10:00:00Z',
        ]);
        $this->at('2026-11-05 11:00');
        $this->estate->answer($host, $frozen);
        $this->reader()->readAll();
        self::assertFalse(
            $this->store->keep($addon, Reading::assumed(Blocks::OWNER_PROVIDER, new \DateTimeImmutable('2026-11-06 07:00', $this->zone), $this->zone)),
            'the assumption stands only before the first measured figure'
        );
        $days = ['2026-11-06', '2026-11-07', '2026-11-08', '2026-11-09', '2026-11-10'];
        foreach ($days as $day) {
            $this->at($day . ' 09:00');
            $this->estate->newProcess();
            $this->reader()->readAll();
        }

        $series = $this->store->series($addon);
        self::assertSame([500 * self::GB, 'read', 'provider'], $this->rows($addon)['2026-11-05']);
        foreach ($days as $day) {
            self::assertSame([500 * self::GB, 'carried', 'provider'], $this->rows($addon)[$day], $day);
            self::assertSame(5, $series->blocksOn($day, Blocks::bytesForGb(100), 1), $day);
        }
        $stale = array_values(array_filter($this->differences->recorded, static fn (array $d): bool => $d['kind'] === UsageReader::KIND_STALE));
        self::assertNotSame([], $stale);
        self::assertStringContainsString('last measured on 2026-11-05, 5 days ago', $stale[array_key_last($stale)]['detail']);
    }

    public function testASwitchToTheClientsOwnDestinationAfterAnOutageNeverZeroesTheCarriedDays(): void
    {
        [$host, , $addon] = $this->scripted();
        $this->estate->answer($host, UsageEstate::withArchive(UsageEstate::GUID_EXAMPLE, [
            'stored_bytes' => 300 * self::GB, 'bytes_at_provider' => 300 * self::GB, 'stored_bytes_measured_at' => '2026-11-06T02:00:00Z',
        ]));
        $this->reader()->readAll();
        foreach (['2026-11-07', '2026-11-08', '2026-11-09', '2026-11-10'] as $day) {
            $this->at($day . ' 09:00');
            $this->estate->newProcess();
            $this->estate->answer($host, UsageEstate::unreachable($host));
            $this->reader()->readAll();
        }

        // Back on the 11th: the archive is now on the client's own
        // destination, its size last measured on the 7th.
        $this->at('2026-11-11 09:00');
        $this->estate->newProcess();
        $document = UsageEstate::withArchive(UsageEstate::GUID_EXAMPLE, [
            'destination_owner' => 'client', 'bytes_at_provider' => 0, 'stored_bytes_measured_at' => '2026-11-07T02:00:00Z',
        ]);
        $document['generated'] = '2026-11-11T07:30:00Z';
        $this->estate->answer($host, $document);
        $this->reader()->readAll();

        self::assertSame([
            '2026-11-06' => [300 * self::GB, 'read', 'provider'],
            '2026-11-07' => [300 * self::GB, 'carried', 'provider'],
            '2026-11-08' => [300 * self::GB, 'carried', 'provider'],
            '2026-11-09' => [300 * self::GB, 'carried', 'provider'],
            '2026-11-10' => [300 * self::GB, 'carried', 'provider'],
            '2026-11-11' => [0, 'read', 'client'],
        ], $this->rows($addon));
        $reading = $this->store->onDay($addon, '2026-11-11');
        self::assertNotNull($reading);
        self::assertEquals(new \DateTimeImmutable('2026-11-11T07:30:00Z'), $reading->measuredAt(), 'the document\'s time');
    }

    public function testTheClientsOwnDestinationInADocumentFromTheFutureCountsFromTheRead(): void
    {
        [$host, , $addon] = $this->scripted();
        $document = UsageEstate::withArchive(UsageEstate::GUID_EXAMPLE, ['destination_owner' => 'client', 'bytes_at_provider' => 0]);
        $document['generated'] = '2026-11-06T23:30:00Z';
        $this->estate->answer($host, $document);

        $this->reader()->readAll();

        $reading = $this->store->onDay($addon, '2026-11-06');
        self::assertNotNull($reading);
        self::assertEquals($this->now, $reading->measuredAt());
    }

    // ---- the billed size ----

    public function testBytesAtProviderDifferingFromStoredIsRecordedAndTheHigherBilled(): void
    {
        [$host, , $addon] = $this->scripted();
        $this->estate->answer($host, UsageEstate::withArchive(UsageEstate::GUID_EXAMPLE, ['bytes_at_provider' => 100 * self::GB]));

        $this->reader()->readAll();

        self::assertSame([UsageReader::KIND_PROVIDER_BYTES], $this->kinds());
        self::assertSame(UsageReader::GROUP_READINGS, $this->differences->recorded[0]['group']);
        self::assertSame($addon, $this->differences->recorded[0]['addonId']);
        self::assertSame(['2026-11-06' => [self::SAMPLE_STORED, 'read', 'provider']], $this->rows($addon));

        $this->at('2026-11-06 18:00');
        $this->estate->answer($host, UsageEstate::withArchive(UsageEstate::GUID_EXAMPLE, [
            'bytes_at_provider' => 312 * self::GB, 'stored_bytes_measured_at' => '2026-11-06T15:00:00Z',
        ]));
        $this->reader()->readAll();
        self::assertSame(['2026-11-06' => [312 * self::GB, 'read', 'provider']], $this->rows($addon));
    }

    public function testBytesAtProviderOnTheClientsOwnDestinationIsRecordedAndNotBilled(): void
    {
        [$host, , $addon] = $this->scripted();
        $this->estate->answer($host, UsageEstate::withArchive(UsageEstate::GUID_EXAMPLE, ['destination_owner' => 'client']));

        $this->reader()->readAll();

        self::assertSame([UsageReader::KIND_PROVIDER_BYTES], $this->kinds());
        self::assertSame(['2026-11-06' => [0, 'read', 'client']], $this->rows($addon));
    }

    public function testArchivedSizeIsBilledWhenTheSettingSaysSo(): void
    {
        $this->setting('archive_billed_size', 'archived');
        [$host, , $addon] = $this->scripted();
        $this->estate->answer($host, UsageEstate::withArchive(UsageEstate::GUID_EXAMPLE, ['archived_bytes_measured_at' => '2026-11-06T02:00:00Z']));

        $this->reader()->readAll();

        self::assertSame(['2026-11-06' => [165_000_000_000, 'read', 'provider']], $this->rows($addon));
        $reading = $this->store->onDay($addon, '2026-11-06');
        self::assertNotNull($reading);
        self::assertEquals(new \DateTimeImmutable('2026-11-06T02:00:00Z'), $reading->measuredAt(), 'with its own measured time');
    }

    public function testAnUnreadableBilledSizeSettingCarriesTheLastFigure(): void
    {
        $this->setting('archive_billed_size', 'both');
        [$host, , $addon] = $this->scripted();
        $this->store->keep($addon, Reading::measured(40 * self::GB, Blocks::OWNER_PROVIDER, $this->now->modify('-1 day'), $this->now->modify('-1 day'), $this->zone));
        $this->estate->answer($host, UsageEstate::document());

        $this->reader()->readAll();

        self::assertSame([40 * self::GB, 'carried', 'provider'], $this->rows($addon)['2026-11-06']);
        self::assertSame([UsageReader::KIND_READ_SKIPPED], $this->kinds(), 'once for the run, not once per addon');
        self::assertSame(UsageReader::GROUP_READINGS, $this->differences->recorded[0]['group']);
        self::assertNull($this->differences->recorded[0]['addonId']);
        self::assertStringContainsString('Billed size "both"', $this->differences->recorded[0]['detail']);
    }

    public function testAnUnreadableBilledSizeSettingIsRecordedOncePerRun(): void
    {
        $this->setting('archive_billed_size', 'both');
        $host = UsageEstate::freshHost();
        $server = $this->estate->server($host);
        $this->estate->addon($server, UsageEstate::GUID_EXAMPLE);
        $this->estate->addon($server, UsageEstate::GUID_SHOP, 'shop.example.test');
        $this->useTransport($this->estate);
        $this->estate->answer($host, UsageEstate::document());

        $this->reader()->readAll();

        self::assertSame([UsageReader::KIND_READ_SKIPPED], $this->kinds());
    }

    public function testAnUnknownDestinationOwnerRecordsNothingNew(): void
    {
        [$host, , $addon] = $this->scripted();
        $this->estate->answer($host, UsageEstate::withArchive(UsageEstate::GUID_EXAMPLE, ['destination_owner' => 'partner']));

        $this->reader()->readAll();

        self::assertSame([], $this->rows($addon));
        self::assertSame([UsageReader::KIND_UNKNOWN_OWNER], $this->kinds());
    }

    public function testAMeasuredTimeAfterTheReadIsTakenAsTheTimeOfTheRead(): void
    {
        $this->at('2026-11-06 00:30');
        [$host, , $addon] = $this->scripted();
        // 23:50 UTC on the 6th is the 7th in Berlin, a day the cron has not reached.
        $this->estate->answer($host, UsageEstate::withArchive(UsageEstate::GUID_EXAMPLE, ['stored_bytes_measured_at' => '2026-11-06T23:50:00Z']));

        $this->reader()->readAll();

        self::assertSame(['2026-11-06' => [self::SAMPLE_STORED, 'read', 'provider']], $this->rows($addon));
    }

    // ---- stale readings ----

    public function testAFigureMeasuredMoreThanTheAlertDaysAgoIsStaleOncePerDay(): void
    {
        [$host, , $addon] = $this->scripted();
        $this->estate->answer($host, UsageEstate::document());
        $this->reader()->readAll();

        // Measured on the 6th; three days later it is not yet stale.
        $this->at('2026-11-09 09:00');
        $this->reader()->readAll();
        self::assertSame([], $this->kinds());

        $this->at('2026-11-10 09:00');
        $this->reader()->readAll();
        self::assertSame([UsageReader::KIND_STALE], $this->kinds());
        self::assertSame($addon, $this->differences->recorded[0]['addonId']);
        self::assertStringContainsString('last measured on 2026-11-06, 4 days ago', $this->differences->recorded[0]['detail']);
        self::assertSame([self::SAMPLE_STORED, 'carried', 'provider'], $this->rows($addon)['2026-11-10'], 'still billed');
    }

    public function testTheStaleAlertFollowsTheSetting(): void
    {
        $this->setting('stale_alert_days', '1');
        [$host, , $addon] = $this->scripted();
        $this->estate->answer($host, UsageEstate::document());
        $this->reader()->readAll();

        $this->at('2026-11-08 09:00');
        $this->reader()->readAll();

        self::assertSame([UsageReader::KIND_STALE], $this->kinds());
        self::assertSame($addon, $this->differences->recorded[0]['addonId']);
    }

    // ---- which addons ----

    public function testOnlyLiveBindingsInScopeAreRead(): void
    {
        $this->setting('scope_client_ids', '301');
        $host = UsageEstate::freshHost();
        $server = $this->estate->server($host);
        $inScope = $this->estate->addon($server, UsageEstate::GUID_EXAMPLE);
        $outOfScope = $this->estate->addon($server, UsageEstate::GUID_SHOP, 'shop.example.test', 302);
        $ended = $this->estate->addon($server, '5e6f7a8b-9c0d-4e1f-8a2b-3c4d5e6f7a8b', 'old.example.test', 301, BindingRow::ENDED);
        $this->useTransport($this->estate);
        $this->estate->answer($host, UsageEstate::document());

        $this->reader()->readAll();

        self::assertNotSame([], $this->rows($inScope));
        self::assertSame([], $this->rows($outOfScope));
        self::assertSame([], $this->rows($ended));
    }

    public function testAScopeThatCannotBeReadReadsNothing(): void
    {
        $this->setting('scope_client_ids', '301,abc');
        [$host, , $addon] = $this->scripted();
        $this->estate->answer($host, UsageEstate::document());

        $run = $this->reader()->readAll();

        self::assertSame([], $this->estate->calls);
        self::assertSame([], $run->serversRead);
        self::assertSame([], $this->rows($addon));
        self::assertSame([UsageReader::KIND_READ_SKIPPED], $this->kinds());
        self::assertSame(UsageReader::GROUP_READINGS, $this->differences->recorded[0]['group']);
        self::assertNull($this->differences->recorded[0]['addonId']);
        self::assertStringContainsString('Only these clients "301,abc"', $this->differences->recorded[0]['detail']);
        self::assertStringContainsString('No usage is read', $this->differences->recorded[0]['detail']);
    }

    public function testADifferencesTableThatCannotBeWrittenStopsNoReading(): void
    {
        $down = UsageEstate::freshHost();
        $up = UsageEstate::freshHost();
        $downServer = $this->estate->server($down);
        $upServer = $this->estate->server($up);
        $onDown = $this->estate->addon($downServer, UsageEstate::GUID_SHOP, 'shop.example.test');
        $onUp = $this->estate->addon($upServer, UsageEstate::GUID_EXAMPLE);
        $this->store->keep($onDown, Reading::measured(40 * self::GB, Blocks::OWNER_PROVIDER, $this->now->modify('-1 day'), $this->now->modify('-1 day'), $this->zone));
        $this->useTransport($this->estate);
        $this->estate->answer($down, UsageEstate::unreachable($down));
        // A difference on the server that answers, too.
        $this->estate->answer($up, UsageEstate::withArchive(UsageEstate::GUID_EXAMPLE, ['bytes_at_provider' => 100 * self::GB]));

        $run = $this->reader(new RecordedDifferences(new \RuntimeException('no such table: mod_relical_differences')))->readAll();

        self::assertSame([$downServer], array_keys($run->serversFailed));
        self::assertSame([$upServer], $run->serversRead);
        self::assertSame([], $run->faults);
        self::assertSame([40 * self::GB, 'carried', 'provider'], $this->rows($onDown)['2026-11-06']);
        self::assertSame(['2026-11-06' => [self::SAMPLE_STORED, 'read', 'provider']], $this->rows($onUp));
        $unrecorded = array_values(array_filter($this->log, static fn (string $line): bool => str_contains($line, 'no such table')));
        self::assertCount(2, $unrecorded, 'each difference that could not be recorded is logged');
        self::assertStringContainsString(UsageReader::KIND_READ_FAILED, $unrecorded[0]);
        self::assertStringContainsString(UsageReader::KIND_PROVIDER_BYTES, $unrecorded[1]);
    }

    public function testAFaultOnOneAddonIsLoggedWhenItCannotBeRecorded(): void
    {
        [$host, $server, $broken] = $this->scripted();
        $fine = $this->estate->addon($server, UsageEstate::GUID_SHOP, 'shop.example.test');
        $this->db->table('mod_relical_readings')->insert([
            'addon_id' => $broken, 'day' => '2026-11-06', 'billed_bytes' => 1, 'destination_owner' => 'provider',
            'measured_at' => '2026-11-06 01:00:00', 'read_at' => '2026-11-06 01:00:00', 'source' => 'guessed',
        ]);
        $this->estate->answer($host, UsageEstate::document());

        $run = $this->reader(new RecordedDifferences(new \RuntimeException('no such table: mod_relical_differences')))->readAll();

        self::assertSame([$broken], array_keys($run->faults));
        self::assertSame([1_932_735_283, 'read', 'provider'], $this->rows($fine)['2026-11-05']);
        $unrecorded = array_values(array_filter($this->log, static fn (string $line): bool => str_contains($line, UsageReader::KIND_NOT_RECORDED)));
        self::assertCount(1, $unrecorded);
        self::assertStringContainsString('#' . $broken, $unrecorded[0]);
    }

    public function testABindingMovedToAnotherServerDuringTheRunTakesNoFigureFromTheOldOne(): void
    {
        $old = UsageEstate::freshHost();
        $oldServer = $this->estate->server($old);
        $newServer = $this->estate->server(UsageEstate::freshHost());
        $addon = $this->estate->addon($oldServer, UsageEstate::GUID_EXAMPLE);
        $this->estate->answer($old, UsageEstate::document());
        $db = $this->db;
        $estate = $this->estate;
        // The domain moves while the old server answers: after the run
        // listed the addon on it and before its binding is locked. The old
        // server still lists the domain under the same GUID.
        $this->useTransport(new class ($estate, $db, $addon, $newServer) implements HttpTransportInterface {
            public function __construct(
                private readonly UsageEstate $estate,
                private readonly Connection $db,
                private readonly int $addon,
                private readonly int $newServer,
            ) {
            }

            public function post(\WHMCS\Module\Server\Relical\Api\Credentials $credentials, string $packet): string
            {
                $answer = $this->estate->post($credentials, $packet);
                $this->db->table('mod_relical_bindings')->where('addon_id', $this->addon)->update(['server_id' => $this->newServer]);

                return $answer;
            }
        });

        $run = $this->reader()->readAll();

        self::assertSame([$old], $this->estate->calls);
        self::assertSame([$oldServer], $run->serversRead);
        self::assertSame([], $run->measured);
        self::assertSame([], $this->rows($addon), 'nothing from the old server\'s document');
        self::assertSame([], $run->faults);
    }

    public function testNoLiveBindingMeansNoCall(): void
    {
        $host = UsageEstate::freshHost();
        $server = $this->estate->server($host);
        $this->estate->addon($server, UsageEstate::GUID_EXAMPLE, state: BindingRow::RELEASED);
        $this->useTransport($this->estate);

        $run = $this->reader()->readAll();

        self::assertSame([], $this->estate->calls);
        self::assertEquals(new UsageRun(), $run);
    }

    public function testAServerRecordThatCannotBeResolvedCarries(): void
    {
        [$host, $server, $addon] = $this->scripted();
        $this->estate->answer($host, UsageEstate::document());
        $this->reader()->readAll();
        $this->db->table('tblservers')->where('id', $server)->update(['password' => '']);
        $this->at('2026-11-07 09:00');
        $whmcs = new CapsuleRepository($this->db);
        $reader = new UsageReader(
            $whmcs,
            $this->store,
            $this->differences,
            new ServerResolver($whmcs, [], static fn (string $encrypted): string => ''),
            $this->zone,
            fn (): \DateTimeImmutable => $this->now,
            function (string $line): void {
                $this->log[] = $line;
            },
        );

        $run = $reader->readAll();

        self::assertArrayHasKey($server, $run->serversFailed);
        self::assertStringContainsString('no Plesk secret key', $run->serversFailed[$server]);
        self::assertSame([self::SAMPLE_STORED, 'carried', 'provider'], $this->rows($addon)['2026-11-07']);
    }

    public function testAFaultOnOneAddonLeavesTheOthersRead(): void
    {
        [$host, $server, $broken] = $this->scripted();
        $fine = $this->estate->addon($server, UsageEstate::GUID_SHOP, 'shop.example.test');
        $this->db->table('mod_relical_readings')->insert([
            'addon_id' => $broken, 'day' => '2026-11-06', 'billed_bytes' => 1, 'destination_owner' => 'provider',
            'measured_at' => '2026-11-06 01:00:00', 'read_at' => '2026-11-06 01:00:00', 'source' => 'guessed',
        ]);
        $this->estate->answer($host, UsageEstate::document());

        $run = $this->reader()->readAll();

        self::assertSame([$broken], array_keys($run->faults));
        self::assertSame([UsageReader::KIND_NOT_RECORDED], $this->kinds());
        self::assertSame($broken, $this->differences->recorded[0]['addonId']);
        self::assertSame([1_932_735_283, 'read', 'provider'], $this->rows($fine)['2026-11-05']);
    }

    // ---- the refresh before invoices ----

    public function testTheRefreshReadsOnlyWhenTheDaysFigureIsMissingOrOld(): void
    {
        [$host, $server] = $this->scripted();
        $this->estate->answer($host, UsageEstate::document());

        $first = $this->reader()->refresh();
        self::assertSame([$server], $first->serversRead, 'no row for today');

        $this->at('2026-11-06 14:59');
        $second = $this->reader()->refresh();
        self::assertSame([$server], $second->serversSkipped, 'read under six hours ago');
        self::assertSame([$host], $this->estate->calls);

        $this->at('2026-11-06 15:01');
        $third = $this->reader()->refresh();
        self::assertSame([$server], $third->serversRead, 'read over six hours ago');
        self::assertSame([$host, $host], $this->estate->calls);
    }

    public function testTheRefreshReadsAgainWhenTheDayOnlyCarries(): void
    {
        [$host, $server, $addon] = $this->scripted();
        $this->store->keep($addon, Reading::measured(40 * self::GB, Blocks::OWNER_PROVIDER, $this->now->modify('-1 day'), $this->now->modify('-1 day'), $this->zone));
        $this->estate->answer($host, UsageEstate::unreachable($host));
        $this->reader()->readAll();
        self::assertSame([40 * self::GB, 'carried', 'provider'], $this->rows($addon)['2026-11-06']);

        // Invoices are generated in another process an hour later.
        $this->at('2026-11-06 10:00');
        $this->estate->newProcess();
        $this->estate->answer($host, UsageEstate::document());
        $run = $this->reader()->refresh();

        self::assertSame([$server], $run->serversRead);
        self::assertSame([self::SAMPLE_STORED, 'read', 'provider'], $this->rows($addon)['2026-11-06']);
    }
}
