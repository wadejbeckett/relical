<?php

// SPDX-License-Identifier: GPL-3.0-or-later

declare(strict_types=1);

namespace Relical\Whmcs\Tests\Unit\Billing;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Relical\Whmcs\Tests\Support\BillingLedger;
use WHMCS\Module\Server\Relical\Billing\Blocks;
use WHMCS\Module\Server\Relical\Billing\Charge;
use WHMCS\Module\Server\Relical\Billing\ChargePlan;
use WHMCS\Module\Server\Relical\Billing\ChargePlanner;
use WHMCS\Module\Server\Relical\Billing\Day;
use WHMCS\Module\Server\Relical\Billing\PlannedCharge;
use WHMCS\Module\Server\Relical\Billing\Reading;
use WHMCS\Module\Server\Relical\Billing\ReadingSeries;
use WHMCS\Module\Server\Relical\Billing\Slot;
use WHMCS\Module\Server\Relical\Billing\SlotGrid;
use WHMCS\Module\Server\Relical\Billing\Terms;

/**
 * Plan W3: given an addon's span, readings, terms and live charges, the
 * exact charges to add, per slot, and nothing else. Every worked example of
 * D3.7 is one test, with its lines and totals in cents.
 *
 * Terms of the examples: base 85.00 (WHMCS's own line, added here only to
 * the invoice totals), block 10.00 per decimal 100 GB, floor one block,
 * monthly unless said, invoices created 7 days before the due date. The
 * currency is ISO 4217's code for tests.
 */
#[CoversClass(ChargePlanner::class)]
#[CoversClass(ChargePlan::class)]
#[CoversClass(PlannedCharge::class)]
#[CoversClass(Charge::class)]
#[CoversClass(Slot::class)]
#[CoversClass(Terms::class)]
final class ChargePlannerTest extends TestCase
{
    private const GB = 1_000_000_000;
    private const BASE = 8500;
    private const CUR = 'XTS';
    /** 141.7 GB: two blocks. */
    private const TWO = 141_733_920_768;
    /** Just over 200 GB: three blocks. */
    private const THREE = 200_000_000_001;

    private \DateTimeZone $zone;

    protected function setUp(): void
    {
        $this->zone = new \DateTimeZone('Europe/Berlin');
    }

    /**
     * @param array<string, array{block_cents: int|null, recovery_cents: int|null, source: string, rate: string|null}> $others
     */
    private function terms(int $id = 1, string $from = '2026-01-01 00:00', int $blockGb = 100, int $floor = 1, ?int $cents = 1000, array $others = []): Terms
    {
        return new Terms(
            $id,
            new \DateTimeImmutable($from, $this->zone),
            Blocks::bytesForGb($blockGb),
            $floor,
            [self::CUR => ['block_cents' => $cents, 'recovery_cents' => null, 'source' => 'setting', 'rate' => null]] + $others,
        );
    }

    private function ledger(?Terms $terms = null): BillingLedger
    {
        return new BillingLedger($this->zone, [$terms ?? $this->terms()], self::CUR);
    }

    private function grid(string $nextDue, string $first, ?string $invoicedEnd = null, ?string $end = null): SlotGrid
    {
        return SlotGrid::forAddon($nextDue, $first, $invoicedEnd, $end, $this->zone);
    }

    private function at(string $local): \DateTimeImmutable
    {
        return new \DateTimeImmutable($local, $this->zone);
    }

    /**
     * The plan as "kind slot-start" => cents, after checking that every
     * planned charge is positive and priced at its own slot's terms.
     *
     * @return array<string, int>
     */
    private static function lines(ChargePlan $plan): array
    {
        $lines = [];
        foreach ($plan->charges() as $charge) {
            self::assertGreaterThan(0, $charge->deltaBlocks());
            self::assertGreaterThan(0, $charge->amountCents());
            self::assertSame($charge->slot()->blockCents() * $charge->deltaBlocks(), $charge->amountCents());
            $key = $charge->kind() . ' ' . $charge->slot()->start();
            self::assertArrayNotHasKey($key, $lines, 'one charge per slot and kind in a plan');
            $lines[$key] = $charge->amountCents();
        }

        return $lines;
    }

    // ---- The worked examples of D3.7 ----

    public function testExample1NewDomainOnTheProvidersStorage(): void
    {
        $l = $this->ledger();

        // 3 Nov: the order invoice; no binding yet, so no reading and no storage.
        $order = $l->planner($this->grid('2026-11-03', '2026-11-03'))
            ->forInvoiceLine('2026-11-03', '2026-12-02', $l->at('2026-11-03 09:00'));
        self::assertSame([], self::lines($order));
        $first = self::BASE + $order->totalCents();

        // Paid; CreateAccount assumes the provider; the first pass is measured on 4 Nov.
        $l->assume(Blocks::OWNER_PROVIDER, '2026-11-03 10:00');
        $l->read('2026-11-04 03:40', self::TWO);

        // 26 Nov: the renewal for 03/12-02/01.
        $second = $l->planner($this->grid('2026-12-03', '2026-11-03'))
            ->forInvoiceLine('2026-12-03', '2027-01-02', $l->at('2026-11-26 00:10'));
        self::assertSame(['advance 2026-12-03' => 2000, 'topup 2026-11-03' => 2000], self::lines($second));
        self::assertSame(12500, self::BASE + $second->totalCents());
        $l->apply($second, 'B');

        // 15 Dec: the archive passes 200 GB.
        $l->read('2026-12-15 03:40', self::THREE);

        // 27 Dec: the renewal for 03/01-02/02.
        $third = $l->planner($this->grid('2027-01-03', '2026-11-03'))
            ->forInvoiceLine('2027-01-03', '2027-02-02', $l->at('2026-12-27 00:10'));
        self::assertSame(['advance 2027-01-03' => 3000, 'topup 2026-12-03' => 1000], self::lines($third));
        self::assertSame(12500, self::BASE + $third->totalCents());

        self::assertSame(33500, $first + self::BASE + $second->totalCents() + self::BASE + $third->totalCents());
    }

