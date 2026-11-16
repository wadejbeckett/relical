<?php

declare(strict_types=1);

namespace Noiz\Relical\Tests;

use Noiz\Relical\Destination;
use Noiz\Relical\DestinationCheck;
use Noiz\Relical\DestinationSave;
use Noiz\Relical\DestinationStore;
use Noiz\Relical\DestinationUse;
use Noiz\Relical\FolderPath;
use Noiz\Relical\HostNoAnswer;
use Noiz\Relical\PanelAudit;
use Noiz\Relical\RootFile;
use RuntimeException;

/**
 * A destination store in a temporary directory, with a host that answers
 * ssh-keyscan with a made-up key and a connection test whose answer the
 * test sets, for DestinationStoreTest and DestinationCheckTest.
 */
final class DestinationFakes
{
    /** A made-up ed25519 key (bytes 1..32) and its fingerprint (as HostKeyTest). */
    public const KEY = 'AAAAC3NzaC1lZDI1NTE5AAAAIAECAwQFBgcICQoLDA0ODxAREhMUFRYXGBkaGxwdHh8g';
    public const FINGERPRINT = 'SHA256:mKqU+0K8OhKmA8bBQi9Rz0Q5l7/g160hIP+rJYSTNj4';
    /** Another made-up key (32 bytes of 7). */
    public const OTHER_KEY = 'AAAAC3NzaC1lZDI1NTE5AAAAIAcHBwcHBwcHBwcHBwcHBwcHBwcHBwcHBwcHBwcHBwcH';
    public const OTHER_FINGERPRINT = 'SHA256:gNSIRW+2Iyiuvsdp/bgjy38bvWHw6wQm3tuoXrl3WjQ';

    public const NOW = '2026-11-11T09:00:00Z';

    public const VALUES = [
        'name' => 'Backup host', 'host' => 'backup.example.test',
        'port' => 22, 'user' => 'relical', 'path' => 'relical',
    ];

    public const BOX = [
        'name' => 'Storage two', 'host' => 'sftp2.example.test',
        'port' => 23, 'user' => 'backup2', 'path' => 'relical',
    ];

    /** A folder on this server (DestinationRecord::values() of type folder). */
    public const FOLDER = ['name' => 'Local disk', 'path' => '/var/backups/relical'];

    public string $dir;
    public bool $root = true;

    /** @var array<string, string> host => the base64 key it offers */
    public array $keys = [];

    /** @var list<string> hosts whose key scan runs out of time (HostNoAnswer) */
    public array $silent = [];

    /** What every key scan prints, when set, in place of the key of $keys. */
    public ?string $scanOutput = null;

    /**
     * The filesystem the store's FolderPath sees: these paths are there,
     * and each link of $links leads to its real path.
     *
     * @var list<string>
     */
    public array $existing = ['/', '/var', '/var/backups', '/srv'];

    /** @var array<string, string> a link => the real path it leads to */
    public array $links = [];

    /** @var array{ok: bool, message: string} what the connection test answers */
    public array $answer = ['ok' => true, 'message' => 'Connected.'];

    /** @var list<array{host: string, known_hosts: string, content: string}> every test run, with the file it was given */
    public array $tests = [];

    /** @var array{ok: bool, message: string} what the test of a folder on this server answers */
    public array $folderAnswer = ['ok' => true, 'message' => 'Relical wrote, read back and removed a test file in /var/backups/relical.'];

    /** @var list<string> every folder on this server tested, with the path it was given */
    public array $folderTests = [];

    /** Whether writing a record file fails (the known_hosts files are still written). */
    public bool $failRecordWrite = false;

    /** @var list<array<string, mixed>> the job records (BackupJobStore::all()) */
    public array $jobs = [];

    public function __construct()
    {
        $this->dir = sys_get_temp_dir() . '/relical-destinations-' . bin2hex(random_bytes(6));
        mkdir($this->dir, 0700);
    }

