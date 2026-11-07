<?php

// SPDX-License-Identifier: GPL-3.0-or-later

declare(strict_types=1);

namespace WHMCS\Module\Server\Relical\Whmcs;

/**
 * Every read of WHMCS's own tables, and the bindings with their GUID locks,
 * behind one interface (plan W5). The rest of the module reads WHMCS's
 * tables only through it, and changes WHMCS only through WHMCS's API
 * (localAPI: UpdateInvoice, AddBillableItem, UpdateClientAddon, ...), never
 * by writing its tables. Money comes back in integer cents and rates as
 * exact decimal strings; an amount that is not an exact two-decimal figure
 * is refused (\UnexpectedValueException), never rounded.
 */
interface Repository
{
    /**
     * Runs $work in one database transaction: everything it writes is kept
     * together or not at all. Nested calls join the outer transaction.
     *
     * @template T
     * @param callable(): T $work
     * @return T
     */
    public function transaction(callable $work): mixed;

    // ---- WHMCS's tables (read only) ----

    public function addon(int $addonId): ?AddonRow;

    /**
     * Every addon whose definition uses this provisioning module
     * (tbladdons.module = 'relical'), by id; limited to the listed clients
     * when $clientIds is not empty (the scope guard, plan D8).
     *
     * @param list<int> $clientIds
     * @return list<AddonRow>
     */
    public function relicalAddons(array $clientIds = []): array;

    public function addonProduct(int $addonProductId): ?AddonProductRow;

    /**
     * The ids of the addon definitions that use this provisioning module
     * (tbladdons.module = 'relical'), lowest first.
     *
     * @return list<int>
     */
    public function relicalAddonProductIds(): array;

    public function service(int $serviceId): ?ServiceRow;

    /**
     * The group of a product (tblproducts.gid); null when there is no such
     * product. The daily reconciliation reads it to see which hosting lines
     * Agency Discount's product_groups setting counts.
     */
    public function productGroupId(int $productId): ?int;

    /**
     * The hosting services whose domain is exactly this name
     * (tblhosting.domain), by id: the daily reconciliation names the client
     * of a Plesk subscription archived without an addon (plan D4 group 1).
     *
     * @return list<ServiceRow>
     */
    public function servicesForDomain(string $domain): array;

    public function server(int $serverId): ?ServerRow;

    /**
     * The server records of type "Relical for WHMCS" (tblservers.type =
     * 'relical'), by id, disabled ones included.
     *
     * @return list<ServerRow>
     */
    public function relicalServers(): array;

    public function invoice(int $invoiceId): ?InvoiceRow;

    /**
     * The invoices of these ids that exist, read in one query, by id.
     *
     * @param list<int> $invoiceIds
     * @return array<int, InvoiceRow>
     */
    public function invoices(array $invoiceIds): array;

    /** @return list<InvoiceItemRow> the invoice's lines in id order */
    public function invoiceItems(int $invoiceId): array;

    /**
     * The invoice's lines as far as the scope guard may read them before
     * it has passed one: id, type, relid and client only (plan D8).
     *
     * @return list<InvoiceLineRef> in id order
     */
    public function invoiceLineRefs(int $invoiceId): array;

    public function invoiceItem(int $itemId): ?InvoiceItemRow;

    /** @return list<InvoiceItemRow> every "Addon" line of this addon, on any invoice, in id order */
    public function addonInvoiceItems(int $addonId): array;

    public function billableItem(int $billableId): ?BillableItemRow;

    /** @return list<BillableItemRow> every billable item of the client, in id order */
    public function billableItemsForClient(int $clientId): array;

    /**
     * Every invoice line WHMCS made of the billable item (type "Item",
     * relid the billable item's id), on any invoice, in id order: where a
     * final, catch-up or credit-paid storage charge is followed once its
     * billable item is invoiced (plan D3.3, "The end").
     *
     * @return list<InvoiceItemRow>
     */
    public function billableInvoiceItems(int $billableId): array;

