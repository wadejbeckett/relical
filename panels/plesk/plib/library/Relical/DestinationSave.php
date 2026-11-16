<?php

declare(strict_types=1);

namespace Noiz\Relical;

use InvalidArgumentException;
use RuntimeException;
use Throwable;

/**
 * What destinations.php does as root with the values of the destination
 * form: check the host key, test the connection, and save. Save runs the
 * test (CONTENT s-destination-add, A14), and a destination is stored only
 * when the test passed: a failed test answers why and stores nothing, not
 * the record, not its key. The test of a destination record is the write
 * test of rule 30 (DestinationWriteTest): one file of its own written,
 * read back and removed, for an SFTP server and for a folder on this
 * server alike; the 0.3.0 list-only test (connectionTest()) stays for
 * probe.php without an id.
 *
 * The host key: a save or a test with a fingerprint pins the key a fresh
 * scan finds only when it has that fingerprint (HostKey::trustedLine);
 * without one, a saved destination whose host and port did not change
 * keeps the key pinned for it, and anything else is refused until the
 * administrator has checked the host key. The test runs against a
 * temporary known_hosts file holding only that key, which is removed
 * afterwards; the record's own file is written by DestinationStore with the
 * record.
 *
 * A destination a job record names keeps where it points: a change of
 * its host, port, user or path is refused before anything connects, and
 * nothing of it is saved or pinned while a run of such a job holds its
 * lock (DestinationUse). set() and pin() take those job locks for the
 * length of the write: pin() lets go of them when it returns, set() keeps
 * them until release(), so destinations.php writes the configuration
 * before a run can start.
 *
 * A folder on this server is tested as root on its path, with no host
 * key; a change whose type is not the saved record's is refused (a saved
 * type never changes), and a folder record has no host key to pin.
 *
 * Every save, pin and test of a saved destination is audited with the
 * login acting: a change refused here (a taken name, a stale revision, a
 * host key not checked, a destination a job uses) or whose test fails
 * writes its line through DestinationStore::refused(); one that reaches the
 * store is audited there.
 */
final class DestinationSave
{
    /** How long ssh-keyscan may take, in seconds. */
    public const KEYSCAN_TIMEOUT = 15;

    /** The refusal of a save or test before the host key was checked. */
    public const CHECK_FIRST = 'Check the host key first: press Check host key, compare the fingerprint with the one the server shows, then save';

    /** The answer of a host key check that got no answer in time (SCREENS-3 4c): host, port, seconds. */
    public const NO_ANSWER = 'No answer from %s on port %d within %d seconds. Check the host name and the port, and that the backup server lets this server in, then press Check host key again.';

    /** The answer of a host key check whose host gave no ed25519 key (SCREENS-3 4c "No key given"): host, port. */
    public const NO_KEY = '%s gave no ED25519 host key on port %d. Check the host name and the port, and that the backup server lets this server in, then press Check host key again.';

    /** The same for a test, and so for a Save (4d, 4f): it ends as its neighbours there end. */
    public const NO_KEY_TEST = '%s gave no ED25519 host key on port %d. Check the host name and the port, and that the backup server lets this server in, then test again.';

    /** The scan reply's `trusted`: no key trusted for the saved id at this host and port, the scanned one, or another. */
    public const TRUSTED_NONE = 'none';
    public const TRUSTED_SAME = 'same';
    public const TRUSTED_OTHER = 'other';

    private DestinationStore $store;
    /** @var callable(Destination): string */
    private $scan;
    /** @var callable(Destination): array{ok: bool, message: string} */
    private $test;
    private DestinationUse $use;
    /** @var callable(string): array{ok: bool, message: string} */
    private $folderTest;

    /**
     * @param callable(Destination): string                               $scan       ssh-keyscan's output for the destination
     * @param callable(Destination): array{ok: bool, message: string}      $test       the write test of an SFTP destination (DestinationWriteTest::sftp())
     * @param DestinationUse                                               $use        the jobs that name a destination, and their locks
     * @param ?callable(string): array{ok: bool, message: string}          $folderTest the write test of a folder on this server (DestinationWriteTest::folder());
     *                                                                                 the server's when not given
     */
    public function __construct(DestinationStore $store, callable $scan, callable $test, DestinationUse $use, ?callable $folderTest = null)
    {
        $this->store = $store;
        $this->scan = $scan;
        $this->test = $test;
        $this->use = $use;
        $this->folderTest = $folderTest ?? static fn (string $path): array => DestinationWriteTest::fromPlesk($store->sshDir())->folder($path);
    }

