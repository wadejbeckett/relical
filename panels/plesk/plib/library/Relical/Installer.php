<?php

declare(strict_types=1);

namespace Noiz\Relical;

use RuntimeException;

/**
 * Plans what post-install.php and pre-uninstall.php do, as a list of
 * Actions, from what a Probe reports about the system. Nothing here changes
 * anything; InstallRunner carries the plan out.
 *
 * Install and upgrade plan the same steps, so an upgrade repairs whatever a
 * fresh install would create. Neither ever writes a file into
 * /etc/relical/keys (it only creates the empty keys/archive directory),
 * /etc/relical/ssh/known_hosts or over an existing SSH key, and uninstall
 * leaves /etc/relical and /var/lib/relical in place.
 *
 * The upgrade to 0.3.0 (plan 8.6) adds three things to every run: a
 * configuration written by 0.2.x is copied once to config.json.pre-0.3.0
 * before anything changes, so a rollback can put it back; the saved
 * settings are mirrored to panel-settings.json, which outlives an
 * uninstall; and when Plesk holds no settings but the mirror does (a
 * reinstall), the settings are put back from it first.
 *
 * The jobs timer (Units::JOBS) is installed only while a backup job
 * exists: install, upgrade and every settings save (unitActions()) write
 * and enable it when a job record is there, or when the job records
 * cannot be listed (never removed on doubt), and disable and remove it
 * when none is; without a job record and without the jobs units the plan
 * is the 0.3.0 one. Uninstall removes it always.
 */
final class Installer
{
    /** The bundled binaries (plib/bin/<name>) and where each is installed. */
    public const BINARIES = ['relical' => Paths::RELICAL_BIN, 'restic' => Paths::RESTIC_BIN];

    public const SUMS_FILE = 'SHA256SUMS';

    /**
     * Every directory the installer creates, in order (a parent before its
     * children): root-only, apart from LIB_DIR, which is created first.
     */
    public const DIRS = [
        Paths::ETC_DIR, Paths::KEYS_DIR, Paths::SSH_DIR, Paths::STATE_DIR,
        Paths::ARCHIVE_KEYS_DIR, Paths::SUBSCRIPTION_SETTINGS_DIR, Paths::DOMAIN_SETTINGS_DIR,
        Paths::ARCHIVE_STATE_DIR, Paths::EXEMPT_DIR, Paths::LOCKS_DIR, Paths::PANEL_STATE_DIR,
    ];

    /**
     * Names the installer may leave in /usr/local/lib/relical after an
     * interrupted run: the staging copies (stagedPath()) and RootFile's
     * temporary files. Uninstall deletes these and nothing else it did not
     * install.
     */
    public const OWN_LIB_FILES = '/^(\.(relical|restic)\.new|\.\.?(relical|restic)(\.new)?\.[0-9a-f]{12}\.tmp)$/D';

    /** @var \Closure(): bool */
    private \Closure $hasJobRecord;

    /**
     * @param string          $binDir       the extension's plib/bin
     * @param string          $systemctl    absolute path of systemctl
     * @param string          $sshKeygen    absolute path of ssh-keygen
     * @param \Closure(): bool $hasJobRecord whether a backup job record is there
     *                                      (BackupJobStore::hasRecords()); one that
     *                                      throws counts as a job
     */
    public function __construct(
        private string $binDir,
        private Probe $probe,
        private string $systemctl,
        private string $sshKeygen,
        \Closure $hasJobRecord
    ) {
        $this->hasJobRecord = $hasJobRecord;
    }

