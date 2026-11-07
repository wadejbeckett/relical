<?php

// SPDX-License-Identifier: GPL-3.0-or-later

declare(strict_types=1);

namespace WHMCS\Module\Server\Relical\Billing;

/**
 * The final charger until the one of plan W15 exists: it records nothing.
 * The lifecycle functions, the addon status hooks, the daily status sweep
 * and the overdue fallback hand every ending addon to Factory::finalCharger(),
 * so returning W15's implementation there is the only change W15 makes to
 * them; the daily status sweep (W12b) hands every ended addon with storage
 * to bill to it again each day, so no addon that ends before then loses its
 * final charge.
 */
final class NullFinalCharger implements FinalChargerInterface
{
    public function settle(int $addonId, \DateTimeImmutable $endedAt): void
    {
    }
}
