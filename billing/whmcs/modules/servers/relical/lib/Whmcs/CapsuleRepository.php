<?php

// SPDX-License-Identifier: GPL-3.0-or-later

declare(strict_types=1);

namespace WHMCS\Module\Server\Relical\Whmcs;

use Illuminate\Database\Connection;
use Illuminate\Database\QueryException;
use WHMCS\Module\Server\Relical\Client\OrderReservations;

/**
 * The Repository on WHMCS's Capsule (https://developers.whmcs.com/advanced/db-interaction/),
 * which is Laravel's database component: the same queries run on WHMCS's
 * MariaDB and on the tests' SQLite. Only the query builder is used, never
 * raw SQL, so every table and column name is quoted by the builder.
 */
final class CapsuleRepository implements Repository
{
    private const MODULE = 'relical';

    /** WHMCS's billing cycle names and their tblpricing columns. */
    private const PRICE_COLUMNS = [
        'Monthly' => 'monthly',
        'Quarterly' => 'quarterly',
        'Semi-Annually' => 'semiannually',
        'Annually' => 'annually',
        'Biennially' => 'biennially',
        'Triennially' => 'triennially',
    ];

    private const SETUP_COLUMNS = [
        'Monthly' => 'msetupfee',
        'Quarterly' => 'qsetupfee',
        'Semi-Annually' => 'ssetupfee',
        'Annually' => 'asetupfee',
        'Biennially' => 'bsetupfee',
        'Triennially' => 'tsetupfee',
    ];

    /** @var \Closure(): \DateTimeImmutable */
    private \Closure $now;

    /**
     * @param (\Closure(): \DateTimeImmutable)|null $now the clock; WHMCS's local time by default
     */
    public function __construct(private readonly Connection $db, ?\Closure $now = null)
    {
        $this->now = $now ?? static fn (): \DateTimeImmutable => new \DateTimeImmutable('now');
    }

    /** The repository on WHMCS's own database connection. */
    public static function fromWhmcs(): self
    {
        $db = \WHMCS\Database\Capsule::connection();
        if (!$db instanceof Connection) {
            throw new \LogicException('WHMCS gave no database connection');
        }
        return new self($db);
    }

    public function transaction(callable $work): mixed
    {
        return $this->db->transaction(static fn () => $work());
    }

    // ---- WHMCS's tables ----

    public function addon(int $addonId): ?AddonRow
    {
        $row = $this->db->table('tblhostingaddons')->where('id', $addonId)->first();
        return $row === null ? null : self::addonRow((array) $row);
    }

    public function relicalAddons(array $clientIds = []): array
    {
        $query = $this->db->table('tblhostingaddons')
            ->join('tbladdons', 'tbladdons.id', '=', 'tblhostingaddons.addonid')
            ->where('tbladdons.module', self::MODULE)
            ->orderBy('tblhostingaddons.id')
            ->select('tblhostingaddons.*');
        if ($clientIds !== []) {
            $query->whereIn('tblhostingaddons.userid', $clientIds);
        }
        $out = [];
        foreach ($query->get() as $row) {
            $out[] = self::addonRow((array) $row);
        }
        return $out;
    }

    public function relicalAddonProductIds(): array
    {
        $out = [];
        foreach ($this->db->table('tbladdons')->where('module', self::MODULE)->orderBy('id')->pluck('id') as $id) {
            $out[] = self::int($id);
        }
        return $out;
    }

    public function addonProduct(int $addonProductId): ?AddonProductRow
    {
        $row = $this->db->table('tbladdons')->where('id', $addonProductId)->first();
        if ($row === null) {
            return null;
        }
        $r = (array) $row;
        return new AddonProductRow(
            id: self::int($r['id']),
            name: self::str($r['name']),
            packages: self::str($r['packages']),
            billingCycle: self::str($r['billingcycle']),
            allowQty: self::flag($r['allowqty']),
            suspendProduct: self::flag($r['suspendproduct']),
            type: self::str($r['type']),
            module: self::str($r['module']),
            prorate: self::flag($r['prorate']),
            hidden: self::flag($r['hidden']),
            retired: self::flag($r['retired']),
        );
    }

