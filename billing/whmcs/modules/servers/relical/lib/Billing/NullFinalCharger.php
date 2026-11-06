<?php

// SPDX-License-Identifier: GPL-3.0-or-later

declare(strict_types=1);

namespace WHMCS\Module\Server\Relical\Billing;

/**
 * The final charger until the one of plan W15 exists: it records nothing.
 * The lifecycle functions already hand every ending addon to the
 * FinalChargerInterface, so wiring W15's implementation in its place is the
 * only change W15 makes to them; the daily status sweep (W12b) hands every
 * ended addon with open slots to it again, so no addon that ends before
 * then loses its final charge.
 */
final class NullFinalCharger implements FinalChargerInterface
{
    public function settle(int $addonId, \DateTimeImmutable $endedAt): void
    {
    }
}
