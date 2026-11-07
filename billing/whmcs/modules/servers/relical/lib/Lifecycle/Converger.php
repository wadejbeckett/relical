<?php

// SPDX-License-Identifier: GPL-3.0-or-later

declare(strict_types=1);

namespace WHMCS\Module\Server\Relical\Lifecycle;

use Illuminate\Database\Connection;
use WHMCS\Module\Server\Relical\Billing\Day;
use WHMCS\Module\Server\Relical\Billing\Recovery;
use WHMCS\Module\Server\Relical\Support\AdminMail;
use WHMCS\Module\Server\Relical\Support\DifferenceRecorder;
use WHMCS\Module\Server\Relical\Support\DifferenceTable;
use WHMCS\Module\Server\Relical\Support\Factory;
use WHMCS\Module\Server\Relical\Support\Module;
use WHMCS\Module\Server\Relical\Support\Settings;
use WHMCS\Module\Server\Relical\Whmcs\AddonApi;
use WHMCS\Module\Server\Relical\Whmcs\AddonRow;
use WHMCS\Module\Server\Relical\Whmcs\BindingRow;
use WHMCS\Module\Server\Relical\Whmcs\CapsuleRepository;
use WHMCS\Module\Server\Relical\Whmcs\Repository;

/**
 * Makes Plesk follow WHMCS's status (plan D4, W12b): run in AfterCronJob,
 * on every WHMCS cron call.
 *
 * 1. The creates the module owes: a Pending addon whose binding is chosen
 *    and whose order invoice is paid, or whose recovery fee is paid (and
 *    its order invoice, when it has one, is paid too), gets
 *    an open "on" intent (reason chosen or recovery), so it is created on
 *    the intents' back-off. A paid Pending addon whose create waited for
 *    an order of the client page (reason deferred) is created the same
 *    way, with the domain chosen for it or the service's domain. A Pending addon whose archiving the converger
 *    switched on, and whose status update to Active then failed, is set
 *    Active again while that failure stands (IntentRow::activationFailedAt);
 *    a Pending status set after a successful activation is WHMCS's and
 *    stands.
 * 2. Every open intent that is due is sent: the addon is read again first
 *    (a deleted one means ended) and, when its WHMCS status now asks for
 *    another state than the intent, the intent follows the status, so a
 *    payment that arrived meanwhile replaces a freeze instead of racing it.
 *    Only the API flags that match WHMCS's status are sent
 *    (Actions::applyTo); the Plesk administrator's switch is reported,
 *    never fought. An "on" intent of a Pending addon, or of an Active addon
 *    that archives no domain yet, is a create (Actions::create, without its
 *    mail), and a Pending addon created this way is then set Active with
 *    UpdateClientAddon. An intent that asks nothing of the module any more
 *    is closed and listed instead of retried: the "on" of a Pending addon
 *    whose create is no longer owed (its order invoice no longer paid, its
 *    choice released; group 2), any state of an addon outside the scope
 *    guard that was never bound or whose choice is released, and the "on"
 *    (a create) of one whose archive ended or has not started (group
 *    11). The creates the module owes open it again when they are owed
 *    again.
 * 3. Once a server has answered in the run, every other open intent on it
 *    is sent too, whatever its back-off: after Plesk comes back, every
 *    addon converges in one run.
 * 4. The administrator is mailed, in one mail, every intent still open an
 *    hour after it was recorded, and again once a day while it stays open.
 *
 * The circuit breaker of each server is ControlClient's: after a transport
 * failure every further call to that server is skipped for the run, and
 * each skipped intent keeps its back-off. The scope guard (D8) limits the
 * creates to listed clients; an addon the module has bound always follows
 * WHMCS's status, as in the module functions.
 */
final class Converger
{
    public const KIND_ACTIVATION = 'activation-failed';

    public const KIND_NOT_OWED = 'create-not-owed';

    /** An intent still open this long after it was recorded is mailed. */
    public const ALERT_AFTER = '-1 hour';

