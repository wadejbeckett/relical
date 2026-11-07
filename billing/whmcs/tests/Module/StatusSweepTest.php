<?php

declare(strict_types=1);

namespace Relical\Whmcs\Tests\Module;

use Relical\Whmcs\Tests\Stubs\ActivityLog;
use Relical\Whmcs\Tests\Stubs\HookRegistry;
use Relical\Whmcs\Tests\Support\WhmcsTables;
use WHMCS\Module\Server\Relical\Lifecycle\IntentStore;
use WHMCS\Module\Server\Relical\Lifecycle\StatusSweep;
use WHMCS\Module\Server\Relical\Support\HookGuard;
use WHMCS\Module\Server\Relical\Whmcs\BindingRow;

/**
 * The addon status hooks and the daily status sweep (plan W12b, D4): every
 * status change reaches the intents, whether WHMCS fired a hook for it or
 * not, and every ended addon is handed to the final charger.
 */
final class StatusSweepTest extends LifecycleSceneTestCase
{
    public function testTheHooksAreRegistered(): void
    {
        foreach (['AddonActivated', 'AddonSuspended', 'AddonUnsuspended', 'AddonTerminated', 'AddonCancelled', 'AddonDeleted', 'InvoicePaid'] as $hook) {
            self::assertCount(1, HookRegistry::for($hook), $hook);
        }
        self::assertCount(1, HookRegistry::for('AfterCronJob'));
        self::assertSame([1, 20, 20, 90], array_column(HookRegistry::for('DailyCronJob'), 'priority'));
    }

    public function testCancelledByHandEndsTheArchiveAndPlansTheFinal(): void
    {
        $this->created(201);
        $this->setStatus(201, 'Cancelled');

        $this->addonHook('AddonCancelled', 201);

        self::assertSame([IntentStore::ENDED, IntentStore::REASON_STATUS, true], $this->intentState(201));
        self::assertSame([[201, '2026-11-06 13:00:00']], $this->finals->settled);
        $this->cron();
        self::assertSame('ended', $this->record(self::MAIN)['api']);
        self::assertSame(BindingRow::ENDED, $this->repo->binding(201)?->state);
        self::assertSame([IntentStore::ENDED, IntentStore::REASON_STATUS, false], $this->intentState(201));
    }

    public function testAddonDeletedWithOnlyItsIdEndsFromTheBinding(): void
    {
        $this->created(201);
        $this->later('+2 hours');
        $this->db->table('tblhostingaddons')->where('id', 201)->delete();

        $this->addonHook('AddonDeleted', 201);

        self::assertSame([IntentStore::ENDED, IntentStore::REASON_STATUS, true], $this->intentState(201));
        self::assertSame([[201, '2026-11-06 15:00:00']], $this->finals->settled);
        $this->cron();
        self::assertSame('ended', $this->record(self::MAIN)['api']);
        self::assertFalse($this->intent(201)?->isOpen());
    }

    public function testAnAddonDeletedWithNoHookIsEndedByTheSweep(): void
    {
        $this->created(201);
        $this->cron();
        self::assertSame([IntentStore::ON, false], [$this->intent(201)?->desired, $this->intent(201)?->isOpen()]);
        self::assertSame(BindingRow::BOUND, $this->repo->binding(201)?->state);
        $this->later('+2 hours');
        // A cascade, a hook that failed, or a row deleted in SQL.
        $this->db->table('tblhostingaddons')->where('id', 201)->delete();

        $this->dailyCron();

        self::assertSame([IntentStore::ENDED, IntentStore::REASON_STATUS, true], $this->intentState(201));
        self::assertSame([[201, '2026-11-06 15:00:00']], $this->finals->settled);
        $before = count($this->operations());
        $this->cron();
        self::assertSame(['archive-end'], $this->operationsSince($before));
        self::assertSame('ended', $this->record(self::MAIN)['api']);
        self::assertSame(BindingRow::ENDED, $this->repo->binding(201)?->state);
        self::assertSame([IntentStore::ENDED, IntentStore::REASON_STATUS, false], $this->intentState(201));
    }

    public function testASecondTerminateDoesNotMoveTheEnd(): void
    {
        $this->created(201);
        self::assertSame('success', $this->call('TerminateAccount', 201));
        self::assertSame([[201, '2026-11-06 13:00:00']], $this->finals->settled);

        // The administrator presses Terminate again 40 days later.
        $this->later('+40 days');
        self::assertSame('success', $this->call('TerminateAccount', 201));
        $this->dailyCron();
        $this->later('+1 day');
        $this->dailyCron();

        self::assertNotEmpty($this->finals->settled);
        foreach ($this->finals->settled as $settled) {
            self::assertSame([201, '2026-11-06 13:00:00'], $settled);
        }
        self::assertSame([IntentStore::ENDED, false], [$this->intent(201)?->desired, $this->intent(201)?->isOpen()]);
    }

