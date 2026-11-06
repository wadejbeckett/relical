<?php

// SPDX-License-Identifier: GPL-3.0-or-later

declare(strict_types=1);

namespace WHMCS\Module\Server\Relical\Billing;

use WHMCS\Module\Server\Relical\Support\DifferenceRecorder;
use WHMCS\Module\Server\Relical\Support\Settings;
use WHMCS\Module\Server\Relical\Text\ClientText;
use WHMCS\Module\Server\Relical\Whmcs\AddonRow;
use WHMCS\Module\Server\Relical\Whmcs\DateFormat;
use WHMCS\Module\Server\Relical\Whmcs\Repository;

/**
 * The storage of an addon that ended, settled to the end (plan D3.3, "The
 * end"; W15): every billable slot up to the end day is charged to its
 * peak, and the total is raised as one billable item, invoiced by WHMCS on
 * its next cron run in the client's currency.
 *
 * - The end day is the local day of $endedAt, or the addon's termination
 *   date when WHMCS has it in an ended status and it is earlier. It is
 *   kept (ChargeLedger::keepEnd) the first time, so the terminate
 *   function, an addon hook and the daily run settle to the same day and
 *   no month after the end is charged; an addon that WHMCS made live
 *   again (it is not in an ended status when it ends again, or storage
 *   was invoiced for it after the kept day) takes the new end.
 * - Idempotent: the charges are planned under the binding row lock from
 *   every live charge, `adding` ones included, so a second settle plans
 *   only what the slots are still owed, nothing when nothing changed.
 * - The charges the tracker finds void (their line was deleted, their
 *   invoice cancelled) are judged first, so they are charged again here.
 * - The charges are written as `adding` rows before AddBillableItem is
 *   called, marked sent under the lock, and confirmed with the billable
 *   item's id (ItemTracker::raiseBillable); the billable item is then
 *   followed to the invoice line WHMCS makes of it. A crash in between is
 *   settled by the resolver, and what it releases the next settle charges.
 * - No storage before the addon had a domain (no binding); nothing for a
 *   client outside the scope guard; nothing raised while billing is paused
 *   (the end is still kept, and the daily run raises the charge once
 *   billing resumes, so nothing is lost).
 * - Text from ClientText only: the domain, the space and the end day.
 *
 * It throws only when the charge could not be recorded or raised.
 */
final class FinalCharger implements FinalChargerInterface
{
    public const GROUP_NOT_COLLECTED = 3;
    public const GROUP_SETTINGS = 11;

    public const KIND_PAUSED = 'final-waits-for-billing';
    public const KIND_NO_CURRENCY = InvoiceCharger::KIND_NO_CURRENCY;
    public const KIND_UNPRICED = InvoiceCharger::KIND_UNPRICED;
    public const KIND_OTHER_CURRENCY = InvoiceCharger::KIND_OTHER_CURRENCY;

