<?php

// SPDX-License-Identifier: GPL-3.0-or-later

declare(strict_types=1);

namespace WHMCS\Module\Server\Relical\Billing;

use WHMCS\Module\Server\Relical\Support\DifferenceRecorder;
use WHMCS\Module\Server\Relical\Support\Module;
use WHMCS\Module\Server\Relical\Support\Settings;
use WHMCS\Module\Server\Relical\Text\ClientText;
use WHMCS\Module\Server\Relical\Whmcs\AddonRow;
use WHMCS\Module\Server\Relical\Whmcs\DateFormat;
use WHMCS\Module\Server\Relical\Whmcs\Repository;

/**
 * The daily catch-up of storage no invoice picked up (plan D3.3,
 * "Catch-up"; W15), run once a day for every Relical addon of a client in
 * the scope guard that has a domain:
 *
 * - Every started slot's shortfall (peak above charged) is kept with the
 *   day it began (`shortfall_since`): kept while it lasts, cleared when it
 *   is gone, and moved to the day of a later charge of the slot, because
 *   every charge of a started slot (an invoice's top-up, a catch-up, a
 *   final) charges it to its peak at that moment, so what is short after
 *   it began on or after that day. A slot that is not stored yet is
 *   stored to hold the day.
 * - A slot short for at least `catchup_days` (40 by default) is charged
 *   exactly its shortfall, one billable item per slot, invoiced by WHMCS
 *   on its next cron run. The next invoice of the addon then finds the
 *   slot charged and tops up nothing, and a renewal that picked the
 *   shortfall up first leaves nothing to catch up: both plan from the same
 *   live charges under the binding row lock.
 * - An addon that has ended is handed to the final charger instead, which
 *   settles every open slot to the end in one item (it is idempotent),
 *   while its end still needs it: not settled yet, within the FOLLOW_MONTHS
 *   the reconciliation re-checks, or with a charge voided or left adding
 *   since its last settle. So is an addon WHMCS deleted after its end was
 *   kept.
 * - An addon that is live again (neither Pending nor ended) has the end
 *   kept for it forgotten, so a later end takes its own day.
 * - A Pending addon is not billed (it has no archive running yet).
 * - While billing is paused the shortfalls are still kept and nothing is
 *   raised; once it resumes, what is due is raised.
 *
 * One addon's failure never stops another's and is listed.
 */
final class CatchUp
{
    public const GROUP_NOT_COLLECTED = 3;
    public const GROUP_SETTINGS = 11;

    /**
     * The months back the daily reconciliation re-checks confirmed charges
     * (plan D3.4): an ended addon is settled daily while its end is within
     * them, so a charge WHMCS undid without a hook is charged again.
     */
    public const FOLLOW_MONTHS = ItemTracker::FOLLOW_MONTHS;

    public const KIND_FAILED = 'catch-up-failed';
    public const KIND_FINAL_FAILED = 'final-not-raised';
    public const KIND_NO_CURRENCY = InvoiceCharger::KIND_NO_CURRENCY;
    public const KIND_UNPRICED = InvoiceCharger::KIND_UNPRICED;
    public const KIND_OTHER_CURRENCY = InvoiceCharger::KIND_OTHER_CURRENCY;

    /** @var \Closure(): \DateTimeImmutable */
    private readonly \Closure $clock;

    /**
     * @param (\Closure(): \DateTimeImmutable)|null $clock
     */
    public function __construct(
        private readonly Repository $whmcs,
        private readonly ChargeLedger $ledger,
        private readonly PlannerSource $plans,
        private readonly TermsStore $terms,
        private readonly ItemTracker $tracker,
        private readonly FinalChargerInterface $finals,
        private readonly DifferenceRecorder $differences,
        ?\Closure $clock = null,
    ) {
        $this->clock = $clock ?? static fn (): \DateTimeImmutable => new \DateTimeImmutable('now');
    }