    public function store(): DestinationStore
    {
        return new DestinationStore(
            $this->dir . '/etc/destinations',
            $this->dir . '/etc/ssh',
            new PanelAudit($this->audit(), static fn (): string => self::NOW),
            static fn (): string => self::NOW,
            0.3,
            fn (): bool => $this->root,
            function (string $path, string $content): void {
                if ($this->failRecordWrite) {
                    throw new RuntimeException(sprintf('could not write %s', $path));
                }
                RootFile::write($path, $content, 0600);
            },
            new FolderPath(
                FolderPath::KEPT,
                FolderPath::SYSTEM,
                FolderPath::SHARED,
                fn (string $path): string => $this->links[$path] ?? $path,
                fn (string $path): bool => in_array($path, $this->existing, true) || isset($this->links[$path])
            )
        );
    }

    public function save(): DestinationSave
    {
        return new DestinationSave($this->store(), $this->scanner(), $this->tester(), $this->use(), $this->folderTester());
    }

    /** The jobs of $jobs, with their locks under locksDir(). */
    public function use(): DestinationUse
    {
        return new DestinationUse(fn (): array => $this->jobs, $this->locksDir());
    }

    /** Where the job locks are (Paths::LOCKS_DIR on a server). */
    public function locksDir(): string
    {
        return $this->dir . '/var/locks';
    }

    /** A job lock's file (Paths::jobLock()). */
    public function jobLock(string $id): string
    {
        return $this->locksDir() . '/job-' . $id . '.lock';
    }

    /**
     * What hostkey.php and probe.php do, with the 0.3.0 destination of
     * $settings pinned in $knownHosts.
     *
     * @param array<string, mixed> $settings Settings::configInput()
     */
    public function check(array $settings, string $knownHosts): DestinationCheck
    {
        return new DestinationCheck(static fn (): array => $settings, $this->store(), $this->scanner(), $this->tester(), $this->tester(), $this->use(), $knownHosts, $this->folderTester());
    }

    /** The legacy known_hosts file of check(), beside the records' files. */
    public function legacyKnownHosts(): string
    {
        return $this->dir . '/etc/ssh/known_hosts';
    }

    /** @return callable(Destination): string */
    private function scanner(): callable
    {
        return function (Destination $destination): string {
            if (in_array($destination->host, $this->silent, true)) {
                throw HostNoAnswer::forScan($destination, DestinationSave::KEYSCAN_TIMEOUT);
            }
            if ($this->scanOutput !== null) {
                return $this->scanOutput;
            }
            $key = $this->keys[$destination->host] ?? null;

            return $key === null ? '' : $destination->knownHostsName() . ' ssh-ed25519 ' . $key . "\n";
        };
    }

    /** @return callable(Destination): array{ok: bool, message: string} */
    private function tester(): callable
    {
        return function (Destination $destination): array {
            $this->tests[] = [
                'host' => $destination->host,
                'known_hosts' => $destination->knownHosts,
                'content' => (string) @file_get_contents($destination->knownHosts),
            ];

            return $this->answer;
        };
    }

    /** @return callable(string): array{ok: bool, message: string} */
    private function folderTester(): callable
    {
        return function (string $path): array {
            $this->folderTests[] = $path;

            return $this->folderAnswer;
        };
    }

    // ----- a backup server's SFTP, for DestinationWriteTest -----

    /** The SFTP user's home on the fake server: a relative folder starts here. */
    public string $remoteHome = '/home/relical';

    /** @var list<string> the folders on the fake server */
    public array $remoteDirs = ['/', '/home', '/home/relical'];

    /** @var array<string, string> the files on the fake server: absolute path => content */
    public array $remoteFiles = [];

    /**
     * @var list<array{argv: list<string>, timeout: float, stdin: string}> every sftp session, as
     *      DestinationWriteTest started it
     */
    public array $sessions = [];

    /**
     * What goes wrong on the fake server: 'connect' => [code, stderr] (no
     * command runs), 'timeout' => [session number from 1, commands run
     * before the time runs out], 'mkdir'|'put'|'get'|'rm' => the reason
     * the server gives, 'partial' => the bytes a put writes before it
     * fails with 'put''s reason, 'corrupt' => true (a get reads other
     * bytes than the file holds), 'banner' => a line the server's sshd
     * writes to stderr before any command (an sshd Banner), 'drop' =>
     * [session number from 1, commands echoed] (the connection is lost
     * after the last of them is echoed and before it runs: exit 255,
     * "Connection closed"), 'putLine' => the whole error line a put
     * gives instead of "dest open", with %s for the path.
     *
     * @var array<string, mixed>
     */
    public array $sftpFails = [];

