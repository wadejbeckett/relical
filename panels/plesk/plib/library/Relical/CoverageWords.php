<?php

declare(strict_types=1);

namespace Noiz\Relical;

use RuntimeException;
use SimpleXMLElement;
use Throwable;

/**
 * The words of the GUIDs saved jobs keep (SCREENS-4 5a, 6a; a record keeps
 * only GUIDs, MODEL 4.2): the service plans, the customers or resellers
 * and the subscriptions (with Except's) the shown jobs name, read from
 * Plesk in the panel's own PHP through API-RPC, never through a root
 * script, and only for the GUIDs those jobs name.
 *
 * Requests, each listing up to PleskSource::CHUNK GUIDs, none per item,
 * and none of a kind no shown job names an item of:
 *  - service plans: <service-plan><get> with a <guid> filter per plan, as
 *    the administrator; a GUID that read does not answer ok (a reseller's
 *    plan, which the administrator's read answers 1013, F60) is asked
 *    again with each reseller's <owner-id>, as PleskSource reads plans.
 *    Never an add-on plan: a job follows a subscription's main plan;
 *  - customers or resellers: the reseller list (<reseller><get> with
 *    <all/> and gen-info, at most once per read(), shared with the plans'
 *    second read): a reseller's GUID, login and id; then <customer><get>
 *    with a <guid> filter per remaining GUID and gen_info: its login, and
 *    its reseller when its `owner-id`, `owner-login` or `vendor-guid`
 *    names one (as PleskSource::choices() reads a customer's reseller);
 *  - subscriptions (the chosen ones and Except's): <webspace><get> with a
 *    <guid> filter per subscription and gen_info: its name.
 * A GUID a request that worked does not answer ok has no words, and the
 * screens count it as no longer in Plesk. A request that fails is no
 * answer about its GUIDs: they are `unread`, and the screens say they
 * could not be read now, never that they are gone. So is a plan the
 * administrator's read does not answer when the reseller list, or a
 * reseller's read, fails, when the retry is not made (the pages that
 * reload every few seconds while a job runs) or when it stops at
 * RESELLER_RETRY resellers; and an account no customer read names when
 * the reseller list fails. Nothing is retried and nothing is written.
 */
final class CoverageWords
{
    /**
     * At most this many resellers are asked again for the plans the
     * administrator's read does not answer, per read(): a plan no longer in
     * Plesk is never named by any, and every page draw would otherwise ask
     * every reseller (the root inventory asks them all, once per run).
     */
    public const RESELLER_RETRY = 25;

    /** @var callable(string): mixed */
    private $rpc;

    /** @var ?list<array{id: string, login: string, guid: string}> the reseller list of this read() */
    private ?array $resellers = null;

    /** Whether the reseller list of this read() could not be read. */
    private bool $resellersFailed = false;

    /** @var array{plans: array<string, true>, clients: array<string, true>, subscriptions: array<string, true>} GUIDs no request answered about, this read() */
    private array $unread = ['plans' => [], 'clients' => [], 'subscriptions' => []];

    /** @param ?callable(string): mixed $rpc one API-RPC request (pm_ApiRpc; replaceable in tests) */
    public function __construct(?callable $rpc = null)
    {
        $this->rpc = $rpc ?? static fn (string $request) => \pm_ApiRpc::getService()->call($request);
    }