    /**
     * The settings to install with: what Plesk holds, or, when it holds
     * none and the mirror has some (the extension was removed and is being
     * installed again), the mirror's, to be put back (`restore`).
     *
     * @param array<string, string> $stored PanelSettingsMirror::stored() of pm_Settings
     * @return array{values: array<string, string>, restore: bool}
     * @throws RuntimeException when the settings would have to come from a mirror that cannot be read
     */
    public function savedSettings(array $stored): array
    {
        if ($stored !== []) {
            return ['values' => $stored, 'restore' => false];
        }
        $json = $this->probe->read(Paths::PANEL_SETTINGS);
        if ($json === null && !$this->probe->exists(Paths::PANEL_SETTINGS)) {
            return ['values' => [], 'restore' => false];
        }
        try {
            if ($json === null) {
                throw new RuntimeException('it cannot be read');
            }
            $values = PanelSettingsMirror::decode($json);
        } catch (RuntimeException $e) {
            throw new RuntimeException(sprintf(
                'Plesk holds no settings for Relical and %s, which keeps them across a removal, cannot be used: %s. Nothing was changed. Correct or remove the file, then install again',
                Paths::PANEL_SETTINGS,
                $e->getMessage()
            ), 0, $e);
        }

        return ['values' => $values, 'restore' => $values !== []];
    }

    /**
     * @param bool                  $upgrade         Plesk passed `upgrade`
     * @param array<string, string> $units           Units::renderAll()
     * @param array<string, mixed>  $configInput     ConfigWriter::input() of $settings and the records (ConfigFiles::input())
     * @param string                $serverId        this server's host name
     * @param array<string, string> $settings        savedSettings()['values']: mirrored to panel-settings.json
     * @param bool                  $restoreSettings savedSettings()['restore']: put $settings back into pm_Settings first
     * @return list<Action>
     * @throws RuntimeException when a bundled binary is missing or does not match SHA256SUMS
     * @throws \InvalidArgumentException when the saved destination settings or this server's host name are not valid
     */
    public function install(bool $upgrade, array $units, array $configInput, string $serverId, array $settings = [], bool $restoreSettings = false): array
    {
        $binaries = $this->verifiedBinaries();
        // config.json is written once the 0.3.0 settings are saved or a
        // destination record exists; until then the core has nowhere to
        // write and nothing runs.
        $withDestination = ConfigWriter::writesConfig($configInput);
        if ($withDestination) {
            // A bad setting stops the install here, before anything changes,
            // rather than after the new binaries are live. The rules are the
            // new core's (ConfigWriter mirrors them through core-rules.json),
            // so a host 0.2.x accepted and 0.3.0 refuses stops the upgrade
            // with the old core and configuration still in place.
            // The server name is the host's own name, not a setting, so it is
            // checked first and its message does not point at the settings.
            try {
                ConfigWriter::host(strtolower($serverId), 'server name');
            } catch (\InvalidArgumentException $e) {
                throw new \InvalidArgumentException(sprintf(
                    "this server's host name %s cannot be used as the server name: %s; nothing was changed. Give the server a host name of lower-case letters, digits, inner \"-\" and dots, then run the installer again",
                    $serverId,
                    $e->getMessage()
                ), 0, $e);
            }
            try {
                ConfigWriter::render($configInput, $serverId);
            } catch (\InvalidArgumentException $e) {
                throw new \InvalidArgumentException(sprintf(
                    'the saved settings cannot be used: %s; nothing was changed. Correct it in Extensions > Relical for Plesk and save, or run the installer again once it is corrected',
                    $e->getMessage()
                ), 0, $e);
            }
        }

        $plan = [Action::note($upgrade ? 'upgrading the installed files and timers' : 'installing')];

        if ($restoreSettings) {
            $plan[] = Action::restoreSettings($settings, Paths::PANEL_SETTINGS);
        }
        if ($this->configNeedsBackup()) {
            // Before the new core is live and before the configuration is
            // rewritten: the 0.2.x core refuses the 0.3.0 keys, so a
            // rollback needs this copy (README, rollback).
            $plan[] = Action::copyOnce(Paths::CONFIG, Paths::CONFIG_PRE_030, 0600);
        }

        $plan[] = Action::ensureDir(Paths::LIB_DIR, 0755);
        // Both binaries are copied and checked under staging names first and
        // only then renamed into place one after the other, so a failed copy
        // leaves the old pair in place rather than a new relical beside an
        // old restic.
        $renames = [];
        foreach ($binaries as $name => $sha256) {
            $target = self::BINARIES[$name];
            if ($this->probe->sha256($target) === $sha256) {
                $plan[] = Action::note(sprintf('%s is already this version', $target));
                continue;
            }
            $staged = self::stagedPath($target);
            $plan[] = Action::installBinary($this->binDir . '/' . $name, $staged, $sha256, 'stage');
            $renames[] = Action::rename($staged, $target);
        }
        array_push($plan, ...$renames);

        foreach (self::DIRS as $dir) {
            $plan[] = Action::ensureDir($dir, 0700);
        }

        if ($settings !== [] && !$restoreSettings) {
            $mirror = PanelSettingsMirror::encode($settings);
            if ($this->probe->read(Paths::PANEL_SETTINGS) !== $mirror) {
                $plan[] = Action::writeFile(Paths::PANEL_SETTINGS, $mirror, 0600);
            }
        }

        if ($this->probe->exists(Paths::SSH_KEY)) {
            $plan[] = Action::note(sprintf('keeping the existing SSH key %s', Paths::SSH_KEY));
        } else {
            // Generated under a staging name and renamed into place (public
            // half first), so an interrupted ssh-keygen never leaves a
            // truncated key that a later run would keep.
            $staged = self::stagedPath(Paths::SSH_KEY);
            $plan[] = Action::removeFile($staged);
            $plan[] = Action::removeFile($staged . '.pub');
            $plan[] = Action::run([
                $this->sshKeygen, '-q', '-t', 'ed25519', '-N', '', '-C', 'relical@' . self::commentHost($serverId), '-f', $staged,
            ]);
            $plan[] = Action::rename($staged . '.pub', Paths::SSH_KEY . '.pub');
            $plan[] = Action::rename($staged, Paths::SSH_KEY);
        }

        $plan[] = Action::writeConfig($configInput, $serverId, $withDestination);

        array_push($plan, ...$this->unitActions($units));

        return $plan;
    }

