<?php

declare(strict_types=1);

namespace Relical\Whmcs\Tests\Module;

use Illuminate\Database\Connection;
use Relical\Whmcs\Tests\Stubs\HookRegistry;
use Relical\Whmcs\Tests\Support\InvoiceDesk;
use Relical\Whmcs\Tests\Support\SqliteCapsule;
use WHMCS\Module\Server\Relical\Api\HttpTransportInterface;
use WHMCS\Module\Server\Relical\Billing\ChargeLedger;
use WHMCS\Module\Server\Relical\Billing\ChargeRow;
use WHMCS\Module\Server\Relical\Support\Factory;
use WHMCS\Module\Server\Relical\Whmcs\Schema;

/**
 * Base of the storage charge tests (plan W14): WHMCS-shaped invoices on
 * SQLite (InvoiceDesk), the module's tables, the hooks hooks.php
 * registers, and a clock the test moves. Plesk is never called on this
 * path: the transport seam fails the test if anything asks for it.
 */
abstract class StorageTestCase extends ModuleTestCase
{
    protected const ZONE = 'Europe/Berlin';

    protected const TWO = InvoiceDesk::TWO;
    protected const THREE = InvoiceDesk::THREE;

    protected Connection $db;

    protected InvoiceDesk $desk;

    protected \DateTimeImmutable $now;

    private string $previousZone;

    protected function setUp(): void
    {
        parent::setUp();
        $this->previousZone = date_default_timezone_get();
        date_default_timezone_set(self::ZONE);
        $this->db = SqliteCapsule::connection();
        Schema::install($this->db);
        $this->now = new \DateTimeImmutable('2026-10-01 09:00');
        Factory::$clock = fn (): \DateTimeImmutable => $this->now;
        Factory::$transportFactory = static function (): HttpTransportInterface {
            throw new \LogicException('the storage charge called Plesk');
        };
        $this->desk = new InvoiceDesk($this->db, fn (): \DateTimeImmutable => $this->now);
        $this->desk->freezeTerms('2026-10-01 09:00');
        $this->loadHooks();
    }

    protected function tearDown(): void
    {
        date_default_timezone_set($this->previousZone);
        parent::tearDown();
    }

    protected function at(string $local): void
    {
        $this->now = new \DateTimeImmutable($local);
    }

    protected function later(string $modify): void
    {
        $this->now = $this->now->modify($modify);
    }

    /** WHMCS creates the invoice and fires InvoiceCreation. */
    protected function create(int $invoice): void
    {
        self::assertSame([null], HookRegistry::fire('InvoiceCreation', ['invoiceid' => $invoice, 'source' => 'autogen', 'user' => 'system', 'status' => 'Unpaid']));
    }

    protected function cancel(int $invoice): void
    {
        $this->desk->setStatus($invoice, 'Cancelled');
        HookRegistry::fire('InvoiceCancelled', ['invoiceid' => $invoice]);
    }

    protected function reopen(int $invoice): void
    {
        $this->desk->setStatus($invoice, 'Unpaid');
        HookRegistry::fire('InvoiceUnpaid', ['invoiceid' => $invoice]);
    }

    protected function cron(): void
    {
        HookRegistry::fire('AfterCronJob', []);
    }

    protected function ledger(): ChargeLedger
    {
        return new ChargeLedger($this->db, new \DateTimeZone(self::ZONE));
    }

    /** @return list<ChargeRow> */
    protected function rows(int $addon): array
    {
        return $this->ledger()->rows($addon);
    }

    /** @return list<string> the kinds of the differences recorded, in order */
    protected function differenceKinds(): array
    {
        return array_map('strval', $this->db->table('mod_relical_differences')->orderBy('id')->pluck('kind')->all());
    }

    /** @return list<string> */
    protected function differenceDetails(string $kind): array
    {
        return array_map('strval', $this->db->table('mod_relical_differences')->where('kind', $kind)->orderBy('id')->pluck('detail')->all());
    }

    /**
     * An addon of example.test ordered on 3 November (no storage on the
     * order invoice: no binding yet), paid, bound, assumed on the
     * provider's storage and measured at 141.7 GB on 4 November.
     */
    protected function orderedAddon(string $domain = 'example.test'): int
    {
        $addon = $this->desk->addon($domain, '2026-11-03', '2026-11-03');
        $this->at('2026-11-03 09:00');
        $order = $this->desk->invoice('2026-11-03', [['addon' => $addon, 'from' => '2026-11-03', 'to' => '2026-12-02', 'domain' => $domain]]);
        $this->create($order);
        self::assertSame([], $this->desk->storage($order), 'no binding yet: no storage on the order invoice');
        $this->desk->setStatus($order, 'Paid');
        $this->desk->setNextDue($addon, '2026-12-03');
        $this->desk->bind($addon, $domain);
        $this->desk->assume($addon, '2026-11-03 10:00');
        $this->desk->read($addon, '2026-11-04 03:40', self::TWO);

        return $addon;
    }

    /** The renewal invoice of 26 November for 03/12-02/01, created. */
    protected function renewal(int $addon, string $status = 'Unpaid'): int
    {
        $this->at('2026-11-26 00:10');
        $invoice = $this->desk->invoice('2026-11-26', [['addon' => $addon, 'from' => '2026-12-03', 'to' => '2027-01-02']], $status);
        $this->create($invoice);

        return $invoice;
    }

    protected const ADVANCE_DEC = 'Email archiving storage for example.test: 200 GB, 03/12/2026 - 02/01/2027';
    protected const TOPUP_NOV = 'Email archiving storage for example.test: additional 200 GB used, 03/11/2026 - 02/12/2026';
}
