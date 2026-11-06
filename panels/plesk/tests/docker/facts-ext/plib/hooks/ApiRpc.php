<?php

declare(strict_types=1);

/**
 * The ApiRpc hook plesk-facts.sh calls through
 * /enterprise/control/agent.php to observe, on real Plesk:
 *   - what array Plesk hands to call() for a request
 *     <extension><call><relicalfacts><OP>...</OP></relicalfacts></call></extension>;
 *   - who pm_Session::getClient() is inside such a call, for each way of
 *     authenticating;
 *   - how Plesk turns a nested array, and a JSON string, into XML;
 *   - how a pm_Exception thrown by the hook reaches the caller.
 *
 * Operations:
 *   echo   the package version (plesk-facts.sh builds 1.0.1 from 1.0.0 by
 *          replacing the version string, so an upgrade shows whether Plesk
 *          runs the new hook code), the request's array (also as JSON)
 *          and the caller, as a nested array
 *   json   the same, but as one JSON string in a "json" element
 *   admin  throws pm_Exception('Permission denied', 1006) unless the caller
 *          is an administrator (the check plan 7b.1 relies on)
 */
class Modules_Relicalfacts_ApiRpc extends pm_Hook_ApiRpc
{
    public function call($params)
    {
        $params = is_array($params) ? $params : [];
        $op = (string) array_key_first($params);
        $caller = self::caller();
        switch ($op) {
            case 'echo':
                return ['echo' => [
                    'package' => '1.0.0',
                    'given' => $params[$op],
                    'given_json' => json_encode($params, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
                    'caller' => $caller,
                    'nested' => ['list' => ['first', 'second'], 'map' => ['a' => '1', 'b' => ['c' => 'deep']], 'flag' => true, 'none' => null, 'number' => 7],
                ]];
            case 'json':
                return ['json' => ['json' => json_encode([
                    'ok' => true,
                    'given' => $params,
                    'caller' => $caller,
                    'nested' => ['list' => ['first', 'second'], 'map' => ['a' => '1']],
                    'text' => "a<b & \"c\" 'd' Ü \u{2028}",
                ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)]];
            case 'admin':
                if (!isset($caller['is_admin']) || $caller['is_admin'] !== true) {
                    throw new pm_Exception('Permission denied', 1006);
                }
                return ['admin' => ['allowed' => 'yes', 'login' => $caller['login']]];
            default:
                throw new pm_Exception('unknown operation: ' . $op, 1014);
        }
    }

    /**
     * The caller as pm_Session reports it inside the call; a failure is
     * recorded as the exception's class and message, since whether the
     * session exists inside an ApiRpc call is one of the facts.
     *
     * @return array<string, mixed>
     */
    private static function caller(): array
    {
        try {
            $client = pm_Session::getClient();
            return [
                'login' => (string) $client->getLogin(),
                'id' => (string) $client->getId(),
                'is_admin' => (bool) $client->isAdmin(),
                'is_reseller' => (bool) $client->isReseller(),
                'is_client' => (bool) $client->isClient(),
            ];
        } catch (Throwable $e) {
            return ['error' => get_class($e) . ': ' . $e->getMessage()];
        }
    }
}
