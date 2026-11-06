<?php

declare(strict_types=1);

namespace Noiz\Relical\Tests;

use Noiz\Relical\ControlPanel;
use PHPUnit\Framework\TestCase;
use RuntimeException;

require_once __DIR__ . '/stubs/pm_Exception.php';

/**
 * What ControlPanel makes of Plesk's lookups: Plesk's own "not found"
 * (pm_Exception "Can not find ...", as the SDK answered in the Docker
 * image for a missing domain id, domain name and client login) reads as
 * none; anything else Plesk throws is passed on, so the control
 * interface answers `internal`; a login Plesk cannot check is not an
 * administrator.
 */
final class ControlPanelTest extends TestCase
{
    private static function panel(callable $lookup): ControlPanel
    {
        return new ControlPanel(static fn (): ?array => null, $lookup, $lookup, $lookup, $lookup);
    }

    public function testPlesksNotFoundReadsAsNone(): void
    {
        $panel = self::panel(static function (string $key): never {
            throw new \pm_Exception(ctype_digit($key) ? 'Can not find domain by id ' . $key : "Can not find domain by name '" . $key . "'");
        });
        self::assertNull($panel->subscriptionName('987654'));
        self::assertNull($panel->subscriptionId('nothing.example.test'));
        self::assertNull($panel->domain('987654'));
        $clients = self::panel(static function (string $login): never {
            throw new \pm_Exception("Can not find client by login '" . $login . "'");
        });
        self::assertFalse($clients->isAdmin('nobody'));
    }

    /** @return iterable<string, array{\Throwable}> */
    public static function failures(): iterable
    {
        yield 'a database error' => [new RuntimeException('DB query failed: (2002) SQLSTATE[HY000] [2002] No such file or directory')];
        yield 'another pm_Exception' => [new \pm_Exception('Plesk is being upgraded')];
        yield 'not found, but not from the SDK' => [new RuntimeException('Can not find domain by id 7')];
    }

    /** @dataProvider failures */
    public function testAnyOtherFailureIsPassedOn(\Throwable $e): void
    {
        $panel = self::panel(static function () use ($e): never {
            throw $e;
        });
        foreach ([
            'subscriptionName' => static fn () => $panel->subscriptionName('17'),
            'subscriptionId' => static fn () => $panel->subscriptionId('example.test'),
            'domain' => static fn () => $panel->domain('23'),
        ] as $what => $ask) {
            try {
                $ask();
                self::fail($what . ' read a failure as none');
            } catch (\Throwable $thrown) {
                self::assertSame($e, $thrown, $what);
            }
        }
        self::assertFalse($panel->isAdmin('admin'), 'a login Plesk cannot check is refused');
    }

    public function testNotFoundIsOnlyPlesksOwn(): void
    {
        self::assertTrue(ControlPanel::notFound(new \pm_Exception('Can not find domain by id 7')));
        self::assertTrue(ControlPanel::notFound(new \pm_Exception("Can not find client by login 'nobody'")));
        self::assertFalse(ControlPanel::notFound(new \pm_Exception('could not find the license')));
        self::assertFalse(ControlPanel::notFound(new RuntimeException('Can not find domain by id 7')));
    }
}
