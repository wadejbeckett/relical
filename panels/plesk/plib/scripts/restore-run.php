<?php

declare(strict_types=1);

/**
 * Runs one customer restore and records its outcome:
 *
 *     plesk bin extension --exec relical restore-run.php <id> [--admin] restore --subscription S --unit mail|files|db ...
 *
 * The restore screens start it detached (Command::detachedScript). It takes
 * the subscription's restore lock (so a second restore of the same
 * subscription is refused while this one runs) and one of the server's
 * RestoreStore::SLOTS restore slots (so only that many run at once), writes a "running" record
 * to <var dir>/restores/<id>.json (0600), runs the core's restore with the
 * same argv cli.php would build (Command::parse, no shell), and replaces
 * the record with the core's JSON or its error. The record is the only
 * place the outcome lands; restore-result.php reads it.
 *
 * A subscription gets at most RestoreRecord::MAX_RESTORES_PER_DAY files or
 * database restores in 24 hours, counted from its records here, so a
 * customer cannot fill the disk by restoring and renaming copies over and
 * over. `--admin` (the screens add it for an administrator) is exempt.
 *
 * The arguments are a customer restore only (Command::customerRestore):
 * never `_server`, never the panel configuration. Or a restore of archived
 * mail from the email archive screens (design 8.3):
 *
 *     restore-run.php <id> [--admin] archive-restore --subscription S --domain D --from MBX --into LOGIN [...] --request <id>
 *
 * (Command::archiveRestoreRun). Before anything else, and for `--check`
 * too, it checks as root that D and the target's domain are domains of S
 * as Plesk lists them now (ArchiveRequest::rootCheck), and refuses the
 * restore while S is frozen as the extension resolves it now, for
 * administrators too (ArchiveRequest::frozenCheck, SettingsStore::frozen:
 * the administrator's freeze, the control interface's, the panel's
 * suspension; plan 5.9 item 8); the core then runs without
 * `--subscription`. Customers get at most
 * RestoreRecord::MAX_ARCHIVE_RESTORES_PER_DAY of these per subscription
 * in 24 hours, a counter of their own (RestoreRecord::recentArchiveRestores:
 * refusals before anything was restored do not count); `--admin` is
 * exempt. The subscription's restore lock and the server's slots apply to
 * both kinds.
 *
 * A restore that names a backup job (`--job <id>`, the administrator's
 * restore from a job, contract 0.4.0 "Reading a job") is checked as root
 * the same way, for `--check` too: it must be an administrator's
 * (customers restore without the copies of a job in this version), and
 * the job must be one whose copies of S may be read now: one that takes S,
 * or one S left whose copies of it remain (Inventory::jobsOf, from the
 * job records, job-members.json and jobs-copied.json;
 * RestoreRequest::rootJobCheck), so a crafted request naming another job
 * is refused before anything runs. A restore without a job reads no job
 * record.
 *
 * `restore-run.php --check <id> ...` only answers {"ok": true} when the
 * same start would be accepted, and does nothing else. The screens ask it
 * through relical-root first, because the detached start's own refusal
 * (Plesk's mod_wrapper refuses arguments that are not printable ASCII, for
 * one) goes nowhere and would leave the customer waiting for a restore
 * that never began.
 */

use Noiz\Relical\ArchiveRequest;
use Noiz\Relical\BackupJobStore;
use Noiz\Relical\Command;
use Noiz\Relical\Inventory;
use Noiz\Relical\InventoryJobs;
use Noiz\Relical\Paths;
use Noiz\Relical\PleskDomains;
use Noiz\Relical\Process;
use Noiz\Relical\RestoreRecord;
use Noiz\Relical\RestoreRequest;
use Noiz\Relical\RestoreStore;
use Noiz\Relical\RootArgs;
use Noiz\Relical\ScriptIO;
use Noiz\Relical\SettingsStore;

// Plesk SDK and module context: see the note in cli.php.
if (class_exists('pm_Loader')) {
    pm_Loader::registerAutoload();
}
if (class_exists('pm_Context')) {
    pm_Context::init('relical');
}

require_once __DIR__ . '/../library/autoload.php';

/** A restore of a large webspace can take hours; past this it is stopped and recorded as failed. */
const RESTORE_TIMEOUT = 12 * 3600.0;