    /**
     * The words of every GUID $records name.
     *
     * @param list<array<string, mixed>> $records job records (jobs.php list or get)
     * @param bool $resellerRetry whether the plans the administrator's read does not answer are asked of the resellers (false on a page that reloads while a job runs)
     * @return array{plans: array<string, string>, clients: array<string, array{type: string, login: string, reseller: ?string}>, subscriptions: array<string, string>, unread: array{plans: list<string>, clients: list<string>, subscriptions: list<string>}}
     *         plans: GUID => "Default Domain" or "Basic (reseller Webco)"; clients: GUID => the
     *         account; subscriptions: GUID => name. Only GUIDs Plesk answered. unread: by kind,
     *         the GUIDs no request answered about (a request failed, or was not made).
     */
    public function read(array $records, bool $resellerRetry = true): array
    {
        $this->resellers = null;
        $this->resellersFailed = false;
        $this->unread = ['plans' => [], 'clients' => [], 'subscriptions' => []];
        $want = self::wanted($records);
        $out = [
            'plans' => $want['plans'] === [] ? [] : $this->plans($want['plans'], $resellerRetry),
            'clients' => $want['clients'] === [] ? [] : $this->clients($want['clients']),
            'subscriptions' => $want['subscriptions'] === [] ? [] : $this->subscriptions($want['subscriptions']),
        ];
        $out['unread'] = [];
        foreach ($want as $kind => $guids) {
            $out['unread'][$kind] = array_values(array_filter($guids, fn (string $guid): bool => isset($this->unread[$kind][$guid])));
        }

        return $out;
    }

    /**
     * read()'s answer when Plesk cannot be asked at all: no words, and
     * every GUID $records name unread.
     *
     * @param list<array<string, mixed>> $records
     * @return array{plans: array<string, string>, clients: array<string, array{type: string, login: string, reseller: ?string}>, subscriptions: array<string, string>, unread: array{plans: list<string>, clients: list<string>, subscriptions: list<string>}}
     */
    public static function nothingRead(array $records): array
    {
        return ['plans' => [], 'clients' => [], 'subscriptions' => [], 'unread' => self::wanted($records)];
    }

    /**
     * The GUIDs $records name, by kind, lower case, each once, in the order named.
     *
     * @param list<array<string, mixed>> $records
     * @return array{plans: list<string>, clients: list<string>, subscriptions: list<string>}
     */
    private static function wanted(array $records): array
    {
        $want = ['plans' => [], 'clients' => [], 'subscriptions' => []];
        foreach ($records as $record) {
            $kind = is_array($record['covers'] ?? null) ? (string) ($record['covers']['kind'] ?? '') : '';
            if (isset($want[$kind])) {
                foreach ((array) ($record['covers']['items'] ?? []) as $guid) {
                    $want[$kind][strtolower((string) $guid)] = true;
                }
            }
            foreach ((array) ($record['except'] ?? []) as $guid) {
                $want['subscriptions'][strtolower((string) $guid)] = true;
            }
        }

        return array_map(static fn (array $guids): array => array_map('strval', array_keys($guids)), $want);
    }

    /**
     * The words of one item as the pickers give them (SCREENS-4 3c): a
     * plan "{name}" or "{name} (reseller {login})"; a customer "{login}",
     * a reseller "{login} (reseller)", a reseller's customer "{login}
     * (customer of reseller {login})"; a subscription (also of Except) its
     * name. Null when Plesk did not answer for it.
     *
     * @param array{plans: array<string, string>, clients: array<string, array{type: string, login: string, reseller: ?string}>, subscriptions: array<string, string>} $words read()
     * @param string $kind plans, clients, subscriptions or except
     */
    public static function itemWords(array $words, string $kind, string $guid): ?string
    {
        $guid = strtolower($guid);
        if ($kind === 'plans') {
            return $words['plans'][$guid] ?? null;
        }
        if ($kind === 'clients') {
            $client = $words['clients'][$guid] ?? null;
            if ($client === null) {
                return null;
            }
            if ($client['type'] === 'reseller') {
                return sprintf('%s (reseller)', $client['login']);
            }

            return $client['reseller'] === null ? $client['login'] : sprintf('%s (customer of reseller %s)', $client['login'], $client['reseller']);
        }

        return $words['subscriptions'][$guid] ?? null;
    }

