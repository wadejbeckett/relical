<?php

declare(strict_types=1);

/**
 * Runs one long archive job of the panel and records it (ArchiveJob):
 *
 *     plesk bin extension --exec relical archive-job.php <job id> <kind> <subscription> <by> [<flags>]
 *     plesk bin extension --exec relical archive-job.php --check <job id> <kind> <subscription> <by> [<flags>]
 *     plesk bin extension --exec relical archive-job.php --result <job id>
 *
 * The screens ask `--check` through relical-root first, then start the job
 * detached (RootScripts::startJobInBackground) with its stderr in a start
 * log (JobStartLog), and read `--result` for the status page. The job
 * holds its subscription's job lock while it runs, writes its record to
 * <var dir>/jobs/<job id>.json (0600 in 0700), and outlives the page that
 * started it. Its kinds and their flags are ArchiveJob::KINDS; the core
 * command line is checked by Command::parse.
 *
 * Every argument is an identifier with an ASCII pattern, or (the reason
 * of an acknowledgement, which goes to the panel audit) one JSON string of
 * printable ASCII, so this script does not decode RootArgs: a value the
 * screens had to encode arrives starting with "-" and is refused.
 */

use Noiz\Relical\ArchiveJob;
use Noiz\Relical\Command;
use Noiz\Relical\JobStore;
use Noiz\Relical\PanelAudit;
use Noiz\Relical\Process;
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
    $args = Command::scriptArgs('archive-job.php', array_slice($argv, 1));
    $job = ArchiveJob::parseArgs($args);
} catch (InvalidArgumentException $e) {
    ScriptIO::fail('refused: ' . $e->getMessage(), 2);
}
ScriptIO::requireRoot('archive-job.php');

try {
    $jobs = JobStore::fromPlesk();
    if ($job['mode'] === 'result') {
        ScriptIO::ok(ArchiveJob::result($jobs, $job['id'], time()));
    }
    $jobs->ensure();
    if ($job['mode'] === 'check') {
        $refusal = ArchiveJob::check($jobs, $job);
        if ($refusal !== null) {
            ScriptIO::fail($refusal);
        }
        ScriptIO::ok(['ok' => true]);
    }
    $record = ArchiveJob::execute(
        $jobs,
        RestoreStore::fromPlesk(),
        $job,
        static fn (array $cli, float $timeout, ?callable $started): array => Process::capture(Command::parse($cli)->argv(), $timeout, '', $started),
        static fn (): int => time(),
        PanelAudit::fromPlesk()
    );
} catch (Throwable $e) {
    ScriptIO::fail('archive-job: ' . $e->getMessage());
}

if ($record['state'] !== 'done') {
    ScriptIO::fail((string) $record['error']);
}
ScriptIO::ok($record);
