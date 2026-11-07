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

    /**
     * A final charge over several months: each run of months charged the
     * same space says it a month, from the first month's start to the last
     * month's end or the end day, so the amount follows from the text.
     */
    public function testAFinalOverSeveralMonthsSaysTheSpaceOfEachMonth(): void
    {
        self::assertSame(
            'Email archiving storage for example.test: additional 200 GB a month used from 03/02/2027 to 28/03/2027',
            $this->text->finalMonths('example.test', [[200, '2027-02-03', '2027-03-28', 2]]),
        );
        self::assertSame(
            'Email archiving storage for example.test: additional 100 GB used from 03/12/2026 to 02/01/2027; additional 200 GB a month used from 03/01/2027 to 20/02/2027',
            $this->text->finalMonths('example.test', [[100, '2026-12-03', '2027-01-02', 1], [200, '2027-01-03', '2027-02-20', 2]]),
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
            $this->text->finalMonths('example.test', [[200, '2027-02-03', '2027-03-28', 2], [100, '2027-04-03', '2027-04-20', 1]]),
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

    public function testThePriceBeforeOrdering(): void
    {
        self::assertSame(
            'R60.00 a month for each domain, plus R10.00 a month for every 100 GB the archive uses on our storage, '
            . 'at least 100 GB; nothing extra on your own storage.',
            $this->text->price('R60.00', 'Monthly', null, 'R10.00', '100', '100'),
        );
        self::assertSame(
            'R900.00 a year for each domain and a one-time setup fee of R50.00, plus R10.00 a month for every 0.5 GB '
            . 'the archive uses on our storage; nothing extra on your own storage.',
            $this->text->price('R900.00', 'Annually', 'R50.00', 'R10.00', '0.5', null),
        );
        $this->expectException(\InvalidArgumentException::class);
        $this->text->price('R1.00', 'One Time', null, 'R1.00', '100', null);
    }

    public function testThePanelTexts(): void
    {
        self::assertSame('Space used: 141.7 GB, billed as 200 GB', $this->text->spaceUsed('141.7', '200'));
        self::assertSame('Last archived: 06/11/2026', $this->text->lastArchived('2026-11-06'));
        self::assertSame('Choose a domain of example.test to archive.', $this->text->orderIntro('example.test'));
        self::assertSame('Your order for shop.example.test is placed. Archiving starts once its invoice is paid.', $this->text->ordered('shop.example.test'));
    }
}
