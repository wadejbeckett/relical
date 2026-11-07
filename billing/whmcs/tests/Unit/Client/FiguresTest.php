<?php

declare(strict_types=1);

namespace Relical\Whmcs\Tests\Unit\Client;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use WHMCS\Module\Server\Relical\Client\Figures;
use WHMCS\Module\Server\Relical\Whmcs\CurrencyRow;

/**
 * Amounts and sizes on the client panel and page: to the cent in the
 * currency's own form, space used cut (never raised), space billed exact.
 */
#[CoversClass(Figures::class)]
final class FiguresTest extends TestCase
{
    public function testMoneyInTheCurrencysForm(): void
    {
        self::assertSame('R1,250.00', Figures::money(125_000, new CurrencyRow(1, 'ZAR', '1', true, 'R', '', 2)));
        self::assertSame('R1250.05', Figures::money(125_005, new CurrencyRow(1, 'ZAR', '1', true, 'R', '', 1)));
        self::assertSame('€1.234,50', Figures::money(123_450, new CurrencyRow(2, 'EUR', '0.05', false, '€', '', 3)));
        self::assertSame('$0.07 USD', Figures::money(7, new CurrencyRow(3, 'USD', '0.06', false, '$', ' USD', 4)));
        self::assertSame('GBP 8.00', Figures::money(800, new CurrencyRow(4, 'GBP', '0.04', false)));
    }

    public function testANegativeAmountIsRefused(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        Figures::money(-1, new CurrencyRow(1, 'ZAR', '1', true));
    }

    public function testSpaceUsedIsCutToOneDecimal(): void
    {
        self::assertSame('141.7', Figures::usedGb(141_799_999_999));
        self::assertSame('0.0', Figures::usedGb(99_999_999));
        self::assertSame('0.1', Figures::usedGb(100_000_000));
        self::assertSame('0.0', Figures::usedGb(0));
    }

    public function testSpaceBilledIsExact(): void
    {
        self::assertSame('200', Figures::exactGb(200_000_000_000));
        self::assertSame('0.5', Figures::exactGb(500_000_000));
        self::assertSame('100.25', Figures::exactGb(100_250_000_000));
    }
}
