<?php

declare(strict_types=1);

namespace Noiz\Relical;

use InvalidArgumentException;
use RuntimeException;
use Throwable;

/**
 * Reads and writes the destination records as root: one
 * DestinationRecord file per destination, `<dir>/<id>.json`, 0600 in a
 * 0700 directory, and for an SFTP server its pinned host key in its own
 * `<ssh dir>/known_hosts.<id>` (a folder on this server has none, and its
 * path passes the whole FolderPath rule, on disk, under the lock, just
 * before the write). Modelled on SettingsStore:
 *
 * - every write runs only as root (the web process reads and writes these
 *   files only through the root script destinations.php);
 * - every write holds one lock for all records (flock of `<dir>.lock`), so
 *   two pages never take the same id or the same name;
 * - a change built from an older `rev` than the record's is refused, so a
 *   page that is out of date never overwrites a newer change;
 * - every write appends one line to the panel audit (PanelAudit) with the
 *   record before and after and the result, refusals included; the audit
 *   file is opened before anything changes. DestinationSave adds a line
 *   through refused() for a change it refuses or whose test fails before
 *   the store is reached;
 * - a record file that cannot be read is never overwritten.
 *
 * A write stores a record only after its connection test passed
 * (DestinationSave), and writes the record's own known_hosts file only:
 * the 0.3.0 destination's file and every other record's stay as they are.
 * When the record then cannot be written, the key file is put back as it
 * was (removed again for a new record).
 * A refusal is an InvalidArgumentException with a plain message; a file
 * that cannot be read, a lock that stays busy (SettingsBusy) or a failed
 * write is a RuntimeException.
 */
final class DestinationStore
{
    /** How long a write waits for another writer, in seconds. */
    public const LOCK_WAIT = 10.0;

    /** The refusal of a change built from an older revision. */
    public const STALE = 'this destination was changed since the page was opened; open it again and repeat the change';

    /** The refusal of a name another destination has. */
    public const NAME_TAKEN = 'Name is already used by another destination';

    /** The refusal of a host key for a folder on this server. */
    public const NO_HOST_KEY = 'a folder on this server has no host key';

    private string $dir;
    private string $sshDir;
    private PanelAudit $audit;
    /** @var callable(): string */
    private $now;
    private float $lockWait;
    /** @var callable(): bool */
    private $isRoot;
    /** @var callable(string, string): void */
    private $writeRecord;
    private FolderPath $folderPath;

    /**
     * @param ?callable(): string             $now         the time as the contract writes it
     * @param ?callable(): bool               $isRoot      whether this process runs as root
     * @param ?callable(string, string): void $writeRecord writes a record file (RootFile::write, 0600; replaced in tests to make it fail)
     * @param ?FolderPath                     $folderPath  the path rule of a folder on this server (FolderPath::fromPlesk())
     */
    public function __construct(string $dir, string $sshDir, PanelAudit $audit, ?callable $now = null, float $lockWait = self::LOCK_WAIT, ?callable $isRoot = null, ?callable $writeRecord = null, ?FolderPath $folderPath = null)
    {
        $this->folderPath = $folderPath ?? FolderPath::fromPlesk();
        $this->dir = rtrim($dir, '/');
        $this->sshDir = rtrim($sshDir, '/');
        $this->audit = $audit;
        $this->now = $now ?? static fn (): string => gmdate('Y-m-d\TH:i:s\Z');
        $this->lockWait = $lockWait;
        $this->isRoot = $isRoot ?? static fn (): bool => function_exists('posix_geteuid') && posix_geteuid() === 0;
        $this->writeRecord = $writeRecord ?? static function (string $path, string $content): void {
            RootFile::write($path, $content, 0600);
        };
    }

    public static function fromPlesk(): self
    {
        return new self(Paths::DESTINATIONS_DIR, Paths::SSH_DIR, PanelAudit::fromPlesk());
    }

    public function path(string $id): string
    {
        return $this->dir . '/' . DestinationRecord::id($id) . '.json';
    }

    /** The record's own known_hosts file (Paths::destinationKnownHosts() on a server). */
    public function knownHostsPath(string $id): string
    {
        return $this->sshDir . '/known_hosts.' . DestinationRecord::id($id);
    }

    /** Where a connection test of values not stored yet pins the key it tries: beside the records' files. */
    public function sshDir(): string
    {
        return $this->sshDir;
    }

    public function now(): string
    {
        return ($this->now)();
    }

    // ----- reads -----

