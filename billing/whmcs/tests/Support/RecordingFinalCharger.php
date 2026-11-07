<?php

declare(strict_types=1);

namespace Relical\Whmcs\Tests\Support;

use WHMCS\Module\Server\Relical\Billing\FinalChargerInterface;

/**
 * A final charger that records every addon handed to it, with the end it
 * was given (plan W15 implements the real one).
 */
final class RecordingFinalCharger implements FinalChargerInterface
{
    /** @var list<array{int, string}> addon id and end, 'Y-m-d H:i:s' */
    public array $settled = [];

    public function settle(int $addonId, \DateTimeImmutable $endedAt): void
    {
        $this->settled[] = [$addonId, $endedAt->format('Y-m-d H:i:s')];
    }

    /** @return list<int> */
    public function addons(): array
    {
        return array_column($this->settled, 0);
    }
}
