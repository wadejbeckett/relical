<?php

declare(strict_types=1);

namespace Noiz\Relical\Tests;

use InvalidArgumentException;
use Noiz\Relical\Coverage;
use PHPUnit\Framework\TestCase;

final class CoverageTest extends TestCase
{
    public function testScopeAllCoversEverySubscriptionWithEveryFeature(): void
    {
        self::assertSame(['mail', 'files', 'db'], Coverage::features('all', []));
        self::assertTrue(Coverage::isCovered('all', []));
    }

    public function testPlanItemsGiveTheirFeatures(): void
    {
        self::assertSame(['files', 'db'], Coverage::features('plan-items', ['relical-web']));
        self::assertSame(['files', 'db'], Coverage::features('plan-items', ['relical-web', 'other', 'relical-mail']));
    }

    /**
     * Since 0.3.0 relical-mail ("Email archiving and backup") gives no
     * backup feature: it switches archiving on for the main domain, in
     * scope plan-items only.
     */
    public function testTheMailItemSwitchesArchivingOnInsteadOfAMailBackup(): void
    {
        self::assertSame([], Coverage::features('plan-items', ['relical-mail']));
        self::assertTrue(Coverage::archivesByPlan('plan-items', ['relical-mail']));
        self::assertTrue(Coverage::archivesByPlan('plan-items', ['relical-web', 'relical-mail']));
        self::assertFalse(Coverage::archivesByPlan('plan-items', ['relical-web']));
        self::assertFalse(Coverage::archivesByPlan('all', ['relical-mail']), 'scope all never switches archiving on');
        self::assertFalse(Coverage::archivesByPlan('plan-items', ['urn:ext:relical:plan-item-sdk:relical-mail']), 'keys, not Plesk names');
    }

    /** The mail snapshots the item made before 0.3.0 stay restorable by the customer. */
    public function testTheMailItemStillOpensTheMailRestore(): void
    {
        self::assertSame(['mail'], Coverage::restoreFeatures('plan-items', ['relical-mail']));
        self::assertSame(['mail', 'files', 'db'], Coverage::restoreFeatures('plan-items', ['relical-web', 'relical-mail']));
        self::assertSame(['files', 'db'], Coverage::restoreFeatures('plan-items', ['relical-web']));
        self::assertSame(['mail', 'files', 'db'], Coverage::restoreFeatures('all', []));
    }

    public function testThePlanItemIsRelabelled(): void
    {
        $hook = (string) file_get_contents(__DIR__ . '/../plib/hooks/PlanItems.php');

        self::assertStringContainsString("Coverage::ITEM_MAIL => 'Email archiving and backup (Relical)'", $hook);
        self::assertStringNotContainsString('Mail backup (Relical)', $hook);
        self::assertSame('relical-mail', Coverage::ITEM_MAIL, 'the key is kept across the upgrade');
    }

    public function testNoRelicalItemMeansNotCovered(): void
    {
        self::assertSame([], Coverage::features('plan-items', ['some-other-extension-item']));
        self::assertFalse(Coverage::isCovered('plan-items', []));
    }

    public function testUnknownScopeIsRefused(): void
    {
        self::assertFalse(Coverage::isValidScope('everything'));
        $this->expectException(InvalidArgumentException::class);
        Coverage::isCovered('everything', ['relical-mail']);
    }
}
