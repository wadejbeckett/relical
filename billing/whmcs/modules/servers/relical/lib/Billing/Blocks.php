<?php

// SPDX-License-Identifier: GPL-3.0-or-later

declare(strict_types=1);

namespace WHMCS\Module\Server\Relical\Billing;

/**
 * The only place where bytes become billable blocks (plan D3.2).
 *
 * Integer arithmetic only: a block is a whole number of bytes (decimal GB,
 * 1 GB = 1,000,000,000 bytes; never GiB), a started block is a whole block
 * (ceiling, never rounded down), and the floor applies only on the
 * provider's storage. The client's own destination bills no blocks.
 */
final class Blocks
{
    /** Bytes in one decimal gigabyte. */
    public const BYTES_PER_GB = 1_000_000_000;

    /** The destination is on the provider's storage: blocks are billed. */
    public const OWNER_PROVIDER = 'provider';

    /** The destination is the client's own: no blocks are billed. */
    public const OWNER_CLIENT = 'client';

    private function __construct()
    {
    }

    /**
     * Billable blocks for a stored size.
     *
     * provider: max($floor, ceil($bytes / $blockBytes)); client: 0.
     *
     * @throws \InvalidArgumentException on negative bytes or floor, a block
     *                                   size below one byte, or an owner
     *                                   that is neither provider nor client
     */
    public static function billable(int $bytes, int $blockBytes, int $floor, string $owner): int
    {
        if ($bytes < 0) {
            throw new \InvalidArgumentException('A stored size cannot be negative: ' . $bytes);
        }
        if ($blockBytes < 1) {
            throw new \InvalidArgumentException('A block must be at least one byte: ' . $blockBytes);
        }
        if ($floor < 0) {
            throw new \InvalidArgumentException('A floor cannot be negative: ' . $floor);
        }
        if ($owner === self::OWNER_CLIENT) {
            return 0;
        }
        if ($owner !== self::OWNER_PROVIDER) {
            throw new \InvalidArgumentException('Unknown destination owner: "' . $owner . '"');
        }

        // Ceiling without $bytes + $blockBytes - 1, which overflows near
        // PHP_INT_MAX.
        $blocks = intdiv($bytes, $blockBytes);
        if ($bytes % $blockBytes !== 0) {
            $blocks++;
        }

        return max($floor, $blocks);
    }

    /**
     * The block size in bytes for a block size setting in decimal GB.
     *
     * @throws \InvalidArgumentException when $gb is below 1
     * @throws \OverflowException        when the size does not fit an integer
     */
    public static function bytesForGb(int $gb): int
    {
        if ($gb < 1) {
            throw new \InvalidArgumentException('A block must be at least 1 GB: ' . $gb);
        }
        if ($gb > intdiv(PHP_INT_MAX, self::BYTES_PER_GB)) {
            throw new \OverflowException('A block of ' . $gb . ' GB does not fit an integer byte count');
        }

        return $gb * self::BYTES_PER_GB;
    }
}
