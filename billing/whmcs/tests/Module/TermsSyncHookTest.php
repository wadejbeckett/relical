<?php

declare(strict_types=1);

namespace Relical\Whmcs\Tests\Module;

use Illuminate\Database\Connection;
use Relical\Whmcs\Tests\Stubs\ActivityLog;
use Relical\Whmcs\Tests\Stubs\HookRegistry;
use Relical\Whmcs\Tests\Support\SqliteCapsule;
use Relical\Whmcs\Tests\Support\WhmcsTables;
use WHMCS\Module\Server\Relical\Support\Settings;
use WHMCS\Module\Server\Relical\Whmcs\Schema;

/**
 * A settings save takes effect when it is made (plan D3.2, 4.2): WHMCS
 * shows its addon modules page again after a save, and the module freezes
 * the saved settings into terms on that page load, so a slot that starts
 * later the same day never keeps the terms before the save.
 */
final class TermsSyncHookTest extends ModuleTestCase
{
    private Connection $db;

    protected function setUp(): void
    {
        parent::setUp();
        $this->db = SqliteCapsule::connection();
        Schema::install($this->db);
        WhmcsTables::insert($this->db, 'tblcurrencies', ['code' => 'ZAR', 'rate' => '1.00000', 'default' => 1]);
        $_SESSION['adminid'] = 3;
        $this->loadHooks();
    }

    protected function tearDown(): void
    {
        unset($_SESSION['adminid']);
        parent::tearDown();
    }

    private function save(string $blockPrice): void
    {
        $this->db->table('tbladdonmodules')->where('module', Settings::MODULE)->delete();
        WhmcsTables::insert($this->db, 'tbladdonmodules', ['module' => Settings::MODULE, 'setting' => 'archive_block_price', 'value' => $blockPrice]);
    }

    public function testThePageAfterASaveFreezesTheSettingsAtThatMoment(): void
    {
        $this->save('10.00');
        HookRegistry::fire('AdminAreaPage', ['filename' => 'configaddonmods']);
        $this->save('12.00');

        $before = new \DateTimeImmutable('now');
        $answers = HookRegistry::fire('AdminAreaPage', ['filename' => 'configaddonmods']);
        $after = new \DateTimeImmutable('now');

        self::assertSame([[]], $answers);
        $rows = $this->db->table('mod_relical_terms')->orderBy('id')->get()->all();
        self::assertCount(2, $rows);
        $latest = $rows[1];
        self::assertSame('admin:3', $latest->saved_by);
        self::assertStringContainsString('"block_cents":1200', (string) $latest->prices);
        $effective = new \DateTimeImmutable((string) $latest->effective_from);
        self::assertGreaterThanOrEqual($before->setTime((int) $before->format('H'), (int) $before->format('i'), (int) $before->format('s')), $effective);
        self::assertLessThanOrEqual($after, $effective);
        self::assertSame([], ActivityLog::messages());
    }

    public function testAPageLoadWithTheSameSettingsWritesNothing(): void
    {
        $this->save('10.00');
        HookRegistry::fire('AdminAreaPage', ['filename' => 'configaddonmods']);
        HookRegistry::fire('AdminAreaPage', ['filename' => 'configaddonmods']);

        self::assertSame(1, $this->db->table('mod_relical_terms')->count());
    }

    public function testOtherAdminPagesLeaveTheTermsToTheNextSync(): void
    {
        $this->save('10.00');
        $answers = HookRegistry::fire('AdminAreaPage', ['filename' => 'clientssummary']);

        self::assertSame([[]], $answers);
        self::assertSame(0, $this->db->table('mod_relical_terms')->count());
    }

    public function testWithoutAnAdministratorInTheSessionTheSaveIsStillFrozen(): void
    {
        unset($_SESSION['adminid']);
        $this->save('10.00');
        HookRegistry::fire('AdminAreaPage', ['filename' => 'configaddonmods']);

        self::assertSame('admin', $this->db->table('mod_relical_terms')->value('saved_by'));
    }

    public function testAFailureIsLoggedAndNeverStopsThePage(): void
    {
        $this->save('10.00');
        $this->db->getSchemaBuilder()->drop('mod_relical_terms');

        $answers = HookRegistry::fire('AdminAreaPage', ['filename' => 'configaddonmods']);

        self::assertSame([[]], $answers);
        self::assertCount(1, ActivityLog::messages());
        self::assertStringContainsString('could not freeze the saved settings into terms', ActivityLog::messages()[0]);
    }
}
