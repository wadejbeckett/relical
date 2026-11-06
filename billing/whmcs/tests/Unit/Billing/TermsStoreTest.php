<?php

declare(strict_types=1);

namespace Relical\Whmcs\Tests\Unit\Billing;

use Illuminate\Database\Connection;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Relical\Whmcs\Tests\Support\SqliteCapsule;
use Relical\Whmcs\Tests\Support\WhmcsTables;
use WHMCS\Module\Server\Relical\Billing\TermsRow;
use WHMCS\Module\Server\Relical\Billing\TermsStore;
use WHMCS\Module\Server\Relical\Support\Settings;
use WHMCS\Module\Server\Relical\Whmcs\CapsuleRepository;
use WHMCS\Module\Server\Relical\Whmcs\Schema;

final class TermsStoreTest extends TestCase
{
    private Connection $db;
    private CapsuleRepository $repo;
    private TermsStore $store;
    private \DateTimeImmutable $now;

    protected function setUp(): void
    {
        $this->db = SqliteCapsule::connection();
        Schema::install($this->db);
        $this->repo = new CapsuleRepository($this->db);
        $this->now = new \DateTimeImmutable('2026-11-03 10:00:00');
        $this->store = new TermsStore($this->db, $this->repo, fn (): \DateTimeImmutable => $this->now);
        WhmcsTables::insert($this->db, 'tblcurrencies', ['code' => 'ZAR', 'rate' => '1.00000', 'default' => 1]);
        WhmcsTables::insert($this->db, 'tblcurrencies', ['code' => 'EUR', 'rate' => '0.05000', 'default' => 0]);
    }

    /**
     * Saves $stored as the module's settings, as WHMCS's settings page
     * does: every row of the module is replaced.
     *
     * @param array<string, string> $stored
     */
    private function save(array $stored): void
    {
        $this->db->table('tbladdonmodules')->where('module', Settings::MODULE)->delete();
        foreach ($stored as $setting => $value) {
            WhmcsTables::insert($this->db, 'tbladdonmodules', ['module' => Settings::MODULE, 'setting' => $setting, 'value' => $value]);
        }
    }

    /**
     * @param array<string, string> $stored
     */
    private function settings(array $stored): Settings
    {
        $this->save($stored);

        return Settings::load($this->repo);
    }

    /**
     * @param array<string, string> $stored
     */
    private function sync(array $stored, string $by = 'admin:1'): TermsRow
    {
        $this->save($stored);

        return $this->store->sync($by);
    }

    public function testASaveWritesTermsWithAPricePerCurrency(): void
    {
        $row = $this->sync(['archive_block_price' => '10.00', 'recovery_fee' => '1320.00']);

        self::assertSame(1, $row->id);
        self::assertEquals(new \DateTimeImmutable('2026-11-03 10:00:00'), $row->effectiveFrom);
        self::assertSame(100_000_000_000, $row->blockBytes);
        self::assertSame(1, $row->floorBlocks);
        self::assertSame('admin:1', $row->savedBy);
        self::assertSame([
            'EUR' => ['block_cents' => 50, 'recovery_cents' => 6600, 'source' => 'rate', 'rate' => '0.05'],
            'ZAR' => ['block_cents' => 1000, 'recovery_cents' => 132000, 'source' => 'setting', 'rate' => null],
        ], $row->prices());
        self::assertSame('rate', $row->recoverySource('EUR'));
        self::assertSame('setting', $row->recoverySource('ZAR'));

        $stored = $this->db->table('mod_relical_terms')->get()->all();
        self::assertCount(1, $stored);
        self::assertSame('2026-11-03 10:00:00', $stored[0]->effective_from);
        self::assertSame(100_000_000_000, (int) $stored[0]->block_bytes);
        self::assertSame('admin:1', $stored[0]->saved_by);
    }

    public function testAConvertedPriceIsRoundedUpToTheCent(): void
    {
        $row = $this->sync(['archive_block_price' => '0.33', 'recovery_fee' => '0.21']);

        self::assertSame(2, $row->blockCents('EUR'));
        self::assertSame(2, $row->recoveryCents('EUR'));
        self::assertSame('0.05', $row->rate('EUR'));
    }

