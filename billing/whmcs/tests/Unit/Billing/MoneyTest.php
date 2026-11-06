<?php

// SPDX-License-Identifier: GPL-3.0-or-later

declare(strict_types=1);

namespace Relical\Whmcs\Tests\Unit\Billing;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use WHMCS\Module\Server\Relical\Billing\Money;

/**
 * Plan W2 and 4.1: integer cents; a price with more than two decimals is
 * refused, never rounded.
 */
#[CoversClass(Money::class)]
final class MoneyTest extends TestCase
{
    public function testParsesTwoDecimals(): void
    {
        self::assertSame(1000, Money::parse('10.00'));
        self::assertSame(132000, Money::parse('1320.00'));
        self::assertSame(8500, Money::parse('85.00'));
        self::assertSame(33, Money::parse('0.33'));
        self::assertSame(5, Money::parse('0.05'));
    }

    public function testParsesFewerDecimals(): void
    {
        self::assertSame(1000, Money::parse('10'));
        self::assertSame(1050, Money::parse('10.5'));
        self::assertSame(0, Money::parse('0'));
        self::assertSame(0, Money::parse('0.00'));
    }

    public function testThreeDecimalsAreRefusedNotRounded(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        Money::parse('10.005');
    }

    public function testThreeDecimalsWithTrailingZeroAreRefused(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        Money::parse('10.000');
    }

    public function testEveryMalformedAmountIsRefused(): void
    {
        $refused = 0;
        $bad = ['', '-1.00', '+1.00', '1,320.00', '1 320.00', '1e3', '.50', '10.', '010.00', ' 10.00', "10.00\n",
            '10.00 ', 'R10.00', 'abc', '0x10', '10,00', 'NaN', 'INF'];
        foreach ($bad as $amount) {
            try {
                Money::parse($amount);
            } catch (\InvalidArgumentException) {
                $refused++;
            }
        }
        self::assertSame(count($bad), $refused);
    }

    public function testLargestAmountParsesAndOneMoreOverflows(): void
    {
        $maxWhole = intdiv(PHP_INT_MAX, 100);
        $maxFraction = PHP_INT_MAX % 100;
        self::assertSame(PHP_INT_MAX, Money::parse($maxWhole . '.' . str_pad((string) $maxFraction, 2, '0', STR_PAD_LEFT)));
        self::assertSame(($maxWhole - 1) * 100 + 99, Money::parse(($maxWhole - 1) . '.99'));

        $this->expectException(\OverflowException::class);
        Money::parse($maxWhole . '.' . str_pad((string) ($maxFraction + 1), 2, '0', STR_PAD_LEFT));
    }

    public function testNextWholeAmountOverflows(): void
    {
        $this->expectException(\OverflowException::class);
        Money::parse((intdiv(PHP_INT_MAX, 100) + 1) . '.00');
    }

    public function testAmountWithMoreDigitsThanAnIntegerOverflows(): void
    {
        $this->expectException(\OverflowException::class);
        Money::parse('99999999999999999999999.00');
    }

    public function testFormatsForWhmcs(): void
    {
        self::assertSame('10.00', Money::format(1000));
        self::assertSame('0.05', Money::format(5));
        self::assertSame('0.00', Money::format(0));
        self::assertSame('1320.00', Money::format(132000));
        self::assertSame('66.00', Money::format(6600));
        self::assertSame('-2.50', Money::format(-250));
        self::assertSame('7.33', Money::format(733));
    }

    public function testFormatAndParseRoundTrip(): void
    {
        foreach ([0, 1, 9, 10, 99, 100, 101, 132000, PHP_INT_MAX] as $cents) {
            self::assertSame($cents, Money::parse(Money::format($cents)));
        }
    }

    public function testTimes(): void
    {
        self::assertSame(2000, Money::times(1000, 2));
        self::assertSame(0, Money::times(1000, 0));
        self::assertSame(0, Money::times(0, 12));
    }

    public function testTimesRefusesOverflow(): void
    {
        $this->expectException(\OverflowException::class);
        Money::times(intdiv(PHP_INT_MAX, 2) + 1, 2);
    }

    public function testTimesRefusesNegativeCount(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        Money::times(1000, -1);
    }

    public function testTimesRefusesNegativePrice(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        Money::times(-1, 1);
    }

    public function testFormatRefusesTheSmallestIntegerNotTypeErrors(): void
    {
        $this->expectException(\OverflowException::class);
        Money::format(PHP_INT_MIN);
    }

    public function testSum(): void
    {
        self::assertSame(12500, Money::sum([8500, 2000, 2000]));
        self::assertSame(0, Money::sum([]));
    }

    public function testSumRefusesOverflow(): void
    {
        $this->expectException(\OverflowException::class);
        Money::sum([PHP_INT_MAX, 1]);
    }

    public function testSumRefusesNegative(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        Money::sum([1000, -1]);
    }
}