    /**
     * Whether config.json is one 0.2.x wrote and has no copy yet. The 0.2.x
     * renderer never wrote `archive`, and the 0.3.0 one always does, so a
     * configuration with that key is never taken for the old one; anything
     * else that is there (even a file that is not JSON) is kept, once.
     */
    private function configNeedsBackup(): bool
    {
        if (!$this->probe->exists(Paths::CONFIG) || $this->probe->exists(Paths::CONFIG_PRE_030)) {
            return false;
        }
        $doc = json_decode((string) $this->probe->read(Paths::CONFIG), true);

        return !(is_array($doc) && array_key_exists('archive', $doc));
    }

    /** Where a file is staged before it is renamed over $target (same directory). */
    public static function stagedPath(string $target): string
    {
        return dirname($target) . '/.' . basename($target) . '.new';
    }

    /**
     * Writes the units that differ from what is installed, reloads systemd,
     * enables and starts the timers, and restarts an installed timer whose
     * schedule changed. Also what every settings save runs (install-timers.php).
     *
     * The jobs units go with them while a backup job exists (hasJobs()):
     * written when they differ, the jobs timer enabled and started after
     * the 0.3.0 timers. With no job they are written never, and, when they
     * are installed, the jobs timer is disabled and stopped and both are
     * removed, after the 0.3.0 steps, which stay as they were. A running
     * pass is left to end: with no job it starts nothing.
     *
     * @param array<string, string> $units Units::renderAll()
     * @return list<Action>
     */
    public function unitActions(array $units): array
    {
        $jobs = $this->hasJobs();
        $changedTimers = [];
        $plan = $this->writeUnits(Units::ALL, $units, $changedTimers);
        if ($jobs) {
            array_push($plan, ...$this->writeUnits(Units::JOBS, $units, $changedTimers));
        }
        $plan[] = Action::run([$this->systemctl, 'daemon-reload']);
        $plan[] = Action::run([$this->systemctl, 'enable', '--now', ...Units::TIMERS]);
        if ($jobs) {
            $plan[] = Action::run([$this->systemctl, 'enable', '--now', Units::JOBS_TIMER]);
        }
        if ($changedTimers !== []) {
            // Restart a changed timer so its new schedule is in force.
            $plan[] = Action::run([$this->systemctl, 'restart', ...$changedTimers]);
        }
        if (!$jobs) {
            array_push($plan, ...$this->removeJobsUnits());
        }

        return $plan;
    }

