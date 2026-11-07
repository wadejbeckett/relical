<?php

// SPDX-License-Identifier: GPL-3.0-or-later

declare(strict_types=1);

namespace WHMCS\Module\Server\Relical\Reconcile;

use Illuminate\Database\Connection;
use WHMCS\Module\Server\Relical\Api\ControlClient;
use WHMCS\Module\Server\Relical\Api\Exception\ApiException;
use WHMCS\Module\Server\Relical\Api\Exception\ControlRefusedException;
use WHMCS\Module\Server\Relical\Api\Result\Usage;
use WHMCS\Module\Server\Relical\Api\Result\UsageArchive;
use WHMCS\Module\Server\Relical\Api\Target;
use WHMCS\Module\Server\Relical\Billing\Blocks;
use WHMCS\Module\Server\Relical\Billing\Charge;
use WHMCS\Module\Server\Relical\Billing\ChargeLedger;
use WHMCS\Module\Server\Relical\Billing\Cycle;
use WHMCS\Module\Server\Relical\Billing\Day;
use WHMCS\Module\Server\Relical\Billing\ItemTracker;
use WHMCS\Module\Server\Relical\Billing\Money;
use WHMCS\Module\Server\Relical\Billing\ReadingStore;
use WHMCS\Module\Server\Relical\Billing\Recovery;
use WHMCS\Module\Server\Relical\Billing\TermsRow;
use WHMCS\Module\Server\Relical\Billing\TermsStore;
use WHMCS\Module\Server\Relical\Binding\Binding;
use WHMCS\Module\Server\Relical\Binding\DomainLostException;
use WHMCS\Module\Server\Relical\Lifecycle\Actions;
use WHMCS\Module\Server\Relical\Lifecycle\IntentStore;
use WHMCS\Module\Server\Relical\Lifecycle\OverdueFallback;
use WHMCS\Module\Server\Relical\Support\AdminMail;
use WHMCS\Module\Server\Relical\Support\DifferenceTable;
use WHMCS\Module\Server\Relical\Support\Factory;
use WHMCS\Module\Server\Relical\Support\Module;
use WHMCS\Module\Server\Relical\Support\ResolvedServer;
use WHMCS\Module\Server\Relical\Support\ServerResolutionException;
use WHMCS\Module\Server\Relical\Support\ServerResolver;
use WHMCS\Module\Server\Relical\Support\Settings;
use WHMCS\Module\Server\Relical\Text\AdminText;
use WHMCS\Module\Server\Relical\Whmcs\AddonRow;
use WHMCS\Module\Server\Relical\Whmcs\BindingRow;
use WHMCS\Module\Server\Relical\Whmcs\CapsuleRepository;
use WHMCS\Module\Server\Relical\Whmcs\CurrencyRow;
use WHMCS\Module\Server\Relical\Whmcs\InvoiceItemRow;
use WHMCS\Module\Server\Relical\Whmcs\Repository;
use WHMCS\Module\Server\Relical\Whmcs\ServerRow;

/**
 * The daily reconciliation (plan D4, DailyCronJob): compares every Relical
 * addon in scope with Relical for Plesk and every archived domain with
 * WHMCS, keeps the differences in mod_relical_differences in the fourteen
 * groups of D4, each with the amount at stake in the client's currency
 * where there is one, and mails them once a day when there are any.
 *
 * - The terms are synced first (TermsStore::sync('cron')), so a settings
 *   change not yet frozen prices what is compared.
 * - One usage call per Relical server record (every enabled record, and
 *   any record a live binding names), through its circuit breaker; a
 *   server that cannot be read is listed and its domains are not compared.
 *   archive-get is called only for an Active addon whose domain the usage
 *   document neither lists nor holds: the core may simply not have run
 *   since the archive was switched on.
 * - The usage entries are matched to the bindings by GUID (Binding::
 *   matchUsage): renames and id changes are followed, moves and a GUID on
 *   another server listed.
 * - What it repairs is what D4 allows and nothing else: where Plesk's API
 *   flags do not match WHMCS's status, no intent is open and the binding
 *   is live, the intent that matches the status is recorded again, with
 *   the reason (and overdue invoice) of the confirmed intent when it holds
 *   that state, so the converger re-sends the flags (idempotent by state)
 *   and a suspension the overdue fallback made is still lifted when its
 *   invoice is paid. The Plesk administrator's switch is never fought.
 *   The 13-month re-check of confirmed charges, the catch-up and the final
 *   charges are the daily catch-up's (Billing\CatchUp), which runs before
 *   this; what it raised today is listed here.
 * - The scope guard: only addons and invoices of the listed clients are
 *   compared; an archived domain without an addon is listed only when it
 *   belongs to a listed client (by its last binding, else by the hosting
 *   service of its subscription's name).
 *
 * Its own kinds (Difference::OWN_KINDS) are found afresh every day: a row
 * of those kinds not found again is resolved, except a row of an event
 * kind (Difference::EVENT_KINDS), which stays until it has been mailed
 * once. The rows other parts of the module recorded (readings, hook
 * errors, re-bills, voids) are mailed once, in the next daily mail after
 * they were recorded; a row mailed on an
 * earlier day is resolved, since what is still wrong is recorded again.
 * The mail lists every unresolved row not yet mailed, in the order of D4,
 * the largest amount first within a group; at most one mail a day.
 */
final class Reconciler
{
    /** An intent open longer than this is listed (group 10). */
    public const INTENT_MINUTES = 60;

    /**
     * The days group 5 counts against when WHMCS's Termination Days is not
     * a number of days (termination off and its days never set).
     */
    public const DEFAULT_TERMINATION_DAYS = 90;

    /** Invoices dated within these days are read for discount lines (group 4). */
    public const DISCOUNT_DAYS = 31;

    /**
     * Agency Discount's addon module and the settings that say which lines
     * it discounts (plan D3.6; its Config): the addons, the products and
     * the product groups it counts, and whether it also counts a hosting
     * line a promotion lowered.
     */
    public const AGENCY_MODULE = 'agencydiscount';
    public const AGENCY_ADDONS = 'addons';
    public const AGENCY_PRODUCTS = 'products';
    public const AGENCY_GROUPS = 'product_groups';
    public const AGENCY_STACK = 'stack_with_promotions';

    /** The type of the lines Agency Discount adds (its InvoiceDiscounter::ITEM_TYPE). */
    public const AGENCY_TYPE = 'AgencyDiscount';

    /** The type of the Monero discount line XMRDirect adds (its Discount::ITEM_TYPE). */
    public const XMR_TYPE = 'XmrDirectDiscount';

    /** The addon statuses for which an archive is billed or about to be. */
    private const LIVE_STATUSES = ['Active', 'Suspended', 'Pending'];

    private const ENDED_STATUSES = ['Terminated', 'Cancelled', 'Fraud', 'Completed'];

    private const TABLE = 'mod_relical_differences';

    private const TIME = 'Y-m-d H:i:s';

    /** @var \Closure(): \DateTimeImmutable */
    private readonly \Closure $clock;

    /** @var \Closure(string, string, string): bool */
    private readonly \Closure $mail;

    /** @var array<int, ?Usage> server record id => its usage this run, null when it could not be read */
    private array $usage = [];

    /** @var array<int, ResolvedServer> */
    private array $resolved = [];

    /** @var list<Difference> */
    private array $found = [];

    /** @var array{addons: list<int>, products: list<int>, groups: list<int>, stack: bool}|null Agency Discount's settings, read once a run */
    private ?array $agency = null;

    /** @var array<int, ?int> product id => its group, read once a run */
    private array $productGroups = [];

    /** Whether this run listed that Termination Days is not set. */
    private bool $terminationDaysListed = false;