    /** ... and mailed again this long after its last mail. */
    public const ALERT_AGAIN = '-1 day';

    private const FORMAT = 'Y-m-d H:i';

    /** @var \Closure(): \DateTimeImmutable */
    private readonly \Closure $clock;

    /** @var \Closure(string): void */
    private readonly \Closure $activity;

    /** @var array<int, true> servers that answered in this run */
    private array $reached = [];

    /** @var array<int, true> addons handled in this run */
    private array $handled = [];

    /**
     * @param (\Closure(): \DateTimeImmutable)|null $clock Factory::now() by default
     * @param (\Closure(string): void)|null $activity logActivity() by default
     */
    public function __construct(
        private readonly Repository $whmcs,
        private readonly Settings $settings,
        private readonly IntentStore $intents,
        private readonly Actions $actions,
        private readonly AddonApi $addons,
        private readonly AdminMail $mail,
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

    /** The converger on WHMCS's own database, settings and clock. */
    public static function fromWhmcs(): self
    {
        $db = \WHMCS\Database\Capsule::connection();
        if (!$db instanceof Connection) {
            throw new \LogicException('WHMCS gave no database connection');
        }
        $clock = static fn (): \DateTimeImmutable => Factory::now();
        $whmcs = new CapsuleRepository($db, $clock);
        $settings = Settings::load($whmcs);

        return new self(
            $whmcs,
            $settings,
            new IntentStore($db, $clock),
            Actions::fromWhmcs(),
            new AddonApi(),
            new AdminMail($settings->alertType()),
            new DifferenceTable(static fn (): Connection => $db, Day::installationZone(), $clock),
            $clock,
        );
    }

    /**
     * One run. Returns, for every addon whose intent was sent, whether it is
     * now confirmed. A fault for one addon is listed and the run goes on.
     *
     * @return array<int, bool>
     */
    public function run(): array
    {
        $this->reached = [];
        $this->handled = [];
        $this->owedCreates();

        $results = [];
        foreach ($this->intents->due(($this->clock)()) as $intent) {
            $results[$intent->addonId] = $this->guarded($intent->addonId);
        }
        if ($this->reached !== []) {
            foreach ($this->intents->unconfirmed() as $intent) {
                if (isset($this->handled[$intent->addonId])) {
                    continue;
                }
                $binding = $this->whmcs->binding($intent->addonId);
                if ($binding !== null && isset($this->reached[$binding->serverId]) && self::archives($binding)) {
                    $results[$intent->addonId] = $this->guarded($intent->addonId);
                }
            }
        }
        $this->alert();

        return $results;
    }

    /**
     * "Retry now" on the module page (plan D6): the addon's open intent is
     * sent at once, whatever its back-off, by the same rules as a run
     * (the addon read again first, its status followed, a Pending addon
     * created only when the module owes it). Returns whether the intent is
     * now confirmed; true when no intent was open. A fault is listed as in
     * a run, and the attempt counts towards the back-off as any other.
     */
    public function retry(int $addonId): bool
    {
        $this->reached = [];
        $this->handled = [];

        return $this->guarded($addonId);
    }

    // ---- the creates the module owes -----------------------------------

    private function owedCreates(): void
    {
        foreach ($this->whmcs->liveBindings() as $binding) {
            $this->each($binding->addonId, function () use ($binding): void {
                $addon = $this->whmcs->addon($binding->addonId);
                if ($addon === null) {
                    return;
                }
                if ($binding->state === BindingRow::CHOSEN) {
                    if ($addon->status === 'Pending' && $this->settings->inScope($addon->clientId) && $this->orderPaid($addon->id)) {
                        $this->owe($addon->id, IntentStore::REASON_CHOSEN);
                    }

                    return;
                }
                $intent = $this->intents->get($addon->id);
                if ($intent === null || $intent->activationFailedAt === null) {
                    return;
                }
                if ($addon->status !== 'Pending' || $intent->desired !== IntentStore::ON || $intent->isOpen()) {
                    // Set Active (or another status) since, or a new
                    // intent: nothing is left to retry.
                    $this->intents->activationSettled($intent);

                    return;
                }
                // Created by the converger, archiving on and confirmed, yet
                // its status update to Active failed: WHMCS does not
                // invoice the addon until it is Active. Only that failure
                // is retried; a Pending status set by hand after a
                // successful activation, or after WHMCS's own Create, is
                // WHMCS's and stands.
                if ($this->activate($addon)) {
                    $this->intents->activationSettled($intent);
                }
            });
        }
        foreach ($this->whmcs->paidRecoveriesAwaitingCreate() as $recovery) {
            $addonId = (int) $recovery->pendingAddonId;
            $this->each($addonId, function () use ($addonId): void {
                $addon = $this->whmcs->addon($addonId);
                if ($addon !== null && $addon->status === 'Pending' && $this->settings->inScope($addon->clientId)
                    && Recovery::orderSettled($this->whmcs, $addonId)) {
                    $this->owe($addonId, IntentStore::REASON_RECOVERY);
                }
            });
        }
    }

    /** An open "on" intent for the create, unless one is open already (it keeps its back-off). */
    private function owe(int $addonId, string $reason): void
    {
        $intent = $this->intents->get($addonId);
        if ($intent !== null && $intent->desired === IntentStore::ON && $intent->isOpen()) {
            return;
        }
        $this->intents->record($addonId, IntentStore::ON, $reason);
    }

    /** Whether the addon's order invoice (the invoice of its first line) is paid. */
    private function orderPaid(int $addonId): bool
    {
        $items = $this->whmcs->addonInvoiceItems($addonId);
        if ($items === []) {
            return false;
        }

        return $this->whmcs->invoice($items[0]->invoiceId)?->status === 'Paid';
    }

    private function recoveryPaid(int $addonId): bool
    {
        foreach ($this->whmcs->paidRecoveriesAwaitingCreate() as $recovery) {
            if ($recovery->pendingAddonId === $addonId) {
                return true;
            }
        }

        return false;
    }

    // ---- one intent ----------------------------------------------------

    private function guarded(int $addonId): bool
    {
        $this->handled[$addonId] = true;
        $done = false;
        $this->each($addonId, function () use ($addonId, &$done): void {
            $done = $this->converge($addonId);
        });

        return $done;
    }

    private function converge(int $addonId): bool
    {
        $intent = $this->intents->get($addonId);
        if ($intent === null || !$intent->isOpen()) {
            return true;
        }
        $addon = $this->whmcs->addon($addonId);
        $binding = $this->whmcs->binding($addonId);
        if ($addon === null) {
            // Deleted in WHMCS: nothing may archive for it (D4).
            $ended = $this->intents->follow($addonId, null) ?? $intent;

            return $this->send($ended, $binding);
        }
        $bound = $binding !== null && $binding->state !== BindingRow::RELEASED;
        if (!$bound && !$this->settings->inScope($addon->clientId)) {
            return $this->outsideScope($addon, $intent);
        }
        $wanted = IntentStore::desiredFor($addon->status);
        if ($wanted === null) {
            // Pending: an "on" intent is a create; a freeze or an end
            // recorded before the status went back to Pending is sent.
            return $intent->desired === IntentStore::ON
                ? $this->create($addon, $intent, $binding, true)
                : $this->send($intent, $binding);
        }
        if ($wanted !== $intent->desired) {
            $intent = $this->intents->follow($addonId, $addon->status) ?? $intent;
        }
        if ($intent->desired === IntentStore::ON && ($binding === null || !$binding->live() || $binding->state === BindingRow::CHOSEN)) {
            // Active and archiving no domain: set Active without a create,
            // or by hand after the archive ended. Its create switches
            // archiving on through the held-archive guard (D4).
            return $this->create($addon, $intent, $binding, false);
        }

        return $this->send($intent, $binding);
    }

    private function send(IntentRow $intent, ?BindingRow $binding): bool
    {
        $done = $this->actions->applyTo($intent->addonId, $intent);
        if ($done && $binding !== null && self::archives($binding)) {
            $this->reached[$binding->serverId] = true;
        }

        return $done;
    }

    /**
     * The create of an addon whose "on" intent is open. A Pending addon is
     * created only when the module owes it (D4): its binding chosen and its
     * order invoice paid, its recovery paid, or archiving already switched
     * on for it by a create that failed afterwards; then it is set Active.
     */
    private function create(AddonRow $addon, IntentRow $intent, ?BindingRow $binding, bool $pending): bool
    {
        if (!$this->settings->inScope($addon->clientId)) {
            // Its archive ended or never started (a chosen domain): the
            // create would be refused for as long as the scope stays.
            return $this->outsideScope($addon, $intent);
        }
        if ($pending && !$this->owed($addon, $binding, $intent)) {
            return $this->notOwed($addon, $intent);
        }
        $result = $this->actions->create(['addonId' => $addon->id], false);
        if ($result !== Actions::SUCCESS) {
            $this->intents->failed($intent, $result);

            return false;
        }
        if ($binding !== null) {
            $now = $this->whmcs->binding($addon->id);
            if ($now !== null) {
                $this->reached[$now->serverId] = true;
            }
        }
        if ($pending && !$this->activate($addon)) {
            $created = $this->intents->get($addon->id);
            if ($created !== null && $created->desired === IntentStore::ON) {
                $this->intents->activationFailed($created);
            }
        }

        return true;
    }

    /**
     * The "on" of a Pending addon whose create the module no longer owes
     * (its order invoice no longer paid, its choice released, no paid
     * recovery): closed with nothing switched on, and listed, so it is not
     * retried and mailed day after day. owedCreates() opens it again when
     * the create is owed again; Create in WHMCS records it again.
     */
    private function notOwed(AddonRow $addon, IntentRow $intent): bool
    {
        if (!$this->intents->confirm($intent)) {
            return false;
        }
        $this->record(Actions::GROUP_PENDING, self::KIND_NOT_OWED, sprintf(
            'Add-on %d is Pending and its create is not owed: its order invoice is not paid and no recovery fee is paid, '
            . 'so nothing was switched on in Plesk. Press Create in WHMCS, or the cron creates it once the invoice is paid.',
            $addon->id
        ), $addon->id);
        $this->log(sprintf('add-on %d: nothing to switch on in Plesk, its create is not owed', $addon->id));

        return true;
    }

    /**
     * An intent of an addon outside the scope guard (D8) that archives no
     * domain (no binding, a released or an ended one, or an "on" whose
     * create would start from a chosen domain): nothing in Plesk is its to change, so the state is closed as
     * holding, as SuspendAccount and the other module functions do, and the
     * setting is listed.
     */
    private function outsideScope(AddonRow $addon, IntentRow $intent): bool
    {
        if (!$this->intents->confirm($intent)) {
            return false;
        }
        $this->record(Actions::GROUP_SETTINGS, Actions::KIND_OUT_OF_SCOPE, sprintf(
            'Add-on %d of client %d is outside the scope guard and archives no domain, so its state %s was not sent to Plesk',
            $addon->id,
            $addon->clientId,
            $intent->desired
        ), $addon->id);
        $this->log(sprintf('add-on %d: outside the scope guard and archives no domain, so nothing was sent to Plesk', $addon->id));

        return true;
    }

    private function owed(AddonRow $addon, ?BindingRow $binding, IntentRow $intent): bool
    {
        if ($binding !== null && $binding->live() && $binding->state !== BindingRow::CHOSEN) {
            return true;
        }
        if ($binding !== null && $binding->state === BindingRow::CHOSEN && $this->orderPaid($addon->id)) {
            return true;
        }
        if ($intent->reason === IntentStore::REASON_DEFERRED && ($binding === null || !$binding->live()) && $this->orderPaid($addon->id)) {
            // Its create waited for the client page's order on the
            // service (Actions::deferForOrder): created as WHMCS's own
            // create would have been once its invoice was paid.
            return true;
        }

        // A paid recovery creates the add-on only once its own order
        // invoice is paid too (Billing\Recovery::orderSettled).
        return $this->recoveryPaid($addon->id) && Recovery::orderSettled($this->whmcs, $addon->id);
    }

    /** Sets a Pending addon whose archiving is on Active in WHMCS; returns whether WHMCS took it. */
    private function activate(AddonRow $addon): bool
    {
        try {
            $this->addons->setStatus($addon->id, 'Active');
            $this->log(sprintf('add-on %d is archived in Plesk and is set Active', $addon->id));

            return true;
        } catch (\Throwable $e) {
            $this->record(Actions::GROUP_PENDING, self::KIND_ACTIVATION, sprintf(
                'Archiving of add-on %d is on in Plesk, but WHMCS keeps it Pending: %s. The cron tries again.',
                $addon->id,
                $e->getMessage()
            ), $addon->id);
            $this->log(sprintf('add-on %d could not be set Active: %s', $addon->id, $e->getMessage()));

            return false;
        }
    }

    // ---- the alert -----------------------------------------------------

    /** One mail for every intent open an hour after it was recorded, again daily. */
    private function alert(): void
    {
        $now = ($this->clock)();
        $after = $now->modify(self::ALERT_AFTER);
        $again = $now->modify(self::ALERT_AGAIN);
        $due = [];
        foreach ($this->intents->unconfirmed() as $intent) {
            if ($intent->createdAt <= $after && ($intent->alertedAt === null || $intent->alertedAt <= $again)) {
                $due[] = $intent;
            }
        }
        if ($due === []) {
            return;
        }
        $lines = [];
        foreach ($due as $intent) {
            $lines[] = sprintf(
                'Add-on %d: %s, recorded %s, %d attempt%s; last error: %s',
                $intent->addonId,
                $intent->desired,
                $intent->createdAt->format(self::FORMAT),
                $intent->attempts,
                $intent->attempts === 1 ? '' : 's',
                $intent->lastError ?? 'none'
            );
        }
        $count = count($due);
        $this->mail->send(
            sprintf('%s: %d add-on state%s not yet applied in Plesk', Module::DISPLAY_NAME, $count, $count === 1 ? '' : 's'),
            "WHMCS's status of these add-ons is not yet applied in Plesk. The cron keeps sending it "
            . "(after 5, 15 and 60 minutes, then hourly), and this mail repeats once a day while it stays so.\n\n"
            . implode("\n", $lines)
        );
        // Marked whether or not WHMCS took the mail: a mail that cannot be
        // sent is in the activity log, and is not tried on every cron call.
        foreach ($due as $intent) {
            $this->intents->alerted($intent, $now);
        }
    }

    // ---- helpers -------------------------------------------------------

    /** Whether the binding names a domain Plesk archives for the addon. */
    private static function archives(BindingRow $binding): bool
    {
        return $binding->live() && $binding->state !== BindingRow::CHOSEN;
    }

    /** Runs $work for one addon; a fault is listed and logged, and the run goes on. */
    private function each(int $addonId, \Closure $work): void
    {
        try {
            $work();
        } catch (\Throwable $e) {
            $this->record(Actions::GROUP_INTENTS, Actions::KIND_NOT_APPLIED, sprintf(
                'The cron could not converge add-on %d: %s',
                $addonId,
                $e->getMessage()
            ), $addonId);
            $this->log(sprintf('the cron could not converge add-on %d: %s', $addonId, $e->getMessage()));
        }
    }

    private function record(int $group, string $kind, string $detail, int $addonId): void
    {
        try {
            $this->differences->record($group, $kind, $detail, $addonId);
        } catch (\Throwable $e) {
            $this->log(sprintf('a difference could not be recorded (%s): %s', $detail, $e->getMessage()));
        }
    }

    private function log(string $what): void
    {
        try {
            ($this->activity)(sprintf('%s: %s', Module::DISPLAY_NAME, $what));
        } catch (\Throwable) {
            // The activity log is a record, never a reason to stop the cron.
        }
    }
}
