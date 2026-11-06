<?php

// SPDX-License-Identifier: GPL-3.0-or-later

declare(strict_types=1);

namespace Relical\Whmcs\Tests\Unit\Billing;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use WHMCS\Module\Server\Relical\Billing\Blocks;

/**
 * Plan W2 and D3.2: decimal 100 GB blocks, started blocks billed whole,
 * floor on the provider's storage only, nothing on the client's own.
 */
#[CoversClass(Blocks::class)]
final class BlocksTest extends TestCase
{
    private const BLOCK = 100_000_000_000;

    private static function provider(int $bytes, int $floor = 1): int
    {
        return Blocks::billable($bytes, self::BLOCK, $floor, Blocks::OWNER_PROVIDER);
    }

    public function testZeroBytesOnTheProviderIsTheFloor(): void
    {
        self::assertSame(1, self::provider(0));
    }

    public function testEightGigabytesIsOneBlock(): void
    {
        self::assertSame(1, self::provider(8_000_000_000));
    }

    public function testExactlyOneBlockIsOneBlock(): void
    {
        self::assertSame(1, self::provider(100_000_000_000));
    }

    public function testOneByteOverABlockStartsTheNextBlock(): void
    {
        self::assertSame(2, self::provider(100_000_000_001));
    }

    public function testFirstPassOfExampleOneIsTwoBlocks(): void
    {
        self::assertSame(2, self::provider(141_733_920_768));
    }

    public function testTwoHundredAndFiveGigabytesIsThreeDecimalBlocks(): void
    {
        // In binary 100 GiB blocks this would be 2; the decimal block is ruled.
        self::assertSame(3, self::provider(205_000_000_000));
    }

    public function testOnePointTwoTerabytesIsTwelveBlocks(): void
    {
        self::assertSame(12, self::provider(1_200_000_000_000));
    }

    public function testClientDestinationBillsNothing(): void
    {
        self::assertSame(0, Blocks::billable(0, self::BLOCK, 1, Blocks::OWNER_CLIENT));
        self::assertSame(0, Blocks::billable(1_200_000_000_000, self::BLOCK, 1, Blocks::OWNER_CLIENT));
    }

    public function testFloorZeroBillsNothingAtZeroBytes(): void
    {
        self::assertSame(0, self::provider(0, 0));
        self::assertSame(1, self::provider(1, 0));
    }

    public function testFloorAboveMeasuredBlocksWins(): void
    {
        self::assertSame(5, self::provider(141_733_920_768, 5));
        self::assertSame(12, self::provider(1_200_000_000_000, 5));
    }

    public function testLargestSizeDoesNotOverflow(): void
    {
        $expected = intdiv(PHP_INT_MAX, self::BLOCK) + 1;
        self::assertSame($expected, self::provider(PHP_INT_MAX));
        self::assertSame(PHP_INT_MAX, Blocks::billable(PHP_INT_MAX, 1, 0, Blocks::OWNER_PROVIDER));
        self::assertSame(1, Blocks::billable(PHP_INT_MAX, PHP_INT_MAX, 0, Blocks::OWNER_PROVIDER));
        self::assertSame(2, Blocks::billable(PHP_INT_MAX, PHP_INT_MAX - 1, 0, Blocks::OWNER_PROVIDER));
    }

    public function testNegativeBytesAreRefused(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        self::provider(-1);
    }

    public function testNegativeBytesAreRefusedOnTheClientDestinationToo(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        Blocks::billable(-1, self::BLOCK, 1, Blocks::OWNER_CLIENT);
    }

    public function testUnknownOwnerIsRefused(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        Blocks::billable(1, self::BLOCK, 1, 'unknown');
    }

    public function testOwnerIsMatchedExactly(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        Blocks::billable(1, self::BLOCK, 1, 'Provider');
    }

    public function testEmptyOwnerIsRefused(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        Blocks::billable(1, self::BLOCK, 1, '');
    }

    public function testZeroBlockSizeIsRefused(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        Blocks::billable(1, 0, 1, Blocks::OWNER_PROVIDER);
    }

    public function testNegativeFloorIsRefused(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        Blocks::billable(1, self::BLOCK, -1, Blocks::OWNER_PROVIDER);
    }

    public function testBlockSizeSettingIsDecimalGigabytes(): void
    {
        self::assertSame(100_000_000_000, Blocks::bytesForGb(100));
        self::assertSame(1_000_000_000, Blocks::bytesForGb(1));
        self::assertSame(100_000_000_000_000, Blocks::bytesForGb(100_000));
    }

    public function testBlockSizeSettingBelowOneGigabyteIsRefused(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        Blocks::bytesForGb(0);
    }

    public function testBlockSizeSettingThatOverflowsIsRefused(): void
    {
        $this->expectException(\OverflowException::class);
        Blocks::bytesForGb(intdiv(PHP_INT_MAX, Blocks::BYTES_PER_GB) + 1);
    }
}