    /** On a server: ssh-keyscan and the write test with the extension's key. */
    public static function fromPlesk(DestinationStore $store): self
    {
        $write = DestinationWriteTest::fromPlesk($store->sshDir());

        return new self($store, [self::class, 'keyscan'], [$write, 'sftp'], DestinationUse::fromPlesk(), [$write, 'folder']);
    }

    /**
     * ssh-keyscan's output for the destination (argv, no shell, killed after
     * KEYSCAN_TIMEOUT).
     *
     * @throws HostNoAnswer when the scan ran out of time
     */
    public static function keyscan(Destination $destination): string
    {
        $keyscan = Installer::findTool(new LocalProbe(), Paths::SSH_KEYSCAN);
        $result = Process::capture($destination->keyscanArgv($keyscan, 10), self::KEYSCAN_TIMEOUT);
        if ($result['timed_out']) {
            throw HostNoAnswer::forScan($destination, self::KEYSCAN_TIMEOUT);
        }

        return $result['stdout'];
    }

    /**
     * ConnectionTest::run() with the extension's key and the destination's
     * known_hosts file, as probe.php ran it in 0.3.0: the list-only test of
     * the 0.3.0 destination (probe.php without an id).
     *
     * @return array{ok: bool, message: string}
     */
    public static function connectionTest(Destination $destination): array
    {
        $sftp = is_file($destination->knownHosts) && is_file(Paths::SSH_KEY) ? Installer::findTool(new LocalProbe(), Paths::SFTP) : '';

        return ConnectionTest::run($destination, $sftp, Paths::SSH_KEY, [Process::class, 'capture']);
    }

    /**
     * The host key the host offers now: whether the record named by `id`
     * has exactly that key pinned (`pinned`, as hostkey.php says it), and
     * `trusted` (SCREENS-3 4c): `same` when `id` names a saved SFTP record
     * at the same host and port whose pinned line is the scanned one,
     * `other` when such a record has another line pinned, `none` in every
     * other case. A scan that gets no answer in time, or no ed25519 key,
     * answers {ok: false, message} with 4c's sentence.
     *
     * @param array{id: ?string, host: string, port: int} $payload DestinationRecord::scanPayload()
     * @return array{ok: bool, host?: string, port?: int, fingerprint?: string, pinned?: bool, trusted?: string, message?: string}
     */
    public function scan(array $payload): array
    {
        $known = $payload['id'] !== null ? $this->store->knownHostsPath($payload['id']) : $this->scratchPath();
        $destination = Destination::fromRecord(['host' => $payload['host'], 'port' => $payload['port'], 'user' => 'relical', 'path' => 'relical'], $known);
        try {
            $scanned = ($this->scan)($destination);
        } catch (HostNoAnswer $e) {
            return ['ok' => false, 'message' => sprintf(self::NO_ANSWER, $destination->host, $destination->port, self::KEYSCAN_TIMEOUT)];
        }
        try {
            $key = HostKey::fromKeyscan($scanned, $destination);
        } catch (InvalidArgumentException $e) {
            if ($e->getCode() !== HostKey::NO_KEY) {
                throw $e;
            }

            return ['ok' => false, 'message' => sprintf(self::NO_KEY, $destination->host, $destination->port)];
        }
        $line = $key->knownHostsLine($destination);
        $record = $payload['id'] !== null ? $this->store->get($payload['id']) : null;
        $trusted = self::TRUSTED_NONE;
        if ($record !== null && $record['type'] === DestinationRecord::TYPE_SFTP
            && $record['sftp']['host'] === $destination->host && $record['sftp']['port'] === $destination->port) {
            $pinned = $this->store->pinnedLine((string) $record['id']);
            if ($pinned !== null) {
                $trusted = $pinned === $line ? self::TRUSTED_SAME : self::TRUSTED_OTHER;
            }
        }

        return [
            'ok' => true,
            'host' => $destination->host,
            'port' => $destination->port,
            'fingerprint' => $key->fingerprint(),
            'pinned' => $record !== null && KnownHosts::pinned($destination, $line),
            'trusted' => $trusted,
        ];
    }

