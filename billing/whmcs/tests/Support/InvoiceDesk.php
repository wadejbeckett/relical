<?php

declare(strict_types=1);

namespace Relical\Whmcs\Tests\Support;

use Illuminate\Database\Connection;
use Relical\Whmcs\Tests\Stubs\LocalApi;
use WHMCS\Module\Server\Relical\Billing\Blocks;
use WHMCS\Module\Server\Relical\Billing\Reading;
use WHMCS\Module\Server\Relical\Billing\ReadingStore;
use WHMCS\Module\Server\Relical\Billing\TermsStore;
use WHMCS\Module\Server\Relical\Whmcs\BindingRow;
use WHMCS\Module\Server\Relical\Whmcs\CapsuleRepository;

/**
 * WHMCS's invoices for the storage charge tests, on the WHMCS-shaped
 * SQLite tables: Email Archiving addons with their bindings and readings,
 * invoices with each addon's own line in the shape observed on a WHMCS
 * installation (type Addon, relid the addon, duedate the period start,
 * the period closing the description in the configured date format;
 * plan 5.2), and the three API commands the module calls, answered from
 * those tables as WHMCS documents them:
 *
 * - GetInvoice: status and lines (id, type, relid, description, amount,
 *   taxed), no due dates;
 * - UpdateInvoice: newitemdescription[], newitemamount[], newitemtaxed[]
 *   become untyped lines; deletelineids[] removes lines; the totals are
 *   recalculated; the status is left as it was;
 * - AddBillableItem: a row of tblbillableitems, its id as billableid
 *   (refused unless it is one of quantity, invoiced on the next cron);
 *   invoiceBillables() is WHMCS's next cron run invoicing them.
 *
 * $beforeUpdate runs inside UpdateInvoice before anything is written (a
 * slow hook, a process that dies), $refuseDeleteOnPaid makes WHMCS keep
 * lines on a Paid invoice, $refuseDelete makes it keep lines on any
 * invoice, $storedDescription changes the text WHMCS stores for a new
 * line, and $failGetInvoiceAfterUpdate makes the process die after the
 * lines were added and before they are read back. $afterUpdate runs
 * inside UpdateInvoice once its lines are written, and $beforeBillable
 * inside AddBillableItem before the billable item is written (a slow
 * hook between two calls).
 */
final class InvoiceDesk
{
    public const CLIENT = 301;
    public const OTHER_CLIENT = 302;
    public const CURRENCY = 'XTS';
    public const GB = 1_000_000_000;
    /** 141.7 GB: two blocks. */
    public const TWO = 141_733_920_768;
    /** Just over 200 GB: three blocks. */
    public const THREE = 200_000_000_001;

    private const GUIDS = [
        'example.test' => '6f1c2d3e-4b5a-4c6d-8e7f-9a0b1c2d3e4f',
        'shop.example.test' => '0a1b2c3d-4e5f-4a6b-8c7d-9e0f1a2b3c4d',
        'mail.example.test' => '4d5e6f7a-8b9c-4d0e-9f1a-2b3c4d5e6f7a',
        'blog.example.test' => '7b8c9d0e-1f2a-4b3c-8d4e-5f6a7b8c9d0e',
    ];

    public readonly int $product;

    /** @var (\Closure(array<string, mixed>): void)|null */
    public ?\Closure $beforeUpdate = null;

    public bool $refuseDeleteOnPaid = false;

    public bool $refuseDelete = false;

    /** @var (\Closure(string): string)|null */
    public ?\Closure $storedDescription = null;

    public bool $failGetInvoiceAfterUpdate = false;

    /** @var (\Closure(array<string, mixed>): void)|null */
    public ?\Closure $afterUpdate = null;

    /** @var (\Closure(array<string, mixed>): void)|null */
    public ?\Closure $beforeBillable = null;

    private bool $updated = false;

    private readonly \DateTimeZone $zone;