    /**
     * Every line of the client's invoices with exactly this description, in
     * id order: where a storage line is found again after WHMCS moved or
     * replaced it (plan D3.4).
     *
     * @return list<InvoiceItemRow>
     */
    public function clientItemsByDescription(int $clientId, string $description): array;

    /** @return list<CurrencyRow> by id */
    public function currencies(): array;

    public function clientCurrency(int $clientId): ?CurrencyRow;

    /**
     * The addon's recurring price in one currency and cycle from WHMCS's
     * pricing (tblpricing), in cents; null when WHMCS has no price for it
     * (no row, or the cycle switched off with a negative amount). $cycle is
     * WHMCS's name: Monthly, Quarterly, Semi-Annually, Annually, Biennially
     * or Triennially; any other is refused.
     */
    public function addonPriceCents(int $addonProductId, int $currencyId, string $cycle): ?int;

    /**
     * The addon's setup fee in one currency and cycle (tblpricing), in
     * cents; null when WHMCS has no price for that cycle. The cycles are
     * those of addonPriceCents().
     */
    public function addonSetupFeeCents(int $addonProductId, int $currencyId, string $cycle): ?int;

    /** A general setting (tblconfiguration), or null when WHMCS has none. */
    public function configuration(string $setting): ?string;

    /**
     * An addon module's saved settings (tbladdonmodules) as WHMCS stores
     * them: HTML entities are not decoded here.
     *
     * @return array<string, string>
     */
    public function addonModuleSettings(string $module): array;

    // ---- the module's bindings and their GUID locks (plan D2.7) ----

    public function binding(int $addonId): ?BindingRow;

    /**
     * The binding, read with a row lock that lasts until the surrounding
     * transaction ends; every change to an addon's slots and charges is made
     * under it (plan D3.2). Refused (\LogicException) outside a transaction.
     */
    public function lockBinding(int $addonId): ?BindingRow;

    /**
     * Every binding of the GUID, live or not, the most recently changed
     * first: the addon an archive was last billed through, after it ended.
     *
     * @return list<BindingRow>
     */
    public function bindingsForGuid(string $guid): array;

    /** @return list<BindingRow> every binding of the service's addons, by addon id */
    public function bindingsForService(int $serviceId): array;

    /**
     * The addon whose live binding holds the GUID, or null; a GUID not in
     * Plesk's form (BindingRow::GUID_PATTERN) is refused.
     *
     * @throws \InvalidArgumentException
     */
    public function guidHolder(string $guid): ?int;

    /**
     * Whether the client page holds a domain for an order on the service
     * now (Client\OrderReservations): its addon may be created by WHMCS
     * before the page binds the domain ordered.
     */
    public function orderUnderWay(int $serviceId): bool;

    /**
     * Writes the binding and, in the same transaction, its GUID lock: a live
     * binding takes (or keeps) the lock on its GUID and gives up any other it
     * held; a binding that is not live gives its lock up. Throws
     * GuidTakenException, writing nothing, when another addon holds the GUID;
     * \InvalidArgumentException for a live binding without a GUID. An
     * overlapping save of the same addon (D2.4) is not an error.
     */
    public function saveBinding(BindingRow $binding): void;

    /** @return list<BindingRow> every live binding (BindingRow::LIVE_STATES), by addon id */
    public function liveBindings(): array;

    // ---- the module's recovery fees (plan D2.2, D4) ----

    /** @return list<RecoveryRow> every recovery raised for the archive, by id */
    public function recoveriesForArchive(string $archiveId): array;

    /**
     * Every recovery that is paid, not yet used, not credited, and raised
     * for a Pending addon (pending_addon_id), by id: the converger runs the
     * create of each such addon (plan D4, D2.2).
     *
     * @return list<RecoveryRow>
     */
    public function paidRecoveriesAwaitingCreate(): array;

