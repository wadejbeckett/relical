<?php

declare(strict_types=1);

namespace Noiz\Relical;

use InvalidArgumentException;

/**
 * The allowlisted pass-through from cli.php to the core binary.
 *
 * It accepts exactly the commands and flags of the CLI contract, validates
 * every value, and builds the argv array that cli.php hands to proc_open
 * (array form: no shell ever parses it):
 *
 *     /usr/local/lib/relical/relical -config /etc/relical/config.json <command> <flags>
 *
 * Flags are written `--name value`; boolean flags (BOOL_FLAGS, such as
 * `--all` or `--dry-run`) take no value; next-runs' `--runs` and `--keep`
 * take one JSON object each, checked key by key before it is passed on
 * unchanged. The commands and their flags are
 * the core's own table (`relical commands`, the fixture
 * tests/fixtures/core-commands.json), less the two key commands the panel
 * never runs (NOT_FROM_PANEL); CommandTest compares them.
 */
final class Command
{
    public const UNITS = ['mail', 'files', 'db', 'panel-config'];

    /**
     * The root scripts the screens run through sbin/relical-root
     * (Paths::rootCommand()), and the arguments each takes. cli.php takes
     * what parse() accepts. relical-root also runs inventory.php,
     * post-install.php and pre-uninstall.php, which the screens never do.
     */
    public const SCRIPTS = [
        'cli.php', 'write-config.php', 'install-timers.php', 'overview.php',
        'hostkey.php', 'probe.php', 'log-tail.php', 'running.php',
        'restore-run.php', 'restore-result.php', 'restore-running.php',
        'restore-read.php', 'cache-clear.php', 'run-all.php',
        'subscription-settings.php', 'archive-job.php', 'archive-read.php',
        'escrow-run.php', 'control.php', 'usage.php', 'destinations.php',
        'jobs.php', 'job-run.php', 'coverage.php',
    ];

    /** coverage.php's operations (Command::coverageArgs()). */
    public const COVERAGE_OPERATIONS = ['count', 'list', 'choices'];
    /** The kinds coverage.php counts and lists: the radios of Add a job (BackupJobsView::COVERS_MODES). */
    public const COVERAGE_KINDS = ['server', 'switched_on', 'plans', 'clients', 'subscriptions'];
    /** The pickers coverage.php gives the items of; `except` takes a kind after it. */
    public const COVERAGE_PICKERS = ['plans', 'clients', 'subscriptions', 'except'];
    /** coverage.php's flags, each with one GUID, and the list each fills. */
    public const COVERAGE_FLAGS = ['--plan' => 'plans', '--client' => 'clients', '--subscription' => 'subscriptions', '--except' => 'except'];

    /**
     * jobs.php's operations and what each takes after the operation
     * (Command::jobsArgs()).
     */
    public const JOB_OPERATIONS = [
        'list' => [],
        'get' => ['id'],
        'add' => ['login', 'json'],
        'set' => ['id', 'login', 'json'],
        'turn-off' => ['id', 'login', 'json'],
        'turn-on' => ['id', 'login', 'json'],
    ];

    /**
     * destinations.php's operations and what each takes after the
     * operation (Command::destinationsArgs()).
     */
    public const DESTINATION_OPERATIONS = [
        'list' => [],
        'get' => ['id'],
        'scan' => ['json'],
        'test' => ['json'],
        'test-saved' => ['id', 'login'],
        'add' => ['login', 'json'],
        'set' => ['id', 'login', 'json'],
    ];

    /**
     * subscription-settings.php's operations and what each takes after the
     * operation: a subscription id or a domain GUID, then, for a write, the
     * login acting and the JSON payload of its section.
     */
    public const SETTINGS_OPERATIONS = [
        'get' => 'id',
        'set-admin' => 'id',
        'set-client' => 'id',
        'get-domain' => 'guid',
        'set-admin-domain' => 'guid',
        'set-client-domain' => 'guid',
    ];

    /** restore-run.php's marker for a restore an administrator started (not held to the daily limit). */
    public const ADMIN_FLAG = '--admin';

    /**
     * restore-run.php's first argument when the screens only ask whether it
     * accepts a start (through relical-root, as the start itself will run),
     * before they start it detached.
     */
    public const CHECK_FLAG = '--check';

    /** The units a customer restores (the panel configuration is the administrator's). */
    public const CUSTOMER_UNITS = ['mail', 'files', 'db'];

    private const SNAPSHOT = '/^(latest|[0-9a-f]{8,64})$/D';
    /** A snapshot id only: what the core's ls needs (it refuses "latest"). */
    private const SNAPSHOT_ID = '/^[0-9a-f]{8,64}$/D';
    private const MAILBOX = '/^[a-z0-9][a-z0-9._+-]{0,63}$/D';
    private const DATABASE = '/^[A-Za-z0-9_$][A-Za-z0-9_$-]{0,63}$/D';
    private const SUBSET = '/^(100|[1-9][0-9]?)%$/D';
    /** A restore's reference: its start time (UTC, YYYYmmddHHMMSS) and 96 random bits. */
    private const RESTORE_ID = '/^[0-9]{14}-[0-9a-f]{24}$/D';

    /**
     * Every command the panel may run and the flags each takes, in the
     * core's order (commandFlags in core/cmd/relical/main.go). A flag
     * outside its command's list is refused before anything else is read.
     */
    public const COMMANDS = [
        'version' => [],
        'inventory' => [],
        'status' => ['job'],
        'report' => [],
        'commands' => [],
        'mailboxes' => ['subscription'],
        'backup' => ['subscription', 'all', 'unit', 'no-forget', 'job', 'due'],
        'forget' => ['subscription', 'all', 'job'],
        'check' => ['subscription', 'all', 'read-data-subset'],
        'snapshots' => ['subscription', 'unit', 'job'],
        'ls' => ['subscription', 'snapshot', 'path', 'job'],
        'restore' => ['subscription', 'unit', 'domain', 'mailbox', 'snapshot', 'folder', 'path', 'database', 'job'],
        'adopt' => ['subscription'],

        'archive' => ['due', 'domain', 'archive', 'no-remove', 'dry-run'],
        'archive-status' => ['domain', 'archive'],
        'archive-list' => ['held'],
        'archive-points' => ['domain', 'archive', 'from'],
        'archive-restore' => ['domain', 'archive', 'from', 'into', 'folder-guid', 'as-at', 'since', 'before', 'request', 'ignore-quota', 'other-account-ok', 'confirm-account'],
        'archive-cleanup' => ['domain', 'mailbox', 'before', 'dry-run', 'plan', 'confirm'],
        'archive-rebuild' => ['domain', 'archive', 'dry-run'],
        'archive-repair' => ['archive', 'dry-run', 'actor'],
        'archive-ack' => ['archive', 'alarm', 'actor'],
        'archive-adopt' => ['archive', 'domain', 'confirm', 'actor', 'other-account-ok', 'confirm-account'],
        'archive-purge' => ['archive', 'dry-run', 'confirm', 'actor', 'live-name-ok', 'due'],
        'escrow' => ['dry-run'],
        'usage' => ['write'],
        'next-runs' => ['runs', 'keep'],
    ];

    /**
     * The flags that take no value. The core defines every flag on one
     * FlagSet, so a flag is boolean in every command or in none.
     */
    public const BOOL_FLAGS = [
        'all', 'no-forget', 'due', 'dry-run', 'no-remove', 'held',
        'ignore-quota', 'live-name-ok', 'other-account-ok', 'write',
    ];

    /**
     * Core commands the panel never runs, and why. They are for the
     * administrator's own computer (design 7): the extension never generates
     * or shows a secret key, and nothing from the web names a file for root
     * to read or a directory for root to write.
     */
    public const NOT_FROM_PANEL = [
        'escrow-decrypt' => 'it reads an identity and a bundle and writes the keys to a directory; run it on your own computer',
        'escrow-keygen' => 'it prints a secret key; generate the key pair on your own computer',
    ];

    /**
     * The validator of each value flag of the archive, escrow and usage
     * commands (design 4.3), of `--job` (contract 0.4.0) and of next-runs'
     * `--runs` and `--keep` (contract 0.4.0, slice 3, a job's runs and keep
     * as one JSON object); the core checks the same patterns and rules.
     * Every value is ASCII, and none can start with "-".
     */
    private const VALIDATORS = [
        'archive' => 'archiveId',
        'domain' => 'domain',
        'from' => 'mailboxNumber',
        'into' => 'login',
        'folder-guid' => 'folderGuid',
        'as-at' => 'runId',
        'since' => 'unixSeconds',
        'before' => 'unixSeconds',
        'request' => 'restoreId',
        'actor' => 'actor',
        'alarm' => 'alarmId',
        'plan' => 'planId',
        'confirm' => 'domain',
        'confirm-account' => 'confirmAccount',
        'mailbox' => 'mailbox',
        'job' => 'backupJobId',
        'runs' => 'runsJson',
        'keep' => 'keepJson',
    ];