    /**
     * @param list<string> $guids
     * @return array<string, string>
     */
    private function plans(array $guids, bool $resellerRetry): array
    {
        $words = [];
        $failed = $this->eachResult($guids, static fn (array $chunk): string => '<service-plan><get><filter>' . self::guidFilter($chunk) . '</filter></get></service-plan>', '//service-plan/get/result', static function (SimpleXMLElement $result) use (&$words): void {
            $name = trim((string) $result->name);
            if ($name !== '') {
                $words[strtolower(trim((string) $result->guid))] = $name;
            }
        });
        $this->markUnread('plans', $failed);
        $unanswered = static function () use (&$words, $guids, $failed): array {
            return array_values(array_filter($guids, static fn (string $guid): bool => !isset($words[$guid]) && !in_array($guid, $failed, true)));
        };
        $unread = $unanswered();
        if ($unread === []) {
            return self::only($words, $guids);
        }
        $resellers = $resellerRetry ? $this->resellers() : [];
        if (!$resellerRetry || $this->resellersFailed) {
            $this->markUnread('plans', $unread);

            return self::only($words, $guids);
        }
        foreach ($resellers as $i => $reseller) {
            if ($i >= self::RESELLER_RETRY) {
                // Not every reseller was asked: an unanswered plan may be another's.
                $this->markUnread('plans', $unread);
                break;
            }
            $missed = $this->eachResult($unread, static fn (array $chunk): string => '<service-plan><get><filter>' . self::guidFilter($chunk) . '</filter><owner-id>' . (int) $reseller['id'] . '</owner-id></get></service-plan>', '//service-plan/get/result', static function (SimpleXMLElement $result) use (&$words, $reseller): void {
                $name = trim((string) $result->name);
                $guid = strtolower(trim((string) $result->guid));
                if ($name !== '' && !isset($words[$guid])) {
                    $words[$guid] = sprintf('%s (reseller %s)', $name, $reseller['login']);
                }
            });
            // A plan this reseller could not be asked about may be its own.
            $this->markUnread('plans', $missed);
            $unread = array_values(array_filter($unanswered(), fn (string $guid): bool => !isset($this->unread['plans'][$guid])));
            if ($unread === []) {
                break;
            }
        }

        return self::only($words, $guids);
    }

    /**
     * @param list<string> $guids
     * @return array<string, array{type: string, login: string, reseller: ?string}>
     */
    private function clients(array $guids): array
    {
        $resellers = $this->resellers();
        $byGuid = [];
        $byId = [];
        $byLogin = [];
        foreach ($resellers as $reseller) {
            if ($reseller['guid'] !== '') {
                $byGuid[$reseller['guid']] = $reseller;
            }
            if ($reseller['id'] !== '') {
                $byId[$reseller['id']] = $reseller;
            }
            if ($reseller['login'] !== '') {
                $byLogin[$reseller['login']] = $reseller;
            }
        }
        $out = [];
        $customers = [];
        foreach ($guids as $guid) {
            if (isset($byGuid[$guid]) && $byGuid[$guid]['login'] !== '') {
                $out[$guid] = ['type' => 'reseller', 'login' => $byGuid[$guid]['login'], 'reseller' => null];
            } else {
                $customers[] = $guid;
            }
        }
        $failed = $this->eachResult($customers, static fn (array $chunk): string => '<customer><get><filter>' . self::guidFilter($chunk) . '</filter><dataset><gen_info/></dataset></get></customer>', '//customer/get/result', static function (SimpleXMLElement $result) use (&$out, $byId, $byLogin, $byGuid): void {
            $gen = $result->data->gen_info;
            $guid = strtolower(trim((string) ($gen->guid ?? '')));
            $login = trim((string) ($gen->login ?? ''));
            if ($guid === '' || $login === '') {
                return;
            }
            $reseller = $byId[trim((string) ($gen->{'owner-id'} ?? ''))]
                ?? $byLogin[trim((string) ($gen->{'owner-login'} ?? ''))]
                ?? $byGuid[strtolower(trim((string) ($gen->{'vendor-guid'} ?? '')))]
                ?? null;
            $out[$guid] = ['type' => 'customer', 'login' => $login, 'reseller' => $reseller === null ? null : $reseller['login']];
        });
        $this->markUnread('clients', $failed);
        if ($this->resellersFailed) {
            // Without the reseller list, an account no customer read names may be a reseller.
            $this->markUnread('clients', array_values(array_filter($customers, static fn (string $guid): bool => !isset($out[$guid]))));
        }

        return self::only($out, $guids);
    }

