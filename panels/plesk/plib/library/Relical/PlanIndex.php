<?php

declare(strict_types=1);

namespace Noiz\Relical;

use SimpleXMLElement;

/**
 * The Relical plan items of each subscription, from bulk API-RPC reads
 * instead of a pm_Domain::getPlanItems() call per webspace (design 8.1
 * step 2, amendment A2 and the production pilot's finding P1: from the
 * command line every getPlanItems() call, of a domain or of a pm_Plan,
 * makes Plesk run each extension's plan-items hook and log two
 * "ERR [panel] ... getParam() on null" lines, and costs about a second;
 * the API-RPC reads add no line, measured by
 * tests/docker/inventory-reads.sh).
 *
 * Two sources, both read once per chunk of subscriptions or plans:
 *  - the webspace's own `plan-items` (dataset `<plan-items/>` of
 *    `<webspace><get>`): what the subscription carries, the same list
 *    getPlanItems() gives, both for a subscription that follows its plans
 *    and for one whose items were changed by hand (locked);
 *  - the `plan-items` of its plans by GUID (`<service-plan><get>` and
 *    `<service-plan-addon><get>` with `<guid>` filters).
 * A subscription that follows its plans (locked false, synchronized true)
 * carries the union of both. A customised one (locked true, or
 * synchronized false) carries its own items only: its plan may still
 * carry an item the administrator removed from it by hand (F11, F12).
 *
 * Plesk names an item `urn:ext:<extension id>:plan-item-sdk:<key>`; only
 * Relical's own prefix counts, so another extension's item with the same
 * key is never read as Relical's.
 */
final class PlanIndex
{
    public const PREFIX = 'urn:ext:relical:plan-item-sdk:';

    /** @var array<string, list<string>> plan GUID => item keys */
    private array $plans = [];

    /**
     * Adds one plan: a `result` of a `<service-plan><get>` or
     * `<service-plan-addon><get>` answer. Any other result adds nothing:
     * a GUID one list does not know (1013) is a plan of the other list,
     * and the caller makes sure each GUID was answered ok by one of them.
     *
     * @return ?string the GUID the result added, null when it added none
     */
    public function add(SimpleXMLElement $result): ?string
    {
        $guid = strtolower(trim((string) $result->guid));
        if ((string) $result->status !== 'ok' || $guid === '') {
            return null;
        }
        $this->plans[$guid] = self::keys($result->{'plan-items'});

        return $guid;
    }

    /**
     * The item keys of a subscription.
     *
     * @param list<string> $planGuids the subscription's plan GUIDs (main and add-ons)
     * @param list<string> $own       its own items (self::keys() of its plan-items)
     * @param bool         $customised locked true, or synchronized false
     * @return list<string>
     */
    public function itemsOf(array $planGuids, array $own, bool $customised): array
    {
        $items = $own;
        if (!$customised) {
            foreach ($planGuids as $guid) {
                $items = array_merge($items, $this->plans[strtolower($guid)] ?? []);
            }
        }

        return array_values(array_unique($items));
    }

    /**
     * Relical's item keys in a `plan-items` element.
     *
     * @return list<string>
     */
    public static function keys(?SimpleXMLElement $planItems): array
    {
        $keys = [];
        if ($planItems === null) {
            return $keys;
        }
        foreach ($planItems->item ?? [] as $item) {
            $name = trim((string) $item->name);
            if (str_starts_with($name, self::PREFIX) && strlen($name) > strlen(self::PREFIX)) {
                $keys[] = substr($name, strlen(self::PREFIX));
            }
        }

        return array_values(array_unique($keys));
    }
}