    /**
     * Process::capture for sftp in batch mode against the fake server: it
     * echoes each command to stdout as sftp does ("sftp> ..."), writes
     * OpenSSH 9's error lines to stderr, ending "\r\n" as sftp's do, stops at the first failing
     * command without a leading "-" (exit 1), and copies files between
     * this machine and the fake server for put and get.
     *
     * @return callable(list<string>, float, string): array{code: int, stdout: string, stderr: string, timed_out: bool}
     */
    public function sftpCapture(): callable
    {
        return function (array $argv, float $timeout, string $stdin = ''): array {
            $this->sessions[] = ['argv' => $argv, 'timeout' => $timeout, 'stdin' => $stdin];
            if (isset($this->sftpFails['connect'])) {
                [$code, $stderr] = $this->sftpFails['connect'];

                return ['code' => $code, 'stdout' => '', 'stderr' => $stderr, 'timed_out' => false];
            }
            [$timeoutSession, $runBeforeTimeout] = $this->sftpFails['timeout'] ?? [0, 0];
            $timesOut = $timeoutSession === count($this->sessions);
            [$dropSession, $echoedBeforeDrop] = $this->sftpFails['drop'] ?? [0, 0];
            $drops = $dropSession === count($this->sessions);
            $out = '';
            $err = isset($this->sftpFails['banner']) ? $this->sftpFails['banner'] . "\r\n" : '';
            $cwd = $this->remoteHome;
            $ran = 0;
            foreach (explode("\n", $stdin) as $line) {
                if ($line === '') {
                    continue;
                }
                if ($timesOut && $ran === $runBeforeTimeout) {
                    return ['code' => -1, 'stdout' => $out, 'stderr' => $err, 'timed_out' => true];
                }
                $ran++;
                $out .= 'sftp> ' . $line . "\n";
                if ($drops && $ran === $echoedBeforeDrop) {
                    return ['code' => 255, 'stdout' => $out, 'stderr' => $err . "Connection closed\n", 'timed_out' => false];
                }
                $soft = $line[0] === '-';
                preg_match_all('/"([^"]*)"/', $line, $m);
                $args = $m[1];
                $command = strtok(ltrim($line, '-'), ' ');
                $error = $this->sftpCommand((string) $command, $args, $cwd, $out);
                if ($error !== null) {
                    // OpenSSH's error() ends a line with "\r\n".
                    $err .= $error . "\r\n";
                    if (!$soft) {
                        return ['code' => 1, 'stdout' => $out, 'stderr' => $err, 'timed_out' => false];
                    }
                }
            }
            if ($timesOut) {
                return ['code' => -1, 'stdout' => $out, 'stderr' => $err, 'timed_out' => true];
            }

            return ['code' => 0, 'stdout' => $out, 'stderr' => $err, 'timed_out' => false];
        };
    }

