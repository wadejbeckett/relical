<?php

declare(strict_types=1);

namespace Relical\Whmcs\Tests\Unit\Support;

use Illuminate\Database\Connection;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Relical\Whmcs\Tests\Support\SqliteCapsule;
use Relical\Whmcs\Tests\Support\WhmcsTables;
use WHMCS\Module\Server\Relical\Support\Settings;
use WHMCS\Module\Server\Relical\Whmcs\CapsuleRepository;

final class SettingsTest extends TestCase
{
    private const PIN = '0123456789abcdef0123456789abcdef0123456789abcdef0123456789abcdef';

    private Connection $db;
    private CapsuleRepository $repo;

    protected function setUp(): void
    {
        $this->db = SqliteCapsule::connection();
        $this->repo = new CapsuleRepository($this->db);
    }

    /**
     * @param array<string, string> $stored
     */
    private function settings(array $stored): Settings
    {
        foreach ($stored as $setting => $value) {
            WhmcsTables::insert($this->db, 'tbladdonmodules', ['module' => 'relicalbilling', 'setting' => $setting, 'value' => $value]);
        }

        return Settings::load($this->repo);
    }

    public function testTheDefaultsApplyWhenNothingIsStored(): void
    {
        $s = $this->settings([]);

        self::assertNull($s->archiveAddonId());
        self::assertNull($s->blockPriceCents());
        self::assertSame([], $s->otherBlockPrices());
        self::assertSame([], $s->otherRecoveryFees());
        self::assertSame(100, $s->blockGb());
        self::assertSame(100_000_000_000, $s->blockBytes());
        self::assertSame(1, $s->floorBlocks());
        self::assertTrue($s->storageTermsValid());
        self::assertSame('stored', $s->billedSize());
        self::assertNull($s->recoveryFeeCents());
        self::assertSame(3, $s->staleAlertDays());
        self::assertSame(40, $s->catchupDays());
        self::assertSame(24, $s->pendingAlertHours());
        self::assertTrue($s->overdueFallback());
        self::assertSame([], $s->scopeClientIds());
        self::assertTrue($s->scopeValid());
        self::assertTrue($s->inScope(7));
        self::assertFalse($s->billingPaused());
        self::assertFalse($s->verboseUsageLog());
        self::assertSame([], $s->tlsPins());
        self::assertSame('system', $s->alertType());

        // Nothing is invalid, but what must be set before anything is sold
        // or billed is listed.
        self::assertSame(['archive_addon_id', 'archive_block_price'], array_keys($s->problems()));
    }

    public function testTheShippedDefaultsAreTheFieldDefaults(): void
    {
        $fields = Settings::fields();

        self::assertSame(Settings::KEYS, array_keys($fields));
        self::assertSame('', $fields['archive_block_price']['Default']);
        self::assertSame('', $fields['recovery_fee']['Default']);
        self::assertSame('100', $fields['archive_block_gb']['Default']);
        self::assertSame('1', $fields['archive_floor_blocks']['Default']);
        self::assertSame('stored', $fields['archive_billed_size']['Default']);
        self::assertSame('3', $fields['stale_alert_days']['Default']);
        self::assertSame('40', $fields['catchup_days']['Default']);
        self::assertSame('24', $fields['pending_alert_hours']['Default']);
        self::assertSame('yes', $fields['overdue_fallback']['Default']);
        self::assertSame('', $fields['billing_paused']['Default']);
        self::assertSame('', $fields['verbose_usage_log']['Default']);
        self::assertSame('system', $fields['alert_type']['Default']);
        foreach ($fields as $key => $field) {
            self::assertNotSame('', $field['FriendlyName'], $key);
            self::assertNotSame('', $field['Description'], $key);
            self::assertContains($field['Type'], ['text', 'textarea', 'yesno', 'dropdown'], $key);
            self::assertDoesNotMatchRegularExpression('/\b(?:vat|tax)\b/i', $field['FriendlyName'] . ' ' . $field['Description'], $key);
        }
    }

