<?php

// SPDX-License-Identifier: GPL-3.0-or-later

declare(strict_types=1);

namespace WHMCS\Module\Server\Relical\Lifecycle;

use Illuminate\Database\Connection;
use WHMCS\Module\Server\Relical\Api\ControlClient;
use WHMCS\Module\Server\Relical\Api\Credentials;
use WHMCS\Module\Server\Relical\Api\Result\ArchiveStatus;
use WHMCS\Module\Server\Relical\Api\Target;
use WHMCS\Module\Server\Relical\Billing\Cycle;
use WHMCS\Module\Server\Relical\Billing\Day;
use WHMCS\Module\Server\Relical\Billing\FinalChargerInterface;
use WHMCS\Module\Server\Relical\Billing\Reading;
use WHMCS\Module\Server\Relical\Billing\ReadingStore;
use WHMCS\Module\Server\Relical\Billing\TermsStore;
use WHMCS\Module\Server\Relical\Billing\UsageReader;
use WHMCS\Module\Server\Relical\Binding\Binding;
use WHMCS\Module\Server\Relical\Binding\BindingRefusedException;
use WHMCS\Module\Server\Relical\Binding\DomainLostException;
use WHMCS\Module\Server\Relical\Binding\HeldGuard;
use WHMCS\Module\Server\Relical\Binding\Resolver;
use WHMCS\Module\Server\Relical\Support\AdminMail;
use WHMCS\Module\Server\Relical\Support\DifferenceRecorder;
use WHMCS\Module\Server\Relical\Support\DifferenceTable;
use WHMCS\Module\Server\Relical\Support\Factory;
use WHMCS\Module\Server\Relical\Support\Module;
use WHMCS\Module\Server\Relical\Support\ResolvedServer;
use WHMCS\Module\Server\Relical\Support\ServerResolutionException;
use WHMCS\Module\Server\Relical\Support\ServerResolver;
use WHMCS\Module\Server\Relical\Support\ServiceProperties;
use WHMCS\Module\Server\Relical\Support\Settings;
use WHMCS\Module\Server\Relical\Whmcs\AddonRow;
use WHMCS\Module\Server\Relical\Whmcs\BindingRow;
use WHMCS\Module\Server\Relical\Whmcs\CapsuleRepository;
use WHMCS\Module\Server\Relical\Whmcs\Repository;

/**
 * The four module functions WHMCS calls for an archiving addon (plan D4,
 * W11): CreateAccount, SuspendAccount, UnsuspendAccount, TerminateAccount.
 * Each answers "success" or the error WHMCS shows; WHMCS changes the
 * addon's status only on "success".
 *
 * Every function first refuses a call that names no addon. CreateAccount
 * refuses a client outside the scope guard (D8), and an unreadable scope
 * setting, so the module binds nothing for another client. Suspend,
 * Unsuspend and Terminate apply the guard only to an addon the module has
 * not bound: one it bound (while its client was in scope) always follows
 * WHMCS's status, and one it never bound has its state recorded, nothing
 * sent and the setting listed (group 11), with "success" (D4).
 *
 * A create that fails after archive-enable was sent, for a Pending addon,
 * leaves an open "on" intent with the reason "chosen", which the converger
 * (W12b) retries as a create; a create on an addon the API froze also
 * sends archive-unfreeze, since WHMCS then makes it Active. apply() never
 * confirms an "on" intent for an addon WHMCS has Pending: it sends nothing,
 * leaves the intent open with the reason and lists the addon (group 2), so
 * only a create (with its first reading, then the addon Active) closes it.
 * For an "on" intent whose answer shows Plesk's API flag not on, apply()
 * sends archive-enable through the held-archive guard before it confirms.
 *
 * CreateAccount needs the Plesk ids, so it answers an error on any failure
 * and the addon stays Pending (it is listed and the administrator is
 * mailed). It refuses before calling Plesk a quantity above one (one addon
 * archives one domain, D2.6), a cycle that is not recurring (D3.3) and a
 * client whose currency has neither a storage price nor a rate (D3.2). It
 * then binds the domain (Resolver), runs the held-archive guard and
 * switches archiving on (HeldGuard), and stores the first reading from the
 * answer's destination_owner: one assumed byte on the provider's storage
 * (the floor applies), nothing on the client's own (D3.1). Archiving that
 * an administrator switch or anything else keeps off is an error, so a
 * Pending addon is never made Active for an archive that does not run.
 *
 * Suspend, Unsuspend and Terminate record the desired state (IntentStore)
 * and answer "success" whenever it is recorded: WHMCS retries no failed
 * module action, and an error would leave the status wrong, for a
 * termination with no end and no final charge. Plesk is then called once
 * (ControlClient retries busy once; the circuit breaker skips an
 * unreachable server for the rest of the process). A transport failure,
 * busy or any refusal leaves the intent open for the converger, with the
 * back-off and the error, and is listed (group 10). not_found and moved
 * (another account) mean nothing archives the domain for this account any
 * more: the desired state holds, the intent is confirmed and the binding's
 * new state is listed (group 8). A name_mismatch is followed by the domain's
 * GUID first (Binding); one that cannot be resolved stays open and listed.
 *
 * TerminateAccount ends the binding only once Plesk has answered the end
 * (or no longer has the domain for this account): until then the binding
 * keeps its GUID lock, so no other addon can take a domain Plesk still
 * archives under this addon's switch. It always hands the addon to the
 * final charger, whatever Plesk answered; a charge that cannot be recorded
 * is listed (group 3) and the termination stands.
 *
 * apply() is the one place an intent is sent to Plesk; the converger
 * (W12b) uses it for intents that are still open.
 */