    /**
     * One command on the fake server; null when it worked, else its error line.
     *
     * @param list<string> $args
     */
    private function sftpCommand(string $command, array $args, string &$cwd, string &$out): ?string
    {
        $remote = fn (string $path): string => self::normal($path[0] === '/' ? $path : $cwd . '/' . $path);
        switch ($command) {
            case 'ls':
                $path = $remote($args[0]);
                if (isset($this->remoteFiles[$path])) {
                    $out .= $args[0] . "\n";

                    return null;
                }
                if (in_array($path, $this->remoteDirs, true)) {
                    foreach (array_merge($this->remoteDirs, array_keys($this->remoteFiles)) as $entry) {
                        if (dirname($entry) === $path && $entry !== $path) {
                            $out .= basename($entry) . "\n";
                        }
                    }

                    return null;
                }

                return sprintf('Can\'t ls: "%s" not found', $path);
            case 'cd':
                $path = $remote($args[0]);
                if (in_array($path, $this->remoteDirs, true)) {
                    $cwd = $path;

                    return null;
                }

                return isset($this->remoteFiles[$path]) ? sprintf('Can\'t change directory: "%s" is not a directory', $path) : 'stat remote: No such file or directory';
            case 'mkdir':
                $path = $remote($args[0]);
                if (isset($this->sftpFails['mkdir'])) {
                    return sprintf('remote mkdir "%s": %s', $path, $this->sftpFails['mkdir']);
                }
                if (in_array($path, $this->remoteDirs, true) || isset($this->remoteFiles[$path])) {
                    return sprintf('remote mkdir "%s": Failure', $path);
                }
                if (!in_array(dirname($path), $this->remoteDirs, true)) {
                    return sprintf('remote mkdir "%s": No such file or directory', $path);
                }
                $this->remoteDirs[] = $path;

                return null;
            case 'put':
                $path = $remote($args[1]);
                if (!in_array(dirname($path), $this->remoteDirs, true)) {
                    return sprintf('dest open "%s": No such file or directory', $path);
                }
                if (isset($this->sftpFails['partial'])) {
                    $this->remoteFiles[$path] = substr((string) file_get_contents($args[0]), 0, (int) $this->sftpFails['partial']);

                    return sprintf('write remote "%s": %s', $path, $this->sftpFails['put'] ?? 'Failure');
                }
                if (isset($this->sftpFails['putLine'])) {
                    return sprintf((string) $this->sftpFails['putLine'], $path);
                }
                if (isset($this->sftpFails['put'])) {
                    return sprintf('dest open "%s": %s', $path, $this->sftpFails['put']);
                }
                $this->remoteFiles[$path] = (string) file_get_contents($args[0]);

                return null;
            case 'get':
                $path = $remote($args[0]);
                if (!isset($this->remoteFiles[$path])) {
                    return sprintf('File "%s" not found.', $path);
                }
                if (isset($this->sftpFails['get'])) {
                    return sprintf('remote open "%s": %s', $path, $this->sftpFails['get']);
                }
                file_put_contents($args[1], ($this->sftpFails['corrupt'] ?? false) ? strrev($this->remoteFiles[$path]) . 'x' : $this->remoteFiles[$path]);

                return null;
            case 'rm':
                $path = $remote($args[0]);
                if (isset($this->sftpFails['rm'])) {
                    return sprintf('remote delete %s: %s', $path, $this->sftpFails['rm']);
                }
                if (!isset($this->remoteFiles[$path])) {
                    return sprintf('remote delete %s: No such file or directory', $path);
                }
                unset($this->remoteFiles[$path]);

                return null;
        }

        return sprintf('Invalid command "%s".', $command);
    }

    private static function normal(string $path): string
    {
        $parts = [];
        foreach (explode('/', $path) as $part) {
            if ($part !== '' && $part !== '.') {
                $parts[] = $part;
            }
        }

        return '/' . implode('/', $parts);
    }

    public function audit(): string
    {
        return $this->dir . '/var/panel/audit.jsonl';
    }

    /** @return list<array<string, mixed>> */
    public function auditLines(): array
    {
        if (!is_file($this->audit())) {
            return [];
        }

        return array_values(array_map(
            static fn (string $line): array => json_decode($line, true, 512, JSON_THROW_ON_ERROR),
            array_filter(explode("\n", (string) file_get_contents($this->audit())), 'strlen')
        ));
    }

    /** Every file under the ssh directory and the records' directory, relative, sorted. */
    public function files(): array
    {
        $out = [];
        foreach (['etc/ssh', 'etc/destinations'] as $sub) {
            foreach (glob($this->dir . '/' . $sub . '/{,.}*', GLOB_BRACE) ?: [] as $file) {
                if (is_file($file)) {
                    $out[] = $sub . '/' . basename($file);
                }
            }
        }
        sort($out);

        return $out;
    }

    public function remove(): void
    {
        self::rmTree($this->dir);
    }

    private static function rmTree(string $path): void
    {
        if (is_dir($path) && !is_link($path)) {
            foreach (scandir($path) ?: [] as $entry) {
                if ($entry !== '.' && $entry !== '..') {
                    self::rmTree($path . '/' . $entry);
                }
            }
            @rmdir($path);
            return;
        }
        @unlink($path);
    }
}
