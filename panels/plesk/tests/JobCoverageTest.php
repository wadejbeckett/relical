<?php

declare(strict_types=1);

namespace Noiz\Relical\Tests;

use Noiz\Relical\JobCoverage;
use PHPUnit\Framework\TestCase;

/**
 * Whether a job's choice takes one subscription (rules 1, 2, 3 and 10 of
 * the working model): true, false, or null when a fact it needs was not
 * read.
 */
final class JobCoverageTest extends TestCase
{
    private const SUB = '6f1c2d3e-0000-4000-8000-000000000001';
    private const OTHER_SUB = '6f1c2d3e-0000-4000-8000-000000000009';
    private const PLAN = '7d1e0000-0000-4000-8000-000000000001';
    private const ADDON = '8c300000-0000-4000-8000-000000000001';
    private const RESELLER_PLAN = '7d1e0000-0000-4000-8000-000000000002';
    private const CUSTOMER = 'c9283200-0000-4000-8000-000000000001';
    private const RESELLER = '370f0000-0000-4000-8000-000000000001';

    /**
     * @param list<string> $items
     * @param list<string> $except
     * @return array<string, mixed>
     */
    private static function entry(string $kind, array $items = [], array $except = []): array
    {
        return ['id' => 'j1', 'name' => 'Nightly', 'covers' => ['kind' => $kind, 'items' => $items], 'except' => $except];
    }

    /**
     * A webspace array as PleskSource::webspaces() gives it with every
     * fact read: a customer's subscription on the administrator's service
     * plan with an add-on plan, the switch on, not locked.
     *
     * @param array<string, mixed> $over
     * @return array<string, mixed>
     */
    private static function sub(array $over = []): array
    {
        return $over + [
            'id' => 17,
            'name' => 'example.test',
            'guid' => self::SUB,
            'status' => 0,
            'switch' => true,
            'switch_error' => '',
            'locked' => false,
            'plan_guids' => [self::PLAN, self::ADDON],
            'main_plan' => ['guid' => self::PLAN, 'name' => 'Default Domain', 'reseller' => null],
            'main_plan_error' => '',
            'owner_guid' => self::CUSTOMER,
            'reseller' => null,
            'owner_facts_error' => '',
        ];
    }

    public function testTheWholeServerTakesEverySubscription(): void
    {
        self::assertTrue(JobCoverage::takes(self::entry('server'), self::sub()));
        self::assertTrue(JobCoverage::takes(self::entry('server'), self::sub(['switch' => false, 'main_plan' => null, 'owner_guid' => null])));
        // No fact asked at all: the whole server needs none.
        self::assertTrue(JobCoverage::takes(self::entry('server'), ['id' => 17, 'name' => 'example.test', 'guid' => self::SUB]));
    }

    public function testSwitchedOnTakesTheSwitchAsPleskGivesIt(): void
    {
        $entry = self::entry('switched_on');
        self::assertTrue(JobCoverage::takes($entry, self::sub(['switch' => true])));
        self::assertFalse(JobCoverage::takes($entry, self::sub(['switch' => false])));
        self::assertNull(JobCoverage::takes($entry, self::sub(['switch' => null, 'switch_error' => 'the answer has no value of it'])));
    }

    public function testSwitchedOnIsUnknownWhenTheSwitchWasNotAsked(): void
    {
        $sub = self::sub();
        unset($sub['switch'], $sub['switch_error'], $sub['locked']);

        self::assertNull(JobCoverage::takes(self::entry('switched_on'), $sub));
    }

    public function testALockedSubscriptionUsesTheSwitchPleskGives(): void
    {
        $entry = self::entry('switched_on');
        self::assertTrue(JobCoverage::takes($entry, self::sub(['locked' => true, 'switch' => true])));
        self::assertFalse(JobCoverage::takes($entry, self::sub(['locked' => true, 'switch' => false])));
    }