final class Actions
{
    public const SUCCESS = 'success';

    public const NOT_AN_ADDON = 'Relical for WHMCS runs on product addons only: this call names no addon';

    public const OUT_OF_SCOPE = 'Relical for WHMCS is limited to test clients';

    /** Reconciliation groups (plan D4, "The daily reconciliation"). */
    public const GROUP_PENDING = 2;
    public const GROUP_STORAGE = 3;
    public const GROUP_STATE = 7;
    public const GROUP_INTENTS = 10;
    public const GROUP_SETTINGS = 11;

    public const KIND_CREATE_FAILED = 'create-failed';
    public const KIND_CREATE_AWAITED = 'create-awaited';
    public const KIND_OVERRIDDEN = 'overridden';
    public const KIND_NOT_APPLIED = 'intent-not-applied';
    public const KIND_NOT_CONFIRMED = 'intent-not-recorded';
    public const KIND_FINAL = 'final-not-raised';
    public const KIND_END_NOT_CLEARED = 'final-end-not-cleared';
    public const KIND_SERVER = 'server-differs';
    public const KIND_OUT_OF_SCOPE = 'out-of-scope';

    private readonly Binding $binding;

    private readonly Resolver $resolver;

    private readonly HeldGuard $guard;

    /** @var \Closure(Credentials): ControlClient */
    private readonly \Closure $clients;

    /** @var \Closure(): \DateTimeImmutable */
    private readonly \Closure $clock;

    /** @var \Closure(string): void */
    private readonly \Closure $activity;

    /**
     * @param (\Closure(Credentials): ControlClient)|null $clients the control client of a server; ControlClient::forServer by default
     * @param (\Closure(): \DateTimeImmutable)|null $clock Factory::now() by default
     * @param (\Closure(string): void)|null $activity writes one activity log line; logActivity() by default
     */
    public function __construct(
        private readonly Repository $whmcs,
        private readonly Settings $settings,
        private readonly IntentStore $intents,
        private readonly ReadingStore $readings,
        private readonly TermsStore $terms,
        private readonly DifferenceRecorder $differences,
        private readonly ServerResolver $servers,
        private readonly FinalChargerInterface $finals,
        private readonly AdminMail $mail,
        private readonly \DateTimeZone $zone,
        ?\Closure $clients = null,
        ?\Closure $clock = null,
        ?\Closure $activity = null,
    ) {
        $verbose = $settings->verboseUsageLog();
        $this->clients = $clients ?? static fn (Credentials $credentials): ControlClient => ControlClient::forServer($credentials, $verbose);
        $this->clock = $clock ?? static fn (): \DateTimeImmutable => Factory::now();
        $this->activity = $activity ?? static function (string $message): void {
            if (function_exists('logActivity')) {
                logActivity($message);
            }
        };
        $this->binding = new Binding($whmcs, $differences, $this->activity);
        $this->resolver = new Resolver($whmcs, $this->clock, null, $this->activity);
        $this->guard = new HeldGuard($whmcs, $this->binding, $this->clock);
    }

    /**
     * The functions on WHMCS's own database, settings, time zone and clock.
     * $finals is the final charger; Factory::finalCharger() by default.
     */
    public static function fromWhmcs(?FinalChargerInterface $finals = null): self
    {
        $db = \WHMCS\Database\Capsule::connection();
        if (!$db instanceof Connection) {
            throw new \LogicException('WHMCS gave no database connection');
        }
        $clock = static fn (): \DateTimeImmutable => Factory::now();
        $whmcs = new CapsuleRepository($db, $clock);
        $settings = Settings::load($whmcs);
        $zone = Day::installationZone();

        return new self(
            $whmcs,
            $settings,
            new IntentStore($db, $clock),
            new ReadingStore($db, $zone),
            new TermsStore($db, $whmcs, $clock),
            new DifferenceTable(static fn (): Connection => $db, $zone, $clock),
            new ServerResolver($whmcs, $settings->tlsPins()),
            $finals ?? Factory::finalCharger(),
            new AdminMail($settings->alertType()),
            $zone,
        );
    }

