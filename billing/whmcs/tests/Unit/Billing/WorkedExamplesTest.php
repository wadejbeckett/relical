<?php

// SPDX-License-Identifier: GPL-3.0-or-later

declare(strict_types=1);

namespace Relical\Whmcs\Tests\Unit\Billing;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use WHMCS\Module\Server\Relical\Billing\Blocks;
use WHMCS\Module\Server\Relical\Billing\Convert;
use WHMCS\Module\Server\Relical\Billing\Cycle;
use WHMCS\Module\Server\Relical\Billing\Money;

/**
 * Plan W2 acceptance: the amounts of the worked examples of D3 (3.2 and 3.7)
 * come out of Blocks, Money, Convert and Cycle. Which slots are charged is
 * the planner's job (W3); this test pins only the arithmetic of each line.
 *
 * Terms of the examples: base 85.00, block 10.00 per 100 GB (decimal),
 * floor one block, EUR at a rate of 0.05.
 */
#[CoversClass(Blocks::class)]
#[CoversClass(Money::class)]
#[CoversClass(Convert::class)]
#[CoversClass(Cycle::class)]
final class WorkedExamplesTest extends TestCase
{
    private int $base;
    private int $block;
    private int $blockBytes;

    protected function setUp(): void
    {
        $this->base = Money::parse('85.00');
        $this->block = Money::parse('10.00');
        $this->blockBytes = Blocks::bytesForGb(100);
    }

    private function blocks(int $bytes, string $owner = Blocks::OWNER_PROVIDER): int
    {
        return Blocks::billable($bytes, $this->blockBytes, 1, $owner);
    }

    private function storage(int $blocks): int
    {
        return Money::times($this->block, $blocks);
    }

    public function testDecimalBlockAgainstBinary(): void
    {
        // D3.2: 205 GB stored is 3 blocks, R30.
        self::assertSame(3000, $this->storage($this->blocks(205_000_000_000)));
    }

    public function testCurrencyConversion(): void
    {
        // D3.2: R10.00 x 0.05 = EUR 0.50; R1,320 x 0.05 = EUR 66.00.
        self::assertSame('0.50', Money::format(Convert::cents($this->block, '0.05')));
        self::assertSame('66.00', Money::format(Convert::cents(Money::parse('1320.00'), '0.05')));
    }

    public function testExampleOneNewDomain(): void
    {
        $firstPass = $this->blocks(141_733_920_768);
        self::assertSame(2, $firstPass);

        // 26 Nov: addon, advance for slot 03/12 (2 - 0), top-up for 03/11 (2 - 0).
        $second = Money::sum([$this->base, $this->storage($firstPass - 0), $this->storage($firstPass - 0)]);
        self::assertSame('125.00', Money::format($second));

        // 15 Dec: the archive passes 200 GB.
        $grown = $this->blocks(200_000_000_001);
        self::assertSame(3, $grown);

        // 27 Dec: addon, advance at 3 blocks, top-up for 03/12 (3 - 2).
        $third = Money::sum([$this->base, $this->storage($grown), $this->storage($grown - $firstPass)]);
        self::assertSame('125.00', Money::format($third));

        self::assertSame('335.00', Money::format(Money::sum([$this->base, $second, $third])));

        // Storage only at the size read when each invoice is made: R305.
        $readOnly = Money::sum([
            $this->base,
            Money::sum([$this->base, $this->storage($firstPass)]),
            Money::sum([$this->base, $this->storage($grown)]),
        ]);
        self::assertSame('305.00', Money::format($readOnly));
    }

    public function testExampleTwoClientDestinationThenProvider(): void
    {
        self::assertSame(0, $this->blocks(1_200_000_000_000, Blocks::OWNER_CLIENT));
        self::assertSame('85.00', Money::format(Money::sum([$this->base, $this->storage(0)])));

        $moved = $this->blocks(400_000_000); // 0.4 GB: the floor.
        self::assertSame(1, $moved);
        $invoice = Money::sum([$this->base, $this->storage($moved), $this->storage($moved - 0)]);
        self::assertSame('105.00', Money::format($invoice));
    }

    public function testExampleThreeUsageThatFalls(): void
    {
        self::assertSame('40.00', Money::format($this->storage($this->blocks(305_000_000_000))));
        self::assertSame('30.00', Money::format($this->storage($this->blocks(296_000_000_000))));
    }

    public function testExampleFourPleskUnreachable(): void
    {
        $carried = $this->blocks(296_000_000_000);
        $after = $this->blocks(312_000_000_000);
        self::assertSame(3, $carried);
        self::assertSame(4, $after);

        $invoice = Money::sum([
            $this->base,
            $this->storage($after),
            $this->storage($after - $carried),
            $this->storage($after - $carried),
        ]);
        self::assertSame('145.00', Money::format($invoice));
    }

    public function testExampleFiveThreeDomainsOnOneService(): void
    {
        $sizes = [141_733_920_768, 40_000_000_000, 30_000_000_000];
        $perDomain = Money::sum(array_map(
            fn (int $bytes): int => Money::sum([$this->base, $this->storage($this->blocks($bytes))]),
            $sizes,
        ));
        self::assertSame('295.00', Money::format($perDomain));

        $pooled = Money::sum([Money::times($this->base, 3), $this->storage($this->blocks(array_sum($sizes)))]);
        self::assertSame('285.00', Money::format($pooled));

        $ten = Money::times(Money::sum([$this->base, $this->storage($this->blocks(5_000_000_000))]), 10);
        self::assertSame('950.00', Money::format($ten));
        $tenPooled = Money::sum([Money::times($this->base, 10), $this->storage($this->blocks(50_000_000_000))]);
        self::assertSame('860.00', Money::format($tenPooled));
    }

    public function testExampleSixProratedFirstPeriod(): void
    {
        $blocks = $this->blocks(141_733_920_768);
        // Advance for 01/01 and a top-up for each of the two slots of 20/11-31/12.
        $invoice = Money::sum([$this->base, $this->storage($blocks), $this->storage($blocks), $this->storage($blocks)]);
        self::assertSame('145.00', Money::format($invoice));
    }

    public function testExampleSevenAnnualAddon(): void
    {
        $months = Cycle::months('Annually');
        self::assertSame(12, $months);
        self::assertSame('1020.00', Money::format(Money::times($this->base, $months)));

        $blocks = $this->blocks(141_733_920_768);
        self::assertSame('240.00', Money::format(Money::times($this->storage($blocks), $months)));

        // Month 11 reaches 3 blocks: slots 11 and 12 top up one block each.
        $grown = $this->blocks(200_000_000_001);
        self::assertSame(3, $grown);
        self::assertSame('20.00', Money::format(Money::times($this->storage($grown - $blocks), 2)));
        // Not (3 - 2) x R10 x 12.
        self::assertSame('120.00', Money::format(Money::times($this->storage($grown - $blocks), $months)));
    }

    public function testExampleNineUnbilledArchives(): void
    {
        $shop = Money::sum([$this->base, $this->storage($this->blocks(40_000_000_000))]);
        self::assertSame('95.00', Money::format($shop));
        $blog = Money::sum([$this->base, $this->storage($this->blocks(40_000_000_000, Blocks::OWNER_CLIENT))]);
        self::assertSame('85.00', Money::format($blog));
    }

    public function testExampleTenRecoveryFee(): void
    {
        self::assertSame(132000, Money::parse('1320.00'));
    }

    public function testExampleElevenTopUpChargedAgain(): void
    {
        self::assertSame('10.00', Money::format($this->storage(3 - 2)));
    }
}
