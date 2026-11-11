<?php

declare(strict_types=1);

/**
 * Reads and saves the backup job records (BackupJobStore) as root, for the
 * Jobs tab, Add job and the job page:
 *
 *     relical-root jobs.php list
 *     relical-root jobs.php get <job id>
 *     relical-root jobs.php add <login> <json>
 *     relical-root jobs.php set <job id> <login> <json>
 *
 * <login> is the panel login acting; <json> is what the page sends
 * (BackupJobRules::addPayload(): name, sources, leave_out_logs,
 * destination and the Keep table; setPayload(): rev and name). Every
 * argument is ASCII by its pattern: this script takes no free text and
 * does not decode RootArgs (Command::jobsArgs()).
 *
 * What it does and answers is JobsScript::run():
 * `list` prints {"jobs": [record...]}; `get` prints {"record"}. `add` and
 * `set` store the job and then write the configuration again
 * (ConfigFiles::writeSaved()), so the core runs the job as saved:
 * {"ok": true, "message": "Job (name) saved", "record"}. A job refused at
 * Save (GENERIC-JOB 2.6) prints {"ok": false, "message", "errors": {field:
 * message}} and stores nothing. Exit 2 when the arguments or the change
 * are refused otherwise (a second job: "This version runs one job.", a
 * stale revision), 1 when the work failed, including a configuration that
 * could not be written after the job was stored.
 */

use Noiz\Relical\BackupJobStore;
use Noiz\Relical\Command;
use Noiz\Relical\ConfigFiles;
use Noiz\Relical\DestinationStore;
use Noiz\Relical\JobsScript;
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
    $args = Command::scriptArgs('jobs.php', array_slice($argv, 1));
} catch (InvalidArgumentException $e) {
    ScriptIO::fail('refused: ' . $e->getMessage(), 2);
}
ScriptIO::requireRoot('jobs.php');

[$code, $answer] = JobsScript::run($args, BackupJobStore::fromPlesk(), static fn (): array => array_map(static fn (array $d): string => $d['id'], DestinationStore::fromPlesk()->all()), [ConfigFiles::class, 'writeSaved']);
if ($code !== 0) {
    ScriptIO::fail($answer['error'], $code);
}
ScriptIO::ok($answer);