    /**
     * One module function as relical.php runs it: create, suspend,
     * unsuspend or terminate on WHMCS's own database. A fault that escapes
     * it, or settings and tables that cannot be read before it starts,
     * becomes the error WHMCS shows, with the server key masked.
     *
     * @param array<string, mixed> $params
     */
    public static function moduleCall(string $function, array $params): string
    {
        try {
            $actions = self::fromWhmcs();

            return match ($function) {
                'create' => $actions->create($params),
                'suspend' => $actions->suspend($params),
                'unsuspend' => $actions->unsuspend($params),
                'terminate' => $actions->terminate($params),
                default => throw new \InvalidArgumentException('no lifecycle function ' . $function),
            };
        } catch (\Throwable $e) {
            return self::mask(sprintf('%s could not run %s: %s', Module::DISPLAY_NAME, $function, $e->getMessage()), $params);
        }
    }

    // ---- the module functions --------------------------------------------

    /**
     * CreateAccount. $alert false is the converger's create (W12b): a
     * failure is listed and logged as always but not mailed, because the
     * converger retries on the back-off and mails an unapplied intent
     * after an hour and then daily.
     *
     * @param array<string, mixed> $params
     */
    public function create(array $params, bool $alert = true): string
    {
        $addonId = self::addonId($params);
        if ($addonId === null) {
            return self::NOT_AN_ADDON;
        }
        try {
            $addon = $this->whmcs->addon($addonId);
            if ($addon === null) {
                return $this->createFailed($addonId, sprintf('Add-on %d does not exist in WHMCS', $addonId), $params, $alert);
            }
            $outside = $this->outsideScope($addon);
            if ($outside !== null) {
                return $outside;
            }
            $refusal = $this->refusal($addon);
            if ($refusal !== null) {
                return $this->createFailed($addonId, $refusal, $params, $alert);
            }
            $this->switchOn($addon, $params);
        } catch (BindingRefusedException $e) {
            if ($e->reason === BindingRefusedException::ORDER_UNDER_WAY && isset($addon)) {
                return $this->deferForOrder($addon, $e->getMessage(), $params, $alert);
            }
            $why = $this->createFailed($addonId, $e->getMessage(), $params, $alert);
            if (isset($addon)) {
                $this->leaveForConverger($addon);
            }

            return $why;
        } catch (\Throwable $e) {
            $why = $this->createFailed($addonId, $e->getMessage(), $params, $alert);
            if (isset($addon)) {
                $this->leaveForConverger($addon);
            }

            return $why;
        }
        $this->liveAgain($addonId);

        return self::SUCCESS;
    }

    /** @param array<string, mixed> $params */
    public function suspend(array $params): string
    {
        return $this->change($params, IntentStore::FROZEN);
    }

    /** @param array<string, mixed> $params */
    public function unsuspend(array $params): string
    {
        return $this->change($params, IntentStore::ON);
    }

    /** @param array<string, mixed> $params */
    public function terminate(array $params): string
    {
        return $this->change($params, IntentStore::ENDED);
    }

    /**
     * Sends an open intent to Plesk once, and confirms it on Plesk's answer
     * (or when nothing in Plesk is this addon's to change); otherwise the
     * attempt is recorded as failed with its back-off and listed. Never
     * throws. Returns whether the intent is confirmed.
     *
     * @param array<string, mixed> $params the module call's parameters, when there is one (its server key is used)
     */
    public function apply(AddonRow $addon, IntentRow $intent, array $params = [], ?ServiceProperties $properties = null): bool
    {
        return $this->applyTo($addon->id, $intent, $params, $properties);
    }