    /**
     * Tests values that are not stored (the form as typed) with the write
     * test; stores nothing but what the test itself makes (a missing
     * folder). Values of another type than the saved record `id` names
     * (absent: sftp) are refused before its block is read, as in set(). An
     * SFTP test without a checked host key, and with no key pinned for the
     * saved record's unchanged host and port, is a failed test.
     *
     * @param array{type?: string, id: ?string, connection?: array{host: string, port: int, user: string, path: string}, path?: string, fingerprint: string} $payload DestinationRecord::testPayload()
     * @return array{ok: bool, message: string}
     */
    public function test(array $payload): array
    {
        $type = $payload['type'] ?? DestinationRecord::TYPE_SFTP;
        $record = $payload['id'] !== null ? $this->store->require($payload['id']) : null;
        if ($record !== null && $record['type'] !== $type) {
            throw new InvalidArgumentException(DestinationRecord::TYPE_FIXED);
        }
        if ($type === DestinationRecord::TYPE_FOLDER) {
            return $this->testFolder((string) $payload['path']);
        }
        try {
            $line = $this->line($payload['connection'], $payload['fingerprint'], $record);
            if ($line === null) {
                return ['ok' => false, 'message' => DestinationWriteTest::NOT_CHECKED];
            }

            return $this->tryWith($payload['connection'], $line);
        } catch (RuntimeException $e) {
            return ['ok' => false, 'message' => $e->getMessage()];
        }
    }

    /**
     * Adds a destination when its test passes.
     *
     * @param array{type?: string, rev: ?int, values: array<string, string|int>, fingerprint: string} $payload DestinationRecord::savePayload()
     * @return array{ok: bool, message: string, record: ?array<string, mixed>}
     */
    public function add(string $actor, array $payload): array
    {
        Command::actor($actor);
        $type = $payload['type'] ?? DestinationRecord::TYPE_SFTP;
        $values = $payload['values'];
        $tried = $this->tried('destination-add', $actor, null, function () use ($type, $values, $payload): array {
            $this->refuseTakenName($values['name'], null);

            return $this->testOfType($type, $values, $payload['fingerprint'], null);
        });
        if (!$tried['ok']) {
            return ['ok' => false, 'message' => $tried['message'], 'record' => null];
        }

        return ['ok' => true, 'message' => $tried['message'], 'record' => $this->store->add($actor, $values, $tried['line'], $this->outcome($tried), $type)];
    }

    /**
     * Changes a saved destination when its test passes, refusing before
     * anything connects a change built from an older revision, a change of
     * where a destination a job names points, and any change while a run of
     * such a job holds its lock, and a change whose type (absent: sftp) is
     * not the saved record's. When the change is stored, the job locks
     * stay held until release().
     *
     * @param array{type?: string, rev: ?int, values: array<string, string|int>, fingerprint: string} $payload DestinationRecord::savePayload()
     * @return array{ok: bool, message: string, record: ?array<string, mixed>}
     */
    public function set(string $id, string $actor, array $payload): array
    {
        Command::actor($actor);
        $type = $payload['type'] ?? DestinationRecord::TYPE_SFTP;
        $values = $payload['values'];
        try {
            $tried = $this->tried('destination-set', $actor, $id, function () use ($id, $type, $values, $payload): array {
                if ($payload['rev'] === null) {
                    throw new InvalidArgumentException('a change of a destination needs the revision it was built from');
                }
                $record = $this->store->current($id, $payload['rev']);
                if ($record['type'] !== $type) {
                    throw new InvalidArgumentException(DestinationRecord::TYPE_FIXED);
                }
                $this->refuseTakenName($values['name'], $id);
                $this->use->refuseMove($record, $values);
                $this->use->hold($id);

                return $this->testOfType($type, $values, $payload['fingerprint'], $record);
            });
            if (!$tried['ok']) {
                $this->use->release();

                return ['ok' => false, 'message' => $tried['message'], 'record' => null];
            }

            return ['ok' => true, 'message' => $tried['message'], 'record' => $this->store->set($id, $actor, (int) $payload['rev'], $values, $tried['line'], $this->outcome($tried), $type)];
        } catch (Throwable $e) {
            $this->use->release();
            throw $e;
        }
    }