    /**
     * Every record, by name.
     *
     * @return list<array<string, mixed>>
     */
    public function all(): array
    {
        if (is_link($this->dir)) {
            throw new RuntimeException(sprintf('%s is a symbolic link', $this->dir));
        }
        $records = [];
        foreach (glob($this->dir . '/d*.json') ?: [] as $file) {
            $id = basename($file, '.json');
            if (preg_match(DestinationRecord::ID, $id) !== 1) {
                continue;
            }
            $record = $this->get($id);
            if ($record !== null) {
                $records[] = $record;
            }
        }
        usort($records, static fn (array $a, array $b): int => [strtolower($a['name']), $a['id']] <=> [strtolower($b['name']), $b['id']]);

        return $records;
    }

    /** @return ?array<string, mixed> */
    public function get(string $id): ?array
    {
        $path = $this->path($id);
        if (is_link($path)) {
            throw new RuntimeException(sprintf('%s is a symbolic link', $path));
        }
        if (!file_exists($path)) {
            return null;
        }
        $json = @file_get_contents($path);
        if ($json === false) {
            throw new RuntimeException(sprintf('could not read %s', $path));
        }
        try {
            return DestinationRecord::decode($json, $id);
        } catch (InvalidArgumentException $e) {
            throw new RuntimeException(sprintf('%s cannot be read (%s); it is left as it is', $path, $e->getMessage()));
        }
    }

    /**
     * The record, or a refusal naming the id.
     *
     * @return array<string, mixed>
     */
    public function require(string $id): array
    {
        $record = $this->get($id);
        if ($record === null) {
            throw new InvalidArgumentException(sprintf('there is no destination %s', $id));
        }

        return $record;
    }

    /** The record's pinned known_hosts line, or null when none is pinned. */
    public function pinnedLine(string $id): ?string
    {
        return KnownHosts::read($this->knownHostsPath($id));
    }

    /** The saved destination of an SFTP record, pinned in its own known_hosts file. */
    public function destination(string $id): Destination
    {
        $record = $this->require($id);
        if ($record['type'] !== DestinationRecord::TYPE_SFTP) {
            throw new InvalidArgumentException(sprintf('destination %s is a folder on this server, not an SFTP server', $id));
        }

        return Destination::fromRecord($record['sftp'], $this->knownHostsPath($id));
    }

    /**
     * Refuses a change built from another revision than the record's.
     *
     * @return array<string, mixed> the record
     */
    public function current(string $id, int $rev): array
    {
        $record = $this->require($id);
        if ($record['rev'] !== $rev) {
            throw new InvalidArgumentException(self::STALE);
        }

        return $record;
    }

    // ----- writes -----

    /**
     * Stores a new record of $type, after its test passed: an SFTP record
     * with its pinned host key, a folder record alone (its key line is "")
     * once its path passed the rule on disk.
     *
     * @param array<string, string|int> $values DestinationRecord::values() of $type
     * @param array{time: string, ok: bool, message: string} $test
     * @return array<string, mixed> the record as written
     */
    public function add(string $actor, array $values, string $knownHostsLine, array $test, string $type = DestinationRecord::TYPE_SFTP): array
    {
        return $this->audited('destination-add', $actor, null, function (array &$line) use ($actor, $values, $knownHostsLine, $test, $type): array {
            $values = $this->checked($type, $values, $knownHostsLine);
            self::passed($test);
            $records = $this->all();
            $this->nameFree($records, (string) $values['name'], null);
            $id = $this->nextId($records);
            $line['destination'] = $id;
            $record = DestinationRecord::create($id, $values, $test, Command::actor($actor), ($this->now)(), $type);
            $this->writeRecordOf($id, null, $knownHostsLine, $record);
            $line['after'] = self::audit($record, $knownHostsLine);

            return $record;
        });
    }

    /**
     * Changes a record built from revision $rev with values of its own
     * type, after its test passed; values of another type are refused (a
     * saved type never changes). An SFTP record's own known_hosts file is
     * rewritten only when the line changed; if the record then cannot be
     * written, the line before is put back. A folder record's path passes
     * the rule on disk first.
     *
     * @param array<string, string|int> $values DestinationRecord::values() of $type
     * @param array{time: string, ok: bool, message: string} $test
     * @return array<string, mixed> the record as written
     */
    public function set(string $id, string $actor, int $rev, array $values, string $knownHostsLine, array $test, string $type = DestinationRecord::TYPE_SFTP): array
    {
        return $this->audited('destination-set', $actor, $id, function (array &$line) use ($id, $actor, $rev, $values, $knownHostsLine, $test, $type): array {
            $record = $this->current($id, $rev);
            if ($record['type'] !== $type) {
                throw new InvalidArgumentException(DestinationRecord::TYPE_FIXED);
            }
            $values = $this->checked($type, $values, $knownHostsLine);
            self::passed($test);
            $before = $type === DestinationRecord::TYPE_SFTP ? $this->pinnedLine($id) : null;
            $line['before'] = self::audit($record, $before);
            $this->nameFree($this->all(), (string) $values['name'], $id);
            $new = DestinationRecord::changed($record, $values, $test, Command::actor($actor), ($this->now)());
            $this->writeRecordOf($id, $before, $knownHostsLine, $new);
            $line['after'] = self::audit($new, $knownHostsLine);

            return $new;
        });
    }