    /**
     * @param (\Closure(): \DateTimeImmutable)|null $clock Factory::now() when null
     * @param (\Closure(string, string, string): bool)|null $mail sends (alert type, subject, text); AdminMail by default
     */
    public function __construct(
        private readonly Connection $db,
        private readonly Repository $whmcs,
        private readonly TermsStore $terms,
        private readonly IntentStore $intents,
        private readonly ReadingStore $readings,
        private readonly ChargeLedger $ledger,
        private readonly Binding $binding,
        private readonly ServerResolver $servers,
        private readonly \DateTimeZone $zone,
        ?\Closure $clock = null,
        ?\Closure $mail = null,
    ) {
        $this->clock = $clock ?? static fn (): \DateTimeImmutable => Factory::now();
        $this->mail = $mail ?? static fn (string $type, string $subject, string $text): bool => (new AdminMail($type))->send($subject, $text);
    }

    /** The reconciliation on WHMCS's own database, API, settings, time zone and clock. */
    public static function fromWhmcs(): self
    {
        $db = \WHMCS\Database\Capsule::connection();
        if (!$db instanceof Connection) {
            throw new \LogicException('WHMCS gave no database connection');
        }
        $zone = Day::installationZone();
        $clock = static fn (): \DateTimeImmutable => Factory::now();
        $whmcs = new CapsuleRepository($db, $clock);

        return new self(
            $db,
            $whmcs,
            new TermsStore($db, $whmcs, $clock),
            new IntentStore($db, $clock),
            new ReadingStore($db, $zone),
            new ChargeLedger($db, $zone, $clock),
            new Binding($whmcs, new DifferenceTable(static fn (): Connection => $db, $zone)),
            new ServerResolver($whmcs, Settings::load($whmcs)->tlsPins()),
            $zone,
            $clock,
        );
    }

    /**
     * The day's reconciliation: finds, keeps and mails the differences.
     *
     * @return array{found: list<Difference>, mailed: int} what was found, and how many rows the mail carried
     */
    public function run(): array
    {
        $now = ($this->clock)();
        $today = Day::of($now, $this->zone);
        $this->usage = [];
        $this->resolved = [];
        $this->found = [];
        $this->agency = null;
        $this->productGroups = [];
        $this->terminationDaysListed = false;

        // A settings change not yet frozen takes effect before anything is
        // priced or compared (W4).
        $terms = $this->terms->sync('cron');
        $settings = Settings::load($this->whmcs);

        $this->step('the settings', fn () => $this->settings($settings));
        if ($settings->scopeValid()) {
            $this->compare($settings, $terms, $now, $today);
        }
        $found = $this->found;
        $this->store($found, $now, $today);

        return ['found' => $found, 'mailed' => $this->mail($settings, $now, $today)];
    }

    // ---- what is compared ------------------------------------------

    private function settings(Settings $settings): void
    {
        if ($settings->billingPaused()) {
            $this->add(new Difference(Difference::GROUP_SETTINGS, Difference::KIND_BILLING_PAUSED, AdminText::paused()));
        }
        foreach ($settings->problems() as $problem) {
            $this->add(new Difference(Difference::GROUP_SETTINGS, Difference::KIND_SETTING, AdminText::setting($problem)));
        }
        foreach ($this->terms->currencyProblems($settings) as $problem) {
            $this->add(new Difference(Difference::GROUP_SETTINGS, Difference::KIND_CURRENCY, AdminText::setting($problem)));
        }
    }

    private function compare(Settings $settings, TermsRow $terms, \DateTimeImmutable $now, string $today): void
    {
        $addons = [];
        foreach ($this->whmcs->relicalAddons($settings->scopeClientIds()) as $addon) {
            if ($settings->inScope($addon->clientId)) {
                $addons[$addon->id] = $addon;
            }
        }

        // One usage call per server: every enabled record, and any record a
        // live binding in scope names.
        $serverIds = [];
        foreach ($this->whmcs->relicalServers() as $server) {
            if (!$server->disabled) {
                $serverIds[$server->id] = true;
            }
        }
        $live = [];
        foreach ($this->whmcs->liveBindings() as $row) {
            if ($settings->inScope($row->clientId)) {
                $live[] = $row;
                $serverIds[$row->serverId] = true;
            }
        }
        ksort($serverIds);
        foreach (array_keys($serverIds) as $serverId) {
            $this->usage[$serverId] = $this->readUsage($serverId, $settings);
        }
        foreach ($this->usage as $serverId => $usage) {
            if ($usage !== null) {
                $this->step('the matching of server record ' . $serverId, fn () => $this->binding->matchUsage($usage, $serverId, $live));
            }
        }

        $this->step('the archived domains', fn () => $this->unbilled($settings, $terms));
        foreach ($addons as $addon) {
            $this->step('add-on ' . $addon->id, fn () => $this->addon($addon, $settings, $terms, $now, $today));
        }
        $this->step('the discount lines', fn () => $this->discounts($addons, $today));
        $this->step('the storage rows still being added', fn () => $this->stillAdding($settings, $now));
        $this->step('the intents', fn () => $this->intents($settings, $now));
        $this->step('the recovery fees', fn () => $this->recoveries($settings, $now));
    }

    /**
     * Group 6, the recovery fees of clients in scope:
     * - one still asked (neither paid nor void) whose archive is past the
     *   purge date Plesk gave when it was raised, or that Plesk, read in
     *   this run, no longer holds: the client would pay for an archive that
     *   may be gone, so the administrator cancels the fee's line before it
     *   is paid;
     * - one paid, neither used nor credited, whose named add-on is no
     *   longer Pending (created without it, or ended) or whose archive
     *   Plesk no longer holds: the client paid for nothing yet, so the
     *   administrator credits it or has it used;
     * - one void whose line an Unpaid invoice asks for again: the client
     *   may pay it beside another fee of the archive.
     */
    private function recoveries(Settings $settings, \DateTimeImmutable $now): void
    {
        $this->paidUnusedRecoveries($settings);
        $this->voidRecoveriesAskedAgain($settings);
        foreach ($this->whmcs->unpaidRecoveries() as $recovery) {
            if (!$settings->inScope($recovery->clientId)) {
                continue;
            }
            $why = null;
            if ($recovery->purgeDue !== null && new \DateTimeImmutable($recovery->purgeDue, $this->zone) <= $now) {
                $why = sprintf('its archive %s was due to be purged on %s, so Plesk may purge it at any time', $recovery->archiveId, $recovery->purgeDue);
            } elseif ($recovery->serverId !== null && ($usage = $this->usage[$recovery->serverId] ?? null) !== null) {
                $held = false;
                foreach ($usage->heldArchives as $archive) {
                    $held = $held || $archive->archiveId === $recovery->archiveId;
                }
                if (!$held) {
                    $why = sprintf('Plesk on server record #%d no longer holds its archive %s', $recovery->serverId, $recovery->archiveId);
                }
            }
            if ($why === null) {
                continue;
            }
            $this->add(new Difference(
                Difference::GROUP_CLIENT_WRONGED,
                Difference::KIND_RECOVERY_ARCHIVE_GONE,
                sprintf(
                    'Recovery fee #%d for %s is still asked of client #%d%s, but %s: cancel its invoice line (or set its billable item not to be invoiced) unless the archive can still be resumed',
                    $recovery->id,
                    $recovery->domainName,
                    $recovery->clientId,
                    $recovery->billableId === null ? '' : ' (billable item #' . $recovery->billableId . ')',
                    $why
                ),
                null,
                $recovery->domainGuid,
                $recovery->amountCents,
                $recovery->currencyCode,
            ));
        }
    }