    public function testAPriceSetForACurrencyIsUsedAndAMissingFeeIsConverted(): void
    {
        $row = $this->sync(['archive_block_price' => '10.00', 'recovery_fee' => '1320.00', 'archive_prices_other' => 'EUR=0.60']);

        self::assertSame(60, $row->blockCents('EUR'));
        self::assertSame('setting', $row->priceSource('EUR'));
        self::assertSame(6600, $row->recoveryCents('EUR'));
        self::assertSame('rate', $row->recoverySource('EUR'));
        // The rate used for the fee is recorded.
        self::assertSame('0.05', $row->rate('EUR'));
    }

    public function testPricesSetForACurrencyNeedNoRate(): void
    {
        $this->db->table('tblcurrencies')->where('code', 'EUR')->update(['rate' => '0.00000']);
        $row = $this->sync(['archive_block_price' => '10.00', 'recovery_fee' => '1320.00', 'archive_prices_other' => 'EUR=0.60;70.00']);

        self::assertSame(['block_cents' => 60, 'recovery_cents' => 7000, 'source' => 'setting', 'rate' => null], $row->prices()['EUR']);
        self::assertSame('setting', $row->recoverySource('EUR'));
        self::assertSame([], $this->store->currencyProblems($this->settings(['archive_block_price' => '10.00', 'recovery_fee' => '1320.00', 'archive_prices_other' => 'EUR=0.60;70.00'])));
    }

    public function testACurrencyWithNoPriceAndNoRateIsReportedAndNotPriced(): void
    {
        WhmcsTables::insert($this->db, 'tblcurrencies', ['code' => 'USD', 'rate' => '0.00000', 'default' => 0]);
        $settings = $this->settings(['archive_block_price' => '10.00']);
        $row = $this->store->sync('cron');

        self::assertFalse($row->hasCurrency('USD'));
        self::assertNull($row->blockCents('USD'));
        self::assertTrue($row->hasCurrency('EUR'));
        $problems = $this->store->currencyProblems($settings);
        self::assertCount(1, $problems);
        self::assertStringContainsString('USD', $problems[0]);
    }

    public function testAnEmptyPriceIsNotSetInEveryCurrencyNeverZero(): void
    {
        $row = $this->sync(['archive_block_price' => '', 'recovery_fee' => '']);

        self::assertNull($row->blockCents('ZAR'));
        self::assertNull($row->blockCents('EUR'));
        self::assertNull($row->recoveryCents('ZAR'));
        self::assertNull($row->recoveryCents('EUR'));
        self::assertTrue($row->hasCurrency('EUR'));
        $json = (string) $this->db->table('mod_relical_terms')->value('prices');
        self::assertStringNotContainsString('"block_cents":0', $json);
    }

    public function testAnInvalidPriceIsNotSetAndNotReplacedByTheRate(): void
    {
        $row = $this->sync(['archive_block_price' => '10.00', 'archive_prices_other' => 'EUR=0.505']);

        self::assertSame(1000, $row->blockCents('ZAR'));
        self::assertNull($row->blockCents('EUR'));
    }

    public function testAnInvalidBlockSizeBillsNoStorageButKeepsTheFee(): void
    {
        $row = $this->sync(['archive_block_price' => '10.00', 'recovery_fee' => '1320.00', 'archive_prices_other' => 'EUR=0.60', 'archive_block_gb' => '0']);

        self::assertNull($row->blockCents('ZAR'));
        self::assertNull($row->blockCents('EUR'));
        self::assertSame(132000, $row->recoveryCents('ZAR'));
    }