    /**
     * An empty recovery fee never makes recovery free: a held archive is not
     * resumed until a fee is set and paid (D2, W18), and the description
     * says so instead of promising no fee.
     */
    public function testTheRecoveryFeeDescriptionSaysAnEmptyFeeHoldsTheArchive(): void
    {
        $description = Settings::fields()['recovery_fee']['Description'];

        self::assertStringNotContainsString('raise no fee', $description);
        self::assertStringContainsString('not resumed until a fee is set and paid', $description);
    }

    public function testValidValuesAreRead(): void
    {
        $addon = WhmcsTables::insert($this->db, 'tbladdons', ['name' => 'Email Archiving', 'module' => 'relical']);
        $s = $this->settings([
            'archive_addon_id' => (string) $addon,
            'archive_block_price' => '10.00',
            'archive_prices_other' => "EUR=0.50;66.00\r\nUSD=0.60\n\n gbp = ;55.5 ",
            'archive_block_gb' => '50',
            'archive_floor_blocks' => '0',
            'archive_billed_size' => 'archived',
            'recovery_fee' => '1320',
            'stale_alert_days' => '30',
            'catchup_days' => '32',
            'pending_alert_hours' => '168',
            'overdue_fallback' => '',
            'scope_client_ids' => '12, 34' . "\n" . '56',
            'billing_paused' => 'on',
            'verbose_usage_log' => 'on',
            'tls_pins' => "Panel.Example.test=" . strtoupper(implode(':', str_split(self::PIN, 2))) . "\n192.0.2.10 = " . self::PIN,
            'alert_type' => 'account',
        ]);

        self::assertSame([], $s->problems());
        self::assertSame($addon, $s->archiveAddonId());
        self::assertSame(1000, $s->blockPriceCents());
        // A part left empty is not given here, so WHMCS's rate applies to it.
        self::assertSame(['EUR' => 50, 'USD' => 60], $s->otherBlockPrices());
        self::assertSame(['EUR' => 6600, 'GBP' => 5550], $s->otherRecoveryFees());
        self::assertSame(50, $s->blockGb());
        self::assertSame(50_000_000_000, $s->blockBytes());
        self::assertSame(0, $s->floorBlocks());
        self::assertSame('archived', $s->billedSize());
        self::assertSame(132000, $s->recoveryFeeCents());
        self::assertSame(30, $s->staleAlertDays());
        self::assertSame(32, $s->catchupDays());
        self::assertSame(168, $s->pendingAlertHours());
        self::assertFalse($s->overdueFallback());
        self::assertSame([12, 34, 56], $s->scopeClientIds());
        self::assertTrue($s->inScope(34));
        self::assertFalse($s->inScope(35));
        self::assertTrue($s->billingPaused());
        self::assertTrue($s->verboseUsageLog());
        self::assertSame(['panel.example.test' => self::PIN, '192.0.2.10' => self::PIN], $s->tlsPins());
        self::assertSame('account', $s->alertType());
    }

    public function testEntityEncodedValuesAreDecodedBeforeTheyAreRead(): void
    {
        // WHMCS HTML-encodes what an administrator types before storing it.
        $s = $this->settings([
            'archive_block_price' => '10&#46;00',
            'archive_prices_other' => 'EUR&#61;0.50&#59;66.00',
            'scope_client_ids' => '12&#44;34',
            'tls_pins' => 'panel.example.test&#x3D;' . self::PIN,
        ]);

        self::assertSame(1000, $s->blockPriceCents());
        self::assertSame(['EUR' => 50], $s->otherBlockPrices());
        self::assertSame(['EUR' => 6600], $s->otherRecoveryFees());
        self::assertSame([12, 34], $s->scopeClientIds());
        self::assertSame(['panel.example.test' => self::PIN], $s->tlsPins());
    }

    public function testAnEncodedValueThatIsNotAPriceIsRefusedAfterDecoding(): void
    {
        $s = $this->settings(['archive_block_price' => '&quot;10.00&quot;']);

        self::assertNull($s->blockPriceCents());
        self::assertStringContainsString('"10.00"', $s->problems()['archive_block_price']);
    }