    private function paidUnusedRecoveries(Settings $settings): void
    {
        foreach ($this->whmcs->paidUnusedRecoveries() as $recovery) {
            if (!$settings->inScope($recovery->clientId)) {
                continue;
            }
            $why = [];
            if ($recovery->pendingAddonId !== null) {
                $addon = $this->whmcs->addon($recovery->pendingAddonId);
                if ($addon === null) {
                    $why[] = sprintf('add-on %d no longer exists', $recovery->pendingAddonId);
                } elseif ($addon->status !== 'Pending') {
                    $why[] = sprintf('add-on %d is %s, no longer Pending', $addon->id, $addon->status);
                }
            }
            if ($recovery->serverId !== null && ($usage = $this->usage[$recovery->serverId] ?? null) !== null) {
                $held = false;
                foreach ($usage->heldArchives as $archive) {
                    $held = $held || $archive->archiveId === $recovery->archiveId;
                }
                if (!$held) {
                    $why[] = sprintf('Plesk on server record #%d no longer holds its archive %s', $recovery->serverId, $recovery->archiveId);
                }
            }
            if ($why === []) {
                continue;
            }
            $this->add(new Difference(
                Difference::GROUP_CLIENT_WRONGED,
                Difference::KIND_RECOVERY_PAID_UNUSED,
                sprintf(
                    'Recovery fee #%d for %s was paid by client #%d%s and has resumed nothing: %s. Credit the client the fee and press "%s" on it under the Held archives tab, unless the archive can still be resumed with it',
                    $recovery->id,
                    $recovery->domainName,
                    $recovery->clientId,
                    $recovery->invoiceId === null ? '' : ' on invoice #' . $recovery->invoiceId,
                    implode(', and ', $why),
                    Recovery::CREDIT
                ),
                $recovery->pendingAddonId,
                $recovery->domainGuid,
                $recovery->amountCents,
                $recovery->currencyCode,
            ));
        }
    }

    private function voidRecoveriesAskedAgain(Settings $settings): void
    {
        foreach ($this->whmcs->voidBilledRecoveries() as $recovery) {
            if (!$settings->inScope($recovery->clientId)) {
                continue;
            }
            $invoiceId = Recovery::askedOn($this->whmcs, $recovery);
            if ($invoiceId === null) {
                continue;
            }
            $this->add(new Difference(
                Difference::GROUP_CLIENT_WRONGED,
                Difference::KIND_RECOVERY_ASKED_TWICE,
                Recovery::askedTwice($this->whmcs, $recovery, $invoiceId),
                null,
                $recovery->domainGuid,
                $recovery->amountCents,
                $recovery->currencyCode,
            ));
        }
    }

    private function readUsage(int $serverId, Settings $settings): ?Usage
    {
        $server = null;
        try {
            $server = $this->server($serverId);

            return ControlClient::forServer($server->credentials, $settings->verboseUsageLog())->usage();
        } catch (ApiException | ServerResolutionException $failure) {
            $why = $failure->getMessage();
        } catch (\Throwable $fault) {
            $why = $fault::class . ': ' . $fault->getMessage();
        }
        // The server key never reaches a row or the mail.
        $why = $server !== null ? $server->credentials->mask($why) : $why;
        $this->add(new Difference(Difference::GROUP_READINGS, Difference::KIND_USAGE_UNREAD, AdminText::usageUnread($serverId, $why)));

        return null;
    }

    private function server(int $serverId): ResolvedServer
    {
        return $this->resolved[$serverId] ??= $this->servers->forServer($serverId);
    }

    /**
     * Group 1: every archived domain (active or frozen) that no live addon
     * bills, whatever its destination, with the base price and, on the
     * provider's storage, its blocks at today's terms.
     */
    private function unbilled(Settings $settings, TermsRow $terms): void
    {
        $default = null;
        foreach ($this->whmcs->currencies() as $currency) {
            if ($currency->isDefault) {
                $default = $currency;
            }
        }
        foreach ($this->usage as $usage) {
            if ($usage === null) {
                continue;
            }
            foreach ($usage->domains as $entry) {
                if ($entry->state !== 'active' && $entry->state !== 'frozen') {
                    continue;
                }
                $guid = $entry->domain->guid;
                $holder = BindingRow::isGuid($guid) ? $this->whmcs->guidHolder($guid) : null;
                $holderAddon = $holder === null ? null : $this->whmcs->addon($holder);
                if ($holderAddon !== null && in_array($holderAddon->status, self::LIVE_STATUSES, true)) {
                    continue;
                }
                $last = $holder !== null ? $this->whmcs->binding($holder) : ($this->whmcs->bindingsForGuid($guid)[0] ?? null);
                $lastAddon = $last === null ? null : $this->whmcs->addon($last->addonId);
                $clientId = $last !== null ? $last->clientId : $this->clientOfSubscription($entry->subscription->name);
                if ($settings->scopeClientIds() !== [] && ($clientId === null || !$settings->inScope($clientId))) {
                    continue;
                }
                $currency = ($clientId === null ? null : $this->whmcs->clientCurrency($clientId)) ?? $default;

                $productId = $settings->archiveAddonId() ?? $lastAddon->addonProductId ?? $this->soleArchivingProduct();
                $base = $currency === null || $productId === null ? null : $this->whmcs->addonPriceCents($productId, $currency->id, 'Monthly');
                $onProvider = $entry->destinationOwner === Blocks::OWNER_PROVIDER;
                $bytes = $this->billedBytes($entry, $settings);
                $storage = 0;
                if ($onProvider) {
                    $blockCents = $currency === null ? null : $terms->blockCents($currency->code);
                    $storage = $blockCents === null
                        ? null
                        : Money::times($blockCents, Blocks::billable($bytes, $terms->blockBytes, $terms->floorBlocks, Blocks::OWNER_PROVIDER));
                }

                $why = [];
                $overridden = in_array('admin', $entry->enabledBy, true)
                    && $last !== null
                    && ($lastAddon === null || in_array($lastAddon->status, self::ENDED_STATUSES, true));
                if ($overridden) {
                    $why[] = AdminText::overriddenAfterEnd($last->addonId, $lastAddon === null ? 'deleted' : $lastAddon->status);
                }
                if ($currency !== null && $productId === null) {
                    $why[] = AdminText::noArchiveAddon();
                } elseif ($currency !== null && $base === null) {
                    $why[] = AdminText::noBasePrice($currency->code);
                }
                // Without the add-on's price only storage is counted, and
                // only when there is storage: an unbilled archive is never
                // shown as costing nothing.
                $amount = null;
                if ($currency !== null && $base !== null) {
                    $amount = Money::sum([$base, $storage ?? 0]);
                } elseif ($currency !== null && $productId !== null && $storage !== null && $storage > 0) {
                    $amount = $storage;
                }

                $this->add(new Difference(
                    Difference::GROUP_UNBILLED,
                    $overridden ? Difference::KIND_UNBILLED_OVERRIDDEN : Difference::KIND_UNBILLED,
                    AdminText::unbilled(
                        $entry->domain->name,
                        $onProvider,
                        $bytes,
                        $amount === null || $currency === null ? null : AdminText::money($amount, $currency->code, $currency),
                        $why === [] ? null : implode('; ', $why)
                    ),
                    $last?->addonId,
                    $guid,
                    $amount,
                    $amount === null ? null : $currency?->code,
                ));
            }
        }
    }

    /** One addon in scope: groups 2 to 8 and 11. */
    private function addon(AddonRow $addon, Settings $settings, TermsRow $terms, \DateTimeImmutable $now, string $today): void
    {
        $binding = $this->whmcs->binding($addon->id);
        $domain = $binding !== null ? $binding->domainName : $this->serviceDomain($addon);
        $currency = $this->whmcs->clientCurrency($addon->clientId);
        $live = in_array($addon->status, self::LIVE_STATUSES, true);

        if ($addon->status === 'Pending') {
            $this->paidPending($addon, $binding, $domain, $currency, $settings, $now);
        }
        if ($live) {
            $this->refused($addon);
        }
        if ($addon->status === 'Active' || $addon->status === 'Suspended') {
            $this->recurring($addon, $domain, $currency);
        }
        if ($addon->status === 'Suspended') {
            $this->overdue($addon, $domain, $currency, $terms, $today);
        }
        if ($binding !== null) {
            $this->state($addon, $binding, $currency);
            if ($binding->live()) {
                $this->serverDiffers($addon, $binding);
            }
        }
        $this->caughtUp($addon, $domain, $currency, $today);
    }

