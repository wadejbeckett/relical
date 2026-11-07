<?php

// SPDX-License-Identifier: GPL-3.0-or-later

declare(strict_types=1);

namespace WHMCS\Module\Server\Relical\Lifecycle;

use Illuminate\Database\Connection;
use WHMCS\Module\Server\Relical\Billing\Day;
use WHMCS\Module\Server\Relical\Billing\FinalChargerInterface;
use WHMCS\Module\Server\Relical\Binding\Resolver;
use WHMCS\Module\Server\Relical\Support\DifferenceRecorder;
use WHMCS\Module\Server\Relical\Support\DifferenceTable;
use WHMCS\Module\Server\Relical\Support\Factory;
use WHMCS\Module\Server\Relical\Support\Module;
use WHMCS\Module\Server\Relical\Support\Settings;
use WHMCS\Module\Server\Relical\Whmcs\AddonRow;
use WHMCS\Module\Server\Relical\Whmcs\BindingRow;
use WHMCS\Module\Server\Relical\Whmcs\CapsuleRepository;
use WHMCS\Module\Server\Relical\Whmcs\Repository;

/**
 * WHMCS's addon statuses into the intents (plan D4, W12b), from the addon
 * hooks and from the daily status sweep, so a status change reaches Plesk
 * (through the converger) whatever made it: a module call, an
 * administrator, WHMCS's cron, or a status set with no hook at all (Fraud,
 * Completed, a cascade).
 *
 * - followOne() is an addon hook (AddonActivated, AddonSuspended,
 *   AddonUnsuspended, AddonTerminated, AddonCancelled, AddonDeleted): the
 *   addon's status is read from WHMCS (the hook's own variables say only
 *   which addon) and followed; a deleted addon (AddonDeleted carries only
 *   its id) is ended from its binding. An addon that ends is handed to the
 *   final charger.
 * - sweep() is the daily status sweep (DailyCronJob): it releases the
 *   chosen bindings D2.5 gives up, follows every archiving addon's status,
 *   ends every addon deleted in WHMCS that still has a binding or an
 *   intent, and hands every ended addon with storage to bill (a reading or
 *   a slot) to the final charger, each day, from the moment its end was
 *   first recorded. The final charger plans nothing it has already raised
 *   (FinalChargerInterface), so the hook, TerminateAccount and the sweep
 *   together raise one charge.
 *
 * The scope guard (D8): an addon is followed when its client is in scope
 * or the module has bound it (as in the module functions, a bound addon
 * always follows WHMCS's status). Addons of other modules are ignored.
 */
final class StatusSweep
{
    public const GROUP_HOOKS = 14;

    public const KIND_FAILED = 'status-not-followed';

    /** @var \Closure(): \DateTimeImmutable */
    private readonly \Closure $clock;

    /** @var \Closure(string): void */
    private readonly \Closure $activity;