    private const ARCHIVE_ID = '/^a[0-9a-f]{16}$/D';
    private const MAILBOX_NUMBER = '/^[1-9][0-9]{0,8}$/D';
    private const FOLDER_GUID = '/^[0-9a-f]{32}$/D';
    private const RUN_ID = '/^r[0-9]{8}T[0-9]{6}Z-[0-9a-f]{6}$/D';
    private const UNIX_SECONDS = '/^[0-9]{9,11}$/D';
    private const PLAN_ID = '/^p[0-9a-f]{16}$/D';
    private const ALARM_ID = '/^al[0-9a-f]{12}$/D';
    /** A panel login: the actor of an archive command, and the previous owner account typed again. */
    private const ACCOUNT = '/^[A-Za-z0-9][A-Za-z0-9._@+-]{0,99}$/D';
    /** A long task of the panel (archive-job.php), see taskId(). */
    private const TASK_ID = '/^j[0-9]{8}T[0-9]{6}Z-[0-9a-f]{6}$/D';
    /** The longest --runs or --keep value next-runs takes, in bytes. */
    private const JSON_FLAG_MAX = 512;
    /** The keys of next-runs' --keep: a job's keep, years included (contract 0.4.0, slice 3). */
    private const KEEP_KEYS = ['hourly', 'daily', 'weekly', 'monthly', 'yearly', 'last', 'everything'];
    /** The highest count of a Keep row, as the core's config.MaxKeepCount. */
    private const KEEP_MAX_COUNT = 999;
    /** A backup job's id (the config's jobs[].id, `backup --job`), as the core's config.ValidJobID. */
    private const BACKUP_JOB_ID = '/^j[a-z0-9-]{1,31}$/D';

    /** @var list<string> */
    private array $argv;

    /** @param list<string> $argv */
    private function __construct(array $argv)
    {
        $this->argv = $argv;
    }

    /**
     * @param list<string> $args the arguments after the script name
     * @throws InvalidArgumentException naming what was refused
     */
    public static function parse(array $args): self
    {
        $args = array_values(array_map('strval', $args));
        if ($args === []) {
            throw new InvalidArgumentException('no command given');
        }
        $command = array_shift($args);
        if (array_key_exists($command, self::NOT_FROM_PANEL)) {
            throw new InvalidArgumentException(sprintf('the panel never runs %s: %s', $command, self::NOT_FROM_PANEL[$command]));
        }
        if (!array_key_exists($command, self::COMMANDS)) {
            throw new InvalidArgumentException(sprintf('command "%s" is not allowed', self::printable($command)));
        }
        $flags = self::flags($args);
        self::only($flags, self::COMMANDS[$command]);

        switch ($command) {
            case 'backup':
                if (array_key_exists('due', $flags)) {
                    // The jobs whose time has come (the jobs timer), as
                    // the core takes it: no other flag.
                    self::only($flags, ['due']);
                    $out = ['--due'];
                    break;
                }
                if (array_key_exists('job', $flags)) {
                    // A job's run, on its own, as the core takes it: its
                    // forget follows unless --no-forget is given.
                    $out = self::emit('job', self::required($flags, 'job', [self::class, self::VALIDATORS['job']]));
                    if (array_key_exists('no-forget', $flags)) {
                        $out[] = '--no-forget';
                    }
                    self::only($flags, ['job', 'no-forget']);
                    break;
                }
                $out = self::target($flags);
                $unit = self::optional($flags, 'unit', [self::class, 'unit']);
                self::unitFitsTarget('backup', $flags, $unit);
                $out = array_merge($out, self::emit('unit', $unit));
                if (array_key_exists('no-forget', $flags)) {
                    // As the core: retention is only applied after backup --all.
                    if (!array_key_exists('all', $flags)) {
                        throw new InvalidArgumentException('--no-forget is for backup --all');
                    }
                    $out[] = '--no-forget';
                }
                self::only($flags, ['subscription', 'all', 'unit', 'no-forget']);
                break;

            case 'forget':
                if (array_key_exists('job', $flags)) {
                    // One job's forget, on its own, as the core takes it.
                    $out = self::emit('job', self::required($flags, 'job', [self::class, self::VALIDATORS['job']]));
                    self::only($flags, ['job']);
                    break;
                }
                $out = self::target($flags);
                self::only($flags, ['subscription', 'all']);
                break;

            case 'check':
                $out = self::target($flags);
                $out = array_merge($out, self::emit('read-data-subset', self::optional($flags, 'read-data-subset', [self::class, 'subset'])));
                self::only($flags, ['subscription', 'all', 'read-data-subset']);
                break;

            case 'mailboxes':
            case 'adopt':
                // A subscription's own repository, never _server.
                $out = self::emit('subscription', self::required($flags, 'subscription', [self::class, 'domain']));
                self::only($flags, ['subscription']);
                break;

            case 'snapshots':
                $out = self::emit('subscription', self::required($flags, 'subscription', [self::class, 'subscription']));
                $unit = self::optional($flags, 'unit', [self::class, 'unit']);
                self::unitFitsTarget('snapshots', $flags, $unit);
                $out = array_merge($out, self::emit('unit', $unit), self::jobFlag($flags));
                self::only($flags, ['subscription', 'unit', 'job']);
                break;

            case 'ls':
                $out = array_merge(
                    self::emit('subscription', self::required($flags, 'subscription', [self::class, 'subscription'])),
                    self::emit('snapshot', self::required($flags, 'snapshot', [self::class, 'snapshotId'])),
                    self::emit('path', self::optional($flags, 'path', [self::class, 'path'])),
                    self::jobFlag($flags)
                );
                self::only($flags, ['subscription', 'snapshot', 'path', 'job']);
                // As the core refuses it: _server snapshots hold one file.
                if ($flags['subscription'] === Paths::SERVER_REPO && array_key_exists('path', $flags)) {
                    throw new InvalidArgumentException('_server snapshots hold one file; ls takes no --path for them');
                }
                break;

            case 'restore':
                $out = self::restore($flags);
                break;

            case 'status':
                $out = self::jobFlag($flags);
                self::only($flags, ['job']);
                break;

            case 'next-runs':
                // The next runs of a Runs not saved yet, and what a year
                // of them keeps: read-only, no file, no restic.
                $out = array_merge(
                    self::emit('runs', self::required($flags, 'runs', [self::class, self::VALIDATORS['runs']])),
                    self::emit('keep', self::optional($flags, 'keep', [self::class, self::VALIDATORS['keep']]))
                );
                self::only($flags, ['runs', 'keep']);
                break;

            case 'report':
            case 'inventory':
            case 'version':
            case 'commands':
                $out = [];
                self::only($flags, []);
                break;

            default:
                self::archiveRules($command, $flags);
                $out = self::ordered($command, $flags);
        }

        return new self(array_merge(
            [Paths::RELICAL_BIN, '-config', Paths::CONFIG, $command],
            $out
        ));
    }

    /** @return list<string> the argv for proc_open, binary first */
    public function argv(): array
    {
        return $this->argv;
    }

