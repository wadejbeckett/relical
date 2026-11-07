<?php

// SPDX-License-Identifier: GPL-3.0-or-later

declare(strict_types=1);

namespace WHMCS\Module\Server\Relical\Whmcs;

use WHMCS\Module\Server\Relical\Billing\Money;

/**
 * The WHMCS API commands the storage charge uses, through localAPI
 * (https://developers.whmcs.com/api/internal-api/): GetInvoice,
 * UpdateInvoice and AddBillableItem. The module changes WHMCS's invoices
 * only through these, never by writing its tables (plan D3.5).
 *
 * An answer whose result is not "success" throws InvoiceApiException; so
 * does one this class cannot read. Amounts go out as WHMCS's decimal
 * strings and come back as integer cents.
 */
final class InvoiceApi
{
    /** @var \Closure(string, array<string, mixed>): array<string, mixed> */
    private readonly \Closure $call;

    /**
     * @param (\Closure(string, array<string, mixed>): array<string, mixed>)|null $call localAPI() when null
     */
    public function __construct(?\Closure $call = null)
    {
        $this->call = $call ?? static fn (string $command, array $values): array => localAPI($command, $values);
    }

    /**
     * The invoice as GetInvoice gives it: its status and its lines
     * (https://developers.whmcs.com/api-reference/getinvoice/).
     */
    public function invoice(int $invoiceId): ApiInvoice
    {
        $answer = $this->send('GetInvoice', ['invoiceid' => $invoiceId]);
        $status = $answer['status'] ?? null;
        if (!is_string($status) || $status === '') {
            throw new InvoiceApiException('GetInvoice gave no status for invoice #' . $invoiceId);
        }
        $items = $answer['items'] ?? [];
        if (is_array($items) && array_key_exists('item', $items)) {
            $items = $items['item'];
        }
        if (!is_array($items)) {
            throw new InvoiceApiException('GetInvoice gave lines of invoice #' . $invoiceId . ' that cannot be read');
        }
        $lines = [];
        foreach ($items as $item) {
            if (!is_array($item)) {
                throw new InvoiceApiException('GetInvoice gave a line of invoice #' . $invoiceId . ' that cannot be read');
            }
            $lines[] = new ApiInvoiceLine(
                self::whole($item['id'] ?? null, 'id'),
                self::text($item['type'] ?? ''),
                self::whole($item['relid'] ?? 0, 'relid'),
                self::text($item['description'] ?? ''),
                self::cents($item['amount'] ?? null),
                in_array(self::text($item['taxed'] ?? '0'), ['1', 'true'], true),
            );
        }

        return new ApiInvoice($invoiceId, $status, $lines);
    }

    /**
     * Adds lines to an invoice with UpdateInvoice's newitemdescription[],
     * newitemamount[] and newitemtaxed[]
     * (https://developers.whmcs.com/api-reference/updateinvoice/).
     *
     * @param list<array{description: string, amountCents: int, taxed: bool}> $lines
     */
    public function addLines(int $invoiceId, array $lines): void
    {
        if ($lines === []) {
            return;
        }
        $values = ['invoiceid' => $invoiceId, 'newitemdescription' => [], 'newitemamount' => [], 'newitemtaxed' => []];
        foreach ($lines as $i => $line) {
            if ($line['amountCents'] < 1) {
                throw new \InvalidArgumentException('A storage line is above zero: ' . $line['amountCents']);
            }
            $values['newitemdescription'][$i] = $line['description'];
            $values['newitemamount'][$i] = Money::format($line['amountCents']);
            $values['newitemtaxed'][$i] = $line['taxed'] ? 1 : 0;
        }
        $this->send('UpdateInvoice', $values);
    }

    /**
     * Removes lines with UpdateInvoice's deletelineids[].
     *
     * @param list<int> $itemIds
     */
    public function deleteLines(int $invoiceId, array $itemIds): void
    {
        if ($itemIds === []) {
            return;
        }
        $this->send('UpdateInvoice', ['invoiceid' => $invoiceId, 'deletelineids' => array_values($itemIds)]);
    }

    /**
     * A billable item for the client, one of quantity at the whole amount,
     * invoiced on the next cron run, in the client's own currency
     * (AddBillableItem takes no currency,
     * https://developers.whmcs.com/api-reference/addbillableitem/); its id.
     */
    public function addBillableItem(int $clientId, string $description, int $amountCents): int
    {
        if ($amountCents < 1) {
            throw new \InvalidArgumentException('A billable item is above zero: ' . $amountCents);
        }
        $answer = $this->send('AddBillableItem', [
            'clientid' => $clientId,
            'description' => $description,
            'amount' => Money::format($amountCents),
            'unit' => 'quantity',
            'quantity' => 1,
            'invoiceaction' => 'nextcron',
        ]);

        return self::whole($answer['billableid'] ?? null, 'billableid');
    }

    /**
     * @param array<string, mixed> $values
     * @return array<string, mixed>
     */
    private function send(string $command, array $values): array
    {
        $answer = ($this->call)($command, $values);
        if (($answer['result'] ?? null) !== 'success') {
            $message = $answer['message'] ?? 'no message';
            throw new InvoiceApiException(sprintf(
                '%s for invoice or client %s failed: %s',
                $command,
                (string) ($values['invoiceid'] ?? $values['clientid'] ?? '?'),
                is_scalar($message) ? (string) $message : 'no message'
            ));
        }

        return $answer;
    }

    private static function whole(mixed $value, string $field): int
    {
        if (is_int($value)) {
            return $value;
        }
        if (is_string($value) && preg_match('/^[0-9]{1,18}$/D', $value) === 1) {
            return (int) $value;
        }
        throw new InvoiceApiException('WHMCS gave a ' . $field . ' that is not a whole number');
    }

    private static function text(mixed $value): string
    {
        if (is_string($value)) {
            return $value;
        }
        if (is_int($value) || is_bool($value)) {
            return $value === true ? '1' : (string) (int) $value;
        }
        throw new InvoiceApiException('WHMCS gave a value that is not text');
    }

    private static function cents(mixed $value): int
    {
        if (is_int($value)) {
            return $value * 100;
        }
        if (!is_string($value) || preg_match('/^(-?)([0-9]{1,16})(?:\.([0-9]{1,2}))?$/D', $value, $m) !== 1) {
            throw new InvoiceApiException('WHMCS gave an amount that is not exact to the cent');
        }
        $cents = (int) $m[2] * 100 + (int) str_pad($m[3] ?? '', 2, '0');

        return $m[1] === '-' ? -$cents : $cents;
    }
}
