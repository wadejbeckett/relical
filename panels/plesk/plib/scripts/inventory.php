<?php

declare(strict_types=1);

/**
 * Prints the inventory the core reads (its `inventory_command`).
 *
 * The core runs this as root through sbin/relical-root
 * (`relical-root inventory.php`, Paths::inventoryCommand) and parses
 * stdout; `plesk bin extension --exec relical inventory.php` hands itself
 * over to relical-root. On success stdout is the inventory JSON and the exit code is 0; on
 * any failure stdout is `{"error": "..."}`, the same message goes to stderr
 * and the exit code is 1, so the core never backs up from a partial list.
 * One webspace Plesk cannot report does not fail the inventory:
 * PleskSource leaves it out and lists it in `skipped` with the reason and
 * "invalid": true, so the core fails the run for that subscription only
 * (a failed result and report row, exit 1) and backs up the others.
 *
 * Backup jobs (contract 0.4.0, "Which subscriptions a job takes: the
 * inventory and the restore pages"): the job records are read first, so
 * PleskSource reads only the facts their choices need
 * (InventoryJobs::facts(): none for server jobs, so a server with server
 * jobs only, or with none, reads Plesk exactly as 0.3.0). With a job
 * record, InventoryJobs::lists() then works out each job's list under the
 * lock of job-members.json (the hour rule) and reads the core's
 * jobs-copied.json, from which Inventory::build gives each subscription
 * its `jobs` and `left_jobs`; with none, nothing of this is read, locked,
 * written or made.
 *
 * It times itself (design 8.1 step 5): past Inventory::MAX_SECONDS it
 * fails as a whole, so the core reports a clear error instead of killing
 * it at its 60 s limit, and past Inventory::SLOW_SECONDS it says how long
 * it took in a skipped line.
 */

use Noiz\Relical\ArchiveSettings;
use Noiz\Relical\BackupJobStore;
use Noiz\Relical\Command;
use Noiz\Relical\ConfigFiles;
use Noiz\Relical\ConfigWriter;
use Noiz\Relical\Coverage;
use Noiz\Relical\DestinationStore;
use Noiz\Relical\EffectiveSettings;
use Noiz\Relical\Inventory;
use Noiz\Relical\InventoryJobs;
use Noiz\Relical\Paths;
use Noiz\Relical\PleskSource;
use Noiz\Relical\RootFile;
use Noiz\Relical\ScriptIO;
use Noiz\Relical\Settings;
use Noiz\Relical\SettingsFiles;

// Plesk runs every plib/scripts/* file (install hooks, `plesk bin extension
// --exec`, scheduled tasks) with its SDK prepended (`php
// -dauto_prepend_file=sdk.php`), so the pm_* classes autoload. Neither the
// Extensions guide nor pm-api-stubs says whether the module context is set
// for these scripts. Cloudflare DNS Sync's post-install reads pm_Settings and
// pm_Context::getVarDir() without calling init() and works on Plesk 18.0.81,
// so Plesk sets it at least for install hooks. init() with the extension's
// own id only names the module, so it is called here in every script to make
// pm_Settings safe either way; the class_exists() guards keep the script
// loadable without the SDK (php -l, tests). The Docker Plesk test confirms
// both points (tests/docker/TEST-PLAN.md).
if (class_exists('pm_Loader')) {
    pm_Loader::registerAutoload();
}
if (class_exists('pm_Context')) {
    pm_Context::init('relical');
}

require_once __DIR__ . '/../library/autoload.php';

try {
    Command::hookArgs('inventory.php', array_slice($argv, 1));
} catch (InvalidArgumentException $e) {
    ScriptIO::fail('refused: ' . $e->getMessage(), 2);
}

ScriptIO::requireRoot('inventory.php');

