<?php

declare(strict_types=1);

/**
 * Run as `plesk bin extension --exec relicalfacts facts.php <domain>... -- <client id>...`.
 * Prints one JSON object: for each domain name, what pm_Domain reports
 * (id, GUID, the webspace id, hosting, plan items), and for each
 * client id, what pm_Client::getByClientId() reports. plesk-facts.sh
 * compares these with what API-RPC returns for the same objects.
 */

pm_Context::init('relicalfacts');

$args = array_slice($argv, 1);
$split = array_search('--', $args, true);
$domains = $split === false ? $args : array_slice($args, 0, $split);
$clients = $split === false ? [] : array_slice($args, $split + 1);

$out = ['domains' => [], 'clients' => []];
foreach ($domains as $name) {
    try {
        $d = pm_Domain::getByName($name);
        $out['domains'][$name] = [
            'id' => (string) $d->getId(),
            'guid' => (string) $d->getGuid(),
            'webspace_id' => (string) $d->getProperty('webspace_id'),
            'has_hosting' => (bool) $d->hasHosting(),
            'plan_items' => array_values(array_map('strval', (array) $d->getPlanItems())),
        ];
    } catch (Throwable $e) {
        $out['domains'][$name] = ['error' => get_class($e) . ': ' . $e->getMessage()];
    }
}
foreach ($clients as $id) {
    try {
        $c = pm_Client::getByClientId((int) $id);
        $out['clients'][$id] = [
            'login' => (string) $c->getLogin(),
            'is_admin' => (bool) $c->isAdmin(),
            'is_reseller' => (bool) $c->isReseller(),
            'is_client' => (bool) $c->isClient(),
        ];
    } catch (Throwable $e) {
        $out['clients'][$id] = ['error' => get_class($e) . ': ' . $e->getMessage()];
    }
}
echo json_encode($out, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), "\n";