    public function service(int $serviceId): ?ServiceRow
    {
        $row = $this->db->table('tblhosting')->where('id', $serviceId)->first();
        return $row === null ? null : self::serviceRow((array) $row);
    }

    public function productGroupId(int $productId): ?int
    {
        $value = $this->db->table('tblproducts')->where('id', $productId)->value('gid');
        return $value === null ? null : self::int($value);
    }

    public function servicesForDomain(string $domain): array
    {
        $out = [];
        foreach ($this->db->table('tblhosting')->where('domain', $domain)->orderBy('id')->get() as $row) {
            $out[] = self::serviceRow((array) $row);
        }
        return $out;
    }

    /** @param array<mixed> $r */
    private static function serviceRow(array $r): ServiceRow
    {
        return new ServiceRow(
            id: self::int($r['id']),
            clientId: self::int($r['userid']),
            productId: self::int($r['packageid']),
            serverId: self::int($r['server']),
            domain: self::str($r['domain']),
            paymentMethod: self::str($r['paymentmethod']),
            billingCycle: self::str($r['billingcycle']),
            nextDueDate: self::date($r['nextduedate']),
            status: self::str($r['domainstatus']),
        );
    }

    public function server(int $serverId): ?ServerRow
    {
        $row = $this->db->table('tblservers')->where('id', $serverId)->first();
        return $row === null ? null : self::serverRow((array) $row);
    }

    public function relicalServers(): array
    {
        $out = [];
        foreach ($this->db->table('tblservers')->where('type', self::MODULE)->orderBy('id')->get() as $row) {
            $out[] = self::serverRow((array) $row);
        }
        return $out;
    }

    public function invoice(int $invoiceId): ?InvoiceRow
    {
        $row = $this->db->table('tblinvoices')->where('id', $invoiceId)->first();

        return $row === null ? null : self::invoiceRow((array) $row);
    }

    public function invoices(array $invoiceIds): array
    {
        if ($invoiceIds === []) {
            return [];
        }
        $out = [];
        foreach ($this->db->table('tblinvoices')->whereIn('id', array_values(array_unique($invoiceIds)))->orderBy('id')->get() as $row) {
            $invoice = self::invoiceRow((array) $row);
            $out[$invoice->id] = $invoice;
        }

        return $out;
    }

    /** @param array<mixed> $r */
    private static function invoiceRow(array $r): InvoiceRow
    {
        return new InvoiceRow(
            id: self::int($r['id']),
            clientId: self::int($r['userid']),
            date: self::date($r['date']),
            dueDate: self::date($r['duedate']),
            datePaid: self::date($r['datepaid']),
            status: self::str($r['status']),
            subtotalCents: self::cents($r['subtotal'], 'tblinvoices.subtotal'),
            creditCents: self::cents($r['credit'], 'tblinvoices.credit'),
            totalCents: self::cents($r['total'], 'tblinvoices.total'),
            paymentMethod: self::str($r['paymentmethod']),
        );
    }

    public function invoiceItems(int $invoiceId): array
    {
        return $this->items($this->db->table('tblinvoiceitems')->where('invoiceid', $invoiceId)->orderBy('id')->get());
    }

    public function invoiceLineRefs(int $invoiceId): array
    {
        $out = [];
        $rows = $this->db->table('tblinvoiceitems')
            ->where('invoiceid', $invoiceId)
            ->orderBy('id')
            ->get(['id', 'type', 'relid', 'userid']);
        foreach ($rows as $row) {
            $r = (array) $row;
            $out[] = new InvoiceLineRef(self::int($r['id']), self::str($r['type']), self::int($r['relid']), self::int($r['userid']));
        }
        return $out;
    }

    public function invoiceItem(int $itemId): ?InvoiceItemRow
    {
        $row = $this->db->table('tblinvoiceitems')->where('id', $itemId)->first();
        return $row === null ? null : self::itemRow((array) $row);
    }

    public function addonInvoiceItems(int $addonId): array
    {
        return $this->items(
            $this->db->table('tblinvoiceitems')->where('type', 'Addon')->where('relid', $addonId)->orderBy('id')->get()
        );
    }

    public function billableItem(int $billableId): ?BillableItemRow
    {
        $row = $this->db->table('tblbillableitems')->where('id', $billableId)->first();
        return $row === null ? null : self::billableRow((array) $row);
    }

