<?php

declare(strict_types=1);

namespace Noiz\Relical;

use RuntimeException;
use SimpleXMLElement;
use Throwable;

/**
 * What the administrator's subscription page asks Plesk about one
 * subscription (AdminSubscriptionView takes the answer): its name, owner
 * account and plan items from the SDK, and in four API-RPC requests for
 * this subscription only (never the whole server, delta P1):
 *
 *  - <webspace><get> by id: the webspace's `gen_info/status`;
 *  - <site><get> by id: the main domain as a site, whose own status shows
 *    a suspension of the main domain alone (amendment A3, F17);
 *  - <site><get> by parent-id: the add-on domains and subdomains, with
 *    `ascii-name`, `guid` and `status`;
 *  - <mail><get_prefs> by site-id: whether each domain has mail service.
 *
 * Every GUID is read from Plesk as it is now (the domain records are keyed
 * by it), lower-cased as SettingsPanel compares them. A domain whose name or
 * GUID does not fit the rules is listed in `notes` and left out, so it is
 * never shown with switches that would be written for the wrong record.
 * A request Plesk could not answer (the add-on listing, a domain's mail
 * service) is listed in `notes` and in `unanswered`: the page shows what it
 * has, while the control interface answers `internal` (ControlPanel).
 */
final class AdminSubscriptionPanel
{
    private const ID = '/^[1-9][0-9]{0,9}$/D';

    /** @var callable(string): ?array<string, mixed> */
    private $subscription;
    /** @var callable(string): mixed */
    private $rpc;

    /**
     * @param callable(string): ?array<string, mixed> $subscription id => {id, name, account_id, account_login, plan_items}, null when it is not a subscription
     * @param callable(string): mixed                 $rpc          one API-RPC request (pm_ApiRpc)
     */
    public function __construct(callable $subscription, callable $rpc)
    {
        $this->subscription = $subscription;
        $this->rpc = $rpc;
    }

    /**
     * @param bool $planItems whether to read the plan items (false for the
     *        root scripts, which only ask about suspension: the SDK's
     *        getPlanItems() logs other extensions' errors from the command
     *        line, delta P1; plan_item then reads false)
     */
    public static function fromPlesk(bool $planItems = true): self
    {
        return new self(
            static function (string $id) use ($planItems): ?array {
                $domain = \pm_Domain::getByDomainId((int) $id);
                $webspace = (int) $domain->getProperty('webspace_id');
                if ($webspace > 0 && $webspace !== (int) $id) {
                    return null; // a domain inside a subscription, not a subscription
                }
                $client = $domain->getClient();

                return [
                    'id' => (string) $domain->getId(),
                    'name' => (string) $domain->getName(),
                    'account_id' => (string) $client->getId(),
                    'account_login' => (string) $client->getLogin(),
                    'plan_items' => $planItems ? array_values(array_map('strval', (array) $domain->getPlanItems())) : [],
                ];
            },
            static fn (string $request) => \pm_ApiRpc::getService()->call($request)
        );
    }

