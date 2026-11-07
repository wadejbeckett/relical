<?php

declare(strict_types=1);

namespace Relical\Whmcs\Tests\Module;

use Illuminate\Database\Connection;
use Relical\Whmcs\Tests\Stubs\ActivityLog;
use Relical\Whmcs\Tests\Stubs\HookRegistry;
use Relical\Whmcs\Tests\Stubs\LocalApi;
use Relical\Whmcs\Tests\Support\SqliteCapsule;
use WHMCS\Module\Server\Relical\Whmcs\Schema;

/**
 * WHMCS may record the new version even when relicalbilling_upgrade could
 * not finish the tables, so the daily cron completes them again before
 * anything else of the module runs: an incomplete schema lasts at most one
 * day, not until the next version.
 */
final class SchemaRepairHookTest extends ModuleTestCase
{
    private Connection $db;

    protected function setUp(): void
    {
        parent::setUp();
        $this->db = SqliteCapsule::connection();
        // The daily reconciliation at the end of the cron mails what it
        // finds (here: the settings an empty installation lacks); WHMCS
        // takes the mail, so nothing about it reaches the activity log.
        LocalApi::answer('SendAdminEmail', ['result' => 'success']);
        $this->loadHooks();
    }

    public function testTheDailyCronRegistersTheRepairFirst(): void
    {
        $hooks = HookRegistry::for('DailyCronJob');
        self::assertNotSame([], $hooks);
        self::assertSame(1, $hooks[0]['priority']);
    }

    public function testTheDailyCronCompletesTablesAnUpgradeLeftOut(): void
    {
        Schema::install($this->db);
        $this->db->getSchemaBuilder()->drop('mod_relical_differences');
        $this->db->getSchemaBuilder()->table('mod_relical_intents', static function ($table): void {
            $table->dropColumn('last_error');
        });

        HookRegistry::fire('DailyCronJob');

        self::assertTrue($this->db->getSchemaBuilder()->hasTable('mod_relical_differences'));
        self::assertContains('last_error', $this->db->getSchemaBuilder()->getColumnListing('mod_relical_intents'));
        self::assertCount(1, ActivityLog::messages());
        self::assertStringContainsString('the daily cron completed its tables', ActivityLog::messages()[0]);
        self::assertStringContainsString('mod_relical_differences', ActivityLog::messages()[0]);
        self::assertStringContainsString('last_error', ActivityLog::messages()[0]);
    }

    public function testACompleteSchemaWritesNothing(): void
    {
        Schema::install($this->db);
        HookRegistry::fire('DailyCronJob');
        self::assertSame([], ActivityLog::messages());
    }

    public function testAFailureIsLoggedAndNeverStopsTheCron(): void
    {
        $this->db->getSchemaBuilder()->create('mod_relical_cache', static function ($table): void {
            $table->integer('other');
        });
        HookRegistry::fire('DailyCronJob');
        // The catch-up after it lists what it could not read in the
        // tables not completed; no hook stops on an error.
        self::assertStringContainsString('the daily cron could not complete its tables', ActivityLog::messages()[0]);
        foreach (ActivityLog::messages() as $message) {
            self::assertStringNotContainsString('stopped on an error', $message);
        }
        self::assertStringContainsString('mod_relical_cache', ActivityLog::messages()[0]);
        self::assertSame(['other'], $this->db->getSchemaBuilder()->getColumnListing('mod_relical_cache'));
    }
}