    public function testExample2TheClientsOwnDestinationThenTheProviders(): void
    {
        $l = $this->ledger();
        $l->assume(Blocks::OWNER_CLIENT, '2026-11-03 10:00');
        $l->read('2026-11-04 03:40', 0, Blocks::OWNER_CLIENT);

        $nov = $l->planner($this->grid('2026-12-03', '2026-11-03'))
            ->forInvoiceLine('2026-12-03', '2027-01-02', $l->at('2026-11-26 00:10'));
        self::assertSame([], self::lines($nov));
        $dec = $l->planner($this->grid('2027-01-03', '2026-11-03', '2027-01-02'))
            ->forInvoiceLine('2027-01-03', '2027-02-02', $l->at('2026-12-27 00:10'));
        self::assertSame([], self::lines($dec));

        // 10 January: moved to the provider's storage, 0.4 GB (the floor).
        $l->read('2027-01-10 03:40', 400_000_000);

        $jan = $l->planner($this->grid('2027-02-03', '2026-11-03', '2027-02-02'))
            ->forInvoiceLine('2027-02-03', '2027-03-02', $l->at('2027-01-27 00:10'));
        self::assertSame(['advance 2027-02-03' => 1000, 'topup 2027-01-03' => 1000], self::lines($jan));
        self::assertSame(10500, self::BASE + $jan->totalCents());
    }

    public function testExample3UsageThatFallsIsNeverRefunded(): void
    {
        $l = $this->ledger();
        $l->read('2027-01-20 03:40', 305 * self::GB);
        $feb = $l->planner($this->grid('2027-02-03', '2027-02-03'))
            ->forInvoiceLine('2027-02-03', '2027-03-02', $l->at('2027-01-27 00:10'));
        self::assertSame(['advance 2027-02-03' => 4000], self::lines($feb));
        $l->apply($feb, 'A');

        // The weekly measurement of the stored size gives 296 GB on 8 February.
        $l->read('2027-02-08 03:40', 296 * self::GB);

        $mar = $l->planner($this->grid('2027-03-03', '2027-02-03'))
            ->forInvoiceLine('2027-03-03', '2027-04-02', $l->at('2027-02-24 00:10'));
        self::assertSame(['advance 2027-03-03' => 3000], self::lines($mar));
        self::assertSame(4, $l->charged('2027-02-03'));
    }

    public function testExample4PleskUnreachable(): void
    {
        $l = $this->ledger();
        $l->read('2027-02-08 03:40', 296 * self::GB);

        $feb = $l->planner($this->grid('2027-03-03', '2027-03-03'))
            ->forInvoiceLine('2027-03-03', '2027-04-02', $l->at('2027-02-24 00:10'));
        self::assertSame(['advance 2027-03-03' => 3000], self::lines($feb));
        $l->apply($feb, 'A');

        // Reads fail from 10 to 28 March: 296 GB is carried.
        $l->carry('2027-03-10', '2027-03-27');
        $mar = $l->planner($this->grid('2027-04-03', '2027-03-03'))
            ->forInvoiceLine('2027-04-03', '2027-05-02', $l->at('2027-03-27 00:10'));
        self::assertSame(['advance 2027-04-03' => 3000], self::lines($mar));
        $l->apply($mar, 'B');
        $l->carry('2027-03-28', '2027-03-28');

        // 29 March: 312 GB, placed on 29 March; from 3 April at least 4 blocks.
        $l->read('2027-03-29 03:40', 312 * self::GB);
        $l->read('2027-04-03 03:40', 318 * self::GB);

        $apr = $l->planner($this->grid('2027-05-03', '2027-03-03'))
            ->forInvoiceLine('2027-05-03', '2027-06-02', $l->at('2027-04-26 00:10'));
        self::assertSame(
            ['advance 2027-05-03' => 4000, 'topup 2027-03-03' => 1000, 'topup 2027-04-03' => 1000],
            self::lines($apr),
        );
        self::assertSame(14500, self::BASE + $apr->totalCents());
    }

    public function testExample5ThreeDomainsOnOneServiceEachKeepTheirFloor(): void
    {
        $total = 0;
        foreach ([self::TWO, 40 * self::GB, 30 * self::GB] as $bytes) {
            $l = $this->ledger();
            $l->assume(Blocks::OWNER_PROVIDER, '2026-11-03 10:00');
            $l->read('2026-11-04 03:40', $bytes);
            $l->apply($l->planner($this->grid('2026-12-03', '2026-11-03'))
                ->forInvoiceLine('2026-12-03', '2027-01-02', $l->at('2026-11-26 00:10')), 'B');

            $month = $l->planner($this->grid('2027-01-03', '2026-11-03', '2027-01-02'))
                ->forInvoiceLine('2027-01-03', '2027-02-02', $l->at('2026-12-27 00:10'));
            $total += self::BASE + $month->totalCents();
        }
        self::assertSame(29500, $total);

        // Pooled per subscription it would be 3 x 85 + 3 blocks.
        $pooled = 3 * self::BASE + 1000 * Blocks::billable(self::TWO + 70 * self::GB, Blocks::bytesForGb(100), 1, Blocks::OWNER_PROVIDER);
        self::assertSame(28500, $pooled);
    }

    public function testExample6AProratedFirstPeriod(): void
    {
        $l = $this->ledger();

        // Ordered 20 November with Prorata Billing; parent due on the 1st.
        $order = $l->planner($this->grid('2026-11-20', '2026-11-20'))
            ->forInvoiceLine('2026-11-20', '2026-12-31', $l->at('2026-11-20 09:00'));
        self::assertSame([], self::lines($order));
        $l->assume(Blocks::OWNER_PROVIDER, '2026-11-20 10:00');
        $l->read('2026-11-21 03:40', self::TWO);

        $jan = $l->planner($this->grid('2027-01-01', '2026-11-20', '2026-12-31'))
            ->forInvoiceLine('2027-01-01', '2027-01-31', $l->at('2026-12-25 00:10'));
        self::assertSame(
            ['advance 2027-01-01' => 2000, 'topup 2026-11-20' => 2000, 'topup 2026-12-01' => 2000],
            self::lines($jan),
        );
        self::assertSame(14500, self::BASE + $jan->totalCents());
    }

    public function testExample7AnAnnualAddonTopsUpOnlyTheSlotsThatGrew(): void
    {
        $l = $this->ledger();
        $l->read('2026-12-01 03:40', self::TWO);

        $year1 = $l->planner($this->grid('2027-01-03', '2027-01-03'))
            ->forInvoiceLine('2027-01-03', '2028-01-02', $l->at('2026-12-06 00:10'));
        $lines = self::lines($year1);
        self::assertCount(12, $lines);
        foreach ($lines as $key => $cents) {
            self::assertStringStartsWith('advance ', $key);
            self::assertSame(2000, $cents);
        }
        self::assertSame(24000, $year1->totalCents());
        $l->apply($year1, 'Y1');

        // Month 11 (slot 03/11/2027) reaches three blocks.
        $l->read('2027-11-10 03:40', 250 * self::GB);

        $year2 = $l->planner($this->grid('2028-01-03', '2027-01-03', '2028-01-02'))
            ->forInvoiceLine('2028-01-03', '2029-01-02', $l->at('2027-12-06 00:10'));
        $topUps = array_filter(self::lines($year2), static fn (string $k): bool => str_starts_with($k, 'topup '), ARRAY_FILTER_USE_KEY);
        self::assertSame(['topup 2027-11-03' => 1000, 'topup 2027-12-03' => 1000], $topUps);
        self::assertSame(12 * 3000 + 2000, $year2->totalCents());
    }