    public function testAnUnchangedSaveWritesNothingAndAChangedSaveWritesANewRow(): void
    {
        $first = $this->sync(['archive_block_price' => '10.00']);
        $this->now = new \DateTimeImmutable('2026-11-04 08:00:00');
        $again = $this->sync(['archive_block_price' => '10.00'], 'cron');

        self::assertSame($first->id, $again->id);
        self::assertSame('admin:1', $again->savedBy);
        self::assertSame(1, $this->db->table('mod_relical_terms')->count());

        $this->now = new \DateTimeImmutable('2026-11-05 08:00:00');
        $second = $this->sync(['archive_block_price' => '12.00']);

        self::assertSame(2, $second->id);
        self::assertEquals(new \DateTimeImmutable('2026-11-05 08:00:00'), $second->effectiveFrom);
        self::assertSame(1200, $second->blockCents('ZAR'));

        // The earlier terms are kept as they were, for the slots that began under them.
        $all = $this->store->all();
        self::assertCount(2, $all);
        self::assertSame(1000, $all[0]->blockCents('ZAR'));
        self::assertEquals(new \DateTimeImmutable('2026-11-03 10:00:00'), $all[0]->effectiveFrom);
        self::assertSame(2, $this->store->latest()?->id);
    }

    public function testEachTermsSettingWritesANewRowWhenItChanges(): void
    {
        $base = ['archive_block_price' => '10.00', 'recovery_fee' => '1320.00'];
        $this->sync($base);
        $changes = [
            ['archive_block_gb' => '50'],
            ['archive_floor_blocks' => '0'],
            ['recovery_fee' => '1500.00'],
            ['archive_prices_other' => 'EUR=0.55'],
        ];
        $expected = 1;
        foreach ($changes as $change) {
            $base = array_merge($base, $change);
            $this->sync($base);
            ++$expected;
            self::assertSame($expected, $this->db->table('mod_relical_terms')->count(), json_encode($change));
        }
        // Settings outside the terms write no row.
        $this->sync(array_merge($base, ['stale_alert_days' => '5', 'billing_paused' => 'on']));
        self::assertSame($expected, $this->db->table('mod_relical_terms')->count());
    }

    public function testARateChangeWritesANewRowWithTheNewRate(): void
    {
        $this->sync(['archive_block_price' => '10.00']);
        $this->db->table('tblcurrencies')->where('code', 'EUR')->update(['rate' => '0.06000']);
        $row = $this->sync(['archive_block_price' => '10.00'], 'cron');

        self::assertSame(2, $row->id);
        self::assertSame(60, $row->blockCents('EUR'));
        self::assertSame('0.06', $row->rate('EUR'));
    }

    public function testTermsNeverTakeEffectBeforeTheTermsBeforeThem(): void
    {
        $this->sync(['archive_block_price' => '10.00']);
        $this->now = new \DateTimeImmutable('2026-11-02 10:00:00');
        $row = $this->sync(['archive_block_price' => '12.00']);

        self::assertEquals(new \DateTimeImmutable('2026-11-03 10:00:00'), $row->effectiveFrom);
    }

    public function testCurrenciesThatThePricesNameWronglyAreReported(): void
    {
        $settings = $this->settings(['archive_block_price' => '10.00', 'archive_prices_other' => "ZAR=11.00\nGBP=0.40"]);
        $row = $this->store->sync('cron');

        // The default currency's price is archive_block_price, never a line.
        self::assertSame(1000, $row->blockCents('ZAR'));
        self::assertFalse($row->hasCurrency('GBP'));
        $problems = implode(' ', $this->store->currencyProblems($settings));
        self::assertStringContainsString('ZAR', $problems);
        self::assertStringContainsString('GBP', $problems);
    }

    public function testACurrencyCodeOutsideTheFormOfTheTermsIsListedAndNotPriced(): void
    {
        $this->db->table('tblcurrencies')->where('code', 'EUR')->update(['code' => 'eur']);
        $settings = $this->settings(['archive_block_price' => '10.00', 'archive_prices_other' => 'EUR=0.60']);
        $row = $this->store->sync('cron');

        // A code outside the form the terms keep is listed and not priced.
        self::assertFalse($row->hasCurrency('eur'));
        self::assertNotSame([], $this->store->currencyProblems($settings));
    }

