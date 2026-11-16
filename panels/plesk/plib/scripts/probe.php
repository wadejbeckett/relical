<?php

declare(strict_types=1);

/**
 * Tests the connection to a destination the way restic will use it.
 *
 *     plesk bin extension --exec relical probe.php [<destination id>]
 *
 * Without a destination id it tests the 0.3.0 destination of the saved
 * settings, pinned in /etc/relical/ssh/known_hosts, as 0.3.0 did: an sftp
 * session with the extension's key and only the pinned host key, which
 * asks for the current directory, lists the backup path and changes
 * nothing (ConnectionTest). With one, it runs the write test of that
 * destination record (DestinationWriteTest: one file of its own written,
 * read back, compared and removed; an SFTP server with its own
 * known_hosts.<id>, a folder on this server on its path) and keeps the
 * outcome as the record's last test. sftp runs from an argv array (no
 * shell) and each session is killed after 20 seconds.
 *
 * Prints {"ok": true|false, "message": "..."}, or {"error": ...} when the
 * probe could not be run at all.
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
    $args = Command::scriptArgs('probe.php', array_slice($argv, 1));
} catch (InvalidArgumentException $e) {
    ScriptIO::fail('refused: ' . $e->getMessage(), 2);
}
ScriptIO::requireRoot('probe.php');

try {
    ScriptIO::ok(DestinationCheck::fromPlesk()->probe($args));
} catch (Throwable $e) {
    ScriptIO::fail('probe: ' . $e->getMessage());
}
