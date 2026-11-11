<?php

declare(strict_types=1);

/**
 * Says whether a relical run (timer, "Back up now" or a job's Run now)
 * holds the run lock /var/lib/relical/relical.lock, and which backup jobs'
 * runs hold their own lock /var/lib/relical/locks/job-<id>.lock, so the
 * screens can say so instead of starting a run that would stop at once:
 *
 *     plesk bin extension --exec relical running.php
 *
 * It reads /proc/locks and takes no lock itself, so asking never stops a
 * run that is just starting.
 *
 * Takes no arguments. Prints {"running": bool} (relical.lock), with
 * "jobs": [job id, ...] added only while a job's lock is held
 * (RunLocks::read), or {"error": ...}.
 */

use Noiz\Relical\Command;
use Noiz\Relical\Paths;
use Noiz\Relical\RunLocks;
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
    Command::scriptArgs('running.php', array_slice($argv, 1));
} catch (InvalidArgumentException $e) {
    ScriptIO::fail('refused: ' . $e->getMessage(), 2);
}
ScriptIO::requireRoot('running.php');

try {
    ScriptIO::ok(RunLocks::read(Paths::LOCK, Paths::LOCKS_DIR, [RunLocks::class, 'procLocks']));
} catch (Throwable $e) {
    ScriptIO::fail('running: ' . $e->getMessage());
}
