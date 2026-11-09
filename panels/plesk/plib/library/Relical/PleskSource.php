<?php

declare(strict_types=1);

namespace Noiz\Relical;

use RuntimeException;
use SimpleXMLElement;
use Throwable;

/**
 * Gathers the webspaces from Plesk as the plain arrays Inventory::build()
 * takes. Every Plesk call the inventory depends on is in this class; the
 * calls themselves are exercised in the Docker Plesk test, and PHPUnit
 * drives this class with stand-ins that answer as Plesk does.
 *
 * Calls used (none of them per webspace except the pm_Domain getters,
 * which read the object Plesk already loaded):
 *  - pm_Domain::getAllDomains(true): the webspaces (subscriptions' main
 *    domains), with getId(), getName(), hasHosting(), getSysUserLogin()
 *    and getHomePath() (only with hosting: see webspace());
 *  - posix_getpwnam(): the system user's uid and gid;
 *  - API-RPC <webspace><get><filter><id>…</id></filter><dataset><gen_info/>
 *    <subscriptions/><plan-items/></dataset></get></webspace>: each
 *    webspace's `gen_info/status` (0 active, anything else suspended or
 *    disabled), `gen_info/guid`, `gen_info/owner-id` (a customer's or a
 *    reseller's subscription) or `gen_info/owner-login` (the
 *    administrator's, F04, F33), `subscriptions/subscription/locked`,
 *    `synchronized` and `plan/plan-guid`, and the subscription's own
 *    `plan-items` (scope plan-items only; see PlanIndex);
 *  - API-RPC <service-plan><get> and <service-plan-addon><get> with a
 *    <guid> filter per plan: each plan's `plan-items` (scope plan-items
 *    only);
 *  - only when one of those plans is still unread (a reseller's plan,
 *    which the administrator's reads answer 1013, F60): API-RPC
 *    <reseller><get><filter><all/></filter><dataset><gen-info/></dataset>
 *    </get></reseller> once, then the two plan reads again with the
 *    unread GUIDs and <owner-id> per reseller (plans());
 *  - pm_Client::getByClientId() or pm_Client::getByLogin(), once per
 *    distinct owner: its id, login and type (amendment A1);
 *  - API-RPC <site><get><filter><parent-id>…</parent-id></filter>
 *    <dataset><gen_info/></dataset></get></site>: the addon domains and
 *    subdomains of each webspace, by `gen_info/ascii-name` (the punycode
 *    form; `gen_info/name` is the display name, Unicode for an IDN), with
 *    `gen_info/guid` and `gen_info/status`. It does not list the main
 *    domain itself, so the same read <filter><id>…</id></filter> of the
 *    main domains gives their own site status: Plesk can suspend the main
 *    domain alone, and the webspace status then stays 0 (F17, A3);
 *  - API-RPC <webspace><get> with the <stat/> dataset, only for the
 *    webspaces the site read by parent-id gave no result for: `subdom`
 *    and `domains` (silentParents());
 *  - API-RPC <mail><get_prefs><filter><site-id>…</site-id></filter></get_prefs></mail>:
 *    `prefs/mailservice` says whether mail is on for each domain;
 *  - API-RPC <database><get-db><filter><webspace-id>…</webspace-id></filter></get-db></database>:
 *    each webspace's databases with their type and `db-server-id`;
 *  - API-RPC <db_server><get-local><filter><type>mysql</type></filter></get-local></db_server>:
 *    the id of this server's own MySQL server. Only databases there are
 *    marked `local`; the MySQL option file reaches no other server.
 * pm_Domain::getName() is the punycode name (getDisplayName() is Unicode).
 * Requests list up to CHUNK ids at a time so a large server needs a handful
 * of calls rather than one per webspace (the core allows the inventory
 * command 60 seconds). No pm_Domain::getPlanItems() or
 * pm_Plan::getPlanItems(): from the command line each call makes Plesk run
 * every extension's plan-items hook, which costs about a second and logs
 * two error lines in panel.log (the production pilot's finding P1;
 * tests/docker/inventory-reads.sh measures every read above at none).
 *
 * A webspace, site or plan chunk whose request fails is read again one id
 * at a time, so one webspace Plesk cannot report is left out with a
 * failure entry and the others are kept. So is a webspace that one of
 * these reads answers with an error other than "not found" (1013), or
 * that the webspace or plan reads do not answer at all (the site read by
 * parent-id answers nothing for a webspace without additional domains,
 * which is believed only when that webspace's statistics count no
 * subdomain and no domain besides the main one: silentParents()),
 * and one whose additional domains cannot be bound to it
 * (bindChildren()): a domain dropped while its webspace is listed would
 * read to the core as no longer live. An entry for a webspace whose
 * domains are not all known carries its id and no `guids`, so the core
 * concludes no hold from that inventory (contract 4.2). A webspace whose
 * pm_Domain getters fail after its id is known is still asked for in the
 * webspace and site reads (and in no other), so its entry names its
 * domains' GUIDs when both reads answer for it.
 */
final class PleskSource
{
    private const CHUNK = 200;
    private const NOT_FOUND = '1013';

    /** @var list<array<string, mixed>> */
    private array $notes = [];

    /** @var array<string, string> GUID => name, of the domains the notes name by GUID */
    private array $guidNames = [];

    /** @var callable(): iterable<object> */
    private $domains;

    /** @var callable(string): mixed */
    private $rpc;

    /** @var callable(string): mixed */
    private $users;

