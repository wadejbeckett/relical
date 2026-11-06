<?php

declare(strict_types=1);

/**
 * What the restore screens check before starting a restore:
 *
 *     plesk bin extension --exec relical restore-running.php <subscription>
 *
 * Prints {"running": bool, "server_busy": bool, "restored_folders": int,
 * "recent_restores": int, "recent_archive_restores": int} or
 * {"error": ...}: whether a restore of the subscription runs, whether every
 * restore slot of the server is taken (both read from /proc/locks, so
 * asking takes no lock; restore-run.php's own locks are what refuse), and
 * how many `restored-*` copies the home directory holds (the core keeps
 * homes at /var/www/vhosts/<subscription>), and how many files or database
 * restores and how many restores from the email archive customers started
 * in the last 24 hours (RestoreRecord's two counters).
 */

use Noiz\Relical\Command;
use Noiz\Relical\Paths;
use Noiz\Relical\RestoreRecord;
use Noiz\Relical\RestoreStore;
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
    $args = Command::scriptArgs('restore-running.php', array_slice($argv, 1));
} catch (InvalidArgumentException $e) {
    ScriptIO::fail('refused: ' . $e->getMessage(), 2);
}
ScriptIO::requireRoot('restore-running.php');

try {
    $store = RestoreStore::fromPlesk();
    $records = $store->records();
    ScriptIO::ok([
        'running' => $store->isRunning($args[0]),
        'server_busy' => $store->serverBusy(),
        'restored_folders' => RestoreStore::restoredFolders(Paths::FILES_ROOT . '/' . $args[0]),
        'recent_restores' => RestoreRecord::recentCustomerRestores($records, $args[0], time()),
        'recent_archive_restores' => RestoreRecord::recentArchiveRestores($records, $args[0], time()),
    ]);
} catch (Throwable $e) {
    ScriptIO::fail('restore-running: ' . $e->getMessage());
}