    /** Group 2: paid, and Pending longer than pending_alert_hours. */
    private function paidPending(AddonRow $addon, ?BindingRow $binding, string $domain, ?CurrencyRow $currency, Settings $settings, \DateTimeImmutable $now): void
    {
        $paidAt = null;
        $lines = array_values(array_filter($this->whmcs->addonInvoiceItems($addon->id), static fn ($line): bool => !$line->cancelled));
        foreach ($this->whmcs->invoices(array_map(static fn ($line): int => $line->invoiceId, $lines)) as $invoice) {
            if ($invoice->status !== 'Paid' || $invoice->datePaid === null) {
                continue;
            }
            $at = new \DateTimeImmutable($invoice->datePaid, $this->zone);
            $paidAt = $paidAt === null || $at < $paidAt ? $at : $paidAt;
        }
        if ($paidAt === null) {
            return;
        }
        $seconds = $now->getTimestamp() - $paidAt->getTimestamp();
        if ($seconds <= $settings->pendingAlertHours() * 3600) {
            return;
        }
        $code = $currency?->code;
        $this->add(new Difference(
            Difference::GROUP_PAID_NOT_RUNNING,
            Difference::KIND_PENDING_PAID,
            AdminText::paidPending(
                $addon->id,
                $domain,
                intdiv($seconds, 3600),
                $this->pendingReason($addon, $binding),
                $code === null ? Money::format($addon->recurringCents) : AdminText::money($addon->recurringCents, $code, $currency),
                $addon->billingCycle
            ),
            $addon->id,
            $binding?->domainGuid,
            $code === null ? null : $addon->recurringCents,
            $code,
        ));
    }

    private function pendingReason(AddonRow $addon, ?BindingRow $binding): string
    {
        return self::pendingReasonOf($this->db, $addon->id, $binding);
    }

    /**
     * Why an addon is still Pending: what its last create or the converger
     * recorded, else what its binding shows. The module page (plan D6,
     * Pending) gives the same reason as the reconciliation's group 2.
     */
    public static function pendingReasonOf(Connection $db, int $addonId, ?BindingRow $binding): string
    {
        $row = $db->table(self::TABLE)
            ->where('addon_id', $addonId)
            ->where('group', Difference::GROUP_PAID_NOT_RUNNING)
            ->whereIn('kind', [Actions::KIND_CREATE_FAILED, Actions::KIND_CREATE_AWAITED])
            ->orderByDesc('id')
            ->value('detail');
        if (is_string($row) && $row !== '') {
            return $row;
        }
        if ($binding === null || !$binding->live()) {
            return 'no domain is chosen for it yet';
        }
        if ($binding->state === BindingRow::CHOSEN) {
            return sprintf('%s is chosen and waits for its create', $binding->domainName);
        }

        return 'its create has not switched archiving on';
    }

    /** Group 11: a quantity above one, or a cycle without a recurring period. */
    private function refused(AddonRow $addon): void
    {
        if ($addon->qty > 1) {
            $this->add(new Difference(Difference::GROUP_SETTINGS, Difference::KIND_ADDON_REFUSED, AdminText::quantity($addon->id, $addon->qty), $addon->id));
        }
        try {
            Cycle::months($addon->billingCycle);
        } catch (\InvalidArgumentException) {
            $this->add(new Difference(Difference::GROUP_SETTINGS, Difference::KIND_ADDON_REFUSED, AdminText::refusedCycle($addon->id, $addon->billingCycle), $addon->id));
        }
    }

    /** Group 4: the recurring amount differs from the addon's price in the client's currency. */
    private function recurring(AddonRow $addon, string $domain, ?CurrencyRow $currency): void
    {
        if ($currency === null) {
            return;
        }
        try {
            Cycle::months($addon->billingCycle);
            $price = $this->whmcs->addonPriceCents($addon->addonProductId, $currency->id, $addon->billingCycle);
        } catch (\InvalidArgumentException) {
            return;
        }
        if ($price === null || $price === $addon->recurringCents) {
            return;
        }
        $gap = abs($price - $addon->recurringCents);
        $recurring = AdminText::money($addon->recurringCents, $currency->code, $currency);
        $priced = AdminText::money($price, $currency->code, $currency);
        $gapText = AdminText::money($gap, $currency->code, $currency);
        $this->add(new Difference(
            Difference::GROUP_BELOW_PRICE,
            Difference::KIND_RECURRING_DIFFERS,
            $addon->recurringCents < $price
                ? AdminText::recurringBelow($addon->id, $domain, $recurring, $priced, $gapText, $addon->billingCycle)
                : AdminText::recurringAbove($addon->id, $domain, $recurring, $priced, $gapText, $addon->billingCycle),
            $addon->id,
            null,
            $gap,
            $currency->code,
        ));
    }

