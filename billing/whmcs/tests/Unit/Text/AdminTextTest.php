<?php

declare(strict_types=1);

namespace Relical\Whmcs\Tests\Unit\Text;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use WHMCS\Module\Server\Relical\Reconcile\Difference;
use WHMCS\Module\Server\Relical\Text\AdminText;
use WHMCS\Module\Server\Relical\Whmcs\CurrencyRow;

/**
 * The reconciliation's text for the administrator (plan D4): amounts as
 * WHMCS writes the currency, sizes in decimal GB, the groups in the order
 * of D4 with their titles, and the paused notice first.
 */
#[CoversClass(AdminText::class)]
#[CoversClass(Difference::class)]
final class AdminTextTest extends TestCase
{
    public function testAmountsAreWrittenAsWhmcsWritesTheCurrency(): void
    {
        $zar = new CurrencyRow(1, 'ZAR', '1', true, 'R', ' ZAR');
        $eur = new CurrencyRow(2, 'EUR', '0.05', false, '€');
        self::assertSame('R95', AdminText::money(9500, 'ZAR', $zar));
        self::assertSame('R1,320', AdminText::money(132000, 'ZAR', $zar));
        self::assertSame('R8.50', AdminText::money(850, 'ZAR', $zar));
        self::assertSame('€0.50', AdminText::money(50, 'EUR', $eur));
        self::assertSame('€0.05', AdminText::money(5, 'EUR', $eur));
        // No prefix, or the row of another currency: the code.
        self::assertSame('95 XTE', AdminText::money(9500, 'XTE', new CurrencyRow(3, 'XTE', '2', false)));
        self::assertSame('10 EUR', AdminText::money(1000, 'EUR', $zar));
        self::assertSame('0 ZAR', AdminText::money(0, 'ZAR'));
    }

    public function testANegativeAmountIsRefused(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        AdminText::money(-1, 'ZAR');
    }

    public function testSizesAreDecimalGbToOneDecimal(): void
    {
        self::assertSame('40 GB', AdminText::size(40_000_000_000));
        self::assertSame('141.7 GB', AdminText::size(141_733_920_768));
        self::assertSame('0 GB', AdminText::size(0));
        self::assertSame('0.1 GB', AdminText::size(50_000_000));
        self::assertSame('1,205.3 GB', AdminText::size(1_205_300_000_000));
    }

    public function testTheLinesOfExampleNine(): void
    {
        self::assertSame(
            'shop.example.test (40 GB on our storage) - R95 a month not billed',
            AdminText::unbilled('shop.example.test', true, 40_000_000_000, 'R95')
        );
        self::assertSame(
            'blog.example.test (client\'s own storage) - R85 a month not billed',
            AdminText::unbilled('blog.example.test', false, 7_000_000_000, 'R85')
        );
        self::assertSame(
            'blog.example.test (client\'s own storage) - not billed; no price',
            AdminText::unbilled('blog.example.test', false, 0, null, 'no price')
        );
    }

    public function testTheBodyListsTheGroupsInOrderWithTheirTitlesOnce(): void
    {
        $body = AdminText::body([
            ['group' => 1, 'line' => 'shop.example.test (40 GB on our storage) - R95 a month not billed'],
            ['group' => 1, 'line' => 'blog.example.test (client\'s own storage) - R85 a month not billed'],
            ['group' => 14, 'line' => "InvoicePaid: a fault\nover two lines"],
        ], false);

        self::assertSame(
            "Archived with no WHMCS add-on: shop.example.test (40 GB on our storage) - R95 a month not billed\n"
            . "blog.example.test (client's own storage) - R85 a month not billed\n"
            . "\n"
            . "Errors caught in hooks: InvoicePaid: a fault over two lines\n",
            $body
        );
    }

    public function testPausedBillingComesFirst(): void
    {
        $body = AdminText::body([['group' => 3, 'line' => 'a line']], true);

        self::assertSame(AdminText::paused() . "\n\nStorage not yet collected: a line\n", $body);
    }

    public function testEveryGroupHasATitleAndNoTitleMentionsTax(): void
    {
        foreach (Difference::GROUPS as $group) {
            self::assertNotSame('', AdminText::title($group));
            self::assertDoesNotMatchRegularExpression('/\b(tax|vat)\b/i', AdminText::title($group));
        }
        $this->expectException(\InvalidArgumentException::class);
        AdminText::title(15);
    }

    public function testALongDetailIsBounded(): void
    {
        $line = AdminText::oneLine(str_repeat('a', AdminText::MAX_DETAIL_CHARS + 50));

        self::assertSame(AdminText::MAX_DETAIL_CHARS + 1, mb_strlen($line));
        self::assertStringEndsWith('…', $line);
    }

    public function testADifferenceWithAnAmountNamesItsCurrency(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new Difference(1, Difference::KIND_UNBILLED, 'example.test', null, null, 8500, null);
    }

    public function testADifferenceOutsideTheFourteenGroupsIsRefused(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new Difference(0, Difference::KIND_SETTING, 'a setting');
    }

    public function testTheSameDifferenceHasTheSameKey(): void
    {
        $a = new Difference(1, Difference::KIND_UNBILLED, 'shop.example.test', null, 'g', 9500, 'ZAR');
        $b = new Difference(1, Difference::KIND_UNBILLED, 'shop.example.test', null, 'g', 9500, 'ZAR');
        $c = new Difference(1, Difference::KIND_UNBILLED, 'shop.example.test', null, 'g', 9700, 'ZAR');

        self::assertSame($a->key(), $b->key());
        self::assertNotSame($a->key(), $c->key());
    }
}