    /**
     * Validates a root script's arguments (each script calls this on its own
     * argv as well, after RootArgs::decode()): cli.php as parse() does,
     * hostkey.php `scan` or `trust <SHA256 fingerprint>`, each with an
     * optional destination id last (without one, the 0.3.0 destination),
     * probe.php nothing or a destination id, destinations.php one of
     * DESTINATION_OPERATIONS (see destinationsArgs()), jobs.php one of
     * JOB_OPERATIONS (see jobsArgs()), job-run.php one job id or `all`,
     * restore-run.php `[--check] <id> [--admin] restore ...` (a customer
     * restore, see customerRestore(); `--admin` when an administrator
     * started it; `--check` to ask only whether it would start) or
     * `[--check] <id> [--admin] archive-restore ...` (a restore of archived
     * mail, see archiveRestoreRun(), whose `--request` is <id>),
     * restore-result.php `<id>`,
     * restore-running.php `<subscription>`, subscription-settings.php one
     * of SETTINGS_OPERATIONS (see settingsArgs()), archive-job.php a job
     * (ArchiveJob::parseArgs), archive-read.php a read
     * (ArchiveRead::parseArgs), control.php a call of the control
     * interface (ApiCall::fromArgs), usage.php at most a subscription id
     * and a domain id, coverage.php a count, list or choices with its
     * GUIDs (see coverageArgs()), every other script none.
     *
     * @param list<string> $args the arguments after the script name
     * @return list<string> the arguments, unchanged
     * @throws InvalidArgumentException naming what was refused
     */
    public static function scriptArgs(string $script, array $args): array
    {
        $args = array_values(array_map('strval', $args));
        if (!in_array($script, self::SCRIPTS, true)) {
            throw new InvalidArgumentException(sprintf('script "%s" is not allowed', self::printable($script)));
        }
        switch ($script) {
            case 'cli.php':
                self::parse($args);
                return $args;
            case 'hostkey.php':
                $action = $args[0] ?? '';
                $rest = array_slice($args, $action === 'trust' ? 2 : 1);
                if (($action !== 'scan' && ($action !== 'trust' || count($args) < 2)) || count($rest) > 1) {
                    throw new InvalidArgumentException('hostkey.php takes "scan [<destination id>]" or "trust <fingerprint> [<destination id>]"');
                }
                if ($action === 'trust') {
                    HostKey::fingerprintArg($args[1]);
                }
                if ($rest !== []) {
                    DestinationRecord::id($rest[0]);
                }
                return $args;
            case 'probe.php':
                if (count($args) > 1) {
                    throw new InvalidArgumentException('probe.php takes at most a destination id');
                }
                if ($args !== []) {
                    DestinationRecord::id($args[0]);
                }
                return $args;
            case 'destinations.php':
                self::destinationsArgs($args);
                return $args;
            case 'jobs.php':
                self::jobsArgs($args);
                return $args;
            case 'job-run.php':
                if (count($args) !== 1 || ($args[0] !== RunAllJobs::ARGUMENT && preg_match(BackupJobRules::ID, $args[0]) !== 1)) {
                    throw new InvalidArgumentException('job-run.php takes <job id> or all');
                }
                return $args;
            case 'restore-run.php':
                $run = array_slice($args, ($args[0] ?? '') === self::CHECK_FLAG ? 1 : 0);
                $admin = ($run[1] ?? '') === self::ADMIN_FLAG;
                $rest = array_slice($run, $admin ? 2 : 1);
                if (count($run) < 2 || $rest === []) {
                    throw new InvalidArgumentException('restore-run.php takes [--check] <id> [--admin] restore|archive-restore <flags>');
                }
                self::restoreId($run[0]);
                if ($rest[0] === 'archive-restore') {
                    $archive = self::archiveRestoreRun($rest, $admin);
                    if ($archive['request'] !== $run[0]) {
                        throw new InvalidArgumentException('--request must be the restore\'s own id');
                    }
                    return $args;
                }
                if ($admin) {
                    self::adminRestore($rest);
                } else {
                    self::customerRestore($rest);
                }
                return $args;
            case 'restore-result.php':
                if (count($args) !== 1) {
                    throw new InvalidArgumentException('restore-result.php takes <id>');
                }
                self::restoreId($args[0]);
                return $args;
            case 'restore-running.php':
                if (count($args) !== 1) {
                    throw new InvalidArgumentException('restore-running.php takes <subscription>');
                }
                self::domain($args[0]);
                return $args;
            case 'restore-read.php':
                if (($args[0] ?? '') === 'jobs') {
                    // The jobs that cover a subscription, from the records.
                    if (count($args) !== 2) {
                        throw new InvalidArgumentException('restore-read.php jobs takes <subscription>');
                    }
                    self::domain($args[1]);
                    return $args;
                }
                self::readCliArgs($args);
                return $args;
            case 'subscription-settings.php':
                self::settingsArgs($args);
                return $args;
            case 'archive-job.php':
                // Identifiers by their ASCII patterns, and an
                // acknowledgement's reason as one ASCII JSON string: the
                // script never decodes RootArgs.
                ArchiveJob::parseArgs($args);
                return $args;
            case 'archive-read.php':
                ArchiveRead::parseArgs($args);
                return $args;
            case 'control.php':
                // The hook's `--call <json>` or the local grammar of 7b.1,
                // ASCII by every pattern: the script never decodes RootArgs.
                ApiCall::fromArgs($args);
                return $args;
            case 'usage.php':
                if (count($args) > 2) {
                    throw new InvalidArgumentException('usage.php takes [<subscription id> [<domain id>]]');
                }
                foreach ($args as $id) {
                    if (preg_match(ApiCall::ID, $id) !== 1) {
                        throw new InvalidArgumentException('usage.php takes Plesk ids (digits, no leading zero)');
                    }
                }
                return $args;
            case 'coverage.php':
                self::coverageArgs($args);
                return $args;
            case 'cache-clear.php':
                if (count($args) > 1) {
                    throw new InvalidArgumentException('cache-clear.php takes at most <subscription>');
                }
                if ($args !== []) {
                    self::domain($args[0]);
                }
                return $args;
            default:
                if ($args !== []) {
                    throw new InvalidArgumentException(sprintf('%s takes no arguments', $script));
                }
                return $args;
        }
    }

    /**
     * The arguments of the scripts only relical-root and Plesk run (never
     * the screens): inventory.php none (the core runs it), pre-uninstall.php
     * none, post-install.php none or `upgrade` with at most two version
     * words (Plesk's previous version and release).
     *
     * @param list<string> $args
     * @return list<string> the arguments, unchanged
     * @throws InvalidArgumentException naming what was refused
     */
    public static function hookArgs(string $script, array $args): array
    {
        $args = array_values(array_map('strval', $args));
        switch ($script) {
            case 'inventory.php':
            case 'pre-uninstall.php':
                if ($args !== []) {
                    throw new InvalidArgumentException(sprintf('%s takes no arguments', $script));
                }
                return $args;
            case 'post-install.php':
                if ($args === []) {
                    return $args;
                }
                if ($args[0] !== 'upgrade' || count($args) > 3) {
                    throw new InvalidArgumentException('post-install.php takes nothing or "upgrade [<version> [<release>]]"');
                }
                foreach (array_slice($args, 1) as $word) {
                    if (preg_match('/^[0-9A-Za-z][0-9A-Za-z.+~_-]{0,63}$/D', $word) !== 1) {
                        throw new InvalidArgumentException('post-install.php upgrade takes a version, not "' . self::printable($word) . '"');
                    }
                }
                return $args;
            default:
                throw new InvalidArgumentException(sprintf('script "%s" is not a hook', self::printable($script)));
        }
    }

    /**
     * The argv that runs a root script as root, for Process (no shell),
     * through Plesk's mod_wrapper link to sbin/relical-root
     * (Paths::rootCommand()): validated here, then with every argument that
     * is not printable ASCII encoded (RootArgs), as mod_wrapper refuses
     * those; the script decodes and validates them again.
     *
     * @param list<string> $args
     * @return list<string>
     */
    public static function rootArgv(string $script, array $args = []): array
    {
        return array_merge(
            Paths::rootCommand(),
            [$script],
            RootArgs::encode(self::scriptArgs($script, $args))
        );
    }

    /**
     * How run-all.php starts "Run everything now" as root: the timer's own
     * unit when systemd runs this server (same priority, retention, cgroup
     * and OnFailure= as the nightly run, and systemd refuses a second start
     * while it runs), else the core's `backup --all` detached.
     *
     * @param ?string $systemctl systemctl's path, or null when systemd is not running
     * @return array{mode: string, argv: list<string>}
     */
    public static function runAll(?string $systemctl): array
    {
        if ($systemctl !== null) {
            return ['mode' => 'systemd', 'argv' => [$systemctl, 'start', '--no-block', Units::BACKUP_SERVICE]];
        }

        return ['mode' => 'detached', 'argv' => self::parse(['backup', '--all'])->argv()];
    }

    /**
     * How escrow-run.php starts "Upload now" (the key escrow) as root: the
     * daily unit when systemd runs this server, so the upload is the
     * timer's in every respect (OnFailure= mails a failure, and systemd
     * refuses a second start while one runs), else the core's `escrow`
     * detached. Never a dry run: the button uploads.
     *
     * @param ?string $systemctl systemctl's path, or null when systemd is not running
     * @return array{mode: string, argv: list<string>}
     */
    public static function escrowRun(?string $systemctl): array
    {
        if ($systemctl !== null) {
            return ['mode' => 'systemd', 'argv' => [$systemctl, 'start', '--no-block', Units::ESCROW_SERVICE]];
        }

        return ['mode' => 'detached', 'argv' => self::parse(['escrow'])->argv()];
    }