    /**
     * apply() for an addon named by its id alone: the converger's, for an
     * addon WHMCS may have deleted (its binding says where it archives).
     *
     * @param array<string, mixed> $params
     */
    public function applyTo(int $addonId, IntentRow $intent, array $params = [], ?ServiceProperties $properties = null): bool
    {
        $desired = $intent->desired;
        try {
            $binding = $this->whmcs->binding($addonId);
            if ($binding !== null && $binding->state === BindingRow::CHOSEN) {
                // Chosen, never switched on: nothing in Plesk is this
                // addon's. An end gives the choice and its GUID up (D2.5).
                if ($desired === IntentStore::ENDED) {
                    $this->resolver->release($addonId, 'the add-on ended before its domain was archived');
                }

                return $this->confirm($intent, null, $addonId, sprintf(
                    '%s was chosen but never archived, so nothing is %s in Plesk',
                    $binding->domainName,
                    self::PAST[$desired]
                ));
            }
            if ($binding === null || !$binding->live()) {
                return $this->confirm($intent, null, $addonId, sprintf(
                    'archives no domain in Plesk, so nothing is %s there',
                    self::PAST[$desired]
                ));
            }
            if ($desired === IntentStore::ON && $this->whmcs->addon($addonId)?->status === 'Pending') {
                return $this->awaitCreate($addonId, $intent, $binding);
            }

            $client = ($this->clients)($this->serverFor($binding, $params)->credentials);
            $operation = match ($desired) {
                IntentStore::ON => static fn (Target $target): ArchiveStatus => $client->archiveUnfreeze($target, $addonId),
                IntentStore::FROZEN => static fn (Target $target): ArchiveStatus => $client->archiveFreeze($target, $addonId),
                default => static fn (Target $target): ArchiveStatus => $client->archiveEnd($target, $addonId),
            };
            try {
                $answer = $this->binding->call($client, $binding, $operation, $properties);
            } catch (DomainLostException $lost) {
                // Moved to another account or removed: nothing archives the
                // domain for this account, which is what each state asks
                // for here (an end holds, a freeze or an unfreeze has
                // nothing left to act on). Binding listed it (group 8).
                if ($desired === IntentStore::ENDED) {
                    $this->binding->compareAndSet($lost->binding, ['state' => BindingRow::ENDED], 'the state ended');
                }

                return $this->confirm($intent, null, $addonId, sprintf(
                    '%s is %s in Plesk; the state %s holds and nothing was sent',
                    $lost->binding->domainName,
                    $lost->binding->state === BindingRow::MOVED_AWAY ? 'moved to another account' : 'not found',
                    $desired
                ), $lost->binding->domainName);
            }

            $status = $answer->status;
            if ($desired === IntentStore::ON && $status->sources->api !== 'on') {
                // Plesk's API flag is not on (an end whose answer was lost,
                // then the addon set Active again): archive-enable sets it,
                // through the held-archive guard (D4: archive-enable, then
                // archive-unfreeze). An unfreeze alone confirms nothing.
                $bound = $answer->binding;
                $usage = $client->usage(Target::subscription((string) $bound->subscriptionId), $addonId);
                $answer = $this->guard->enable($client, $bound, $usage, $properties);
                $status = $answer->status;
            }
            if ($desired === IntentStore::ENDED) {
                $this->binding->compareAndSet($answer->binding, ['state' => BindingRow::ENDED], 'the state ended');
            }
            if ($status->overridden) {
                $this->record(self::GROUP_STATE, self::KIND_OVERRIDDEN, sprintf(
                    '%s of add-on %d: the Plesk administrator\'s switch (%s) decides whether it is archived, not WHMCS\'s status; archiving is %s',
                    $answer->binding->domainName,
                    $addonId,
                    $status->sources->adminSwitch,
                    $status->on ? 'on' : 'off'
                ), $addonId);
            }

            return $this->confirm(
                $intent,
                $status->requestId,
                $addonId,
                ($status->changed ? 'archiving ' : 'archiving was already ') . self::DONE[$desired],
                $answer->binding->domainName
            );
        } catch (\Throwable $e) {
            $this->notApplied($addonId, $intent, self::mask($e->getMessage(), $params));

            return false;
        }
    }

    /**
     * An "on" intent for an addon WHMCS still has Pending (the intent a
     * failed create left, leaveForConverger): archiving is switched on by
     * the create, which stores the first reading and is followed by the
     * addon becoming Active, never by an unfreeze. Nothing is sent; the
     * intent stays open with the reason, and the addon is listed (group 2).
     */
    private function awaitCreate(int $addonId, IntentRow $intent, BindingRow $binding): bool
    {
        $why = sprintf(
            'Add-on %d is Pending in WHMCS, so archiving of %s is switched on by its create, not by an unfreeze: '
            . 'nothing was sent to Plesk; press Create in WHMCS',
            $addonId,
            $binding->domainName
        );
        $detail = $why;
        try {
            $this->intents->failed($intent, $why);
        } catch (\Throwable $e) {
            $detail .= '; the attempt could not be recorded: ' . $e->getMessage();
        }
        $this->record(self::GROUP_PENDING, self::KIND_CREATE_AWAITED, $detail, $addonId);
        $this->log($addonId, $binding->domainName, 'the state on waits for the add-on\'s create; nothing was sent to Plesk');

        return false;
    }

