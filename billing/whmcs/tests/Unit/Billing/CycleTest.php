<?php

// SPDX-License-Identifier: GPL-3.0-or-later

declare(strict_types=1);

namespace Relical\Whmcs\Tests\Unit\Billing;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use WHMCS\Module\Server\Relical\Billing\Cycle;

/**
 * Plan W2 and D3.3: every recurring cycle is a whole number of month slots;
 * one-time and free addons are refused.
 */
#[CoversClass(Cycle::class)]
final class CycleTest extends TestCase
{
    public function testRecurringCyclesAsWhmcsNamesThem(): void
    {
        self::assertSame(1, Cycle::months('Monthly'));
        self::assertSame(3, Cycle::months('Quarterly'));
        self::assertSame(6, Cycle::months('Semi-Annually'));
        self::assertSame(12, Cycle::months('Annually'));
        self::assertSame(24, Cycle::months('Biennially'));
        self::assertSame(36, Cycle::months('Triennially'));
    }

    public function testPricingKeySpellings(): void
    {
        self::assertSame(1, Cycle::months('monthly'));
        self::assertSame(6, Cycle::months('semiannually'));
        self::assertSame(12, Cycle::months('ANNUALLY'));
    }

    public function testOneTimeIsRefused(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('one-time or free');
        Cycle::months('One Time');
    }

    public function testFreeAccountIsRefused(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('one-time or free');
        Cycle::months('Free Account');
    }

    public function testFreeIsRefused(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('one-time or free');
        Cycle::months('Free');
    }

    public function testUnknownAndEmptyAreRefused(): void
    {
        $refused = 0;
        foreach (['', 'Weekly', 'Daily', 'Annual', '12'] as $cycle) {
            try {
                Cycle::months($cycle);
            } catch (\InvalidArgumentException) {
                $refused++;
            }
        }
        self::assertSame(5, $refused);
    }
}
