<?php

declare(strict_types=1);

namespace Relical\Whmcs\Tests\Unit\Whmcs;

use Illuminate\Database\Connection;
use PHPUnit\Framework\TestCase;
use Relical\Whmcs\Tests\Stubs\ActivityLog;
use Relical\Whmcs\Tests\Support\SqliteCapsule;
use WHMCS\Module\Server\Relical\Whmcs\Schema;

require_once __DIR__ . '/../../../modules/addons/relicalbilling/relicalbilling.php';

/**
 * The module's tables of plan 4.1: created by relicalbilling_activate and
 * relicalbilling_upgrade, idempotently, and never dropped by
 * relicalbilling_deactivate.
 */
final class SchemaTest extends TestCase
{
    /** Plan 4.1, column by column, in order. */
    private const COLUMNS = [
        'mod_relical_bindings' => ['addon_id', 'service_id', 'client_id', 'server_id', 'subscription_id', 'subscription_name', 'domain_id', 'domain_name', 'domain_guid', 'archive_id', 'state', 'chosen_by', 'chosen_at', 'bound_at', 'updated_at'],
        'mod_relical_guid_locks' => ['domain_guid', 'addon_id', 'taken_at'],
        'mod_relical_readings' => ['addon_id', 'day', 'billed_bytes', 'destination_owner', 'measured_at', 'read_at', 'source'],
        'mod_relical_terms' => ['id', 'effective_from', 'block_bytes', 'floor_blocks', 'prices', 'saved_by'],
        'mod_relical_slots' => ['addon_id', 'slot_start', 'slot_end', 'terms_id', 'currency_code', 'block_cents', 'block_bytes', 'floor_blocks', 'charged_blocks', 'shortfall_since', 'version'],
        'mod_relical_charges' => ['id', 'addon_id', 'slot_start', 'delta_blocks', 'amount_cents', 'kind', 'state', 'invoice_id', 'invoice_item_id', 'billable_id', 'line_group', 'rebill_of', 'void_reason', 'created_at', 'confirmed_at', 'voided_at', 'line_description', 'blocks_after', 'sent_at', 'seen_item_id'],
        'mod_relical_rebills' => ['rebill_id', 'void_id', 'blocks'],
        'mod_relical_intents' => ['addon_id', 'desired', 'reason', 'generation', 'request_id', 'attempts', 'next_at', 'last_error', 'created_at', 'confirmed_at', 'alerted_at', 'ended_at', 'activation_failed_at', 'overdue_invoice_id'],
        'mod_relical_differences' => ['id', 'day', 'group', 'kind', 'addon_id', 'domain_guid', 'detail', 'amount_cents', 'currency_code', 'resolved_at', 'mailed_at'],
        'mod_relical_recoveries' => ['id', 'archive_id', 'domain_guid', 'domain_name', 'client_id', 'pending_addon_id', 'billable_id', 'invoice_id', 'amount_cents', 'currency_code', 'raised_by', 'raised_at', 'paid_at', 'used_at', 'open_key', 'voided_at', 'void_reason', 'server_id', 'purge_due', 'credited_at', 'credited_by'],
        'mod_relical_cache' => ['server_id', 'cache_key', 'body', 'expires_at'],
        'mod_relical_ends' => ['addon_id', 'end_day', 'recorded_at', 'live_since', 'settled_at'],
    ];

    private Connection $db;

    protected function setUp(): void
    {
        ActivityLog::reset();
        $this->db = SqliteCapsule::connection();
    }

    public function testTheTablesAreThoseOfPlan41(): void
    {
        self::assertSame(array_keys(self::COLUMNS), Schema::TABLES);
    }

    public function testActivateCreatesEveryTableWithItsColumns(): void
    {
        $result = relicalbilling_activate();
        self::assertSame('success', $result['status']);
        foreach (self::COLUMNS as $table => $columns) {
            self::assertSame($columns, $this->db->getSchemaBuilder()->getColumnListing($table), $table);
        }
    }

    public function testActivateTwiceChangesNothingAndKeepsRows(): void
    {
        self::assertSame('success', relicalbilling_activate()['status']);
        $this->db->table('mod_relical_terms')->insert(['effective_from' => '2026-11-01 00:00:00', 'block_bytes' => 100000000000, 'floor_blocks' => 1, 'prices' => '{}', 'saved_by' => 'admin']);
        self::assertSame([], Schema::install($this->db), 'a second install found something to do');
        $second = relicalbilling_activate();
        self::assertSame('success', $second['status']);
        self::assertSame(1, $this->db->table('mod_relical_terms')->count());
    }

    public function testUpgradeFromAnEmptySchemaCreatesEveryTable(): void
    {
        foreach (Schema::TABLES as $table) {
            self::assertFalse($this->db->getSchemaBuilder()->hasTable($table));
        }
        relicalbilling_upgrade(['version' => '0.0.0']);
        foreach (self::COLUMNS as $table => $columns) {
            self::assertSame($columns, $this->db->getSchemaBuilder()->getColumnListing($table), $table);
        }
        self::assertCount(1, ActivityLog::messages());
        self::assertStringContainsString('mod_relical_bindings', ActivityLog::messages()[0]);
    }

    public function testUpgradeAddsAColumnAnOlderTableLacks(): void
    {
        Schema::install($this->db);
        $this->db->table('mod_relical_intents')->insert(['addon_id' => 201, 'desired' => 'on', 'reason' => 'status', 'attempts' => 0, 'created_at' => '2026-11-01 00:00:00']);
        $this->db->getSchemaBuilder()->table('mod_relical_intents', static function ($table): void {
            $table->dropColumn('last_error');
        });
        self::assertSame(['added column last_error to mod_relical_intents'], Schema::install($this->db));
        // an added column comes last on an existing table
        self::assertSame(
            ['addon_id', 'desired', 'reason', 'generation', 'request_id', 'attempts', 'next_at', 'created_at', 'confirmed_at', 'alerted_at', 'ended_at', 'activation_failed_at', 'overdue_invoice_id', 'last_error'],
            $this->db->getSchemaBuilder()->getColumnListing('mod_relical_intents'),
        );
        self::assertSame(1, $this->db->table('mod_relical_intents')->count());
    }

