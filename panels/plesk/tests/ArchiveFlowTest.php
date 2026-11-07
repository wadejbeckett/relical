<?php

declare(strict_types=1);

namespace Noiz\Relical\Tests;

use Noiz\Relical\ArchiveAccess;
use Noiz\Relical\ArchiveFlow;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class ArchiveFlowTest extends TestCase
{
    /**
     * Domain 23 (shop.example.test) belongs to subscription 17
     * (example.test).
     *
     * @param array<int, bool>                  $access     domain id => hasAccessToDomain
     * @param array<int, array<string, bool>>   $permission domain id => permission => held
     */
    private static function access(bool $admin, array $access, array $permission, int $domainId = 23): ArchiveAccess
    {
        return ArchiveAccess::decide(
            $admin,
            static fn (int $id): bool => $access[$id] ?? false,
            static fn (int $id, string $p): bool => $permission[$id][$p] ?? false,
            $domainId,
            static fn (int $id): ?array => in_array($id, [17, 23], true) ? ['id' => 17, 'name' => 'example.test'] : null
        );
    }

    /** @return array<int, array<string, bool>> */
    private static function both(bool $archive = true, bool $settings = true): array
    {
        $p = [ArchiveAccess::PERMISSION => $archive, ArchiveAccess::SETTINGS_PERMISSION => $settings];

        return [17 => $p, 23 => $p];
    }

    public function testTheOwnerOfTheSubscriptionIsLetIn(): void
    {
        $access = self::access(false, [17 => true, 23 => true], self::both());

        self::assertTrue($access->allowed());
        self::assertSame('example.test', $access->subscription(), 'the subscription, never the domain named');
        self::assertSame('17', $access->subscriptionId());
        self::assertTrue($access->maySettings());
        self::assertFalse($access->isAdmin());
    }

    public function testAViewerWhoCannotAccessTheDomainOrItsSubscriptionIsRefused(): void
    {
        foreach ([[17 => true], [23 => true], []] as $grants) {
            $access = self::access(false, $grants, self::both());
            self::assertFalse($access->allowed());
            self::assertSame(ArchiveAccess::NO_ACCESS, $access->refusal());
            self::assertNull($access->subscription());
            self::assertFalse($access->maySettings());
        }
    }

    public function testThePermissionIsAskedOfTheDomainAndOfTheSubscription(): void
    {
        $withoutOnSubscription = [23 => [ArchiveAccess::PERMISSION => true], 17 => [ArchiveAccess::PERMISSION => false]];
        self::assertSame(ArchiveAccess::NO_ACCESS, self::access(false, [17 => true, 23 => true], $withoutOnSubscription)->refusal());

        $withoutOnDomain = [23 => [ArchiveAccess::PERMISSION => false], 17 => [ArchiveAccess::PERMISSION => true]];
        self::assertSame(ArchiveAccess::NO_ACCESS, self::access(false, [17 => true, 23 => true], $withoutOnDomain)->refusal());

        $noSettings = self::access(false, [17 => true, 23 => true], self::both(true, false));
        self::assertTrue($noSettings->allowed());
        self::assertFalse($noSettings->maySettings());
    }

    public function testUnknownDomainsAndBadNamesAreRefused(): void
    {
        self::assertSame(ArchiveAccess::NO_DOMAIN, self::access(false, [], [], 0)->refusal());
        self::assertSame(ArchiveAccess::NO_DOMAIN, self::access(true, [], [], 99)->refusal());
        $server = ArchiveAccess::decide(true, static fn (): bool => true, static fn (): bool => true, 5, static fn (): array => ['id' => 5, 'name' => '_server']);
        self::assertSame(ArchiveAccess::BAD_NAME, $server->refusal());
    }

    public function testAnAdministratorPassesEveryCheck(): void
    {
        $access = self::access(true, [], []);

        self::assertTrue($access->allowed());
        self::assertTrue($access->maySettings());
        self::assertTrue($access->isAdmin());
    }

    public function testTheGateOfEveryAction(): void
    {
        $customer = self::access(false, [17 => true, 23 => true], self::both());
        $noSettings = self::access(false, [17 => true, 23 => true], self::both(true, false));
        $refused = self::access(false, [], self::both());

        foreach (array_keys(ArchiveFlow::ACTIONS) as $action) {
            self::assertSame(ArchiveFlow::PROCEED, ArchiveFlow::gate($customer, $action), $action);
            self::assertSame(ArchiveFlow::DENY, ArchiveFlow::gate($refused, $action), $action);
        }
        self::assertSame(ArchiveFlow::PROCEED, ArchiveFlow::gate($noSettings, 'index'));
        self::assertSame(ArchiveFlow::PROCEED, ArchiveFlow::gate($noSettings, 'restore'));
        self::assertSame(ArchiveFlow::PROCEED, ArchiveFlow::gate($noSettings, 'status'));
        self::assertSame(ArchiveFlow::DENY, ArchiveFlow::gate($noSettings, 'settings'));
        self::assertSame(ArchiveFlow::DENY, ArchiveFlow::gate($noSettings, 'removal'));
        self::assertSame(ArchiveFlow::DENY, ArchiveFlow::gate($customer, 'purge'), 'an unknown action');
    }

    /** @return array<string, mixed> */
    private static function answer(array $domains, string $id = '17', string $name = 'example.test'): array
    {
        return ['subscription' => ['id' => $id, 'name' => $name], 'domains' => $domains];
    }

    public function testTheButtonShowsForAnActiveOrFrozenArchiveOnly(): void
    {
        $access = self::access(false, [17 => true, 23 => true], self::both());
        $domain = static fn (string $state, ?string $archive = 'a3f9c2e17b4d5a608'): array => ['id' => '17', 'name' => 'example.test', 'guid' => '6f1c2d3e-4b5a-4c6d-8e7f-9a0b1c2d3e4f', 'archive' => $archive, 'state' => $state];

        self::assertTrue(ArchiveFlow::buttonVisible($access, ArchiveFlow::domains(self::answer([$domain('active')]), '17', 'example.test')));
        self::assertTrue(ArchiveFlow::buttonVisible($access, ArchiveFlow::domains(self::answer([$domain('frozen')]), '17', 'example.test')));
        self::assertFalse(ArchiveFlow::buttonVisible($access, ArchiveFlow::domains(self::answer([$domain('blocked', null)]), '17', 'example.test')));
        self::assertFalse(ArchiveFlow::buttonVisible($access, ArchiveFlow::domains(self::answer([$domain('held')]), '17', 'example.test')), 'a held archive is the administrator\'s');
        self::assertFalse(ArchiveFlow::buttonVisible($access, []));
        self::assertFalse(ArchiveFlow::buttonVisible(self::access(false, [], self::both()), [$domain('active')]), 'not without access');
        self::assertFalse(ArchiveFlow::buttonVisible(self::access(false, [17 => true, 23 => true], self::both(false)), [$domain('active')]), 'not without the permission');
    }

    public function testTheDomainsAnswerMustBeThatOfTheViewersSubscription(): void
    {
        foreach ([self::answer([], '18'), self::answer([], '17', 'other.example.test'), ['error' => 'busy'], null, ['domains' => 'x']] as $data) {
            try {
                ArchiveFlow::domains($data, '17', 'example.test');
                self::fail('accepted ' . json_encode($data));
            } catch (RuntimeException $e) {
                self::assertNotSame('', $e->getMessage());
            }
        }
        self::assertSame([], ArchiveFlow::domains(self::answer([]), '17', 'example.test'));
    }

    /**
     * Frozen means frozen (plan 5.9 item 8): the settings page offers no
     * change while the administrator froze the subscription or the core
     * lists any of its archives frozen (by the administrator, the control
     * interface or the panel's suspension).
     */
    public function testTheSettingsAreClosedWhileAnArchiveOfTheSubscriptionIsFrozen(): void
    {
        $doc = static fn (bool $frozen): array => ['admin' => ['frozen' => $frozen]];
        $active = ['name' => 'example.test', 'state' => 'active'];
        $frozen = ['name' => 'shop.example.test', 'state' => 'frozen'];
        $blocked = ['name' => 'twin.example.test', 'state' => 'blocked'];

        self::assertFalse(ArchiveFlow::settingsFrozen($doc(false), []));
        self::assertFalse(ArchiveFlow::settingsFrozen($doc(false), [$active, $blocked]));
        self::assertTrue(ArchiveFlow::settingsFrozen($doc(false), [$active, $frozen]), 'a frozen domain of the subscription');
        self::assertTrue(ArchiveFlow::settingsFrozen($doc(false), [$frozen]));
        self::assertTrue(ArchiveFlow::settingsFrozen($doc(true), [$active]), 'the administrator\'s freeze, before the core lists it');
        self::assertTrue(ArchiveFlow::settingsFrozen($doc(true), []), 'the administrator\'s freeze of a subscription not archived yet');
    }

    /**
     * Frozen means frozen (plan 5.9 item 8): the administrator's freeze
     * reaches the overview and the restore page at once, before the next
     * archive run brings the core's recorded state up to date. Every
     * archived domain then reads as frozen (one sentence, no restore).
     */
    public function testTheAdministratorsFreezeClosesEveryArchiveOfTheSubscriptionAtOnce(): void
    {
        $domains = [
            ['id' => '17', 'name' => 'example.test', 'guid' => 'g1', 'archive' => 'a1', 'state' => 'active'],
            ['id' => '23', 'name' => 'shop.example.test', 'guid' => 'g2', 'archive' => 'a2', 'state' => 'blocked'],
        ];

        self::assertSame($domains, ArchiveFlow::withAdminFreeze($domains, ['admin' => ['frozen' => false]]));
        $frozen = ArchiveFlow::withAdminFreeze($domains, ['admin' => ['frozen' => true]]);
        self::assertSame(['frozen', 'frozen'], array_column($frozen, 'state'));
        self::assertSame(array_column($domains, 'name'), array_column($frozen, 'name'), 'the same domains, only closed');
        self::assertSame([], ArchiveFlow::restorable($frozen));
        self::assertSame([], ArchiveFlow::withAdminFreeze([], ['admin' => ['frozen' => true]]));
    }

    public function testOnlyAnActiveArchiveCanBeRestored(): void
    {
        self::assertSame(['example.test'], ArchiveFlow::restorable([
            ['name' => 'example.test', 'state' => 'active'],
            ['name' => 'shop.example.test', 'state' => 'frozen'],
            ['name' => 'twin.example.test', 'state' => 'blocked'],
        ]));
    }
}