    public function billableItemsForClient(int $clientId): array
    {
        $out = [];
        foreach ($this->db->table('tblbillableitems')->where('userid', $clientId)->orderBy('id')->get() as $row) {
            $out[] = self::billableRow((array) $row);
        }
        return $out;
    }

    public function billableInvoiceItems(int $billableId): array
    {
        return $this->items(
            $this->db->table('tblinvoiceitems')->where('type', 'Item')->where('relid', $billableId)->orderBy('id')->get()
        );
    }

    public function clientItemsByDescription(int $clientId, string $description): array
    {
        return $this->items(
            $this->db->table('tblinvoiceitems')
                ->where('userid', $clientId)
                ->where('description', $description)
                ->orderBy('id')
                ->get()
        );
    }

    public function currencies(): array
    {
        $out = [];
        foreach ($this->db->table('tblcurrencies')->orderBy('id')->get() as $row) {
            $out[] = self::currencyRow((array) $row);
        }
        return $out;
    }

    public function clientCurrency(int $clientId): ?CurrencyRow
    {
        $row = $this->db->table('tblclients')
            ->join('tblcurrencies', 'tblcurrencies.id', '=', 'tblclients.currency')
            ->where('tblclients.id', $clientId)
            ->select('tblcurrencies.*')
            ->first();
        return $row === null ? null : self::currencyRow((array) $row);
    }

    public function addonPriceCents(int $addonProductId, int $currencyId, string $cycle): ?int
    {
        $column = self::PRICE_COLUMNS[$cycle] ?? throw new \InvalidArgumentException("no recurring price column for the cycle $cycle");
        $value = $this->db->table('tblpricing')
            ->where('type', 'addon')
            ->where('relid', $addonProductId)
            ->where('currency', $currencyId)
            ->orderBy('id')
            ->value($column);
        if ($value === null) {
            return null;
        }
        $cents = self::cents($value, "tblpricing.$column");
        // WHMCS marks a cycle that is not offered with -1.00.
        return $cents < 0 ? null : $cents;
    }

    public function addonSetupFeeCents(int $addonProductId, int $currencyId, string $cycle): ?int
    {
        $column = self::SETUP_COLUMNS[$cycle] ?? throw new \InvalidArgumentException("no setup fee column for the cycle $cycle");
        $value = $this->db->table('tblpricing')
            ->where('type', 'addon')
            ->where('relid', $addonProductId)
            ->where('currency', $currencyId)
            ->orderBy('id')
            ->value($column);
        if ($value === null) {
            return null;
        }
        $cents = self::cents($value, "tblpricing.$column");

        return $cents < 0 ? null : $cents;
    }

    public function configuration(string $setting): ?string
    {
        $value = $this->db->table('tblconfiguration')->where('setting', $setting)->value('value');
        return $value === null ? null : self::str($value);
    }

    public function addonModuleSettings(string $module): array
    {
        $out = [];
        foreach ($this->db->table('tbladdonmodules')->where('module', $module)->orderBy('id')->get() as $row) {
            $r = (array) $row;
            $out[self::str($r['setting'])] = self::str($r['value']);
        }
        return $out;
    }

    // ---- bindings and their GUID locks ----

    public function binding(int $addonId): ?BindingRow
    {
        $row = $this->db->table('mod_relical_bindings')->where('addon_id', $addonId)->first();
        return $row === null ? null : self::bindingRow((array) $row);
    }

    public function lockBinding(int $addonId): ?BindingRow
    {
        if ($this->db->transactionLevel() === 0) {
            throw new \LogicException('a binding row lock is only held inside a transaction');
        }
        $row = $this->db->table('mod_relical_bindings')->where('addon_id', $addonId)->lockForUpdate()->first();
        return $row === null ? null : self::bindingRow((array) $row);
    }

    public function bindingsForGuid(string $guid): array
    {
        $out = [];
        $rows = $this->db->table('mod_relical_bindings')->where('domain_guid', $guid)
            ->orderByDesc('updated_at')->orderByDesc('addon_id')->get();
        foreach ($rows as $row) {
            $out[] = self::bindingRow((array) $row);
        }
        return $out;
    }

