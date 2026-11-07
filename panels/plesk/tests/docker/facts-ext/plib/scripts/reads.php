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
 *                            <dir of file>/<name>-{request,response}.xml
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
        $response = pm_ApiRpc::getService()->call($request);
        $dir = dirname($file);
        file_put_contents($dir . '/' . $name . '-request.xml', '<?xml version="1.0" encoding="UTF-8"?>' . "\n" . '<packet>' . trim($request) . '</packet>' . "\n");
        file_put_contents($dir . '/' . $name . '-response.xml', $response->asXML());
        $out = ['written' => $name];
        break;
    default:
        fwrite(STDERR, "unknown read $read\n");
        exit(2);
}
echo json_encode($out, JSON_UNESCAPED_SLASHES), "\n";
