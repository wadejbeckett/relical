<?php

declare(strict_types=1);

namespace Relical\Whmcs\Tests\Unit\Text;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use WHMCS\Module\Server\Relical\Billing\Blocks;
use WHMCS\Module\Server\Relical\Text\ClientText;
use WHMCS\Module\Server\Relical\Whmcs\DateFormat;

/**
 * The texts a client reads (plan D3.3): exactly the plan's wording, dates
 * in WHMCS's format, and nothing about tax, rules or the company.
 */
#[CoversClass(ClientText::class)]
final class ClientTextTest extends TestCase
{
    private ClientText $text;

    protected function setUp(): void
    {
        $this->text = new ClientText(DateFormat::of('DD/MM/YYYY'));
    }

    public function testTheTextsOfThePlan(): void
    {
        self::assertSame(
            'Email archiving storage for example.test: 200 GB, 03/12/2026 - 02/01/2027',
            $this->text->advance('example.test', 200, '2026-12-03', '2027-01-02'),
        );
        self::assertSame(
            'Email archiving storage for example.test: additional 100 GB used, 03/11/2026 - 02/12/2026',
            $this->text->additional('example.test', 100, '2026-11-03', '2026-12-02'),
        );
        self::assertSame(
            'Email archiving storage for example.test: additional 100 GB used to 26/07/2027',
            $this->text->final('example.test', 100, '2027-07-26'),
        );
        self::assertSame('Email archive recovery for old.example.test', $this->text->recovery('old.example.test'));
    }

    public function testDatesFollowWhmcsFormat(): void
    {
        $text = new ClientText(DateFormat::of('MM/DD/YYYY'));
        self::assertSame(
            'Email archiving storage for example.test: 200 GB, 12/03/2026 - 01/02/2027',
            $text->advance('example.test', 200, '2026-12-03', '2027-01-02'),
        );
    }

    public function testGigabytesOfBlocks(): void
    {
        self::assertSame(200, ClientText::gb(2, Blocks::bytesForGb(100)));
        self::assertSame(0, ClientText::gb(0, Blocks::bytesForGb(100)));
        self::assertSame(1500, ClientText::gb(3, Blocks::bytesForGb(500)));
    }

    public function testNoTextNamesTaxOrTheMechanics(): void
    {
        $all = [
            $this->text->advance('example.test', 200, '2026-12-03', '2027-01-02'),
            $this->text->additional('example.test', 100, '2026-11-03', '2026-12-02'),
            $this->text->final('example.test', 100, '2027-07-26'),
            $this->text->recovery('example.test'),
        ];
        foreach ($all as $line) {
            self::assertDoesNotMatchRegularExpression('/tax|vat|block|slot|floor|relical|plesk/i', $line);
        }
    }

    public function testControlCharactersInADomainAreDroppedAndAnEmptyOneRefused(): void
    {
        self::assertSame('Email archive recovery for example.test', $this->text->recovery("exam\nple.test"));
        $this->expectException(\InvalidArgumentException::class);
        $this->text->recovery(" \t ");
    }
}
