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
 * Calls used:
 *  - pm_Domain::getAllDomains(true): the webspaces (subscriptions' main
 *    domains), with getId(), getName(), hasHosting(), getSysUserLogin()
 *    and getHomePath() (only with hosting: see webspace()) and, for scope
 *    "plan-items" only, getPlanItems() (which is slow on a large server
 *    and logs two notices per call in panel.log);
 *  - posix_getpwnam(): the system user's uid and gid;
 *  - API-RPC <site><get><filter><parent-id>…</parent-id></filter>
 *    <dataset><gen_info/></dataset></get></site>: the addon domains and
 *    subdomains of each webspace, by `gen_info/ascii-name` (the punycode
 *    form; `gen_info/name` is the display name, Unicode for an IDN);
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
 * command 60 seconds).
 */
final class PleskSource
{
    private const CHUNK = 200;
    private const NOT_FOUND = '1013';

    /** @var list<array{name: string, reason: string, invalid?: true}> */
    private array $notes = [];

    /** @var callable(): iterable<object> */
    private $domains;

    /** @var callable(string): mixed */
    private $rpc;

    /** @var callable(string): mixed */
    private $users;

    /**
     * @param ?callable(): iterable<object> $domains the webspaces (pm_Domain::getAllDomains(true); replaceable in tests)
     * @param ?callable(string): mixed      $rpc     one API-RPC request (pm_ApiRpc; replaceable in tests)
     * @param ?callable(string): mixed      $users   a system user's passwd entry (posix_getpwnam; replaceable in tests)
     */
    public function __construct(?callable $domains = null, ?callable $rpc = null, ?callable $users = null)
    {
        $this->domains = $domains ?? static fn (): iterable => \pm_Domain::getAllDomains(true);
        $this->rpc = $rpc ?? static fn (string $request) => \pm_ApiRpc::getService()->call($request);
        $this->users = $users ?? static fn (string $login) => posix_getpwnam($login);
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
        foreach (($this->domains)() as $domain) {
            $webspace = $this->webspace($domain, $planItems);
            if ($webspace === null) {
                $unreadable[] = end($this->notes);
                continue;
            }
            $webspaces[$webspace['id']] = $webspace;
        }
        if ($webspaces === [] && $unreadable !== []) {
            // Not one webspace could be read: that is Plesk failing, not one
            // odd subscription, and an empty list would back up nothing.
            $first = $unreadable[0];
            throw new RuntimeException(sprintf('Plesk could not report any webspace (%d tried); the first: %s', count($unreadable), trim($first['name'] . ' ' . $first['reason'])));
        }
        if ($webspaces === []) {
            return [];
        }

        // Every domain of every webspace, keyed by domain id.
        $domainNames = [];
        $owner = [];
        foreach ($webspaces as $id => $webspace) {
            $domainNames[$id] = $webspace['name'];
            $owner[$id] = $id;
        }
        $webspaceNames = array_column($webspaces, 'name', 'id');
        foreach ($this->sites($webspaceNames) as $siteId => [$name, $webspaceId]) {
            if (isset($webspaces[$webspaceId]) && !isset($domainNames[$siteId])) {
                $domainNames[$siteId] = $name;
                $owner[$siteId] = $webspaceId;
            }
        }

        foreach ($this->mailOn($domainNames) as $siteId) {
            if (isset($owner[$siteId])) {
                $webspaces[$owner[$siteId]]['mail_domains'][] = $domainNames[$siteId];
            }
        }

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
     * Anything else a call throws (its id, name, hosting or plan items)
     * leaves this one webspace out, reported in notes() as a failure, and
     * every other webspace is still listed.
     *
     * @return ?array<string, mixed>
     */
    private function webspace(object $domain, bool $planItems): ?array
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
            $reading = 'its plan items';
            $items = $planItems ? array_values(array_map('strval', (array) $domain->getPlanItems())) : [];
        } catch (Throwable $e) {
            $why = sprintf('left out of the backup: Plesk could not report %s (%s)', $reading, trim($e->getMessage()));
            if ($name === null || $name === '') {
                $why = ($id === null ? 'a webspace' : sprintf('the webspace with Plesk id %d', $id)) . ' is ' . $why;
            }
            // A failure, not a note: the subscription stops being backed
            // up, which must not go unnoticed (see Inventory::failure()).
            $this->notes[] = Inventory::failure((string) $name, $why);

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
            'plan_items' => $items,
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
     * report, which is a failure, or a domain whose mail status could not
     * be read), in Inventory's `skipped` shape.
     *
     * @return list<array{name: string, reason: string, invalid?: true}>
     */
    public function notes(): array
    {
        return $this->notes;
    }

    /**
     * @param array<int, string> $webspaceNames webspace id => name
     * @return array<int, array{0: string, 1: int}> site id => [ascii name, webspace id]
     */
    private function sites(array $webspaceNames): array
    {
        $out = [];
        foreach (array_chunk(array_keys($webspaceNames), self::CHUNK) as $chunk) {
            $filter = '';
            foreach ($chunk as $id) {
                $filter .= '<parent-id>' . (int) $id . '</parent-id>';
            }
            $response = $this->call('<site><get><filter>' . $filter . '</filter><dataset><gen_info/></dataset></get></site>');
            foreach ($response->xpath('//site/get/result') ?: [] as $result) {
                if ((string) $result->status !== 'ok') {
                    $this->noteError($result, $webspaceNames[(int) $result->{'filter-id'}] ?? '', 'additional domains');
                    continue;
                }
                $siteId = (int) $result->id;
                $name = (string) $result->data->gen_info->{'ascii-name'};
                $webspaceId = (int) $result->data->gen_info->{'webspace-id'};
                if ($siteId > 0 && $name !== '' && $webspaceId > 0) {
                    $out[$siteId] = [$name, $webspaceId];
                }
            }
        }

        return $out;
    }

    /**
     * @param array<int, string> $domainNames domain id => name
     * @return list<int> the ids of the domains whose mail service is on
     */
    private function mailOn(array $domainNames): array
    {
        $on = [];
        foreach (array_chunk(array_keys($domainNames), self::CHUNK) as $chunk) {
            $filter = '';
            foreach ($chunk as $id) {
                $filter .= '<site-id>' . (int) $id . '</site-id>';
            }
            $response = $this->call('<mail><get_prefs><filter>' . $filter . '</filter></get_prefs></mail>');
            foreach ($response->xpath('//mail/get_prefs/result') ?: [] as $result) {
                $siteId = (int) $result->{'site-id'};
                if ((string) $result->status !== 'ok') {
                    if (self::hasNoMailService((string) $result->errtext)) {
                        continue;
                    }
                    $this->noteError($result, $domainNames[$siteId] ?? '', 'mail status');
                    continue;
                }
                if (strtolower(trim((string) $result->prefs->mailservice)) === 'true') {
                    $on[] = $siteId;
                }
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
