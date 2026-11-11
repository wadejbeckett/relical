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
 */

use Noiz\Relical\Command;
use Noiz\Relical\Installer;
use Noiz\Relical\LocalProbe;
use Noiz\Relical\Paths;
use Noiz\Relical\Process;
use Noiz\Relical\RootFile;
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

try {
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
    ScriptIO::ok(['started' => $plan['mode']]);
} catch (Throwable $e) {
    ScriptIO::fail('job-run: ' . $e->getMessage());
}