    public function testASuspendedSubscriptionIsTakenLikeTheRest(): void
    {
        $suspended = self::sub(['status' => 16]);
        self::assertTrue(JobCoverage::takes(self::entry('server'), $suspended));
        self::assertTrue(JobCoverage::takes(self::entry('switched_on'), $suspended));
        self::assertTrue(JobCoverage::takes(self::entry('plans', [self::PLAN]), $suspended));
        self::assertTrue(JobCoverage::takes(self::entry('clients', [self::CUSTOMER]), $suspended));
        self::assertTrue(JobCoverage::takes(self::entry('subscriptions', [self::SUB]), $suspended));
    }

    public function testPlansTakeASubscriptionWhoseMainPlanIsListed(): void
    {
        self::assertTrue(JobCoverage::takes(self::entry('plans', [self::RESELLER_PLAN, self::PLAN]), self::sub()));
        self::assertFalse(JobCoverage::takes(self::entry('plans', [self::RESELLER_PLAN]), self::sub()));
    }

    public function testPlansTakeAResellersServicePlanTheSame(): void
    {
        $sub = self::sub([
            'plan_guids' => [self::RESELLER_PLAN],
            'main_plan' => ['guid' => self::RESELLER_PLAN, 'name' => 'Reseller plan', 'reseller' => ['id' => '9', 'login' => 'res1', 'guid' => self::RESELLER]],
        ]);

        self::assertTrue(JobCoverage::takes(self::entry('plans', [self::RESELLER_PLAN]), $sub));
    }

    public function testPlansNeverTakeASubscriptionByAnAddOnPlan(): void
    {
        self::assertFalse(JobCoverage::takes(self::entry('plans', [self::ADDON]), self::sub()));
        // A subscription that follows no service plan, only an add-on plan.
        $custom = self::sub(['plan_guids' => [self::ADDON], 'main_plan' => null, 'main_plan_error' => '']);
        self::assertFalse(JobCoverage::takes(self::entry('plans', [self::ADDON]), $custom));
    }

    public function testPlansAreUnknownWhenTheMainPlanWasNotRead(): void
    {
        $sub = self::sub(['main_plan' => null, 'main_plan_error' => 'the plan 7d1e...: it is missing from the answer']);
        self::assertNull(JobCoverage::takes(self::entry('plans', [self::PLAN]), $sub));

        $notAsked = self::sub();
        unset($notAsked['plan_guids'], $notAsked['main_plan'], $notAsked['main_plan_error']);
        self::assertNull(JobCoverage::takes(self::entry('plans', [self::PLAN]), $notAsked));
    }

    public function testClientsTakeASubscriptionOfAListedCustomer(): void
    {
        self::assertTrue(JobCoverage::takes(self::entry('clients', [self::CUSTOMER]), self::sub()));
        self::assertFalse(JobCoverage::takes(self::entry('clients', [self::RESELLER]), self::sub()));
    }

    public function testClientsTakeAResellersOwnSubscriptionAndItsCustomers(): void
    {
        $reseller = ['id' => '9', 'login' => 'res1', 'guid' => self::RESELLER];
        $own = self::sub(['owner_guid' => self::RESELLER, 'reseller' => $reseller]);
        $customers = self::sub(['owner_guid' => self::CUSTOMER, 'reseller' => $reseller]);

        self::assertTrue(JobCoverage::takes(self::entry('clients', [self::RESELLER]), $own));
        self::assertTrue(JobCoverage::takes(self::entry('clients', [self::RESELLER]), $customers));
        // The customer alone takes only the customer's.
        self::assertFalse(JobCoverage::takes(self::entry('clients', [self::CUSTOMER]), $own));
    }

    public function testClientsNeverTakeTheAdministratorsSubscription(): void
    {
        $admins = self::sub(['owner_guid' => null, 'reseller' => null, 'owner_facts_error' => '']);

        self::assertFalse(JobCoverage::takes(self::entry('clients', [self::CUSTOMER, self::RESELLER]), $admins));
    }

