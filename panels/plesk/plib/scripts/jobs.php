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
 *     relical-root jobs.php turn-off <job id> <login> <json>
 *     relical-root jobs.php turn-on <job id> <login> <json>
 *
 * <login> is the panel login acting; <json> is what the page sends
 * (BackupJobRules::addPayload(): name, whole_subscription, sources,
 * leave_out_logs, covers, except, destination, Runs and Keep; setPayload(): rev, name,
 * Runs and leave_out_logs; revPayload() for turn-off and turn-on: rev). Every argument is ASCII by
 * its pattern: this script takes no free text and does not decode
 * RootArgs (Command::jobsArgs()).
 *
 * What it does and answers is JobsScript::run():
 * `list` prints {"jobs": [record...], "members"}; `get` prints {"record",
 * "members"}: `members` is the subscriptions in each of those jobs now and
 * those that left it (JobMembersView::read(), reading job-members.json and
 * jobs-copied.json in Paths::STATE_DIR and writing nothing). `add`,
 * `set`, `turn-off` and `turn-on` store the job and then write the
 * configuration again (ConfigFiles::writeSaved()), so the core runs the
 * job as saved: {"ok": true, "message", "record"}, the message "Job
 * (name) saved" or the words of Turn off or Turn on. A job refused at
 * Save (GENERIC-JOB 2.6) prints {"ok": false, "message", "errors": {field:
 * message}} and stores nothing. After an add it also installs and starts
 * the jobs timer (relical-jobs.timer) when it is not there or differs;
 * when that fails it exits 1 with "jobs: job (id) was saved, but the jobs
 * timer was not installed: ...", and the job stays saved. An add takes
 * its id from the issued-ids ledger /etc/relical/ids.json (written before
 * the record; seeded, when it is not there, from the record files,
 * config.json's jobs and the core's state-jobs.json and jobs-copied.json),
 * so no id is ever given twice; a ledger or seed file that cannot be read
 * fails the add (exit 1) and nothing is written. Exit 2 when the arguments or the change
 * are refused otherwise (a Runs no form offers, a stale revision, a job
 * already off or on), 1 when the work failed, including a configuration
 * that could not be written after the job was stored.
 */

use Noiz\Relical\BackupJobStore;
use Noiz\Relical\Command;
use Noiz\Relical\ConfigFiles;
use Noiz\Relical\DestinationStore;
use Noiz\Relical\Installer;
use Noiz\Relical\InstallRunner;
use Noiz\Relical\JobMembersView;
use Noiz\Relical\JobsScript;
use Noiz\Relical\LocalProbe;
use Noiz\Relical\Paths;
use Noiz\Relical\ScriptIO;
use Noiz\Relical\Settings;
use Noiz\Relical\Units;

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

// Installs and starts the jobs timer, as post-install does for a server
// with a job; its steps go to a buffer, so only the answer is printed.
$jobsTimer = static function (): void {
    $probe = new LocalProbe();
    $installer = new Installer(
        __DIR__ . '/../bin',
        $probe,
        Installer::findTool($probe, Paths::SYSTEMCTL),
        '/usr/bin/ssh-keygen', // not used for the jobs units
        static fn (): bool => true // this add stored a job
    );
    $log = fopen('php://memory', 'w+');
    (new InstallRunner($log, STDERR, ''))->run($installer->jobsUnitActions(Units::renderAll(Units::loadTemplates(__DIR__ . '/../resources/systemd'), Settings::fromPlesk()->backupTime(), Paths::rootScript())));
};

[$code, $answer] = JobsScript::run($args, BackupJobStore::fromPlesk(), static fn (): array => array_map(static fn (array $d): string => $d['id'], DestinationStore::fromPlesk()->all()), [ConfigFiles::class, 'writeSaved'], $jobsTimer, static fn (array $ids): array => JobMembersView::read($ids, Paths::JOB_MEMBERS, Paths::JOB_COPIES));
if ($code !== 0) {
    ScriptIO::fail($answer['error'], $code);
}
ScriptIO::ok($answer);