    /**
     * Pins the key a fresh scan of a saved SFTP destination finds, only
     * when it has the confirmed fingerprint and the write test with it
     * passes (hostkey.php trust <fingerprint> <id>), never while a run of a
     * job that names the destination holds its lock. A folder record has
     * no host key.
     *
     * @return array{ok: bool, message: string, record: ?array<string, mixed>}
     */
    public function pin(string $id, string $actor, string $fingerprint): array
    {
        Command::actor($actor);
        $record = null;
        try {
            $tried = $this->tried('destination-pin', $actor, $id, function () use ($id, $fingerprint, &$record): array {
                $record = $this->store->require($id);
                if ($record['type'] !== DestinationRecord::TYPE_SFTP) {
                    throw new InvalidArgumentException(DestinationStore::NO_HOST_KEY);
                }
                if ($fingerprint === '') {
                    throw new InvalidArgumentException(self::CHECK_FIRST);
                }
                $this->use->hold($id);

                return $this->lineAndTest($record['sftp'], $fingerprint, null);
            });
            if (!$tried['ok']) {
                return ['ok' => false, 'message' => $tried['message'], 'record' => null];
            }

            return ['ok' => true, 'message' => $tried['message'], 'record' => $this->store->pin($id, $actor, (int) $record['rev'], $tried['line'], $this->outcome($tried))];
        } finally {
            $this->use->release();
        }
    }

    /**
     * Tests the saved destination by its type with the write test (an
     * SFTP server with its own known_hosts file, a folder on this server on
     * its path) and keeps the outcome as the record's last test, audited
     * with the login acting (Test connection on its page: destinations.php
     * test-saved <id> <login>; probe.php <id> as root).
     *
     * @return array{ok: bool, message: string}
     */
    public function testSaved(string $id, string $actor): array
    {
        Command::actor($actor);
        $record = $this->store->require($id);
        $result = $record['type'] === DestinationRecord::TYPE_FOLDER
            ? ($this->folderTest)((string) $record['folder']['path'])
            : ($this->test)($this->store->destination($id));
        if (!is_bool($result['ok'] ?? null) || !is_string($result['message'] ?? null)) {
            throw new RuntimeException('the connection test gave no answer');
        }
        $this->store->recordTest($id, $actor, $this->outcome($result));

        return ['ok' => $result['ok'], 'message' => $result['message']];
    }

    /** Lets go of the job locks a stored set() kept, once the configuration is written. */
    public function release(): void
    {
        $this->use->release();
    }

    // ----- internals -----

    /**
     * Runs what comes before the store, auditing a refusal (rethrown) and a
     * failure (returned with ok false).
     *
     * @param callable(): array{ok: bool, message: string, line: string} $fn
     * @return array{ok: bool, message: string, line: string}
     */
    private function tried(string $kind, string $actor, ?string $id, callable $fn): array
    {
        try {
            $out = $fn();
        } catch (InvalidArgumentException $e) {
            $this->store->refused($kind, $actor, $id, 'refused: ' . $e->getMessage());
            throw $e;
        }
        if (!$out['ok']) {
            $this->store->refused($kind, $actor, $id, 'failed: ' . $out['message']);
        }

        return $out;
    }

    /**
     * The write test of values of $type before they are stored, with the
     * known_hosts line an SFTP destination is then pinned with ("" for a
     * folder on this server).
     *
     * @param array<string, string|int> $values DestinationRecord::values() of $type
     * @param ?array<string, mixed> $record the saved record, when the values change one
     * @return array{ok: bool, message: string, line: string}
     */
    private function testOfType(string $type, array $values, string $fingerprint, ?array $record): array
    {
        if ($type === DestinationRecord::TYPE_FOLDER) {
            return $this->testFolder((string) $values['path']) + ['line' => ''];
        }

        return $this->lineAndTest($values, $fingerprint, $record);
    }

    /**
     * The write test of a folder on this server.
     *
     * @return array{ok: bool, message: string}
     */
    private function testFolder(string $path): array
    {
        $result = ($this->folderTest)($path);
        if (!is_bool($result['ok'] ?? null) || !is_string($result['message'] ?? null)) {
            throw new RuntimeException('the connection test gave no answer');
        }

        return ['ok' => $result['ok'], 'message' => $result['message']];
    }