    /** @var callable(string, string): object */
    private $clients;

    /**
     * @param ?callable(): iterable<object>  $domains the webspaces (pm_Domain::getAllDomains(true); replaceable in tests)
     * @param ?callable(string): mixed       $rpc     one API-RPC request (pm_ApiRpc; replaceable in tests)
     * @param ?callable(string): mixed       $users   a system user's passwd entry (posix_getpwnam; replaceable in tests)
     * @param ?callable(string, string): object $clients a panel account by `id` or by `login` (pm_Client; replaceable in tests)
     */
    public function __construct(?callable $domains = null, ?callable $rpc = null, ?callable $users = null, ?callable $clients = null)
    {
        $this->domains = $domains ?? static fn (): iterable => \pm_Domain::getAllDomains(true);
        $this->rpc = $rpc ?? static fn (string $request) => \pm_ApiRpc::getService()->call($request);
        $this->users = $users ?? static fn (string $login) => posix_getpwnam($login);
        $this->clients = $clients ?? static fn (string $by, string $value): object => $by === 'id'
            ? \pm_Client::getByClientId((int) $value)
            : \pm_Client::getByLogin($value);
    }

    /**
     * @param string $scope Coverage::SCOPE_*; plan items are read only when the scope needs them
     * @return list<array<string, mixed>>
     */
    public function webspaces(string $scope): array
    {
        $planItems = $scope !== Coverage::SCOPE_ALL;
        $webspaces = [];
        $unreadable = [];
        /** @var array<int, int> $broken webspace id => its note, for a webspace left out here whose id is known */
        $broken = [];
        foreach (($this->domains)() as $domain) {
            $webspace = $this->webspace($domain);
            if ($webspace === null) {
                $unreadable[] = end($this->notes);
                $id = (int) (end($this->notes)['id'] ?? 0);
                if ($id > 0) {
                    $broken[$id] = (int) array_key_last($this->notes);
                }
                continue;
            }
            $webspaces[$webspace['id']] = $webspace;
        }
        $this->noneRead($webspaces, $unreadable);
        if ($webspaces === []) {
            return [];
        }
        $broken = array_diff_key($broken, $webspaces);

        // gen_info, owner, plans and the subscription's own items. The
        // webspaces left out above whose id is known are read too, with
        // their domains below, only so that their entries can name their
        // GUIDs and block no other domain's hold.
        $leftOut = [];
        $brokenInfo = [];
        [$results, $failed] = $this->bulk(array_merge(array_keys($webspaces), array_keys($broken)), static fn (array $ids): string => '<webspace><get><filter>'
            . implode('', array_map(static fn ($id): string => '<id>' . (int) $id . '</id>', $ids))
            . '</filter><dataset><gen_info/><subscriptions/>' . ($planItems ? '<plan-items/>' : '') . '</dataset></get></webspace>', '//webspace/get/result');
        $info = [];
        foreach ($results as $result) {
            $id = (int) ($result->id ?? 0) ?: (int) $result->{'filter-id'};
            if (isset($broken[$id])) {
                if ((string) $result->status === 'ok') {
                    $brokenInfo[$id] = self::webspaceInfo($result->data, $planItems);
                }
                continue;
            }
            if (!isset($webspaces[$id])) {
                continue;
            }
            if ((string) $result->status !== 'ok') {
                if ((string) $result->errcode === self::NOT_FOUND) {
                    // Deleted since getAllDomains(): it is gone, not unread.
                    $this->notes[] = $unreadable[] = Inventory::skip($webspaces[$id]['name'], sprintf('left out of the backup: Plesk no longer lists the webspace (%s)', trim((string) $result->errtext)));
                    $leftOut[$id] = true;
                    continue;
                }
                $failed[$id] = trim((string) $result->errtext);
                continue;
            }
            $info[$id] = self::webspaceInfo($result->data, $planItems);
        }
        foreach (array_keys($webspaces) as $id) {
            if (!isset($info[$id]) && !isset($leftOut[$id])) {
                $unreadable[] = $this->leaveOut($webspaces[$id], 'it', $failed[$id] ?? 'it is missing from the answer', []);
                $leftOut[$id] = true;
            }
        }
        $webspaces = array_diff_key($webspaces, $leftOut);
        $this->noneRead($webspaces, $unreadable);
        if ($webspaces === []) {
            return [];
        }

        [$plans, $plansUnread] = $planItems ? $this->plans($info) : [null, []];
        $owners = $this->owners($info);

        // Every domain of every webspace: the main domain from the webspace
        // read, the others from the site reads.
        $children = [];
        $parents = array_merge(array_keys($webspaces), array_keys($brokenInfo));
        [$results, $failed] = $this->bulk($parents, static fn (array $ids): string => '<site><get><filter>'
            . implode('', array_map(static fn ($id): string => '<parent-id>' . (int) $id . '</parent-id>', $ids))
            . '</filter><dataset><gen_info/></dataset></get></site>', '//site/get/result');
        $failed += $this->bindChildren($results, $parents, $children);
        // A webspace without additional domains gets no result at all in
        // this read (Plesk 18.0.81, with and without web hosting; fixture
        // inventory-site-get-parent-none-response.xml, amendment A12): it
        // is listed with its main domain alone when its statistics agree.
        $failed += $this->silentParents(array_values(array_filter($parents, static fn (int $id): bool => !isset($children[$id]) && !isset($failed[$id]))));
        foreach ($brokenInfo as $id => $i) {
            if (!isset($failed[$id])) {
                $mainName = (string) $this->notes[$broken[$id]]['name'];
                $domains = [['guid' => $i['guid'], 'name' => $mainName !== '' ? $mainName : $i['name']], ...array_values($children[$id] ?? [])];
                $guids = self::allGuids($domains);
                if ($guids !== []) {
                    $this->notes[$broken[$id]]['guids'] = $guids;
                    $this->nameGuids($domains);
                }
            }
            unset($children[$id], $failed[$id]);
        }

        $mainStatus = [];
        [$results, $mainFailed] = $this->bulk(array_keys($webspaces), static fn (array $ids): string => '<site><get><filter>'
            . implode('', array_map(static fn ($id): string => '<id>' . (int) $id . '</id>', $ids))
            . '</filter><dataset><gen_info/></dataset></get></site>', '//site/get/result');
        foreach ($results as $result) {
            if ((string) $result->status === 'ok') {
                $mainStatus[(int) $result->id] = self::status($result->data->gen_info->status);
            }
        }

        foreach ($webspaces as $id => $webspace) {
            $i = $info[$id];
            $main = ['id' => $id, 'name' => $webspace['name'], 'guid' => $i['guid'], 'status' => $mainStatus[$id] ?? null, 'main' => true, 'mail' => null];
            if (isset($failed[$id])) {
                // Its domains are not all known: the entry names no GUID.
                $unreadable[] = $this->leaveOut($webspace, 'its additional domains', $failed[$id], []);
                unset($webspaces[$id]);
                continue;
            }
            // The main domain's own entry wins, should a parent-id read ever
            // list the main domain too.
            $domains = [$id => $main] + ($children[$id] ?? []);
            $guids = self::allGuids($domains);
            $items = [];
            if ($plans !== null) {
                $missing = $i['own_items'] === null ? 'the answer has no plan-items' : null;
                foreach ($i['customised'] ? [] : $i['plan_guids'] as $guid) {
                    $missing ??= isset($plansUnread[$guid]) ? sprintf('the plan %s: %s', $guid, $plansUnread[$guid]) : null;
                }
                if ($missing !== null) {
                    if ($guids !== []) {
                        $this->nameGuids($domains);
                    }
                    $unreadable[] = $this->leaveOut($webspace, 'its plan items', $missing, $guids);
                    unset($webspaces[$id]);
                    continue;
                }
                $items = $plans->itemsOf($i['plan_guids'], $i['own_items'], $i['customised']);
            }
            if (!isset($mainStatus[$id])) {
                $this->notes[] = Inventory::skip($webspace['name'], sprintf('Plesk did not report the status of the domain%s; its email archiving is frozen until it does', isset($mainFailed[$id]) ? ' (' . $mainFailed[$id] . ')' : ''));
            }
            $owner = $owners[$i['owner_key']] ?? ['owner' => null, 'error' => 'Plesk gave neither owner-id nor owner-login'];
            $webspaces[$id] = $webspace + [
                'guid' => $i['guid'],
                'status' => $i['status'],
                'owner' => $owner['owner'],
                'owner_error' => $owner['error'],
                'domains' => $domains,
            ];
            $webspaces[$id]['plan_items'] = $items;
        }
        $this->noneRead($webspaces, $unreadable);
        if ($webspaces === []) {
            return [];
        }

        $domainNames = [];
        $owner = [];
        foreach ($webspaces as $id => $webspace) {
            foreach ($webspace['domains'] as $siteId => $domain) {
                $domainNames[$siteId] = $domain['name'];
                $owner[$siteId] = $id;
            }
        }
        foreach ($this->mailOn($domainNames) as $siteId => $on) {
            if (isset($owner[$siteId])) {
                $webspaces[$owner[$siteId]]['domains'][$siteId]['mail'] = $on;
                if ($on === true) {
                    $webspaces[$owner[$siteId]]['mail_domains'][] = $domainNames[$siteId];
                }
            }
        }
        foreach ($webspaces as $id => $webspace) {
            $webspaces[$id]['domains'] = array_values($webspace['domains']);
        }

        $webspaceNames = array_column($webspaces, 'name', 'id');
        $localServers = $this->localMysqlServers();
        foreach ($this->databases($webspaceNames) as [$webspaceId, $type, $name, $serverId]) {
            if (isset($webspaces[$webspaceId])) {
                $webspaces[$webspaceId]['databases'][] = [
                    'type' => $type,
                    'name' => $name,
                    'local' => in_array($serverId, $localServers, true),
                ];
            }
        }

        return array_values($webspaces);
    }

