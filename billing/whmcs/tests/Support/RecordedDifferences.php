<?php

declare(strict_types=1);

namespace Relical\Whmcs\Tests\Support;

use WHMCS\Module\Server\Relical\Support\DifferenceRecorder;

/**
 * A DifferenceRecorder that keeps what it is given in memory, or throws
 * $fails to stand for a database that cannot be written.
 */
final class RecordedDifferences implements DifferenceRecorder
{
    /** @var list<array{group: int, kind: string, detail: string, addonId: ?int}> */
    public array $recorded = [];

    public function __construct(private readonly ?\Throwable $fails = null)
    {
    }

    public function record(int $group, string $kind, string $detail, ?int $addonId = null): void
    {
        if ($this->fails !== null) {
            throw $this->fails;
        }
        $this->recorded[] = ['group' => $group, 'kind' => $kind, 'detail' => $detail, 'addonId' => $addonId];
    }
}