    // ---- CreateAccount ---------------------------------------------------

    /** What WHMCS's addon is not fit to be created for, or null. */
    private function refusal(AddonRow $addon): ?string
    {
        if ($addon->qty > 1) {
            return sprintf(
                'Add-on %d has a quantity of %d: one Email archiving add-on archives one domain, so its quantity must be 1',
                $addon->id,
                $addon->qty
            );
        }
        try {
            Cycle::months($addon->billingCycle);
        } catch (\InvalidArgumentException) {
            return sprintf('Add-on %d is billed %s: the storage charge needs a recurring billing cycle', $addon->id, $addon->billingCycle);
        }
        $currency = $this->whmcs->clientCurrency($addon->clientId);
        if ($currency === null) {
            return sprintf('Client %d has no currency in WHMCS, so its storage cannot be priced', $addon->clientId);
        }
        if (!$this->terms->sync('create:' . $addon->id)->hasCurrency($currency->code)) {
            return sprintf(
                'The client\'s currency %s has neither a block price in the settings of Relical for WHMCS nor a WHMCS exchange rate: '
                . 'set one, then press Create again',
                $currency->code
            );
        }

        return null;
    }

    /**
     * Binds the domain, runs the held-archive guard, switches archiving on
     * and stores the first reading.
     *
     * @param array<string, mixed> $params
     */
    private function switchOn(AddonRow $addon, array $params): void
    {
        $service = $this->whmcs->service($addon->serviceId) ?? throw new \RuntimeException(sprintf(
            'The hosting service %d of add-on %d does not exist in WHMCS',
            $addon->serviceId,
            $addon->id
        ));
        $server = $this->servers->forAddonCall($params);
        $client = ($this->clients)($server->credentials);
        $properties = ServiceProperties::of($params['model'] ?? null);

        $binding = $this->resolver->resolve($client, $addon, $service, $server->serverId, $properties);
        // The held archives of the subscription, beside the one archive-get
        // names (D2.2): the guard reads both.
        $usage = $client->usage(Target::subscription((string) $binding->subscriptionId), $addon->id);
        $answer = $this->guard->enable($client, $binding, $usage, $properties);
        $status = $answer->status;
        $bound = $answer->binding;
        if ($status->overridden) {
            $this->record(self::GROUP_STATE, self::KIND_OVERRIDDEN, sprintf(
                '%s of add-on %d: the Plesk administrator\'s switch (%s) decides whether it is archived, not WHMCS\'s status; archiving is %s',
                $bound->domainName,
                $addon->id,
                $status->sources->adminSwitch,
                $status->on ? 'on' : 'off'
            ), $addon->id);
        }
        if (!$status->on) {
            throw new \RuntimeException($status->overridden
                ? sprintf(
                    'Plesk did not switch archiving on for %s: the Plesk administrator\'s switch decides it (%s); '
                    . 'set it to Auto in Plesk, then press Create again',
                    $bound->domainName,
                    ucfirst($status->sources->adminSwitch)
                )
                : sprintf(
                    'Plesk did not switch archiving on for %s (%s): check the domain in Plesk, then press Create again',
                    $bound->domainName,
                    $status->sources->clientOff ? 'the client switched it off' : 'its archive is ' . $status->state
                ));
        }
        if ($status->sources->apiFrozen) {
            // A create of an addon this module froze (an administrator
            // pressing Create on a Suspended addon): WHMCS makes it Active,
            // so the API freeze goes too, as for a status set by hand to
            // Active (D4: archive-enable, then archive-unfreeze).
            $addonId = $addon->id;
            $unfrozen = $this->binding->call(
                $client,
                $bound,
                static fn (Target $target): ArchiveStatus => $client->archiveUnfreeze($target, $addonId),
                $properties
            );
            $status = $unfrozen->status;
            $bound = $unfrozen->binding;
        }

        $this->firstReading($bound, $status);
        $this->confirmOn($addon->id, $status);
        $this->log($addon->id, $bound->domainName, $status->changed ? 'archiving switched on in Plesk' : 'archiving was already on in Plesk');
    }

