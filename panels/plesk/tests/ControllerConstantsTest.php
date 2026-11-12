<?php

declare(strict_types=1);

namespace Noiz\Relical\Tests;

use PHPUnit\Framework\TestCase;

/**
 * A controller's class constants and property defaults are evaluated when
 * Plesk creates the controller, before its init() requires the extension's
 * autoloader (plib/library/autoload.php). A constant or a default that
 * reads a Noiz\Relical class (Overview::REPORT_TIMEOUT + 8.0,
 * RestoreFlow::PROCEED) therefore stops every action of that controller
 * with 'Class "Noiz\Relical\Overview" not found' (seen in the Docker Plesk
 * test of 0.4.0, and again for a property default in the slice 2 fix
 * pass), while these tests, which load the autoloader first, pass. Such
 * values belong in a method.
 */
final class ControllerConstantsTest extends TestCase
{
    public function testNoControllerConstantReadsAnotherClass(): void
    {
        $constants = 0;
        foreach (glob(__DIR__ . '/../plib/controllers/*.php') ?: [] as $file) {
            preg_match_all('/^\s*(?:(?:public|protected|private|final)\s+)*const\s+(\w+)\s*=\s*([^;]*);/m', (string) file_get_contents($file), $m, PREG_SET_ORDER);
            foreach ($m as [, $name, $value]) {
                $constants++;
                self::assertSame(
                    0,
                    preg_match('/(?<![\w\\\\])(?!self\b|static\b)[A-Za-z_\\\\][\w\\\\]*::/', $value),
                    basename($file) . ' ' . $name . ' = ' . $value
                );
            }
        }
        self::assertGreaterThan(0, $constants);
    }

    public function testNoControllerPropertyDefaultReadsAnotherClass(): void
    {
        $defaults = 0;
        foreach (glob(__DIR__ . '/../plib/controllers/*.php') ?: [] as $file) {
            preg_match_all('/^\s*(?:(?:public|protected|private|static|readonly|var)\s+)+(?:\??[\w\\\\|]+\s+)?\$(\w+)\s*=\s*([^;]*);/m', (string) file_get_contents($file), $m, PREG_SET_ORDER);
            foreach ($m as [, $name, $value]) {
                $defaults++;
                self::assertSame(
                    0,
                    preg_match('/(?<![\w\\\\])(?!self\b|static\b)[A-Za-z_\\\\][\w\\\\]*::/', $value),
                    basename($file) . ' $' . $name . ' = ' . $value
                );
            }
        }
        self::assertGreaterThan(0, $defaults);
    }
}