    public function bindingsForService(int $serviceId): array
    {
        $out = [];
        foreach ($this->db->table('mod_relical_bindings')->where('service_id', $serviceId)->orderBy('addon_id')->get() as $row) {
            $out[] = self::bindingRow((array) $row);
        }
        return $out;
    }

    public function orderUnderWay(int $serviceId): bool
    {
        return (new OrderReservations($this->db, $this, $this->now))->heldForService($serviceId);
    }

    public function guidHolder(string $guid): ?int
    {
        if (!BindingRow::isGuid($guid)) {
            // MariaDB would match a case or space variant of a held GUID.
            throw new \InvalidArgumentException('a domain GUID is lower-case hexadecimal in Plesk\'s form, not ' . json_encode($guid));
        }
        $holder = $this->db->table('mod_relical_guid_locks')->where('domain_guid', $guid)->value('addon_id');
        return $holder === null ? null : self::int($holder);
    }

    public function saveBinding(BindingRow $binding): void
    {
        if ($binding->live() && trim($binding->domainGuid) === '') {
            throw new \InvalidArgumentException("a {$binding->state} binding needs the domain's GUID");
        }
        $this->db->transaction(function () use ($binding): void {
            $now = ($this->now)()->format('Y-m-d H:i:s');
            $locks = $this->db->table('mod_relical_guid_locks');
            if ($binding->live()) {
                $holder = $this->guidHolder($binding->domainGuid);
                if ($holder !== null && $holder !== $binding->addonId) {
                    throw new GuidTakenException($binding->domainGuid, $holder);
                }
                // One addon archives one domain: a lock it held on another
                // GUID (the domain chosen before) is given up.
                $this->db->table('mod_relical_guid_locks')
                    ->where('addon_id', $binding->addonId)
                    ->where('domain_guid', '<>', $binding->domainGuid)
                    ->delete();
                if ($holder === null) {
                    try {
                        $locks->insert(['domain_guid' => $binding->domainGuid, 'addon_id' => $binding->addonId, 'taken_at' => $now]);
                    } catch (QueryException $e) {
                        if (!DuplicateKey::is($e)) {
                            throw $e;
                        }
                        // Another write took it between the check and the
                        // insert. A locking read sees the latest committed
                        // lock, which the plain read above, held to this
                        // transaction's snapshot under MariaDB's REPEATABLE
                        // READ, does not. When that write was this addon's
                        // own (two saves of one idempotent create, D2.4),
                        // the lock is already right and the binding is written.
                        $holder = $this->db->table('mod_relical_guid_locks')
                            ->where('domain_guid', $binding->domainGuid)
                            ->lockForUpdate()
                            ->value('addon_id');
                        $holder = $holder === null ? null : self::int($holder);
                        if ($holder !== $binding->addonId) {
                            throw new GuidTakenException($binding->domainGuid, $holder);
                        }
                    }
                }
            } else {
                $locks->where('addon_id', $binding->addonId)->delete();
            }
            $this->writeBinding($binding->addonId, [
                'service_id' => $binding->serviceId,
                'client_id' => $binding->clientId,
                'server_id' => $binding->serverId,
                'subscription_id' => $binding->subscriptionId,
                'subscription_name' => $binding->subscriptionName,
                'domain_id' => $binding->domainId,
                'domain_name' => $binding->domainName,
                'domain_guid' => $binding->domainGuid,
                'archive_id' => $binding->archiveId,
                'state' => $binding->state,
                'chosen_by' => $binding->chosenBy,
                'chosen_at' => $binding->chosenAt,
                'bound_at' => $binding->boundAt,
                'updated_at' => $now,
            ]);
        });
    }

    public function liveBindings(): array
    {
        $out = [];
        $rows = $this->db->table('mod_relical_bindings')->whereIn('state', BindingRow::LIVE_STATES)->orderBy('addon_id')->get();
        foreach ($rows as $row) {
            $out[] = self::bindingRow((array) $row);
        }
        return $out;
    }

    // ---- recovery fees ----

    public function recoveriesForArchive(string $archiveId): array
    {
        return self::recoveryRows($this->db->table('mod_relical_recoveries')->where('archive_id', $archiveId)->orderBy('id')->get());
    }