    /**
     * The binding's first reading, from archive-enable's destination_owner
     * (D3.1), under the binding's row lock. An assumption never replaces a
     * measured figure (ReadingStore). If it cannot be written the create
     * still stands: archiving is on, and a slot that ran before any reading
     * is charged by the first real reading's top-up.
     */
    private function firstReading(BindingRow $binding, ArchiveStatus $status): void
    {
        $reading = Reading::assumed($status->destinationOwner, ($this->clock)(), $this->zone);
        try {
            $this->whmcs->transaction(function () use ($binding, $reading): void {
                $this->whmcs->lockBinding($binding->addonId);
                $this->readings->keep($binding->addonId, $reading);
            });
        } catch (\Throwable $e) {
            $this->record(UsageReader::GROUP_READINGS, UsageReader::KIND_NOT_RECORDED, sprintf(
                'The first reading of add-on %d (%s) could not be recorded: %s',
                $binding->addonId,
                $binding->domainName,
                $e->getMessage()
            ), $binding->addonId);
        }
    }

    /** Records "on" as the addon's confirmed intent: what Plesk now has. */
    private function confirmOn(int $addonId, ArchiveStatus $status): void
    {
        try {
            $this->intents->confirm($this->intents->record($addonId, IntentStore::ON, IntentStore::REASON_STATUS), $status->requestId);
        } catch (\Throwable $e) {
            $this->record(self::GROUP_INTENTS, self::KIND_NOT_CONFIRMED, sprintf(
                'Archiving of add-on %d is on in Plesk, but the state could not be recorded: %s',
                $addonId,
                $e->getMessage()
            ), $addonId);
        }
    }

    /**
     * After a failed create of a Pending addon whose binding is bound
     * (archive-enable was sent, so Plesk's API flag is on, but archiving
     * did not start: the Plesk administrator's or the client's switch keeps
     * it off, or a later step failed), records an open "on" intent with the
     * reason "chosen": the converger (W12b) runs the create again for it and
     * sets the addon Active once archiving is on, so archiving that the
     * client or the administrator switches on later in Plesk is never left
     * running for a Pending addon that WHMCS does not invoice. Without it,
     * W12b's rule (a Pending addon whose binding is chosen) would never
     * retry this addon. The daily reconciliation lists such an addon in
     * group 2 with its amount, and in group 1 once its archive is active.
     */
    private function leaveForConverger(AddonRow $addon): void
    {
        try {
            $now = $this->whmcs->addon($addon->id);
            $binding = $this->whmcs->binding($addon->id);
            if ($now === null || $now->status !== 'Pending' || $binding === null || $binding->state !== BindingRow::BOUND) {
                return;
            }
            $this->intents->record($addon->id, IntentStore::ON, IntentStore::REASON_CHOSEN);
        } catch (\Throwable $e) {
            $this->record(self::GROUP_INTENTS, self::KIND_NOT_CONFIRMED, sprintf(
                'Archiving of add-on %d may be on in Plesk while the add-on is Pending, and the create could not be left for the cron: %s',
                $addon->id,
                $e->getMessage()
            ), $addon->id);
        }
    }

    /**
     * A create that waits for the client page's order on the same service
     * (Resolver: ORDER_UNDER_WAY): the addon may be that order's, whose
     * domain the page binds once AddOrder answers, or another addon whose
     * domain is decided only once the order is placed. Nothing failed, so
     * nothing is mailed or listed: an open "on" intent with the reason
     * "deferred" is recorded and the converger runs the create again,
     * once the order is placed, for as long as the addon is Pending and its
     * order invoice is paid. It then takes the domain chosen for it, the
     * service's domain, or fails with the real reason (a domain to choose),
     * which is listed and mailed as any failed create. When the intent
     * cannot be recorded the create is a failure like any other, so the
     * administrator is told. Returns the message WHMCS shows; the addon
     * stays Pending.
     *
     * @param array<string, mixed> $params
     */
    private function deferForOrder(AddonRow $addon, string $why, array $params, bool $alert): string
    {
        try {
            $this->intents->record($addon->id, IntentStore::ON, IntentStore::REASON_DEFERRED);
        } catch (\Throwable $e) {
            return $this->createFailed($addon->id, $why . '; the create could not be left for the cron: ' . $e->getMessage(), $params, $alert);
        }
        $why = self::mask($why, $params);
        $this->log($addon->id, null, 'the create waits for the order being placed on the client page: ' . $why);

        return $why;
    }

    /**
     * Lists, logs and mails a create that did not switch archiving on, and
     * returns the error WHMCS shows; the addon stays Pending.
     *
     * @param array<string, mixed> $params
     */
    private function createFailed(int $addonId, string $why, array $params, bool $alert): string
    {
        $why = self::mask($why, $params);
        $this->record(self::GROUP_PENDING, self::KIND_CREATE_FAILED, sprintf('Add-on %d could not be created: %s', $addonId, $why), $addonId);
        $this->activity(sprintf('%s: add-on %d could not be created: %s', Module::DISPLAY_NAME, $addonId, $why));
        if (!$alert) {
            return $why;
        }
        $this->mail->send(
            sprintf('%s: add-on %d could not be created', Module::DISPLAY_NAME, $addonId),
            $why . "\n\nThe add-on stays Pending in WHMCS until it is created."
        );

        return $why;
    }