    /**
     * Group 4 (D3.6): the negative lines on a recent invoice that sit beside
     * a Relical line (the line of an Active or Suspended archiving addon, or
     * the module's own storage line of one), each in a row of its own,
     * under its own type:
     *
     * - a promotion line of the addon itself (type Promo..., relid the
     *   addon; not PromoHosting or PromoDomain): the whole line;
     * - Agency Discount's lines (type AgencyDiscount), once per invoice,
     *   when its settings list the archiving addon: its discount is a
     *   percentage of the lines it counts (the Hosting lines of the products
     *   and product groups it lists, without a promoted one unless it
     *   stacks with promotions, and the Addon lines of the addons it lists),
     *   so what it takes off the archiving lines is their share of those
     *   lines, rounded to the nearest cent;
     * - the Monero discount (type XmrDirectDiscount), once per invoice: a
     *   percentage of every line but its own and the domain lines, so what
     *   it takes off the Relical lines is their share of those lines. When
     *   XMRDirect's "Discount Domains Too" is on its base also holds the
     *   domains, and the share given is then the larger one, never less;
     * - any other negative line, but those of a hosting service, a domain,
     *   another addon or another addon's promotion: what it takes off the
     *   Relical lines is not known, so the most it can take off them (the
     *   line, at most the Relical lines) is the amount at stake.
     *
     * The mail gives the whole line beside the share.
     *
     * @param array<int, AddonRow> $addons the addons in scope, by id
     */
    private function discounts(array $addons, string $today): void
    {
        $agency = $this->agencySettings();
        $since = Day::addDays($today, -self::DISCOUNT_DAYS);
        $live = [];
        $invoiceIds = [];
        foreach ($addons as $addon) {
            if ($addon->status !== 'Active' && $addon->status !== 'Suspended') {
                continue;
            }
            $live[$addon->id] = $addon;
            foreach ($this->whmcs->addonInvoiceItems($addon->id) as $line) {
                if (!$line->cancelled) {
                    $invoiceIds[$line->invoiceId] = true;
                }
            }
            foreach ($this->ledger->rows($addon->id) as $row) {
                if ($row->invoiceId !== null) {
                    $invoiceIds[$row->invoiceId] = true;
                } elseif ($row->invoiceItemId !== null) {
                    $item = $this->whmcs->invoiceItem($row->invoiceItemId);
                    if ($item !== null) {
                        $invoiceIds[$item->invoiceId] = true;
                    }
                }
            }
        }
        ksort($invoiceIds);
        foreach ($this->whmcs->invoices(array_keys($invoiceIds)) as $invoice) {
            if ($invoice->status === 'Cancelled' || $invoice->date === null || strcmp(substr($invoice->date, 0, 10), $since) < 0) {
                continue;
            }
            $items = array_values(array_filter($this->whmcs->invoiceItems($invoice->id), static fn ($item): bool => !$item->cancelled));

            // The module's storage lines on the invoice: item id => addon.
            $storageOf = [];
            foreach ($this->ledger->onItems(array_map(static fn ($item): int => $item->id, $items)) as $row) {
                if ($row->invoiceItemId !== null && isset($live[$row->addonId]) && $live[$row->addonId]->clientId === $invoice->clientId) {
                    $storageOf[$row->invoiceItemId] = $row->addonId;
                }
            }
            $archiving = [];
            $storage = [];
            $promoted = [];
            foreach ($items as $item) {
                if ($item->type === 'PromoHosting') {
                    $promoted[$item->relId] = true;
                }
                if ($item->amountCents <= 0) {
                    continue;
                }
                if (isset($storageOf[$item->id])) {
                    $storage[$storageOf[$item->id]] = ($storage[$storageOf[$item->id]] ?? 0) + $item->amountCents;
                    continue;
                }
                $addon = $item->type === 'Addon' ? ($live[$item->relId] ?? null) : null;
                if ($addon !== null && $addon->clientId === $invoice->clientId) {
                    $archiving[$addon->id] = ($archiving[$addon->id] ?? 0) + $item->amountCents;
                }
            }
            $relical = $archiving;
            foreach ($storage as $addonId => $cents) {
                $relical[$addonId] = ($relical[$addonId] ?? 0) + $cents;
            }
            if ($relical === []) {
                continue;
            }
            ksort($relical);
            $relicalCents = array_sum($relical);
            $named = [];
            foreach (array_keys($relical) as $addonId) {
                $named[$addonId] = $this->domainOf($live[$addonId]);
            }
            $single = count($relical) === 1 ? array_key_first($relical) : null;
            $currency = $this->whmcs->clientCurrency($invoice->clientId);
            $code = $currency?->code;

            $agencyBase = 0;
            $xmrBase = 0;
            foreach ($items as $item) {
                if ($item->type !== self::XMR_TYPE && !str_starts_with($item->type, 'Domain')) {
                    $xmrBase += $item->amountCents;
                }
                if ($item->amountCents > 0 && $this->agencyCounts($item, $live, $promoted, $agency)) {
                    $agencyBase += $item->amountCents;
                }
            }

            $agencyOff = 0;
            $xmrOff = 0;
            foreach ($items as $item) {
                if ($item->amountCents >= 0) {
                    continue;
                }
                $off = -$item->amountCents;
                if (self::isAddonPromotion($item->type)) {
                    if (isset($archiving[$item->relId])) {
                        $this->add(new Difference(
                            Difference::GROUP_BELOW_PRICE,
                            Difference::KIND_DISCOUNTED,
                            AdminText::promotionLine($invoice->id, $item->relId, $this->domainOf($live[$item->relId]), $item->type, $this->money($off, $currency)),
                            $item->relId,
                            null,
                            $code === null ? null : $off,
                            $code,
                        ));
                    }
                } elseif ($item->type === self::AGENCY_TYPE) {
                    $agencyOff += $off;
                } elseif ($item->type === self::XMR_TYPE) {
                    $xmrOff += $off;
                } elseif (!self::isBesideOthers($item, $archiving)) {
                    $upTo = min($off, $relicalCents);
                    $this->add(new Difference(
                        Difference::GROUP_BELOW_PRICE,
                        Difference::KIND_DISCOUNTED,
                        AdminText::otherNegativeLine($invoice->id, $item->type, $this->money($off, $currency), $this->money($upTo, $currency), $named, $storage !== [], $archiving !== []),
                        $single,
                        null,
                        $code === null ? null : $upTo,
                        $code,
                    ));
                }
            }

            $covered = array_filter(
                $archiving,
                static fn (int $addonId): bool => in_array($live[$addonId]->addonProductId, $agency['addons'], true),
                ARRAY_FILTER_USE_KEY
            );
            if ($agencyOff > 0 && $covered !== [] && $agencyBase > 0) {
                ksort($covered);
                $share = min($agencyOff, self::share($agencyOff, array_sum($covered), $agencyBase));
                $this->add(new Difference(
                    Difference::GROUP_BELOW_PRICE,
                    Difference::KIND_DISCOUNTED,
                    AdminText::agencyLine($invoice->id, $this->money($agencyOff, $currency), $this->money($share, $currency), array_intersect_key($named, $covered)),
                    count($covered) === 1 ? array_key_first($covered) : null,
                    null,
                    $code === null ? null : $share,
                    $code,
                ));
            }
            if ($xmrOff > 0) {
                $share = $xmrBase > 0 ? min($xmrOff, self::share($xmrOff, $relicalCents, $xmrBase)) : min($xmrOff, $relicalCents);
                $this->add(new Difference(
                    Difference::GROUP_BELOW_PRICE,
                    Difference::KIND_DISCOUNTED,
                    AdminText::moneroLine($invoice->id, $this->money($xmrOff, $currency), $this->money($share, $currency), $named, $storage !== [], $archiving !== []),
                    $single,
                    null,
                    $code === null ? null : $share,
                    $code,
                ));
            }
        }
    }

    /** $whole x $part / $base, rounded half up to the cent; all positive. */
    private static function share(int $whole, int $part, int $base): int
    {
        return intdiv(2 * $whole * $part + $base, 2 * $base);
    }

    /**
     * Whether a negative line belongs to something beside the Relical
     * lines (a hosting service, a domain, another addon, or a promotion of
     * one), so it lowers none of them.
     *
     * @param array<int, int> $archiving the archiving addons' lines on the invoice
     */
    private static function isBesideOthers(InvoiceItemRow $item, array $archiving): bool
    {
        return $item->type === 'Hosting'
            || str_starts_with($item->type, 'Domain')
            || str_starts_with($item->type, 'Promo')
            || ($item->type === 'Addon' && !isset($archiving[$item->relId]));
    }

    /**
     * Whether Agency Discount counts a positive line, as its
     * InvoiceDiscounter does from its settings: a Hosting line of a listed
     * product or product group (not one a promotion lowered, unless it
     * stacks with promotions), or an Addon line of a listed addon.
     *
     * @param array<int, AddonRow> $live
     * @param array<int, true> $promoted the services with a PromoHosting line on the invoice
     * @param array{addons: list<int>, products: list<int>, groups: list<int>, stack: bool} $agency
     */
    private function agencyCounts(InvoiceItemRow $item, array $live, array $promoted, array $agency): bool
    {
        if ($item->type === 'Addon') {
            $addon = $live[$item->relId] ?? $this->whmcs->addon($item->relId);

            return $addon !== null && in_array($addon->addonProductId, $agency['addons'], true);
        }
        if ($item->type !== 'Hosting' || ($agency['products'] === [] && $agency['groups'] === [])) {
            return false;
        }
        if (!$agency['stack'] && isset($promoted[$item->relId])) {
            return false;
        }
        $service = $this->whmcs->service($item->relId);
        if ($service === null) {
            return false;
        }
        if (in_array($service->productId, $agency['products'], true)) {
            return true;
        }
        if ($agency['groups'] === []) {
            return false;
        }
        if (!array_key_exists($service->productId, $this->productGroups)) {
            $this->productGroups[$service->productId] = $this->whmcs->productGroupId($service->productId);
        }
        $group = $this->productGroups[$service->productId];

        return $group !== null && in_array($group, $agency['groups'], true);
    }

