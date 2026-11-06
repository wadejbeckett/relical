<?php

declare(strict_types=1);

namespace Noiz\Relical\Tests;

use Noiz\Relical\RestoreAccess;
use PHPUnit\Framework\TestCase;

final class RestoreAccessTest extends TestCase
{
    /** Domain 10 is the subscription example.test; 11 is its subdomain; 20 belongs to another customer. */
    private const DOMAINS = [
        10 => ['id' => 10, 'name' => 'example.test', 'plan_items' => ['relical-web']],
        11 => ['id' => 10, 'name' => 'example.test', 'plan_items' => ['relical-web']],
        20 => ['id' => 20, 'name' => 'other.example.test', 'plan_items' => ['relical-mail', 'relical-web']],
        30 => ['id' => 30, 'name' => 'bare.example.test', 'plan_items' => []],
        40 => ['id' => 40, 'name' => '_server', 'plan_items' => ['relical-web']],
        41 => ['id' => 41, 'name' => 'Not A Domain', 'plan_items' => ['relical-web']],
        // Subscriptions without web hosting (mail-only customers).
        50 => ['id' => 50, 'name' => 'mailonly.example.test', 'plan_items' => ['relical-mail', 'relical-web'], 'hosting' => false],
        51 => ['id' => 51, 'name' => 'mailitem.example.test', 'plan_items' => ['relical-mail'], 'hosting' => false],
        52 => ['id' => 52, 'name' => 'webitem.example.test', 'plan_items' => ['relical-web'], 'hosting' => false],
        60 => ['id' => 60, 'name' => 'hosted.example.test', 'plan_items' => ['relical-mail', 'relical-web'], 'hosting' => true],
    ];

    /** @var list<int> */
    private array $lookedUp = [];

    /**
     * @param list<int>  $access     domains the viewer may access
     * @param ?list<int> $permission domains where the viewer holds the restore permission (null: wherever it has access)
     */
    private function decide(bool $admin, array $access, int $domainId, string $scope = 'plan-items', ?array $permission = null): RestoreAccess
    {
        $this->lookedUp = [];
        $permission ??= $access;

        return RestoreAccess::decide(
            $admin,
            static fn (int $id): bool => in_array($id, $access, true),
            static fn (int $id): bool => in_array($id, $permission, true),
            $domainId,
            function (int $id): ?array {
                $this->lookedUp[] = $id;
                return self::DOMAINS[$id] ?? null;
            },
            $scope
        );
    }

    public function testCustomerOwnSubscriptionIsAllowedWithItsFeatures(): void
    {
        $access = $this->decide(false, [10, 11], 10);

        self::assertTrue($access->allowed());
        self::assertNull($access->refusal());
        self::assertSame('example.test', $access->subscription());
        self::assertSame(['files', 'db'], $access->features());
        self::assertTrue($access->may('files'));
        self::assertFalse($access->may('mail'));
        self::assertFalse($access->isAdmin());
        self::assertTrue($access->covered());
    }

    public function testASubdomainActsOnItsSubscription(): void
    {
        $access = $this->decide(false, [10, 11], 11);

        self::assertTrue($access->allowed());
        self::assertSame('example.test', $access->subscription());
    }

    public function testAForeignDomainIsRefusedBeforeItIsLookedUp(): void
    {
        $access = $this->decide(false, [10, 11], 20);

        self::assertFalse($access->allowed());
        self::assertSame(RestoreAccess::NO_ACCESS, $access->refusal());
        self::assertNull($access->subscription());
        self::assertSame([], $access->features());
        self::assertSame([], $this->lookedUp);
    }

    public function testAccessToTheDomainButNotItsSubscriptionIsRefused(): void
    {
        $access = $this->decide(false, [11], 11);

        self::assertSame(RestoreAccess::NO_ACCESS, $access->refusal());
        self::assertNull($access->subscription());
    }

    public function testAMissingOrZeroIdIsRefused(): void
    {
        self::assertSame(RestoreAccess::NO_DOMAIN, $this->decide(false, [0], 0)->refusal());
        self::assertSame(RestoreAccess::NO_DOMAIN, $this->decide(true, [], -5)->refusal());
        self::assertSame([], $this->lookedUp);
        self::assertSame(RestoreAccess::NO_DOMAIN, $this->decide(false, [99], 99)->refusal());
        self::assertSame(RestoreAccess::NO_DOMAIN, $this->decide(true, [], 99)->refusal());
    }

    public function testASubscriptionWithoutCoverageIsRefusedAsNotCovered(): void
    {
        $access = $this->decide(false, [30], 30);

        self::assertFalse($access->allowed());
        self::assertSame(RestoreAccess::NOT_COVERED, $access->refusal());
        self::assertSame('bare.example.test', $access->subscription());
        self::assertSame([], $access->features());
        self::assertFalse($access->may('files'));
        self::assertFalse($access->covered());
    }