    public function testExample7GrowthInMonthTwoIsCaughtUpAfterFortyDays(): void
    {
        $l = $this->ledger();
        $l->read('2026-12-01 03:40', self::TWO);
        $l->apply($l->planner($this->grid('2027-01-03', '2027-01-03'))
            ->forInvoiceLine('2027-01-03', '2028-01-02', $l->at('2026-12-06 00:10')), 'Y1');
        $grid = $this->grid('2028-01-03', '2027-01-03');

        $l->read('2027-02-10 03:40', 250 * self::GB);

        $raised = [];
        for ($day = '2027-02-10'; strcmp($day, '2027-04-11') <= 0; $day = (new \DateTimeImmutable($day . ' 12:00'))->modify('+1 day')->format('Y-m-d')) {
            $now = $l->at($day . ' 01:00');
            $l->keepShortfalls($grid, $now);
            $plan = $l->planner($grid)->catchUp($now, 40);
            foreach (self::lines($plan) as $key => $cents) {
                $raised[$day . ' ' . $key] = $cents;
            }
            $l->apply($plan, 'catch-up ' . $day);
        }

        // Shortfall of slot 03/02 since 10 February: raised on 22 March. Slot
        // 03/03 is short from its start, 3 March: not before 12 April.
        self::assertSame(['2027-03-22 catchup 2027-02-03' => 1000], $raised);
        self::assertSame(3, $l->charged('2027-02-03'));
    }

    public function testExample8NonPaymentAndTheEnd(): void
    {
        foreach (['invoiced while suspended' => true, 'not invoiced while suspended' => false] as $case => $invoicedWhileSuspended) {
            $l = $this->ledger();
            $l->read('2027-02-20 03:40', 312 * self::GB);
            $months = [
                ['2027-03-03', '2027-04-02', '2027-02-24'],
                ['2027-04-03', '2027-05-02', '2027-03-27'],
                ['2027-05-03', '2027-06-02', '2027-04-26'],
            ];
            if ($invoicedWhileSuspended) {
                $months[] = ['2027-06-03', '2027-07-02', '2027-05-27'];
                $months[] = ['2027-07-03', '2027-08-02', '2027-06-26'];
            }
            foreach ($months as [$from, $to, $created]) {
                $plan = $l->planner($this->grid($from, '2027-03-03', Day::addDays($from, -1)))
                    ->forInvoiceLine($from, $to, $l->at($created . ' 00:10'));
                self::assertSame(['advance ' . $from => 4000], self::lines($plan), $case . ' ' . $from);
                $l->apply($plan, $from);
            }

            // Unpaid since 3 May (next due stays 03/05); terminated 26 July. Frozen: no growth.
            $invoicedEnd = $invoicedWhileSuspended ? '2027-08-02' : '2027-06-02';
            $final = $l->planner($this->grid('2027-05-03', '2027-03-03', $invoicedEnd, '2027-07-26'))
                ->final($l->at('2027-07-26 09:00'));

            $expected = $invoicedWhileSuspended
                ? []
                : ['final 2027-06-03' => 4000, 'final 2027-07-03' => 4000];
            self::assertSame($expected, self::lines($final), $case);
        }
    }

    public function testExample9TheMonthlyAmountOfAnUnbilledArchive(): void
    {
        foreach ([[Blocks::OWNER_PROVIDER, 9500], [Blocks::OWNER_CLIENT, 8500]] as [$owner, $monthly]) {
            $l = $this->ledger();
            $l->read('2026-11-04 03:40', 40 * self::GB, $owner);
            $month = $l->planner($this->grid('2026-12-03', '2026-12-03'))
                ->advance('2026-12-03', '2027-01-02', $l->at('2026-11-26 00:10'));
            self::assertSame($monthly, self::BASE + $month->totalCents(), $owner);
        }
    }

    public function testExample10AReturningClientsSlotsSinceTheOrderAreToppedUp(): void
    {
        $l = $this->ledger();
        // Ordered and paid 1 September; Pending until the recovery fee is paid;
        // created on 20 September, the held archive resumes.
        $l->assume(Blocks::OWNER_PROVIDER, '2027-09-20 10:00');
        $l->read('2027-09-21 03:40', 150 * self::GB);

        $oct = $l->planner($this->grid('2027-10-01', '2027-09-01'))
            ->forInvoiceLine('2027-10-01', '2027-10-31', $l->at('2027-09-24 00:10'));
        self::assertSame(['advance 2027-10-01' => 2000, 'topup 2027-09-01' => 2000], self::lines($oct));
    }

    public function testExample10ASlotThatEndedBeforeTheBindingIsChargedByTheFirstRealReading(): void
    {
        // The recovery is paid only on 5 October: slot 01/09-30/09 ran before
        // any reading and is charged by the first real reading's top-up
        // (D3.1), as example 10 tops up the slots since 1 September.
        $l = $this->ledger();
        $l->assume(Blocks::OWNER_PROVIDER, '2027-10-05 10:00');

        // Only the assumed block so far: September waits for a real reading.
        $early = $l->planner($this->grid('2027-11-01', '2027-09-01'))->topUp($l->at('2027-10-05 12:00'));
        self::assertSame(['topup 2027-10-01' => 1000], self::lines($early));

        $l->read('2027-10-06 03:40', 150 * self::GB);

        $nov = $l->planner($this->grid('2027-11-01', '2027-09-01'))
            ->forInvoiceLine('2027-11-01', '2027-11-30', $l->at('2027-10-25 00:10'));
        self::assertSame(
            ['advance 2027-11-01' => 2000, 'topup 2027-09-01' => 2000, 'topup 2027-10-01' => 2000],
            self::lines($nov),
        );
    }