    /**
     * How job-run.php starts a backup job's Run now as root: with systemd,
     * the core's `backup --job <id>` in a transient unit of its own
     * (Units::jobService) with the nightly unit's priority: idle CPU and
     * IO priority, its own cgroup, exit 4 (stopped) not a failure, and a
     * failure mailed through relical-notify@. It has no start timeout
     * (TimeoutStartSec=infinity): the run may first wait for a free place
     * under Jobs at once, and the core bounds that wait and the run
     * itself (contract 0.4.0, "Jobs at once"). systemd
     * refuses a second start of the same job while one runs. `reset` runs
     * first, so a failed earlier run of the job (kept loaded for its
     * notice) does not refuse the new one. Without systemd or systemd-run,
     * the core detached, its stderr in Paths::jobRunLog(). Never
     * relical-backup.service: that is the 0.3.0 run of every subscription.
     *
     * @param ?string $systemctl  systemctl's path, or null when systemd is not running
     * @param ?string $systemdRun systemd-run's path, or null when there is none
     * @return array{mode: string, unit: string, reset: list<string>, argv: list<string>}
     * @throws InvalidArgumentException when $id is not a job id
     */
    public static function jobRun(?string $systemctl, ?string $systemdRun, string $id): array
    {
        $core = self::parse(['backup', '--job', $id])->argv();
        if ($systemctl === null || $systemdRun === null) {
            return ['mode' => 'detached', 'unit' => '', 'reset' => [], 'argv' => $core];
        }
        $unit = Units::jobService($id);
        $properties = [
            'Type=oneshot',
            'Nice=19',
            'IOSchedulingClass=idle',
            'TimeoutStartSec=infinity',
            'TimeoutStopSec=15min',
            'SuccessExitStatus=4',
            'OnFailure=relical-notify@' . $unit . '.service',
        ];

        return [
            'mode' => 'systemd',
            'unit' => $unit,
            'reset' => [$systemctl, 'reset-failed', $unit],
            'argv' => array_merge(
                [$systemdRun, '--unit=' . $unit, '--description=Relical backup job ' . $id, '--no-block'],
                array_map(static fn (string $p): string => '--property=' . $p, $properties),
                $core
            ),
        ];
    }

    /** How long run-all.php and escrow-run.php wait for `systemctl start --no-block` (job-run.php for systemd-run). */
    public const START_TIMEOUT = 30.0;

    /**
     * Why `systemctl start --no-block <unit>` did not start the unit, from
     * Process::capture()'s result, or null when it did: a non-zero exit
     * (systemctl's last line on stderr, else the exit code) or no answer
     * in time, which is never taken for a start. $tool names what was run
     * ('systemd-run' for a job's Run now unit, Command::jobRun()).
     *
     * @param array{code: int, stdout: string, stderr: string, timed_out: bool} $result
     */
    public static function startFailure(array $result, string $unit, string $tool = 'systemctl start'): ?string
    {
        if ($result['timed_out']) {
            return sprintf('%s %s: no answer within %d seconds', $tool, $unit, (int) self::START_TIMEOUT);
        }
        if ($result['code'] === 0) {
            return null;
        }
        $lines = array_values(array_filter(array_map('trim', explode("\n", $result['stderr'])), 'strlen'));
        $last = $lines !== [] ? (string) end($lines) : 'exit ' . $result['code'];
        // systemd-run says "Failed to start transient service unit: <why>".
        $last = (string) preg_replace('/^Failed to start transient (service )?unit: /', '', $last);

        return sprintf('%s %s: %s', $tool, $unit, $last);
    }

    /**
     * An argv as a shell command run in the background, detached from the
     * caller: every word quoted, no input or output.
     *
     * @param list<string> $argv
     */
    public static function background(array $argv): string
    {
        return implode(' ', array_map([self::class, 'shellQuote'], $argv)) . ' < /dev/null > /dev/null 2>&1 &';
    }

    /**
     * The same, with the command's stderr written to $log instead of
     * /dev/null (an archive job's start log, JobStartLog): what refuses
     * the start before the job has written its record is kept there.
     *
     * @param list<string> $argv
     */
    public static function backgroundLogged(array $argv, string $log): string
    {
        if ($log === '' || $log[0] !== '/') {
            throw new InvalidArgumentException('the start log must be an absolute path');
        }

        return implode(' ', array_map([self::class, 'shellQuote'], $argv)) . ' < /dev/null > /dev/null 2> ' . self::shellQuote($log) . ' &';
    }

    /**
     * A root script started detached with its stderr in $log
     * (archive-job.php and its start log).
     *
     * @param list<string> $args validated by scriptArgs()
     */
    public static function detachedScriptLogged(string $script, array $args, string $log): string
    {
        return self::backgroundLogged(self::rootArgv($script, $args), $log);
    }

    /**
     * A shell command that starts `cli.php <args>` as root in the background
     * and returns at once, as Cloudflare DNS Sync starts its syncs: every
     * word escaped, no input or output, detached with `&`. The web request
     * never waits for the run; its outcome lands in the state file and log.
     *
     * @param list<string> $cliArgs validated by parse()
     */
    public static function detached(array $cliArgs): string
    {
        return self::detachedScript('cli.php', $cliArgs);
    }

    /**
     * The same for any root script (restore-run.php for a customer restore,
     * whose outcome lands in its record file).
     *
     * @param list<string> $args validated by scriptArgs()
     */
    public static function detachedScript(string $script, array $args): string
    {
        return self::background(self::rootArgv($script, $args));
    }

    /**
     * One word for sh, in single quotes, byte for byte. Not escapeshellarg():
     * under a C locale it silently drops multibyte characters ("Envoyés"
     * becomes "Envoys"), which would restore the wrong folder.
     */
    public static function shellQuote(string $word): string
    {
        return "'" . str_replace("'", "'\\''", $word) . "'";
    }

    /**
     * A restore a customer may start: `restore` of mail, files or a
     * database in a subscription (never `_server`, never the panel
     * configuration), with everything else parse() checks.
     *
     * @param list<string> $cliArgs the arguments after cli.php
     * @return list<string> the arguments, unchanged
     * @throws InvalidArgumentException naming what was refused
     */
    public static function customerRestore(array $cliArgs): array
    {
        $cliArgs = array_values(array_map('strval', $cliArgs));
        if (($cliArgs[0] ?? '') !== 'restore') {
            throw new InvalidArgumentException('only a restore can be started here');
        }
        $flags = self::flags(array_slice($cliArgs, 1));
        self::domain(is_string($flags['subscription'] ?? null) ? $flags['subscription'] : '');
        if (!in_array($flags['unit'] ?? null, self::CUSTOMER_UNITS, true)) {
            throw new InvalidArgumentException('unit must be one of ' . implode(', ', self::CUSTOMER_UNITS));
        }
        self::parse($cliArgs);

        return $cliArgs;
    }

    /**
     * A restore an administrator may start from the restore pages
     * (restore-run.php with --admin): what a customer may restore
     * (customerRestore()), and a subscription's Plesk configuration from a
     * job, `restore --subscription S --unit panel-config --snapshot ID
     * --job J` (rule 26; SCREENS-4 7), which writes a file and replaces
     * nothing. Never `_server`, never the Plesk configuration without a
     * job; everything else parse() checks.
     *
     * @param list<string> $cliArgs the arguments after cli.php
     * @return list<string> the arguments, unchanged
     * @throws InvalidArgumentException naming what was refused
     */
    public static function adminRestore(array $cliArgs): array
    {
        $cliArgs = array_values(array_map('strval', $cliArgs));
        if (($cliArgs[0] ?? '') !== 'restore') {
            throw new InvalidArgumentException('only a restore can be started here');
        }
        $flags = self::flags(array_slice($cliArgs, 1));
        if (($flags['unit'] ?? null) !== 'panel-config') {
            return self::customerRestore($cliArgs);
        }
        self::domain(is_string($flags['subscription'] ?? null) ? $flags['subscription'] : '');
        // parse() refuses a subscription's panel-config without --job.
        self::parse($cliArgs);

        return $cliArgs;
    }

    /** The flags of a restore of archived mail started from the archive screens (design 8.3). */
    public const ARCHIVE_RESTORE_FLAGS = ['subscription', 'domain', 'from', 'into', 'folder-guid', 'as-at', 'since', 'before', 'request'];

    /** What an administrator may add: restoring over the target mailbox's quota. */
    public const ARCHIVE_RESTORE_ADMIN_FLAGS = ['ignore-quota'];