    public function testNoDefaultCurrencyPricesOnlyWhatIsSetPerCurrency(): void
    {
        $this->db->table('tblcurrencies')->update(['default' => 0]);
        $settings = $this->settings(['archive_block_price' => '10.00', 'archive_prices_other' => 'EUR=0.60']);
        $row = $this->store->sync('cron');

        self::assertFalse($row->hasCurrency('ZAR'));
        self::assertSame(60, $row->blockCents('EUR'));
        self::assertNotSame([], $this->store->currencyProblems($settings));
    }

    public function testASyncReadsTheSettingsSavedWhenItRunsSoAnEarlierReaderNeverRevertsThem(): void
    {
        // A cron run read the settings at 10.00 before the administrator
        // saved 12.00; the administrator page then froze 12.00.
        $this->save(['archive_block_price' => '10.00']);
        $this->store->sync('cron');
        $readByTheCron = Settings::load($this->repo);
        self::assertSame(1000, $readByTheCron->blockPriceCents());
        $this->now = new \DateTimeImmutable('2026-11-03 10:01:00');
        $this->save(['archive_block_price' => '12.00']);
        $this->store->sync('admin:1');

        // The cron's later sync prices what is saved now, not what it read.
        $this->now = new \DateTimeImmutable('2026-11-03 10:02:00');
        $row = $this->store->sync('cron');

        self::assertSame(2, $row->id);
        self::assertSame(1200, $row->blockCents('ZAR'));
        self::assertSame(2, $this->db->table('mod_relical_terms')->count());
    }

    public function testAnInvalidFeeForACurrencyIsNotSetAndNotReplacedByTheRate(): void
    {
        $row = $this->sync(['archive_block_price' => '10.00', 'recovery_fee' => '1320.00', 'archive_prices_other' => 'EUR=0.60;66.005']);

        self::assertSame(60, $row->blockCents('EUR'));
        self::assertNull($row->recoveryCents('EUR'));
        self::assertNull($row->recoverySource('EUR'));
        self::assertSame(132000, $row->recoveryCents('ZAR'));
    }

    public function testALineThatGivesNoPriceLeavesTheCurrencyUnpriced(): void
    {
        $row = $this->sync(['archive_block_price' => '10.00', 'recovery_fee' => '1320.00', 'archive_prices_other' => 'EUR=']);

        self::assertTrue($row->hasCurrency('EUR'));
        self::assertNull($row->blockCents('EUR'));
        self::assertNull($row->recoveryCents('EUR'));
        self::assertSame(1000, $row->blockCents('ZAR'));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function entriesNotOfTheShapeOfTerms(): iterable
    {
        yield 'a key missing' => ['{"ZAR":{"block_cents":1000,"recovery_cents":null,"source":"setting","rate":null}}'];
        yield 'a key more' => ['{"ZAR":{"block_cents":1000,"recovery_cents":null,"source":"setting","rate":null,"recovery_source":null,"discount":5}}'];
    }

    #[DataProvider('entriesNotOfTheShapeOfTerms')]
    public function testAStoredEntryNotOfTheShapeOfTermsIsRefused(string $prices): void
    {
        $this->db->table('mod_relical_terms')->insert([
            'effective_from' => '2026-11-01 00:00:00', 'block_bytes' => 100_000_000_000, 'floor_blocks' => 1,
            'prices' => $prices, 'saved_by' => 'admin:1',
        ]);

        $this->expectException(\UnexpectedValueException::class);
        $this->store->latest();
    }

    public function testAStoredRowThatCannotBeReadIsRefusedNotGuessed(): void
    {
        $this->db->table('mod_relical_terms')->insert([
            'effective_from' => '2026-11-01 00:00:00', 'block_bytes' => 100_000_000_000, 'floor_blocks' => 1,
            'prices' => '{"ZAR":{"block_cents":"10.00"}}', 'saved_by' => 'admin:1',
        ]);

        $this->expectException(\UnexpectedValueException::class);
        $this->store->latest();
    }

    public function testNoTermsBeforeTheFirstSave(): void
    {
        self::assertNull($this->store->latest());
        self::assertSame([], $this->store->all());
    }
}