    public function testASlotWhoseBindingCameOnItsLastDayIsChargedByTheFirstRealReading(): void
    {
        // Span from 1 August; the recovery is paid and the binding made on
        // 30 September at 10:00, the slot's last day; the first pass measures
        // 150 GB on 6 October. 29 days of slot 01/09 ran before any reading,
        // so it is charged by that measurement, like slot 01/08, and paying
        // a few days sooner never bills less.
        foreach (['2027-09-30 10:00', '2027-10-05 10:00'] as $binding) {
            $l = $this->ledger();
            $l->assume(Blocks::OWNER_PROVIDER, $binding);
            $l->read('2027-10-06 03:40', 150 * self::GB);

            $plan = $l->planner($this->grid('2027-11-01', '2027-08-01'))->topUp($l->at('2027-10-25 00:10'));
            self::assertSame(
                ['topup 2027-08-01' => 2000, 'topup 2027-09-01' => 2000, 'topup 2027-10-01' => 2000],
                self::lines($plan),
                $binding,
            );
        }

        // Before the measurement only the assumed block is charged, and the
        // measurement then tops the slot up to its figure.
        $l = $this->ledger();
        $l->assume(Blocks::OWNER_PROVIDER, '2027-09-30 10:00');
        $grid = $this->grid('2027-11-01', '2027-08-01');
        $early = $l->planner($grid)->topUp($l->at('2027-10-05 12:00'));
        self::assertSame(['topup 2027-09-01' => 1000, 'topup 2027-10-01' => 1000], self::lines($early));
        $l->apply($early, 'A');
        $l->read('2027-10-06 03:40', 150 * self::GB);
        self::assertSame(
            ['topup 2027-08-01' => 2000, 'topup 2027-09-01' => 1000, 'topup 2027-10-01' => 1000],
            self::lines($l->planner($grid)->topUp($l->at('2027-10-25 00:10'))),
        );
    }

    public function testACarriedFigureNeverOutranksTheSameDaysMeasurement(): void
    {
        // 305 GB measured on 20 February; the cron read on 24 February fails
        // and carries it; the read before invoicing measures 296 GB that day.
        $l = $this->ledger();
        $l->read('2027-02-20 03:40', 305 * self::GB);
        $l->carry('2027-02-24', '2027-02-24');
        $l->read('2027-02-24 00:08', 296 * self::GB);

        $advance = $l->planner($this->grid('2027-03-03', '2027-03-03'))
            ->forInvoiceLine('2027-03-03', '2027-04-02', $l->at('2027-02-24 00:10'));
        self::assertSame(['advance 2027-03-03' => 3000], self::lines($advance));

        // The same on a slot's first day.
        $first = $l->planner($this->grid('2027-03-24', '2027-02-24'))->topUp($l->at('2027-02-24 00:10'));
        self::assertSame(['topup 2027-02-24' => 3000], self::lines($first));
    }

    public function testASlotBeforeTheFirstReadingOnTheClientsOwnStorageBillsNothing(): void
    {
        $l = $this->ledger();
        $l->assume(Blocks::OWNER_CLIENT, '2027-10-05 10:00');
        $l->read('2027-10-06 03:40', 0, Blocks::OWNER_CLIENT);

        $nov = $l->planner($this->grid('2027-11-01', '2027-09-01'))
            ->forInvoiceLine('2027-11-01', '2027-11-30', $l->at('2027-10-25 00:10'));
        self::assertSame([], self::lines($nov));
    }

    public function testExample11ACancelledTopUpIsChargedAgainAndOnlyOnce(): void
    {
        $l = $this->ledger();
        $l->assume(Blocks::OWNER_PROVIDER, '2026-11-03 10:00');
        $l->read('2026-11-04 03:40', self::TWO);
        $a = $l->planner($this->grid('2026-12-03', '2026-11-03'))
            ->forInvoiceLine('2026-12-03', '2027-01-02', $l->at('2026-11-26 00:10'));
        $l->apply($a, 'A');
        $l->read('2026-12-15 03:40', self::THREE);

        // Invoice B of 20 December carries the top-up of slot 03/12 to three blocks.
        $b = $l->planner($this->grid('2027-01-03', '2026-11-03', '2027-01-02'))->topUp($l->at('2026-12-20 00:10'));
        self::assertSame(['topup 2026-12-03' => 1000], self::lines($b));
        $l->apply($b, 'B');

        // B is cancelled: its charge is void and slot 03/12 carries two blocks again.
        $l->voidInvoice('B');
        self::assertSame(2, $l->charged('2026-12-03'));

        $c = $l->planner($this->grid('2027-01-03', '2026-11-03', '2027-01-02'))
            ->forInvoiceLine('2027-01-03', '2027-02-02', $l->at('2026-12-27 00:10'));
        self::assertSame(['advance 2027-01-03' => 3000, 'topup 2026-12-03' => 1000], self::lines($c));
        $cIds = $l->apply($c, 'C');

        // B is reopened before C is paid: B's charge is live again and C's
        // re-bill is removed; the client is asked for the block once.
        $l->unvoidInvoice('B');
        foreach ($cIds as $id) {
            if ($l->charge($id)->kind() === Charge::KIND_TOPUP) {
                $l->voidCharge($id);
            }
        }
        self::assertSame(3, $l->charged('2026-12-03'));
        self::assertSame([], self::lines($l->planner($this->grid('2027-01-03', '2026-11-03', '2027-02-02'))->topUp($l->at('2026-12-28 00:10'))));
    }

    // ---- The rules behind the examples ----

    public function testPlanningTwiceAddsNothing(): void
    {
        $l = $this->ledger();
        $l->assume(Blocks::OWNER_PROVIDER, '2026-11-03 10:00');
        $l->read('2026-11-04 03:40', self::TWO);
        $grid = $this->grid('2026-12-03', '2026-11-03');
        $now = $l->at('2026-11-26 00:10');

        $plan = $l->planner($grid)->forInvoiceLine('2026-12-03', '2027-01-02', $now);
        self::assertNotSame([], self::lines($plan));

        // Planned charges count as charged at once (state adding) ...
        $planner = $l->planner($grid)->withPlan($plan);
        self::assertSame([], self::lines($planner->forInvoiceLine('2026-12-03', '2027-01-02', $now)));
        self::assertSame([], self::lines($planner->topUp($now)));

        // ... and once recorded.
        $l->apply($plan, 'B');
        self::assertSame([], self::lines($l->planner($grid)->forInvoiceLine('2026-12-03', '2027-01-02', $now)));

        $ended = $this->grid('2026-12-03', '2026-11-03', '2027-01-02', '2026-11-30');
        $final = $l->planner($ended)->final($l->at('2026-11-30 12:00'));
        self::assertSame([], self::lines($final));
    }

