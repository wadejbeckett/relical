<?php

declare(strict_types=1);

/**
 * Reads, checks, tests and saves the destination records (DestinationStore)
 * as root, for the Destinations tab and its pages:
 *
 *     relical-root destinations.php list
 *     relical-root destinations.php get <destination id>
 *     relical-root destinations.php scan <json>
 *     relical-root destinations.php test <json>
 *     relical-root destinations.php test-saved <destination id> <login>
 *     relical-root destinations.php add <login> <json>
 *     relical-root destinations.php set <destination id> <login> <json>
 *
 * <login> is the panel login acting; <json> is what the page sends
 * (DestinationRecord::scanPayload(), testPayload(), savePayload()). Every
 * argument is ASCII by its pattern: this script takes no free text and does
 * not decode RootArgs (Command::destinationsArgs()).
 *
 * `list` prints {"destinations": [record...], "public_key": {"key",
 * "error"}}; `get` prints {"record", "host_key": the pinned key's
 * fingerprint or null, "public_key"}. `scan` reads the host key the host
 * offers now: {"ok": true, "host", "port", "fingerprint", "pinned",
 * "trusted"}, where `trusted` is "same" when the payload's id names a
 * saved SFTP record at that host and port with exactly that key pinned,
 * "other" when it has another key pinned there, and "none" otherwise; or
 * {"ok": false, "message"} when the host gave no key in time. A payload
 * without "type" is an SFTP one; "type" "folder" names a folder on this
 * server.
 * `test` runs the write test of rule 30 (DestinationWriteTest) on the
 * values as typed: one file of its own, under a name nobody has, written,
 * read back, compared and removed, the folder made when it is missing,
 * and nothing else in the folder listed, changed or removed; it stores no
 * record: {"ok", "message"}. `test-saved` runs the same test on the saved
 * destination (an SFTP server with its own known_hosts file, a folder on
 * this server on its path) and keeps the outcome as its last test, audited
 * with <login>: {"ok", "message"}. `add` and `set` run the same test and
 * store the record (and an SFTP server's own known_hosts file) only when
 * it passes (DestinationSave), then write the configuration again
 * (ConfigFiles::writeSaved()): {"ok": true, "message", "record"}, or
 * {"ok": false, "message"} with nothing stored. Exit 2 when the arguments
 * or the change are refused, 1 when the work failed, including a
 * configuration that could not be written after the record was stored.
 */

use Noiz\Relical\Command;
use Noiz\Relical\ConfigFiles;
use Noiz\Relical\DestinationRecord;
use Noiz\Relical\DestinationSave;
use Noiz\Relical\DestinationStore;
use Noiz\Relical\KnownHosts;
use Noiz\Relical\Overview;
use Noiz\Relical\Paths;
use Noiz\Relical\ScriptIO;

// Plesk SDK and module context: see the note in cli.php.
if (class_exists('pm_Loader')) {
    pm_Loader::registerAutoload();
}
if (class_exists('pm_Context')) {
    pm_Context::init('relical');
}

require_once __DIR__ . '/../library/autoload.php';

try {
    $args = Command::scriptArgs('destinations.php', array_slice($argv, 1));
} catch (InvalidArgumentException $e) {
    ScriptIO::fail('refused: ' . $e->getMessage(), 2);
}
ScriptIO::requireRoot('destinations.php');

try {
    $store = DestinationStore::fromPlesk();
    $save = DestinationSave::fromPlesk($store);
    $op = $args[0];
    switch ($op) {
        case 'list':
            ScriptIO::ok(['destinations' => $store->all(), 'public_key' => Overview::publicKey(Paths::SSH_KEY . '.pub')]);
            // no break: ok() exits
        case 'get':
            ScriptIO::ok([
                'record' => $store->require($args[1]),
                'host_key' => KnownHosts::fingerprint($store->pinnedLine($args[1])),
                'public_key' => Overview::publicKey(Paths::SSH_KEY . '.pub'),
            ]);
            // no break: ok() exits
        case 'scan':
            ScriptIO::ok($save->scan(DestinationRecord::scanPayload($args[1])));
            // no break: ok() exits
        case 'test':
            ScriptIO::ok($save->test(DestinationRecord::testPayload($args[1])));
            // no break: ok() exits
        case 'test-saved':
            ScriptIO::ok($save->testSaved($args[1], $args[2]));
            // no break: ok() exits
        case 'add':
            $out = $save->add($args[1], DestinationRecord::savePayload($args[2], false));
            break;
        default: // set, the last of Command::DESTINATION_OPERATIONS
            $out = $save->set($args[1], $args[2], DestinationRecord::savePayload($args[3], true));
    }
} catch (InvalidArgumentException $e) {
    ScriptIO::fail('refused: ' . $e->getMessage(), 2);
} catch (Throwable $e) {
    ScriptIO::fail('destinations: ' . $e->getMessage());
}

// The configuration follows the saved record, so the core writes where
// the screens say. A stored set() still holds the locks of the jobs that
// name the destination, so no run of them starts before the
// configuration is written.
[$code, $answer] = ConfigFiles::afterSave('destinations', 'destination', $out, [ConfigFiles::class, 'writeSaved']);
$save->release();
if ($code !== 0) {
    ScriptIO::fail($answer['error'], $code);
}
ScriptIO::ok($answer);