    // ---- Suspend, Unsuspend, Terminate -----------------------------------

    /** What each state does to the archive, as the activity log says it. */
    private const DONE = [
        IntentStore::ON => 'unfrozen in Plesk',
        IntentStore::FROZEN => 'frozen in Plesk',
        IntentStore::ENDED => 'ended in Plesk; the archive is held',
    ];

    private const PAST = [
        IntentStore::ON => 'unfrozen',
        IntentStore::FROZEN => 'frozen',
        IntentStore::ENDED => 'ended',
    ];

    /**
     * Records the desired state and answers "success" once it is recorded;
     * then sends it to Plesk once, and for an end raises the final charge.
     *
     * @param array<string, mixed> $params
     */
    private function change(array $params, string $desired): string
    {
        $addonId = self::addonId($params);
        if ($addonId === null) {
            return self::NOT_AN_ADDON;
        }
        try {
            $addon = $this->whmcs->addon($addonId);
        } catch (\Throwable $e) {
            return self::mask(sprintf('Add-on %d could not be read in WHMCS: %s', $addonId, $e->getMessage()), $params);
        }
        if ($addon === null) {
            return sprintf('Add-on %d does not exist in WHMCS', $addonId);
        }
        try {
            $binding = $this->whmcs->binding($addonId);
        } catch (\Throwable $e) {
            return self::mask(sprintf('The domain of add-on %d could not be read: %s', $addonId, $e->getMessage()), $params);
        }
        // The scope guard (D8) keeps the module from acting for a client
        // outside it, but never from following WHMCS's status for an addon
        // the module has bound (created while its client was in scope): an
        // error here would leave an overdue addon archiving and a
        // termination with no end and no final charge (D4).
        $outside = $binding !== null && $binding->state !== BindingRow::RELEASED ? null : $this->outsideScope($addon);
        try {
            $intent = $this->intents->record($addonId, $desired, IntentStore::REASON_STATUS);
        } catch (\Throwable $e) {
            return self::mask(sprintf('The desired state of add-on %d could not be recorded: %s', $addonId, $e->getMessage()), $params);
        }

        if ($outside !== null) {
            // Never bound by this module, so nothing in Plesk is its to
            // change: the state is recorded as holding, nothing is sent,
            // and the setting is listed.
            $this->record(self::GROUP_SETTINGS, self::KIND_OUT_OF_SCOPE, sprintf(
                'Add-on %d of client %d was set %s in WHMCS and archives no domain, so nothing was sent to Plesk: %s',
                $addonId,
                $addon->clientId,
                self::PAST[$desired],
                $outside
            ), $addonId);
            try {
                $this->confirm($intent, null, $addonId, sprintf('outside the scope guard and archives no domain, so nothing is %s in Plesk', self::PAST[$desired]));
            } catch (\Throwable $e) {
                // The state is recorded, which is all WHMCS's status needs
                // (D4); the open intent is listed and the cron confirms it.
                $this->record(self::GROUP_INTENTS, self::KIND_NOT_CONFIRMED, sprintf(
                    'The state %s of add-on %d is recorded, but its confirmation could not be: %s',
                    $desired,
                    $addonId,
                    self::mask($e->getMessage(), $params)
                ), $addonId);
            }

            return self::SUCCESS;
        }

        $this->applyTo($addonId, $intent, $params, ServiceProperties::of($params['model'] ?? null));
        if ($desired === IntentStore::ENDED) {
            $this->settleFinal($addonId, $intent->end());
        }
        if ($desired === IntentStore::ON) {
            $this->liveAgain($addonId);
        }

        return self::SUCCESS;
    }

    /**
     * The server a call for a binding goes to: the binding's own. WHMCS's
     * server parameters are used when they are that server's, so the key
     * WHMCS passed needs no decryption; a call WHMCS makes with another
     * server (the service moved to another Plesk server) is listed.
     *
     * @param array<string, mixed> $params
     */
    private function serverFor(BindingRow $binding, array $params): ResolvedServer
    {
        if ($params !== []) {
            try {
                $resolved = $this->servers->forAddonCall($params);
                if ($resolved->serverId === $binding->serverId) {
                    return $resolved;
                }
                $this->record(Binding::GROUP_DOMAINS, self::KIND_SERVER, sprintf(
                    '%s of add-on %d is bound on Relical server %d, but WHMCS calls the add-on with server %d: '
                    . 'the call went to server %d',
                    $binding->domainName,
                    $binding->addonId,
                    $binding->serverId,
                    $resolved->serverId,
                    $binding->serverId
                ), $binding->addonId);
            } catch (ServerResolutionException) {
                // The binding's own record is read below.
            }
        }

        return $this->servers->forServer($binding->serverId);
    }

