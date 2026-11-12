<?php

declare(strict_types=1);

namespace Noiz\Relical;

use InvalidArgumentException;
use RuntimeException;

/**
 * Renders the extension's systemd units from the templates in
 * plib/resources/systemd/.
 *
 * Pure apart from loadTemplates(). The nightly backup timer runs at the
 * `backup_time` setting (HH:MM, server local time); the weekly check runs on
 * Sunday twelve hours later, so it cannot start while that night's backup
 * still holds the repository lock. The archive run is hourly and the key
 * escrow upload daily at 05:30; their units have no placeholder and equal
 * packaging/systemd/ but for the OnFailure= notice, which only the
 * extension has. The jobs timer (JOBS) starts `backup --due` every 15
 * minutes; it has no placeholder either, and is installed only while a
 * backup job exists (Installer::unitActions()).
 */
final class Units
{
    public const SYSTEMD_DIR = '/etc/systemd/system';

    public const BACKUP_SERVICE = 'relical-backup.service';
    public const BACKUP_TIMER = 'relical-backup.timer';
    public const CHECK_SERVICE = 'relical-check.service';
    public const CHECK_TIMER = 'relical-check.timer';
    /** The hourly email archive run (`archive --due`, plan 5.8). */
    public const ARCHIVE_SERVICE = 'relical-archive.service';
    public const ARCHIVE_TIMER = 'relical-archive.timer';
    /** The daily key escrow upload (`escrow`). */
    public const ESCROW_SERVICE = 'relical-escrow.service';
    public const ESCROW_TIMER = 'relical-escrow.timer';
    /** Started by every service on failure (OnFailure=); runs notify.php. */
    public const NOTIFY_SERVICE = 'relical-notify@.service';
    /** The jobs timer: `backup --due` every 15 minutes (contract 0.4.0, "The jobs timer"). */
    public const JOBS_SERVICE = 'relical-jobs.service';
    public const JOBS_TIMER = 'relical-jobs.timer';

    /**
     * Every unit the extension installs, and so every unit uninstall
     * removes: exactly the templates in plib/resources/systemd/.
     */
    public const ALL = [
        self::BACKUP_SERVICE, self::BACKUP_TIMER,
        self::CHECK_SERVICE, self::CHECK_TIMER,
        self::ARCHIVE_SERVICE, self::ARCHIVE_TIMER,
        self::ESCROW_SERVICE, self::ESCROW_TIMER,
        self::NOTIFY_SERVICE,
    ];
    public const SERVICES = [self::BACKUP_SERVICE, self::CHECK_SERVICE, self::ARCHIVE_SERVICE, self::ESCROW_SERVICE];
    public const TIMERS = [self::BACKUP_TIMER, self::CHECK_TIMER, self::ARCHIVE_TIMER, self::ESCROW_TIMER];

    /**
     * The jobs units: rendered with ALL, but kept out of ALL, SERVICES and
     * TIMERS, which every install writes and enables. They are installed
     * while a backup job exists and removed when none does (Installer), and
     * uninstall removes them always.
     */
    public const JOBS = [self::JOBS_SERVICE, self::JOBS_TIMER];

    /**
     * What each service is called on the settings page and in the failure
     * mail (Overview::headline, Notify::message): one map, so no service
     * can borrow another's name.
     */
    public const LABELS = [
        self::BACKUP_SERVICE => 'the nightly backup',
        self::CHECK_SERVICE => 'the weekly check',
        self::ARCHIVE_SERVICE => 'an email archive run',
        self::ESCROW_SERVICE => 'the key escrow upload',
        self::JOBS_SERVICE => 'the scheduled backup jobs',
    ];

    public const DEFAULT_ROOT_SCRIPT = '/opt/psa/admin/sbin/modules/relical/relical-root';

    private const TIME = '/^([01][0-9]|2[0-3]):([0-5][0-9])$/D';

    /**
     * @param array<string, string> $templates unit name => template, exactly ALL and JOBS
     * @return array<string, string> unit name => rendered unit, in ALL's order, then JOBS
     */
    public static function renderAll(array $templates, string $backupTime, string $rootScript = self::DEFAULT_ROOT_SCRIPT): array
    {
        $names = array_keys($templates);
        sort($names);
        $want = [...self::ALL, ...self::JOBS];
        sort($want);
        if ($names !== $want) {
            throw new InvalidArgumentException('the unit templates must be exactly ' . implode(', ', [...self::ALL, ...self::JOBS]));
        }
        $out = [];
        foreach ([...self::ALL, ...self::JOBS] as $name) {
            $out[$name] = self::render($templates[$name], $backupTime, $rootScript);
        }

        return $out;
    }

