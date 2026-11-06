<?php

declare(strict_types=1);

namespace Relical\Whmcs\Tests\Module;

use Illuminate\Database\Connection;
use Relical\Whmcs\Tests\Stubs\ActivityLog;
use Relical\Whmcs\Tests\Stubs\HookRegistry;
use Relical\Whmcs\Tests\Stubs\LocalApi;
use Relical\Whmcs\Tests\Support\BillingLedger;
use Relical\Whmcs\Tests\Support\FakeRelicalPlesk;
use Relical\Whmcs\Tests\Support\SqliteCapsule;
use Relical\Whmcs\Tests\Support\UsageEstate;
use WHMCS\Module\Server\Relical\Api\HttpTransportInterface;
use WHMCS\Module\Server\Relical\Billing\Blocks;
use WHMCS\Module\Server\Relical\Billing\ChargePlan;
use WHMCS\Module\Server\Relical\Billing\Day;
use WHMCS\Module\Server\Relical\Billing\ReadingStore;
use WHMCS\Module\Server\Relical\Billing\SlotGrid;
use WHMCS\Module\Server\Relical\Billing\Terms;
use WHMCS\Module\Server\Relical\Billing\UsageReader;
use WHMCS\Module\Server\Relical\Support\Factory;
use WHMCS\Module\Server\Relical\Support\HookGuard;
use WHMCS\Module\Server\Relical\Whmcs\Schema;

/**
 * The usage reads through the hooks WHMCS fires (plan W13, D3.1):
 * PreCronJob reads every server, PreInvoicingGenerateInvoiceItems reads
 * again what has no fresh measured figure, and a fault never reaches
 * WHMCS. The acceptance is example 4 of D3: Plesk unreachable for 19 days,
 * played as one WHMCS cron run a day against the fake Relical for Plesk,
 * then billed by the charge planner from the readings the hooks wrote.
 */
final class UsageHooksTest extends ModuleTestCase
{
    private const GB = 1_000_000_000;

    private const ZONE = 'Europe/Berlin';

    private Connection $db;

    private string $previousZone;

    private \DateTimeImmutable $now;

    private FakeRelicalPlesk $fake;

    private UsageEstate $estate;

    private int $addon;

    protected function setUp(): void
    {
        parent::setUp();
        $this->previousZone = date_default_timezone_get();
        date_default_timezone_set(self::ZONE);
        $this->db = SqliteCapsule::connection();
        Schema::install($this->db);
        $this->estate = new UsageEstate($this->db);
        $this->addon = $this->estate->addon($this->estate->server(UsageEstate::freshHost()), UsageEstate::GUID_EXAMPLE);
        LocalApi::answer('DecryptPassword', ['result' => 'success', 'password' => FakeRelicalPlesk::ADMIN_KEY]);
        $this->fake = FakeRelicalPlesk::sampleServer();
        $fake = $this->fake;
        Factory::$transportFactory = static fn (): HttpTransportInterface => $fake;
        Factory::$clock = fn (): \DateTimeImmutable => $this->now;
        $this->now = new \DateTimeImmutable('2026-11-06 09:00', new \DateTimeZone(self::ZONE));
        $this->loadHooks();
    }

    protected function tearDown(): void
    {
        date_default_timezone_set($this->previousZone);
        parent::tearDown();
    }

    private function store(): ReadingStore
    {
        return new ReadingStore($this->db, new \DateTimeZone(self::ZONE));
    }

    /** @return array<string, array{int, string}> day => [bytes, source] */
    private function rows(): array
    {
        $out = [];
        foreach ($this->store()->series($this->addon)->all() as $reading) {
            $out[$reading->day()] = [$reading->billedBytes(), $reading->source()];
        }

        return $out;
    }

    /** @return list<string> the days with a difference of $kind */
    private function differenceDays(string $kind): array
    {
        return array_map('strval', $this->db->table('mod_relical_differences')->where('kind', $kind)->orderBy('day')->pluck('day')->all());
    }

    public function testPreCronJobRecordsTheDaysReading(): void
    {
        $answers = HookRegistry::fire('PreCronJob', []);

        self::assertSame([null], $answers);
        self::assertSame(['2026-11-06' => [141_733_920_768, 'read']], $this->rows());
        self::assertSame(['DecryptPassword'], array_column(LocalApi::calls(), 'command'));
        self::assertSame([], ActivityLog::messages());
    }

    public function testPreInvoicingReadsOnlyWithoutAFreshMeasuredFigure(): void
    {
        HookRegistry::fire('PreInvoicingGenerateInvoiceItems', []);
        self::assertCount(1, $this->fake->calls());

        $this->now = $this->now->modify('+1 hour');
        HookRegistry::fire('PreInvoicingGenerateInvoiceItems', []);
        self::assertCount(1, $this->fake->calls(), 'read an hour ago');

        $this->now = $this->now->modify('+6 hours');
        HookRegistry::fire('PreInvoicingGenerateInvoiceItems', []);
        self::assertCount(2, $this->fake->calls());
        self::assertSame(['2026-11-06' => [141_733_920_768, 'read']], $this->rows());
    }