    /** The charges that mean WHMCS invoiced the addon again after an end. */
    private const INVOICED = [Charge::KIND_ADVANCE, Charge::KIND_TOPUP];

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
        private readonly DifferenceRecorder $differences,
        private readonly \DateTimeZone $zone,
        ?\Closure $clock = null,
    ) {
        $this->clock = $clock ?? static fn (): \DateTimeImmutable => new \DateTimeImmutable('now');
    }

    /** The final charger on WHMCS's own database, API, time zone and clock. */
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
            $differences,
            $zone,
            $clock,
        );
    }

    public function settle(int $addonId, \DateTimeImmutable $endedAt): void
    {
        $binding = $this->whmcs->binding($addonId);
        if ($binding === null) {
            // No storage before the addon has a domain (D3.1).
            return;
        }
        $addon = $this->whmcs->addon($addonId);
        if ($addon !== null && $this->whmcs->addonProduct($addon->addonProductId)?->module !== InvoiceCharger::MODULE) {
            return;
        }
        $clientId = $addon !== null ? $addon->clientId : $binding->clientId;
        $settings = Settings::load($this->whmcs);
        if (!$settings->scopeValid() || !$settings->inScope($clientId)) {
            return;
        }

        $endDay = $this->whmcs->transaction(fn (): ?string => $this->whmcs->lockBinding($addonId) === null
            ? null
            : $this->keepEnd($addonId, $addon, $endedAt));
        if ($endDay === null) {
            return;
        }
        if ($settings->billingPaused()) {
            $this->record(self::GROUP_NOT_COLLECTED, self::KIND_PAUSED, sprintf(
                'The final storage charge of addon #%d (%s, ended %s) waits while billing is paused; the daily run raises it once billing resumes.',
                $addonId,
                $binding->domainName,
                $endDay
            ), $addonId);

            return;
        }
        $currency = $this->whmcs->clientCurrency($clientId);
        if ($currency === null) {
            $this->record(self::GROUP_SETTINGS, self::KIND_NO_CURRENCY, sprintf(
                'Client #%d has no currency WHMCS knows; the final storage charge of addon #%d waits until it has one.',
                $clientId,
                $addonId
            ), $addonId);

            return;
        }

        // A settings change not yet frozen takes effect before any charge
        // is planned (W4), and the charges WHMCS undid are charged again.
        $this->terms->sync('final');
        $this->tracker->checkAddon($addonId);
        $text = new ClientText(DateFormat::fromWhmcs($this->whmcs));
        $now = ($this->clock)();

        $groups = $this->whmcs->transaction(function () use ($addonId, $addon, $currency, $endDay, $now, $text): array {
            $binding = $this->whmcs->lockBinding($addonId);
            if ($binding === null) {
                return [];
            }
            $planner = $addon === null
                ? $this->plans->plannerOfDeleted($addonId, $currency->code, $endDay)
                : $this->plans->planner($addon, $currency->code, null, $endDay);
            if ($planner === null) {
                return [];
            }
            $plan = $planner->final($now);
            if ($plan->unpricedSlots() !== []) {
                $this->record(self::GROUP_SETTINGS, self::KIND_UNPRICED, sprintf(
                    '%s: no block price is set in %s for the month slots from %s; their final storage charge is raised once one is.',
                    $binding->domainName,
                    $currency->code,
                    implode(', ', $plan->unpricedSlots())
                ), $addonId);
            }
            $charges = [];
            $gb = 0;
            foreach ($plan->charges() as $charge) {
                if ($charge->currency() !== $currency->code) {
                    $this->record(self::GROUP_NOT_COLLECTED, self::KIND_OTHER_CURRENCY, sprintf(
                        '%s: the month slot from %s is billed in %s, the client now in %s; its final %s %s is not raised: collect it from the client.',
                        $binding->domainName,
                        $charge->slot()->start(),
                        $charge->currency(),
                        $currency->code,
                        $charge->currency(),
                        Money::format($charge->amountCents())
                    ), $addonId);
                    continue;
                }
                $charges[] = $charge;
                $gb = max($gb, ClientText::gb($charge->deltaBlocks(), $charge->slot()->blockBytes()));
            }
            if ($charges === []) {
                return [];
            }
            $description = $text->final($binding->domainName, $gb, $endDay);
            $group = 'a' . $addonId . '-' . bin2hex(random_bytes(8));

            return [[
                'group' => $group,
                'description' => $description,
                'amountCents' => Money::sum(array_map(static fn (PlannedCharge $c): int => $c->amountCents(), $charges)),
                'ids' => $this->ledger->add($addonId, $charges, null, $group, $description),
            ]];
        });

        $this->tracker->raiseBillable($addonId, $clientId, $groups);
    }

    /**
     * The addon's end day, kept under the binding row lock: the one kept
     * before, unless the addon was made live again since; else the day it
     * ended now.
     */
    private function keepEnd(int $addonId, ?AddonRow $addon, \DateTimeImmutable $endedAt): string
    {
        $day = Day::of($endedAt, $this->zone);
        if ($addon !== null && PlannerSource::isEnded($addon) && $addon->terminationDate !== null) {
            $day = Day::earlier($day, substr($addon->terminationDate, 0, 10));
        }
        $kept = $this->ledger->endDay($addonId);
        $live = $addon !== null && !PlannerSource::isEnded($addon) && $kept !== null;
        if ($kept !== null && !$live && !$this->invoicedAfter($addonId, $kept)) {
            $day = Day::earlier($day, $kept);
        }
        if ($day !== $kept) {
            $this->ledger->keepEnd($addonId, $day);
        }

        return $day;
    }

    /**
     * Whether storage of an invoice line of the addon was charged after
     * $day: WHMCS invoiced it again, so it was live again.
     */
    private function invoicedAfter(int $addonId, string $day): bool
    {
        foreach ($this->ledger->rows($addonId) as $row) {
            if ($row->isLive() && in_array($row->kind, self::INVOICED, true) && strcmp(substr($row->createdAt, 0, 10), $day) > 0) {
                return true;
            }
        }

        return false;
    }

    private function record(int $group, string $kind, string $detail, int $addonId): void
    {
        $this->differences->record($group, $kind, $detail, $addonId);
    }
}