    /**
     * Pins a new host key for a saved record built from revision $rev
     * (hostkey.php trust <fingerprint> <id>), after the connection test with
     * that key passed, and keeps the test as the record's last test. It is
     * not a change of the form: the revision stays.
     *
     * @param array{time: string, ok: bool, message: string} $test
     * @return array<string, mixed> the record as written
     */
    public function pin(string $id, string $actor, int $rev, string $knownHostsLine, array $test): array
    {
        return $this->audited('destination-pin', $actor, $id, function (array &$line) use ($id, $rev, $knownHostsLine, $test): array {
            self::passed($test);
            $record = $this->current($id, $rev);
            if ($record['type'] !== DestinationRecord::TYPE_SFTP) {
                throw new InvalidArgumentException(self::NO_HOST_KEY);
            }
            $before = $this->pinnedLine($id);
            $line['before'] = self::audit($record, $before);
            $new = array_replace($record, ['last_test' => DestinationRecord::test($test['time'], $test['ok'], $test['message'])]);
            $this->writeWithKey($id, $before, $knownHostsLine, $new);
            $line['after'] = self::audit($new, $knownHostsLine);

            return $new;
        });
    }

    /**
     * Audits a write DestinationSave refused or whose connection test failed
     * before it reached the store: $result is "refused: ..." or
     * "failed: ...". Nothing else is written.
     */
    public function refused(string $kind, string $actor, ?string $id, string $result): void
    {
        if (!($this->isRoot)()) {
            throw new RuntimeException('the destination records are written only as root, through destinations.php');
        }
        $handle = $this->audit->open();
        try {
            $this->audit->write($handle, [
                'actor' => $actor, 'kind' => $kind, 'subscription' => null, 'domain' => null, 'destination' => $id,
                'before' => null, 'after' => null, 'request' => null, 'source_address' => null, 'result' => $result,
            ]);
        } finally {
            fclose($handle);
        }
    }

    /**
     * Records the outcome of a test of the saved destination (probe.php),
     * without a new revision: the test is not a change of the form.
     *
     * @param array{time: string, ok: bool, message: string} $test
     * @return array<string, mixed> the record as written
     */
    public function recordTest(string $id, string $actor, array $test): array
    {
        return $this->audited('destination-test', $actor, $id, function (array &$line) use ($id, $test): array {
            $record = $this->require($id);
            $line['before'] = ['last_test' => $record['last_test']];
            $new = array_replace($record, ['last_test' => DestinationRecord::test($test['time'], $test['ok'], $test['message'])]);
            $this->writeFile($this->path($id), DestinationRecord::encode($new));
            $line['after'] = ['last_test' => $new['last_test']];

            return $new;
        });
    }

    // ----- internals -----

    /**
     * The values of $type validated again; for a folder on this server,
     * its path by the whole rule, on disk, and no host key line.
     *
     * @param array<string, mixed> $values
     * @return array<string, string|int>
     */
    private function checked(string $type, array $values, string $knownHostsLine): array
    {
        StrictJson::oneOf($type, DestinationRecord::TYPES, 'type');
        $values = DestinationRecord::valuesOfType($type, $values);
        if ($type === DestinationRecord::TYPE_FOLDER) {
            if ($knownHostsLine !== '') {
                throw new InvalidArgumentException(self::NO_HOST_KEY);
            }
            $values['path'] = $this->folderPath->check((string) $values['path']);
        }

        return $values;
    }

    /**
     * Writes a record: an SFTP record with its key file (writeWithKey()),
     * a folder record alone.
     *
     * @param array<string, mixed> $record
     */
    private function writeRecordOf(string $id, ?string $before, string $knownHostsLine, array $record): void
    {
        if ($record['type'] === DestinationRecord::TYPE_SFTP) {
            $this->writeWithKey($id, $before, $knownHostsLine, $record);

            return;
        }
        $this->writeFile($this->path($id), DestinationRecord::encode($record));
    }

    /**
     * Writes the record's key file (only when the line changed) and then the
     * record; when the record cannot be written, puts the earlier key file
     * back, or removes the new one when there was none.
     *
     * @param array<string, mixed> $record
     */
    private function writeWithKey(string $id, ?string $before, string $knownHostsLine, array $record): void
    {
        $known = $this->knownHostsPath($id);
        if ($before !== $knownHostsLine) {
            KnownHosts::write($known, $knownHostsLine);
        }
        try {
            $this->writeFile($this->path($id), DestinationRecord::encode($record));
        } catch (Throwable $e) {
            if ($before === null) {
                @unlink($known);
            } elseif ($before !== $knownHostsLine) {
                KnownHosts::write($known, $before);
            }
            throw $e;
        }
    }