    public function testAFaultIsCaughtLoggedAndRecordedAndWhmcsGoesOn(): void
    {
        $this->db->getSchemaBuilder()->drop('tblhostingaddons');

        $answers = HookRegistry::fire('PreCronJob', []);

        self::assertSame([null], $answers);
        self::assertCount(1, ActivityLog::messages());
        self::assertStringContainsString('the PreCronJob hook stopped on an error and WHMCS went on', ActivityLog::messages()[0]);
        $row = (array) $this->db->table('mod_relical_differences')->first();
        self::assertSame(HookGuard::DIFFERENCE_GROUP, (int) $row['group']);
        self::assertSame(HookGuard::DIFFERENCE_KIND, $row['kind']);
        self::assertSame('2026-11-06', $row['day']);
    }

    /**
     * Example 4 of D3: slots 03/03-02/04 and 03/04-02/05 are each advanced
     * at 3 blocks (296 GB) by the invoices of 24 February and 27 March.
     * Reads fail from 10 to 28 March; 296 GB is carried and the
     * administrator is told on 13 March (stale by measured time). The read
     * of 29 March gives 312 GB (4 blocks), placed on 29 March and not
     * backfilled. The invoice of 26 April (for 03/05-02/06) carries addon
     * R85, storage R40 and two top-ups of R10: R145.
     */
    public function testExampleFourPleskUnreachableThroughTheHooks(): void
    {
        $zone = new \DateTimeZone(self::ZONE);
        $ledger = new BillingLedger($zone, [new Terms(
            1,
            new \DateTimeImmutable('2027-01-01 00:00', $zone),
            Blocks::bytesForGb(100),
            1,
            ['XTS' => ['block_cents' => 1000, 'recovery_cents' => null, 'source' => 'setting', 'rate' => null]],
        )], 'XTS');
        $invoices = [];

        for ($day = '2027-02-08'; strcmp($day, '2027-04-26') <= 0; $day = Day::addDays($day, 1)) {
            // The core measures every night; during the outage the module cannot see it.
            $stored = match (true) {
                strcmp($day, '2027-03-15') < 0 => 296 * self::GB,
                strcmp($day, '2027-04-03') < 0 => 312 * self::GB,
                default => 318 * self::GB,
            };
            $this->fake->setSizes(UsageEstate::GUID_EXAMPLE, $stored + 20 * self::GB, $stored, $day . 'T02:40:00Z');

            // One WHMCS cron run a day, each its own process.
            $this->estate->newProcess();
            if (strcmp($day, '2027-03-10') >= 0 && strcmp($day, '2027-03-28') <= 0) {
                $this->fake->failNext(FakeRelicalPlesk::FAULT_TIMEOUT);
            }
            $this->now = new \DateTimeImmutable($day . ' 09:00', $zone);
            HookRegistry::fire('PreCronJob', []);

            $periods = ['2027-02-24' => ['2027-03-03', '2027-04-02'], '2027-03-27' => ['2027-04-03', '2027-05-02'], '2027-04-26' => ['2027-05-03', '2027-06-02']];
            if (isset($periods[$day])) {
                $this->now = new \DateTimeImmutable($day . ' 09:30', $zone);
                HookRegistry::fire('PreInvoicingGenerateInvoiceItems', []);
                [$start, $end] = $periods[$day];
                $ledger->replaceReadings($this->store()->series($this->addon));
                $plan = $ledger->planner(SlotGrid::forAddon($start, '2027-03-03', null, null, $zone))
                    ->forInvoiceLine($start, $end, $this->now);
                $ledger->apply($plan, $day);
                $invoices[$day] = self::lines($plan);
            }
        }

        self::assertSame(['advance 2027-03-03' => 3000], $invoices['2027-02-24']);
        self::assertSame(['advance 2027-04-03' => 3000], $invoices['2027-03-27'], 'the carried 296 GB, never zero');
        self::assertSame(
            ['advance 2027-05-03' => 4000, 'topup 2027-03-03' => 1000, 'topup 2027-04-03' => 1000],
            $invoices['2027-04-26'],
        );
        self::assertSame(14500, 8500 + array_sum($invoices['2027-04-26']));

        $rows = $this->rows();
        self::assertSame([296 * self::GB, 'read'], $rows['2027-03-09']);
        for ($day = '2027-03-10'; strcmp($day, '2027-03-28') <= 0; $day = Day::addDays($day, 1)) {
            self::assertSame([296 * self::GB, 'carried'], $rows[$day], $day . ' carries, never zero and never backfilled');
        }
        self::assertSame([312 * self::GB, 'read'], $rows['2027-03-29']);
        self::assertSame([318 * self::GB, 'read'], $rows['2027-04-03']);
        self::assertCount(78, $rows, 'one row per local day');

        $stale = $this->differenceDays(UsageReader::KIND_STALE);
        self::assertSame('2027-03-13', $stale[0], 'told on 13 March, by measured time');
        self::assertSame('2027-03-28', end($stale));
        self::assertCount(16, $stale, 'once a day while stale');
        self::assertCount(19, array_unique($this->differenceDays(UsageReader::KIND_READ_FAILED)), 'each day of the outage');
    }

    /** @return array<string, int> "kind slot-start" => cents */
    private static function lines(ChargePlan $plan): array
    {
        $lines = [];
        foreach ($plan->charges() as $charge) {
            $lines[$charge->kind() . ' ' . $charge->slot()->start()] = $charge->amountCents();
        }

        return $lines;
    }
}
