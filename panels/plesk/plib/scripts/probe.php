<?php

declare(strict_types=1);

/**
 * Tests the connection to a destination the way restic will use it: an
 * sftp session with the extension's key and only the pinned host key,
 * which asks for the current directory and changes nothing
 * (ConnectionTest).
 *
 *     plesk bin extension --exec relical probe.php [<destination id>]
 *
 * Without a destination id it tests the 0.3.0 destination of the saved
 * settings, pinned in /etc/relical/ssh/known_hosts. With one, it tests that
 * destination record with its own known_hosts.<id> and keeps the outcome as
 * the record's last test. sftp runs from an argv array (no shell) and is
 * killed after 20 seconds.
 *
 * Prints {"ok": true|false, "message": "..."}, or {"error": ...} when the
 * probe could not be run at all.
 */

use Noiz\Relical\Command;
use Noiz\Relical\ConnectionTest;
use Noiz\Relical\Destination;
use Noiz\Relical\DestinationRecord;
use Noiz\Relical\DestinationStore;
use Noiz\Relical\Installer;
use Noiz\Relical\LocalProbe;
use Noiz\Relical\Paths;
use Noiz\Relical\Process;
use Noiz\Relical\ScriptIO;
use Noiz\Relical\Settings;

// Plesk SDK and module context: see the note in cli.php.
if (class_exists('pm_Loader')) {
    pm_Loader::registerAutoload();
}
if (class_exists('pm_Context')) {
    pm_Context::init('relical');
}

require_once __DIR__ . '/../library/autoload.php';

try {
    $args = Command::scriptArgs('probe.php', array_slice($argv, 1));
} catch (InvalidArgumentException $e) {
    ScriptIO::fail('refused: ' . $e->getMessage(), 2);
}
ScriptIO::requireRoot('probe.php');

try {
    $id = $args[0] ?? null;
    $store = $id === null ? null : DestinationStore::fromPlesk();
    $destination = $store === null
        ? Destination::fromInput(Settings::fromPlesk()->configInput())
        : $store->destination($id);
    $sftp = is_file($destination->knownHosts) && is_file(Paths::SSH_KEY) ? Installer::findTool(new LocalProbe(), Paths::SFTP) : '';
    $result = ConnectionTest::run($destination, $sftp, Paths::SSH_KEY, [Process::class, 'capture']);
    if ($store !== null) {
        $store->recordTest($id, 'root', DestinationRecord::test($store->now(), $result['ok'], $result['message']));
    }
    ScriptIO::ok($result);
} catch (Throwable $e) {
    ScriptIO::fail('probe: ' . $e->getMessage());
}
