<?php

// SPDX-License-Identifier: GPL-3.0-or-later

declare(strict_types=1);

namespace Relical\Whmcs\Tests\Unit\Billing;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use WHMCS\Module\Server\Relical\Billing\Convert;
use WHMCS\Module\Server\Relical\Billing\Money;

/**
 * Plan W2 and D3.2: a default-currency price times WHMCS's rate, in decimal
 * string arithmetic, rounded up to the cent.
 */
#[CoversClass(Convert::class)]
final class ConvertTest extends TestCase
{
    public function testBlockPriceAtExampleRate(): void
    {
        self::assertSame(50, Convert::cents(Money::parse('10.00'), '0.05'));
    }

    public function testRecoveryFeeAtExampleRate(): void
    {
        self::assertSame(6600, Convert::cents(Money::parse('1320.00'), '0.05'));
    }

    public function testFractionOfACentIsRoundedUp(): void
    {
        // 0.33 x 0.05 = 0.0165: 1.65 cents, billed as 2.
        self::assertSame(2, Convert::cents(Money::parse('0.33'), '0.05'));
    }

    public function testTheSmallestFractionIsRoundedUp(): void
    {
        self::assertSame(1, Convert::cents(1, '0.00001'));
        self::assertSame(1001, Convert::cents(1000, '1.00001'));
    }

    public function testExactProductIsNotRaised(): void
    {
        self::assertSame(1000, Convert::cents(1000, '1'));
        self::assertSame(1000, Convert::cents(1000, '1.00000'));
        self::assertSame(1850, Convert::cents(1000, '1.85'));
        self::assertSame(0, Convert::cents(0, '0.05'));
    }

    public function testRateWithFiveDecimalsAsWhmcsStoresIt(): void
    {
        // 10.00 x 18.50431 = 185.0431: 18505 cents after rounding up.
        self::assertSame(18505, Convert::cents(1000, '18.50431'));
        self::assertSame(50, Convert::cents(1000, '0.05000'));
    }

    public function testFloatArithmeticWouldGetThisWrong(): void
    {
        // 0.1 + 0.2 style trap: 7 x 0.29 = 2.03 exactly; a float product is
        // 2.0299999999999998 and 1.15 x 100 is 114.99999999999999.
        self::assertSame(203, Convert::cents(700, '0.29'));
        self::assertSame(115, Convert::cents(100, '1.15'));
    }

    public function testTrailingZerosBeyondTheExactScaleAreAccepted(): void
    {
        self::assertSame(1000, Convert::cents(1000, '1.' . str_repeat('0', 25)));
        self::assertSame(50, Convert::cents(1000, '0.05' . str_repeat('0', 25)));
    }

    public function testMoreSignificantDecimalsThanCanBeExactAreRefused(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        Convert::cents(1000, '0.' . str_repeat('0', 18) . '1');
    }

    public function testZeroRateIsRefused(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        Convert::cents(1000, '0.00000');
    }

    public function testNegativeRateIsRefused(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        Convert::cents(1000, '-0.05');
    }

    public function testMalformedRatesAreRefused(): void
    {
        $refused = 0;
        $bad = ['', '0,05', '5e-2', '.05', '0.05 ', '1.', 'abc', '00.05', '+0.05'];
        foreach ($bad as $rate) {
            try {
                Convert::cents(1000, $rate);
            } catch (\InvalidArgumentException) {
                $refused++;
            }
        }
        self::assertSame(count($bad), $refused);
    }

    public function testNegativeAmountIsRefused(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        Convert::cents(-1, '0.05');
    }

    public function testOverflowIsRefusedNotWrapped(): void
    {
        $this->expectException(\OverflowException::class);
        Convert::cents(PHP_INT_MAX, '2');
    }

    public function testLargeProductThatFitsIsExact(): void
    {
        self::assertSame(PHP_INT_MAX, Convert::cents(PHP_INT_MAX, '1'));
        // 1844674407370955161 x 0.5 = 922337203685477580.5, rounded up.
        self::assertSame(922337203685477581, Convert::cents(1844674407370955161, '0.5'));
    }

    public function testProductBeyondAnIntegerIsRefusedEvenWhenTheResultWouldFit(): void
    {
        $this->expectException(\OverflowException::class);
        Convert::cents(PHP_INT_MAX, '0.5');
    }

    /**
     * @return array<string, array{string}>
     */
    public static function oversizedRates(): array
    {
        return [
            'one above the largest integer' => ['9223372036854775808'],
            'more digits than an integer' => ['99999999999999999999'],
            'too large with a fraction' => ['92233720368547758.08'],
        ];
    }

    #[DataProvider('oversizedRates')]
    public function testRateBeyondAnIntegerIsRefusedNotSaturated(string $rate): void
    {
        $this->expectException(\OverflowException::class);
        Convert::cents(1, $rate);
    }
}