    /**
     * @param list<string> $guids
     * @return array<string, string>
     */
    private function subscriptions(array $guids): array
    {
        $words = [];
        $failed = $this->eachResult($guids, static fn (array $chunk): string => '<webspace><get><filter>' . self::guidFilter($chunk) . '</filter><dataset><gen_info/></dataset></get></webspace>', '//webspace/get/result', static function (SimpleXMLElement $result) use (&$words): void {
            $gen = $result->data->gen_info;
            $name = trim((string) ($gen->name ?? ''));
            $guid = strtolower(trim((string) ($gen->guid ?? '')));
            if ($name !== '' && $guid !== '') {
                $words[$guid] = $name;
            }
        });
        $this->markUnread('subscriptions', $failed);

        return self::only($words, $guids);
    }

    /**
     * Every reseller (the administrator's list read), once per read(); none
     * when the list cannot be read (resellersFailed: a plan or account
     * that may be a reseller's is then unread).
     *
     * @return list<array{id: string, login: string, guid: string}>
     */
    private function resellers(): array
    {
        if ($this->resellers !== null) {
            return $this->resellers;
        }
        $this->resellers = [];
        try {
            $results = $this->call('<reseller><get><filter><all/></filter><dataset><gen-info/></dataset></get></reseller>')->xpath('//reseller/get/result') ?: [];
        } catch (Throwable $e) {
            $this->resellersFailed = true;

            return $this->resellers;
        }
        foreach ($results as $result) {
            $id = trim((string) $result->id);
            if ((string) $result->status !== 'ok' || preg_match('/^[1-9][0-9]{0,9}$/D', $id) !== 1) {
                continue;
            }
            $gen = $result->data->{'gen-info'};
            $this->resellers[] = ['id' => $id, 'login' => trim((string) ($gen->login ?? '')), 'guid' => strtolower(trim((string) ($gen->guid ?? '')))];
        }

        return $this->resellers;
    }

    /**
     * Runs one request per CHUNK GUIDs and hands each ok result to $each;
     * a request that fails is passed over, and its GUIDs are returned.
     *
     * @param list<string>                      $guids
     * @param callable(list<string>): string     $request
     * @param callable(SimpleXMLElement): void   $each
     * @return list<string> the GUIDs of the requests that failed
     */
    private function eachResult(array $guids, callable $request, string $path, callable $each): array
    {
        $failed = [];
        foreach (array_chunk($guids, PleskSource::CHUNK) as $chunk) {
            try {
                $results = $this->call($request($chunk))->xpath($path) ?: [];
            } catch (Throwable $e) {
                array_push($failed, ...$chunk);
                continue;
            }
            foreach ($results as $result) {
                if ((string) $result->status === 'ok') {
                    $each($result);
                }
            }
        }

        return $failed;
    }

    /** @param list<string> $guids */
    private function markUnread(string $kind, array $guids): void
    {
        foreach ($guids as $guid) {
            $this->unread[$kind][$guid] = true;
        }
    }

    /** @param list<string> $guids */
    private static function guidFilter(array $guids): string
    {
        return implode('', array_map(static fn (string $g): string => '<guid>' . htmlspecialchars($g, ENT_XML1) . '</guid>', $guids));
    }

    /**
     * Only the GUIDs asked, in the order asked, so an answer never names
     * one no job holds.
     *
     * @template T
     * @param array<string, T> $words
     * @param list<string>     $guids
     * @return array<string, T>
     */
    private static function only(array $words, array $guids): array
    {
        $out = [];
        foreach ($guids as $guid) {
            if (array_key_exists($guid, $words)) {
                $out[$guid] = $words[$guid];
            }
        }

        return $out;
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
