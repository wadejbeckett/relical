<?php

declare(strict_types=1);

/**
 * The control interface a billing system calls (contract 7b):
 *
 *     POST https://<panel>:8443/enterprise/control/agent.php
 *     <packet><extension><call><relical><OPERATION>fields</OPERATION></relical></call></extension></packet>
 *
 * with Plesk's own authentication (an administrator's login and password,
 * or a secret key bound to the caller's address). Plesk passes customers'
 * calls too (F38), so the caller is checked here and again as root, and
 * anyone who is not an administrator gets Plesk's error 1006. Everything
 * else is ApiHook's and, as root, ApiOps's: this hook runs as the panel
 * user and reads or writes nothing itself.
 */

use Noiz\Relical\ApiDenied;
use Noiz\Relical\ApiHook;

require_once __DIR__ . '/../library/autoload.php';

class Modules_Relical_ApiRpc extends pm_Hook_ApiRpc
{
    public function call($params)
    {
        try {
            $client = pm_Session::getClient();
            $isAdmin = (bool) $client->isAdmin();
            $login = (string) $client->getLogin();
        } catch (Throwable $e) {
            [$isAdmin, $login] = [false, ''];
        }
        $address = isset($_SERVER['REMOTE_ADDR']) && is_string($_SERVER['REMOTE_ADDR']) ? $_SERVER['REMOTE_ADDR'] : '';

        try {
            return ApiHook::fromPlesk()->call($params, $isAdmin, $login, $address);
        } catch (ApiDenied $e) {
            throw new pm_Exception('Permission denied', 1006);
        }
    }
}
