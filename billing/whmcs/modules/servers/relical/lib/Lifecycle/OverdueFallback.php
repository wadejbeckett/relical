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
 *   intent recorded frozen with the reason "overdue";
 * - an Active or Suspended one overdue by at least Termination Days
 *   (AutoTerminationDays, with AutoTermination on) is set Terminated, its
 *   intent recorded ended (reason "overdue") and handed to the final
 *   charger;
 * - when such an invoice is paid (InvoicePaid, with AutoUnsuspend on), an
 *   addon the fallback suspended (Suspended, intent frozen for "overdue")
 *   with no other invoice overdue by Suspend Days is set Active, intent on.
 *
 * Where WHMCS has acted already, the fallback finds the status set and does
 * nothing; an addon WHMCS suspended is unsuspended by WHMCS. The converger
 * sends the states to Plesk. Nothing is done while the setting is off, for
 * a client outside the scope guard (D8), or while the scope cannot be read.
 * A day setting that is not a whole number stops its step and is listed.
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
     * The daily run. Returns the addons it suspended and terminated.
     *
     * @return array{suspended: list<int>, terminated: list<int>}
     */
    public function run(): array
    {
        $done = ['suspended' => [], 'terminated' => []];
        if (!$this->acts()) {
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
                $overdue = $this->daysOverdue($addon->id, $today);
                if ($overdue === null) {
                    continue;
                }
                if ($terminateDays !== null && $overdue >= $terminateDays) {
                    if ($this->terminate($addon, $overdue)) {
                        $done['terminated'][] = $addon->id;
                    }
                } elseif ($suspendDays !== null && $addon->status === 'Active' && $overdue >= $suspendDays) {
                    if ($this->suspend($addon, $overdue)) {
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
        if ($invoiceId < 1 || !$this->acts() || !self::on($this->whmcs->configuration(self::UNSUSPEND))) {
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
            if ($addon === null || $addon->status !== 'Suspended' || !$this->settings->inScope($addon->clientId)) {
                continue;
            }
            if ($this->whmcs->addonProduct($addon->addonProductId)?->module !== Module::SERVER_MODULE) {
                continue;
            }
            $intent = $this->intents->get($addonId);
            if ($intent === null || $intent->desired !== IntentStore::FROZEN || $intent->reason !== IntentStore::REASON_OVERDUE) {
                continue;
            }
            $left = $this->daysOverdue($addonId, $today);
            if ($left !== null && $left >= $suspendDays) {
                continue;
            }
            try {
                $this->addons->setStatus($addonId, 'Active');
            } catch (\Throwable $e) {
                $this->record(self::GROUP_OVERDUE, self::KIND_NOT_UNSUSPENDED, sprintf(
                    'Invoice %d is paid, but add-on %d, which the overdue fallback suspended, could not be set Active: %s',
                    $invoiceId,
                    $addonId,
                    $e->getMessage()
                ), $addonId);
                continue;
            }
            $this->intents->record($addonId, IntentStore::ON, IntentStore::REASON_STATUS);
            $this->log($addonId, sprintf('invoice %d is paid, so the add-on the overdue fallback suspended is Active again', $invoiceId));
            $done[] = $addonId;
        }

        return $done;
    }

    private function suspend(AddonRow $addon, int $overdue): bool
    {
        $this->intents->record($addon->id, IntentStore::FROZEN, IntentStore::REASON_OVERDUE);
        try {
            $this->addons->setStatus($addon->id, 'Suspended');
        } catch (\Throwable $e) {
            // WHMCS keeps it Active: so does the intent, and the next day
            // tries again.
            $this->intents->follow($addon->id, $this->whmcs->addon($addon->id)?->status);
            $this->record(self::GROUP_OVERDUE, self::KIND_NOT_SUSPENDED, sprintf(
                'Add-on %d is %d days overdue, but the overdue fallback could not suspend it: %s',
                $addon->id,
                $overdue,
                $e->getMessage()
            ), $addon->id);

            return false;
        }
        // A module call or hook WHMCS ran for the change keeps the reason.
        $this->intents->record($addon->id, IntentStore::FROZEN, IntentStore::REASON_OVERDUE);
        $this->log($addon->id, sprintf('%d days overdue: suspended by the overdue fallback', $overdue));

        return true;
    }

    private function terminate(AddonRow $addon, int $overdue): bool
    {
        $this->intents->record($addon->id, IntentStore::ENDED, IntentStore::REASON_OVERDUE);
        try {
            $this->addons->setStatus($addon->id, 'Terminated');
        } catch (\Throwable $e) {
            $this->intents->follow($addon->id, $this->whmcs->addon($addon->id)?->status);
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
            $this->finals->settle($addon->id, $intent->createdAt);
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
     * Days between the due date of the addon's oldest unpaid invoice that
     * carries its line and $today; null when it has none.
     */
    private function daysOverdue(int $addonId, string $today): ?int
    {
        $oldest = null;
        $seen = [];
        foreach ($this->whmcs->addonInvoiceItems($addonId) as $item) {
            if ($item->cancelled || isset($seen[$item->invoiceId])) {
                continue;
            }
            $seen[$item->invoiceId] = true;
            $invoice = $this->whmcs->invoice($item->invoiceId);
            if ($invoice === null || $invoice->status !== 'Unpaid' || $invoice->dueDate === null) {
                continue;
            }
            if ($oldest === null || $invoice->dueDate < $oldest) {
                $oldest = $invoice->dueDate;
            }
        }
        if ($oldest === null) {
            return null;
        }
        $from = new \DateTimeImmutable(Day::check($oldest), $this->zone);
        $to = new \DateTimeImmutable(Day::check($today), $this->zone);

        return $from > $to ? 0 : (int) $from->diff($to)->days;
    }

    /** Whether the fallback may act at all: the setting on, the scope readable. */
    private function acts(): bool
    {
        return $this->settings->overdueFallback() && $this->settings->scopeValid();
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
