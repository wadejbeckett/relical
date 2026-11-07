<?php

// SPDX-License-Identifier: GPL-3.0-or-later

declare(strict_types=1);

namespace WHMCS\Module\Server\Relical\Lifecycle;

use Illuminate\Database\Connection;
use WHMCS\Module\Server\Relical\Billing\Day;
use WHMCS\Module\Server\Relical\Billing\FinalChargerInterface;
use WHMCS\Module\Server\Relical\Support\DifferenceRecorder;
use WHMCS\Module\Server\Relical\Support\DifferenceTable;
use WHMCS\Module\Server\Relical\Support\Factory;
use WHMCS\Module\Server\Relical\Support\Module;
use WHMCS\Module\Server\Relical\Support\Settings;
use WHMCS\Module\Server\Relical\Whmcs\AddonApi;
use WHMCS\Module\Server\Relical\Whmcs\AddonRow;
use WHMCS\Module\Server\Relical\Whmcs\CapsuleRepository;
use WHMCS\Module\Server\Relical\Whmcs\InvoiceRow;
use WHMCS\Module\Server\Relical\Whmcs\Repository;

/**
 * The overdue fallback (plan D4 "Non-payment automation", setting
 * overdue_fallback): whether WHMCS's cron suspends and terminates an
 * overdue product addon is not documented (plan 5.3 item 2), so once a day,
 * after WHMCS's own automation (DailyCronJob), the module does it at
 * WHMCS's own days, each step only while WHMCS's switch for it is on:
 *
 * - an Active archiving addon whose oldest unpaid invoice carrying its line
 *   is overdue by at least Suspend Days (AutoSuspensionDays, with
 *   AutoSuspension on) is set Suspended with UpdateClientAddon and its
 *   intent recorded frozen with the reason "overdue" and that invoice;
 * - an Active or Suspended one overdue by at least Termination Days
 *   (AutoTerminationDays, with AutoTermination on) is set Terminated, its
 *   intent recorded ended (reason "overdue") and handed to the final
 *   charger;
 * - when such an invoice is paid (InvoicePaid, with AutoUnsuspend on), an
 *   addon the fallback suspended (Suspended, intent frozen for "overdue")
 *   with no invoice overdue by Suspend Days is set Active, intent on; the
 *   daily run does the same for every such addon, so a status update WHMCS
 *   refused, a payment made while the run was under way, or an InvoicePaid
 *   hook that failed leaves no paid addon suspended for good.
 *
 * As with WHMCS's own Enable Unsuspension, only payment lifts a suspension:
 * the invoice the fallback suspended for stays owed until it is Paid, so
 * cancelling or refunding it leaves the addon suspended and it is still
 * terminated at Termination Days (an administrator who means to let the
 * client go on sets the addon Active). When WHMCS refuses the fallback's
 * status update, the intent goes back to the one it replaced, reason and
 * invoice included, so a refused termination leaves the suspension
 * liftable by payment.
 *
 * Where WHMCS has acted already, the fallback finds the status set and does
 * nothing; an addon WHMCS suspended is unsuspended by WHMCS. The converger
 * sends the states to Plesk. No suspension or termination is made while
 * the setting is off; a suspension the fallback made is still lifted once
 * paid, because switching the fallback off must not leave a paying client
 * frozen. Nothing is done for a client outside the scope guard (D8), for
 * another module's addon, or while the scope cannot be read. A day setting
 * that is not a whole number stops its step and is listed.
 */
final class OverdueFallback
{
    public const GROUP_OVERDUE = 5;

    public const KIND_NOT_SUSPENDED = 'overdue-not-suspended';

    public const KIND_NOT_TERMINATED = 'overdue-not-terminated';

    public const KIND_NOT_UNSUSPENDED = 'paid-not-unsuspended';

    public const KIND_SETTING = 'automation-setting';

    /** WHMCS's automation settings (tblconfiguration). */
    public const SUSPEND = 'AutoSuspension';
    public const SUSPEND_DAYS = 'AutoSuspensionDays';
    public const TERMINATE = 'AutoTermination';
    public const TERMINATE_DAYS = 'AutoTerminationDays';
    public const UNSUSPEND = 'AutoUnsuspend';

