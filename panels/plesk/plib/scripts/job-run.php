<?php

declare(strict_types=1);

/**
 * Run now on the page of a backup job:
 *
 *     relical-root job-run.php <job id>
 *
 * Starts the core's `backup --job <id>` as run-all.php starts the nightly
 * run, so a run started by hand yields to the sites it copies: with
 * systemd (/run/systemd/system), in a transient unit of its own,
 * relical-job-<id>.service (Command::jobRun: idle CPU and IO priority, its
 * own cgroup, the 20-hour bound, and a failure mailed through
 * relical-notify@), after `systemctl reset-failed` of that unit so a
 * failed earlier run does not refuse it. systemd refuses a second start of
 * the same job while one runs, and that refusal is this script's error.
 * Without systemd it starts the core detached, with its stderr in
 * /var/lib/relical/job-run-<id>.log (Paths::jobRunLog). Never the
 * nightly unit, the 0.3.0 run of every subscription. Prints
 * {"started": "systemd"|"detached"}, or {"error": ...} with exit 1.
 *
 * Run all jobs now on Overview:
 *
 *     relical-root job-run.php all
 *
 * reads the job records (BackupJobStore) and the held job locks
 * (RunLocks) itself and starts, one by one in the order of their names and
 * each exactly as above, every job that is on and whose lock is not held
 * (RunAllJobs::start). Prints {"started": [ids], "running": [ids], "off":
 * [ids], "failed": [{"id", "error"}]}; records or locks that cannot be read
 * are {"error": ...} with exit 1, and nothing is started.
 */

use Noiz\Relical\BackupJobStore;
use Noiz\Relical\Command;
use Noiz\Relical\Installer;
use Noiz\Relical\LocalProbe;
use Noiz\Relical\Paths;
use Noiz\Relical\Process;
use Noiz\Relical\RootFile;
use Noiz\Relical\RunAllJobs;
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
    $id = Command::scriptArgs('job-run.php', array_slice($argv, 1))[0];
} catch (InvalidArgumentException $e) {
    ScriptIO::fail('refused: ' . $e->getMessage(), 2);
}
ScriptIO::requireRoot('job-run.php');

$systemctl = null;
$systemdRun = null;
if (is_dir('/run/systemd/system')) {
    try {
        $systemctl = Installer::findTool(new LocalProbe(), Paths::SYSTEMCTL);
        $systemdRun = Installer::findTool(new LocalProbe(), Paths::SYSTEMD_RUN);
    } catch (Throwable $e) {
        $systemctl = null;
        $systemdRun = null;
    }
}

/**
 * Starts one job's Run now and answers how ("systemd" or "detached"), or
 * throws why it did not start.
 */
$startJob = static function (string $id) use ($systemctl, $systemdRun): string {
    $plan = Command::jobRun($systemctl, $systemdRun, $id);
    if ($plan['mode'] === 'systemd') {
        // "not loaded" when no earlier run failed: nothing to reset, no error.
        Process::capture($plan['reset'], Command::START_TIMEOUT);
        $failure = Command::startFailure(Process::capture($plan['argv'], Command::START_TIMEOUT), $plan['unit'], 'systemd-run');
        if ($failure !== null) {
            throw new RuntimeException($failure);
        }
    } else {
        RootFile::ensureDir(Paths::STATE_DIR);
        $output = [];
        $code = -1;
        if (@exec(Command::backgroundLogged($plan['argv'], Paths::jobRunLog($id)), $output, $code) === false || $code !== 0) {
            throw new RuntimeException('could not start the backup job in the background');
        }
    }

    return $plan['mode'];
};

if ($id === RunAllJobs::ARGUMENT) {
    // Run all jobs now: the jobs and their locks as root, never from the request.
    try {
        $records = BackupJobStore::fromPlesk()->all();
        $held = RunLocks::read(Paths::LOCK, Paths::LOCKS_DIR, [RunLocks::class, 'procLocks'])['jobs'] ?? [];
    } catch (Throwable $e) {
        ScriptIO::fail('job-run: ' . $e->getMessage());
    }
    ScriptIO::ok(RunAllJobs::start($records, $held, static function (string $id) use ($startJob): ?string {
        try {
            $startJob($id);

            return null;
        } catch (Throwable $e) {
            return $e->getMessage();
        }
    }));
}

try {
    ScriptIO::ok(['started' => $startJob($id)]);
} catch (Throwable $e) {
    ScriptIO::fail('job-run: ' . $e->getMessage());
}