    public function testAnAddingRowCountsAsChargedAndAVoidRowDoesNot(): void
    {
        $grid = $this->grid('2026-12-03', '2026-11-03');
        $slot = Slot::open('2026-11-03', '2026-12-02', $this->terms(), self::CUR)->asStored();
        $series = $this->series('2026-11-04 03:40', self::TWO);

        $adding = new ChargePlanner($grid, $series, [$this->terms()], self::CUR, [$slot], [
            new Charge('2026-11-03', 2, Charge::STATE_ADDING, Charge::KIND_TOPUP),
        ]);
        self::assertSame(2, $adding->chargedBlocks('2026-11-03'));
        self::assertTrue($adding->topUp($this->at('2026-11-20 00:10'))->isEmpty());

        $void = new ChargePlanner($grid, $series, [$this->terms()], self::CUR, [$slot], [
            new Charge('2026-11-03', 2, Charge::STATE_VOID, Charge::KIND_TOPUP),
        ]);
        self::assertSame(0, $void->chargedBlocks('2026-11-03'));
        self::assertSame(['topup 2026-11-03' => 2000], self::lines($void->topUp($this->at('2026-11-20 00:10'))));
    }

    private function series(string $local, int $bytes): ReadingSeries
    {
        $at = $this->at($local);

        return ReadingSeries::of([Reading::measured($bytes, Blocks::OWNER_PROVIDER, $at, $at, $this->zone)]);
    }

    public function testTwoInvoicesForOnePeriodGiveOneAdvanceAndAtMostATopUp(): void
    {
        $l = $this->ledger();
        $l->assume(Blocks::OWNER_PROVIDER, '2026-11-03 10:00');
        $l->read('2026-11-04 03:40', self::TWO);
        $l->apply($l->planner($this->grid('2026-12-03', '2026-11-03'))
            ->forInvoiceLine('2026-12-03', '2027-01-02', $l->at('2026-11-26 00:10')), 'A');

        $l->read('2026-11-28 03:40', self::THREE);

        // A second invoice for the same period before it starts: no second
        // advance; the started slot is topped up.
        $again = $l->planner($this->grid('2026-12-03', '2026-11-03', '2027-01-02'))
            ->forInvoiceLine('2026-12-03', '2027-01-02', $l->at('2026-11-30 00:10'));
        self::assertSame(['topup 2026-11-03' => 1000], self::lines($again));
        $l->apply($again, 'A2');

        // And once the period has started: a top-up for it, still no advance.
        $third = $l->planner($this->grid('2026-12-03', '2026-11-03', '2027-01-02'))
            ->forInvoiceLine('2026-12-03', '2027-01-02', $l->at('2026-12-05 00:10'));
        self::assertSame(['topup 2026-12-03' => 1000], self::lines($third));
        $l->apply($third, 'A3');
        self::assertSame(3, $l->charged('2026-12-03'));
    }

    public function testAVoidAdvanceIsAdvancedAgain(): void
    {
        $l = $this->ledger();
        $l->read('2026-11-04 03:40', self::TWO);
        $grid = $this->grid('2026-12-03', '2026-11-03');
        $l->apply($l->planner($grid)->advance('2026-12-03', '2027-01-02', $l->at('2026-11-26 00:10')), 'A');
        $l->voidInvoice('A');

        $again = $l->planner($grid)->advance('2026-12-03', '2027-01-02', $l->at('2026-11-28 00:10'));
        self::assertSame(['advance 2026-12-03' => 2000], self::lines($again));
    }

    public function testATopUpAndAFinalChargeTheBlockOnce(): void
    {
        $l = $this->ledger();
        $l->read('2026-11-04 03:40', self::TWO);
        $l->apply($l->planner($this->grid('2026-12-03', '2026-11-03'))
            ->forInvoiceLine('2026-12-03', '2027-01-02', $l->at('2026-11-26 00:10')), 'A');
        $l->read('2026-12-10 03:40', self::THREE);

        $topUp = $l->planner($this->grid('2027-01-03', '2026-11-03', '2027-01-02'))->topUp($l->at('2026-12-12 00:10'));
        self::assertSame(['topup 2026-12-03' => 1000], self::lines($topUp));
        $l->apply($topUp, 'B');

        $final = $l->planner($this->grid('2027-01-03', '2026-11-03', '2027-01-02', '2026-12-20'))->final($l->at('2026-12-20 09:00'));
        self::assertSame([], self::lines($final));

        // The other order: the final first, then a top-up finds nothing.
        $m = $this->ledger();
        $m->read('2026-11-04 03:40', self::TWO);
        $m->apply($m->planner($this->grid('2026-12-03', '2026-11-03'))
            ->forInvoiceLine('2026-12-03', '2027-01-02', $m->at('2026-11-26 00:10')), 'A');
        $m->read('2026-12-10 03:40', self::THREE);
        $ended = $this->grid('2027-01-03', '2026-11-03', '2027-01-02', '2026-12-20');
        $final = $m->planner($ended)->final($m->at('2026-12-20 09:00'));
        self::assertSame(['final 2026-12-03' => 1000], self::lines($final));
        $m->apply($final, 'F');
        self::assertSame([], self::lines($m->planner($ended)->topUp($m->at('2026-12-21 00:10'))));
    }

    public function testAReadingAfterTheAdvanceButBeforeTheSlotStartsIsToppedUp(): void
    {
        $l = $this->ledger();
        $l->read('2027-02-08 03:40', 296 * self::GB);
        $l->apply($l->planner($this->grid('2027-03-03', '2027-03-03'))
            ->forInvoiceLine('2027-03-03', '2027-04-02', $l->at('2027-02-24 00:10')), 'A');
        $l->apply($l->planner($this->grid('2027-04-03', '2027-03-03'))
            ->forInvoiceLine('2027-04-03', '2027-05-02', $l->at('2027-03-27 00:10')), 'B');
        $l->read('2027-03-29 03:40', 312 * self::GB);

        $grid = $this->grid('2027-05-03', '2027-03-03');
        // Before slot 03/04 starts only the running slot is topped up ...
        self::assertSame(['topup 2027-03-03' => 1000], self::lines($l->planner($grid)->topUp($l->at('2027-04-01 00:10'))));
        // ... and once it has started, it is topped up too.
        self::assertSame(
            ['topup 2027-03-03' => 1000, 'topup 2027-04-03' => 1000],
            self::lines($l->planner($grid)->topUp($l->at('2027-04-05 00:10'))),
        );
    }