    public function testDeactivateKeepsEveryTableAndRow(): void
    {
        relicalbilling_activate();
        $this->db->table('mod_relical_guid_locks')->insert(['domain_guid' => '00000000-0000-4000-8000-000000000001', 'addon_id' => 201, 'taken_at' => '2026-11-01 00:00:00']);
        $result = relicalbilling_deactivate();
        self::assertSame('success', $result['status']);
        self::assertStringContainsString('kept', $result['description']);
        foreach (Schema::TABLES as $table) {
            self::assertTrue($this->db->getSchemaBuilder()->hasTable($table), $table);
        }
        self::assertSame(1, $this->db->table('mod_relical_guid_locks')->count());
    }

    public function testActivateReportsAFailureInsteadOfThrowing(): void
    {
        // a table of that name that is not the module's: creating it fails
        $this->db->getSchemaBuilder()->create('mod_relical_cache', static function ($table): void {
            $table->integer('other');
        });
        $result = relicalbilling_activate();
        self::assertSame('error', $result['status']);
        self::assertStringContainsString('mod_relical_cache', $result['description']);
        self::assertSame(['other'], $this->db->getSchemaBuilder()->getColumnListing('mod_relical_cache'), 'the foreign table was changed');
    }

    public function testUpgradeLogsAFailureInsteadOfThrowing(): void
    {
        $this->db->getSchemaBuilder()->create('mod_relical_cache', static function ($table): void {
            $table->integer('other');
        });
        relicalbilling_upgrade(['version' => '0.0.0']);
        self::assertCount(1, ActivityLog::messages());
        self::assertStringContainsString('upgrade from 0.0.0 could not update its tables', ActivityLog::messages()[0]);
        self::assertStringContainsString('mod_relical_cache', ActivityLog::messages()[0]);
        self::assertSame(['other'], $this->db->getSchemaBuilder()->getColumnListing('mod_relical_cache'), 'the foreign table was changed');
    }

    public function testKeysHoldOnEveryDatabase(): void
    {
        Schema::install($this->db);
        $guid = '00000000-0000-4000-8000-000000000001';
        $this->db->table('mod_relical_guid_locks')->insert(['domain_guid' => $guid, 'addon_id' => 201, 'taken_at' => '2026-11-01 00:00:00']);
        $this->assertRefused(fn () => $this->db->table('mod_relical_guid_locks')->insert(['domain_guid' => $guid, 'addon_id' => 202, 'taken_at' => '2026-11-01 00:00:00']), 'a GUID locked twice');
        $this->assertRefused(fn () => $this->db->table('mod_relical_guid_locks')->insert(['domain_guid' => '00000000-0000-4000-8000-000000000002', 'addon_id' => 201, 'taken_at' => '2026-11-01 00:00:00']), 'one addon holding two GUIDs');

        $reading = ['addon_id' => 201, 'day' => '2026-11-04', 'billed_bytes' => 141733920768, 'destination_owner' => 'provider', 'measured_at' => '2026-11-04 03:00:00', 'read_at' => '2026-11-04 04:00:00', 'source' => 'read'];
        $this->db->table('mod_relical_readings')->insert($reading);
        $this->assertRefused(fn () => $this->db->table('mod_relical_readings')->insert($reading), 'two readings for one addon and day');
        self::assertSame(141733920768, (int) $this->db->table('mod_relical_readings')->value('billed_bytes'));

        $slot = ['addon_id' => 201, 'slot_start' => '2026-11-03', 'slot_end' => '2026-12-02', 'terms_id' => 1, 'currency_code' => 'ZAR', 'block_cents' => 1000, 'block_bytes' => 100000000000, 'floor_blocks' => 1];
        $this->db->table('mod_relical_slots')->insert($slot);
        $this->assertRefused(fn () => $this->db->table('mod_relical_slots')->insert($slot), 'two rows for one slot');
        $row = $this->db->table('mod_relical_slots')->first();
        self::assertNotNull($row);
        self::assertSame([0, 0], [(int) $row->charged_blocks, (int) $row->version]);

        foreach (['mod_relical_bindings' => ['addon_id' => 201, 'service_id' => 101, 'client_id' => 301, 'server_id' => 1, 'subscription_name' => 'example.test', 'domain_name' => 'example.test', 'domain_guid' => $guid, 'state' => 'bound', 'updated_at' => '2026-11-01 00:00:00'],
            'mod_relical_intents' => ['addon_id' => 201, 'desired' => 'on', 'reason' => 'status', 'created_at' => '2026-11-01 00:00:00'],
            'mod_relical_cache' => ['server_id' => 1, 'cache_key' => 'subscription:example.test', 'body' => '{}', 'expires_at' => '2026-11-01 00:05:00'],
            'mod_relical_ends' => ['addon_id' => 201, 'end_day' => '2027-07-26', 'recorded_at' => '2027-07-26 00:10:00']] as $table => $values) {
            $this->db->table($table)->insert($values);
            $this->assertRefused(fn () => $this->db->table($table)->insert($values), "two rows for one key of $table");
        }
    }

    private function assertRefused(callable $insert, string $what): void
    {
        try {
            $insert();
        } catch (\Illuminate\Database\QueryException) {
            $this->addToAssertionCount(1);
            return;
        }
        self::fail("accepted: $what");
    }
}