$started = microtime(true);
try {
    $settings = Settings::fromPlesk();
    $scope = $settings->scope();
    if (!Coverage::isValidScope($scope)) {
        throw new RuntimeException(sprintf('the scope setting "%s" is not valid', $scope));
    }

    // The backup jobs. Records that cannot be read give no job this run
    // and a failure line, so the 0.3.0 backups still run and nothing is
    // backed up or thinned under a job that could not be read.
    $jobs = [];
    $jobsError = null;
    try {
        $jobs = BackupJobStore::fromPlesk()->all();
    } catch (Throwable $e) {
        $jobsError = $e->getMessage();
    }
    // Only the facts the jobs' choices need: none without jobs, or with
    // server jobs only, so the reads are 0.3.0's.
    $facts = InventoryJobs::facts($jobs);

    $source = new PleskSource();
    $webspaces = $source->webspaces($scope, $facts);

    // The rename hints are a convenience: a missing, unreadable or corrupt
    // hints file means no hints this run, never a failed inventory.
    $known = [];
    try {
        $raw = is_file(Paths::KNOWN_NAMES) ? @file_get_contents(Paths::KNOWN_NAMES) : false;
        $known = is_string($raw) ? json_decode($raw, true) : [];
    } catch (Throwable $e) {
        $known = [];
    }
    [$webspaces, $nextKnown] = Inventory::trackRenames($known, $webspaces);

    // Each subscription's own settings and each domain's record (design
    // 4.6), each directory read once, resolved by the same class the
    // screens and subscription-settings.php use.
    $settingsFiles = ['files' => [], 'unreadable' => []];
    $settingsError = null;
    try {
        $settingsFiles = SettingsFiles::subscriptions(Paths::SUBSCRIPTION_SETTINGS_DIR);
    } catch (Throwable $e) {
        $settingsError = $e->getMessage();
    }
    $records = ['files' => [], 'unreadable' => []];
    $recordsError = null;
    try {
        $records = SettingsFiles::domains(Paths::DOMAIN_SETTINGS_DIR);
    } catch (Throwable $e) {
        $recordsError = $e->getMessage();
    }
    // Each job's list of subscriptions (rule 4: one leaves only after two
    // inventories at least an hour apart miss it), kept under the lock of
    // job-members.json, and the core's jobs-copied.json for the leavers.
    // With no job record nothing is read, locked, written or made.
    $jobLists = InventoryJobs::lists($jobs, $webspaces, $source->notes(), new DateTimeImmutable('now', new DateTimeZone('UTC')));
    // The destination records only decide, with the jobs and the 0.3.0
    // settings, whether the 0.3.0 scope still applies
    // (ConfigWriter::usesSettingsScope): without settings and without any
    // record the config.json in force is the 0.3.0 one.
    $destinations = [];
    $destinationsError = null;
    try {
        $destinations = DestinationStore::fromPlesk()->all();
    } catch (Throwable $e) {
        $destinationsError = $e->getMessage();
    }
    $effective = EffectiveSettings::fromSettings($settings);
    $inventory = Inventory::build($webspaces, $scope, [Paths::FILES_ROOT], new ArchiveSettings(
        $effective,
        $settingsFiles['files'],
        $settingsFiles['unreadable'],
        $settingsError,
        $records['files'],
        $records['unreadable'],
        $recordsError
    ), $jobs, ConfigWriter::usesSettingsScope($settings->configInput(), $destinationsError === null ? $destinations : null, $jobsError === null ? $jobs : null), $jobLists['lists'], $jobLists['copies']);
    $inventory['skipped'] = array_merge($inventory['skipped'], $jobLists['skipped'], InventoryJobs::unreadFacts($inventory, $webspaces, $facts));
    if ($jobsError !== null) {
        $inventory['skipped'][] = Inventory::failure('', 'backup jobs: the job records cannot be read: ' . $jobsError);
    }
    if ($destinationsError !== null) {
        $inventory['skipped'][] = Inventory::failure('', 'destinations: the destination records cannot be read: ' . $destinationsError);
    }
    $inventory = Inventory::withSettings($inventory, $settingsFiles['files'], $settingsFiles['unreadable'], $settingsError, $effective);
    $inventory = Inventory::withNotes($inventory, $source->notes(), $source->domainNames());

    // Plesk's MySQL admin password can change (a repair, --set-mysql-password);
    // the option file follows it here, every run, not only on a settings save.
    try {
        ConfigFiles::refreshMysqlOptionFile();
    } catch (Throwable $e) {
        $inventory['skipped'][] = Inventory::skip('', 'MySQL option file: ' . $e->getMessage());
    }

    try {
        RootFile::ensureDir(Paths::STATE_DIR);
        RootFile::write(Paths::KNOWN_NAMES, json_encode($nextKnown, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n");
    } catch (Throwable $e) {
        $inventory['skipped'][] = Inventory::skip('', 'rename tracking: ' . $e->getMessage());
    }

    $inventory = Inventory::timed($inventory, microtime(true) - $started);
    echo json_encode($inventory, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR), "\n";
    exit(0);
} catch (Throwable $e) {
    // The core reports a failed inventory_command's stderr; stdout carries
    // the same message as JSON for anything that reads it.
    $message = 'inventory: ' . $e->getMessage();
    fwrite(STDERR, $message . "\n");
    echo json_encode(['error' => $message], JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE), "\n";
    exit(1);
}
