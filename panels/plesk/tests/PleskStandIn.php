<?php

declare(strict_types=1);

namespace Noiz\Relical\Tests;

use Exception;
use RuntimeException;
use SimpleXMLElement;

/**
 * A small Plesk for PleskSourceTest: the webspaces as pm_Domain stand-ins
 * and API-RPC answers in the forms the image gave (tests/docker/
 * inventory-reads.sh and plesk-facts.sh; the XML under
 * fixtures/contract/api/plesk-xml/). Every request is logged, so a test
 * can count them and see that none is made per webspace.
 *
 * A webspace is described by its id with:
 *   name, hosting (bool), guid, status (webspace gen_info/status),
 *   main_status (the main domain's site status; null: no answer),
 *   owner (['id' => N] or ['login' => L] or []), locked, synchronized,
 *   plans (list of plan GUIDs), items (the subscription's own plan-items;
 *   null: the answer has none), children (list of [id, name, guid,
 *   status]; a null id gives a result without `id`), mail (domain id =>
 *   true, false, 'error' for an error answer without a site-id, as Plesk
 *   gives its error results, 'error with id' for such an answer whose
 *   text names the domain's id but is not "no DSMail service", 'none'
 *   for Plesk's "no DSMail service" answer, 'no mailservice' for an ok
 *   result without `mailservice`, or 'missing' for no result at all;
 *   default true), databases (list of names), throws (pm_Domain
 *   method => message), error ([errcode, errtext]: the webspace read
 *   answers this id with an error result), site_error ([errcode,
 *   errtext]: the site read by parent-id answers this id with an error
 *   result), site_answer (how the site read by parent-id answers this id:
 *   'missing' for no result at all, 'no webspace-id' for results without
 *   `webspace-id`, 'no filter-id' for results without `filter-id`,
 *   'neither' for results without either, or
 *   another webspace id to name in `webspace-id`), stat (how the
 *   webspace read of the statistics answers it; see rpc()), switch (the
 *   value of the permission Backup with Relical a webspace read with
 *   `<permissions/>` gives: true or false, 'missing' for an answer
 *   without that permission, 'no permissions' for one without the
 *   element, any other text given as the value, or a list of values,
 *   the permission given once with each; default false),
 *   vendor (the webspace's `gen_info/vendor-guid`; null for none;
 *   default the administrator's GUID, as Plesk gives it for a
 *   subscription of the administrator or of its customer, task S4-E1).
 *
 * The task S4-E1 reads (fixtures inventory-*-response.xml, recorded by
 * inventory-reads.sh): the permissions dataset, the customers by id and
 * with an empty filter, the reseller list with each reseller's login and
 * guid, and the service plan list with an empty filter, as the
 * administrator or with a reseller's `<owner-id>`. The administrator's
 * customer names `owner-login` admin and the administrator's GUID as
 * its `vendor-guid` (recorded); a reseller's customer names the
 * reseller's login and GUID there instead, which the lab could not
 * record (the image's trial licence allows one client account) and is
 * inferred from the administrator's customer and a reseller's own
 * subscription.
 */
final class PleskStandIn
{
    public const PLAN = '7d1eb050-d9e7-11f1-9a94-063fd813c4b4';
    public const ADDON = '8c3004b8-63f6-1c70-6e6d-fbaf3634fa67';
    /** The administrator's GUID: a webspace's vendor-guid when no reseller is its vendor. */
    public const ADMIN_GUID = '7d1e26ee-d9e7-11f1-9a94-063fd813c4b4';
    /** The permission name of the switch Backup with Relical. */
    private const SWITCH = 'ext_permission_relical_relical_backup';

    /** The reseller list's whole answer on a server without resellers. */
    public const NO_RESELLER = '<result><status>ok</status></result>';

    /** @var array<int, array<string, mixed>> */
    public array $webspaces = [];

    /** @var array<string, list<string>> service plan GUID => item names (urn form) */
    public array $plans = [self::PLAN => []];
    /** @var array<string, list<string>> add-on plan GUID => item names (urn form) */
    public array $addons = [self::ADDON => []];

    /**
     * How a plan list answers one GUID instead of its usual answer (ok
     * when the list knows the GUID, 1013 when it does not): "list GUID"
     * (for example "service-plan-addon 8c30...") => [errcode, errtext], or
     * 'missing' for no result at all.
     *
     * @var array<string, array{0: string, 1: string}|string>
     */
    public array $planAnswers = [];