    public function testAnUnknownScopeCoversNothing(): void
    {
        self::assertSame(RestoreAccess::NOT_COVERED, $this->decide(false, [10], 10, 'everything')->refusal());
    }

    public function testScopeAllCoversEveryFeature(): void
    {
        $access = $this->decide(false, [30], 30, 'all');

        self::assertTrue($access->allowed());
        self::assertSame(['mail', 'files', 'db'], $access->features());
    }

    public function testTheServerRepositoryAndBadNamesAreNeverReachable(): void
    {
        self::assertSame(RestoreAccess::BAD_NAME, $this->decide(false, [40], 40, 'all')->refusal());
        self::assertSame(RestoreAccess::BAD_NAME, $this->decide(true, [], 40, 'all')->refusal());
        self::assertNull($this->decide(true, [], 40)->subscription());
        self::assertSame(RestoreAccess::BAD_NAME, $this->decide(true, [], 41)->refusal());
    }

    public function testAnAdministratorMayActOnAnySubscription(): void
    {
        $foreign = $this->decide(true, [], 20);
        self::assertTrue($foreign->allowed());
        self::assertSame('other.example.test', $foreign->subscription());
        self::assertTrue($foreign->isAdmin());

        $uncovered = $this->decide(true, [], 30);
        self::assertTrue($uncovered->allowed());
        self::assertSame(['mail', 'files', 'db'], $uncovered->features());
        self::assertFalse($uncovered->covered(), 'the button stays hidden on an uncovered subscription');
        self::assertTrue($foreign->covered());
    }

    public function testWithoutTheRestorePermissionTheViewerIsRefusedBeforeAnyLookup(): void
    {
        // For example an additional user whose role does not grant it.
        $access = $this->decide(false, [10, 11], 10, 'plan-items', []);

        self::assertSame(RestoreAccess::NO_ACCESS, $access->refusal());
        self::assertSame([], $this->lookedUp);
    }

    public function testAnAdministratorNeedsNoPermission(): void
    {
        self::assertTrue($this->decide(true, [], 10, 'plan-items', [])->allowed());
    }

    public function testThePermissionIsCheckedOnTheSubscriptionAsWellAsTheSubdomain(): void
    {
        // Permission true for subdomain 11, switched off on its subscription 10.
        $access = $this->decide(false, [10, 11], 11, 'plan-items', [11]);

        self::assertFalse($access->allowed());
        self::assertSame(RestoreAccess::NO_ACCESS, $access->refusal());

        self::assertTrue($this->decide(false, [10, 11], 11, 'plan-items', [10, 11])->allowed());
        self::assertTrue($this->decide(true, [], 11, 'plan-items', [])->allowed(), 'administrators are not asked');
    }

    public function testWithoutWebHostingOnlyMailCanBeRestored(): void
    {
        foreach (['all', 'plan-items'] as $scope) {
            $access = $this->decide(false, [50], 50, $scope);

            self::assertTrue($access->allowed(), $scope);
            self::assertTrue($access->covered(), $scope);
            self::assertSame(['mail'], $access->features(), $scope);
            self::assertSame(['files', 'db'], $access->withoutHosting(), $scope);
            self::assertTrue($access->may('mail'), $scope);
            self::assertFalse($access->may('files'), $scope);
            self::assertFalse($access->may('db'), $scope);
        }
    }

    public function testAnAdministratorCannotRestoreFilesOrDatabasesWithoutWebHostingEither(): void
    {
        $access = $this->decide(true, [], 50);

        self::assertTrue($access->allowed());
        self::assertSame(['mail'], $access->features());
        self::assertSame(['files', 'db'], $access->withoutHosting());
    }

    public function testWithoutWebHostingTheMissingUnitsAreOnlyThoseThePlanWouldGive(): void
    {
        $mail = $this->decide(false, [51], 51);
        self::assertSame(['mail'], $mail->features());
        self::assertSame([], $mail->withoutHosting(), 'a mail-only plan never offered files or databases');

        $web = $this->decide(false, [52], 52);
        self::assertTrue($web->allowed(), 'the plan includes Relical, so the page opens and says why nothing can be restored');
        self::assertSame([], $web->features());
        self::assertSame(['files', 'db'], $web->withoutHosting());
    }

    public function testAHostedSubscriptionKeepsEveryUnit(): void
    {
        self::assertSame(['mail', 'files', 'db'], $this->decide(false, [60], 60)->features());
        self::assertSame([], $this->decide(false, [60], 60)->withoutHosting());
        self::assertSame([], $this->decide(false, [10], 10)->withoutHosting(), 'no hosting key: hosted');
    }
}
