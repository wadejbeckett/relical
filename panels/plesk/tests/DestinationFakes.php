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
        return new DestinationSave($this->store(), $this->scanner(), $this->tester(), $this->use());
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
        return new DestinationCheck(static fn (): array => $settings, $this->store(), $this->scanner(), $this->tester(), $this->use(), $knownHosts);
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