    public function __construct(private readonly Connection $db, private readonly \Closure $now)
    {
        $this->zone = new \DateTimeZone(date_default_timezone_get());
        $currency = WhmcsTables::insert($db, 'tblcurrencies', ['code' => self::CURRENCY, 'rate' => '1.00000', 'default' => 1]);
        WhmcsTables::insert($db, 'tblclients', ['id' => self::CLIENT, 'currency' => $currency]);
        WhmcsTables::insert($db, 'tblclients', ['id' => self::OTHER_CLIENT, 'currency' => $currency]);
        WhmcsTables::insert($db, 'tblconfiguration', ['setting' => 'DateFormat', 'value' => 'DD/MM/YYYY']);
        $this->product = WhmcsTables::insert($db, 'tbladdons', [
            'name' => 'Email archiving', 'billingcycle' => 'recurring', 'type' => 'other', 'module' => 'relical', 'prorate' => 1,
        ]);
        $this->settings([
            'archive_addon_id' => (string) $this->product,
            'archive_block_price' => '10.00',
            'archive_block_gb' => '100',
            'archive_floor_blocks' => '1',
        ]);
        $this->script();
    }

    /** @param array<string, string> $values the addon module's settings, as saved */
    public function settings(array $values): void
    {
        foreach ($values as $setting => $value) {
            $this->db->table('tbladdonmodules')->where('module', 'relicalbilling')->where('setting', $setting)->delete();
            WhmcsTables::insert($this->db, 'tbladdonmodules', ['module' => 'relicalbilling', 'setting' => $setting, 'value' => $value]);
        }
    }

    /** The settings frozen into terms at a moment (an administrator's save). */
    public function freezeTerms(string $local): void
    {
        $at = new \DateTimeImmutable($local, $this->zone);
        (new TermsStore($this->db, new CapsuleRepository($this->db), static fn (): \DateTimeImmutable => $at))->sync('admin:1');
    }

    /**
     * An Email Archiving addon on its own hosting service, not yet bound.
     */
    public function addon(string $domain, string $regDate, string $nextDue, string $cycle = 'Monthly', int $client = self::CLIENT, int $recurring = 8500): int
    {
        $service = WhmcsTables::insert($this->db, 'tblhosting', [
            'userid' => $client, 'packageid' => 3, 'server' => 0, 'domain' => $domain,
            'paymentmethod' => 'banktransfer', 'billingcycle' => $cycle, 'nextduedate' => $nextDue, 'domainstatus' => 'Active',
        ]);

        return WhmcsTables::insert($this->db, 'tblhostingaddons', [
            'hostingid' => $service, 'addonid' => $this->product, 'userid' => $client, 'server' => 1,
            'name' => '', 'recurring' => sprintf('%d.%02d', intdiv($recurring, 100), $recurring % 100),
            'billingcycle' => $cycle, 'status' => 'Active', 'paymentmethod' => 'banktransfer',
            'regdate' => $regDate, 'nextduedate' => $nextDue, 'nextinvoicedate' => $nextDue,
        ]);
    }

    /** The addon's binding (CreateAccount found the domain). */
    public function bind(int $addon, string $domain): void
    {
        $row = (array) $this->db->table('tblhostingaddons')->where('id', $addon)->first();
        (new CapsuleRepository($this->db))->saveBinding(new BindingRow(
            $addon,
            (int) $row['hostingid'],
            (int) $row['userid'],
            1,
            17,
            $domain,
            17,
            $domain,
            self::GUIDS[$domain],
            null,
            BindingRow::BOUND,
        ));
    }

    public function setNextDue(int $addon, string $day): void
    {
        $this->db->table('tblhostingaddons')->where('id', $addon)->update(['nextduedate' => $day, 'nextinvoicedate' => $day]);
    }

    public function read(int $addon, string $local, int $bytes, string $owner = Blocks::OWNER_PROVIDER): void
    {
        $at = new \DateTimeImmutable($local, $this->zone);
        $this->store()->keep($addon, Reading::measured($bytes, $owner, $at, $at, $this->zone));
    }

    public function assume(int $addon, string $local, ?string $owner = Blocks::OWNER_PROVIDER): void
    {
        $this->store()->keep($addon, Reading::assumed($owner, new \DateTimeImmutable($local, $this->zone), $this->zone));
    }