    /** The catch-up on WHMCS's own database, API, time zone and clock. */
    public static function fromWhmcs(): self
    {
        [$whmcs, $ledger, $tracker, , $differences, $zone, $clock, $db] = InvoiceCharger::parts();
        $terms = new TermsStore($db, $whmcs, $clock);

        return new self(
            $whmcs,
            $ledger,
            new PlannerSource($whmcs, $ledger, new ReadingStore($db, $zone), $terms, $zone, $clock),
            $terms,
            $tracker,
            FinalCharger::fromWhmcs(),
            $differences,
            $clock,
        );
    }

    /**
     * The daily run over every addon in scope. The number of catch-up
     * billable items raised.
     */
    public function run(): int
    {
        $settings = Settings::load($this->whmcs);
        if (!$settings->scopeValid()) {
            return 0;
        }
        // A settings change not yet frozen takes effect before anything is
        // planned (W4).
        $this->terms->sync('cron');
        $now = ($this->clock)();
        $raised = 0;
        $listed = [];
        foreach ($this->whmcs->relicalAddons($settings->scopeClientIds()) as $addon) {
            $listed[$addon->id] = true;
            if ($addon->status === 'Pending' || $this->whmcs->binding($addon->id) === null) {
                continue;
            }
            if (PlannerSource::isEnded($addon)) {
                $this->settle($addon->id, $now);
                continue;
            }
            try {
                // Live: an end kept before no longer stands (an addon made
                // live again by hand, with no module function).
                $this->finals->liveAgain($addon->id, true);
                $raised += $this->forAddon($addon, $settings, $now);
            } catch (\Throwable $fault) {
                $this->record(self::GROUP_NOT_COLLECTED, self::KIND_FAILED, sprintf(
                    'The catch-up of addon #%d stopped (%s: %s); the next daily run tries again.',
                    $addon->id,
                    $fault::class,
                    $fault->getMessage()
                ), $addon->id);
            }
        }

        // Addons WHMCS deleted after their end was kept: their charges are
        // followed, and charged again when void, like any other end's.
        try {
            $ended = $this->ledger->endedAddons();
        } catch (\Throwable $fault) {
            $ended = [];
            $this->record(self::GROUP_NOT_COLLECTED, self::KIND_FAILED, sprintf(
                'The catch-up of the addons WHMCS deleted stopped (%s: %s); the next daily run tries again.',
                $fault::class,
                $fault->getMessage()
            ), null);
        }
        foreach ($ended as $addonId) {
            if (!isset($listed[$addonId]) && $this->whmcs->binding($addonId) !== null && $this->whmcs->addon($addonId) === null) {
                $this->settle($addonId, $now);
            }
        }

        return $raised;
    }

    /**
     * Hands an ended addon to the final charger when its end still needs
     * it (ChargeLedger::finalDue): an end settled long ago that nothing
     * touched since costs the daily run nothing.
     */
    private function settle(int $addonId, \DateTimeImmutable $now): void
    {
        try {
            if ($this->ledger->finalDue($addonId, $now, self::FOLLOW_MONTHS)) {
                $this->finals->settle($addonId, $now);
            }
        } catch (\Throwable $fault) {
            $this->record(self::GROUP_NOT_COLLECTED, self::KIND_FINAL_FAILED, sprintf(
                'The final storage charge of addon #%d could not be raised (%s: %s); the next daily run tries again.',
                $addonId,
                $fault::class,
                $fault->getMessage()
            ), $addonId);
        }
    }