    /**
     * A restore of archived mail as restore-run.php takes it:
     *
     *     archive-restore --subscription S --domain D --from MBX --into LOGIN
     *         [--folder-guid G | --as-at RUN] [--since U] [--before U]
     *         --request ID [--ignore-quota]
     *
     * `--subscription` is the panel's, for the restore's record, lock and
     * daily count; restore-run.php checks as root that D and the target's
     * domain are domains of S, and passes the rest to the core. Only an
     * archive's live domain (`--domain`, never `--archive`), and every
     * value an identifier: a mailbox number, a folder GUID, a run id, unix
     * seconds, a login and the restore id. `--ignore-quota` only when an
     * administrator started it; the cross-account flags never (a target is
     * a mailbox of the same subscription).
     *
     * @param list<string> $args
     * @return array{subscription: string, domain: string, into: string, request: string, cli: list<string>, fields: array<string, string>}
     *         cli: the core's arguments (after `relical -config <file>`),
     *         fields: every flag given but `--subscription`, a boolean as "yes"
     * @throws InvalidArgumentException naming what was refused
     */
    public static function archiveRestoreRun(array $args, bool $admin): array
    {
        $args = array_values(array_map('strval', $args));
        if (($args[0] ?? '') !== 'archive-restore') {
            throw new InvalidArgumentException('only a restore of archived mail is started here');
        }
        $flags = self::flags(array_slice($args, 1));
        self::only($flags, $admin ? array_merge(self::ARCHIVE_RESTORE_FLAGS, self::ARCHIVE_RESTORE_ADMIN_FLAGS) : self::ARCHIVE_RESTORE_FLAGS);
        self::present($flags, ['subscription', 'domain', 'from', 'into', 'request']);
        $subscription = self::required($flags, 'subscription', [self::class, 'domain']);
        $into = self::required($flags, 'into', [self::class, 'login']);
        if (is_string($flags['since'] ?? null) && is_string($flags['before'] ?? null) && (int) $flags['since'] >= (int) $flags['before']) {
            throw new InvalidArgumentException('--since must be before --before');
        }
        $cli = ['archive-restore'];
        $fields = [];
        foreach (array_slice(self::ARCHIVE_RESTORE_FLAGS, 1) as $name) {
            if (array_key_exists($name, $flags)) {
                $cli[] = '--' . $name;
                $cli[] = (string) $flags[$name];
                $fields[$name] = (string) $flags[$name];
            }
        }
        if (array_key_exists('ignore-quota', $flags)) {
            $cli[] = '--ignore-quota';
            $fields['ignore-quota'] = 'yes';
        }
        self::parse($cli);

        return [
            'subscription' => $subscription,
            'domain' => (string) $flags['domain'],
            'into' => $into,
            'request' => self::restoreId((string) $flags['request']),
            'cli' => $cli,
            'fields' => $fields,
        ];
    }

    /**
     * What restore-read.php asks the core, for the restore screens:
     * `snapshots <subscription>`, `mailboxes <subscription>` or
     * `ls <subscription> <snapshot id> [<path>]` (an id, never "latest"; a
     * relative path). Never `_server`. `snapshots` and `ls` may end in
     * `--job <id>` (an administrator's restore from a job, contract 0.4.0
     * "Reading a job"), which the core gets last as well. restore-read.php
     * answers `jobs <subscription>` itself (scriptArgs()); it never reaches
     * the core.
     *
     * @param list<string> $args restore-read.php's arguments
     * @return list<string> the arguments for cli.php
     * @throws InvalidArgumentException naming what was refused
     */
    public static function readCliArgs(array $args): array
    {
        [$args, $job] = self::readJob($args);
        $kind = $args[0] ?? '';
        $count = count($args);
        if (($kind === 'snapshots' || ($kind === 'mailboxes' && $job === '')) && $count === 2) {
            $cli = [$kind, '--subscription', self::domain($args[1])];
        } elseif ($kind === 'ls' && ($count === 3 || $count === 4)) {
            if (preg_match(self::SNAPSHOT_ID, $args[2]) !== 1) {
                throw new InvalidArgumentException('ls needs a hexadecimal snapshot id');
            }
            $cli = ['ls', '--subscription', self::domain($args[1]), '--snapshot', $args[2]];
            if ($count === 4) {
                $path = self::path($args[3]);
                if ($path[0] === '/' || str_ends_with($path, '/') || str_contains($path, '//')) {
                    throw new InvalidArgumentException('path must be relative and clean');
                }
                $cli[] = '--path';
                $cli[] = $path;
            }
        } else {
            throw new InvalidArgumentException('restore-read.php takes "snapshots <subscription> [--job <id>]", "mailboxes <subscription>", "ls <subscription> <snapshot> [<path>] [--job <id>]" or "jobs <subscription>"');
        }
        if ($job !== '') {
            $cli[] = '--job';
            $cli[] = $job;
        }
        self::parse($cli);

        return $cli;
    }

    /**
     * restore-read.php's arguments without a trailing `--job <id>`, and
     * that job ('' without one). Only the last two arguments can name a
     * job: no other value restore-read.php takes starts with "-".
     *
     * @param list<string> $args
     * @return array{0: list<string>, 1: string}
     * @throws InvalidArgumentException when the job is not a job id
     */
    public static function readJob(array $args): array
    {
        $args = array_values(array_map('strval', $args));
        $count = count($args);
        if ($count >= 2 && $args[$count - 2] === '--job') {
            return [array_slice($args, 0, $count - 2), self::backupJobId($args[$count - 1])];
        }

        return [$args, ''];
    }

    /**
     * subscription-settings.php's arguments: `get <id>`,
     * `get-domain <guid>`, `set-admin|set-client <id> <login> <json>` and
     * `set-admin-domain|set-client-domain <guid> <login> <json>`. Every
     * argument is ASCII by its pattern (the JSON as SubscriptionSettings::
     * payloadText() takes it), the script takes no free text and so never
     * decodes RootArgs: a value the screens had to encode arrives starting
     * with "-" and is refused here. The payload is decoded as strictly as
     * the script will decode it again as root.
     *
     * @param list<string> $args
     * @return list<string> the arguments, unchanged
     * @throws InvalidArgumentException naming what was refused
     */
    public static function settingsArgs(array $args): array
    {
        $args = array_values(array_map('strval', $args));
        $op = $args[0] ?? '';
        if (!array_key_exists($op, self::SETTINGS_OPERATIONS)) {
            throw new InvalidArgumentException('subscription-settings.php takes ' . implode(', ', array_keys(self::SETTINGS_OPERATIONS)));
        }
        $write = str_starts_with($op, 'set-');
        if (count($args) !== ($write ? 4 : 2)) {
            throw new InvalidArgumentException(sprintf(
                'subscription-settings.php %s takes <%s>%s',
                $op,
                self::SETTINGS_OPERATIONS[$op],
                $write ? ' <login> <json>' : ''
            ));
        }
        if (self::SETTINGS_OPERATIONS[$op] === 'id') {
            SubscriptionSettings::id($args[1]);
        } else {
            DomainSettings::guid($args[1]);
        }
        if ($write) {
            self::actor($args[2]);
            match ($op) {
                'set-admin' => SubscriptionSettings::adminPayload($args[3]),
                'set-client' => SubscriptionSettings::clientPayload($args[3]),
                'set-admin-domain' => DomainSettings::adminPayload($args[3]),
                default => DomainSettings::clientPayload($args[3]),
            };
        }

        return $args;
    }

    /**
     * destinations.php's arguments: one of DESTINATION_OPERATIONS and what
     * it takes, a destination id, the panel login acting and the JSON
     * payload (DestinationRecord::savePayload(), testPayload(),
     * scanPayload()), decoded as strictly as the script decodes it again
     * as root. Every argument is ASCII by its pattern (a payload writes
     * anything else as a JSON \u escape): the script does not decode
     * RootArgs.
     *
     * @param list<string> $args
     * @return list<string> the arguments, unchanged
     * @throws InvalidArgumentException naming what was refused
     */
    public static function destinationsArgs(array $args): array
    {
        $args = array_values(array_map('strval', $args));
        $op = $args[0] ?? '';
        if (!array_key_exists($op, self::DESTINATION_OPERATIONS)) {
            throw new InvalidArgumentException('destinations.php takes ' . implode(', ', array_keys(self::DESTINATION_OPERATIONS)));
        }
        $takes = self::DESTINATION_OPERATIONS[$op];
        if (count($args) !== count($takes) + 1) {
            throw new InvalidArgumentException(sprintf('destinations.php %s takes %s', $op, $takes === [] ? 'nothing more' : '<' . implode('> <', $takes) . '>'));
        }
        foreach ($takes as $i => $kind) {
            $value = $args[$i + 1];
            match ($kind) {
                'id' => DestinationRecord::id($value),
                'login' => self::actor($value),
                default => match ($op) {
                    'scan' => DestinationRecord::scanPayload($value),
                    'test' => DestinationRecord::testPayload($value),
                    default => DestinationRecord::savePayload($value, $op === 'set'),
                },
            };
        }

        return $args;
    }