    /** Every day from $from to $to carries the last figure (reads failed). */
    public function carry(int $addon, string $from, string $to): void
    {
        for ($day = $from; strcmp($day, $to) <= 0; $day = (new \DateTimeImmutable($day))->modify('+1 day')->format('Y-m-d')) {
            $this->store()->carryTo($addon, $day, new \DateTimeImmutable($day . ' 00:05', $this->zone));
        }
    }

    /**
     * A new invoice carrying each addon's own line for its period, as WHMCS
     * creates it before the InvoiceCreation hook runs.
     *
     * @param list<array{addon: int, from: string, to: string, amount?: int, taxed?: bool, domain?: string}> $lines
     */
    public function invoice(string $date, array $lines, string $status = 'Unpaid', int $client = self::CLIENT): int
    {
        $invoice = WhmcsTables::insert($this->db, 'tblinvoices', [
            'userid' => $client, 'date' => $date, 'duedate' => $lines[0]['from'] ?? $date, 'status' => $status,
            'subtotal' => '0.00', 'credit' => '0.00', 'tax' => '0.00', 'tax2' => '0.00', 'total' => '0.00',
            'taxrate' => '0.000', 'taxrate2' => '0.000', 'paymentmethod' => 'banktransfer',
        ]);
        foreach ($lines as $line) {
            $amount = $line['amount'] ?? 8500;
            WhmcsTables::insert($this->db, 'tblinvoiceitems', [
                'invoiceid' => $invoice,
                'userid' => $client,
                'type' => 'Addon',
                'relid' => $line['addon'],
                'description' => sprintf(
                    'Hosting - %s - Email archiving (%s - %s)',
                    $line['domain'] ?? 'example.test',
                    self::shown($line['from']),
                    self::shown($line['to'])
                ),
                'amount' => self::decimal($amount),
                'taxed' => ($line['taxed'] ?? false) ? 1 : 0,
                'duedate' => $line['from'],
                'paymentmethod' => 'banktransfer',
            ]);
        }
        $this->retotal($invoice);

        return $invoice;
    }

    /**
     * The addon's status set as WHMCS sets it when the addon ends (or any
     * other status), with the termination date WHMCS records, if any.
     */
    public function setAddonStatus(int $addon, string $status, ?string $terminationDate = null): void
    {
        $this->db->table('tblhostingaddons')->where('id', $addon)->update([
            'status' => $status,
            'termination_date' => $terminationDate ?? '0000-00-00',
        ]);
    }

    /**
     * WHMCS's next cron run for the client's billable items that are to be
     * invoiced then: one invoice carrying each as a line of type Item, relid
     * the billable item's id, its description and amount; each is counted
     * as invoiced. The invoice's id, or null when there was nothing to
     * invoice. InvoiceCreation is not fired here.
     */
    /**
     * @param (\Closure(string): string)|null $text the line text WHMCS writes for a billable item's text
     */
    public function invoiceBillables(string $date, int $client = self::CLIENT, ?\Closure $text = null): ?int
    {
        $due = $this->db->table('tblbillableitems')->where('userid', $client)->where('invoiceaction', 1)->where('invoicecount', 0)->orderBy('id')->get();
        if (count($due) === 0) {
            return null;
        }
        $invoice = WhmcsTables::insert($this->db, 'tblinvoices', [
            'userid' => $client, 'date' => $date, 'duedate' => $date, 'status' => 'Unpaid',
            'subtotal' => '0.00', 'credit' => '0.00', 'tax' => '0.00', 'tax2' => '0.00', 'total' => '0.00',
            'taxrate' => '0.000', 'taxrate2' => '0.000', 'paymentmethod' => 'banktransfer',
        ]);
        foreach ($due as $row) {
            $r = (array) $row;
            WhmcsTables::insert($this->db, 'tblinvoiceitems', [
                'invoiceid' => $invoice, 'userid' => $client, 'type' => 'Item', 'relid' => (int) $r['id'],
                'description' => $text === null ? (string) $r['description'] : $text((string) $r['description']),
                'amount' => self::decimal(self::cents($r['amount'])), 'taxed' => 0, 'duedate' => $date, 'paymentmethod' => 'banktransfer',
            ]);
            $this->db->table('tblbillableitems')->where('id', (int) $r['id'])->update(['invoicecount' => 1]);
        }
        $this->retotal($invoice);

        return $invoice;
    }

