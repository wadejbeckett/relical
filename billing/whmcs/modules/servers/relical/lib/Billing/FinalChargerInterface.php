<?php

// SPDX-License-Identifier: GPL-3.0-or-later

declare(strict_types=1);

namespace WHMCS\Module\Server\Relical\Billing;

/**
 * Settles an addon's storage at its end (plan D3.3, "The end"; D4).
 *
 * Called when an addon moves into Terminated, Cancelled, Fraud or Completed,
 * or is deleted: by TerminateAccount, the addon status hooks and the daily
 * run. FinalCharger plans ChargePlanner::final() for every slot up to the
 * end and raises the total as one billable item; the slots' charged blocks
 * then include it.
 *
 * Contract for every implementation:
 * - idempotent: a second call for the same addon plans nothing new, so the
 *   terminate function, a hook and the sweep together raise one item;
 * - never billed below the slots' peaks, never twice;
 * - an end kept before the addon was live again never stands for a later
 *   end;
 * - it throws only when the charge could not be recorded; the caller
 *   records that for the reconciliation and still completes the status
 *   change (a termination is never blocked by billing).
 */
interface FinalChargerInterface
{
    /**
     * @param int                $addonId `tblhostingaddons.id`
     * @param \DateTimeImmutable $endedAt when the addon ended, as the caller knows it: the end
     *                                    day is its local day, or the termination date WHMCS
     *                                    recorded when earlier, and the first end kept stands
     */
    public function settle(int $addonId, \DateTimeImmutable $endedAt): void;

    /**
     * The addon is live again (its create or unsuspend ran, or the daily run
     * finds WHMCS has it neither Pending nor ended): the end kept for it no
     * longer stands, so a later end, however it comes, is settled to its
     * own day and every month up to it is charged.
     *
     * @param bool $checkStatus true: only when WHMCS has the addon neither Pending nor
     *                          ended, read under the binding row lock; false for a
     *                          lifecycle function, called before WHMCS sets the status
     */
    public function liveAgain(int $addonId, bool $checkStatus): void;
}
