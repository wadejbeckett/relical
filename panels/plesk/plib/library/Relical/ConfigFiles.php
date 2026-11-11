<?php

declare(strict_types=1);

namespace Noiz\Relical;

use RuntimeException;

/**
 * Writes /etc/relical/config.json and /etc/relical/mysql.cnf, both 0600 and
 * each atomically. Used by write-config.php (on every settings save), by
 * destinations.php and jobs.php (after each save of a record) and by
 * post-install.php; inventory.php (every run) refreshes mysql.cnf when
 * Plesk's MySQL admin password has changed.
 *
 * The configuration is rendered before Plesk's database password is read,
 * so a bad setting never gets as far as the secret. The password is never
 * printed or put in an exception message.
 */
final class ConfigFiles
{
    /** How long a writer waits for the configuration lock (locked()). */
    public const LOCK_WAIT = 30.0;

    /**
     * The input of every configuration this server writes
     * (ConfigWriter::input()): the 0.3.0 settings with the destination and
     * job records, read as root. A record that cannot be read fails it, so
     * a configuration is never written without a job or destination that
     * is there.
     *
     * @return array<string, mixed>
     */
    public static function input(Settings $settings, ?DestinationStore $destinations = null, ?BackupJobStore $jobs = null): array
    {
        return ConfigWriter::input(
            $settings->configInput(),
            ($destinations ?? DestinationStore::fromPlesk())->all(),
            ($jobs ?? BackupJobStore::fromPlesk())->all()
        );
    }

    /**
     * @param array<string, mixed> $input    ConfigWriter::input(), as input() builds it
     * @param string               $serverId this server's host name
     */
    public static function write(array $input, string $serverId): void
    {
        $config = ConfigWriter::render($input, $serverId);
        self::writeMysqlOptionFile();
        RootFile::write(Paths::CONFIG, ConfigWriter::toJson($config));
    }

    /**
     * Writes the configuration again from this server's saved settings and
     * records, as root, after a destination or job record was saved
     * (destinations.php, jobs.php), so the core runs what the screens show.
     * Without 0.3.0 settings the records alone give the configuration.
     *
     * The input is read and the file written under the configuration lock
     * (locked()), as write-config.php does, so two saves at the same time
     * never leave a configuration rendered from records read before the
     * other save: the last writer read what the first one stored.
     *
     * @param ?callable(): array<string, mixed>                $input the input (default: input() of the saved settings)
     * @param ?callable(array<string, mixed>, string): void   $write the writer (default: write())
     */
    public static function writeSaved(string $lock = Paths::CONFIG_LOCK, ?callable $input = null, ?callable $write = null, float $wait = self::LOCK_WAIT): void
    {
        self::locked(static function () use ($input, $write): void {
            $in = $input !== null ? $input() : self::input(Settings::fromPlesk());
            ($write ?? [self::class, 'write'])($in, (string) gethostname());
        }, $lock, $wait);
    }

    /**
     * Runs $fn holding the configuration lock (flock of $lock,
     * Paths::CONFIG_LOCK), which every writer of config.json from the
     * saved settings and records takes around reading its input and
     * writing the file. A lock that stays busy for $wait seconds fails
     * with SettingsBusy and runs nothing.
     *
     * @template T
     * @param callable(): T $fn
     * @return T
     */
    public static function locked(callable $fn, string $lock = Paths::CONFIG_LOCK, float $wait = self::LOCK_WAIT): mixed
    {
        RootFile::ensureDir(dirname($lock), 0700);
        if (is_link($lock)) {
            throw new RuntimeException(sprintf('%s is a symbolic link', $lock));
        }
        $previousUmask = umask(0077);
        try {
            $handle = @fopen($lock, 'c');
        } finally {
            umask($previousUmask);
        }
        if ($handle === false) {
            throw new RuntimeException(sprintf('could not open %s', $lock));
        }
        try {
            $deadline = microtime(true) + $wait;
            while (!flock($handle, LOCK_EX | LOCK_NB)) {
                if (microtime(true) >= $deadline) {
                    throw new SettingsBusy('busy: the configuration is being written by another save; try again in a moment');
                }
                usleep(50000);
            }
            try {
                return $fn();
            } finally {
                flock($handle, LOCK_UN);
            }
        } finally {
            fclose($handle);
        }
    }

    /**
     * The answer of destinations.php and jobs.php after an add or a set:
     * when the record was stored ($answer `ok` true), the configuration is
     * written again; when that fails the script exits 1 with
     * "<script>: <noun> <id> was saved, but the configuration was not
     * written: ...", since the record stays saved. A save that stored
     * nothing writes nothing.
     *
     * @param array<string, mixed> $answer {"ok", "message", "record"} or {"ok": false, ...}
     * @param callable(): void     $writeConfig writeSaved()
     * @return array{0: int, 1: array<string, mixed>} the exit code and the JSON answer
     */
    public static function afterSave(string $script, string $noun, array $answer, callable $writeConfig): array
    {
        if (($answer['ok'] ?? false) !== true) {
            return [0, $answer];
        }
        try {
            $writeConfig();
        } catch (\Throwable $e) {
            return [1, ['error' => sprintf('%s: %s %s was saved, but the configuration was not written: %s', $script, $noun, (string) $answer['record']['id'], $e->getMessage())]];
        }

        return [0, $answer];
    }

    public static function writeMysqlOptionFile(): void
    {
        RootFile::ensureDir(Paths::ETC_DIR);
        RootFile::write(Paths::MYSQL_CNF, self::mysqlOptionFileFrom(Paths::PSA_SHADOW));
    }

    /**
     * Rewrites the option file when it does not hold the password Plesk's
     * shadow file holds now (`plesk bin admin --set-mysql-password`, a
     * repair), so database backups do not fail from that night on. A file
     * with the right password is rewritten too when its mode is not 0600
     * or its owner is not $owner (the user this runs as: root for
     * inventory.php), so loosened permissions are put back.
     *
     * @param ?int $owner the owner the file must have; null: this process's effective user
     * @return bool whether the file was rewritten
     */
    public static function refreshMysqlOptionFile(string $shadow = Paths::PSA_SHADOW, string $target = Paths::MYSQL_CNF, ?int $owner = null): bool
    {
        $want = self::mysqlOptionFileFrom($shadow);
        if (is_link($target)) {
            throw new RuntimeException(sprintf('%s is a symbolic link', $target));
        }
        $owner ??= function_exists('posix_geteuid') ? posix_geteuid() : 0;
        clearstatcache(true, $target);
        $stat = is_file($target) ? @stat($target) : false;
        $current = $stat !== false ? @file_get_contents($target) : false;
        if (is_string($current) && self::optionFileMatches($current, $want)
            && ($stat['mode'] & 07777) === 0600 && $stat['uid'] === $owner) {
            return false;
        }
        RootFile::write($target, $want);

        return true;
    }

    /** Whether the option file on disk is the one the current password gives. */
    public static function optionFileMatches(string $current, string $want): bool
    {
        return hash_equals($want, $current);
    }

    private static function mysqlOptionFileFrom(string $shadow): string
    {
        $password = @file_get_contents($shadow);
        if ($password === false) {
            throw new RuntimeException(sprintf('could not read %s', $shadow));
        }

        return ConfigWriter::mysqlOptionFile(rtrim($password, "\r\n"));
    }
}
