<?php

declare(strict_types=1);

namespace Noiz\Relical;

/**
 * Every fixed path and command the extension uses, in one place.
 *
 * None of these come from settings: the administrator chooses the
 * destination and retention, never where Relical keeps its keys or which
 * binary runs as root.
 */
final class Paths
{
    public const EXTENSION_ID = 'relical';

    public const PLESK = '/usr/sbin/plesk';

    /**
     * The extension's root entry point, shipped in the package's sbin/.
     * Plesk installs it as <PRODUCT_ROOT_D>/admin/sbin/modules/relical/
     * relical-root and links <PRODUCT_ROOT_D>/admin/bin/modules/relical/
     * relical-root to its setuid mod_wrapper, which runs it as root for the
     * panel user (the path pm_ApiCli::callSbin() runs). `plesk bin
     * extension --exec` cannot be used for root work: it runs every script
     * as the panel user (psaadm), even when root starts it (Plesk 18.0.81).
     */
    public const ROOT_SCRIPT = 'relical-root';

    /** Plesk's install root: Debian and Ubuntu, then RHEL-like systems. */
    public const PRODUCT_ROOTS = ['/opt/psa', '/usr/local/psa'];

    public const LIB_DIR = '/usr/local/lib/relical';
    public const RELICAL_BIN = self::LIB_DIR . '/relical';
    public const RESTIC_BIN = self::LIB_DIR . '/restic';

    public const ETC_DIR = '/etc/relical';
    public const CONFIG = self::ETC_DIR . '/config.json';
    public const KEYS_DIR = self::ETC_DIR . '/keys';
    public const SSH_DIR = self::ETC_DIR . '/ssh';
    public const SSH_KEY = self::SSH_DIR . '/id_ed25519';
    public const KNOWN_HOSTS = self::SSH_DIR . '/known_hosts';
    public const MYSQL_CNF = self::ETC_DIR . '/mysql.cnf';
    /** Held around reading the input of config.json and writing it (ConfigFiles::locked()). */
    public const CONFIG_LOCK = self::ETC_DIR . '/config.lock';
    /** The 0.2.x configuration, kept once by the upgrade to 0.3.0 for a rollback. */
    public const CONFIG_PRE_030 = self::CONFIG . '.pre-0.3.0';
    /** The mirror of pm_Settings, which outlives an uninstall (PanelSettingsMirror). */
    public const PANEL_SETTINGS = self::ETC_DIR . '/panel-settings.json';
    /** The archive keys and binding records; the core writes into it, the installer only creates it. */
    public const ARCHIVE_KEYS_DIR = self::KEYS_DIR . '/archive';
    /** The per-subscription settings files (SubscriptionSettings), `<Plesk subscription id>.json`. */
    public const SUBSCRIPTION_SETTINGS_DIR = self::ETC_DIR . '/subscriptions';
    /** The per-domain records (DomainSettings), `<domain GUID>.json`. */
    public const DOMAIN_SETTINGS_DIR = self::ETC_DIR . '/domains';
    /** The destination records (DestinationStore), `<destination id>.json`. */
    public const DESTINATIONS_DIR = self::ETC_DIR . '/destinations';
    /** The backup job records (BackupJobStore), `<job id>.json`. */
    public const BACKUP_JOBS_DIR = self::ETC_DIR . '/jobs';
    /** The issued-ids ledger (BackupJobStore): the highest job number ever given, so no id is given twice. */
    public const JOB_IDS = self::ETC_DIR . '/ids.json';

    public const STATE_DIR = '/var/lib/relical';
    /**
     * Webspace id => last seen name, kept by inventory.php to report renames
     * (a file, because pm_Settings values are capped at 5,000 characters).
     */
    public const KNOWN_NAMES = self::STATE_DIR . '/inventory-names.json';
    /** The core's log of each run (core Task 5) and its run lock. */
    public const LOG = self::STATE_DIR . '/relical.log';
    public const LOCK = self::STATE_DIR . '/relical.lock';
    /** The last failed Relical service, written by notify.php, shown on the settings page. */
    public const LAST_FAILURE = self::STATE_DIR . '/last-failure.json';
    /** The core's record of the last verified key escrow upload (escrow.Record), shown on the settings page. */
    public const ESCROW_RECORD = self::STATE_DIR . '/escrow.json';
    /** The usage document the core writes (contract 4.5), read by control.php and usage.php. */
    public const USAGE = self::STATE_DIR . '/usage.json';
    /** The extension's audit trail of settings writes and control calls (PanelAudit). */
    public const PANEL_AUDIT = self::STATE_DIR . '/panel/audit.jsonl';
    /** The control interface's refusals of sessions that are not an administrator's, apart from PANEL_AUDIT (ApiOps). */
    public const PANEL_AUDIT_DENIED = self::STATE_DIR . '/panel/audit-denied.jsonl';

