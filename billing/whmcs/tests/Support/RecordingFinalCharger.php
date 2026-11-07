<?php

declare(strict_types=1);

namespace Relical\Whmcs\Tests\Support;

use WHMCS\Module\Server\Relical\Billing\FinalChargerInterface;

/**
 * A final charger that records every addon handed to it, with the end it
 * was given, and every addon said to be live again (plan W15's
 * FinalCharger is the real one).
 */
final class RecordingFinalCharger implements FinalChargerInterface
{
    /** @var list<array{int, string}> addon id and end, 'Y-m-d H:i:s' */
    public array $settled = [];

    /** @var list<array{int, bool}> addon id and whether its status was to be checked */
    public array $live = [];

    public function settle(int $addonId, \DateTimeImmutable $endedAt): void
    {
        $this->settled[] = [$addonId, $endedAt->format('Y-m-d H:i:s')];
    }

    public function liveAgain(int $addonId, bool $checkStatus): void
    {
        $this->live[] = [$addonId, $checkStatus];
    }

    /** @return list<int> */
    public function addons(): array
    {
        return array_column($this->settled, 0);
    }
}
