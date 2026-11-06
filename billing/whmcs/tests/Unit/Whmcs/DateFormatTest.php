<?php

declare(strict_types=1);

namespace Relical\Whmcs\Tests\Unit\Whmcs;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use WHMCS\Module\Server\Relical\Whmcs\DateFormat;

/**
 * WHMCS's DateFormat setting: the dates of the storage lines are written
 * in it, and the period closing an addon's own line is read in it (plan
 * D3.3, 5.2). A format it does not know writes ISO days and reads nothing.
 */
#[CoversClass(DateFormat::class)]
final class DateFormatTest extends TestCase
{
    /** @return array<string, array{string, string}> */
    public static function formats(): array
    {
        return [
            'DD/MM/YYYY' => ['DD/MM/YYYY', '03/12/2026'],
            'MM/DD/YYYY' => ['MM/DD/YYYY', '12/03/2026'],
            'DD.MM.YYYY' => ['DD.MM.YYYY', '03.12.2026'],
            'DD-MM-YYYY' => ['DD-MM-YYYY', '03-12-2026'],
            'YYYY-MM-DD' => ['YYYY-MM-DD', '2026-12-03'],
            'YYYY/MM/DD' => ['YYYY/MM/DD', '2026/12/03'],
        ];
    }

    #[DataProvider('formats')]
    public function testWritesAndReadsEachFormat(string $whmcs, string $shown): void
    {
        $format = DateFormat::of($whmcs);
        self::assertTrue($format->known());
        self::assertSame($shown, $format->format('2026-12-03'));
        self::assertSame('2026-12-03', $format->parse($shown));
    }

    public function testReadsThePeriodClosingAnAddonLine(): void
    {
        $format = DateFormat::of('DD/MM/YYYY');
        self::assertSame(
            ['2026-11-01', '2026-11-30'],
            $format->period('Hosting - example.test - Email archiving (01/11/2026 - 30/11/2026)'),
        );
        self::assertSame(['2026-11-20', '2026-12-31'], $format->period('Email archiving (20/11/2026 - 31/12/2026) '));
    }

    /** @return array<string, array{string}> */
    public static function unreadable(): array
    {
        return [
            'no period' => ['Email archiving for example.test'],
            'not closing the text' => ['Email archiving (01/11/2026 - 30/11/2026) and more'],
            'ends before it starts' => ['Email archiving (30/11/2026 - 01/11/2026)'],
            'not a day' => ['Email archiving (31/11/2026 - 30/12/2026)'],
            'another format' => ['Email archiving (2026-11-01 - 2026-11-30)'],
            'no year' => ['Email archiving (01/11 - 30/11)'],
        ];
    }

    #[DataProvider('unreadable')]
    public function testAPeriodItCannotReadIsNull(string $description): void
    {
        self::assertNull(DateFormat::of('DD/MM/YYYY')->period($description));
    }

    public function testAnUnknownFormatWritesIsoDaysAndReadsNothing(): void
    {
        foreach (['', 'D M Y', 'DD/MM/YY', 'DD/MM-YYYY', 'DD/DD/YYYY'] as $whmcs) {
            $format = DateFormat::of($whmcs);
            self::assertFalse($format->known(), $whmcs);
            self::assertSame('2026-12-03', $format->format('2026-12-03'));
            self::assertNull($format->period('Email archiving (2026-12-03 - 2027-01-02)'));
        }
    }
}