    /**
     * What jobs.php runs after an add: the jobs units written when they
     * differ, systemd reloaded when one was, and the jobs timer enabled
     * and started (a changed one restarted). The 0.3.0 units are left as
     * they are.
     *
     * @param array<string, string> $units Units::renderAll()
     * @return list<Action>
     */
    public function jobsUnitActions(array $units): array
    {
        $changedTimers = [];
        $plan = $this->writeUnits(Units::JOBS, $units, $changedTimers);
        if (array_filter($plan, static fn (Action $a): bool => $a->type === Action::WRITE_FILE) !== []) {
            $plan[] = Action::run([$this->systemctl, 'daemon-reload']);
        }
        $plan[] = Action::run([$this->systemctl, 'enable', '--now', Units::JOBS_TIMER]);
        if ($changedTimers !== []) {
            $plan[] = Action::run([$this->systemctl, 'restart', ...$changedTimers]);
        }

        return $plan;
    }

    /**
     * Whether this server has a backup job: a job record is there, or the
     * records cannot be listed, so the jobs timer is never removed on doubt.
     */
    private function hasJobs(): bool
    {
        try {
            return ($this->hasJobRecord)();
        } catch (\Throwable) {
            return true;
        }
    }

    /**
     * @param list<string>          $names   units to write
     * @param array<string, string> $units   Units::renderAll()
     * @param list<string>          $changed the installed timers rewritten, added to
     * @return list<Action>
     */
    private function writeUnits(array $names, array $units, array &$changed): array
    {
        $plan = [];
        foreach ($names as $name) {
            if (!isset($units[$name])) {
                throw new RuntimeException(sprintf('the unit %s was not rendered', $name));
            }
            $path = Units::SYSTEMD_DIR . '/' . $name;
            $current = $this->probe->read($path);
            if ($current === $units[$name]) {
                $plan[] = Action::note(sprintf('%s is unchanged', $path));
                continue;
            }
            $plan[] = Action::writeFile($path, $units[$name], 0644);
            if ($current !== null && str_ends_with($name, '.timer')) {
                $changed[] = $name;
            }
        }

        return $plan;
    }

    /**
     * The jobs timer disabled and stopped and the jobs units removed, when
     * they are installed; nothing when they are not.
     *
     * @return list<Action>
     */
    private function removeJobsUnits(): array
    {
        $installed = array_values(array_filter(
            Units::JOBS,
            fn (string $name): bool => $this->probe->exists(Units::SYSTEMD_DIR . '/' . $name)
        ));
        if ($installed === []) {
            return [];
        }
        $plan = [];
        if (in_array(Units::JOBS_TIMER, $installed, true)) {
            $plan[] = Action::run([$this->systemctl, 'disable', '--now', Units::JOBS_TIMER]);
        }
        foreach ($installed as $name) {
            $plan[] = Action::removeFile(Units::SYSTEMD_DIR . '/' . $name);
        }
        $plan[] = Action::run([$this->systemctl, 'daemon-reload']);

        return $plan;
    }

