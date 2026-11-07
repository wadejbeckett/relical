<?php

declare(strict_types=1);

namespace Relical\Whmcs\Tests\Unit\Whmcs;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Relical\Whmcs\Tests\Support\MariaDbStructure;
use Relical\Whmcs\Tests\Support\SqliteCapsule;
use Relical\Whmcs\Tests\Support\WhmcsTables;

/**
 * The PHP column list the tests build WHMCS's tables from must say exactly
 * what the MariaDB structure files say, and the files must hold structures
 * only (plan D7, W5).
 */
final class WhmcsTablesAgreeTest extends TestCase
{
    private const SCHEMA_DIR = __DIR__ . '/../../Support/schema';

    /** The WHMCS tables plan D7 names for the live harness. */
    private const D7_TABLES = [
        'tblactivitylog', 'tbladdonmodules', 'tbladdons', 'tblbillableitems',
        'tblclients', 'tblconfiguration', 'tblcurrencies', 'tblcustomfields',
        'tblcustomfieldsvalues', 'tblhosting', 'tblhostingaddons',
        'tblinvoiceitems', 'tblinvoices', 'tblmodulelog', 'tblpricing', 'tblproducts',
        'tblservers',
    ];

    public function testTheColumnListIsTheStructureFiles(): void
    {
        self::assertSame(
            MariaDbStructure::directory(self::SCHEMA_DIR),
            WhmcsTables::STRUCTURES,
            'run php tests/Support/schema/generate.php after changing a structure file',
        );
    }

    public function testEveryTableOfD7HasAStructureFile(): void
    {
        self::assertSame(self::D7_TABLES, array_keys(MariaDbStructure::directory(self::SCHEMA_DIR)));
    }

    public function testTheObservedInvoiceItemColumnsAreThere(): void
    {
        // plan 5.2: the full column list of tblinvoiceitems, in order
        self::assertSame(
            ['id', 'invoiceid', 'userid', 'type', 'relid', 'description', 'amount', 'taxed', 'duedate', 'paymentmethod', 'notes', 'is_cancelled'],
            array_keys(WhmcsTables::STRUCTURES['tblinvoiceitems']['columns']),
        );
        self::assertSame(
            ['Pending', 'Active', 'Suspended', 'Terminated', 'Cancelled', 'Fraud', 'Completed'],
            WhmcsTables::STRUCTURES['tblhostingaddons']['columns']['status']['values'],
        );
    }

    public function testSqliteBuildsEveryTableWithItsColumnsInOrder(): void
    {
        $db = SqliteCapsule::connection();
        foreach (WhmcsTables::STRUCTURES as $table => $structure) {
            self::assertSame(array_keys($structure['columns']), $db->getSchemaBuilder()->getColumnListing($table), $table);
        }
    }

    public function testTheBuiltTablesKeepTheirKeysAndEnums(): void
    {
        $db = SqliteCapsule::connection();
        $first = WhmcsTables::insert($db, 'tblconfiguration', ['setting' => 'DateFormat', 'value' => 'DD/MM/YYYY']);
        self::assertSame(0, $first);
        try {
            WhmcsTables::insert($db, 'tblconfiguration', ['setting' => 'DateFormat', 'value' => 'YYYY-MM-DD']);
            self::fail('a second row for one setting was accepted');
        } catch (\Illuminate\Database\QueryException) {
        }
        $id = WhmcsTables::insert($db, 'tblhostingaddons', ['hostingid' => 101, 'addonid' => 7, 'status' => 'Active']);
        self::assertSame(1, $id);
        try {
            WhmcsTables::insert($db, 'tblhostingaddons', ['status' => 'Unknown']);
            self::fail('a status outside the enum was accepted');
        } catch (\Illuminate\Database\QueryException) {
        }
    }

    public function testInsertRefusesAColumnTheTableDoesNotHave(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        WhmcsTables::insert(SqliteCapsule::connection(), 'tblinvoiceitems', ['invoice_id' => 1]);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function notStructures(): array
    {
        $create = "CREATE TABLE `tblexample` (\n  `id` int(10) NOT NULL AUTO_INCREMENT,\n  PRIMARY KEY (`id`)\n";
        return [
            'a row' => [$create . ") ENGINE=InnoDB;\nINSERT INTO `tblexample` VALUES (1);\n"],
            'a row counter' => [$create . ") ENGINE=InnoDB AUTO_INCREMENT=4211 DEFAULT CHARSET=utf8;\n"],
            'a statement before' => ["SET NAMES utf8;\n" . $create . ") ENGINE=InnoDB;\n"],
            'a drop before' => ["DROP TABLE IF EXISTS `tblexample`;\n" . $create . ") ENGINE=InnoDB;\n"],
            'an unknown attribute' => ["CREATE TABLE `tblexample` (\n  `id` int(10) NOT NULL COMMENT 'x',\n  PRIMARY KEY (`id`)\n) ENGINE=InnoDB;\n"],
            'a key on a missing column' => ["CREATE TABLE `tblexample` (\n  `id` int(10) NOT NULL,\n  KEY `k` (`other`)\n) ENGINE=InnoDB;\n"],
            'no end' => [$create],
        ];
    }

    #[DataProvider('notStructures')]
    public function testAnythingButAStructureIsRefused(string $sql): void
    {
        $this->expectException(\RuntimeException::class);
        MariaDbStructure::parse($sql);
    }

    public function testAStructureIsReadColumnByColumn(): void
    {
        [$table, $structure] = MariaDbStructure::parse(
            "-- comment\nCREATE TABLE `tblexample` (\n"
            . "  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,\n"
            . "  `amount` decimal(16,2) NOT NULL DEFAULT '0.00',\n"
            . "  `due` date DEFAULT NULL,\n"
            . "  `at` timestamp NOT NULL DEFAULT '0000-00-00 00:00:00',\n"
            . "  `kind` enum('a','b') COLLATE utf8_unicode_ci NOT NULL DEFAULT 'a',\n"
            . "  PRIMARY KEY (`id`),\n  UNIQUE KEY `u` (`kind`,`due`),\n  KEY `d` (`kind`(4))\n"
            . ") ENGINE=InnoDB DEFAULT CHARSET=utf8 COLLATE=utf8_unicode_ci;\n",
        );
        self::assertSame('tblexample', $table);
        self::assertSame(['id'], $structure['primary']);
        self::assertSame(['u' => ['kind', 'due']], $structure['unique']);
        self::assertSame(
            ['type' => 'int', 'length' => 10, 'scale' => null, 'unsigned' => true, 'nullable' => false, 'default' => null, 'autoIncrement' => true, 'values' => []],
            $structure['columns']['id'],
        );
        self::assertSame(['decimal', 16, 2, false, '0.00'], [
            $structure['columns']['amount']['type'], $structure['columns']['amount']['length'],
            $structure['columns']['amount']['scale'], $structure['columns']['amount']['nullable'],
            $structure['columns']['amount']['default'],
        ]);
        self::assertTrue($structure['columns']['due']['nullable']);
        self::assertNull($structure['columns']['due']['default']);
        self::assertSame('0000-00-00 00:00:00', $structure['columns']['at']['default']);
        self::assertSame(['a', 'b'], $structure['columns']['kind']['values']);
    }
}