    /** When notify.php last mailed each service's failures, and which (Notify::markSent()). */
    public const NOTIFY_SENT = self::STATE_DIR . '/notify-sent.json';
    /** The core's archive state, one directory per archive. */
    public const ARCHIVE_STATE_DIR = self::STATE_DIR . '/archive';
    /** Restored folders the archive leaves alone, written by restores. */
    public const EXEMPT_DIR = self::ARCHIVE_STATE_DIR . '/exempt';
    /** The per-mailbox locks of removal and mail restores, and each backup job's run lock (jobLock()). */
    public const LOCKS_DIR = self::STATE_DIR . '/locks';
    /** A backup job's run lock is LOCKS_DIR/job-<job id>.lock (core/internal/job/jobs.go JobLock). */
    public const JOB_LOCK_PREFIX = 'job-';
    public const JOB_LOCK_SUFFIX = '.lock';
    /**
     * Which subscriptions each job takes, and when each member was first
     * missed (JobMembers; the hour rule, rule 4), kept by inventory.php.
     */
    public const JOB_MEMBERS = self::STATE_DIR . '/job-members.json';
    /**
     * Held from the read of JOB_MEMBERS to its write (JobMembers::update()).
     * Not under LOCKS_DIR, whose job-*.lock files are the job run locks
     * RunLocks and DestinationUse read.
     */
    public const JOB_MEMBERS_LOCK = self::STATE_DIR . '/job-members.lock';
    /**
     * The core's record of the subscriptions each job has backed up: job id
     * => subscription name => time of the last backup that made a snapshot
     * (core/internal/job/jobs.go). The extension reads it, never writes it.
     */
    public const JOB_COPIES = self::STATE_DIR . '/jobs-copied.json';
    /** The extension's own state: the audit of settings changes and control calls. */
    public const PANEL_STATE_DIR = self::STATE_DIR . '/panel';
    /** The recovery record (RecoveryRecord; written from slice 6). */
    public const RECOVERY = self::ETC_DIR . '/recovery.json';
    /** The server-wide settings record of the Settings tab (ServerSettingsRecord; written from slice 7). */
    public const SERVER_SETTINGS = self::ETC_DIR . '/settings.json';
    /** The held items (HeldItem), `<held id>.json` (written from slice 8). */
    public const HELD_DIR = self::ETC_DIR . '/held';
    /** The users' own schedules (OwnSchedule), `<subscription GUID>.json` (written from slice 13). */
    public const OWN_DIR = self::ETC_DIR . '/own';
    /** The run record (RunRecord), one line per finished run (written from slice 7). */
    public const RUNS = self::STATE_DIR . '/runs.jsonl';

    public const DOVEADM_BIN = '/usr/bin/doveadm';

    /** Where the OpenSSH tools may be (Plesk runs scripts with a minimal PATH). */
    public const SSH_KEYSCAN = ['/usr/bin/ssh-keyscan', '/bin/ssh-keyscan'];
    public const SFTP = ['/usr/bin/sftp', '/bin/sftp'];
    public const SYSTEMCTL = ['/usr/bin/systemctl', '/bin/systemctl'];
    public const SYSTEMD_RUN = ['/usr/bin/systemd-run', '/bin/systemd-run'];
    public const SSH_KEYGEN = ['/usr/bin/ssh-keygen', '/bin/ssh-keygen'];
    public const MAILBOX_PATTERN = '/var/qmail/mailnames/{domain}/{mailbox}/Maildir';
    public const FILES_ROOT = '/var/www/vhosts';
    public const MAIL_ROOT = '/var/qmail/mailnames';

    /** Plesk's MySQL admin password (root-only, read by write-config.php). */
    public const PSA_SHADOW = '/etc/psa/.psa.shadow';

    /** The name the core reserves for the Plesk configuration repository. */
    public const SERVER_REPO = '_server';

    /**
     * The pinned host key of one destination record: its own known_hosts
     * file beside the 0.3.0 destination's KNOWN_HOSTS, so pinning one
     * destination never rewrites another's.
     */
    public static function destinationKnownHosts(string $id): string
    {
        return self::SSH_DIR . '/known_hosts.' . DestinationRecord::id($id);
    }