    /**
     * Binds each domain of the site read by parent-id to the webspace it
     * was asked for: its `filter-id` (or, without one, its `webspace-id`),
     * which must equal its `webspace-id`. A domain that cannot be bound
     * fails its webspace, and one that names neither id fails every
     * webspace of the read, since it may belong to any of them: a domain
     * silently dropped would be read as no longer live.
     *
     * @param list<SimpleXMLElement>                 $results
     * @param list<int>                              $parents  the webspace ids asked for
     * @param array<int, array<int, array<string, mixed>>> $children webspace id => site id => domain, filled in
     * @return array<int, string> webspace id => why its domains are not all known
     */
    private function bindChildren(array $results, array $parents, array &$children): array
    {
        $asked = array_fill_keys($parents, true);
        $failed = [];
        foreach ($results as $result) {
            $filter = (int) $result->{'filter-id'};
            if ((string) $result->status !== 'ok') {
                if (isset($asked[$filter])) {
                    if ((string) $result->errcode !== self::NOT_FOUND) {
                        $failed[$filter] = trim((string) $result->errtext);
                    }
                }
                continue;
            }
            $gen = $result->data->gen_info;
            $siteId = (int) $result->id;
            $name = (string) $gen->{'ascii-name'};
            $webspaceId = trim((string) $gen->{'webspace-id'});
            $parent = isset($asked[$filter]) ? $filter : (int) $webspaceId;
            if (!isset($asked[$parent])) {
                foreach ($parents as $id) {
                    $failed[$id] = sprintf('Plesk gave the domain %s without the webspace it belongs to', $name);
                }
                continue;
            }
            if ($webspaceId !== (string) $parent) {
                $failed[$parent] = sprintf('Plesk gave the domain %s under the webspace id "%s"', $name, $webspaceId);
                continue;
            }
            if ($siteId <= 0) {
                $failed[$parent] = sprintf('Plesk gave the domain %s without its site id', $name);
                continue;
            }
            // A site without a name is kept: it is live, and if its
            // archiving is on it gets its skipped line instead of vanishing.
            $children[$parent][$siteId] = [
                'id' => $siteId,
                'name' => $name,
                'guid' => (string) $gen->guid,
                'status' => self::status($gen->status),
                'main' => false,
                'mail' => null,
            ];
        }

        return $failed;
    }

