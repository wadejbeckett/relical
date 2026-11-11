<?php

declare(strict_types=1);

/**
 * Reads and pins a destination's SSH host key.
 *
 *     plesk bin extension --exec relical hostkey.php scan [<destination id>]
 *     plesk bin extension --exec relical hostkey.php trust SHA256:<fingerprint> [<destination id>]
 *
 * Without a destination id it works on the 0.3.0 destination: the host and
 * port come from the saved settings and the key is pinned in
 * /etc/relical/ssh/known_hosts, exactly as 0.3.0. With one, they come from
 * that destination record, and `trust` pins the key in the record's own
 * /etc/relical/ssh/known_hosts.<id> only after a connection test with it
 * passed, under the destinations lock, with a `destination-pin` audit
 * line; no other file is touched. Never from the arguments. `scan` runs
 * `ssh-keyscan -p <port> -t ed25519 <host>` (argv, no shell, killed after
 * 15 seconds) and prints the key's fingerprint. `trust` scans again and
 * writes the file (0600, atomically) only if the key the host offers now
 * has the fingerprint the administrator confirmed; otherwise nothing is
 * written. The work is DestinationCheck::hostkey().
 *
 * Prints {"host", "port", "fingerprint", "pinned"} for scan,
 * {"ok": true, "fingerprint"} for trust, or {"error": ...}.
 */

use Noiz\Relical\Command;
use Noiz\Relical\DestinationCheck;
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
    $args = Command::scriptArgs('hostkey.php', array_slice($argv, 1));
} catch (InvalidArgumentException $e) {
    ScriptIO::fail('refused: ' . $e->getMessage(), 2);
}
ScriptIO::requireRoot('hostkey.php');

try {
    ScriptIO::ok(DestinationCheck::fromPlesk()->hostkey($args));
} catch (Throwable $e) {
    ScriptIO::fail('hostkey: ' . $e->getMessage());
}