    private function confirm(IntentRow $intent, ?string $requestId, int $addonId, string $what, ?string $domain = null): bool
    {
        $this->intents->confirm($intent, $requestId);
        $this->log($addonId, $domain, $what);

        return true;
    }

    private function notApplied(int $addonId, IntentRow $intent, string $why): void
    {
        try {
            $this->intents->failed($intent, $why);
        } catch (\Throwable $e) {
            $why .= '; the attempt could not be recorded either: ' . $e->getMessage();
        }
        $this->record(self::GROUP_INTENTS, self::KIND_NOT_APPLIED, sprintf(
            'Plesk has not confirmed the state %s of add-on %d: %s. It is sent again by the cron.',
            $intent->desired,
            $addonId,
            $why
        ), $addonId);
        $this->log($addonId, null, sprintf('the state %s is recorded and is sent to Plesk again by the cron: %s', $intent->desired, $why));
    }

    /**
     * The addon is live again once WHMCS's call returns: the end kept for
     * it no longer stands. A failure is listed; the daily run forgets the
     * end once it sees the addon live.
     */
    private function liveAgain(int $addonId): void
    {
        try {
            $this->finals->liveAgain($addonId, false);
        } catch (\Throwable $e) {
            $this->record(self::GROUP_STORAGE, self::KIND_END_NOT_CLEARED, sprintf(
                'Add-on %d is live again, but the end kept for its final storage charge could not be cleared: %s; the daily run clears it once it sees the add-on live',
                $addonId,
                $e->getMessage()
            ), $addonId);
        }
    }

    private function settleFinal(int $addonId, \DateTimeImmutable $endedAt): void
    {
        try {
            $this->finals->settle($addonId, $endedAt);
        } catch (\Throwable $e) {
            $this->record(self::GROUP_STORAGE, self::KIND_FINAL, sprintf(
                'The final storage charge of add-on %d could not be recorded: %s; the daily status sweep raises it again',
                $addonId,
                $e->getMessage()
            ), $addonId);
        }
    }

    // ---- helpers ---------------------------------------------------------

    /**
     * Why the scope guard (D8) keeps the module from acting for the addon's
     * client, or null when it may act.
     */
    private function outsideScope(AddonRow $addon): ?string
    {
        if (!$this->settings->scopeValid()) {
            return sprintf(
                '%s acts for no client until its setting Only these clients is corrected: %s',
                Module::DISPLAY_NAME,
                $this->settings->problems()['scope_client_ids'] ?? 'it cannot be read'
            );
        }

        return $this->settings->inScope($addon->clientId) ? null : self::OUT_OF_SCOPE;
    }

    /**
     * The addon a module call is for; null for a call that carries none (a
     * product's call).
     *
     * @param array<string, mixed> $params
     */
    private static function addonId(array $params): ?int
    {
        $id = $params['addonId'] ?? null;
        if (is_int($id)) {
            return $id > 0 ? $id : null;
        }
        if (is_string($id) && preg_match('/^[1-9][0-9]{0,9}$/D', $id) === 1) {
            return (int) $id;
        }

        return null;
    }

    /**
     * $message with the server key WHMCS passed replaced by ***.
     *
     * @param array<string, mixed> $params
     */
    private static function mask(string $message, array $params): string
    {
        $key = $params['serverpassword'] ?? null;

        return is_string($key) && $key !== '' ? str_replace($key, '***', $message) : $message;
    }

    private function record(int $group, string $kind, string $detail, int $addonId): void
    {
        try {
            $this->differences->record($group, $kind, $detail, $addonId);
        } catch (\Throwable $e) {
            $this->activity(sprintf('%s: a difference could not be recorded (%s): %s', Module::DISPLAY_NAME, $detail, $e->getMessage()));
        }
    }

    private function log(int $addonId, ?string $domain, string $what): void
    {
        $this->activity($domain === null
            ? sprintf('%s: add-on %d: %s', Module::DISPLAY_NAME, $addonId, $what)
            : sprintf('%s: add-on %d, %s: %s', Module::DISPLAY_NAME, $addonId, $domain, $what));
    }

    private function activity(string $message): void
    {
        try {
            ($this->activity)($message);
        } catch (\Throwable) {
            // The activity log is a record, never a reason to fail a call.
        }
    }
}