    /**
     * Checks the webspaces the site read by parent-id gave no result for
     * against their statistics (a webspace read with the `stat` dataset;
     * fixture inventory-webspace-get-stat-response.xml): silence is "no
     * additional domains" only when `subdom` is 0 and `domains`, which
     * counts the main domain too, is at most 1. Otherwise, or when the
     * statistics cannot be read, the webspace fails, so a domain Plesk
     * left out of that answer is never read as no longer live. Read in
     * bulk, and only for these webspaces.
     *
     * @param list<int> $ids
     * @return array<int, string> webspace id => why its domains are not all known
     */
    private function silentParents(array $ids): array
    {
        if ($ids === []) {
            return [];
        }
        [$results, $failed] = $this->bulk($ids, static fn (array $chunk): string => '<webspace><get><filter>'
            . implode('', array_map(static fn ($id): string => '<id>' . (int) $id . '</id>', $chunk))
            . '</filter><dataset><stat/></dataset></get></webspace>', '//webspace/get/result');
        $out = [];
        foreach ($failed as $id => $why) {
            $out[(int) $id] = 'the site read gave none, and its statistics could not be read: ' . $why;
        }
        $answered = [];
        foreach ($results as $result) {
            $id = (int) ($result->id ?? 0) ?: (int) $result->{'filter-id'};
            if (!in_array($id, $ids, true) || isset($out[$id])) {
                continue;
            }
            $answered[$id] = true;
            if ((string) $result->status !== 'ok') {
                $out[$id] = 'the site read gave none, and its statistics could not be read: ' . trim((string) $result->errtext);
                continue;
            }
            $subdom = trim((string) ($result->data->stat->subdom ?? ''));
            $domains = trim((string) ($result->data->stat->domains ?? ''));
            if (!ctype_digit($subdom) || !ctype_digit($domains)) {
                $out[$id] = 'the site read gave none, and its statistics have no subdom or domains';
            } elseif ((int) $subdom !== 0 || (int) $domains > 1) {
                $out[$id] = sprintf('the site read gave none, but Plesk counts %d subdomains and %d domains', (int) $subdom, (int) $domains);
            }
        }
        foreach ($ids as $id) {
            if (!isset($answered[$id]) && !isset($out[$id])) {
                $out[$id] = 'the site read gave none, and its statistics are missing from the answer';
            }
        }

        return $out;
    }

    /**
     * Not one webspace could be read: that is Plesk failing, not one odd
     * subscription, and an empty list would back up nothing.
     *
     * @param array<int, array<string, mixed>> $webspaces the webspaces still kept
     * @param list<array<string, mixed>>       $unreadable the entries of those left out
     */
    private function noneRead(array $webspaces, array $unreadable): void
    {
        if ($webspaces === [] && $unreadable !== []) {
            $first = $unreadable[0];
            throw new RuntimeException(sprintf('Plesk could not report any webspace (%d tried); the first: %s', count($unreadable), trim($first['name'] . ' ' . $first['reason'])));
        }
    }

    /**
     * Leaves one webspace out with a failure entry naming its id and the
     * GUIDs given (none when its domains are not all known).
     *
     * @param array<string, mixed> $webspace
     * @param list<string>         $guids
     * @return array<string, mixed> the entry
     */
    private function leaveOut(array $webspace, string $what, string $why, array $guids): array
    {
        $entry = Inventory::failure($webspace['name'], sprintf('left out of the backup: Plesk could not report %s (%s)', $what, $why));
        $entry['id'] = (string) $webspace['id'];
        if ($guids !== []) {
            $entry['guids'] = $guids;
        }

        return $this->notes[] = $entry;
    }

    /**
     * Records the name of each domain a note names by GUID.
     *
     * @param array<int|string, array{guid: string, name: string}> $domains
     */
    private function nameGuids(array $domains): void
    {
        foreach ($domains as $domain) {
            if ($domain['name'] !== '') {
                $this->guidNames[$domain['guid']] = $domain['name'];
            }
        }
    }

