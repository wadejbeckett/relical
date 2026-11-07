<?php

declare(strict_types=1);

namespace Relical\Whmcs\Tests\Unit\Whmcs;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use WHMCS\Module\Server\Relical\Whmcs\ApiInvoice;
use WHMCS\Module\Server\Relical\Whmcs\InvoiceApi;
use WHMCS\Module\Server\Relical\Whmcs\InvoiceApiException;

/**
 * GetInvoice, UpdateInvoice and AddBillableItem as their API reference
 * pages give them: what is sent, and what is read back.
 */
#[CoversClass(InvoiceApi::class)]
#[CoversClass(ApiInvoice::class)]
final class InvoiceApiTest extends TestCase
{
    /** @var list<array{string, array<string, mixed>}> */
    private array $sent = [];

    /** @param array<string, mixed> $answer */
    private function api(array $answer): InvoiceApi
    {
        return new InvoiceApi(function (string $command, array $values) use ($answer): array {
            $this->sent[] = [$command, $values];

            return $answer;
        });
    }

    public function testReadsTheStatusAndLinesOfGetInvoice(): void
    {
        $invoice = $this->api([
            'result' => 'success', 'invoiceid' => '7', 'status' => 'Unpaid',
            'items' => ['item' => [
                ['id' => '11', 'type' => 'Addon', 'relid' => '201', 'description' => 'Email archiving (01/11/2026 - 30/11/2026)', 'amount' => '85.00', 'taxed' => '1'],
                ['id' => '12', 'type' => 'AgencyDiscount', 'relid' => '0', 'description' => 'Discount', 'amount' => '-8.50', 'taxed' => '0'],
            ]],
        ])->invoice(7);

        self::assertSame([['GetInvoice', ['invoiceid' => 7]]], $this->sent);
        self::assertSame('Unpaid', $invoice->status);
        self::assertFalse($invoice->isPaid());
        self::assertSame([11, 12], $invoice->lineIds());
        self::assertSame(8500, $invoice->lines[0]->amountCents);
        self::assertTrue($invoice->lines[0]->taxed);
        self::assertSame(-850, $invoice->lines[1]->amountCents);
        self::assertSame(201, $invoice->lines[0]->relId);
    }

    public function testAnInvoiceWithoutLines(): void
    {
        self::assertSame([], $this->api(['result' => 'success', 'status' => 'Paid', 'items' => []])->invoice(7)->lines);
    }

    public function testAddsLinesWithTheirAmountsAndTaxFlags(): void
    {
        $this->api(['result' => 'success', 'invoiceid' => '7'])->addLines(7, [
            ['description' => 'one', 'amountCents' => 2000, 'taxed' => true],
            ['description' => 'two', 'amountCents' => 1005, 'taxed' => false],
        ]);

        self::assertSame([['UpdateInvoice', [
            'invoiceid' => 7,
            'newitemdescription' => ['one', 'two'],
            'newitemamount' => ['20.00', '10.05'],
            'newitemtaxed' => [1, 0],
        ]]], $this->sent);
    }

    public function testDeletesLinesAndRaisesBillableItems(): void
    {
        $api = $this->api(['result' => 'success', 'billableid' => '44']);
        $api->deleteLines(7, [11, 12]);
        self::assertSame(44, $api->addBillableItem(301, 'text', 2000));

        self::assertSame([
            ['UpdateInvoice', ['invoiceid' => 7, 'deletelineids' => [11, 12]]],
            ['AddBillableItem', ['clientid' => 301, 'description' => 'text', 'amount' => '20.00', 'unit' => 'quantity', 'quantity' => 1, 'invoiceaction' => 'nextcron']],
        ], $this->sent);
    }

    public function testNothingIsSentForNoLines(): void
    {
        $api = $this->api(['result' => 'success']);
        $api->addLines(7, []);
        $api->deleteLines(7, []);
        self::assertSame([], $this->sent);
    }

    public function testAnErrorResultThrows(): void
    {
        $this->expectException(InvoiceApiException::class);
        $this->expectExceptionMessage('UpdateInvoice for invoice or client 7 failed: Invoice ID Not Found');
        $this->api(['result' => 'error', 'message' => 'Invoice ID Not Found'])->deleteLines(7, [1]);
    }

    public function testAnAmountNotExactToTheCentThrows(): void
    {
        $this->expectException(InvoiceApiException::class);
        $this->api(['result' => 'success', 'status' => 'Unpaid', 'items' => ['item' => [
            ['id' => '1', 'type' => '', 'relid' => '0', 'description' => 'x', 'amount' => '10.005', 'taxed' => '0'],
        ]]])->invoice(7);
    }

    public function testAZeroOrNegativeLineIsRefusedBeforeAnythingIsSent(): void
    {
        try {
            $this->api(['result' => 'success'])->addLines(7, [['description' => 'x', 'amountCents' => 0, 'taxed' => false]]);
            self::fail('a zero line was sent');
        } catch (\InvalidArgumentException) {
            self::assertSame([], $this->sent);
        }
    }
}