    public function paidRecoveriesAwaitingCreate(): array
    {
        return self::recoveryRows($this->db->table('mod_relical_recoveries')
            ->whereNotNull('paid_at')
            ->whereNull('used_at')
            ->whereNull('credited_at')
            ->whereNotNull('pending_addon_id')
            ->orderBy('id')
            ->get());
    }

    public function paidUnusedRecoveries(): array
    {
        return self::recoveryRows($this->db->table('mod_relical_recoveries')
            ->whereNotNull('paid_at')
            ->whereNull('used_at')
            ->whereNull('credited_at')
            ->orderBy('id')
            ->get());
    }

    public function creditRecovery(int $recoveryId, string $by, string $at): bool
    {
        return $this->db->table('mod_relical_recoveries')
            ->where('id', $recoveryId)
            ->whereNotNull('paid_at')
            ->whereNull('used_at')
            ->whereNull('credited_at')
            ->update(['credited_at' => $at, 'credited_by' => mb_substr($by, 0, 64), 'open_key' => null]) === 1;
    }

    /**
     * @param iterable<mixed> $rows
     * @return list<RecoveryRow>
     */
    private static function recoveryRows(iterable $rows): array
    {
        $out = [];
        foreach ($rows as $row) {
            $r = (array) $row;
            $out[] = new RecoveryRow(
                id: self::int($r['id']),
                archiveId: self::str($r['archive_id']),
                domainGuid: self::str($r['domain_guid']),
                domainName: self::str($r['domain_name']),
                clientId: self::int($r['client_id']),
                pendingAddonId: $r['pending_addon_id'] === null ? null : self::int($r['pending_addon_id']),
                billableId: $r['billable_id'] === null ? null : self::int($r['billable_id']),
                invoiceId: $r['invoice_id'] === null ? null : self::int($r['invoice_id']),
                amountCents: self::int($r['amount_cents']),
                currencyCode: self::str($r['currency_code']),
                raisedBy: self::str($r['raised_by']),
                raisedAt: self::str($r['raised_at']),
                paidAt: self::date($r['paid_at']),
                usedAt: self::date($r['used_at']),
                voidedAt: self::date($r['voided_at'] ?? null),
                voidReason: ($r['void_reason'] ?? null) === null ? null : self::str($r['void_reason']),
                serverId: ($r['server_id'] ?? null) === null ? null : self::int($r['server_id']),
                purgeDue: self::date($r['purge_due'] ?? null),
                creditedAt: self::date($r['credited_at'] ?? null),
                creditedBy: ($r['credited_by'] ?? null) === null ? null : self::str($r['credited_by']),
            );
        }
        return $out;
    }

    public function useRecovery(int $recoveryId, int $addonId, string $at, ?int $abandoned = null): bool
    {
        $changed = $this->db->table('mod_relical_recoveries')
            ->where('id', $recoveryId)
            ->whereNotNull('paid_at')
            ->whereNull('used_at')
            ->whereNull('credited_at')
            ->where(static function ($query) use ($addonId, $abandoned): void {
                $query->whereNull('pending_addon_id')->orWhereIn('pending_addon_id', $abandoned === null ? [$addonId] : [$addonId, $abandoned]);
            })
            ->update(['used_at' => $at, 'pending_addon_id' => $addonId, 'open_key' => null]);
        return $changed === 1;
    }

    public function recovery(int $recoveryId): ?RecoveryRow
    {
        return self::recoveryRows($this->db->table('mod_relical_recoveries')->where('id', $recoveryId)->get())[0] ?? null;
    }

    public function recoveryForBillable(int $billableId): ?RecoveryRow
    {
        return self::recoveryRows($this->db->table('mod_relical_recoveries')->where('billable_id', $billableId)->orderBy('id')->limit(1)->get())[0] ?? null;
    }