    public function testAnEmptyPriceIsNotSetNeverZero(): void
    {
        $s = $this->settings(['archive_block_price' => '', 'recovery_fee' => '  ']);

        self::assertNull($s->blockPriceCents());
        self::assertNull($s->recoveryFeeCents());
        self::assertArrayHasKey('archive_block_price', $s->problems());
        // No fee is fine: a fee is only raised when one is set.
        self::assertArrayNotHasKey('recovery_fee', $s->problems());
    }

    /**
     * @return array<string, array{string}>
     */
    public static function badPrices(): array
    {
        return [
            'three decimals' => ['10.005'],
            'three decimals, zero last' => ['10.000'],
            'zero' => ['0'],
            'zero with decimals' => ['0.00'],
            'negative' => ['-10.00'],
            'comma decimal' => ['10,00'],
            'thousands separator' => ['1,320.00'],
            'currency sign' => ['R10'],
            'exponent' => ['1e3'],
            'word' => ['ten'],
            'too large' => ['999999999999999999999'],
        ];
    }

    #[DataProvider('badPrices')]
    public function testAnInvalidPriceIsNotSetNeverRoundedOrZero(string $value): void
    {
        $s = $this->settings([
            'archive_block_price' => $value,
            'recovery_fee' => $value,
            'archive_prices_other' => 'EUR=' . $value . ';' . $value,
        ]);

        self::assertNull($s->blockPriceCents());
        self::assertNull($s->recoveryFeeCents());
        // The currency stays listed as given, with no price: WHMCS's rate is
        // not put in place of a price the administrator typed wrongly.
        self::assertSame(['EUR' => null], $s->otherBlockPrices());
        self::assertSame(['EUR' => null], $s->otherRecoveryFees());
        self::assertArrayHasKey('archive_block_price', $s->problems());
        self::assertArrayHasKey('recovery_fee', $s->problems());
        self::assertArrayHasKey('archive_prices_other', $s->problems());
    }