    /**
     * The GUIDs of a webspace's domains when every one is usable; none
     * otherwise, since an entry that names some of them tells the core the
     * others are not about it.
     *
     * @param array<int|string, array{guid: string}> $domains
     * @return list<string>
     */
    private static function allGuids(array $domains): array
    {
        $guids = array_values(array_column($domains, 'guid'));
        foreach ($guids as $guid) {
            if (!CoreRules::validGuid($guid)) {
                return [];
            }
        }

        return $guids;
    }

    /**
     * One webspace's answer to the bulk read.
     *
     * @return array{status: ?int, guid: string, name: string, owner_key: string, plan_guids: list<string>, customised: bool, own_items: ?list<string>}
     *         own_items null when the answer has no plan-items (only asked for in scope plan-items)
     */
    private static function webspaceInfo(SimpleXMLElement $data, bool $planItems): array
    {
        $gen = $data->gen_info;
        $ownerId = trim((string) $gen->{'owner-id'});
        $ownerLogin = trim((string) $gen->{'owner-login'});
        $subscription = $data->subscriptions->subscription;
        $planGuids = [];
        foreach ($subscription->plan ?? [] as $plan) {
            $guid = strtolower(trim((string) $plan->{'plan-guid'}));
            if ($guid !== '') {
                $planGuids[] = $guid;
            }
        }
        $locked = strtolower(trim((string) $subscription->locked)) === 'true';
        $synchronized = strtolower(trim((string) $subscription->synchronized)) !== 'false';

        return [
            'status' => self::status($gen->status),
            'guid' => (string) $gen->guid,
            'name' => trim((string) $gen->{'ascii-name'}),
            'owner_key' => $ownerId !== '' ? 'id:' . $ownerId : ($ownerLogin !== '' ? 'login:' . $ownerLogin : ''),
            'plan_guids' => $planGuids,
            // A2: Plesk marks a subscription changed by hand as locked and
            // leaves synchronized true; synchronized false is kept too.
            'customised' => $locked || !$synchronized,
            'own_items' => $planItems && isset($data->{'plan-items'}) ? PlanIndex::keys($data->{'plan-items'}) : null,
        ];
    }

    /** A gen_info status as a number, null when Plesk gave none. */
    private static function status(?SimpleXMLElement $status): ?int
    {
        $text = trim((string) $status);

        return preg_match('/^[0-9]{1,9}$/D', $text) === 1 ? (int) $text : null;
    }

    /**
     * The items of every plan the subscriptions that follow their plans
     * name, from the two plan lists by GUID. A plan is read when one list
     * answers ok for it; one that neither does (an error other than
     * 1013, 1013 from both, or no result) is unread like a list read that
     * fails as a whole, so its subscriptions are left out instead of
     * being read as carrying none of its items.
     *
     * The administrator's reads list the administrator's own plans only:
     * a plan a reseller owns, which the subscriptions of the reseller's
     * customers follow, answers 1013 there and is read only with the
     * reseller's id in `<owner-id>` (F60). So when a GUID is still unread
     * after the administrator's reads, and only then, the resellers are
     * listed (resellers()) and both lists are read again by the unread
     * GUIDs with each reseller's `<owner-id>`. The GUID is the plan's
     * identity, so a reseller's plan named like another's is never
     * confused with it, and a list read for the wrong reseller answers
     * 1013. A GUID still unread then keeps its reason: the first error
     * any read gave for it (the administrator's first, then the
     * resellers', a failed reseller list included), "neither plan list
     * knows it" when every read answered 1013, or "it is missing from
     * the answer". A GUID whose administrator's read failed as a whole,
     * even alone, stays unread with that failure whatever the other list
     * answered, as before resellers were read, and is not read again for
     * the resellers; a reseller's read that fails leaves unread only the
     * GUIDs no other read answered ok for.
     *
     * @param array<int, array<string, mixed>> $info webspaceInfo() by webspace id
     * @return array{0: PlanIndex, 1: array<string, string>} the index, and plan GUID => why its items are unknown
     */
    private function plans(array $info): array
    {
        $guids = [];
        foreach ($info as $i) {
            if (!$i['customised']) {
                foreach ($i['plan_guids'] as $guid) {
                    $guids[(string) $guid] = true;
                }
            }
        }
        $index = new PlanIndex();
        $read = [];
        $errors = [];
        $unknown = [];
        $unread = $this->readPlans($index, array_map('strval', array_keys($guids)), null, $read, $errors, $unknown);
        $readers = 1;
        $unreadGuids = array_values(array_filter(array_map('strval', array_keys($guids)), static fn (string $guid): bool => !isset($read[$guid]) && !isset($unread[$guid])));
        if ($unreadGuids !== []) {
            [$resellers, $resellersFailed] = $this->resellers();
            foreach ($resellers as $reseller) {
                $this->readPlans($index, $unreadGuids, $reseller, $read, $errors, $unknown);
            }
            $readers += count($resellers);
            if ($resellersFailed !== null) {
                foreach ($unreadGuids as $guid) {
                    $errors[$guid] ??= 'the resellers could not be read: ' . $resellersFailed;
                }
            }
        }
        foreach ($unreadGuids as $guid) {
            if (!isset($read[$guid])) {
                $unread[$guid] = $errors[$guid] ?? (($unknown[$guid] ?? 0) === 2 * $readers ? 'neither plan list knows it' : 'it is missing from the answer');
            }
        }

        return [$index, $unread];
    }