    /**
     * The invoice statuses that owe nothing: every other status (Unpaid,
     * Collections, Payment Pending, or one a later WHMCS adds) is still
     * owed and counts as unpaid.
     */
    private const NOT_OWED = ['Paid', 'Cancelled', 'Draft', 'Refunded'];

    /** @var \Closure(): \DateTimeImmutable */
    private readonly \Closure $clock;

    /** @var \Closure(string): void */
    private readonly \Closure $activity;

    /**
     * @param (\Closure(): \DateTimeImmutable)|null $clock Factory::now() by default
     * @param (\Closure(string): void)|null $activity logActivity() by default
     */
    public function __construct(
        private readonly Repository $whmcs,
        private readonly Settings $settings,
        private readonly IntentStore $intents,
        private readonly AddonApi $addons,
        private readonly FinalChargerInterface $finals,
        private readonly DifferenceRecorder $differences,
        private readonly \DateTimeZone $zone,
        ?\Closure $clock = null,
        ?\Closure $activity = null,
    ) {
        $this->clock = $clock ?? static fn (): \DateTimeImmutable => Factory::now();
        $this->activity = $activity ?? static function (string $message): void {
            if (function_exists('logActivity')) {
                logActivity($message);
            }
        };
    }

    /** The fallback on WHMCS's own database, settings, clock and final charger. */
    public static function fromWhmcs(): self
    {
        $db = \WHMCS\Database\Capsule::connection();
        if (!$db instanceof Connection) {
            throw new \LogicException('WHMCS gave no database connection');
        }
        $clock = static fn (): \DateTimeImmutable => Factory::now();
        $whmcs = new CapsuleRepository($db, $clock);
        $zone = Day::installationZone();

        return new self(
            $whmcs,
            Settings::load($whmcs),
            new IntentStore($db, $clock),
            new AddonApi(),
            Factory::finalCharger(),
            new DifferenceTable(static fn (): Connection => $db, $zone, $clock),
            $zone,
            $clock,
        );
    }

    /**
     * The daily run. Returns the addons it unsuspended, suspended and
     * terminated.
     *
     * @return array{unsuspended: list<int>, suspended: list<int>, terminated: list<int>}
     */
    public function run(): array
    {
        $done = ['unsuspended' => [], 'suspended' => [], 'terminated' => []];
        if (!$this->settings->scopeValid()) {
            return $done;
        }
        $done['unsuspended'] = $this->liftPaid();
        if (!$this->settings->overdueFallback()) {
            return $done;
        }
        $suspendDays = $this->switchedDays(self::SUSPEND, self::SUSPEND_DAYS);
        $terminateDays = $this->switchedDays(self::TERMINATE, self::TERMINATE_DAYS);
        if ($suspendDays === null && $terminateDays === null) {
            return $done;
        }
        $today = Day::of(($this->clock)(), $this->zone);
        foreach ($this->whmcs->relicalAddons($this->settings->scopeClientIds()) as $addon) {
            if (!$this->settings->inScope($addon->clientId) || !in_array($addon->status, ['Active', 'Suspended'], true)) {
                continue;
            }
            try {
                $oldest = $this->oldestOwed($addon->id, $this->heldInvoice($addon));
                $overdue = $oldest === null ? null : $this->daysFrom($oldest['due'], $today);
                if ($oldest === null || $overdue === null) {
                    continue;
                }
                if ($terminateDays !== null && $overdue >= $terminateDays) {
                    if ($this->terminate($addon, $overdue)) {
                        $done['terminated'][] = $addon->id;
                    }
                } elseif ($suspendDays !== null && $addon->status === 'Active' && $overdue >= $suspendDays) {
                    if ($this->suspend($addon, $overdue, $oldest['invoice'])) {
                        $done['suspended'][] = $addon->id;
                    }
                }
            } catch (\Throwable $e) {
                $this->record(self::GROUP_OVERDUE, self::KIND_NOT_SUSPENDED, sprintf(
                    'The overdue fallback could not check add-on %d: %s',
                    $addon->id,
                    $e->getMessage()
                ), $addon->id);
            }
        }

        return $done;
    }

