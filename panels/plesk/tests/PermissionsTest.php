<?php

declare(strict_types=1);

namespace Noiz\Relical\Tests;

use Modules_Relical_Permissions;
use Noiz\Relical\ArchiveAccess;
use Noiz\Relical\BackupSwitch;
use Noiz\Relical\RestoreAccess;
use PHPUnit\Framework\TestCase;

/**
 * The permissions the extension registers on Plesk's Permissions tab of
 * plans, add-on plans and subscriptions (plib/hooks/Permissions.php), and
 * the switch Backup with Relical among them (SCREENS-4 section 2).
 */
final class PermissionsTest extends TestCase
{
    private const HOOK = __DIR__ . '/../plib/hooks/Permissions.php';
    private const CONTRACT = __DIR__ . '/../../../docs/contract/0.4.0.md';

    /** The three built entries as release 4 declared them, byte for byte. */
    private const BUILT_ENTRIES = <<<'PHP'
            RestoreAccess::PERMISSION => [
                'default' => true,
                'place' => self::PLACE_MAIN,
                'name' => 'Restore from Relical backups',
                'description' => 'Restore mail, website files and databases from Relical backups, into new folders beside the live data.',
            ],
            ArchiveAccess::PERMISSION => [
                'default' => true,
                'place' => self::PLACE_MAIN,
                'name' => 'Email archive',
                'description' => 'See the email archive of the subscription\'s domains and restore archived mail into a new folder of a mailbox.',
            ],
            ArchiveAccess::SETTINGS_PERMISSION => [
                'default' => true,
                'place' => self::PLACE_MAIN,
                'name' => 'Email archive settings',
                'description' => 'Change the email archive settings your provider allows: how often mail is archived, whether old mail is removed from the mailboxes, and switching archiving off for a domain.',
            ],

PHP;

    /** @return array<string, array<string, mixed>> */
    private static function permissions(): array
    {
        if (!class_exists('pm_Hook_Permissions', false)) {
            // Plesk's base class is not here outside Plesk; this stand-in
            // gives the hook the one constant it uses.
            eval('abstract class pm_Hook_Permissions { public const PLACE_MAIN = "main"; public const PLACE_ADDITIONAL = "additional"; abstract public function getPermissions(); }');
        }
        require_once self::HOOK;

        return (new Modules_Relical_Permissions())->getPermissions();
    }

    /**
     * Plesk draws the ticks in the order of the array: Backup with Relical
     * first, then the three built entries in their release 4 order
     * (revised-screens.txt:230-232, SCREENS-4 0a-quater W2).
     */
    public function testFourPermissionsAreDeclaredInTheirOrder(): void
    {
        self::assertSame(
            [BackupSwitch::PERMISSION, RestoreAccess::PERMISSION, ArchiveAccess::PERMISSION, ArchiveAccess::SETTINGS_PERMISSION],
            array_keys(self::permissions())
        );
    }

    public function testTheBuiltEntriesAreUnchanged(): void
    {
        $source = (string) file_get_contents(self::HOOK);
        self::assertStringContainsString("            ],\n" . self::BUILT_ENTRIES . "        ];\n", $source);
        self::assertStringContainsString("        return [\n            BackupSwitch::PERMISSION => [\n", $source);
        foreach ([RestoreAccess::PERMISSION, ArchiveAccess::PERMISSION, ArchiveAccess::SETTINGS_PERMISSION] as $key) {
            self::assertTrue(self::permissions()[$key]['default'], $key);
        }
    }

    public function testTheSwitchIsOffByDefaultInTheMainColumnWithTheSheetsWords(): void
    {
        self::assertSame(
            [
                'default' => false,
                'place' => 'main',
                'name' => 'Backup with Relical',
                'description' => 'This subscription is backed up by the Relical jobs set for subscriptions that have Relical switched on.',
            ],
            self::permissions()[BackupSwitch::PERMISSION]
        );
        $source = (string) file_get_contents(self::HOOK);
        self::assertStringContainsString("            BackupSwitch::PERMISSION => [\n                'default' => false,\n                'place' => self::PLACE_MAIN,\n", $source);
    }

    public function testTheSwitchKeepsItsNames(): void
    {
        self::assertSame('relical_backup', BackupSwitch::PERMISSION);
        self::assertSame('ext_permission_relical_relical_backup', BackupSwitch::PLESK_NAME);
        self::assertSame('ext_permission_relical_' . BackupSwitch::PERMISSION, BackupSwitch::PLESK_NAME);
    }

    public function testNoPermissionThatDoesNothingIsRegistered(): void
    {
        $keys = array_keys(self::permissions());
        foreach (['relical_download', 'relical_backup_now', 'relical_schedule'] as $later) {
            self::assertNotContains($later, $keys);
        }
        $source = (string) file_get_contents(self::HOOK);
        self::assertSame(4, preg_match_all('/^            [A-Za-z]+::[A-Z_]+ => \[$/m', $source), 'every key is a named constant');
        self::assertSame(0, preg_match('/\'relical_/', $source), 'no key written as a bare string');
    }

    public function testTheContractNamesTheSwitch(): void
    {
        $contract = (string) file_get_contents(self::CONTRACT);
        $at = strpos($contract, "\n### The switch Backup with Relical\n");
        self::assertIsInt($at);
        $end = strpos($contract, "\n### ", $at + 1);
        $section = substr($contract, $at, $end === false ? null : $end - $at);
        self::assertStringNotContainsString('Written by S4-E2.', $section);
        self::assertStringContainsString('`' . BackupSwitch::PERMISSION . '`', $section);
        self::assertStringContainsString('`' . BackupSwitch::PLESK_NAME . '`', $section);
        self::assertStringContainsString('off by default', $section);
        self::assertStringContainsString('first, before the three it registered before', $section);
        self::assertStringNotContainsString('after the three it registered before', $section);
        self::assertStringContainsString('never change after the first release a real server gets', $section);
    }
}