    public function unpaidRecoveries(): array
    {
        return self::recoveryRows($this->db->table('mod_relical_recoveries')
            ->whereNull('paid_at')
            ->whereNull('voided_at')
            ->orderBy('id')
            ->get());
    }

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
    ): ?int {
        try {
            return (int) $this->db->table('mod_relical_recoveries')->insertGetId([
                'archive_id' => $archiveId,
                'domain_guid' => $domainGuid,
                'domain_name' => $domainName,
                'client_id' => $clientId,
                'pending_addon_id' => $pendingAddonId,
                'amount_cents' => $amountCents,
                'currency_code' => $currencyCode,
                'raised_by' => $raisedBy,
                'raised_at' => $raisedAt,
                'server_id' => $serverId,
                'purge_due' => $purgeDue,
                'open_key' => $archiveId,
            ]);
        } catch (QueryException $e) {
            if (!DuplicateKey::is($e)) {
                throw $e;
            }
            return null;
        }
    }

    public function setRecoveryBillable(int $recoveryId, int $billableId): bool
    {
        return $this->db->table('mod_relical_recoveries')
            ->where('id', $recoveryId)
            ->whereNull('billable_id')
            ->update(['billable_id' => $billableId]) === 1;
    }

    public function voidRecovery(int $recoveryId, string $reason, string $at): bool
    {
        return $this->db->table('mod_relical_recoveries')
            ->where('id', $recoveryId)
            ->whereNull('paid_at')
            ->whereNull('voided_at')
            ->update(['voided_at' => $at, 'void_reason' => mb_substr($reason, 0, 255), 'open_key' => null]) === 1;
    }

    public function markRecoveryPaid(int $recoveryId, int $invoiceId, string $at): bool
    {
        return $this->db->table('mod_relical_recoveries')
            ->where('id', $recoveryId)
            ->whereNull('paid_at')
            ->update(['paid_at' => $at, 'invoice_id' => $invoiceId]) === 1;
    }

    public function reopenRecovery(int $recoveryId): bool
    {
        $row = $this->recovery($recoveryId);
        if ($row === null || $row->usedAt !== null || $row->creditedAt !== null) {
            return false;
        }
        try {
            $this->db->table('mod_relical_recoveries')->where('id', $recoveryId)->whereNull('used_at')->whereNull('credited_at')->update(['open_key' => $row->archiveId]);
        } catch (QueryException $e) {
            if (!DuplicateKey::is($e)) {
                throw $e;
            }
            return false;
        }
        return true;
    }

    public function recoveriesForInvoice(int $invoiceId): array
    {
        return self::recoveryRows($this->db->table('mod_relical_recoveries')->where('invoice_id', $invoiceId)->orderBy('id')->get());
    }

    public function unpayRecovery(int $recoveryId, int $invoiceId): bool
    {
        $row = $this->recovery($recoveryId);
        if ($row === null || $row->paidAt === null || $row->invoiceId !== $invoiceId || $row->usedAt !== null || $row->creditedAt !== null) {
            return false;
        }
        $values = ['paid_at' => null, 'invoice_id' => null];
        if ($row->voidedAt !== null) {
            $values['open_key'] = null;
        }
        return $this->db->table('mod_relical_recoveries')
            ->where('id', $recoveryId)
            ->where('invoice_id', $invoiceId)
            ->whereNotNull('paid_at')
            ->whereNull('used_at')
            ->whereNull('credited_at')
            ->update($values) === 1;
    }

    public function unvoidRecovery(int $recoveryId): bool
    {
        $row = $this->recovery($recoveryId);
        if ($row === null || $row->voidedAt === null || $row->paidAt !== null || $row->usedAt !== null || $row->creditedAt !== null) {
            return false;
        }
        try {
            return $this->db->table('mod_relical_recoveries')
                ->where('id', $recoveryId)
                ->whereNotNull('voided_at')
                ->whereNull('paid_at')
                ->whereNull('used_at')
                ->whereNull('credited_at')
                ->update(['voided_at' => null, 'void_reason' => null, 'open_key' => $row->archiveId]) === 1;
        } catch (QueryException $e) {
            if (!DuplicateKey::is($e)) {
                throw $e;
            }
            return false;
        }
    }

    public function voidBilledRecoveries(): array
    {
        return self::recoveryRows($this->db->table('mod_relical_recoveries')
            ->whereNotNull('voided_at')
            ->whereNull('paid_at')
            ->whereNull('used_at')
            ->whereNull('credited_at')
            ->whereNotNull('billable_id')
            ->orderBy('id')
            ->get());
    }

    public function attachRecoveryAddon(int $recoveryId, ?int $from, ?int $addonId): bool
    {
        $query = $this->db->table('mod_relical_recoveries')->where('id', $recoveryId)->whereNull('used_at');
        $query = $from === null ? $query->whereNull('pending_addon_id') : $query->where('pending_addon_id', $from);
        return $query->update(['pending_addon_id' => $addonId]) === 1;
    }

    /**
     * Updates the addon's binding row, or inserts it when there is none.
     * The check reads this transaction's snapshot (MariaDB's REPEATABLE
     * READ), so an overlapping save of the same addon (D2.4) can have
     * inserted the row since: the insert then breaks the primary key and the
     * row is updated instead, as an UPDATE acts on the latest committed row.
     * A plain insert-and-catch rather than Builder::upsert, which the
     * illuminate/database WHMCS bundles may lack (plan 5.3 item 18).
     *
     * @param array<string, mixed> $values
     */
    private function writeBinding(int $addonId, array $values): void
    {
        $rows = $this->db->table('mod_relical_bindings')->where('addon_id', $addonId);
        if ($rows->exists()) {
            $rows->update($values);
            return;
        }
        try {
            $this->db->table('mod_relical_bindings')->insert(['addon_id' => $addonId] + $values);
        } catch (QueryException $e) {
            if (!DuplicateKey::is($e)) {
                throw $e;
            }
            $this->db->table('mod_relical_bindings')->where('addon_id', $addonId)->update($values);
        }
    }

    // ---- rows ----

    /**
     * @param iterable<mixed> $rows
     * @return list<InvoiceItemRow>
     */
    private function items(iterable $rows): array
    {
        $out = [];
        foreach ($rows as $row) {
            $out[] = self::itemRow((array) $row);
        }
        return $out;
    }

    /** @param array<mixed> $r */
    private static function addonRow(array $r): AddonRow
    {
        return new AddonRow(
            id: self::int($r['id']),
            serviceId: self::int($r['hostingid']),
            addonProductId: self::int($r['addonid']),
            clientId: self::int($r['userid']),
            serverId: self::int($r['server']),
            name: self::str($r['name']),
            qty: self::int($r['qty']),
            recurringCents: self::cents($r['recurring'], 'tblhostingaddons.recurring'),
            billingCycle: self::str($r['billingcycle']),
            status: self::str($r['status']),
            regDate: self::date($r['regdate']),
            nextDueDate: self::date($r['nextduedate']),
            nextInvoiceDate: self::date($r['nextinvoicedate']),
            prorataDate: self::date($r['proratadate']),
            terminationDate: self::date($r['termination_date']),
            paymentMethod: self::str($r['paymentmethod']),
        );
    }

    /** @param array<mixed> $r */
    private static function serverRow(array $r): ServerRow
    {
        $secure = strtolower(self::str($r['secure']));
        return new ServerRow(
            id: self::int($r['id']),
            name: self::str($r['name']),
            hostname: self::str($r['hostname']),
            ipAddress: self::str($r['ipaddress']),
            type: self::str($r['type']),
            username: self::str($r['username']),
            encryptedPassword: self::str($r['password']),
            secure: $secure === 'on' || $secure === '1',
            port: $r['port'] === null ? null : self::int($r['port']),
            disabled: self::flag($r['disabled']),
        );
    }

    /** @param array<mixed> $r */
    private static function itemRow(array $r): InvoiceItemRow
    {
        return new InvoiceItemRow(
            id: self::int($r['id']),
            invoiceId: self::int($r['invoiceid']),
            clientId: self::int($r['userid']),
            type: self::str($r['type']),
            relId: self::int($r['relid']),
            description: self::str($r['description']),
            amountCents: self::cents($r['amount'], 'tblinvoiceitems.amount'),
            taxed: self::flag($r['taxed']),
            dueDate: self::date($r['duedate']),
            paymentMethod: self::str($r['paymentmethod']),
            cancelled: self::flag($r['is_cancelled']),
        );
    }

    /** @param array<mixed> $r */
    private static function billableRow(array $r): BillableItemRow
    {
        return new BillableItemRow(
            id: self::int($r['id']),
            clientId: self::int($r['userid']),
            description: self::str($r['description']),
            quantity: self::decimal($r['hours'], 'tblbillableitems.hours'),
            amountCents: self::cents($r['amount'], 'tblbillableitems.amount'),
            invoiceAction: self::int($r['invoiceaction']),
            dueDate: self::date($r['duedate']),
            invoiceCount: self::int($r['invoicecount']),
        );
    }

    /** @param array<mixed> $r */
    private static function currencyRow(array $r): CurrencyRow
    {
        return new CurrencyRow(
            id: self::int($r['id']),
            code: self::str($r['code']),
            rate: self::decimal($r['rate'], 'tblcurrencies.rate'),
            isDefault: self::flag($r['default']),
            prefix: self::str($r['prefix'] ?? ''),
            suffix: self::str($r['suffix'] ?? ''),
            format: isset($r['format']) ? self::int($r['format']) : 1,
        );
    }

    /** @param array<mixed> $r */
    private static function bindingRow(array $r): BindingRow
    {
        return new BindingRow(
            addonId: self::int($r['addon_id']),
            serviceId: self::int($r['service_id']),
            clientId: self::int($r['client_id']),
            serverId: self::int($r['server_id']),
            subscriptionId: $r['subscription_id'] === null ? null : self::int($r['subscription_id']),
            subscriptionName: self::str($r['subscription_name']),
            domainId: $r['domain_id'] === null ? null : self::int($r['domain_id']),
            domainName: self::str($r['domain_name']),
            domainGuid: self::str($r['domain_guid']),
            archiveId: $r['archive_id'] === null ? null : self::str($r['archive_id']),
            state: self::str($r['state']),
            chosenBy: $r['chosen_by'] === null ? null : self::str($r['chosen_by']),
            chosenAt: self::date($r['chosen_at']),
            boundAt: self::date($r['bound_at']),
            updatedAt: self::date($r['updated_at']),
        );
    }

    // ---- values as the drivers return them ----

    private static function int(mixed $value): int
    {
        if (is_int($value)) {
            return $value;
        }
        if (is_string($value) && preg_match('/^-?\d+$/', $value) === 1) {
            return (int) $value;
        }
        if (is_float($value) && floor($value) === $value) {
            return (int) $value;
        }
        throw new \UnexpectedValueException('not a whole number: ' . var_export($value, true));
    }

    private static function str(mixed $value): string
    {
        if ($value === null) {
            return '';
        }
        if (is_scalar($value)) {
            return (string) $value;
        }
        throw new \UnexpectedValueException('not a text value');
    }

    private static function flag(mixed $value): bool
    {
        return $value !== null && $value !== '' && self::int($value) !== 0;
    }

    /** A date or time as stored, or null for WHMCS's empty dates. */
    private static function date(mixed $value): ?string
    {
        $text = self::str($value);
        if ($text === '' || str_starts_with($text, '0000-00-00')) {
            return null;
        }
        return $text;
    }

    /**
     * An exact decimal in integer cents. MariaDB returns a decimal column as
     * a string ("85.00"), SQLite as a number; either way a figure that is not
     * exactly representable in cents is refused, never rounded.
     */
    private static function cents(mixed $value, string $column): int
    {
        $text = self::decimal($value, $column);
        $negative = str_starts_with($text, '-');
        [$whole, $fraction] = array_pad(explode('.', ltrim($text, '-'), 2), 2, '');
        if (strlen($fraction) > 2 || strlen($whole) > 16) {
            throw new \UnexpectedValueException("$column holds $text, which is not an amount in cents");
        }
        $cents = (int) $whole * 100 + (int) str_pad($fraction, 2, '0');
        return $negative ? -$cents : $cents;
    }

    /**
     * An exact decimal string without trailing zeros ("0.05000" → "0.05",
     * "85.00" → "85"), from a string or from the number SQLite returns.
     */
    private static function decimal(mixed $value, string $column): string
    {
        if (is_int($value)) {
            return (string) $value;
        }
        if (is_float($value)) {
            $text = sprintf('%.10F', $value);
            if ((float) $text !== $value) {
                throw new \UnexpectedValueException("$column holds a number with more than ten decimals");
            }
            $value = $text;
        }
        if (!is_string($value) || preg_match('/^-?\d+(?:\.\d+)?$/', $value) !== 1) {
            throw new \UnexpectedValueException("$column holds " . var_export($value, true) . ', which is not a decimal');
        }
        if (str_contains($value, '.')) {
            $value = rtrim(rtrim($value, '0'), '.');
        }
        return $value === '-0' ? '0' : $value;
    }
}