    /**
     * jobs.php's arguments: one of JOB_OPERATIONS and what it takes, a job
     * id, the panel login acting and the JSON payload
     * (BackupJobRules::addPayload(), setPayload(), revPayload()), decoded
     * as strictly as the script decodes it again as root. Every argument
     * is ASCII by its pattern (a payload writes anything else as a JSON \u
     * escape): the script does not decode RootArgs.
     *
     * @param list<string> $args
     * @return list<string> the arguments, unchanged
     * @throws InvalidArgumentException naming what was refused
     */
    public static function jobsArgs(array $args): array
    {
        $args = array_values(array_map('strval', $args));
        $op = $args[0] ?? '';
        if (!array_key_exists($op, self::JOB_OPERATIONS)) {
            throw new InvalidArgumentException('jobs.php takes ' . implode(', ', array_keys(self::JOB_OPERATIONS)));
        }
        $takes = self::JOB_OPERATIONS[$op];
        if (count($args) !== count($takes) + 1) {
            throw new InvalidArgumentException(sprintf('jobs.php %s takes %s', $op, $takes === [] ? 'nothing more' : '<' . implode('> <', $takes) . '>'));
        }
        foreach ($takes as $i => $kind) {
            $value = $args[$i + 1];
            match ($kind) {
                'id' => BackupJobRules::id($value),
                'login' => self::actor($value),
                default => match ($op) {
                    'add' => BackupJobRules::addPayload($value),
                    'set' => BackupJobRules::setPayload($value),
                    default => BackupJobRules::revPayload($value),
                },
            };
        }

        return $args;
    }

    /**
     * coverage.php's arguments (task S4-E4a), as their parts:
     *
     *     count <kind> [flags]
     *     list <kind> [flags]
     *     choices plans|clients|subscriptions [flags]
     *     choices except <kind> [flags]
     *
     * <kind> one of COVERAGE_KINDS; the flags COVERAGE_FLAGS, in any
     * order and any number of times, each followed by one GUID in lower
     * case (CoreRules::GUID; no comma, so one GUID per argument, and
     * every argument is short printable ASCII that RootArgs never
     * encodes). A GUID given twice is kept once, in the order first
     * given.
     *
     * @param list<string> $args
     * @return array{op: string, kind: string, picker: string, plans: list<string>, clients: list<string>, subscriptions: list<string>, except: list<string>}
     * @throws InvalidArgumentException naming what was refused
     */
    public static function coverageArgs(array $args): array
    {
        $args = array_values(array_map('strval', $args));
        $op = $args[0] ?? '';
        if (!in_array($op, self::COVERAGE_OPERATIONS, true)) {
            throw new InvalidArgumentException('coverage.php takes count <kind>, list <kind> or choices <picker>' . ($args === [] ? '' : sprintf(', not "%s"', self::printable($op))));
        }
        $out = ['op' => $op, 'kind' => '', 'picker' => '', 'plans' => [], 'clients' => [], 'subscriptions' => [], 'except' => []];
        $at = 1;
        if ($op === 'choices') {
            $picker = $args[1] ?? null;
            if (!in_array($picker, self::COVERAGE_PICKERS, true)) {
                throw new InvalidArgumentException('coverage.php choices takes a picker: ' . implode(', ', self::COVERAGE_PICKERS) . ($picker === null ? '' : sprintf(', not "%s"', self::printable($picker))));
            }
            $out['picker'] = $picker;
            $at = 2;
        }
        if ($op !== 'choices' || $out['picker'] === 'except') {
            $kind = $args[$at] ?? null;
            if (!in_array($kind, self::COVERAGE_KINDS, true)) {
                throw new InvalidArgumentException(sprintf('coverage.php %s takes a kind: ', $op === 'choices' ? 'choices except' : $op) . implode(', ', self::COVERAGE_KINDS) . ($kind === null ? '' : sprintf(', not "%s"', self::printable($kind))));
            }
            $out['kind'] = $kind;
            $at++;
        }
        for ($i = $at; $i < count($args); $i += 2) {
            $flag = $args[$i];
            $list = self::COVERAGE_FLAGS[$flag] ?? null;
            if ($list === null) {
                throw new InvalidArgumentException(sprintf('coverage.php does not take "%s"; it takes %s and %s', self::printable($flag), implode(', ', array_slice(array_keys(self::COVERAGE_FLAGS), 0, -1)), array_key_last(self::COVERAGE_FLAGS)));
            }
            if (!isset($args[$i + 1])) {
                throw new InvalidArgumentException($flag . ' takes a GUID');
            }
            $guid = $args[$i + 1];
            if (!CoreRules::validGuid($guid)) {
                throw new InvalidArgumentException(sprintf('%s takes a GUID in lower case, not "%s"', $flag, self::printable($guid)));
            }
            if (!in_array($guid, $out[$list], true)) {
                $out[$list][] = $guid;
            }
        }

        return $out;
    }

    /**
     * The table the panel allows, in the shape of `relical commands`: flags
     * and booleans sorted.
     *
     * @return array<string, array{flags: list<string>, bool: list<string>}>
     */
    public static function table(): array
    {
        $table = [];
        foreach (self::COMMANDS as $command => $flags) {
            sort($flags);
            $table[$command] = [
                'flags' => $flags,
                'bool' => array_values(array_intersect($flags, self::BOOL_FLAGS)),
            ];
        }
        ksort($table);

        return $table;
    }

    /** The reference of a customer restore (its record file's name). */
    public static function restoreId(string $value): string
    {
        if (preg_match(self::RESTORE_ID, $value) !== 1) {
            throw new InvalidArgumentException('restore id must be YYYYmmddHHMMSS-<24 hexadecimal digits>');
        }

        return $value;
    }

    // ----- validators (public so the restore screens can reuse them) -----

    public static function archiveId(string $value): string
    {
        return self::match(self::ARCHIVE_ID, $value, 'archive id must be "a" and 16 hexadecimal digits');
    }

    public static function mailboxNumber(string $value): string
    {
        return self::match(self::MAILBOX_NUMBER, $value, 'archive mailbox number must be a whole number from 1, without leading zeros');
    }

    public static function folderGuid(string $value): string
    {
        return self::match(self::FOLDER_GUID, $value, 'folder GUID must be 32 lower-case hexadecimal digits');
    }

    public static function runId(string $value): string
    {
        return self::match(self::RUN_ID, $value, 'run id must be rYYYYmmddTHHMMSSZ-<6 hexadecimal digits>');
    }

    public static function unixSeconds(string $value): string
    {
        return self::match(self::UNIX_SECONDS, $value, 'time must be unix seconds (9 to 11 digits)');
    }

    public static function planId(string $value): string
    {
        return self::match(self::PLAN_ID, $value, 'plan id must be "p" and 16 hexadecimal digits');
    }

    public static function alarmId(string $value): string
    {
        return self::match(self::ALARM_ID, $value, 'alarm id must be "al" and 12 hexadecimal digits');
    }

    /** A mailbox login, local@domain, as the core's --into takes it. */
    public static function login(string $value): string
    {
        $parts = explode('@', $value);
        if (count($parts) !== 2 || preg_match(self::MAILBOX, $parts[0]) !== 1 || !CoreRules::validDomain($parts[1])) {
            throw new InvalidArgumentException('login must be local@domain, in lower case');
        }

        return $value;
    }

    /** The panel login of the person acting (--actor). */
    public static function actor(string $value): string
    {
        return self::match(self::ACCOUNT, $value, 'actor must be a panel login (letters, digits, ".", "_", "@", "+", "-"; at most 100)');
    }

    /** The previous owner account's login, typed again (--confirm-account). */
    public static function confirmAccount(string $value): string
    {
        return self::match(self::ACCOUNT, $value, 'confirm-account must be a panel login (letters, digits, ".", "_", "@", "+", "-"; at most 100)');
    }

    /**
     * A long task of the panel (archive-job.php: archive now, purge and
     * the like). Named a task so that "job" means a backup job only
     * (backupJobId(), `--job`); its id keeps its 0.3.0 form.
     */
    public static function taskId(string $value): string
    {
        return self::match(self::TASK_ID, $value, 'job id must be jYYYYmmddTHHMMSSZ-<6 hexadecimal digits>');
    }

    /** A backup job's id: "j" and 1 to 31 of a-z, 0-9 and "-". */
    public static function backupJobId(string $value): string
    {
        return self::match(self::BACKUP_JOB_ID, $value, 'backup job id must be "j" and 1 to 31 of a-z, 0-9 and "-"');
    }