    /**
     * Agency Discount's own settings as it reads them: the ids it lists
     * (comma separated; none when not set) and whether it stacks with
     * promotions (on, yes, 1 or true; off otherwise, its default).
     *
     * @return array{addons: list<int>, products: list<int>, groups: list<int>, stack: bool}
     */
    private function agencySettings(): array
    {
        if ($this->agency !== null) {
            return $this->agency;
        }
        $settings = $this->whmcs->addonModuleSettings(self::AGENCY_MODULE);
        $read = static fn (string $key): string => html_entity_decode($settings[$key] ?? '', ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $ids = static function (string $value): array {
            $ids = [];
            foreach (explode(',', $value) as $item) {
                $item = trim($item);
                if (preg_match('/^[1-9][0-9]{0,8}$/D', $item) === 1) {
                    $ids[] = (int) $item;
                }
            }

            return $ids;
        };

        return $this->agency = [
            'addons' => $ids($read(self::AGENCY_ADDONS)),
            'products' => $ids($read(self::AGENCY_PRODUCTS)),
            'groups' => $ids($read(self::AGENCY_GROUPS)),
            'stack' => in_array(strtolower(trim($read(self::AGENCY_STACK))), ['on', 'yes', '1', 'true'], true),
        ];
    }

    /**
     * Group 5: Suspended for longer than Termination Days + 2, counted from
     * the due date of the oldest unpaid invoice carrying its line (the days
     * WHMCS's termination counts), else from its freeze.
     */
    private function overdue(AddonRow $addon, string $domain, ?CurrencyRow $currency, TermsRow $terms, string $today): void
    {
        [$terminationDays, $set] = $this->terminationDays();
        $since = null;
        $lines = array_values(array_filter($this->whmcs->addonInvoiceItems($addon->id), static fn ($line): bool => !$line->cancelled));
        foreach ($this->whmcs->invoices(array_map(static fn ($line): int => $line->invoiceId, $lines)) as $invoice) {
            if (!in_array($invoice->status, ['Unpaid', 'Collections', 'Payment Pending'], true) || $invoice->dueDate === null) {
                continue;
            }
            $due = substr($invoice->dueDate, 0, 10);
            $since = $since === null ? $due : Day::earlier($since, $due);
        }
        if ($since === null) {
            $intent = $this->intents->get($addon->id);
            if ($intent !== null && $intent->desired === IntentStore::FROZEN) {
                $since = Day::of($intent->createdAt, $this->zone);
            }
        }
        if ($since === null || strcmp($since, $today) >= 0) {
            return;
        }
        $days = Day::between($since, $today);
        if ($days <= $terminationDays + 2) {
            return;
        }
        $amount = null;
        $reading = $this->readings->series($addon->id)->valueOn($today);
        $blockCents = $currency === null ? null : $terms->blockCents($currency->code);
        if ($reading !== null && $blockCents !== null) {
            $amount = Money::times($blockCents, $reading->billableBlocks($terms->blockBytes, $terms->floorBlocks));
        }
        $this->add(new Difference(
            Difference::GROUP_OVERDUE,
            Difference::KIND_OVERDUE_NOT_ENDED,
            AdminText::suspendedTooLong(
                $addon->id,
                $domain,
                $days,
                $terminationDays,
                $amount === null || $currency === null ? null : AdminText::money($amount, $currency->code, $currency),
                $set
            ),
            $addon->id,
            null,
            $amount,
            $amount === null ? null : $currency?->code,
        ));
    }

    /**
     * WHMCS's Termination Days, and whether it is set; when it is not a
     * number of days, DEFAULT_TERMINATION_DAYS, and the settings line of
     * group 11 says so (once a run), so a freeze that never becomes an end
     * is still listed.
     *
     * @return array{int, bool}
     */
    private function terminationDays(): array
    {
        $setting = trim((string) $this->whmcs->configuration(OverdueFallback::TERMINATE_DAYS));
        if (preg_match('/^[0-9]{1,4}$/D', $setting) === 1) {
            return [(int) $setting, true];
        }
        if (!$this->terminationDaysListed) {
            $this->terminationDaysListed = true;
            $this->add(new Difference(
                Difference::GROUP_SETTINGS,
                Difference::KIND_SETTING,
                AdminText::terminationDaysUnset(OverdueFallback::TERMINATE_DAYS, $setting, self::DEFAULT_TERMINATION_DAYS)
            ));
        }

        return [self::DEFAULT_TERMINATION_DAYS, false];
    }

    /**
     * Groups 6 and 7: the addon's WHMCS status against its archive in the
     * usage document of its binding's server (not compared when that
     * server could not be read). Where Plesk's API flags do not match the
     * status and no intent is open, the matching intent is recorded again
     * for the converger; the administrator's switch is only reported.
     */
    private function state(AddonRow $addon, BindingRow $binding, ?CurrencyRow $currency): void
    {
        $usage = $this->usage[$binding->serverId] ?? null;
        if ($usage === null || !BindingRow::isGuid($binding->domainGuid)) {
            return;
        }
        $entry = $usage->domainByGuid($binding->domainGuid);
        $archived = $entry !== null && ($entry->state === 'active' || $entry->state === 'frozen');
        $domain = $entry?->domain->name ?? $binding->domainName;

        if ($addon->status === 'Active' && $binding->live()) {
            $off = null;
            if ($entry === null) {
                $off = $usage->heldForGuid($binding->domainGuid) !== [] ? 'held' : $this->checkedState($binding);
            } elseif ($entry->state === 'blocked') {
                $off = 'blocked (two archives carry its binding)';
            } elseif ($entry->state === 'frozen' && in_array('api', $entry->frozenBy, true)) {
                $this->resend($addon->id, IntentStore::ON);
                $this->add(new Difference(
                    Difference::GROUP_CLIENT_WRONGED,
                    Difference::KIND_ACTIVE_FROZEN,
                    AdminText::activeFrozen($addon->id, $domain, $this->money($addon->recurringCents, $currency), $addon->billingCycle),
                    $addon->id,
                    $binding->domainGuid,
                    $currency === null ? null : $addon->recurringCents,
                    $currency?->code,
                ));
            }
            if ($off !== null) {
                $this->add(new Difference(
                    Difference::GROUP_CLIENT_WRONGED,
                    Difference::KIND_ACTIVE_NOT_ARCHIVING,
                    AdminText::activeNotArchiving($addon->id, $domain, $off, $this->money($addon->recurringCents, $currency), $addon->billingCycle),
                    $addon->id,
                    $binding->domainGuid,
                    $currency === null ? null : $addon->recurringCents,
                    $currency?->code,
                ));
            }

            return;
        }

        if ($addon->status === 'Suspended' && $binding->live() && $entry !== null && $archived && !in_array('api', $entry->frozenBy, true)) {
            $resent = $this->resend($addon->id, IntentStore::FROZEN);
            $this->add(new Difference(
                Difference::GROUP_STATE,
                Difference::KIND_SUSPENDED_NOT_FROZEN,
                AdminText::suspendedNotFrozen($addon->id, $domain, $resent),
                $addon->id,
                $binding->domainGuid,
            ));

            return;
        }

        if (in_array($addon->status, self::ENDED_STATUSES, true) && $entry !== null && $archived) {
            $state = $entry->state === 'frozen' ? 'archived (frozen)' : 'archived';
            if (in_array('admin', $entry->enabledBy, true)) {
                $this->add(new Difference(
                    Difference::GROUP_STATE,
                    Difference::KIND_ADMIN_OVERRIDES,
                    AdminText::adminOverrides($addon->id, $domain, $addon->status, $state),
                    $addon->id,
                    $binding->domainGuid,
                ));

                return;
            }
            // Only a live binding's archive is the addon's to end: once the
            // binding has ended, the converger has nothing to send for it.
            $resent = $binding->live() && in_array('api', $entry->enabledBy, true) && $this->resend($addon->id, IntentStore::ENDED);
            $this->add(new Difference(
                Difference::GROUP_STATE,
                Difference::KIND_ENDED_STILL_ON,
                AdminText::endedStillOn($addon->id, $domain, $addon->status, $resent),
                $addon->id,
                $binding->domainGuid,
            ));
        }
    }

    /**
     * The state of an Active addon's archive that the usage document
     * neither lists nor holds, by archive-get through its binding (a
     * rename or move is followed and recorded there): null when it is on
     * (the core has not run since it was switched on).
     */
    private function checkedState(BindingRow $binding): ?string
    {
        $server = null;
        try {
            $server = $this->server($binding->serverId);
            $client = ControlClient::forServer($server->credentials);
            $answer = $this->binding->call(
                $client,
                $binding,
                static fn (Target $target) => $client->archiveGet($target, $binding->addonId)
            );
            if ($answer->status->isHeld()) {
                return 'held';
            }

            return $answer->status->on ? null : 'off';
        } catch (DomainLostException $lost) {
            return $lost->errorCode === ControlRefusedException::MOVED ? 'moved to another Plesk account' : 'not found';
        } catch (\Throwable $fault) {
            $why = $fault::class . ': ' . $fault->getMessage();

            return 'not listed in its usage, and its state could not be read ('
                . ($server !== null ? $server->credentials->mask($why) : $why) . ')';
        }
    }

    /**
     * Records again the intent WHMCS's status asks for, unless one is open
     * (the converger is already sending it). Whether it was recorded.
     *
     * When the confirmed intent already holds that state, it is recorded
     * again with its own reason and overdue invoice: the repair re-sends the
     * flags and nothing else, so a suspension the overdue fallback made
     * stays the fallback's and is lifted when its invoice is paid.
     */
    private function resend(int $addonId, string $desired): bool
    {
        $intent = $this->intents->get($addonId);
        if ($intent !== null && $intent->isOpen()) {
            return false;
        }
        if ($intent !== null && $intent->desired === $desired) {
            $overdue = $desired === IntentStore::FROZEN && $intent->reason === IntentStore::REASON_OVERDUE
                ? $intent->overdueInvoiceId
                : null;
            $this->intents->record($addonId, $desired, $intent->reason, $overdue);

            return true;
        }
        $this->intents->record($addonId, $desired, IntentStore::REASON_STATUS);

        return true;
    }

    /**
     * Group 8: the binding's server is not the Relical server record of
     * the parent service's server (the service was moved to another Plesk
     * server). Only a parent server with exactly one enabled Relical record
     * of its host is compared.
     */
    private function serverDiffers(AddonRow $addon, BindingRow $binding): void
    {
        $service = $this->whmcs->service($binding->serviceId);
        if ($service === null || $service->serverId <= 0) {
            return;
        }
        $parent = $this->whmcs->server($service->serverId);
        $host = $parent === null ? '' : self::hostOf($parent);
        if ($host === '') {
            return;
        }
        $matches = array_values(array_filter(
            $this->whmcs->relicalServers(),
            static fn (ServerRow $server): bool => !$server->disabled && self::hostOf($server) === $host
        ));
        if (count($matches) !== 1 || $matches[0]->id === $binding->serverId) {
            return;
        }
        $this->add(new Difference(
            Difference::GROUP_DOMAINS,
            Difference::KIND_SERVER_DIFFERS,
            AdminText::serverDiffers($addon->id, $binding->domainName, $binding->serverId, $matches[0]->id, $service->id),
            $addon->id,
            $binding->domainGuid,
        ));
    }

    /** Group 3: what today's catch-up raised for the addon. */
    private function caughtUp(AddonRow $addon, string $domain, ?CurrencyRow $currency, string $today): void
    {
        $byGroup = [];
        foreach ($this->ledger->rows($addon->id) as $row) {
            if ($row->kind === Charge::KIND_CATCHUP && $row->state !== Charge::STATE_VOID && str_starts_with($row->createdAt, $today)) {
                $byGroup[$row->lineGroup] = ($byGroup[$row->lineGroup] ?? 0) + $row->amountCents;
            }
        }
        foreach ($byGroup as $cents) {
            $this->add(new Difference(
                Difference::GROUP_NOT_COLLECTED,
                Difference::KIND_CAUGHT_UP,
                AdminText::caughtUp($addon->id, $domain, $this->money($cents, $currency)),
                $addon->id,
                null,
                $currency === null ? null : $cents,
                $currency?->code,
            ));
        }
    }

    /** Group 3: storage rows still `adding` after the resolver's wait. */
    private function stillAdding(Settings $settings, \DateTimeImmutable $now): void
    {
        $before = $now->modify('-' . ItemTracker::RESOLVE_AFTER_MINUTES . ' minutes');
        foreach ($this->ledger->addingBefore($before) as [$group, $addonId]) {
            $addon = $this->whmcs->addon($addonId);
            $clientId = $addon !== null ? $addon->clientId : $this->whmcs->binding($addonId)?->clientId;
            if ($clientId === null || !$settings->inScope($clientId)) {
                continue;
            }
            $rows = array_values(array_filter($this->ledger->group($group), static fn ($row): bool => $row->state === Charge::STATE_ADDING));
            if ($rows === []) {
                continue;
            }
            $currency = $this->whmcs->clientCurrency($clientId);
            $cents = Money::sum(array_map(static fn ($row): int => $row->amountCents, $rows));
            $this->add(new Difference(
                Difference::GROUP_NOT_COLLECTED,
                Difference::KIND_STILL_ADDING,
                AdminText::stillAdding($addonId, (int) $rows[0]->invoiceId, $rows[0]->createdAt, $this->money($cents, $currency)),
                $addonId,
                null,
                $currency === null ? null : $cents,
                $currency?->code,
            ));
        }
    }

    /** Group 10: intents open for more than an hour. */
    private function intents(Settings $settings, \DateTimeImmutable $now): void
    {
        foreach ($this->intents->unconfirmed($now->modify('-' . self::INTENT_MINUTES . ' minutes')) as $intent) {
            $addon = $this->whmcs->addon($intent->addonId);
            $binding = $this->whmcs->binding($intent->addonId);
            $clientId = $addon !== null ? $addon->clientId : $binding?->clientId;
            if ($clientId === null || !$settings->inScope($clientId)) {
                continue;
            }
            $this->add(new Difference(
                Difference::GROUP_INTENTS,
                Difference::KIND_INTENT_OPEN,
                AdminText::intentOpen(
                    $intent->addonId,
                    $binding !== null ? $binding->domainName : ($addon === null ? 'deleted in WHMCS' : $this->serviceDomain($addon)),
                    $intent->desired,
                    $intent->createdAt->setTimezone($this->zone)->format(self::TIME),
                    $intent->lastError
                ),
                $intent->addonId,
            ));
        }
    }

    // ---- keeping and mailing ---------------------------------------

    /**
     * Keeps today's list: a row found again today is kept once; the
     * reconciliation's own rows not found again, and every row mailed on
     * an earlier day, are resolved. A row of an event kind
     * (Difference::EVENT_KINDS) is never resolved before it was mailed: a
     * day whose mail WHMCS refused is mailed the next day.
     *
     * @param list<Difference> $found
     */
    private function store(array $found, \DateTimeImmutable $now, string $today): void
    {
        $at = $now->setTimezone($this->zone)->format(self::TIME);
        $recomputed = array_values(array_diff(Difference::OWN_KINDS, Difference::EVENT_KINDS));
        $this->db->transaction(function () use ($found, $at, $today, $recomputed): void {
            $this->db->table(self::TABLE)
                ->whereNull('resolved_at')
                ->where('day', '<', $today)
                ->where(static function ($q) use ($recomputed): void {
                    $q->whereNotNull('mailed_at')->orWhereIn('kind', $recomputed);
                })
                ->update(['resolved_at' => $at]);

            // The open own rows a row found today may repeat: today's, and
            // the events of earlier days not yet mailed.
            $existing = [];
            $kept = [];
            $rows = $this->db->table(self::TABLE)
                ->whereNull('resolved_at')
                ->whereIn('kind', Difference::OWN_KINDS)
                ->where(static function ($q) use ($today): void {
                    $q->where('day', $today)->orWhere(static function ($q): void {
                        $q->whereIn('kind', Difference::EVENT_KINDS)->whereNull('mailed_at');
                    });
                })
                ->orderBy('id')
                ->get();
            $unmailedEvents = [];
            foreach ($rows as $row) {
                $r = (array) $row;
                $key = self::rowDifference($r)->key();
                if (isset($existing[$key])) {
                    continue;
                }
                $existing[$key] = (int) $r['id'];
                if (in_array($r['kind'], Difference::EVENT_KINDS, true) && $r['mailed_at'] === null) {
                    $unmailedEvents[$key] = true;
                }
            }
            foreach ($found as $difference) {
                $key = $difference->key();
                if (isset($kept[$key])) {
                    continue;
                }
                $kept[$key] = true;
                if (isset($existing[$key])) {
                    unset($existing[$key]);
                    continue;
                }
                $this->db->table(self::TABLE)->insert([
                    'day' => $today,
                    'group' => $difference->group,
                    'kind' => $difference->kind,
                    'addon_id' => $difference->addonId,
                    'domain_guid' => $difference->domainGuid,
                    'detail' => $difference->detail,
                    'amount_cents' => $difference->amountCents,
                    'currency_code' => $difference->currencyCode,
                ]);
            }
            $gone = array_values(array_diff_key($existing, $unmailedEvents));
            if ($gone !== []) {
                $this->db->table(self::TABLE)->whereIn('id', $gone)->update(['resolved_at' => $at]);
            }
        });
    }

    /**
     * Mails every unresolved row not yet mailed, at most once a day; marks
     * them mailed when WHMCS took the mail. The number of rows mailed.
     */
    private function mail(Settings $settings, \DateTimeImmutable $now, string $today): int
    {
        $start = Day::startOf($today, $this->zone)->format(self::TIME);
        if ($this->db->table(self::TABLE)->where('mailed_at', '>=', $start)->exists()) {
            return 0;
        }
        $rows = [];
        foreach ($this->db->table(self::TABLE)->whereNull('resolved_at')->whereNull('mailed_at')->get() as $row) {
            $rows[] = (array) $row;
        }
        if ($rows === []) {
            return 0;
        }
        usort($rows, static function (array $a, array $b): int {
            $amountA = $a['amount_cents'] === null ? -1 : (int) $a['amount_cents'];
            $amountB = $b['amount_cents'] === null ? -1 : (int) $b['amount_cents'];

            return [(int) $a['group'], -$amountA, (int) $a['id']] <=> [(int) $b['group'], -$amountB, (int) $b['id']];
        });
        $paused = false;
        $lines = [];
        foreach ($rows as $row) {
            if ($row['kind'] === Difference::KIND_BILLING_PAUSED) {
                $paused = true;
                continue;
            }
            $lines[] = ['group' => (int) $row['group'], 'line' => (string) $row['detail']];
        }
        $sent = ($this->mail)(
            $settings->alertType(),
            AdminText::subject(count($rows), $today),
            AdminText::body($lines, $paused)
        );
        if (!$sent) {
            return 0;
        }
        $ids = array_map(static fn (array $row): int => (int) $row['id'], $rows);
        $at = $now->setTimezone($this->zone)->format(self::TIME);
        foreach (array_chunk($ids, 500) as $chunk) {
            $this->db->table(self::TABLE)->whereIn('id', $chunk)->update(['mailed_at' => $at]);
        }

        return count($rows);
    }

    // ---- helpers ---------------------------------------------------

    private function add(Difference $difference): void
    {
        $this->found[] = $difference;
    }

    /**
     * Runs one part of the comparison; a fault is listed in group 14 and
     * the other parts go on.
     */
    private function step(string $what, \Closure $part): void
    {
        try {
            $part();
        } catch (\Throwable $fault) {
            $this->add(new Difference(
                Difference::GROUP_HOOK_ERRORS,
                Difference::KIND_STEP_FAILED,
                sprintf(
                    'The daily reconciliation of %s stopped (%s: %s); it is compared again tomorrow',
                    $what,
                    $fault::class,
                    AdminText::oneLine($fault->getMessage())
                ),
            ));
            if (function_exists('logActivity')) {
                try {
                    logActivity(sprintf('%s: the daily reconciliation of %s stopped: %s', Module::DISPLAY_NAME, $what, $fault->getMessage()));
                } catch (\Throwable) {
                    // The activity log failed as well: the row is kept.
                }
            }
        }
    }

    /** The bytes billed for an entry by archive_billed_size (as the usage reader bills them). */
    private function billedBytes(UsageArchive $entry, Settings $settings): int
    {
        if ($settings->billedSize() === Settings::BILLED_ARCHIVED) {
            return $entry->archivedBytes;
        }

        return max($entry->bytesAtProvider, $entry->storedBytes);
    }

    /**
     * The archiving addon's definition when archive_addon_id is not set:
     * the one tbladdons row of this module, or null when there is none or
     * more than one (its price is then not guessed).
     */
    private function soleArchivingProduct(): ?int
    {
        $ids = $this->whmcs->relicalAddonProductIds();

        return count($ids) === 1 ? $ids[0] : null;
    }

    /** The client of the hosting service named as the subscription, an Active one first. */
    private function clientOfSubscription(string $name): ?int
    {
        $services = $this->whmcs->servicesForDomain($name);
        foreach ($services as $service) {
            if ($service->status === 'Active') {
                return $service->clientId;
            }
        }

        return $services === [] ? null : $services[0]->clientId;
    }

    /** The domain an addon archives: its binding's, else its hosting service's. */
    private function domainOf(AddonRow $addon): string
    {
        $binding = $this->whmcs->binding($addon->id);

        return $binding !== null ? $binding->domainName : $this->serviceDomain($addon);
    }

    private function serviceDomain(AddonRow $addon): string
    {
        $service = $this->whmcs->service($addon->serviceId);

        return $service !== null && $service->domain !== '' ? $service->domain : 'hosting service ' . $addon->serviceId;
    }

    private function money(int $cents, ?CurrencyRow $currency): string
    {
        return $currency === null ? Money::format($cents) : AdminText::money($cents, $currency->code, $currency);
    }

    /**
     * A promotion line whose relid can be an addon: type Promo..., except
     * the promotions of a hosting service and of a domain, whose relid is
     * the service's or the domain's id.
     */
    private static function isAddonPromotion(string $type): bool
    {
        return str_starts_with($type, 'Promo') && !in_array($type, ['PromoHosting', 'PromoDomain'], true);
    }

    private static function hostOf(ServerRow $server): string
    {
        $host = trim($server->hostname);

        return strtolower($host !== '' ? $host : trim($server->ipAddress));
    }

    /** @param array<mixed> $row */
    private static function rowDifference(array $row): Difference
    {
        return new Difference(
            (int) $row['group'],
            (string) $row['kind'],
            (string) $row['detail'],
            $row['addon_id'] === null ? null : (int) $row['addon_id'],
            $row['domain_guid'] === null ? null : (string) $row['domain_guid'],
            $row['amount_cents'] === null ? null : (int) $row['amount_cents'],
            $row['currency_code'] === null ? null : (string) $row['currency_code'],
        );
    }
}