    public function testClientsAreUnknownWhenTheOwnerOrTheResellerWasNotRead(): void
    {
        $entry = self::entry('clients', [self::RESELLER]);
        // The customer is read and not listed, its reseller unread.
        $resellerUnread = self::sub(['reseller' => null, 'owner_facts_error' => 'the resellers could not be read: timeout']);
        self::assertNull(JobCoverage::takes($entry, $resellerUnread));
        // The owner unread.
        $ownerUnread = self::sub(['owner_guid' => null, 'owner_facts_error' => 'the owner is unknown: Plesk gave neither owner-id nor owner-login']);
        self::assertNull(JobCoverage::takes($entry, $ownerUnread));
        // What was read is enough: the customer is listed, though the reseller is unread.
        self::assertTrue(JobCoverage::takes(self::entry('clients', [self::CUSTOMER]), $resellerUnread));
        // Not asked at all.
        $notAsked = self::sub();
        unset($notAsked['owner_guid'], $notAsked['reseller'], $notAsked['owner_facts_error']);
        self::assertNull(JobCoverage::takes($entry, $notAsked));
    }

    public function testSubscriptionsTakeTheListedOnesOnly(): void
    {
        self::assertTrue(JobCoverage::takes(self::entry('subscriptions', [self::OTHER_SUB, self::SUB]), self::sub()));
        self::assertFalse(JobCoverage::takes(self::entry('subscriptions', [self::OTHER_SUB]), self::sub()));
        // No fact is needed: unread facts change nothing.
        self::assertTrue(JobCoverage::takes(self::entry('subscriptions', [self::SUB]), self::sub(['switch' => null, 'main_plan' => null, 'main_plan_error' => 'x', 'owner_facts_error' => 'x'])));
    }

    public function testASubscriptionWithoutAUsableGuidIsTakenOnlyByTheWholeServer(): void
    {
        $sub = self::sub(['guid' => '']);
        self::assertTrue(JobCoverage::takes(self::entry('server'), $sub));
        self::assertFalse(JobCoverage::takes(self::entry('subscriptions', [self::SUB]), $sub));
    }

    /** @return array<string, array{0: string, 1: list<string>}> */
    public static function kindsWithExcept(): array
    {
        return [
            'server' => ['server', []],
            'switched_on' => ['switched_on', []],
            'plans' => ['plans', [self::PLAN]],
            'clients' => ['clients', [self::CUSTOMER]],
        ];
    }

    /**
     * @dataProvider kindsWithExcept
     * @param list<string> $items
     */
    public function testExceptTakesAListedSubscriptionOut(string $kind, array $items): void
    {
        self::assertTrue(JobCoverage::takes(self::entry($kind, $items, [self::OTHER_SUB]), self::sub()));
        self::assertFalse(JobCoverage::takes(self::entry($kind, $items, [self::OTHER_SUB, self::SUB]), self::sub()));
    }

    public function testExceptIsNotAppliedToOnlyTheseSubscriptions(): void
    {
        // BackupJobRules refuses such a record; were one given, "only these" is its own list.
        self::assertTrue(JobCoverage::takes(self::entry('subscriptions', [self::SUB], [self::SUB]), self::sub()));
    }

    public function testExceptWinsOverAnUnknownChoice(): void
    {
        $unread = self::sub(['switch' => null, 'switch_error' => 'x', 'main_plan' => null, 'main_plan_error' => 'x', 'owner_guid' => null, 'owner_facts_error' => 'x']);

        self::assertFalse(JobCoverage::takes(self::entry('switched_on', [], [self::SUB]), $unread));
        self::assertFalse(JobCoverage::takes(self::entry('plans', [self::PLAN], [self::SUB]), $unread));
        self::assertFalse(JobCoverage::takes(self::entry('clients', [self::CUSTOMER], [self::SUB]), $unread));
    }

    public function testAKindThisVersionDoesNotBuildIsUnknown(): void
    {
        self::assertNull(JobCoverage::takes(self::entry('plan_item', ['relical-mail']), self::sub()));
        self::assertNull(JobCoverage::takes(self::entry('nonsense'), self::sub()));
    }

    public function testGuidsCompareInLowerCase(): void
    {
        $sub = self::sub(['guid' => strtoupper(self::SUB)]);

        self::assertTrue(JobCoverage::takes(self::entry('subscriptions', [self::SUB]), $sub));
        self::assertFalse(JobCoverage::takes(self::entry('server', [], [self::SUB]), $sub));
    }
}
