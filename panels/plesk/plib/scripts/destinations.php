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
 * offers now: {"host", "port", "fingerprint", "pinned"}. `test` tests the
 * values as typed and stores nothing: {"ok", "message"}. `add` and `set`
 * run the same test and store the record and its own known_hosts file only
 * when it passes (DestinationSave): {"ok": true, "message", "record"}, or
 * {"ok": false, "message"} with nothing stored. Exit 2 when the arguments
 * or the change are refused, 1 when the work failed.
 */

use Noiz\Relical\Command;
use Noiz\Relical\ConnectionTest;
use Noiz\Relical\Destination;
use Noiz\Relical\DestinationRecord;
use Noiz\Relical\DestinationSave;
use Noiz\Relical\DestinationStore;
use Noiz\Relical\Installer;
use Noiz\Relical\KnownHosts;
use Noiz\Relical\LocalProbe;
use Noiz\Relical\Overview;
use Noiz\Relical\Paths;
use Noiz\Relical\Process;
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

const RELICAL_KEYSCAN_TIMEOUT = 15;

try {
    $store = DestinationStore::fromPlesk();
    $save = new DestinationSave(
        $store,
        static function (Destination $destination): string {
            $keyscan = Installer::findTool(new LocalProbe(), Paths::SSH_KEYSCAN);
            $result = Process::capture($destination->keyscanArgv($keyscan, 10), RELICAL_KEYSCAN_TIMEOUT);
            if ($result['timed_out']) {
                throw new RuntimeException(sprintf('%s did not answer within %d seconds', $destination->knownHostsName(), RELICAL_KEYSCAN_TIMEOUT));
            }

            return $result['stdout'];
        },
        static function (Destination $destination): array {
            $sftp = is_file(Paths::SSH_KEY) ? Installer::findTool(new LocalProbe(), Paths::SFTP) : '';

            return ConnectionTest::run($destination, $sftp, Paths::SSH_KEY, [Process::class, 'capture']);
        }
    );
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
        case 'add':
            ScriptIO::ok($save->add($args[1], DestinationRecord::savePayload($args[2], false)));
            // no break: ok() exits
        default: // set, the last of Command::DESTINATION_OPERATIONS
            ScriptIO::ok($save->set($args[1], $args[2], DestinationRecord::savePayload($args[3], true)));
    }
} catch (InvalidArgumentException $e) {
    ScriptIO::fail('refused: ' . $e->getMessage(), 2);
} catch (Throwable $e) {
    ScriptIO::fail('destinations: ' . $e->getMessage());
}