    public function testAMonthWithoutAnInvoiceLineOfItsOwnIsCharged(): void
    {
        // 03/12-02/01 was paid through an on-demand renewal that carried no
        // storage line; the span (next due 03/01) still holds its slot.
        $l = $this->ledger();
        $l->assume(Blocks::OWNER_PROVIDER, '2026-11-03 10:00');
        $l->read('2026-11-04 03:40', self::TWO);

        $jan = $l->planner($this->grid('2027-01-03', '2026-11-03'))
            ->forInvoiceLine('2027-01-03', '2027-02-02', $l->at('2026-12-27 00:10'));
        self::assertSame(
            ['advance 2027-01-03' => 2000, 'topup 2026-11-03' => 2000, 'topup 2026-12-03' => 2000],
            self::lines($jan),
        );
    }

    public function testADueDateMovedByHandStillChargesTheDaysBetween(): void
    {
        $l = $this->ledger();
        $l->read('2026-11-04 03:40', self::TWO);
        $l->apply($l->planner($this->grid('2026-12-03', '2026-11-03'))->topUp($l->at('2026-11-20 00:10')), 'A');

        // The due date is moved from the 3rd to the 15th: paid up to 14/12.
        $dec = $l->planner($this->grid('2026-12-15', '2026-11-03'))
            ->forInvoiceLine('2026-12-15', '2027-01-14', $l->at('2026-12-08 00:10'));
        self::assertSame(['advance 2026-12-15' => 2000, 'topup 2026-12-03' => 2000], self::lines($dec));
        $l->apply($dec, 'B');
        self::assertSame('2026-12-14', $l->slot('2026-12-03')?->end());
    }

    public function testAnAdvanceNeverChargesASlotThatHasEnded(): void
    {
        // A line for 03/11-02/01 made late, on 10 December, after growth:
        // the ended slot 03/11 gets its peak (two blocks) as a top-up, not
        // today's three blocks as an advance.
        $l = $this->ledger();
        $l->read('2026-11-04 03:40', self::TWO);
        $l->read('2026-12-08 03:40', self::THREE);

        $late = $l->planner($this->grid('2026-11-03', '2026-11-03'))
            ->forInvoiceLine('2026-11-03', '2027-01-02', $l->at('2026-12-10 00:10'));
        self::assertSame(['advance 2026-12-03' => 3000, 'topup 2026-11-03' => 2000], self::lines($late));
    }

    public function testAProratedLineCoversTwoSlots(): void
    {
        $l = $this->ledger();
        $l->read('2026-11-19 03:40', self::TWO);
        // The parent's prorata date is the 1st: the grid is on the 1st.
        $plan = $l->planner(SlotGrid::onDueDay(1, '2026-11-20', '2026-11-19', null, $this->zone))
            ->advance('2026-11-20', '2026-12-31', $l->at('2026-11-20 09:00'));
        self::assertSame(['advance 2026-11-20' => 2000, 'advance 2026-12-01' => 2000], self::lines($plan));
        self::assertSame('2026-11-30', $plan->charges()[0]->slot()->end());
    }

    /**
     * @return iterable<string, array{int, int, int}>
     */
    public static function changedSettings(): iterable
    {
        yield 'block size 100 GB to 50 GB' => [50, 1, 1000];
        yield 'floor one block to three' => [100, 3, 1000];
        yield 'block price 10.00 to 15.00' => [100, 1, 1500];
    }

    #[DataProvider('changedSettings')]
    public function testASettingChangedMidLifeLeavesEarlierSlotsUnaffected(int $blockGb, int $floor, int $cents): void
    {
        $l = $this->ledger();
        $l->read('2026-11-04 03:40', self::TWO);
        $l->apply($l->planner($this->grid('2026-12-03', '2026-11-03'))
            ->forInvoiceLine('2026-12-03', '2027-01-02', $l->at('2026-11-26 00:10')), 'A');

        $l->addTerms($this->terms(2, '2026-12-10 09:00', $blockGb, $floor, $cents));

        $jan = $l->planner($this->grid('2027-01-03', '2026-11-03', '2027-01-02'))
            ->forInvoiceLine('2027-01-03', '2027-02-02', $l->at('2026-12-27 00:10'));
        // Each change makes the new slot cost 30.00; slot 03/12 keeps its terms.
        self::assertSame(['advance 2027-01-03' => 3000], self::lines($jan));
        self::assertSame(2, $jan->charges()[0]->slot()->termsId());
        self::assertSame(1, $l->slot('2026-12-03')?->termsId());
    }

    public function testTermsSavedDuringASlotsFirstDayApplyFromTheNextSlot(): void
    {
        $l = $this->ledger();
        $l->read('2026-11-04 03:40', self::TWO);
        $l->addTerms($this->terms(2, '2027-01-03 09:00', 100, 1, 1500));

        $plan = $l->planner($this->grid('2027-01-03', '2026-11-03', '2027-01-02'))
            ->forInvoiceLine('2027-01-03', '2027-03-02', $l->at('2027-01-03 10:00'));
        $bySlot = [];
        foreach ($plan->charges() as $charge) {
            $bySlot[$charge->kind() . ' ' . $charge->slot()->start()] = $charge->slot()->termsId();
        }
        self::assertSame(1, $bySlot['advance 2027-01-03']);
        self::assertSame(2, $bySlot['advance 2027-02-03']);
    }

    public function testAnUnpricedSlotIsListedAndCollectedOnceThePriceIsSet(): void
    {
        $l = $this->ledger($this->terms(1, '2026-01-01 00:00', 100, 1, null));
        $l->read('2026-11-04 03:40', self::TWO);
        $grid = $this->grid('2026-12-03', '2026-11-03');

        $unset = $l->planner($grid)->topUp($l->at('2026-11-20 00:10'));
        self::assertSame([], self::lines($unset));
        self::assertSame(['2026-11-03'], $unset->unpricedSlots());

        $l->addTerms($this->terms(2, '2026-11-25 14:00'));
        $set = $l->planner($grid)->topUp($l->at('2026-11-26 00:10'));
        self::assertSame(['topup 2026-11-03' => 2000], self::lines($set));
        self::assertSame([], $set->unpricedSlots());
        self::assertSame(2, $set->charges()[0]->slot()->termsId());
    }

