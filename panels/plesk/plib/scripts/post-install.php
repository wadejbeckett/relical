<?php

declare(strict_types=1);

/**
 * Installs Relical on this server. Plesk runs it as root after installing
 * the extension, and again with `upgrade <previous version>` after an
 * upgrade.
 *
 * 1. Checks plib/bin/relical and plib/bin/restic against plib/bin/SHA256SUMS
 *    and refuses to go on if either is missing or differs.
 * 2. Checks that the saved settings render a valid configuration, by the
 *    rules of the core it installs. When Plesk holds no settings and
 *    /etc/relical/panel-settings.json does (a reinstall), those are the
 *    saved settings. Nothing is changed before steps 1 and 2 pass.
 * 2a. Puts the settings back from panel-settings.json in that case; copies
 *    a configuration 0.2.x wrote to /etc/relical/config.json.pre-0.3.0
 *    (0600) once, for a rollback; and mirrors the settings to
 *    panel-settings.json (0600), which outlives an uninstall.
 * 3. Copies both binaries into /usr/local/lib/relical/ under staging names
 *    (.relical.new, .restic.new), checks each copy, and only then renames
 *    both into place (0755, root).
 * 4. Creates /etc/relical, /etc/relical/keys, /etc/relical/ssh,
 *    /var/lib/relical and the archive's directories (Installer::DIRS, 0700).
 * 5. Generates the Storage Box key /etc/relical/ssh/id_ed25519 if there is
 *    none, under a staging name renamed into place. An existing key,
 *    known_hosts and the repository keys are never touched.
 * 6. Writes /etc/relical/mysql.cnf and, once the destination is set,
 *    /etc/relical/config.json (as write-config.php does).
 * 7. Installs the backup, check, archive, escrow and notice units into
 *    /etc/systemd/system/, reloads systemd and enables the four timers.
 *    While a backup job record exists in /etc/relical/jobs (or the records
 *    cannot be listed) it installs, enables and starts the jobs timer
 *    (relical-jobs.timer, `backup --due` every 15 minutes) too; with no
 *    job record it installs none, and removes one that is there.
 *
 * Every step is idempotent and printed. Any failure stops the run with exit
 * code 1 and a message on stderr naming the failed step, the steps already
 * completed, the steps not done, and the command to run it all again.
 */

use Noiz\Relical\BackupJobStore;
use Noiz\Relical\Command;
use Noiz\Relical\InstallRunner;
use Noiz\Relical\ConfigFiles;
use Noiz\Relical\Installer;
use Noiz\Relical\LocalProbe;
use Noiz\Relical\PanelSettingsMirror;
use Noiz\Relical\ScriptIO;
use Noiz\Relical\Paths;
use Noiz\Relical\Settings;
use Noiz\Relical\Units;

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
    Command::hookArgs('post-install.php', array_slice($argv, 1));
} catch (InvalidArgumentException $e) {
    ScriptIO::fail('refused: ' . $e->getMessage(), 2);
}

// Plesk runs the install hooks as its panel user (psaadm), not root, so the
// work is handed to sbin/relical-root through Plesk's mod_wrapper, with the
// same arguments; its output is this script's output.
if (function_exists('posix_geteuid') && posix_geteuid() !== 0) {
    exit(ScriptIO::runAsRoot('post-install.php', array_values(array_map('strval', array_slice($argv, 1)))));
}

// Plesk passes `upgrade <previous-version>` on an upgrade; older builds pass
// nothing. Install and upgrade run the same steps.
$isUpgrade = isset($argv[1]) && (string) $argv[1] === 'upgrade';
$previousVersion = $isUpgrade && isset($argv[2]) ? trim((string) $argv[2]) : '';

try {
    if ($isUpgrade) {
        echo 'Relical: upgrading' . ($previousVersion !== '' ? ' from ' . $previousVersion : '') . "\n";
    }

    $probe = new LocalProbe();
    $installer = new Installer(
        __DIR__ . '/../bin',
        $probe,
        Installer::findTool($probe, ['/usr/bin/systemctl', '/bin/systemctl']),
        Installer::findTool($probe, ['/usr/bin/ssh-keygen', '/bin/ssh-keygen']),
        static fn (): bool => BackupJobStore::fromPlesk()->hasRecords()
    );

    // What Plesk holds, or, on a reinstall (Plesk dropped them with the
    // extension), what the mirror kept.
    $saved = $installer->savedSettings(PanelSettingsMirror::stored(static fn (string $key): ?string => pm_Settings::get($key, null)));
    $values = $saved['values'];
    $settings = new Settings(static fn (string $name, ?string $default): ?string => $values[$name] ?? $default);
    $units = Units::renderAll(Units::loadTemplates(__DIR__ . '/../resources/systemd'), $settings->backupTime(), Paths::rootScript());

    // Plans every step, verifies both binaries and renders the configuration
    // before changing anything. Its input is these settings with the
    // destination and job records, which outlive an uninstall as the
    // mirror does.
    $plan = $installer->install($isUpgrade, $units, ConfigFiles::input($settings), (string) gethostname(), $values, $saved['restore']);

    (new InstallRunner(STDOUT, STDERR, 'Relical: ', static function (string $key, string $value): void {
        pm_Settings::set($key, $value);
    }))->run(
        $plan,
        'Every step is safe to repeat: fix the cause and run `plesk bin extension --exec relical post-install.php` again.'
    );
    echo "Relical: done\n";
    exit(0);
} catch (Throwable $e) {
    fwrite(STDERR, 'Relical: installation failed: ' . $e->getMessage() . "\n");
    echo 'Relical: installation failed: ' . $e->getMessage() . "\n";
    exit(1);
}
