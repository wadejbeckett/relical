<?php

declare(strict_types=1);

/**
 * Run as `plesk bin extension --exec relicalfacts reads.php <read> <arg>...`,
 * from the command line as the inventory runs. Makes one of the reads
 * the inventory could use and prints what it gave as one JSON object;
 * inventory-reads.sh counts the lines each read adds to panel.log.
 *
 * Reads:
 *   domains                  pm_Domain::getAllDomains(true) with getId(),
 *                            getName(), hasHosting(), getGuid() and, with
 *                            hosting, getSysUserLogin() and getHomePath()
 *   domain-plan-items <name> pm_Domain::getByName(name)->getPlanItems()
 *   plan-plan-items <id>     (new pm_Plan(id))->getPlanItems()
 *   client-id <id>           pm_Client::getByClientId(id)
 *   client-login <login>     pm_Client::getByLogin(login)
 *   rpc <name> <file>        pm_ApiRpc::getService()->call(<file>); the
 *                            request and the response are kept as
 *                            <dir of file>/<name>-{request,response}.xml,
 *                            and the answer names the call's own seconds
 *   psa-permission <name>    the effective value of the permission <name>
 *                            for every subscription, in one query of the
 *                            psa database through pm_Bootstrap's adapter;
 *                            the answer names the rows and the query's own
 *                            seconds
 */

pm_Context::init('relicalfacts');

$args = array_slice($argv, 1);
$read = (string) array_shift($args);
$out = [];
switch ($read) {
    case 'domains':
        foreach (pm_Domain::getAllDomains(true) as $d) {
            $hosting = (bool) $d->hasHosting();
            $out[] = [
                'id' => (string) $d->getId(),
                'name' => (string) $d->getName(),
                'guid' => (string) $d->getGuid(),
                'hosting' => $hosting,
                'sys_user' => $hosting ? (string) $d->getSysUserLogin() : '',
                'home' => $hosting ? (string) $d->getHomePath() : '',
            ];
        }
        break;
    case 'domain-plan-items':
        $out = array_values(array_map('strval', (array) pm_Domain::getByName((string) $args[0])->getPlanItems()));
        break;
    case 'plan-plan-items':
        $out = array_values(array_map('strval', (array) (new pm_Plan((int) $args[0]))->getPlanItems()));
        break;
    case 'client-id':
    case 'client-login':
        $c = $read === 'client-id' ? pm_Client::getByClientId((int) $args[0]) : pm_Client::getByLogin((string) $args[0]);
        $out = [
            'id' => (string) $c->getId(),
            'login' => (string) $c->getLogin(),
            'admin' => (bool) $c->isAdmin(),
            'reseller' => (bool) $c->isReseller(),
            'client' => (bool) $c->isClient(),
        ];
        break;
    case 'rpc':
        [$name, $file] = $args;
        $request = (string) file_get_contents($file);
        $t = hrtime(true);
        $response = pm_ApiRpc::getService()->call($request);
        $seconds = (hrtime(true) - $t) / 1e9;
        $dir = dirname($file);
        file_put_contents($dir . '/' . $name . '-request.xml', '<?xml version="1.0" encoding="UTF-8"?>' . "\n" . '<packet>' . trim($request) . '</packet>' . "\n");
        file_put_contents($dir . '/' . $name . '-response.xml', $response->asXML());
        $out = ['written' => $name, 'seconds' => sprintf('%.4f', $seconds)];
        break;
    case 'psa-permission':
        $sql = 'SELECT d.name, s.id AS subscription_id, p.value FROM domains d'
            . " JOIN Subscriptions s ON s.object_type='domain' AND s.object_id=d.id"
            . " JOIN SubscriptionProperties sp ON sp.subscription_id=s.id AND sp.name='permissionsId'"
            . ' JOIN Permissions p ON p.id=sp.value AND p.permission=?';
        $t = hrtime(true);
        $rows = pm_Bootstrap::getDbAdapter()->fetchAll($sql, [(string) $args[0]]);
        $seconds = (hrtime(true) - $t) / 1e9;
        $out = [
            'rows' => array_map(static fn (array $r): array => array_map('strval', $r), $rows),
            'seconds' => sprintf('%.4f', $seconds),
        ];
        break;
    default:
        fwrite(STDERR, "unknown read $read\n");
        exit(2);
}
echo json_encode($out, JSON_UNESCAPED_SLASHES), "\n";