    /**
     * Reads the plans of the given GUIDs from both plan lists, as the
     * administrator (no owner) or with one reseller's `<owner-id>`, into
     * the index; records for each GUID whether a list answered ok, the
     * first error, and how many lists answered 1013.
     *
     * @param list<string>          $guids
     * @param array<string, true>   $read    GUID => answered ok, filled in
     * @param array<string, string> $errors  GUID => the first error, filled in
     * @param array<string, int>    $unknown GUID => how many lists answered 1013, filled in
     * @return array<string, string> GUID => why, for each GUID a list request failed for as a whole, even alone
     */
    private function readPlans(PlanIndex $index, array $guids, ?int $owner, array &$read, array &$errors, array &$unknown): array
    {
        $failedAlone = [];
        $ownerElement = $owner === null ? '' : '<owner-id>' . $owner . '</owner-id>';
        foreach (['service-plan', 'service-plan-addon'] as $list) {
            [$results, $failed] = $this->bulk($guids, static fn (array $chunk): string => '<' . $list . '><get><filter>'
                . implode('', array_map(static fn ($g): string => '<guid>' . htmlspecialchars((string) $g, ENT_XML1) . '</guid>', $chunk))
                . '</filter>' . $ownerElement . '</get></' . $list . '>', '//' . $list . '/get/result');
            foreach ($results as $result) {
                $guid = $index->add($result);
                if ($guid !== null) {
                    $read[$guid] = true;
                    continue;
                }
                $guid = strtolower(trim((string) $result->guid));
                if ((string) $result->errcode === self::NOT_FOUND) {
                    $unknown[$guid] = ($unknown[$guid] ?? 0) + 1;
                } elseif ((string) $result->status !== 'ok') {
                    $errors[$guid] ??= trim((string) $result->errtext);
                }
            }
            foreach ($failed as $guid => $why) {
                $errors[(string) $guid] ??= $why;
                $failedAlone[(string) $guid] ??= $why;
            }
        }

        return $failedAlone;
    }

    /**
     * The client ids of every reseller, from one administrator's read
     * (`<reseller><get>` with the filter `<all/>`, "All resellers on
     * server" in the schema). Only these ids are ever named as a plan's
     * owner: a customer's id is never one. A server without resellers
     * answers one ok result with neither an id nor data (observed, F60),
     * which is the empty list. A read that fails, or names a reseller
     * with an error or without a usable id (an ok result with data but no
     * id, or one without either beside other results), gives the reason
     * as the second value, so that the plans still unread are not taken
     * for plans no reseller owns.
     *
     * @return array{0: list<int>, 1: ?string} the reseller ids, and why the list is incomplete (null when it is not)
     */
    private function resellers(): array
    {
        try {
            $results = $this->call('<reseller><get><filter><all/></filter><dataset><gen-info/></dataset></get></reseller>')->xpath('//reseller/get/result') ?: [];
        } catch (Throwable $e) {
            return [[], trim($e->getMessage())];
        }
        if (count($results) === 1 && (string) $results[0]->status === 'ok' && !isset($results[0]->id) && !isset($results[0]->data)) {
            return [[], null];
        }
        $ids = [];
        $why = null;
        foreach ($results as $result) {
            if ((string) $result->status !== 'ok') {
                $why ??= trim((string) $result->errtext);
                continue;
            }
            $id = trim((string) $result->id);
            if (preg_match('/^[1-9][0-9]{0,9}$/D', $id) !== 1) {
                $why ??= 'Plesk gave a reseller without its id';
                continue;
            }
            $ids[(int) $id] = true;
        }

        return [array_keys($ids), $why];
    }

    /**
     * The owner of each webspace, by its owner key: one pm_Client lookup
     * per distinct owner. The type comes from the account itself, never
     * from which field Plesk gave (A1); a lookup that fails gives the
     * reason instead.
     *
     * @param array<int, array<string, mixed>> $info
     * @return array<string, array{owner: ?array{id: string, login: string, type: string}, error: string}>
     */
    private function owners(array $info): array
    {
        $out = [];
        foreach ($info as $i) {
            $key = $i['owner_key'];
            if ($key === '' || isset($out[$key])) {
                continue;
            }
            [$by, $value] = explode(':', $key, 2);
            try {
                $client = ($this->clients)($by, $value);
                $type = $client->isAdmin() ? 'admin' : ($client->isReseller() ? 'reseller' : ($client->isClient() ? 'customer' : ''));
                if ($type === '') {
                    throw new RuntimeException('the account is neither the administrator, a reseller nor a customer');
                }
                $out[$key] = ['owner' => ['id' => $by === 'id' ? $value : (string) $client->getId(), 'login' => (string) $client->getLogin(), 'type' => $type], 'error' => ''];
            } catch (Throwable $e) {
                $out[$key] = ['owner' => null, 'error' => sprintf('the account with %s %s: %s', $by === 'id' ? 'id' : 'login', $value, trim($e->getMessage()))];
            }
        }

        return $out;
    }