    public function testNoTermsAtAllMeansNothingIsCharged(): void
    {
        $planner = new ChargePlanner($this->grid('2026-12-03', '2026-11-03'), $this->series('2026-11-04 03:40', self::TWO), [], self::CUR);
        $plan = $planner->topUp($this->at('2026-11-20 00:10'));
        self::assertSame([], self::lines($plan));
        self::assertSame(['2026-11-03'], $plan->unpricedSlots());
    }

    public function testASlotKeepsTheCurrencyOfItsFirstCharge(): void
    {
        $eur = ['EUR' => ['block_cents' => 50, 'recovery_cents' => null, 'source' => 'rate', 'rate' => '0.05']];
        $l = $this->ledger($this->terms(1, '2026-01-01 00:00', 100, 1, 1000, $eur));
        $l->read('2026-11-04 03:40', self::TWO);
        $l->apply($l->planner($this->grid('2026-12-03', '2026-11-03'))
            ->forInvoiceLine('2026-12-03', '2027-01-02', $l->at('2026-11-26 00:10')), 'A');
        $l->read('2026-12-15 03:40', self::THREE);

        $l->setCurrency('EUR');
        $jan = $l->planner($this->grid('2027-01-03', '2026-11-03', '2027-01-02'))
            ->forInvoiceLine('2027-01-03', '2027-02-02', $l->at('2026-12-27 00:10'));
        self::assertSame(['advance 2027-01-03' => 150, 'topup 2026-12-03' => 1000], self::lines($jan));
        $currencies = [];
        foreach ($jan->charges() as $charge) {
            $currencies[$charge->slot()->start()] = $charge->slot()->currency();
        }
        self::assertSame(['2027-01-03' => 'EUR', '2026-12-03' => self::CUR], $currencies);
    }

    public function testAReadingAt2330UtcOnASlotBoundaryBelongsToTheLocalDaysSlot(): void
    {
        $l = $this->ledger();
        $l->read('2026-11-04 03:40', self::TWO);
        $l->apply($l->planner($this->grid('2026-12-03', '2026-11-03'))
            ->forInvoiceLine('2026-12-03', '2027-01-02', $l->at('2026-11-26 00:10')), 'A');

        // 23:30 UTC on 2 December is 3 December locally: slot 03/12, not 03/11.
        $l->readUtc('2026-12-02T23:30:00Z', self::THREE);

        $plan = $l->planner($this->grid('2027-01-03', '2026-11-03', '2027-01-02'))->topUp($l->at('2026-12-05 00:10'));
        self::assertSame(['topup 2026-12-03' => 1000], self::lines($plan));
    }

    public function testReadingsAfterTheEndAreIgnored(): void
    {
        $l = $this->ledger();
        $l->read('2027-02-20 03:40', 312 * self::GB);
        $l->apply($l->planner($this->grid('2027-03-03', '2027-03-03'))
            ->forInvoiceLine('2027-03-03', '2027-04-02', $l->at('2027-02-24 00:10')), 'A');
        $l->read('2027-03-27 03:40', 900 * self::GB);

        $ended = $this->grid('2027-03-03', '2027-03-03', '2027-04-02', '2027-03-26');
        self::assertSame([], self::lines($l->planner($ended)->final($l->at('2027-03-30 09:00'))));
        self::assertSame([], self::lines($l->planner($ended)->topUp($l->at('2027-03-30 09:00'))));
    }

    public function testNoSlotIsPlannedPastTheEndDate(): void
    {
        $l = $this->ledger();
        $l->read('2027-02-20 03:40', 312 * self::GB);
        $ended = $this->grid('2027-03-03', '2027-03-03', '2027-05-02', '2027-04-02');

        self::assertSame(['final 2027-03-03' => 4000], self::lines($l->planner($ended)->final($l->at('2027-04-10 09:00'))));
        self::assertSame(
            ['advance 2027-03-03' => 4000],
            self::lines($l->planner($ended)->advance('2027-03-03', '2027-05-02', $l->at('2027-02-24 00:10'))),
        );
    }

    public function testAnAddonEndedOnItsNextDueDateIsNotChargedForTheSlotStartingThatDay(): void
    {
        // Paid to 02/12 (next due 03/12); slot 03/11 charged in full at two
        // blocks; the archive grows to three blocks on 25/11; a cancellation
        // at the end of the period is processed on 03/12 at 00:30.
        $l = $this->ledger();
        $l->read('2026-11-04 03:40', self::TWO);
        $l->apply($l->planner($this->grid('2026-12-03', '2026-11-03'))->topUp($l->at('2026-11-20 00:10')), 'A');
        $l->read('2026-11-25 03:40', self::THREE);

        $ended = $this->grid('2026-12-03', '2026-11-03', null, '2026-12-03');
        $final = $l->planner($ended)->final($l->at('2026-12-03 00:30'));
        self::assertSame(['final 2026-11-03' => 1000], self::lines($final));
        self::assertSame([], $final->unpricedSlots());

        // Ended a day later, slot 03/12 had started before the end: charged.
        $later = $this->grid('2026-12-03', '2026-11-03', null, '2026-12-04');
        self::assertSame(
            ['final 2026-11-03' => 1000, 'final 2026-12-03' => 3000],
            self::lines($l->planner($later)->final($l->at('2026-12-04 09:00'))),
        );
    }

    public function testTermsEffectiveAtASlotsFirstMomentPriceThatSlot(): void
    {
        $l = $this->ledger();
        $l->read('2026-11-04 03:40', self::TWO);
        $l->addTerms($this->terms(2, '2026-12-03 00:00', 100, 1, 1500));

        $plan = $l->planner($this->grid('2026-12-03', '2026-11-03'))
            ->forInvoiceLine('2026-12-03', '2027-01-02', $l->at('2026-11-26 00:10'));
        self::assertSame(['advance 2026-12-03' => 3000, 'topup 2026-11-03' => 2000], self::lines($plan));
        $bySlot = [];
        foreach ($plan->charges() as $charge) {
            $bySlot[$charge->slot()->start()] = $charge->slot()->termsId();
        }
        self::assertSame(['2026-12-03' => 2, '2026-11-03' => 1], $bySlot);
    }

    public function testFallingUsageAndTheClientsOwnStorageNeverGiveANegativeOrZeroLine(): void
    {
        $l = $this->ledger();
        $l->read('2026-11-04 03:40', 390 * self::GB);
        $grid = $this->grid('2026-12-03', '2026-11-03');
        $l->apply($l->planner($grid)->forInvoiceLine('2026-12-03', '2027-01-02', $l->at('2026-11-26 00:10')), 'A');
        $l->read('2026-11-27 03:40', 0, Blocks::OWNER_CLIENT);

        $after = $l->planner($this->grid('2027-01-03', '2026-11-03', '2027-01-02'));
        self::assertTrue($after->forInvoiceLine('2027-01-03', '2027-02-02', $l->at('2026-12-27 00:10'))->isEmpty());
        self::assertTrue($after->topUp($l->at('2026-12-27 00:10'))->isEmpty());
    }