    public function testAnEndAfterTheAddonWasActiveAgainIsANewEnd(): void
    {
        $this->created(201);
        self::assertSame('success', $this->call('TerminateAccount', 201));
        $this->later('+2 days');
        $this->setStatus(201, 'Active');
        $this->addonHook('AddonActivated', 201);
        $this->cron();
        $this->later('+3 days');
        $this->setStatus(201, 'Cancelled');

        $this->addonHook('AddonCancelled', 201);

        self::assertSame([201, '2026-11-11 13:00:00'], $this->finals->settled[count($this->finals->settled) - 1]);
    }

    public function testFraudSetByHandWithNoHookIsEndedByTheSweep(): void
    {
        $this->created(201);
        $this->later('+1 day');
        $this->setStatus(201, 'Fraud');

        $this->dailyCron();

        self::assertSame([IntentStore::ENDED, IntentStore::REASON_STATUS, true], $this->intentState(201));
        $this->cron();
        self::assertSame('ended', $this->record(self::MAIN)['api']);
    }

    public function testTerminatedByHandPlansTheFinalOnceADayFromTheSameEnd(): void
    {
        $this->created(201);
        $this->db->table('mod_relical_readings')->where('addon_id', 201)->exists() || self::fail('no reading to bill');
        $this->later('+3 hours');
        $this->setStatus(201, 'Terminated');

        $this->dailyCron();
        $this->later('+1 day');
        $this->dailyCron();

        self::assertSame([[201, '2026-11-06 16:00:00'], [201, '2026-11-06 16:00:00']], $this->finals->settled);
        $this->cron();
        self::assertSame('ended', $this->record(self::MAIN)['api']);
    }

    public function testAnEndedAddonWithNothingToBillIsNotHandedToTheFinalCharger(): void
    {
        $this->addon(201, ['status' => 'Cancelled']);

        $this->dailyCron();

        self::assertSame([IntentStore::ENDED, IntentStore::REASON_STATUS, true], $this->intentState(201));
        self::assertSame([], $this->finals->settled);
    }

    public function testTheSweepLeavesConfirmedStatesAlone(): void
    {
        $this->created(201);
        $before = $this->intent(201);

        $this->dailyCron();
        $this->cron();

        self::assertEquals($before, $this->intent(201));
        self::assertSame([], $this->finals->settled);
    }

    public function testTheSweepReleasesTheChoiceOfACancelledPendingAddon(): void
    {
        $this->addon(202, ['status' => 'Cancelled']);
        $this->chosen(202, self::SHOP, 23, 'shop.example.test');

        $this->dailyCron();
        $this->cron();

        self::assertSame(BindingRow::RELEASED, $this->repo->binding(202)?->state);
        self::assertNull($this->repo->guidHolder(self::SHOP));
        // Only the daily reconciliation's read of the server's usage.
        self::assertSame(['usage'], $this->operations());
    }

    public function testAHookForAnotherModulesAddonDoesNothing(): void
    {
        $other = WhmcsTables::insert($this->db, 'tbladdons', ['name' => 'Backups', 'billingcycle' => 'recurring', 'type' => 'other', 'module' => '']);
        $this->addon(205, ['addonid' => $other, 'status' => 'Suspended']);

        $this->addonHook('AddonSuspended', 205);
        $this->dailyCron();

        self::assertNull($this->intent(205));
        self::assertSame([], ActivityLog::messages());
    }

    public function testOutsideTheScopeOnlyAnAddonTheModuleBoundIsFollowed(): void
    {
        $this->created(201);
        $this->addon(202, ['status' => 'Active']);
        $this->setting('scope_client_ids', '999');
        $this->setStatus(201, 'Suspended');
        $this->setStatus(202, 'Suspended');

        $this->addonHook('AddonSuspended', 201);
        $this->addonHook('AddonSuspended', 202);
        $this->dailyCron();

        self::assertSame([IntentStore::FROZEN, IntentStore::REASON_STATUS, true], $this->intentState(201));
        self::assertNull($this->intent(202));
    }

    public function testAFaultInAHookIsCaughtAndWhmcsGoesOn(): void
    {
        $this->db->getSchemaBuilder()->drop('mod_relical_intents');

        $this->addonHook('AddonSuspended', 201);

        $row = (array) $this->db->table('mod_relical_differences')->first();
        self::assertSame([HookGuard::DIFFERENCE_GROUP, HookGuard::DIFFERENCE_KIND], [(int) $row['group'], $row['kind']]);
        self::assertStringStartsWith('AddonSuspended: ', (string) $row['detail']);
    }

    public function testTheSweepIsBuiltFromWhmcs(): void
    {
        self::assertInstanceOf(StatusSweep::class, StatusSweep::fromWhmcs());
    }
}
