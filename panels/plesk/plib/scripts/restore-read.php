<?php

declare(strict_types=1);

/**
 * Asks the core about a subscription's backups for the restore screens:
 *
 *     plesk bin extension --exec relical restore-read.php snapshots <subscription> [--job <id>]
 *     plesk bin extension --exec relical restore-read.php mailboxes <subscription>
 *     plesk bin extension --exec relical restore-read.php ls <subscription> <snapshot> [<path>] [--job <id>]
 *     plesk bin extension --exec relical restore-read.php jobs <subscription>
 *
 * `jobs` lists the backup jobs whose copies of the subscription may be
 * read, on or off, from the job records, the jobs' lists
 * (job-members.json) and the core's jobs-copied.json (Inventory::jobsOf:
 * the jobs that take it now, and the jobs it left whose copies of it
 * remain, marked `left`), as
 * {"jobs": [{"id", "name", "sources", "left"}], "nightly": bool}; the
 * administrator's restore pages take a job only from this list. "nightly"
 * says whether config.json, as in force, has the 0.3.0 destination
 * (Overview::configuredDestination), so the pages know whether the nightly
 * backup exists without the 0.3.0 settings. A read that names a job is refused
 * unless that job is in this list now.
 *
 * Each read of the Storage Box opens an SFTP session as root, and a page
 * reloaded in a loop must not use up the Storage Box's connections. So the
 * answers to `snapshots`, `mailboxes` and each `ls` (per restore point and
 * folder) are kept for RestoreStore::CACHE_TTL seconds (root-only, in the
 * restores directory; restore-run.php and cache-clear.php forget them
 * early), only one read per subscription runs at a time (another request
 * meanwhile gets {"error": RestoreRecord::READ_BUSY} at once instead of a
 * second session), and at most RestoreStore::READ_SLOTS reads run on the
 * whole server (beyond that: RestoreRecord::READ_SERVER_BUSY).
 *
 * Prints the core's JSON as `cli.php` would, with its exit code.
 */

use Noiz\Relical\BackupJobStore;
use Noiz\Relical\Command;
use Noiz\Relical\Inventory;
use Noiz\Relical\InventoryJobs;
use Noiz\Relical\Overview;
use Noiz\Relical\Paths;
use Noiz\Relical\Process;
use Noiz\Relical\RestoreRecord;
use Noiz\Relical\RestoreRequest;
use Noiz\Relical\RestoreStore;
use Noiz\Relical\RootArgs;
use Noiz\Relical\ScriptIO;

// Plesk SDK and module context: see the note in cli.php.
if (class_exists('pm_Loader')) {
    pm_Loader::registerAutoload();
}
if (class_exists('pm_Context')) {
    pm_Context::init('relical');
}

require_once __DIR__ . '/../library/autoload.php';

/** Below the screens' wait for a root script (60 s). */
const READ_TIMEOUT = 50.0;

try {
    // Free text (a path) crosses Plesk's mod_wrapper encoded (RootArgs).
    $args = Command::scriptArgs('restore-read.php', RootArgs::decode(array_slice($argv, 1)));
    // `jobs` is answered here, from the records; everything else by the core.
    $cli = $args[0] === 'jobs' ? [] : Command::readCliArgs($args);
    [$read, $job] = Command::readJob($args);
} catch (InvalidArgumentException $e) {
    ScriptIO::fail('refused: ' . $e->getMessage(), 2);
}
ScriptIO::requireRoot('restore-read.php');

[$kind, $subscription] = [$read[0], $read[1]];

/** @return list<array{id: string, name: string, sources: list<string>, left: bool}> the jobs whose copies of $name may be read now */
$jobsOf = static fn (string $name): array => Inventory::jobsOf(BackupJobStore::fromPlesk()->all(), $name, InventoryJobs::readMembersForReads(Paths::JOB_MEMBERS), InventoryJobs::readCopiesForReads(Paths::JOB_COPIES));

if ($kind === 'jobs') {
    try {
        $jobs = $jobsOf($subscription);
    } catch (Throwable $e) {
        ScriptIO::fail('restore-read: the job records cannot be read: ' . $e->getMessage());
    }
    // And whether the configuration in force has the 0.3.0 destination:
    // after a reinstall without settings the 0.3.0 config.json stays in
    // force and its nightly run keeps backing up (RestoreFlow::backups()).
    ScriptIO::ok(['jobs' => $jobs, 'nightly' => Overview::configuredDestination(Paths::CONFIG) !== '']);
}
try {
    RestoreRequest::readJobCheck($subscription, $job, static fn (string $name): array => array_column($jobsOf($name), 'id'));
} catch (InvalidArgumentException $e) {
    ScriptIO::fail('refused: ' . $e->getMessage(), 2);
} catch (Throwable $e) {
    ScriptIO::fail('restore-read: the job records cannot be read: ' . $e->getMessage());
}

$cacheable = in_array($kind, RestoreStore::CACHED, true);
// snapshots: the job ("" without one). ls: the job when one is read, then
// the restore point and the folder ("" for the top), NUL-separated.
$cacheKey = match ($kind) {
    'snapshots' => $job,
    'ls' => ($job === '' ? '' : $job . "\0") . implode("\0", array_slice($read, 2)),
    default => '',
};

try {
    $store = RestoreStore::fromPlesk();
    $store->ensure();
    if ($cacheable) {
        $cached = $store->cached($subscription, $kind, time(), $cacheKey);
        if ($cached !== null) {
            echo $cached;
            exit(0);
        }
    }
    $lock = $store->readLock($subscription);
    if ($lock === null) {
        ScriptIO::fail(RestoreRecord::READ_BUSY);
    }
    $slot = null;
    try {
        $slot = $store->readSlot();
        if ($slot === null) {
            ScriptIO::fail(RestoreRecord::READ_SERVER_BUSY);
        }
        $result = Process::capture(Command::parse($cli)->argv(), READ_TIMEOUT);
        if ($result['code'] === 0 && !$result['timed_out'] && $cacheable) {
            $store->cache($subscription, $kind, $result['stdout'], time(), $cacheKey);
        }
    } finally {
        if ($slot !== null) {
            RestoreStore::unlock($slot);
        }
        RestoreStore::unlock($lock);
    }
} catch (Throwable $e) {
    ScriptIO::fail('restore-read: ' . $e->getMessage());
}

if ($result['timed_out']) {
    ScriptIO::fail('restore-read: the core did not answer within ' . (int) READ_TIMEOUT . ' seconds');
}
fwrite(STDERR, $result['stderr']);
echo $result['stdout'];
exit($result['code']);