    /**
     * InvoicePaid: makes Active again every addon on the invoice that the
     * fallback suspended and that has no other invoice overdue by Suspend
     * Days. Returns the addons it unsuspended.
     *
     * @return list<int>
     */
    public function onInvoicePaid(int $invoiceId): array
    {
        $done = [];
        if ($invoiceId < 1 || !$this->unsuspends()) {
            return $done;
        }
        $invoice = $this->whmcs->invoice($invoiceId);
        if ($invoice === null || $invoice->status !== 'Paid') {
            return $done;
        }
        $suspendDays = $this->days(self::SUSPEND_DAYS) ?? 0;
        $today = Day::of(($this->clock)(), $this->zone);
        $addonIds = [];
        foreach ($this->whmcs->invoiceItems($invoiceId) as $item) {
            if ($item->type === 'Addon' && !$item->cancelled && $item->relId > 0) {
                $addonIds[$item->relId] = true;
            }
        }
        foreach (array_keys($addonIds) as $addonId) {
            $addon = $this->whmcs->addon($addonId);
            if ($addon === null || $this->whmcs->addonProduct($addon->addonProductId)?->module !== Module::SERVER_MODULE) {
                continue;
            }
            if ($this->unsuspend($addon, $suspendDays, $today, sprintf('invoice %d is paid', $invoiceId))) {
                $done[] = $addonId;
            }
        }

        return $done;
    }

    /**
     * The daily run's unsuspension: every Relical addon the fallback
     * suspended that has no invoice overdue by Suspend Days any more is set
     * Active, as onInvoicePaid() does when its hook runs.
     *
     * @return list<int>
     */
    private function liftPaid(): array
    {
        $done = [];
        if (!$this->unsuspends()) {
            return $done;
        }
        $suspendDays = $this->days(self::SUSPEND_DAYS) ?? 0;
        $today = Day::of(($this->clock)(), $this->zone);
        foreach ($this->whmcs->relicalAddons($this->settings->scopeClientIds()) as $addon) {
            try {
                if ($this->unsuspend($addon, $suspendDays, $today, 'nothing is overdue any more')) {
                    $done[] = $addon->id;
                }
            } catch (\Throwable $e) {
                $this->record(self::GROUP_OVERDUE, self::KIND_NOT_UNSUSPENDED, sprintf(
                    'The overdue fallback could not check whether add-on %d is paid: %s',
                    $addon->id,
                    $e->getMessage()
                ), $addon->id);
            }
        }

        return $done;
    }

    /**
     * Sets Active a Relical addon the fallback suspended (Suspended, intent
     * frozen for "overdue", client in scope) once the invoice it suspended
     * for is Paid and no invoice carrying its line is overdue by Suspend
     * Days. Returns whether it did.
     */
    private function unsuspend(AddonRow $addon, int $suspendDays, string $today, string $why): bool
    {
        if ($addon->status !== 'Suspended' || !$this->settings->inScope($addon->clientId)) {
            return false;
        }
        $intent = $this->intents->get($addon->id);
        if ($intent === null || $intent->desired !== IntentStore::FROZEN || $intent->reason !== IntentStore::REASON_OVERDUE) {
            return false;
        }
        $left = $this->daysOverdue($addon->id, $today, $intent->overdueInvoiceId);
        if ($left !== null && $left >= $suspendDays) {
            return false;
        }
        try {
            $this->addons->setStatus($addon->id, 'Active');
        } catch (\Throwable $e) {
            $this->record(self::GROUP_OVERDUE, self::KIND_NOT_UNSUSPENDED, sprintf(
                'Add-on %d, which the overdue fallback suspended, is paid (%s), but could not be set Active: %s; '
                . 'the daily run tries again',
                $addon->id,
                $why,
                $e->getMessage()
            ), $addon->id);

            return false;
        }
        $this->intents->record($addon->id, IntentStore::ON, IntentStore::REASON_STATUS);
        $this->log($addon->id, sprintf('%s, so the add-on the overdue fallback suspended is Active again', $why));

        return true;
    }