    /** @param array{time: string, ok: bool, message: string} $test */
    private static function passed(array $test): void
    {
        if (($test['ok'] ?? false) !== true) {
            throw new InvalidArgumentException('a destination is stored only after its connection test passed');
        }
    }

    /** @param list<array<string, mixed>> $records */
    private function nameFree(array $records, string $name, ?string $except): void
    {
        foreach ($records as $record) {
            if ($record['id'] !== $except && mb_strtolower($record['name'], 'UTF-8') === mb_strtolower($name, 'UTF-8')) {
                throw new InvalidArgumentException(self::NAME_TAKEN);
            }
        }
    }

    /**
     * The next id: one above the highest record or pinned key file, so an
     * id is never given twice while either is left.
     *
     * @param list<array<string, mixed>> $records
     */
    private function nextId(array $records): string
    {
        $highest = 0;
        foreach ($records as $record) {
            $highest = max($highest, (int) substr($record['id'], 1));
        }
        foreach (array_merge(glob($this->dir . '/d*.json') ?: [], glob($this->sshDir . '/known_hosts.d*') ?: []) as $file) {
            if (preg_match('/(?:^|\/|known_hosts\.)d([1-9][0-9]{0,8})(?:\.json)?$/D', $file, $m) === 1) {
                $highest = max($highest, (int) $m[1]);
            }
        }
        if ($highest >= 999999999) {
            throw new RuntimeException('no destination id is left');
        }

        return 'd' . ($highest + 1);
    }

    /**
     * What the audit keeps of a record: its revision, name and the block
     * of its type, and the pinned key's fingerprint (null for a folder on
     * this server).
     *
     * @param array<string, mixed> $record
     * @return array<string, mixed>
     */
    private static function audit(array $record, ?string $knownHostsLine): array
    {
        $type = (string) $record['type'];

        return [
            'rev' => $record['rev'],
            'name' => $record['name'],
            $type => $record[$type],
            'host_key' => KnownHosts::fingerprint($knownHostsLine),
        ];
    }

    /**
     * Runs one write under the lock with its audit line.
     *
     * @param callable(array<string, mixed>&): array<string, mixed> $write
     * @return array<string, mixed>
     */
    private function audited(string $kind, string $actor, ?string $id, callable $write): array
    {
        if (!($this->isRoot)()) {
            throw new RuntimeException('the destination records are written only as root, through destinations.php');
        }
        $handle = $this->audit->open();
        $line = [
            'actor' => $actor, 'kind' => $kind, 'subscription' => null, 'domain' => null, 'destination' => $id,
            'before' => null, 'after' => null, 'request' => null, 'source_address' => null, 'result' => 'ok',
        ];
        try {
            $out = $this->locked(function () use ($write, &$line): array {
                return $write($line);
            });
        } catch (InvalidArgumentException $e) {
            $line['after'] = null;
            $line['result'] = 'refused: ' . $e->getMessage();
            $this->audit->write($handle, $line);
            fclose($handle);
            throw $e;
        } catch (Throwable $e) {
            $line['after'] = null;
            $line['result'] = 'failed: ' . $e->getMessage();
            $this->audit->write($handle, $line);
            fclose($handle);
            throw $e;
        }
        try {
            $this->audit->write($handle, $line);
        } finally {
            fclose($handle);
        }

        return $out;
    }

    private function writeFile(string $path, string $content): void
    {
        RootFile::ensureDir(dirname($path), 0700);
        ($this->writeRecord)($path, $content);
    }

    /**
     * @template T
     * @param callable(): T $fn
     * @return T
     */
    private function locked(callable $fn): mixed
    {
        $path = $this->dir . '.lock';
        RootFile::ensureDir(dirname($path), 0700);
        if (is_link($path)) {
            throw new RuntimeException(sprintf('%s is a symbolic link', $path));
        }
        $previousUmask = umask(0077);
        try {
            $handle = @fopen($path, 'c');
        } finally {
            umask($previousUmask);
        }
        if ($handle === false) {
            throw new RuntimeException(sprintf('could not open %s', $path));
        }
        try {
            $deadline = microtime(true) + $this->lockWait;
            while (!flock($handle, LOCK_EX | LOCK_NB)) {
                if (microtime(true) >= $deadline) {
                    throw new SettingsBusy('busy: another change to the destinations is being saved; try again in a moment');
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
}