    /**
     * The resellers, by client id, with the service plans and add-on
     * plans each owns (GUID => item names, urn form). A plan read with
     * `<owner-id>R</owner-id>` lists reseller R's plans only, and one
     * without an owner the administrator's only (F60). The answers have
     * the shape real Plesk gave in tests/docker/reseller-plans.sh
     * (fixtures reseller-*-response.xml): a reseller's list result
     * carries `filter-id`, `id` and `gen-info`, and a plan read for a
     * reseller names its owner by `<owner-id>`, where the administrator's
     * names `<owner-login>admin</owner-login>`.
     *
     * Each reseller's GUID is `guid` when given, otherwise
     * self::resellerGuid() of its id.
     *
     * @var array<int, array{login: string, guid?: string, plans?: array<string, list<string>>, addons?: array<string, list<string>>}>
     */
    public array $resellers = [];

    /**
     * The customers the customer reads list, by client id: login, guid
     * and the reseller that owns it (an id of $resellers; null for the
     * administrator's customer). With no_owner_login true the answer's
     * gen_info has no `owner-login`.
     *
     * @var array<int, array{login: string, guid: string, reseller: ?int, no_owner_login?: bool}>
     */
    public array $customers = [
        5 => ['login' => 'cust1', 'guid' => 'c5c5c5c5-0000-4000-8000-000000000005', 'reseller' => null],
        6 => ['login' => 'cust2', 'guid' => 'c6c6c6c6-0000-4000-8000-000000000006', 'reseller' => null],
    ];

    /**
     * How the customer read by id answers one customer instead: id =>
     * [errcode, errtext], or 'missing' for no result, or 'no guid' for
     * an ok result without gen_info/guid.
     *
     * @var array<int, array{0: string, 1: string}|string>
     */
    public array $customerAnswers = [];

    /**
     * How the reseller list answers instead of listing $resellers: a list
     * of raw `<result>` elements.
     *
     * @var ?list<string>
     */
    public ?array $resellerAnswer = null;

    /**
     * How a plan list read for a reseller answers one GUID instead of its
     * usual answer: "list R GUID" => [errcode, errtext], or 'missing'
     * for no result at all.
     *
     * @var array<string, array{0: string, 1: string}|string>
     */
    public array $resellerErrors = [];

    /** @var array<string, string> plan GUID => its name, given in plan answers when set */
    public array $planNames = [];

    /** @var array<string, array{id: string, login: string, type: string}> owner key ("id:N", "login:L") => account */
    public array $accounts = [
        'id:1' => ['id' => '1', 'login' => 'admin', 'type' => 'admin'],
        'login:admin' => ['id' => '1', 'login' => 'admin', 'type' => 'admin'],
        'id:5' => ['id' => '5', 'login' => 'cust1', 'type' => 'customer'],
        'login:cust1' => ['id' => '5', 'login' => 'cust1', 'type' => 'customer'],
        'id:6' => ['id' => '6', 'login' => 'cust2', 'type' => 'customer'],
        'id:9' => ['id' => '9', 'login' => 'res1', 'type' => 'reseller'],
    ];

    /** @var list<string> every API-RPC request */
    public array $requests = [];
    /** @var list<string> every pm_Client lookup, "by:value" */
    public array $lookups = [];
    public int $planItemCalls = 0;
    /** Whether a parent-id site read also lists the main domain (Plesk 18.0.81 does not, R8). */
    public bool $parentListsMain = false;

    /** @var callable(string): ?string a request => the message to throw for it, or null */
    public $fail;

    public function __construct()
    {
        $this->fail = static fn (string $request): ?string => null;
    }

    /** @param array<string, mixed> $webspace */
    public function add(int $id, array $webspace): self
    {
        $this->webspaces[$id] = $webspace + [
            'name' => 'w' . $id . '.example.test',
            'hosting' => false,
            'guid' => sprintf('%08x-0000-4000-8000-%012x', $id, $id),
            'status' => 0,
            'main_status' => 0,
            'owner' => ['id' => '5'],
            'locked' => false,
            'synchronized' => true,
            'plans' => [self::PLAN],
            'items' => [],
            'children' => [],
            'mail' => [],
            'databases' => [],
            'throws' => [],
            'error' => null,
            'site_error' => null,
            'site_answer' => null,
            'stat' => null,
            'switch' => false,
            'vendor' => self::ADMIN_GUID,
        ];

        return $this;
    }