    /**
     * next-runs' --runs: a job's runs as one JSON object, at most
     * JSON_FLAG_MAX bytes of printable ASCII, with exactly the six keys of
     * a Runs and the values the job form offers (BackupJobRules::runs).
     * Returns the value unchanged.
     */
    public static function runsJson(string $value): string
    {
        $runs = self::jsonFlag('runs', $value);
        try {
            BackupJobRules::runs(get_object_vars($runs));
        } catch (InvalidArgumentException $e) {
            throw new InvalidArgumentException('--runs: ' . $e->getMessage());
        }

        return $value;
    }

    /**
     * next-runs' --keep: a job's keep as one JSON object, at most
     * JSON_FLAG_MAX bytes of printable ASCII, with exactly the keys
     * KEEP_KEYS, each count a whole number 0 to KEEP_MAX_COUNT and
     * everything a boolean. Returns the value unchanged.
     */
    public static function keepJson(string $value): string
    {
        $keep = get_object_vars(self::jsonFlag('keep', $value));
        $keys = array_map('strval', array_keys($keep));
        sort($keys);
        $want = self::KEEP_KEYS;
        sort($want);
        if ($keys !== $want) {
            throw new InvalidArgumentException('--keep must have exactly the keys ' . implode(', ', self::KEEP_KEYS));
        }
        foreach ($keep as $key => $count) {
            if ($key === 'everything') {
                if (!is_bool($count)) {
                    throw new InvalidArgumentException('--keep everything must be true or false');
                }
                continue;
            }
            if (!is_int($count) || $count < 0 || $count > self::KEEP_MAX_COUNT) {
                throw new InvalidArgumentException(sprintf('--keep %s must be a whole number from 0 to %d', $key, self::KEEP_MAX_COUNT));
            }
        }

        return $value;
    }

    /** One JSON object of a next-runs flag, within the text bounds both flags share. */
    private static function jsonFlag(string $name, string $value): \stdClass
    {
        if (strlen($value) > self::JSON_FLAG_MAX) {
            throw new InvalidArgumentException(sprintf('--%s is longer than %d bytes', $name, self::JSON_FLAG_MAX));
        }
        if (preg_match('/^\{[\x20-\x7e]*$/D', $value) !== 1) {
            throw new InvalidArgumentException(sprintf('--%s must be one JSON object of printable ASCII', $name));
        }

        return StrictJson::object($value, '--' . $name);
    }

    public static function subscription(string $value): string
    {
        if ($value === Paths::SERVER_REPO) {
            return $value;
        }
        if (!CoreRules::validDomain($value)) {
            throw new InvalidArgumentException('subscription must be a lower-case domain name or _server');
        }

        return $value;
    }

    public static function domain(string $value): string
    {
        if ($value === Paths::SERVER_REPO) {
            throw new InvalidArgumentException('domain must be a lower-case domain name');
        }

        return self::subscription($value);
    }

    public static function snapshot(string $value): string
    {
        if (preg_match(self::SNAPSHOT, $value) !== 1) {
            throw new InvalidArgumentException('snapshot must be "latest" or a hexadecimal snapshot id');
        }

        return $value;
    }

    public static function snapshotId(string $value): string
    {
        if (preg_match(self::SNAPSHOT_ID, $value) !== 1) {
            throw new InvalidArgumentException('snapshot must be a hexadecimal snapshot id (8 to 64 characters)');
        }

        return $value;
    }

    public static function unit(string $value): string
    {
        if (!in_array($value, self::UNITS, true)) {
            throw new InvalidArgumentException('unit must be one of ' . implode(', ', self::UNITS));
        }

        return $value;
    }

    public static function mailbox(string $value): string
    {
        if (preg_match(self::MAILBOX, $value) !== 1) {
            throw new InvalidArgumentException('mailbox must be the local part of an address, starting with a-z or 0-9 (then a-z, 0-9, ".", "_", "+", "-")');
        }

        return $value;
    }

    /**
     * Whether $value is valid UTF-8 free text that shows as it reads: no
     * control character (\p{Cc}), no line or paragraph separator (U+2028,
     * U+2029), and none of the bidirectional embeddings, overrides and
     * isolates (U+202A to U+202E, U+2066 to U+2069), which make a name such
     * as "INBOX.<U+202E>txt.exe" show reversed in records, logs and errors.
     * Other format characters stay allowed: the marks U+200E and U+200F in
     * right-to-left text, the joiners in emoji, a soft hyphen.
     */
    private static function text(string $value): bool
    {
        return preg_match('/^[^\p{Cc}\p{Zl}\p{Zp}\x{202A}-\x{202E}\x{2066}-\x{2069}]+$/uD', $value) === 1;
    }

    /**
     * An IMAP folder name: valid UTF-8 free text (see text()), not "." or
     * "..", and no leading "-" (it could read as an option further down).
     */
    public static function folder(string $value): string
    {
        if ($value === '' || strlen($value) > 255 || !self::text($value)) {
            throw new InvalidArgumentException('folder must be printable text of at most 255 bytes');
        }
        if ($value[0] === '-' || $value === '.' || $value === '..') {
            throw new InvalidArgumentException('folder must not start with "-" or be "." or ".."');
        }

        return $value;
    }

    /**
     * A path inside the webspace or snapshot, written with or without a
     * leading "/": no "." or ".." segments, free text (see text()), and no
     * leading "-" (it could read as an option further down).
     */
    public static function path(string $value): string
    {
        if ($value === '' || strlen($value) > 4096 || !self::text($value)) {
            throw new InvalidArgumentException('path must be printable text');
        }
        if ($value[0] === '-') {
            throw new InvalidArgumentException('path must not start with "-"');
        }
        foreach (explode('/', $value) as $part) {
            if ($part === '..' || $part === '.') {
                throw new InvalidArgumentException('path must not contain "." or ".." segments');
            }
        }

        return $value;
    }

    public static function database(string $value): string
    {
        if (preg_match(self::DATABASE, $value) !== 1) {
            throw new InvalidArgumentException('database name may hold only letters, digits, "_", "$" and "-", and must not start with "-"');
        }

        return $value;
    }

    public static function subset(string $value): string
    {
        if (preg_match(self::SUBSET, $value) !== 1) {
            throw new InvalidArgumentException('read-data-subset must be a percentage from 1% to 100%');
        }

        return $value;
    }

    // ----- parsing -----

    /**
     * @param list<string> $args
     * @return array<string, string|true>
     */
    private static function flags(array $args): array
    {
        $flags = [];
        for ($i = 0, $n = count($args); $i < $n; $i++) {
            $arg = $args[$i];
            if (preg_match('/^--([a-z][a-z-]*)$/D', $arg, $m) !== 1) {
                throw new InvalidArgumentException(sprintf('unexpected argument "%s"', self::printable($arg)));
            }
            $name = $m[1];
            if (array_key_exists($name, $flags)) {
                throw new InvalidArgumentException(sprintf('--%s given twice', $name));
            }
            if (in_array($name, self::BOOL_FLAGS, true)) {
                $flags[$name] = true;
                continue;
            }
            if ($i + 1 >= $n) {
                throw new InvalidArgumentException(sprintf('--%s needs a value', $name));
            }
            if (str_starts_with($args[$i + 1], '-')) {
                // Refused for every flag, so no value can turn into an
                // option of the core or of anything it runs.
                throw new InvalidArgumentException(sprintf('the value of --%s must not start with "-"', $name));
            }
            $flags[$name] = $args[++$i];
        }

        return $flags;
    }

    /**
     * `--subscription S` or `--all`, exactly one.
     *
     * @param array<string, string|true> $flags
     * @return list<string>
     */
    private static function target(array $flags): array
    {
        $hasSub = array_key_exists('subscription', $flags);
        $hasAll = array_key_exists('all', $flags);
        if ($hasSub === $hasAll) {
            throw new InvalidArgumentException('give either --subscription or --all');
        }

        return $hasAll ? ['--all'] : self::emit('subscription', self::required($flags, 'subscription', [self::class, 'subscription']));
    }

    /**
     * `_server` holds only the panel configuration. A backup of the panel
     * configuration is `_server`'s only (a subscription's is made by a
     * job's run). snapshots and restore read a subscription's
     * panel-config only from a job (--job), and restore never reads
     * `_server`'s from a job, as the core refuses it (task S4-C2).
     *
     * @param array<string, string|true> $flags
     */
    private static function unitFitsTarget(string $command, array $flags, ?string $unit): void
    {
        if ($unit === null || !isset($flags['subscription'])) {
            return;
        }
        $isServer = $flags['subscription'] === Paths::SERVER_REPO;
        $isPanelConfig = $unit === 'panel-config';
        $hasJob = array_key_exists('job', $flags);
        if ($isServer && $isPanelConfig && $hasJob && $command === 'restore') {
            throw new InvalidArgumentException('the server\'s panel configuration is not a job\'s');
        }
        if (!$isServer && $isPanelConfig && $command !== 'backup') {
            if (!$hasJob) {
                throw new InvalidArgumentException('the panel-config unit of a subscription is read from a job only; give --job');
            }
            return;
        }
        if ($isServer !== $isPanelConfig) {
            throw new InvalidArgumentException('the panel-config unit belongs to the _server subscription only');
        }
    }

