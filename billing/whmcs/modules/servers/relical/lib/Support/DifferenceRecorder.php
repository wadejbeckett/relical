<?php

// SPDX-License-Identifier: GPL-3.0-or-later

declare(strict_types=1);

namespace WHMCS\Module\Server\Relical\Support;

/**
 * Where a difference between what WHMCS and Relical for Plesk should be and
 * what they are, or a fault the module caught, is written for the daily
 * reconciliation (plan D4, table mod_relical_differences). $group is the
 * reconciliation group (1-14 of D4), $kind a short fixed name, $detail one
 * line for the administrator.
 */
interface DifferenceRecorder
{
    public function record(int $group, string $kind, string $detail, ?int $addonId = null): void;
}