    /** A reseller's GUID when the test gives none. */
    public static function resellerGuid(int $id): string
    {
        return sprintf('%08x-1111-4000-8000-%012x', $id, $id);
    }

    /** @return list<object> pm_Domain stand-ins */
    public function domains(): array
    {
        $out = [];
        foreach ($this->webspaces as $id => $w) {
            $out[] = new class ($id, $w, $this) {
                /** @param array<string, mixed> $w */
                public function __construct(private int $id, private array $w, private PleskStandIn $plesk)
                {
                }

                private function answer(string $method, mixed $value): mixed
                {
                    if (isset($this->w['throws'][$method])) {
                        throw new RuntimeException($this->w['throws'][$method]);
                    }

                    return $value;
                }

                public function getId(): int { return $this->answer('getId', $this->id); }
                public function getName(): string { return $this->answer('getName', $this->w['name']); }
                public function hasHosting(): bool { return $this->answer('hasHosting', $this->w['hosting']); }

                public function getSysUserLogin(): string
                {
                    if (!$this->w['hosting']) {
                        throw new Exception('Site without PhysicalHosting cannot be Webspace');
                    }

                    return $this->answer('getSysUserLogin', 'u' . $this->id);
                }

                public function getHomePath(): string
                {
                    if (!$this->w['hosting']) {
                        throw new Exception('Site without PhysicalHosting cannot be Webspace');
                    }

                    return $this->answer('getHomePath', '/var/www/vhosts/' . $this->w['name']);
                }

                /** @return list<string> */
                public function getPlanItems(): array
                {
                    $this->plesk->planItemCalls++;

                    throw new RuntimeException('getPlanItems() logs two lines in panel.log and must not be called');
                }
            };
        }

        return $out;
    }

    public function client(string $by, string $value): object
    {
        $this->lookups[] = $by . ':' . $value;
        $account = $this->accounts[$by . ':' . $value] ?? null;
        if ($account === null) {
            throw new RuntimeException('no such account');
        }

        return new class ($account) {
            /** @param array{id: string, login: string, type: string} $a */
            public function __construct(private array $a)
            {
            }

            public function getId(): int { return (int) $this->a['id']; }
            public function getLogin(): string { return $this->a['login']; }
            public function isAdmin(): bool { return $this->a['type'] === 'admin'; }
            public function isReseller(): bool { return $this->a['type'] === 'reseller'; }
            public function isClient(): bool { return $this->a['type'] === 'customer'; }
        };
    }