    private function suspend(AddonRow $addon, int $overdue, int $invoiceId): bool
    {
        $before = $this->intents->get($addon->id);
        $this->intents->record($addon->id, IntentStore::FROZEN, IntentStore::REASON_OVERDUE, $invoiceId);
        try {
            $this->addons->setStatus($addon->id, 'Suspended');
        } catch (\Throwable $e) {
            // WHMCS keeps it Active: so does the intent, and the next day
            // tries again.
            $this->restore($addon->id, $before);
            $this->record(self::GROUP_OVERDUE, self::KIND_NOT_SUSPENDED, sprintf(
                'Add-on %d is %d days overdue, but the overdue fallback could not suspend it: %s',
                $addon->id,
                $overdue,
                $e->getMessage()
            ), $addon->id);

            return false;
        }
        // A module call or hook WHMCS ran for the change keeps the reason.
        $this->intents->record($addon->id, IntentStore::FROZEN, IntentStore::REASON_OVERDUE, $invoiceId);
        $this->log($addon->id, sprintf('%d days overdue: suspended by the overdue fallback', $overdue));

        return true;
    }

    private function terminate(AddonRow $addon, int $overdue): bool
    {
        $before = $this->intents->get($addon->id);
        $this->intents->record($addon->id, IntentStore::ENDED, IntentStore::REASON_OVERDUE);
        try {
            $this->addons->setStatus($addon->id, 'Terminated');
        } catch (\Throwable $e) {
            // WHMCS keeps the addon as it was: so does the intent, the
            // reason and invoice of a suspension the fallback made
            // included, so payment still lifts it.
            $this->restore($addon->id, $before);
            $this->record(self::GROUP_OVERDUE, self::KIND_NOT_TERMINATED, sprintf(
                'Add-on %d is %d days overdue, but the overdue fallback could not terminate it: %s',
                $addon->id,
                $overdue,
                $e->getMessage()
            ), $addon->id);

            return false;
        }
        $intent = $this->intents->record($addon->id, IntentStore::ENDED, IntentStore::REASON_OVERDUE);
        $this->log($addon->id, sprintf('%d days overdue: terminated by the overdue fallback', $overdue));
        try {
            $this->finals->settle($addon->id, $intent->end());
        } catch (\Throwable $e) {
            $this->record(Actions::GROUP_STORAGE, Actions::KIND_FINAL, sprintf(
                'The final storage charge of add-on %d could not be recorded: %s; the daily status sweep raises it again',
                $addon->id,
                $e->getMessage()
            ), $addon->id);
        }

        return true;
    }

    /**
     * After a status update WHMCS refused: the intent the fallback's own
     * record replaced, recorded again with its reason (and the invoice of a
     * suspension the fallback made) when WHMCS's status still asks for its
     * state; otherwise the state that status asks for, as any status change
     * is followed.
     */
    private function restore(int $addonId, ?IntentRow $before): void
    {
        $status = $this->whmcs->addon($addonId)?->status;
        if ($before !== null && IntentStore::desiredFor($status) === $before->desired) {
            $this->intents->record($addonId, $before->desired, $before->reason, $before->overdueInvoiceId);

            return;
        }
        $this->intents->follow($addonId, $status);
    }

    /**
     * The invoice a suspension the fallback made is held by: that of a
     * Suspended addon whose intent is frozen for "overdue", or null.
     */
    private function heldInvoice(AddonRow $addon): ?int
    {
        if ($addon->status !== 'Suspended') {
            return null;
        }
        $intent = $this->intents->get($addon->id);
        if ($intent === null || $intent->desired !== IntentStore::FROZEN || $intent->reason !== IntentStore::REASON_OVERDUE) {
            return null;
        }

        return $intent->overdueInvoiceId;
    }

    /**
     * Days between the due date of the addon's oldest unpaid invoice that
     * carries its line and $today; null when it has none, or when that
     * invoice is not yet due. $held is the invoice a suspension by the
     * fallback was made for: it stays owed until it is Paid, whatever
     * other status it is given.
     */
    private function daysOverdue(int $addonId, string $today, ?int $held = null): ?int
    {
        $oldest = $this->oldestOwed($addonId, $held);

        return $oldest === null ? null : $this->daysFrom($oldest['due'], $today);
    }