    public function testThreeDecimalsAreRefusedWithTheReason(): void
    {
        $s = $this->settings(['archive_block_price' => '10.005']);

        self::assertNull($s->blockPriceCents());
        self::assertStringContainsString('at most two decimals', $s->problems()['archive_block_price']);
        self::assertStringContainsString('no storage is billed', $s->problems()['archive_block_price']);
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function badOtherPrices(): array
    {
        return [
            'no equals sign' => ['EUR 0.50', 'EUR'],
            'colon' => ['EUR: 0.60', 'EUR'],
            'three parts' => ['EUR=0.50;66.00;1', 'EUR'],
            'code too long' => ['EUROPEANUNIT=0.50', 'EUROPEANUNIT'],
        ];
    }

    #[DataProvider('badOtherPrices')]
    public function testALineOfOtherPricesThatCannotBeReadLeavesItsCurrencyNotSet(string $line, string $code): void
    {
        $s = $this->settings(['archive_prices_other' => "USD=0.60\n" . $line]);

        self::assertArrayHasKey('archive_prices_other', $s->problems());
        self::assertSame(60, $s->otherBlockPrices()['USD']);
        // Neither the rate nor any other figure stands in for the line.
        self::assertArrayHasKey($code, $s->otherBlockPrices());
        self::assertNull($s->otherBlockPrices()[$code]);
        self::assertNull($s->otherRecoveryFees()[$code]);
    }

    public function testALineWithNoCurrencyCodeIsListed(): void
    {
        $s = $this->settings(['archive_prices_other' => "=0.50\nUSD=0.60"]);

        self::assertArrayHasKey('archive_prices_other', $s->problems());
        self::assertSame(['USD' => 60], $s->otherBlockPrices());
    }

    public function testACurrencyListedTwiceIsNotSet(): void
    {
        $s = $this->settings(['archive_prices_other' => "EUR=0.50\neur=0.60"]);

        self::assertSame(['EUR' => null], $s->otherBlockPrices());
        self::assertSame(['EUR' => null], $s->otherRecoveryFees());
        self::assertStringContainsString('EUR', $s->problems()['archive_prices_other']);
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function badSizes(): array
    {
        return [
            'block zero' => ['archive_block_gb', '0'],
            'block too large' => ['archive_block_gb', '100001'],
            'block decimal' => ['archive_block_gb', '100.5'],
            'block with unit' => ['archive_block_gb', '100GB'],
            'block empty' => ['archive_block_gb', ''],
            'block negative' => ['archive_block_gb', '-100'],
            'floor too large' => ['archive_floor_blocks', '1001'],
            'floor negative' => ['archive_floor_blocks', '-1'],
            'floor word' => ['archive_floor_blocks', 'one'],
            'floor empty' => ['archive_floor_blocks', ''],
        ];
    }

    #[DataProvider('badSizes')]
    public function testAnInvalidBlockSizeOrFloorStopsTheStorageChargeAndIsNeverClamped(string $key, string $value): void
    {
        $s = $this->settings(['archive_block_price' => '10.00', $key => $value]);

        self::assertFalse($s->storageTermsValid());
        self::assertArrayHasKey($key, $s->problems());
        self::assertStringContainsString('no storage is billed', $s->problems()[$key]);
    }

    public function testTheLimitsOfTheBlockSizeAndFloorAreAccepted(): void
    {
        $low = Settings::fromStored(['archive_block_gb' => '1', 'archive_floor_blocks' => '0'], $this->repo);
        $high = Settings::fromStored(['archive_block_gb' => '100000', 'archive_floor_blocks' => '1000'], $this->repo);

        self::assertTrue($low->storageTermsValid());
        self::assertSame(1_000_000_000, $low->blockBytes());
        self::assertSame(0, $low->floorBlocks());
        self::assertTrue($high->storageTermsValid());
        self::assertSame(100_000_000_000_000, $high->blockBytes());
        self::assertSame(1000, $high->floorBlocks());
    }

    public function testAnInvalidBilledSizeIsNotGuessed(): void
    {
        $s = $this->settings(['archive_billed_size' => 'Stored size']);

        self::assertNull($s->billedSize());
        self::assertArrayHasKey('archive_billed_size', $s->problems());
    }

    /**
     * @return array<string, array{string, string, int}>
     */
    public static function badLimits(): array
    {
        return [
            'stale zero' => ['stale_alert_days', '0', 3],
            'stale too many' => ['stale_alert_days', '31', 3],
            'catch-up too soon' => ['catchup_days', '31', 40],
            'catch-up too late' => ['catchup_days', '91', 40],
            'catch-up word' => ['catchup_days', 'forty', 40],
            'pending zero' => ['pending_alert_hours', '0', 24],
            'pending too many' => ['pending_alert_hours', '169', 24],
            'pending decimal' => ['pending_alert_hours', '1.5', 24],
        ];
    }

    #[DataProvider('badLimits')]
    public function testAnInvalidLimitTakesItsDefaultAndIsListedNotClamped(string $key, string $value, int $default): void
    {
        $s = $this->settings([$key => $value]);

        $read = match ($key) {
            'stale_alert_days' => $s->staleAlertDays(),
            'catchup_days' => $s->catchupDays(),
            'pending_alert_hours' => $s->pendingAlertHours(),
            default => throw new \LogicException('no reader for ' . $key),
        };
        self::assertSame($default, $read);
        self::assertArrayHasKey($key, $s->problems());
        self::assertStringContainsString((string) $default, $s->problems()[$key]);
    }

    /**
     * @return array<string, array{string, bool}>
     */
    public static function yesNoValues(): array
    {
        return [
            'on' => ['on', true],
            'yes' => ['yes', true],
            'one' => ['1', true],
            'empty' => ['', false],
            'off' => ['off', false],
            'no' => ['no', false],
        ];
    }

    #[DataProvider('yesNoValues')]
    public function testYesNoValuesAreRead(string $value, bool $expected): void
    {
        $s = $this->settings(['overdue_fallback' => $value, 'billing_paused' => $value, 'verbose_usage_log' => $value]);

        self::assertSame($expected, $s->overdueFallback());
        self::assertSame($expected, $s->billingPaused());
        self::assertSame($expected, $s->verboseUsageLog());
        self::assertArrayNotHasKey('overdue_fallback', $s->problems());
    }

    public function testAnUnreadableYesNoTakesItsDefaultAndIsListed(): void
    {
        $s = $this->settings(['overdue_fallback' => 'maybe', 'billing_paused' => 'maybe', 'verbose_usage_log' => 'maybe']);

        self::assertTrue($s->overdueFallback());
        self::assertFalse($s->billingPaused());
        self::assertFalse($s->verboseUsageLog());
        self::assertArrayHasKey('overdue_fallback', $s->problems());
        self::assertArrayHasKey('billing_paused', $s->problems());
        self::assertArrayHasKey('verbose_usage_log', $s->problems());
    }

    /**
     * @return array<string, array{string}>
     */
    public static function badScopes(): array
    {
        return [
            'a word' => ['12,abc'],
            'zero' => ['12,0'],
            'negative' => ['12,-3'],
            'decimal' => ['12,3.5'],
            'separators only' => [' , , '],
        ];
    }

    #[DataProvider('badScopes')]
    public function testAnUnreadableScopeReachesNoClientNeverEveryClient(string $value): void
    {
        $s = $this->settings(['scope_client_ids' => $value]);

        self::assertFalse($s->scopeValid());
        self::assertFalse($s->inScope(12));
        self::assertFalse($s->inScope(3));
        self::assertArrayHasKey('scope_client_ids', $s->problems());
    }

    public function testAScopeListsEachClientOnce(): void
    {
        $s = $this->settings(['scope_client_ids' => "34,12;34\n12"]);

        self::assertTrue($s->scopeValid());
        self::assertSame([34, 12], $s->scopeClientIds());
    }

    public function testTheArchivingAddonMustUseThisModule(): void
    {
        $other = WhmcsTables::insert($this->db, 'tbladdons', ['name' => 'Backup', 'module' => 'otherbackup']);
        $s = $this->settings(['archive_addon_id' => (string) $other]);

        self::assertNull($s->archiveAddonId());
        self::assertStringContainsString('Relical for WHMCS', $s->problems()['archive_addon_id']);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function badAddonIds(): array
    {
        return [
            'no such add-on' => ['999'],
            'a word' => ['archiving'],
            'zero' => ['0'],
            'negative' => ['-1'],
        ];
    }

    #[DataProvider('badAddonIds')]
    public function testAnArchivingAddonThatIsNotARelicalAddonIsNotSet(string $value): void
    {
        $s = $this->settings(['archive_addon_id' => $value]);

        self::assertNull($s->archiveAddonId());
        self::assertArrayHasKey('archive_addon_id', $s->problems());
    }

    public function testBadPinLinesAreListedAndAHostPinnedTwiceDifferentlyIsNotPinned(): void
    {
        $other = str_repeat('f', 64);
        $s = $this->settings([
            'tls_pins' => implode("\n", [
                'panel.example.test=' . self::PIN,
                'panel.example.test=' . $other,
                'short.example.test=abcd',
                'https://scheme.example.test=' . self::PIN,
                'no-equals.example.test ' . self::PIN,
                'good.example.test=' . $other,
                'good.example.test=' . $other,
            ]),
        ]);

        self::assertSame(['good.example.test' => $other], $s->tlsPins());
        $problem = $s->problems()['tls_pins'];
        self::assertStringContainsString('panel.example.test', $problem);
        self::assertStringContainsString('short.example.test', $problem);
    }

    public function testAnUnknownAlertTypeTakesTheDefault(): void
    {
        $s = $this->settings(['alert_type' => 'everyone']);

        self::assertSame('system', $s->alertType());
        self::assertArrayHasKey('alert_type', $s->problems());
    }

    public function testRowsOfOtherModulesAndUnknownSettingsAreIgnored(): void
    {
        WhmcsTables::insert($this->db, 'tbladdonmodules', ['module' => 'othermodule', 'setting' => 'archive_block_price', 'value' => '1.00']);
        $s = $this->settings(['archive_block_price' => '10.00', 'backup_block_price' => '5.00', 'version' => '0.1.0', 'access' => '1']);

        self::assertSame(1000, $s->blockPriceCents());
        self::assertArrayNotHasKey('backup_block_price', $s->problems());
    }
}