    /**
     * Marks a paid recovery used by the addon whose create resumes the held
     * archive: sets used_at and pending_addon_id, only while the recovery is
     * paid, not yet used, not credited, and raised for no addon, for this one, or for
     * $abandoned (an addon the caller found deleted, cancelled or released
     * under its row lock). Returns whether this call marked it, so of two
     * creates racing for one recovery only one is given it.
     */
    public function useRecovery(int $recoveryId, int $addonId, string $at, ?int $abandoned = null): bool;

    public function recovery(int $recoveryId): ?RecoveryRow;

    /** The recovery raised as this billable item, or null. */
    public function recoveryForBillable(int $billableId): ?RecoveryRow;

    /**
     * Every recovery that is neither paid nor void, by id: the fees WHMCS
     * may still ask a client to pay.
     *
     * @return list<RecoveryRow>
     */
    public function unpaidRecoveries(): array;

    /**
     * Records a recovery fee about to be raised, open (it stops another
     * for the archive until it is used or void); its id, or null when
     * another recovery for the archive is open (the unique open key), so of
     * two raises at once only one is recorded.
     */
    public function addRecovery(
        string $archiveId,
        string $domainGuid,
        string $domainName,
        int $clientId,
        ?int $pendingAddonId,
        int $amountCents,
        string $currencyCode,
        string $raisedBy,
        string $raisedAt,
        ?int $serverId = null,
        ?string $purgeDue = null,
    ): ?int;

    /** Ties the recovery to the billable item WHMCS raised for it, once. */
    public function setRecoveryBillable(int $recoveryId, int $billableId): bool;

    /**
     * Marks the recovery void with the reason, only while it is neither
     * paid nor void; it then stops no other recovery being raised.
     */
    public function voidRecovery(int $recoveryId, string $reason, string $at): bool;

    /**
     * Marks the recovery paid on the invoice, only while it is not paid:
     * returns whether this call marked it, so it is paid once.
     */
    public function markRecoveryPaid(int $recoveryId, int $invoiceId, string $at): bool;

    /**
     * A void recovery the client paid all the same opens its archive's key
     * again, so no further fee is raised over it; false when another
     * recovery for the archive holds the key.
     */
    public function reopenRecovery(int $recoveryId): bool;

    /**
     * Every recovery that is paid and neither used nor credited, by id:
     * the fees that can still open the guard, or that the administrator
     * credits to the client.
     *
     * @return list<RecoveryRow>
     */
    public function paidUnusedRecoveries(): array;

    /**
     * Marks a paid, unused recovery credited to the client by $by, only
     * while it is paid, not used and not credited: it then opens no guard
     * and stops no other recovery being raised. Returns whether this call
     * marked it.
     */
    public function creditRecovery(int $recoveryId, string $by, string $at): bool;

    /**
     * Names the Pending addon a paid, unused recovery is for, only while it
     * still names $from (null for none): the converger then creates it.
     * $addonId null names none, so no add-on waits for it.
     */
    public function attachRecoveryAddon(int $recoveryId, ?int $from, ?int $addonId): bool;

    /**
     * Every recovery recorded as paid on the invoice, by id.
     *
     * @return list<RecoveryRow>
     */
    public function recoveriesForInvoice(int $invoiceId): array;

    /**
     * A payment reversed (its invoice Unpaid or refunded again): the
     * recovery paid on the invoice is unpaid again, only while it is paid
     * on that invoice and neither used nor credited. A void fee paid all
     * the same is void again and lets go of the archive's key. Returns
     * whether this call changed it.
     */
    public function unpayRecovery(int $recoveryId, int $invoiceId): bool;

    /**
     * A void recovery asked of the client again (its cancelled invoice set
     * Unpaid): no longer void, holding the archive's key again, only while
     * it is void, unpaid, unused and not credited; false when another
     * recovery for the archive holds the key.
     */
    public function unvoidRecovery(int $recoveryId): bool;

    /**
     * Every void recovery that is not paid and was raised in WHMCS (its
     * billable item recorded), by id: the fees a reopened invoice can ask
     * of the client again.
     *
     * @return list<RecoveryRow>
     */
    public function voidBilledRecoveries(): array;
}
