<?php

declare(strict_types=1);

namespace Noiz\Relical;

/**
 * Whether a job's choice takes one subscription (rules 1, 2, 3 and 10 of
 * the working model). Pure: it reads the job's configuration entry
 * (BackupJobRules::configEntry(): `covers` {kind, items} and `except`)
 * and the subscription's webspace array with the facts PleskSource reads
 * when asked (task S4-E1), and gives true, false, or null when a fact the
 * choice needs was not read (or not asked).
 *
 *  - server: every subscription;
 *  - switched_on: the effective "Backup with Relical" Plesk gives
 *    (`switch`; null unknown). A locked subscription has the value Plesk
 *    gives it: `locked` is never looked at (rule 10);
 *  - plans: the main service plan's GUID among the items (a reseller's
 *    service plan is a service plan); an add-on plan never counts
 *    (rule 2). `main_plan` null with `main_plan_error` '' is a
 *    subscription that follows no service plan: not taken; with an error,
 *    unknown;
 *  - clients: the owner's GUID among the items (a customer, or a reseller
 *    for its own subscriptions), or the reseller's GUID (a reseller's
 *    customers' subscriptions); the administrator's subscriptions have
 *    neither. Unknown when it is not taken by what was read and
 *    `owner_facts_error` says something was not;
 *  - subscriptions: the subscription's GUID among the items.
 * Then Except, for every kind but subscriptions: a subscription whose
 * GUID it lists is not taken, whatever the choice gave, unknown included.
 * (BackupJobRules refuses an Except beside "only these".)
 *
 * Suspended subscriptions are taken like the rest (rule 3): the status
 * is not looked at. A kind this version does not build (plan_item) is
 * unknown, so it neither adds nor drops a member.
 */
final class JobCoverage
{
    /**
     * @param array<string, mixed> $entry        a job's configuration entry: `covers` {kind, items}, `except`
     * @param array<string, mixed> $subscription a webspace array of PleskSource::webspaces(), with its `guid`
     */
    public static function takes(array $entry, array $subscription): ?bool
    {
        $kind = (string) ($entry['covers']['kind'] ?? '');
        $items = self::guids($entry['covers']['items'] ?? []);
        $guid = strtolower(trim((string) ($subscription['guid'] ?? '')));
        $usable = CoreRules::validGuid($guid);

        if ($kind === 'subscriptions') {
            return $usable && in_array($guid, $items, true);
        }
        if ($usable && in_array($guid, self::guids($entry['except'] ?? []), true)) {
            return false;
        }

        return match ($kind) {
            'server' => true,
            'switched_on' => self::switchedOn($subscription),
            'plans' => self::onPlans($subscription, $items),
            'clients' => self::ofClients($subscription, $items),
            default => null,
        };
    }

    /** @param array<string, mixed> $subscription */
    private static function switchedOn(array $subscription): ?bool
    {
        $switch = $subscription['switch'] ?? null;

        return is_bool($switch) ? $switch : null;
    }

    /**
     * @param array<string, mixed> $subscription
     * @param list<string>         $items
     */
    private static function onPlans(array $subscription, array $items): ?bool
    {
        if (!array_key_exists('main_plan', $subscription)) {
            return null;
        }
        $main = $subscription['main_plan'];
        if (is_array($main)) {
            return in_array(strtolower((string) ($main['guid'] ?? '')), $items, true);
        }
        if ($main === null && ($subscription['main_plan_error'] ?? null) === '') {
            return false;
        }

        return null;
    }

    /**
     * @param array<string, mixed> $subscription
     * @param list<string>         $items
     */
    private static function ofClients(array $subscription, array $items): ?bool
    {
        if (!array_key_exists('owner_guid', $subscription) || !array_key_exists('owner_facts_error', $subscription)) {
            return null;
        }
        $owner = $subscription['owner_guid'];
        if (is_string($owner) && in_array(strtolower($owner), $items, true)) {
            return true;
        }
        $reseller = $subscription['reseller'] ?? null;
        if (is_array($reseller) && is_string($reseller['guid'] ?? null) && in_array(strtolower($reseller['guid']), $items, true)) {
            return true;
        }

        return $subscription['owner_facts_error'] === '' ? false : null;
    }

    /**
     * @param mixed $list
     * @return list<string> lower case
     */
    private static function guids(mixed $list): array
    {
        if (!is_array($list)) {
            return [];
        }
        $out = [];
        foreach ($list as $item) {
            if (is_string($item)) {
                $out[] = strtolower($item);
            }
        }

        return $out;
    }
}