    public function rpc(string $request): SimpleXMLElement
    {
        $this->requests[] = $request;
        $why = ($this->fail)($request);
        if ($why !== null) {
            return new SimpleXMLElement('<packet><system><status>error</status><errcode>1</errcode><errtext>' . htmlspecialchars($why) . '</errtext></system></packet>');
        }
        $ids = static function (string $tag) use ($request): array {
            preg_match_all('#<' . $tag . '>([^<]*)</' . $tag . '>#', $request, $m);

            return $m[1];
        };
        $results = '';
        if (str_starts_with($request, '<webspace><get>') && str_contains($request, '<dataset><stat/></dataset>')) {
            // The webspace's statistics, as Plesk 18.0.81 gives them
            // (fixture inventory-webspace-get-stat-response.xml): `subdom`
            // counts its subdomains and `domains` its domains, the main
            // one included. `stat` replaces the two counts ([subdom,
            // domains]), or is 'missing' (no result), 'no stat' (a result
            // without them) or [errcode, errtext] with a third element
            // 'error'.
            foreach ($ids('id') as $id) {
                $w = $this->webspaces[(int) $id] ?? null;
                $stat = $w['stat'] ?? null;
                if ($w === null) {
                    $results .= '<result><status>error</status><errcode>1013</errcode><errtext>Webspace does not exist</errtext><filter-id>' . $id . '</filter-id><id>' . $id . '</id></result>';
                    continue;
                }
                if ($stat === 'missing') {
                    continue;
                }
                if (is_array($stat) && ($stat[2] ?? null) === 'error') {
                    $results .= '<result><status>error</status><errcode>' . $stat[0] . '</errcode><errtext>' . htmlspecialchars($stat[1]) . '</errtext><filter-id>' . $id . '</filter-id><id>' . $id . '</id></result>';
                    continue;
                }
                [$subdom, $domains] = is_array($stat) ? $stat : [count($w['children']), 1];
                $results .= '<result><status>ok</status><filter-id>' . $id . '</filter-id><id>' . $id . '</id><data>'
                    . ($stat === 'no stat' ? '' : '<stat><traffic>0</traffic><subdom>' . $subdom . '</subdom><wu>0</wu><box>0</box><redir>0</redir><mg>0</mg><resp>0</resp><maillists>0</maillists><db>0</db><mssql_db>0</mssql_db><traffic_prevday>0</traffic_prevday><domains>' . $domains . '</domains><sites>0</sites></stat>')
                    . '</data></result>';
            }

            return self::packet('webspace', $results);
        }
        if (str_starts_with($request, '<webspace><get><filter><guid>')) {
            // By GUID with gen_info alone (CoverageWords, task S4-E5b): the
            // name of each subscription a job names; a GUID no webspace
            // has answers "not found".
            foreach ($ids('guid') as $guid) {
                $found = null;
                foreach ($this->webspaces as $id => $w) {
                    if (strtolower((string) $w['guid']) === strtolower($guid)) {
                        $found = $id;
                    }
                }
                if ($found === null) {
                    $results .= '<result><status>error</status><errcode>1013</errcode><errtext>Webspace does not exist</errtext><filter-guid>' . $guid . '</filter-guid></result>';
                    continue;
                }
                $w = $this->webspaces[$found];
                $results .= '<result><status>ok</status><filter-guid>' . $guid . '</filter-guid><id>' . $found . '</id><data><gen_info><name>' . $w['name'] . '</name><ascii-name>' . $w['name'] . '</ascii-name>'
                    . '<status>' . $w['status'] . '</status><htype>vrt_hst</htype><guid>' . $w['guid'] . '</guid></gen_info></data></result>';
            }

            return self::packet('webspace', $results);
        }
        if (str_starts_with($request, '<webspace><get>')) {
            foreach ($ids('id') as $id) {
                $w = $this->webspaces[(int) $id] ?? null;
                if ($w === null) {
                    $results .= '<result><status>error</status><errcode>1013</errcode><errtext>Webspace does not exist</errtext><filter-id>' . $id . '</filter-id><id>' . $id . '</id></result>';
                    continue;
                }
                if ($w['error'] !== null) {
                    $results .= '<result><status>error</status><errcode>' . $w['error'][0] . '</errcode><errtext>' . htmlspecialchars($w['error'][1]) . '</errtext><filter-id>' . $id . '</filter-id><id>' . $id . '</id></result>';
                    continue;
                }
                $owner = isset($w['owner']['id']) ? '<owner-id>' . $w['owner']['id'] . '</owner-id>' : (isset($w['owner']['login']) ? '<owner-login>' . $w['owner']['login'] . '</owner-login>' : '');
                $plans = '';
                foreach ($w['plans'] as $guid) {
                    $plans .= '<plan><plan-guid>' . $guid . '</plan-guid></plan>';
                }
                $items = '';
                if (str_contains($request, '<plan-items/>') && $w['items'] !== null) {
                    $items = '<plan-items>' . self::items($w['items']) . '</plan-items>';
                }
                $permissions = str_contains($request, '<permissions/>') ? self::permissions($w['switch']) : '';
                $vendor = $w['vendor'] === null ? '' : '<vendor-guid>' . $w['vendor'] . '</vendor-guid>';
                $results .= '<result><status>ok</status><filter-id>' . $id . '</filter-id><id>' . $id . '</id><data><gen_info><name>' . $w['name'] . '</name><ascii-name>' . $w['name'] . '</ascii-name>'
                    . '<status>' . $w['status'] . '</status>' . $owner . '<htype>vrt_hst</htype><guid>' . $w['guid'] . '</guid>' . $vendor . '</gen_info>'
                    . '<subscriptions><subscription><locked>' . ($w['locked'] ? 'true' : 'false') . '</locked><synchronized>' . ($w['synchronized'] ? 'true' : 'false') . '</synchronized>' . $plans . '</subscription></subscriptions>'
                    . $permissions . $items . '</data></result>';
            }

            return self::packet('webspace', $results);
        }
        if (str_starts_with($request, '<reseller><get>')) {
            if ($request !== '<reseller><get><filter><all/></filter><dataset><gen-info/></dataset></get></reseller>') {
                throw new RuntimeException('the stand-in does not know the reseller request ' . $request);
            }
            if ($this->resellerAnswer !== null) {
                return self::packet('reseller', implode('', $this->resellerAnswer));
            }
            foreach ($this->resellers as $id => $reseller) {
                $results .= '<result><status>ok</status><filter-id>' . $id . '</filter-id><id>' . $id . '</id><data><gen-info><cr-date>2026-11-09</cr-date><cname></cname><pname>' . $reseller['login'] . '</pname><login>' . $reseller['login'] . '</login><status>0</status>'
                    . '<guid>' . ($reseller['guid'] ?? self::resellerGuid($id)) . '</guid></gen-info></data></result>';
            }

            // A server without resellers answers one ok result with no id
            // and no data, never an empty <get/> (fixture
            // reseller-get-none-response.xml).
            return self::packet('reseller', $results === '' ? self::NO_RESELLER : $results);
        }
        foreach (['service-plan' => [$this->plans, 'plans'], 'service-plan-addon' => [$this->addons, 'addons']] as $list => [$known, $key]) {
            if (str_starts_with($request, '<' . $list . '><get>')) {
                $owner = $ids('owner-id');
                $ownerField = '<owner-login>admin</owner-login>';
                if ($owner !== []) {
                    $reseller = $this->resellers[(int) $owner[0]] ?? null;
                    $ending = '<owner-id>' . $owner[0] . '</owner-id></get></' . $list . '>';
                    if ($reseller === null || count($owner) !== 1 || !(str_ends_with($request, '</filter>' . $ending) || str_ends_with($request, '<filter/>' . $ending))) {
                        throw new RuntimeException('the stand-in has no reseller for the request ' . $request);
                    }
                    $known = $reseller[$key] ?? [];
                    $ownerField = '<owner-id>' . $owner[0] . '</owner-id>';
                }
                // An empty filter lists every plan of the list (as the
                // administrator, or of the reseller named), task S4-E1.
                $guids = str_contains($request, '<filter/>') ? array_map('strval', array_keys($known)) : $ids('guid');
                foreach ($guids as $guid) {
                    $answer = $owner === [] ? ($this->planAnswers[$list . ' ' . $guid] ?? null) : ($this->resellerErrors[$list . ' ' . $owner[0] . ' ' . $guid] ?? null);
                    if ($answer === 'missing') {
                        continue;
                    }
                    if (is_array($answer)) {
                        $results .= '<result><status>error</status><errcode>' . $answer[0] . '</errcode><errtext>' . htmlspecialchars($answer[1]) . '</errtext><guid>' . $guid . '</guid></result>';
                        continue;
                    }
                    $results .= isset($known[$guid])
                        ? '<result><status>ok</status><id>3</id>' . (isset($this->planNames[$guid]) ? '<name>' . $this->planNames[$guid] . '</name>' : '') . '<guid>' . $guid . '</guid><external-id/>' . $ownerField . ($known[$guid] === [] ? '' : '<plan-items>' . self::items($known[$guid]) . '</plan-items>') . '</result>'
                        : '<result><status>error</status><errcode>1013</errcode><errtext>There is no such a service plan</errtext><guid>' . $guid . '</guid></result>';
                }

                return self::packet($list, $results);
            }
        }
        if (str_starts_with($request, '<customer><get>')) {
            $all = str_contains($request, '<filter/>');
            if (!str_ends_with($request, '<dataset><gen_info/></dataset></get></customer>')) {
                throw new RuntimeException('the stand-in does not know the customer request ' . $request);
            }
            // By GUID (CoverageWords, task S4-E5b): each GUID is the id of
            // the customer that has it, or, for none, the GUID itself, which
            // answers "not found".
            $byGuid = fn (string $guid): string => (string) (array_search(strtolower($guid), array_map(static fn (array $c): string => strtolower($c['guid']), $this->customers), true) ?: $guid);
            $asked = $all ? array_map('strval', array_keys($this->customers)) : ($ids('guid') !== [] ? array_map($byGuid, $ids('guid')) : $ids('id'));
            foreach ($asked as $id) {
                $c = ctype_digit((string) $id) ? ($this->customers[(int) $id] ?? null) : null;
                $answer = $all || !ctype_digit((string) $id) ? null : ($this->customerAnswers[(int) $id] ?? null);
                if ($answer === 'missing') {
                    continue;
                }
                if ($c === null || is_array($answer)) {
                    [$code, $text] = is_array($answer) ? $answer : ['1013', 'Client does not exist'];
                    $results .= '<result><status>error</status><errcode>' . $code . '</errcode><errtext>' . htmlspecialchars($text) . '</errtext><filter-id>' . $id . '</filter-id><id>' . $id . '</id></result>';
                    continue;
                }
                // As recorded (fixture inventory-customer-get-response.xml):
                // filter-id and id, also with an empty filter, then guid,
                // owner-login and vendor-guid in gen_info.
                $reseller = $c['reseller'] === null ? null : $this->resellers[$c['reseller']];
                $owner = (empty($c['no_owner_login']) ? '<owner-login>' . ($reseller === null ? 'admin' : $reseller['login']) . '</owner-login>' : '')
                    . '<vendor-guid>' . ($reseller === null ? self::ADMIN_GUID : ($reseller['guid'] ?? self::resellerGuid($c['reseller']))) . '</vendor-guid>';
                $results .= '<result><status>ok</status><filter-id>' . $id . '</filter-id><id>' . $id . '</id><data><gen_info><cr_date>2026-11-16</cr_date><cname/><pname>' . $c['login'] . '</pname><login>' . $c['login'] . '</login><status>0</status>'
                    . ($answer === 'no guid' ? '' : '<guid>' . $c['guid'] . '</guid>') . $owner . '<external-id/><description/><password>(removed)</password><password_type>crypt</password_type></gen_info></data></result>';
            }

            return self::packet('customer', $results === '' && $all ? '<result><status>ok</status></result>' : $results);
        }
        if (str_starts_with($request, '<site><get>')) {
            foreach ($ids('parent-id') as $parent) {
                $w = $this->webspaces[(int) $parent] ?? null;
                $answer = $w['site_answer'] ?? null;
                if ($answer === 'missing') {
                    continue;
                }
                if (($w['site_error'] ?? null) !== null) {
                    $results .= '<result><status>error</status><errcode>' . $w['site_error'][0] . '</errcode><errtext>' . htmlspecialchars($w['site_error'][1]) . '</errtext><filter-id>' . $parent . '</filter-id></result>';
                    continue;
                }
                $filter = in_array($answer, ['no filter-id', 'neither'], true) ? null : (int) $parent;
                $webspaceId = in_array($answer, ['no webspace-id', 'neither'], true) ? null : (is_int($answer) ? $answer : (int) $parent);
                if ($w !== null && $this->parentListsMain) {
                    $results .= self::site($filter, (int) $parent, $w['name'], $w['guid'], (int) $w['main_status'], $w['guid'], $webspaceId);
                }
                foreach ($w['children'] ?? [] as [$cid, $cname, $cguid, $cstatus]) {
                    $results .= self::site($filter, $cid, $cname, $cguid, $cstatus, (string) ($w['guid'] ?? ''), $webspaceId);
                }
                // A webspace without additional domains gets no result at
                // all (Plesk 18.0.81, with and without web hosting; observed
                // by tests/docker/run.sh, task I4), not "not found".
            }
            foreach ($ids('id') as $id) {
                $w = $this->webspaces[(int) $id] ?? null;
                if ($w !== null && $w['main_status'] !== null) {
                    $results .= self::site((int) $id, (int) $id, $w['name'], $w['guid'], $w['main_status'], $w['guid'], (int) $id);
                } else {
                    $results .= '<result><status>error</status><errcode>1013</errcode><errtext>Site does not exist</errtext><filter-id>' . $id . '</filter-id></result>';
                }
            }

            return self::packet('site', $results);
        }
        if (str_starts_with($request, '<mail><get_prefs>')) {
            foreach ($ids('site-id') as $siteId) {
                $on = true;
                foreach ($this->webspaces as $w) {
                    if (array_key_exists((int) $siteId, $w['mail'])) {
                        $on = $w['mail'][(int) $siteId];
                    }
                }
                if ($on === 'missing') {
                    continue;
                }
                if ($on === 'error') {
                    $results .= '<result><status>error</status><errcode>1000</errcode><errtext>Mail service is temporarily unavailable</errtext></result>';
                } elseif ($on === 'error with id') {
                    $results .= '<result><status>error</status><errcode>1000</errcode><errtext>Mail service is temporarily unavailable for domain with id = ' . $siteId . '</errtext></result>';
                } elseif ($on === 'no mailservice') {
                    $results .= '<result><status>ok</status><site-id>' . $siteId . '</site-id><prefs/></result>';
                } elseif ($on === 'none') {
                    $results .= '<result><status>error</status><errcode>1002</errcode><errtext>There is no DSMail service for domain with id = ' . $siteId . '</errtext></result>';
                } else {
                    $results .= '<result><status>ok</status><site-id>' . $siteId . '</site-id><prefs><mailservice>' . ($on ? 'true' : 'false') . '</mailservice></prefs></result>';
                }
            }

            return new SimpleXMLElement('<packet><mail><get_prefs>' . $results . '</get_prefs></mail></packet>');
        }
        if (str_starts_with($request, '<database><get-db>')) {
            foreach ($ids('webspace-id') as $id) {
                foreach ($this->webspaces[(int) $id]['databases'] ?? [] as $db) {
                    $results .= '<result><status>ok</status><filter-id>' . $id . '</filter-id><webspace-id>' . $id . '</webspace-id><name>' . $db . '</name><type>mysql</type><db-server-id>1</db-server-id></result>';
                }
            }

            return new SimpleXMLElement('<packet><database><get-db>' . $results . '</get-db></database></packet>');
        }
        if (str_starts_with($request, '<db_server><get-local>')) {
            return new SimpleXMLElement('<packet><db_server><get-local><result><status>ok</status><id>1</id><type>mysql</type></result></get-local></db_server></packet>');
        }

        throw new RuntimeException('the stand-in does not know the request ' . $request);
    }