    /**
     * Keeps one addon's shortfalls and raises the ones due. The number of
     * billable items raised.
     */
    public function forAddon(AddonRow $addon, Settings $settings, \DateTimeImmutable $now): int
    {
        if (!$settings->scopeValid() || !$settings->inScope($addon->clientId)) {
            return 0;
        }
        // The charges confirmed within the months the reconciliation
        // re-checks; the hooks judge every charge an invoice touches.
        $this->tracker->checkAddon($addon->id, true);
        $currency = $this->whmcs->clientCurrency($addon->clientId);
        if ($currency === null) {
            $this->record(self::GROUP_SETTINGS, self::KIND_NO_CURRENCY, sprintf(
                'Client #%d has no currency WHMCS knows; storage of addon #%d no invoice picked up is not caught up until it has one.',
                $addon->clientId,
                $addon->id
            ), $addon->id);

            return 0;
        }
        $text = new ClientText(DateFormat::fromWhmcs($this->whmcs));
        $paused = $settings->billingPaused();
        $days = $settings->catchupDays();

        $groups = $this->whmcs->transaction(function () use ($addon, $currency, $now, $text, $paused, $days): array {
            $binding = $this->whmcs->lockBinding($addon->id);
            if ($binding === null) {
                return [];
            }
            $planner = $this->plans->planner($addon, $currency->code);
            $this->keepShortfalls($addon->id, $planner, $now);
            if ($paused) {
                return [];
            }
            // The same planner, with the shortfall days just kept.
            $plan = $planner->withSlots($this->ledger->slots($addon->id))->catchUp($now, $days);
            if ($plan->unpricedSlots() !== []) {
                $this->record(self::GROUP_SETTINGS, self::KIND_UNPRICED, sprintf(
                    '%s: no block price is set in %s for the month slots from %s; their storage is charged once one is.',
                    $binding->domainName,
                    $currency->code,
                    implode(', ', $plan->unpricedSlots())
                ), $addon->id);
            }
            $out = [];
            foreach ($plan->charges() as $charge) {
                if ($charge->currency() !== $currency->code) {
                    $this->record(self::GROUP_NOT_COLLECTED, self::KIND_OTHER_CURRENCY, sprintf(
                        '%s: the month slot from %s is billed in %s, the client now in %s; its %s %s no invoice picked up is not raised: collect it from the client.',
                        $binding->domainName,
                        $charge->slot()->start(),
                        $charge->currency(),
                        $currency->code,
                        $charge->currency(),
                        Money::format($charge->amountCents())
                    ), $addon->id);
                    continue;
                }
                $description = $text->additional(
                    $binding->domainName,
                    ClientText::gb($charge->deltaBlocks(), $charge->slot()->blockBytes()),
                    $charge->slot()->start(),
                    $charge->slot()->end(),
                );
                $group = 'a' . $addon->id . '-' . bin2hex(random_bytes(8));
                $out[] = [
                    'group' => $group,
                    'description' => $description,
                    'amountCents' => $charge->amountCents(),
                    'ids' => $this->ledger->add($addon->id, [$charge], null, $group, $description),
                ];
            }

            return $out;
        });

        return $this->tracker->raiseBillable($addon->id, $addon->clientId, $groups);
    }

    /**
     * Writes each started slot's shortfall day, under the binding row lock.
     */
    private function keepShortfalls(int $addonId, ChargePlanner $planner, \DateTimeImmutable $now): void
    {
        $latest = [];
        foreach ($this->ledger->rows($addonId) as $row) {
            if ($row->isLive()) {
                $day = substr($row->createdAt, 0, 10);
                $latest[$row->slotStart] = isset($latest[$row->slotStart]) ? Day::later($latest[$row->slotStart], $day) : $day;
            }
        }
        foreach ($planner->shortfalls($now) as ['slot' => $slot, 'since' => $since]) {
            if ($since !== null && isset($latest[$slot->start()])) {
                $since = Day::later($since, $latest[$slot->start()]);
            }
            if ($since === null && !$slot->isStored()) {
                continue;
            }
            $this->ledger->keepShortfall($addonId, $slot, $since);
        }
    }

    private function record(int $group, string $kind, string $detail, ?int $addonId): void
    {
        try {
            $this->differences->record($group, $kind, $detail, $addonId);
        } catch (\Throwable $e) {
            if (function_exists('logActivity')) {
                logActivity(sprintf('%s: a difference could not be recorded (%s): %s', Module::DISPLAY_NAME, $detail, $e->getMessage()));
            }
        }
    }
}