    public function deleteBillable(int $billableId): void
    {
        $this->db->table('tblbillableitems')->where('id', $billableId)->delete();
    }

    public function setStatus(int $invoice, string $status): void
    {
        $this->db->table('tblinvoices')->where('id', $invoice)->update(['status' => $status]);
    }

    /** @return list<array{id: int, type: string, description: string, cents: int}> */
    public function lines(int $invoice): array
    {
        $out = [];
        foreach ($this->db->table('tblinvoiceitems')->where('invoiceid', $invoice)->orderBy('id')->get() as $row) {
            $r = (array) $row;
            $out[] = ['id' => (int) $r['id'], 'type' => (string) $r['type'], 'description' => (string) $r['description'], 'cents' => self::cents($r['amount'])];
        }

        return $out;
    }

    /** @return array<string, int> the storage lines (untyped): description => cents */
    public function storage(int $invoice): array
    {
        $out = [];
        foreach ($this->lines($invoice) as $line) {
            if ($line['type'] === '') {
                $out[$line['description']] = $line['cents'];
            }
        }

        return $out;
    }

    public function total(int $invoice): int
    {
        return self::cents($this->db->table('tblinvoices')->where('id', $invoice)->value('total'));
    }

    /** @return list<array{id: int, description: string, cents: int}> */
    public function billables(): array
    {
        $out = [];
        foreach ($this->db->table('tblbillableitems')->orderBy('id')->get() as $row) {
            $r = (array) $row;
            $out[] = ['id' => (int) $r['id'], 'description' => (string) $r['description'], 'cents' => self::cents($r['amount'])];
        }

        return $out;
    }

    /**
     * Moves lines to another invoice keeping their ids (a split).
     *
     * @param list<int> $itemIds
     */
    public function moveLines(array $itemIds, int $toInvoice): void
    {
        $this->db->table('tblinvoiceitems')->whereIn('id', $itemIds)->update(['invoiceid' => $toInvoice]);
    }

    /**
     * Copies a line to another invoice under a new id and deletes the old
     * one (a split or merge that replaces items); the new id.
     */
    public function replaceLine(int $itemId, int $toInvoice): int
    {
        $row = (array) $this->db->table('tblinvoiceitems')->where('id', $itemId)->first();
        unset($row['id']);
        $row['invoiceid'] = $toInvoice;
        $this->db->table('tblinvoiceitems')->where('id', $itemId)->delete();
        /** @var array<string, scalar|null> $row */
        return WhmcsTables::insert($this->db, 'tblinvoiceitems', $row);
    }

    /** An untyped line an administrator adds to an invoice by hand; its id. */
    public function manualLine(int $invoice, string $description, int $cents): int
    {
        $userid = (int) $this->db->table('tblinvoices')->where('id', $invoice)->value('userid');
        $id = WhmcsTables::insert($this->db, 'tblinvoiceitems', [
            'invoiceid' => $invoice, 'userid' => $userid, 'type' => '', 'relid' => 0,
            'description' => $description, 'amount' => self::decimal($cents), 'taxed' => 0, 'paymentmethod' => 'banktransfer',
        ]);
        $this->retotal($invoice);

        return $id;
    }

    public function deleteLine(int $itemId): void
    {
        $this->db->table('tblinvoiceitems')->where('id', $itemId)->delete();
    }

    public static function shown(string $day): string
    {
        [$y, $m, $d] = explode('-', $day);

        return "$d/$m/$y";
    }

    private function store(): ReadingStore
    {
        return new ReadingStore($this->db, $this->zone);
    }

    private function retotal(int $invoice): void
    {
        $sum = 0;
        foreach ($this->lines($invoice) as $line) {
            $sum += $line['cents'];
        }
        $this->db->table('tblinvoices')->where('id', $invoice)->update(['subtotal' => self::decimal($sum), 'total' => self::decimal($sum)]);
    }