    /**
     * @param array<string, string|true> $flags
     * @return list<string>
     */
    private static function restore(array $flags): array
    {
        $subscription = self::required($flags, 'subscription', [self::class, 'subscription']);
        $unit = self::required($flags, 'unit', [self::class, 'unit']);
        self::unitFitsTarget('restore', $flags, $unit);

        $out = array_merge(self::emit('subscription', $subscription), self::emit('unit', $unit));
        $job = self::jobFlag($flags);
        switch ($unit) {
            case 'mail':
                $out = array_merge(
                    $out,
                    self::emit('domain', self::required($flags, 'domain', [self::class, 'domain'])),
                    self::emit('mailbox', self::required($flags, 'mailbox', [self::class, 'mailbox'])),
                    self::emit('snapshot', self::optional($flags, 'snapshot', [self::class, 'snapshot'])),
                    self::emit('folder', self::optional($flags, 'folder', [self::class, 'folder']))
                );
                self::only($flags, ['subscription', 'unit', 'domain', 'mailbox', 'snapshot', 'folder', 'job']);
                break;
            case 'files':
                $out = array_merge(
                    $out,
                    self::emit('snapshot', self::optional($flags, 'snapshot', [self::class, 'snapshot'])),
                    self::emit('path', self::optional($flags, 'path', [self::class, 'path']))
                );
                self::only($flags, ['subscription', 'unit', 'snapshot', 'path', 'job']);
                break;
            case 'db':
                $out = array_merge(
                    $out,
                    self::emit('database', self::required($flags, 'database', [self::class, 'database'])),
                    self::emit('snapshot', self::optional($flags, 'snapshot', [self::class, 'snapshot']))
                );
                self::only($flags, ['subscription', 'unit', 'database', 'snapshot', 'job']);
                break;
            default: // panel-config
                $out = array_merge($out, self::emit('snapshot', self::optional($flags, 'snapshot', [self::class, 'snapshot'])));
                self::only($flags, ['subscription', 'unit', 'snapshot', 'job']);
        }

        return array_merge($out, $job);
    }

    /**
     * Which flags an archive, escrow or usage command needs together
     * (the table of design 4.3). The values are checked by ordered().
     *
     * @param array<string, string|true> $flags
     */
    private static function archiveRules(string $command, array $flags): void
    {
        $has = static fn (string $name): bool => array_key_exists($name, $flags);
        switch ($command) {
            case 'archive':
                self::exactlyOne($flags, ['due', 'domain', 'archive']);
                if ($has('due') && $has('dry-run')) {
                    throw new InvalidArgumentException('--dry-run is for one domain or archive, not --due');
                }
                break;
            case 'archive-status':
            case 'archive-rebuild':
                self::exactlyOne($flags, ['domain', 'archive']);
                break;
            case 'archive-points':
                self::exactlyOne($flags, ['domain', 'archive']);
                self::present($flags, ['from']);
                break;
            case 'archive-restore':
                self::exactlyOne($flags, ['domain', 'archive']);
                self::present($flags, ['from', 'into']);
                if ($has('folder-guid') && $has('as-at')) {
                    throw new InvalidArgumentException('give at most one of --folder-guid and --as-at');
                }
                self::together($flags, 'other-account-ok', 'confirm-account');
                break;
            case 'archive-cleanup':
                self::present($flags, ['domain']);
                $dry = $has('before') || $has('dry-run');
                $run = $has('plan') || $has('confirm');
                if ($dry === $run) {
                    throw new InvalidArgumentException('give either --before and --dry-run, or --plan and --confirm');
                }
                self::present($flags, $dry ? ['before', 'dry-run'] : ['plan', 'confirm']);
                if ($run && $flags['confirm'] !== $flags['domain']) {
                    throw new InvalidArgumentException('--confirm must repeat the domain');
                }
                break;
            case 'archive-repair':
                self::present($flags, ['archive']);
                if ($has('dry-run') === $has('actor')) {
                    throw new InvalidArgumentException('give either --dry-run or --actor');
                }
                break;
            case 'archive-ack':
                self::present($flags, ['archive', 'alarm', 'actor']);
                break;
            case 'archive-adopt':
                self::present($flags, ['archive', 'domain', 'confirm', 'actor']);
                if ($flags['confirm'] !== $flags['domain']) {
                    throw new InvalidArgumentException('--confirm must repeat the domain');
                }
                self::together($flags, 'other-account-ok', 'confirm-account');
                break;
            case 'archive-purge':
                if ($has('due')) {
                    self::only($flags, ['due']);
                    break;
                }
                self::present($flags, ['archive']);
                if ($has('dry-run')) {
                    self::only($flags, ['archive', 'dry-run']);
                    break;
                }
                self::present($flags, ['confirm', 'actor']);
                break;
            default: // archive-list, escrow, usage: optional booleans only
                break;
        }
    }

    /**
     * The flags of an archive, escrow or usage command in the core's order,
     * each value checked by its validator.
     *
     * @param array<string, string|true> $flags
     * @return list<string>
     */
    private static function ordered(string $command, array $flags): array
    {
        $out = [];
        foreach (self::COMMANDS[$command] as $name) {
            if (!array_key_exists($name, $flags)) {
                continue;
            }
            if (in_array($name, self::BOOL_FLAGS, true)) {
                $out[] = '--' . $name;
                continue;
            }
            $out = array_merge($out, self::emit($name, self::optional($flags, $name, [self::class, self::VALIDATORS[$name]])));
        }

        return $out;
    }

    /**
     * @param array<string, string|true> $flags
     * @param list<string>               $names
     */
    private static function exactlyOne(array $flags, array $names): void
    {
        if (count(array_intersect_key($flags, array_flip($names))) !== 1) {
            throw new InvalidArgumentException('give exactly one of --' . implode(', --', $names));
        }
    }

    /**
     * @param array<string, string|true> $flags
     * @param list<string>               $names
     */
    private static function present(array $flags, array $names): void
    {
        foreach ($names as $name) {
            if (!array_key_exists($name, $flags)) {
                throw new InvalidArgumentException(sprintf('--%s is required', $name));
            }
        }
    }

    /** @param array<string, string|true> $flags */
    private static function together(array $flags, string $a, string $b): void
    {
        if (array_key_exists($a, $flags) !== array_key_exists($b, $flags)) {
            throw new InvalidArgumentException(sprintf('--%s and --%s go together', $a, $b));
        }
    }

    private static function match(string $pattern, string $value, string $message): string
    {
        if (preg_match($pattern, $value) !== 1) {
            throw new InvalidArgumentException($message);
        }

        return $value;
    }

    /**
     * @param array<string, string|true> $flags
     * @param callable(string): string    $validate
     */
    private static function required(array $flags, string $name, callable $validate): string
    {
        $value = self::optional($flags, $name, $validate);
        if ($value === null) {
            throw new InvalidArgumentException(sprintf('--%s is required', $name));
        }

        return $value;
    }

    /**
     * @param array<string, string|true> $flags
     * @param callable(string): string    $validate
     */
    private static function optional(array $flags, string $name, callable $validate): ?string
    {
        if (!array_key_exists($name, $flags)) {
            return null;
        }
        if (!is_string($flags[$name])) {
            throw new InvalidArgumentException(sprintf('--%s needs a value', $name));
        }

        return $validate($flags[$name]);
    }

    /**
     * @param array<string, string|true> $flags
     * @param list<string>               $allowed
     */
    private static function only(array $flags, array $allowed): void
    {
        foreach (array_keys($flags) as $name) {
            if (!in_array($name, $allowed, true)) {
                throw new InvalidArgumentException(sprintf('--%s is not allowed here', $name));
            }
        }
    }

    /**
     * `--job J` when given (snapshots, ls, restore and status read only
     * job J's copies and results, contract 0.4.0 "Reading a job"), last.
     *
     * @param array<string, string|true> $flags
     * @return list<string>
     */
    private static function jobFlag(array $flags): array
    {
        return self::emit('job', self::optional($flags, 'job', [self::class, self::VALIDATORS['job']]));
    }

    /** @return list<string> */
    private static function emit(string $name, ?string $value): array
    {
        return $value === null ? [] : ['--' . $name, $value];
    }

    /** For error messages: never echo control characters back. */
    private static function printable(string $value): string
    {
        return substr((string) preg_replace('/[^\x20-\x7e]/', '?', $value), 0, 80);
    }
}