    /**
     * The lock a run of backup job $id holds while it runs (the core takes
     * it before relical.lock; running.php reads it).
     *
     * @throws \InvalidArgumentException when $id is not a job id
     */
    public static function jobLock(string $id): string
    {
        if (preg_match(BackupJobRules::ID, $id) !== 1) {
            throw new \InvalidArgumentException('a job id is "j" and 1 to 31 of a-z, 0-9 and "-"');
        }

        return self::LOCKS_DIR . '/' . self::JOB_LOCK_PREFIX . $id . self::JOB_LOCK_SUFFIX;
    }

    /**
     * Where a backup job's Run now started without systemd keeps the
     * core's stderr (Command::jobRun()), replaced at each such start, so a
     * start the core refuses before it writes the run log still says why.
     *
     * @throws \InvalidArgumentException when $id is not a job id
     */
    public static function jobRunLog(string $id): string
    {
        if (preg_match(BackupJobRules::ID, $id) !== 1) {
            throw new \InvalidArgumentException('a job id is "j" and 1 to 31 of a-z, 0-9 and "-"');
        }

        return self::STATE_DIR . '/job-run-' . $id . '.log';
    }

    /**
     * Plesk's install root: PRODUCT_ROOT_D when it is a plain absolute path
     * holding admin/sbin/mod_wrapper, else the first of PRODUCT_ROOTS that
     * holds it, else /opt/psa. A PRODUCT_ROOT_D with any other character is
     * ignored.
     *
     * @param ?string                 $productRoot PRODUCT_ROOT_D when defined
     * @param ?callable(string): bool $exists      is_file, replaceable in tests
     */
    public static function productRootOf(?string $productRoot, ?callable $exists = null): string
    {
        $exists ??= static fn (string $path): bool => is_file($path);
        $candidates = self::PRODUCT_ROOTS;
        if ($productRoot !== null && preg_match('#^/[A-Za-z0-9._/-]+$#D', $productRoot) === 1 && !str_contains($productRoot, '..')) {
            array_unshift($candidates, rtrim($productRoot, '/'));
        }
        foreach ($candidates as $root) {
            if ($exists($root . '/admin/sbin/mod_wrapper')) {
                return $root;
            }
        }

        return self::PRODUCT_ROOTS[0];
    }

    /** productRootOf() for this process (Plesk's PHP defines PRODUCT_ROOT_D), resolved once. */
    public static function productRoot(): string
    {
        static $resolved = null;

        return $resolved ??= self::productRootOf(defined('PRODUCT_ROOT_D') ? (string) constant('PRODUCT_ROOT_D') : null);
    }

    /**
     * The command that runs a root script as root from the panel user:
     * the mod_wrapper link Plesk makes for sbin/relical-root. Argv form, so
     * nothing is parsed by a shell.
     *
     * @return list<string>
     */
    public static function rootCommand(?string $productRoot = null): array
    {
        return [($productRoot ?? self::productRoot()) . '/admin/bin/modules/' . self::EXTENSION_ID . '/' . self::ROOT_SCRIPT];
    }

    /**
     * relical-root itself, for a caller that already is root (the core's
     * inventory command, an administrator's shell).
     */
    public static function rootScript(?string $productRoot = null): string
    {
        return ($productRoot ?? self::productRoot()) . '/admin/sbin/modules/' . self::EXTENSION_ID . '/' . self::ROOT_SCRIPT;
    }

    /**
     * How the core asks this extension for the inventory: it runs this as
     * root and reads the JSON on stdout. Not `plesk bin extension --exec`,
     * which would run inventory.php as the panel user and mixes its stderr
     * into stdout.
     *
     * @return list<string>
     */
    public static function inventoryCommand(?string $productRoot = null): array
    {
        return [self::rootScript($productRoot), 'inventory.php'];
    }

    /**
     * The configuration-only server backup; `{output}` is replaced by the
     * core with its staging file.
     *
     * @return list<string>
     */
    public static function panelConfigCommand(): array
    {
        return [
            self::PLESK, 'bin', 'pleskbackup', '--server',
            '-exclude-mail', '-exclude-files', '-exclude-databases', '-exclude-logs',
            '-include-server-settings', '-output-file', '{output}',
        ];
    }

    /**
     * One subscription's configuration, written to a file, for a job's
     * configuration part: the core replaces the argument `{subscription}`
     * with the subscription's name and `{output}` with a file in its own
     * root-only staging folder, backs that file up into the subscription's
     * repository and removes it. Not `-output-file stdout`: Plesk then
     * leaves a readable copy of the dump in its own temporary folder.
     *
     * @return list<string>
     */
    public static function subscriptionConfigCommand(): array
    {
        return [
            self::PLESK, 'bin', 'pleskbackup', '--domains-name', '{subscription}',
            '-exclude-mail', '-exclude-files', '-exclude-databases', '-exclude-logs',
            '-output-file', '{output}',
        ];
    }
}