    /**
     * The line to pin and the test with it; a host that answers with
     * another key or not at all is a failed test.
     *
     * @param array{host: string, port: int, user: string, path: string} $connection
     * @param ?array<string, mixed> $record
     * @return array{ok: bool, message: string, line: string}
     * @throws InvalidArgumentException CHECK_FIRST when no host key was checked and none is pinned for an unchanged host and port
     */
    private function lineAndTest(array $connection, string $fingerprint, ?array $record): array
    {
        try {
            $line = $this->line($connection, $fingerprint, $record);
            if ($line === null) {
                throw new InvalidArgumentException(self::CHECK_FIRST);
            }

            return $this->tryWith($connection, $line) + ['line' => $line];
        } catch (RuntimeException $e) {
            return ['ok' => false, 'message' => $e->getMessage(), 'line' => ''];
        }
    }

    /**
     * The known_hosts line the destination would be pinned with, or null
     * when no host key was checked and none is pinned for the saved
     * record's unchanged host and port.
     *
     * @param array{host: string, port: int, user: string, path: string} $connection
     * @param ?array<string, mixed> $record the saved record, when the values change one
     * @throws RuntimeException when the host now offers another key than the confirmed one (SCREENS-3 4d "Host key
     *                          changed"), offers none, or does not answer within KEYSCAN_TIMEOUT (4d "No answer")
     */
    private function line(array $connection, string $fingerprint, ?array $record): ?string
    {
        $destination = Destination::fromRecord($connection, $this->scratchPath());
        if ($fingerprint !== '') {
            try {
                $scanned = ($this->scan)($destination);
            } catch (HostNoAnswer $e) {
                throw new RuntimeException(sprintf(DestinationWriteTest::NO_ANSWER, $destination->host, $destination->port, self::KEYSCAN_TIMEOUT), 0, $e);
            }
            try {
                return HostKey::trustedLine($scanned, $destination, $fingerprint);
            } catch (InvalidArgumentException $e) {
                // A scan without the one key expected is an answer of the host, not a refused value.
                $message = $e->getCode() === HostKey::NO_KEY ? sprintf(self::NO_KEY_TEST, $destination->host, $destination->port) : $e->getMessage();
                throw new RuntimeException($message, 0, $e);
            } catch (RuntimeException $e) {
                throw new RuntimeException(DestinationWriteTest::HOST_KEY_CHANGED, 0, $e);
            }
        }
        if ($record !== null && $record['sftp']['host'] === $connection['host'] && $record['sftp']['port'] === $connection['port']) {
            return $this->store->pinnedLine((string) $record['id']);
        }

        return null;
    }

    /**
     * Runs the test against a temporary known_hosts file holding $line,
     * removed again whatever happens.
     *
     * @param array{host: string, port: int, user: string, path: string} $connection
     * @return array{ok: bool, message: string}
     */
    private function tryWith(array $connection, string $line): array
    {
        $path = $this->scratchPath();
        KnownHosts::write($path, $line);
        try {
            $result = ($this->test)(Destination::fromRecord($connection, $path));
        } finally {
            @unlink($path);
        }
        if (!is_bool($result['ok'] ?? null) || !is_string($result['message'] ?? null)) {
            throw new RuntimeException('the connection test gave no answer');
        }

        return ['ok' => $result['ok'], 'message' => $result['message']];
    }

    /**
     * @param array{ok: bool, message: string} $test
     * @return array{time: string, ok: bool, message: string}
     */
    private function outcome(array $test): array
    {
        return DestinationRecord::test($this->store->now(), $test['ok'], $test['message']);
    }

    private function refuseTakenName(string $name, ?string $except): void
    {
        foreach ($this->store->all() as $record) {
            if ($record['id'] !== $except && mb_strtolower($record['name'], 'UTF-8') === mb_strtolower($name, 'UTF-8')) {
                throw new InvalidArgumentException(DestinationStore::NAME_TAKEN);
            }
        }
    }

    /** A known_hosts file of its own for one test, beside the records' files. */
    private function scratchPath(): string
    {
        try {
            $suffix = bin2hex(random_bytes(8));
        } catch (Throwable $e) {
            throw new RuntimeException('no random bytes for a temporary file');
        }

        return $this->store->sshDir() . '/.known_hosts.test-' . $suffix;
    }
}