    /**
     * One API-RPC read for many ids, CHUNK at a time. A chunk whose request
     * fails as a whole is read again one id at a time (ruling 4 of the
     * base-0.2.1 delta), so one id Plesk cannot answer is left out alone.
     *
     * @param list<int|string>                  $ids
     * @param callable(list<int|string>): string $request
     * @return array{0: list<SimpleXMLElement>, 1: array<int|string, string>} the results, and id => why for each id that failed alone
     */
    private function bulk(array $ids, callable $request, string $path): array
    {
        $results = [];
        $failed = [];
        foreach (array_chunk($ids, self::CHUNK) as $chunk) {
            try {
                $results = array_merge($results, $this->call($request($chunk))->xpath($path) ?: []);
            } catch (Throwable $e) {
                foreach ($chunk as $id) {
                    try {
                        $results = array_merge($results, $this->call($request([$id]))->xpath($path) ?: []);
                    } catch (Throwable $e) {
                        $failed[$id] = trim($e->getMessage());
                    }
                }
            }
        }

        return [$results, $failed];
    }

    /**
     * One webspace as Inventory::build() takes it, before its domains and
     * databases are added; null when Plesk could not report it.
     *
     * A webspace without physical hosting (hosting type "none" or
     * forwarding: a mail-only customer) has no system user and no home:
     * Plesk Obsidian throws "Site without PhysicalHosting cannot be
     * Webspace" from getHomePath() and getSysUserLogin() for it, so they
     * are only called when hasHosting() is true, and if they throw for a
     * hosted webspace only its website files are lost: the webspace is
     * kept with the reason in `web_error` (webspaceUser()).
     * Anything else a call throws (its id, name or hosting)
     * leaves this one webspace out, reported in notes() as a failure, and
     * every other webspace is still listed.
     *
     * @return ?array<string, mixed>
     */
    private function webspace(object $domain): ?array
    {
        $id = null;
        $name = null;
        $reading = 'its id';
        try {
            $id = (int) $domain->getId();
            $reading = 'its name';
            $name = (string) $domain->getName();
            $reading = 'whether it has web hosting';
            $hosting = (bool) $domain->hasHosting();
            [$sysUser, $home, $webError] = $hosting ? $this->webspaceUser($domain) : ['', '', ''];
        } catch (Throwable $e) {
            $why = sprintf('left out of the backup: Plesk could not report %s (%s)', $reading, trim($e->getMessage()));
            if ($name === null || $name === '') {
                $why = ($id === null ? 'a webspace' : sprintf('the webspace with Plesk id %d', $id)) . ' is ' . $why;
            }
            // A failure, not a note: the subscription stops being backed
            // up, which must not go unnoticed (see Inventory::failure()).
            $entry = Inventory::failure((string) $name, $why);
            if ($id !== null && $id > 0) {
                $entry['id'] = (string) $id;
            }
            $this->notes[] = $entry;

            return null;
        }

        $uid = null;
        $gid = null;
        if ($sysUser !== '') {
            $pw = ($this->users)($sysUser);
            if (is_array($pw)) {
                $uid = (int) $pw['uid'];
                $gid = (int) $pw['gid'];
            }
        }

        return [
            'id' => $id,
            'name' => $name,
            'sys_user' => $sysUser,
            'uid' => $uid,
            'gid' => $gid,
            'home' => $home,
            'web_error' => $webError,
            'mail_domains' => [],
            'databases' => [],
            'plan_items' => [],
        ];
    }

    /**
     * The system user and home of a hosted webspace. Only website files
     * need them, so when Plesk cannot report one of them the webspace is
     * kept without either, with the reason as the third value.
     * Inventory::build() then backs up its mail and databases and makes the
     * website files a failure only if the subscription's coverage includes
     * them (with scope plan-items a mail-only plan does not).
     *
     * @return array{0: string, 1: string, 2: string} [system user, home, why they are missing or '']
     */
    private function webspaceUser(object $domain): array
    {
        $reading = 'its system user';
        try {
            $sysUser = (string) $domain->getSysUserLogin();
            $reading = 'its home directory';
            $home = rtrim((string) $domain->getHomePath(), '/');
        } catch (Throwable $e) {
            return ['', '', sprintf('Plesk could not report %s (%s)', $reading, trim($e->getMessage()))];
        }

        return [$sysUser, $home, ''];
    }

    /**
     * Problems that did not stop the inventory (a webspace Plesk could not
     * report, which is a failure with its `id` and, when all its domains are
     * known, their `guids`; or a domain whose mail status could not be
     * read), in Inventory's `skipped` shape. Inventory::withNotes() adds
     * them to the inventory.
     *
     * @return list<array<string, mixed>>
     */
    public function notes(): array
    {
        return $this->notes;
    }

    /**
     * The name of each domain the notes name in their `guids`, by GUID,
     * for the entries Inventory::withNotes() adds to `domains_off`. A
     * domain whose name Plesk did not give is not in it.
     *
     * @return array<string, string>
     */
    public function domainNames(): array
    {
        return $this->guidNames;
    }