    public function testShortfallsTellWhenEachSlotBecameShort(): void
    {
        $l = $this->ledger();
        $l->read('2026-11-04 03:40', self::TWO);
        // Invoiced to 02/01: slot 03/12 is in the span but has not started.
        $grid = $this->grid('2026-12-03', '2026-11-03', '2027-01-02');

        $rows = $l->planner($grid)->shortfalls($l->at('2026-11-05 01:00'));
        self::assertCount(1, $rows);
        self::assertSame('2026-11-03', $rows[0]['slot']->start());
        self::assertSame(2, $rows[0]['shortfall']);
        self::assertSame('2026-11-05', $rows[0]['since']);

        $l->keepShortfalls($grid, $l->at('2026-11-05 01:00'));
        $later = $l->planner($grid)->shortfalls($l->at('2026-11-09 01:00'));
        self::assertSame('2026-11-05', $later[0]['since']);

        $l->apply($l->planner($grid)->topUp($l->at('2026-11-10 01:00')), 'A');
        $paid = $l->planner($grid)->shortfalls($l->at('2026-11-10 02:00'));
        self::assertSame(0, $paid[0]['shortfall']);
        self::assertNull($paid[0]['since']);
    }

    public function testACatchUpNeedsItsShortfallToBeOldEnough(): void
    {
        $l = $this->ledger();
        $l->read('2026-11-04 03:40', self::TWO);
        $grid = $this->grid('2026-12-03', '2026-11-03');

        // Without a recorded shortfall_since nothing is old enough.
        self::assertTrue($l->planner($grid)->catchUp($l->at('2026-12-30 01:00'), 40)->isEmpty());

        $l->keepShortfalls($grid, $l->at('2026-11-05 01:00'));
        self::assertTrue($l->planner($grid)->catchUp($l->at('2026-12-14 01:00'), 40)->isEmpty());
        self::assertSame(['catchup 2026-11-03' => 2000], self::lines($l->planner($grid)->catchUp($l->at('2026-12-15 01:00'), 40)));

        $this->expectException(\InvalidArgumentException::class);
        $l->planner($grid)->catchUp($l->at('2026-12-15 01:00'), 0);
    }

    public function testAPlannerGivenTheSlotsAgainPlansFromTheirNewShortfallDays(): void
    {
        $l = $this->ledger();
        $l->read('2026-11-04 03:40', self::TWO);
        $grid = $this->grid('2026-12-03', '2026-11-03');
        $l->keepShortfalls($grid, $l->at('2026-11-05 01:00'));
        $before = $l->planner($grid);
        $l->keepShortfalls($grid, $l->at('2026-11-06 01:00'));
        $slot = $l->slot('2026-11-03');
        self::assertNotNull($slot);

        self::assertSame(['catchup 2026-11-03' => 2000], self::lines($before->withSlots([$slot])->catchUp($l->at('2026-12-15 01:00'), 40)));
        self::assertSame(['catchup 2026-11-03' => 2000], self::lines($before->withSlots([$slot->withShortfallSince('2026-11-05')])->catchUp($l->at('2026-12-15 01:00'), 40)));
        self::assertTrue($before->withSlots([$slot->withShortfallSince('2026-11-06')])->catchUp($l->at('2026-12-15 01:00'), 40)->isEmpty(), 'the new day counts');
        self::assertSame(2000, self::lines($before->catchUp($l->at('2026-12-15 01:00'), 40))['catchup 2026-11-03'], 'the planner it came from is unchanged');

        $this->expectException(\InvalidArgumentException::class);
        $before->withSlots([]);
    }

    public function testAPlannerRefusesSlotsThatAreNotStored(): void
    {
        $l = $this->ledger();
        $l->read('2026-11-04 03:40', self::TWO);
        $grid = $this->grid('2026-12-03', '2026-11-03');
        $open = $l->planner($grid)->shortfalls($l->at('2026-11-05 01:00'))[0]['slot'];
        self::assertFalse($open->isStored());

        $this->expectException(\InvalidArgumentException::class);
        $l->planner($grid)->withSlots([$open]);
    }

    public function testFinalNeedsAnEnd(): void
    {
        $this->expectException(\LogicException::class);
        $this->ledger()->planner($this->grid('2026-12-03', '2026-11-03'))->final($this->at('2026-12-01 00:00'));
    }

    public function testAChargeOnASlotThatIsNotStoredIsRefused(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new ChargePlanner(
            $this->grid('2026-12-03', '2026-11-03'),
            ReadingSeries::of([]),
            [$this->terms()],
            self::CUR,
            [],
            [new Charge('2026-11-03', 1, Charge::STATE_CONFIRMED, Charge::KIND_TOPUP)],
        );
    }

    public function testPlannedChargesAndLedgerRowsRefuseNonsense(): void
    {
        $slot = Slot::open('2026-11-03', '2026-12-02', $this->terms(), self::CUR);
        foreach ([
            static fn () => new Charge('2026-11-03', 0, Charge::STATE_CONFIRMED, Charge::KIND_TOPUP),
            static fn () => new Charge('2026-11-03', 1, 'paid', Charge::KIND_TOPUP),
            static fn () => new Charge('2026-11-03', 1, Charge::STATE_CONFIRMED, 'refund'),
            static fn () => new PlannedCharge($slot, Charge::KIND_TOPUP, 0, 0),
            static fn () => new PlannedCharge($slot, Charge::KIND_TOPUP, -1, 0),
            static fn () => new PlannedCharge($slot, 'base', 1, 0),
            fn () => Slot::open('2026-11-03', '2026-12-02', $this->terms(1, '2026-01-01 00:00', 100, 1, null), self::CUR),
            fn () => Slot::open('2026-12-03', '2026-12-02', $this->terms(), self::CUR),
            fn () => $this->terms(1, '2026-01-01 00:00', 100, 1, 0),
            fn () => new Terms(1, $this->at('2026-01-01 00:00'), 0, 1, []),
            fn () => new Terms(1, $this->at('2026-01-01 00:00'), 100, -1, []),
        ] as $i => $make) {
            try {
                $make();
                self::fail('case ' . $i . ' was accepted');
            } catch (\InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }
}