    /**
     * @param (\Closure(): \DateTimeImmutable)|null $clock Factory::now() by default
     * @param (\Closure(string): void)|null $activity logActivity() by default
     */
    public function __construct(
        private readonly Connection $db,
        private readonly Repository $whmcs,
        private readonly Settings $settings,
        private readonly IntentStore $intents,
        private readonly FinalChargerInterface $finals,
        private readonly DifferenceRecorder $differences,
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

    /** The sweep on WHMCS's own database, settings, clock and final charger. */
    public static function fromWhmcs(): self
    {
        $db = \WHMCS\Database\Capsule::connection();
        if (!$db instanceof Connection) {
            throw new \LogicException('WHMCS gave no database connection');
        }
        $clock = static fn (): \DateTimeImmutable => Factory::now();
        $whmcs = new CapsuleRepository($db, $clock);

        return new self(
            $db,
            $whmcs,
            Settings::load($whmcs),
            new IntentStore($db, $clock),
            Factory::finalCharger(),
            new DifferenceTable(static fn (): Connection => $db, Day::installationZone(), $clock),
            $clock,
        );
    }

    /**
     * An addon hook: follows the addon's status as WHMCS now has it.
     * Returns its intent after it, or null when the addon is not followed
     * (another module's, outside the scope guard, Pending with no intent).
     */
    public function followOne(int $addonId): ?IntentRow
    {
        if ($addonId < 1) {
            return null;
        }
        $addon = $this->whmcs->addon($addonId);
        if ($addon === null) {
            return $this->deleted($addonId);
        }
        if ($this->whmcs->addonProduct($addon->addonProductId)?->module !== Module::SERVER_MODULE) {
            return null;
        }

        return $this->follow($addon);
    }

    /**
     * The daily sweep. Returns the addons handed to the final charger.
     *
     * @return list<int>
     */
    public function sweep(): array
    {
        $this->each(0, function (): void {
            (new Resolver($this->whmcs, $this->clock, null, $this->activity))->releaseStale();
        });

        $seen = [];
        foreach ($this->whmcs->relicalAddons() as $addon) {
            $seen[$addon->id] = true;
            $this->each($addon->id, function () use ($addon): void {
                $this->follow($addon, false);
            });
        }
        $gone = [];
        foreach ($this->whmcs->liveBindings() as $binding) {
            $gone[$binding->addonId] = true;
        }
        foreach ($this->intents->all() as $intent) {
            $gone[$intent->addonId] = true;
        }
        foreach (array_keys($gone) as $addonId) {
            if (isset($seen[$addonId])) {
                continue;
            }
            $this->each($addonId, function () use ($addonId): void {
                if ($this->whmcs->addon($addonId) === null) {
                    $this->deleted($addonId, false);
                }
            });
        }

        $handed = [];
        foreach ($this->intents->inState(IntentStore::ENDED) as $intent) {
            $this->each($intent->addonId, function () use ($intent, &$handed): void {
                if ($this->settle($intent)) {
                    $handed[] = $intent->addonId;
                }
            });
        }

        return $handed;
    }

    private function follow(AddonRow $addon, bool $settle = true): ?IntentRow
    {
        $binding = $this->whmcs->binding($addon->id);
        $bound = $binding !== null && $binding->state !== BindingRow::RELEASED;
        if (!$bound && !$this->settings->inScope($addon->clientId)) {
            return null;
        }
        $intent = $this->intents->follow($addon->id, $addon->status);
        if ($settle && $intent !== null && $intent->desired === IntentStore::ENDED) {
            $this->settle($intent);
        }

        return $intent;
    }

    /** An addon WHMCS no longer has: ended, when the module knows it. */
    private function deleted(int $addonId, bool $settle = true): ?IntentRow
    {
        if ($this->whmcs->binding($addonId) === null && $this->intents->get($addonId) === null) {
            return null;
        }
        $intent = $this->intents->follow($addonId, null);
        if ($settle && $intent !== null) {
            $this->settle($intent);
        }

        return $intent;
    }

    /**
     * Hands an ended addon to the final charger from the moment its end
     * was first recorded (IntentRow::end(), kept when the end is recorded
     * again); a charge that cannot be recorded is listed and
     * the status change stands (the next sweep hands it over again).
     * Returns whether the addon was handed over.
     */
    private function settle(IntentRow $intent): bool
    {
        if (!$this->hasStorage($intent->addonId)) {
            return false;
        }
        try {
            $this->finals->settle($intent->addonId, $intent->end());
        } catch (\Throwable $e) {
            $this->record(Actions::GROUP_STORAGE, Actions::KIND_FINAL, sprintf(
                'The final storage charge of add-on %d could not be recorded: %s; the daily status sweep raises it again',
                $intent->addonId,
                $e->getMessage()
            ), $intent->addonId);
        }

        return true;
    }

    /** Whether the addon has storage the final charge may bill: a reading or a slot. */
    private function hasStorage(int $addonId): bool
    {
        return $this->db->table('mod_relical_readings')->where('addon_id', $addonId)->exists()
            || $this->db->table('mod_relical_slots')->where('addon_id', $addonId)->exists();
    }

    /** Runs $work for one addon; a fault is listed and logged, and the sweep goes on. */
    private function each(int $addonId, \Closure $work): void
    {
        try {
            $work();
        } catch (\Throwable $e) {
            $what = $addonId > 0 ? sprintf('add-on %d', $addonId) : 'the chosen domains';
            $this->record(self::GROUP_HOOKS, self::KIND_FAILED, sprintf(
                'The daily status sweep could not follow %s: %s',
                $what,
                $e->getMessage()
            ), $addonId > 0 ? $addonId : null);
            try {
                ($this->activity)(sprintf('%s: the daily status sweep could not follow %s: %s', Module::DISPLAY_NAME, $what, $e->getMessage()));
            } catch (\Throwable) {
                // The activity log is a record, never a reason to stop the cron.
            }
        }
    }

    private function record(int $group, string $kind, string $detail, ?int $addonId): void
    {
        try {
            $this->differences->record($group, $kind, $detail, $addonId);
        } catch (\Throwable) {
            // Recorded nowhere: the next sweep meets the same fault again.
        }
    }
}