    /**
     * @return ?array{id: string, name: string, account: array{id: string, login: string}, webspace_suspended: bool, plan_item: bool,
     *                domains: list<array{id: string, guid: string, name: string, main: bool, mail: bool, suspended: bool}>, notes: list<string>,
     *                unanswered: list<string>}
     *         null when there is no subscription with this id (Plesk's own "not found", ControlPanel::notFound())
     * @throws RuntimeException when Plesk does not answer as it should, or its lookup fails otherwise
     */
    public function read(string $id): ?array
    {
        if (preg_match(self::ID, $id) !== 1) {
            return null;
        }
        try {
            $sdk = ($this->subscription)($id);
        } catch (Throwable $e) {
            if (ControlPanel::notFound($e)) {
                return null;
            }
            throw new RuntimeException(sprintf('Plesk could not look up subscription %s: %s', $id, $e->getMessage()), 0, $e);
        }
        if (!is_array($sdk) || (string) ($sdk['id'] ?? '') !== $id) {
            return null;
        }
        $name = (string) ($sdk['name'] ?? '');
        $account = ['id' => (string) ($sdk['account_id'] ?? ''), 'login' => (string) ($sdk['account_login'] ?? '')];
        if (!CoreRules::validDomain($name) || preg_match(self::ID, $account['id']) !== 1) {
            throw new RuntimeException(sprintf('Plesk did not report the name and owner of subscription %s', $id));
        }

        $webspace = $this->one('<webspace><get><filter><id>' . (int) $id . '</id></filter><dataset><gen_info/></dataset></get></webspace>', '//webspace/get/result', 'the subscription');
        $notes = [];
        $unanswered = [];
        $sites = [];
        foreach ([
            '<site><get><filter><id>' . (int) $id . '</id></filter><dataset><gen_info/></dataset></get></site>',
            '<site><get><filter><parent-id>' . (int) $id . '</parent-id></filter><dataset><gen_info/></dataset></get></site>',
        ] as $request) {
            foreach ($this->call($request)->xpath('//site/get/result') ?: [] as $result) {
                if ((string) $result->status !== 'ok') {
                    // A subscription with no add-on domain answers its
                    // parent-id request with "not found".
                    if ((string) $result->errcode !== '1013') {
                        $notes[] = $unanswered[] = sprintf('Plesk could not list a domain of %s: %s', $name, trim((string) $result->errtext));
                    }
                    continue;
                }
                $siteId = (string) (int) $result->id;
                $info = $result->data->gen_info;
                if ((int) $info->{'webspace-id'} !== (int) $id || isset($sites[$siteId])) {
                    continue;
                }
                $domainName = (string) $info->{'ascii-name'};
                $guid = strtolower(trim((string) $info->guid));
                if (!CoreRules::validDomain($domainName) || preg_match('/^[0-9a-f][0-9a-f-]{7,63}$/D', $guid) !== 1) {
                    $notes[] = sprintf('Plesk reported a domain of %s (id %s) without a valid name or GUID; it is not shown', $name, $siteId);
                    continue;
                }
                $sites[$siteId] = [
                    'id' => $siteId,
                    'guid' => $guid,
                    'name' => $domainName,
                    'main' => $siteId === $id,
                    'mail' => false,
                    'suspended' => trim((string) $info->status) !== '0',
                ];
            }
        }
        if (!isset($sites[$id]) || $sites[$id]['name'] !== $name) {
            throw new RuntimeException(sprintf('Plesk did not report the main domain of subscription %s', $name));
        }

        $filter = '';
        foreach (array_keys($sites) as $siteId) {
            $filter .= '<site-id>' . (int) $siteId . '</site-id>';
        }
        foreach ($this->call('<mail><get_prefs><filter>' . $filter . '</filter></get_prefs></mail>')->xpath('//mail/get_prefs/result') ?: [] as $result) {
            $siteId = (string) (int) $result->{'site-id'};
            if ((string) $result->status !== 'ok') {
                if (!PleskSource::hasNoMailService((string) $result->errtext)) {
                    $notes[] = $unanswered[] = sprintf('Plesk could not say whether %s has mail service: %s', $sites[$siteId]['name'] ?? 'a domain', trim((string) $result->errtext));
                }
                continue;
            }
            if (isset($sites[$siteId]) && strtolower(trim((string) $result->prefs->mailservice)) === 'true') {
                $sites[$siteId]['mail'] = true;
            }
        }

        $domains = array_values($sites);
        usort($domains, static fn (array $a, array $b): int => [$b['main'], $a['name']] <=> [$a['main'], $b['name']]);

        return [
            'id' => $id,
            'name' => $name,
            'account' => $account,
            'webspace_suspended' => trim((string) $webspace->data->gen_info->status) !== '0',
            'plan_item' => in_array(Coverage::ITEM_MAIL, array_map('strval', (array) ($sdk['plan_items'] ?? [])), true),
            'domains' => $domains,
            'notes' => $notes,
            'unanswered' => $unanswered,
        ];
    }

    /** The single ok result of a request, or why there is none. */
    private function one(string $request, string $path, string $what): SimpleXMLElement
    {
        $results = $this->call($request)->xpath($path) ?: [];
        if (count($results) !== 1 || (string) $results[0]->status !== 'ok') {
            $why = $results !== [] ? trim((string) $results[0]->errtext) : 'no answer';
            throw new RuntimeException(sprintf('Plesk could not report %s: %s', $what, $why));
        }

        return $results[0];
    }

    private function call(string $request): SimpleXMLElement
    {
        $response = ($this->rpc)($request);
        if (!$response instanceof SimpleXMLElement) {
            throw new RuntimeException('Plesk API-RPC returned no response');
        }
        $system = $response->xpath('//system');
        if (is_array($system) && $system !== [] && (string) $system[0]->status === 'error') {
            throw new RuntimeException('Plesk API-RPC error: ' . trim((string) $system[0]->errtext));
        }

        return $response;
    }
}