    /** @param string $rootScript relical-root as root runs it (Paths::rootScript()) */
    public static function render(string $template, string $backupTime, string $rootScript = self::DEFAULT_ROOT_SCRIPT): string
    {
        if (preg_match('#^/[A-Za-z0-9._/-]+$#D', $rootScript) !== 1 || str_contains($rootScript, '..')) {
            throw new InvalidArgumentException('the root script must be a plain absolute path');
        }
        $unit = strtr($template, [
            '{backup_time}' => self::time($backupTime),
            '{check_time}' => self::checkTime($backupTime),
            '{root_script}' => $rootScript,
        ]);

        if (preg_match('/\{[a-z_]+\}/', $unit, $m) === 1) {
            throw new InvalidArgumentException(sprintf('the unit has an unknown placeholder %s', $m[0]));
        }
        foreach (preg_split('/\R/', $unit) ?: [] as $line) {
            if (preg_match('/^\s*(Exec[A-Za-z]*)\s*=\s*(.*)$/', $line, $m) === 1 && !str_starts_with($m[2], '/')) {
                throw new InvalidArgumentException(sprintf('%s must run an absolute path', $m[1]));
            }
        }

        return $unit;
    }

    /**
     * A backup job's Run now unit: a transient service (systemd-run, never
     * a file the extension installs) named after the job, so systemd
     * refuses a second start of the same job while one runs.
     */
    public const JOB_SERVICE_PREFIX = 'relical-job-';

    /** @throws InvalidArgumentException when $id is not a job id (BackupJobRules::ID) */
    public static function jobService(string $id): string
    {
        if (preg_match(BackupJobRules::ID, $id) !== 1) {
            throw new InvalidArgumentException('a job id is "j" and 1 to 31 of a-z, 0-9 and "-"');
        }

        return self::JOB_SERVICE_PREFIX . $id . '.service';
    }

    /** The job id of a Run now unit, or null when $unit is not one. */
    public static function jobOfService(string $unit): ?string
    {
        if (!str_starts_with($unit, self::JOB_SERVICE_PREFIX) || !str_ends_with($unit, '.service')) {
            return null;
        }
        $id = substr($unit, strlen(self::JOB_SERVICE_PREFIX), -strlen('.service'));

        return preg_match(BackupJobRules::ID, $id) === 1 ? $id : null;
    }

    /**
     * Whether $unit is one of SERVICES, the jobs service or a backup job's
     * Run now unit: the failures notify.php reports.
     */
    public static function isService(string $unit): bool
    {
        return in_array($unit, self::SERVICES, true) || $unit === self::JOBS_SERVICE || self::jobOfService($unit) !== null;
    }

    /** @throws InvalidArgumentException for a unit that is not one of SERVICES, the jobs service or a job's Run now unit */
    public static function label(string $service): string
    {
        $job = self::jobOfService($service);
        if ($job !== null) {
            return 'backup job ' . $job;
        }
        if (!isset(self::LABELS[$service])) {
            throw new InvalidArgumentException(sprintf('%s is not a Relical service', $service));
        }

        return self::LABELS[$service];
    }

    /** The weekly check's time: twelve hours after the backup time. */
    public static function checkTime(string $backupTime): string
    {
        [$hour, $minute] = explode(':', self::time($backupTime));

        return sprintf('%02d:%s', ((int) $hour + 12) % 24, $minute);
    }

    /** @return array<string, string> unit name => template, of ALL and JOBS */
    public static function loadTemplates(string $dir): array
    {
        $out = [];
        foreach ([...self::ALL, ...self::JOBS] as $name) {
            $content = @file_get_contents($dir . '/' . $name);
            if ($content === false) {
                throw new RuntimeException(sprintf('could not read the unit template %s/%s', $dir, $name));
            }
            $out[$name] = $content;
        }

        return $out;
    }

    private static function time(string $time): string
    {
        if (preg_match(self::TIME, $time) !== 1) {
            throw new InvalidArgumentException('backup time must be HH:MM (24-hour)');
        }

        return $time;
    }
}