    /**
     * Stops and removes the timers and units and the installed binaries.
     * Every step runs even when an earlier one fails, so as much as possible
     * is removed.
     *
     * @return list<Action>
     */
    public function uninstall(): array
    {
        // The jobs units go too, whatever the job records say.
        $installed = array_values(array_filter(
            [...Units::ALL, ...Units::JOBS],
            fn (string $name): bool => $this->probe->exists(Units::SYSTEMD_DIR . '/' . $name)
        ));
        $timers = array_values(array_intersect([...Units::TIMERS, Units::JOBS_TIMER], $installed));
        $services = array_values(array_intersect([...Units::SERVICES, Units::JOBS_SERVICE], $installed));

        $plan = [];
        if ($timers !== []) {
            $plan[] = Action::run([$this->systemctl, 'disable', '--now', ...$timers], true);
        }
        if ($services !== []) {
            // A backup or check still running when the extension goes is stopped.
            $plan[] = Action::run([$this->systemctl, 'stop', ...$services], true);
        }
        foreach ($installed as $name) {
            $path = Units::SYSTEMD_DIR . '/' . $name;
            if ($this->probe->exists($path)) {
                $plan[] = Action::removeFile($path, true);
            }
        }
        $plan[] = Action::run([$this->systemctl, 'daemon-reload'], true);
        foreach (self::BINARIES as $target) {
            if ($this->probe->exists($target)) {
                $plan[] = Action::removeFile($target, true);
            }
        }
        if ($this->probe->exists(Paths::LIB_DIR)) {
            $plan[] = Action::removeDir(Paths::LIB_DIR, true, self::OWN_LIB_FILES);
        }
        $plan[] = Action::note(sprintf('kept %s and %s', Paths::ETC_DIR, Paths::STATE_DIR));

        return $plan;
    }

    /**
     * Checks both bundled binaries against SHA256SUMS before anything is
     * installed.
     *
     * @return array<string, string> name => sha256
     */
    public function verifiedBinaries(): array
    {
        $sumsPath = $this->binDir . '/' . self::SUMS_FILE;
        $sums = $this->probe->read($sumsPath);
        if ($sums === null) {
            throw new RuntimeException(sprintf('%s is missing; the package is incomplete', $sumsPath));
        }
        $expected = self::parseSums($sums);

        $out = [];
        foreach (array_keys(self::BINARIES) as $name) {
            if (!isset($expected[$name])) {
                throw new RuntimeException(sprintf('%s has no checksum for %s', $sumsPath, $name));
            }
            $path = $this->binDir . '/' . $name;
            $actual = $this->probe->sha256($path);
            if ($actual === null) {
                throw new RuntimeException(sprintf('%s is missing; the package is incomplete', $path));
            }
            if (!hash_equals($expected[$name], $actual)) {
                throw new RuntimeException(sprintf('%s does not match its checksum in %s; refusing to install it', $path, $sumsPath));
            }
            $out[$name] = $actual;
        }

        return $out;
    }

    /**
     * Parses `sha256sum` output: `<64 hex>  <name>` (or ` *<name>`) per line.
     *
     * @return array<string, string> name => lower-case sha256
     */
    public static function parseSums(string $sums): array
    {
        $out = [];
        foreach (preg_split('/\R/', $sums) ?: [] as $number => $line) {
            if (trim($line) === '') {
                continue;
            }
            if (preg_match('/^([0-9a-fA-F]{64}) [ *]([A-Za-z0-9._-]+)$/D', $line, $m) !== 1) {
                throw new RuntimeException(sprintf('SHA256SUMS line %d is not "<sha256>  <file>"', $number + 1));
            }
            if (isset($out[$m[2]])) {
                throw new RuntimeException(sprintf('SHA256SUMS lists %s twice', $m[2]));
            }
            $out[$m[2]] = strtolower($m[1]);
        }

        return $out;
    }

    /**
     * The first of $candidates that exists, for tools whose location differs
     * between distributions (Plesk runs the scripts with a minimal PATH).
     *
     * @param list<string> $candidates absolute paths
     */
    public static function findTool(Probe $probe, array $candidates): string
    {
        foreach ($candidates as $path) {
            if ($probe->exists($path)) {
                return $path;
            }
        }

        throw new RuntimeException(sprintf('none of %s exists', implode(', ', $candidates)));
    }

    /** The host name for the SSH key's comment, reduced to safe characters. */
    private static function commentHost(string $serverId): string
    {
        $host = preg_replace('/[^a-z0-9.-]/', '', strtolower($serverId)) ?? '';

        return $host === '' ? 'localhost' : $host;
    }
}