    private function script(): void
    {
        LocalApi::answer('GetInvoice', function (array $values): array {
            if ($this->updated && $this->failGetInvoiceAfterUpdate) {
                $this->updated = false;
                throw new \RuntimeException('the PHP process stopped');
            }
            $id = (int) $values['invoiceid'];
            $invoice = $this->db->table('tblinvoices')->where('id', $id)->first();
            if ($invoice === null) {
                return ['result' => 'error', 'message' => 'Invoice ID Not Found'];
            }
            $items = [];
            foreach ($this->db->table('tblinvoiceitems')->where('invoiceid', $id)->orderBy('id')->get() as $row) {
                $r = (array) $row;
                $items[] = [
                    'id' => (string) $r['id'], 'type' => (string) $r['type'], 'relid' => (string) $r['relid'],
                    'description' => (string) $r['description'], 'amount' => self::decimal(self::cents($r['amount'])),
                    'taxed' => (string) $r['taxed'],
                ];
            }

            return ['result' => 'success', 'invoiceid' => (string) $id, 'status' => (string) ((array) $invoice)['status'], 'items' => ['item' => $items]];
        });
        LocalApi::answer('UpdateInvoice', function (array $values): array {
            if ($this->beforeUpdate !== null) {
                ($this->beforeUpdate)($values);
            }
            $id = (int) $values['invoiceid'];
            $invoice = (array) $this->db->table('tblinvoices')->where('id', $id)->first();
            if ($invoice === []) {
                return ['result' => 'error', 'message' => 'Invoice ID Not Found'];
            }
            $delete = $values['deletelineids'] ?? [];
            if (is_array($delete) && $delete !== []) {
                if ($this->refuseDelete || ($this->refuseDeleteOnPaid && $invoice['status'] === 'Paid')) {
                    return ['result' => 'error', 'message' => 'Paid invoices cannot be changed'];
                }
                $this->db->table('tblinvoiceitems')->where('invoiceid', $id)->whereIn('id', $delete)->delete();
            }
            $descriptions = $values['newitemdescription'] ?? [];
            foreach (is_array($descriptions) ? $descriptions : [] as $i => $description) {
                WhmcsTables::insert($this->db, 'tblinvoiceitems', [
                    'invoiceid' => $id, 'userid' => (int) $invoice['userid'], 'type' => '', 'relid' => 0,
                    'description' => $this->storedDescription === null ? (string) $description : ($this->storedDescription)((string) $description), 'amount' => (string) $values['newitemamount'][$i],
                    'taxed' => (int) $values['newitemtaxed'][$i], 'paymentmethod' => (string) $invoice['paymentmethod'],
                ]);
                $this->updated = true;
            }
            $this->retotal($id);
            if ($this->afterUpdate !== null) {
                ($this->afterUpdate)($values);
            }

            return ['result' => 'success', 'invoiceid' => (string) $id];
        });
        LocalApi::answer('AddBillableItem', function (array $values): array {
            if ($this->beforeBillable !== null) {
                ($this->beforeBillable)($values);
            }
            if (($values['invoiceaction'] ?? null) !== 'nextcron' || ($values['unit'] ?? null) !== 'quantity' || ($values['quantity'] ?? null) !== 1) {
                return ['result' => 'error', 'message' => 'the module raises one of quantity, invoiced on the next cron run'];
            }
            $id = WhmcsTables::insert($this->db, 'tblbillableitems', [
                'userid' => (int) $values['clientid'], 'description' => (string) $values['description'],
                'hours' => '1.00', 'amount' => (string) $values['amount'], 'invoiceaction' => 1,
                'duedate' => ($this->now)()->format('Y-m-d'),
            ]);

            return ['result' => 'success', 'billableid' => (string) $id];
        });
    }

    private static function cents(mixed $value): int
    {
        $text = is_float($value) ? sprintf('%.2F', $value) : (string) $value;
        [$whole, $fraction] = array_pad(explode('.', $text, 2), 2, '');

        return (int) $whole * 100 + (int) str_pad(substr($fraction, 0, 2), 2, '0');
    }

    private static function decimal(int $cents): string
    {
        return sprintf('%d.%02d', intdiv($cents, 100), $cents % 100);
    }
}