    /**
     * The addon's oldest unpaid invoice that carries its line (its due date
     * and id), or null when it has none. An invoice in Collections or
     * Payment Pending is still unpaid: moving it there neither lifts a
     * suspension nor stops a termination. $held (see daysOverdue()) counts
     * as unpaid unless it is Paid; one that no longer exists owes nothing.
     *
     * @return array{due: string, invoice: int}|null
     */
    private function oldestOwed(int $addonId, ?int $held): ?array
    {
        $oldest = null;
        $consider = function (?InvoiceRow $invoice, bool $isHeld) use (&$oldest): void {
            if ($invoice === null || $invoice->dueDate === null) {
                return;
            }
            $owed = $isHeld ? $invoice->status !== 'Paid' : !in_array($invoice->status, self::NOT_OWED, true);
            if ($owed && ($oldest === null || $invoice->dueDate < $oldest['due'])) {
                $oldest = ['due' => $invoice->dueDate, 'invoice' => $invoice->id];
            }
        };
        $seen = [];
        foreach ($this->whmcs->addonInvoiceItems($addonId) as $item) {
            if ($item->cancelled || isset($seen[$item->invoiceId]) || $item->invoiceId === $held) {
                continue;
            }
            $seen[$item->invoiceId] = true;
            $consider($this->whmcs->invoice($item->invoiceId), false);
        }
        if ($held !== null) {
            $consider($this->whmcs->invoice($held), true);
        }

        return $oldest;
    }

    /**
     * Whole days from $due to $today, or null when $due is still ahead
     * (WHMCS creates invoices days before their due date, and counts
     * Suspend Days and Termination Days from it, so at 0 days it acts on
     * the due date itself, never before).
     */
    private function daysFrom(string $due, string $today): ?int
    {
        $from = new \DateTimeImmutable(Day::check($due), $this->zone);
        $to = new \DateTimeImmutable(Day::check($today), $this->zone);

        if ($from > $to) {
            return null;
        }

        return (int) $from->diff($to)->days;
    }

    /**
     * Whether a suspension the fallback made may be lifted: the scope
     * readable and WHMCS's unsuspension switch on, whether or not the
     * fallback itself is still switched on.
     */
    private function unsuspends(): bool
    {
        return $this->settings->scopeValid() && self::on($this->whmcs->configuration(self::UNSUSPEND));
    }

    /** The days of a step whose WHMCS switch is on, or null when it is off or unreadable. */
    private function switchedDays(string $switch, string $daysSetting): ?int
    {
        if (!self::on($this->whmcs->configuration($switch))) {
            return null;
        }

        return $this->days($daysSetting);
    }

    private function days(string $setting): ?int
    {
        $value = trim((string) $this->whmcs->configuration($setting));
        if (preg_match('/^[0-9]{1,4}$/D', $value) === 1) {
            return (int) $value;
        }
        $this->record(Actions::GROUP_SETTINGS, self::KIND_SETTING, sprintf(
            'WHMCS\'s automation setting %s is "%s", not a number of days: the overdue fallback does not act on it until it is',
            $setting,
            $value
        ), null);

        return null;
    }

    /** WHMCS stores a ticked automation switch as "on". */
    private static function on(?string $value): bool
    {
        return in_array(strtolower(trim((string) $value)), ['on', '1', 'yes', 'true'], true);
    }

    private function record(int $group, string $kind, string $detail, ?int $addonId): void
    {
        try {
            $this->differences->record($group, $kind, $detail, $addonId);
        } catch (\Throwable $e) {
            $this->log($addonId ?? 0, sprintf('a difference could not be recorded (%s): %s', $detail, $e->getMessage()));
        }
    }

    private function log(int $addonId, string $what): void
    {
        try {
            ($this->activity)(sprintf('%s: add-on %d: %s', Module::DISPLAY_NAME, $addonId, $what));
        } catch (\Throwable) {
            // The activity log is a record, never a reason to stop the cron.
        }
    }
}