try {
    // Free text (a folder, a path) crosses Plesk's mod_wrapper encoded (RootArgs).
    $args = Command::scriptArgs('restore-run.php', RootArgs::decode(array_slice($argv, 1)));
} catch (InvalidArgumentException $e) {
    ScriptIO::fail('refused: ' . $e->getMessage(), 2);
}
ScriptIO::requireRoot('restore-run.php');

$check = $args[0] === Command::CHECK_FLAG;
$run = $check ? array_slice($args, 1) : $args;
$id = $run[0];
$admin = $run[1] === Command::ADMIN_FLAG;
$cliArgs = array_slice($run, $admin ? 2 : 1);
$coreArgs = $cliArgs;
if ($cliArgs[0] === 'archive-restore') {
    try {
        $archive = Command::archiveRestoreRun($cliArgs, $admin);
        ArchiveRequest::rootCheck($archive, [PleskDomains::class, 'subscriptionOfName']);
        ArchiveRequest::frozenCheck($archive, [PleskDomains::class, 'subscriptionIdOfName'], [SettingsStore::fromPlesk(), 'frozen']);
    } catch (InvalidArgumentException $e) {
        ScriptIO::fail('refused: ' . $e->getMessage(), 2);
    } catch (RuntimeException $e) {
        ScriptIO::fail('restore-run: ' . $e->getMessage());
    }
    $coreArgs = $archive['cli'];
} else {
    try {
        RestoreRequest::rootJobCheck(
            $cliArgs,
            $admin,
            static fn (string $name): array => array_column(Inventory::jobsOf(BackupJobStore::fromPlesk()->all(), $name, InventoryJobs::readMembersForReads(Paths::JOB_MEMBERS), InventoryJobs::readCopiesForReads(Paths::JOB_COPIES)), 'id')
        );
    } catch (InvalidArgumentException $e) {
        ScriptIO::fail('refused: ' . $e->getMessage(), 2);
    } catch (Throwable $e) {
        ScriptIO::fail('restore-run: the job records cannot be read: ' . $e->getMessage());
    }
}
if ($check) {
    ScriptIO::ok(['ok' => true]);
}

try {
    $store = RestoreStore::fromPlesk();
    $store->ensure();
    $store->prune(time());
    $record = RestoreRecord::running($id, $cliArgs, time(), $admin);
    if ($store->read($id) !== null) {
        ScriptIO::fail('restore-run: a restore with this id exists already');
    }

    $lock = $store->lock($record['subscription']);
    if ($lock === null) {
        $store->write(RestoreRecord::failed($record, RestoreRecord::BUSY, time()));
        ScriptIO::fail(RestoreRecord::BUSY);
    }
    // The day's counters (customers only), decided under the restore lock.
    $refusal = RestoreRecord::runRefusal($store->records(), $record, $admin, time());
    if ($refusal !== null) {
        RestoreStore::unlock($lock);
        $store->write(RestoreRecord::failed($record, $refusal, time()));
        ScriptIO::fail($refusal);
    }
    // At most RestoreStore::SLOTS customer restores run on the server at once.
    $slot = $store->slot();
    if ($slot === null) {
        RestoreStore::unlock($lock);
        $store->write(RestoreRecord::failed($record, RestoreRecord::SERVER_BUSY, time()));
        ScriptIO::fail(RestoreRecord::SERVER_BUSY);
    }
    try {
        $store->write($record);
        try {
            $result = Process::capture(Command::parse($coreArgs)->argv(), RESTORE_TIMEOUT);
            $record = RestoreRecord::finished($record, $result['code'], $result['stdout'], $result['stderr'], $result['timed_out'], time());
        } catch (Throwable $e) {
            $record = RestoreRecord::failed($record, $e->getMessage(), time());
        }
        $store->write($record);
        // Mail restores add folders; anything cached about the subscription
        // (its mailboxes, its archives' status) is stale.
        $store->clearCache($record['subscription']);
    } finally {
        RestoreStore::unlock($slot);
        RestoreStore::unlock($lock);
    }
} catch (Throwable $e) {
    ScriptIO::fail('restore-run: ' . $e->getMessage());
}

if ($record['state'] !== 'done') {
    ScriptIO::fail((string) $record['error']);
}
ScriptIO::ok($record);
