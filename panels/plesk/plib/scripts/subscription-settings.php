<?php

declare(strict_types=1);

/**
 * Reads and writes the email archiving settings of one subscription or one
 * domain (design 4.6), as root, for the screens:
 *
 *     relical-root subscription-settings.php get <subscription id>
 *     relical-root subscription-settings.php set-admin <subscription id> <login> <json>
 *     relical-root subscription-settings.php set-client <subscription id> <login> <json>
 *     relical-root subscription-settings.php get-domain <domain GUID>
 *     relical-root subscription-settings.php set-admin-domain <domain GUID> <login> <json>
 *     relical-root subscription-settings.php set-client-domain <domain GUID> <login> <json>
 *
 * <login> is the panel login acting; <json> is the section the page sends,
 * with the `rev` it was built from (SubscriptionSettings::adminPayload(),
 * clientPayload(), DomainSettings::adminPayload(), clientPayload()). Every
 * argument is ASCII by its pattern: this script takes no free text and does
 * not decode RootArgs (Command::settingsArgs()).
 *
 * Prints {"exists": bool, "settings": {...}, "effective": {...}} (what is
 * in force, EffectiveSettings::subscription()) or {"exists": bool,
 * "record": {...}} for a read, and {"ok": true, "settings"|"record": {...}}
 * with the file as written for a write (SettingsStore checks, as root,
 * that the subscription or domain is live and that the login may change
 * it, and audits the write). Exit 2 when the arguments or the change are
 * refused, 1 when the work failed.
 */

use Noiz\Relical\Command;
use Noiz\Relical\DomainSettings;
use Noiz\Relical\ScriptIO;
use Noiz\Relical\SettingsStore;
use Noiz\Relical\SubscriptionSettings;

// Plesk SDK and module context: see the note in cli.php.
if (class_exists('pm_Loader')) {
    pm_Loader::registerAutoload();
}
if (class_exists('pm_Context')) {
    pm_Context::init('relical');
}

require_once __DIR__ . '/../library/autoload.php';

try {
    $args = Command::scriptArgs('subscription-settings.php', array_slice($argv, 1));
} catch (InvalidArgumentException $e) {
    ScriptIO::fail('refused: ' . $e->getMessage(), 2);
}
ScriptIO::requireRoot('subscription-settings.php');

try {
    $store = SettingsStore::fromPlesk();
    [$op, $key] = $args;
    switch ($op) {
        case 'get':
            ScriptIO::ok($store->subscription($key));
            // no break: ok() exits
        case 'get-domain':
            ScriptIO::ok($store->domain($key));
            // no break: ok() exits
        case 'set-admin':
            ScriptIO::ok(['ok' => true, 'settings' => $store->setAdmin($key, $args[2], SubscriptionSettings::adminPayload($args[3]))]);
            // no break: ok() exits
        case 'set-client':
            ScriptIO::ok(['ok' => true, 'settings' => $store->setClient($key, $args[2], SubscriptionSettings::clientPayload($args[3]))]);
            // no break: ok() exits
        case 'set-admin-domain':
            ScriptIO::ok(['ok' => true, 'record' => $store->setAdminDomain($key, $args[2], DomainSettings::adminPayload($args[3]))]);
            // no break: ok() exits
        default: // set-client-domain, the last of Command::SETTINGS_OPERATIONS
            ScriptIO::ok(['ok' => true, 'record' => $store->setClientDomain($key, $args[2], DomainSettings::clientPayload($args[3]))]);
    }
} catch (InvalidArgumentException $e) {
    ScriptIO::fail('refused: ' . $e->getMessage(), 2);
} catch (Throwable $e) {
    ScriptIO::fail('subscription-settings: ' . $e->getMessage());
}