    /**
     * The permissions dataset of one webspace, in the shape the lab
     * recorded (fixture inventory-webspace-get-permissions-response.xml):
     * after `subscriptions` and before `plan-items`, one permission
     * element per permission, name then value, Plesk's own first and
     * each extension's as ext_permission_<extension>_<key>, the switch
     * last.
     */
    private static function permissions(mixed $switch): string
    {
        if ($switch === 'no permissions') {
            return '';
        }
        $out = '<permission><name>manage_dns</name><value>true</value></permission><permission><name>create_domains</name><value>true</value></permission>'
            . '<permission><name>ext_permission_relical_relical_restore</name><value>true</value></permission>';
        if ($switch !== 'missing') {
            foreach (is_array($switch) ? $switch : [$switch] as $value) {
                $out .= '<permission><name>' . self::SWITCH . '</name><value>' . (is_bool($value) ? ($value ? 'true' : 'false') : htmlspecialchars((string) $value)) . '</value></permission>';
            }
        }

        return '<permissions>' . $out . '</permissions>';
    }

    /** @param list<string> $names */
    private static function items(array $names): string
    {
        return implode('', array_map(static fn (string $n): string => '<item><name>' . $n . '</name></item>', $names));
    }

    private static function site(?int $filter, ?int $id, string $name, string $guid, int $status, string $webspaceGuid, ?int $webspaceId): string
    {
        return '<result><status>ok</status>' . ($filter === null ? '' : '<filter-id>' . $filter . '</filter-id>') . ($id === null ? '' : '<id>' . $id . '</id>') . '<data><gen_info><name>' . $name . '</name><ascii-name>' . $name . '</ascii-name>'
            . '<status>' . $status . '</status><guid>' . $guid . '</guid><webspace-guid>' . $webspaceGuid . '</webspace-guid>' . ($webspaceId === null ? '' : '<webspace-id>' . $webspaceId . '</webspace-id>') . '</gen_info></data></result>';
    }

    private static function packet(string $operator, string $results): SimpleXMLElement
    {
        return new SimpleXMLElement('<packet version="1.6.9.1"><' . $operator . '><get>' . $results . '</get></' . $operator . '></packet>');
    }

    /** The request count by its operator ("webspace", "site", ...). */
    public function count(string $operator): int
    {
        return count(array_filter($this->requests, static fn (string $r): bool => str_starts_with($r, '<' . $operator . '>')));
    }
}