    /**
     * Mail is off only when Plesk says so (`mailservice` false, or its "no
     * DSMail service" answer naming the domain) and on only from an ok
     * result with `mailservice` true; an ok result without either value
     * says neither. A domain Plesk gave an error for, or left out of the answer,
     * stays unknown (null) with a note: with archiving on it is then a
     * failure, not a domain without mail service.
     *
     * @param array<int, string> $domainNames domain id => name
     * @return array<int, ?bool> domain id => whether its mail service is on;
     *         null when Plesk did not say (the reason is in notes())
     */
    private function mailOn(array $domainNames): array
    {
        $on = array_fill_keys(array_keys($domainNames), null);
        $noted = [];
        $unnamed = [];
        foreach (array_chunk(array_keys($domainNames), self::CHUNK) as $chunk) {
            $filter = '';
            foreach ($chunk as $id) {
                $filter .= '<site-id>' . (int) $id . '</site-id>';
            }
            $response = $this->call('<mail><get_prefs><filter>' . $filter . '</filter></get_prefs></mail>');
            foreach ($response->xpath('//mail/get_prefs/result') ?: [] as $result) {
                $siteId = (int) $result->{'site-id'};
                $errtext = trim((string) $result->errtext);
                if ((string) $result->status !== 'ok') {
                    // Plesk names the domain of an error result in its
                    // text only (no site-id).
                    if ($siteId <= 0 && preg_match('/\bid = ([1-9][0-9]*)\b/', $errtext, $m) === 1) {
                        $siteId = (int) $m[1];
                    }
                    if (!array_key_exists($siteId, $on)) {
                        $unnamed[$errtext] = true;
                        continue;
                    }
                    if (self::hasNoMailService($errtext)) {
                        $on[$siteId] = false;
                        continue;
                    }
                    $on[$siteId] = null;
                    $noted[$siteId] = true;
                    $this->notes[] = Inventory::skip($domainNames[$siteId], sprintf('mail status: Plesk did not report it: %s', $errtext));
                    continue;
                }
                if (array_key_exists($siteId, $on)) {
                    $service = strtolower(trim((string) $result->prefs->mailservice));
                    if ($service === 'true' || $service === 'false') {
                        $on[$siteId] = $service === 'true';
                    } else {
                        $on[$siteId] = null;
                        $noted[$siteId] = true;
                        $this->notes[] = Inventory::skip($domainNames[$siteId], sprintf('mail status: Plesk did not report it (the answer has %s)', isset($result->prefs->mailservice) ? sprintf('mailservice "%s"', trim((string) $result->prefs->mailservice)) : 'no mailservice'));
                    }
                }
            }
        }
        foreach ($on as $siteId => $value) {
            if ($value === null && !isset($noted[$siteId])) {
                $why = $unnamed !== [] ? 'the answer has errors that name no domain: ' . implode('; ', array_keys($unnamed)) : 'it is missing from the answer';
                $this->notes[] = Inventory::skip($domainNames[$siteId], sprintf('mail status: Plesk did not report it (%s)', $why));
            }
        }

        return $on;
    }

    /**
     * Whether a failed mail get_prefs result only says the domain has no
     * mail service: a subdomain on Plesk 18.0.81 answers "There is no
     * DSMail service for domain with id = N" (errcode 1002, and no site-id).
     * Its mail is off, which is not a problem to report.
     */
    public static function hasNoMailService(string $errtext): bool
    {
        return preg_match('/\bno DSMail service\b/i', $errtext) === 1;
    }

    /**
     * @param array<int, string> $webspaceNames webspace id => name
     * @return list<array{0: int, 1: string, 2: string, 3: int}> [webspace id, type, name, db server id]
     */
    private function databases(array $webspaceNames): array
    {
        $out = [];
        foreach (array_chunk(array_keys($webspaceNames), self::CHUNK) as $chunk) {
            $filter = '';
            foreach ($chunk as $id) {
                $filter .= '<webspace-id>' . (int) $id . '</webspace-id>';
            }
            $response = $this->call('<database><get-db><filter>' . $filter . '</filter></get-db></database>');
            foreach ($response->xpath('//database/get-db/result') ?: [] as $result) {
                if ((string) $result->status !== 'ok') {
                    $this->noteError($result, $webspaceNames[(int) $result->{'filter-id'}] ?? '', 'databases');
                    continue;
                }
                $name = (string) $result->name;
                if ($name !== '') {
                    $out[] = [(int) $result->{'webspace-id'}, (string) $result->type, $name, (int) $result->{'db-server-id'}];
                }
            }
        }

        return $out;
    }

    /**
     * A per-result error is reported, not fatal. "Object not found" (1013)
     * is how API-RPC answers a filter id that has nothing to list, so it is
     * not a problem.
     */
    private function noteError(SimpleXMLElement $result, string $name, string $item): void
    {
        if ((string) $result->errcode === self::NOT_FOUND) {
            return;
        }
        $this->notes[] = Inventory::skip($name, sprintf('%s: Plesk did not report it: %s', $item, trim((string) $result->errtext)));
    }

    /**
     * The ids of this server's own MySQL servers (normally one).
     *
     * @return list<int>
     */
    private function localMysqlServers(): array
    {
        $response = $this->call('<db_server><get-local><filter><type>mysql</type></filter></get-local></db_server>');
        $ids = [];
        foreach ($response->xpath('//db_server/get-local/result') ?: [] as $result) {
            if ((string) $result->status === 'ok' && (string) $result->type === 'mysql' && (int) $result->id > 0) {
                $ids[] = (int) $result->id;
            } elseif ((string) $result->status !== 'ok') {
                $this->noteError($result, '', 'the local MySQL server');
            }
        }

        return $ids;
    }

    private function call(string $request): SimpleXMLElement
    {
        $response = ($this->rpc)($request);
        if (!$response instanceof SimpleXMLElement) {
            throw new RuntimeException('Plesk API-RPC returned no response');
        }
        // A request-level failure (not per-result) fails the inventory.
        $system = $response->xpath('//system');
        if (is_array($system) && $system !== [] && (string) $system[0]->status === 'error') {
            throw new RuntimeException('Plesk API-RPC error: ' . trim((string) $system[0]->errtext));
        }

        return $response;
    }
}
