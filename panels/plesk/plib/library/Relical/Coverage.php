<?php

declare(strict_types=1);

namespace Noiz\Relical;

use InvalidArgumentException;

/**
 * Which subscriptions Relical covers, and with which features.
 *
 * Scope `all` covers every subscription with every feature. Scope
 * `plan-items` covers a subscription only through the Relical plan items its
 * plan (or an add-on plan) carries: `relical-web` gives website files and
 * databases. `relical-mail` ("Email archiving and backup") gives no backup
 * feature since 0.3.0: in scope `plan-items` it switches email archiving
 * on for the subscription's main domain (design 4.6, row 6), and the
 * archive is that mail's backup. Scope `all` never switches archiving on.
 */
final class Coverage
{
    public const SCOPE_ALL = 'all';
    public const SCOPE_PLAN_ITEMS = 'plan-items';

    public const ITEM_MAIL = 'relical-mail';
    public const ITEM_WEB = 'relical-web';

    public const FEATURE_MAIL = 'mail';
    public const FEATURE_FILES = 'files';
    public const FEATURE_DB = 'db';

    /** @var list<string> every subscription feature, in backup order */
    public const ALL_FEATURES = [self::FEATURE_MAIL, self::FEATURE_FILES, self::FEATURE_DB];

    /**
     * @param list<string> $planItems the subscription's plan item keys
     * @return list<string> features, in backup order (mail, files, db)
     */
    public static function features(string $scope, array $planItems): array
    {
        if ($scope === self::SCOPE_ALL) {
            return self::ALL_FEATURES;
        }
        if ($scope !== self::SCOPE_PLAN_ITEMS) {
            // An unknown scope covers nothing rather than guessing.
            throw new InvalidArgumentException(sprintf('unknown scope "%s"', $scope));
        }

        $items = array_map('strval', $planItems);
        $features = [];
        if (in_array(self::ITEM_WEB, $items, true)) {
            $features[] = self::FEATURE_FILES;
            $features[] = self::FEATURE_DB;
        }

        return $features;
    }

    /**
     * The units a customer may restore from the backups: the features, and
     * in scope `plan-items` mail too when the plans carry `relical-mail`.
     * Until 0.3.0 that item gave the mail backup, and the mail snapshots it
     * made stay restorable until the retention forgets them; the archive
     * that the item now switches on has its own restore.
     *
     * @param list<string> $planItems
     * @return list<string> in backup order (mail, files, db)
     */
    public static function restoreFeatures(string $scope, array $planItems): array
    {
        $features = self::features($scope, $planItems);
        if (self::archivesByPlan($scope, $planItems)) {
            $features = array_values(array_intersect(self::ALL_FEATURES, array_merge([self::FEATURE_MAIL], $features)));
        }

        return $features;
    }

    /**
     * @param list<string> $planItems
     */
    public static function isCovered(string $scope, array $planItems): bool
    {
        return self::features($scope, $planItems) !== [];
    }

    /**
     * Whether the plan items switch email archiving on for the main domain
     * (the 4.6 table's row 6): only in scope `plan-items`, and only by
     * `relical-mail`. Scope `all` never does.
     *
     * @param list<string> $planItems
     */
    public static function archivesByPlan(string $scope, array $planItems): bool
    {
        return $scope === self::SCOPE_PLAN_ITEMS && in_array(self::ITEM_MAIL, array_map('strval', $planItems), true);
    }

    public static function isValidScope(string $scope): bool
    {
        return $scope === self::SCOPE_ALL || $scope === self::SCOPE_PLAN_ITEMS;
    }
}
