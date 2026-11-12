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
 * the record, not its key.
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

    private DestinationStore $store;
    /** @var callable(Destination): string */
    private $scan;
    /** @var callable(Destination): array{ok: bool, message: string} */
    private $test;
    private DestinationUse $use;

    /**
     * @param callable(Destination): string                               $scan ssh-keyscan's output for the destination
     * @param callable(Destination): array{ok: bool, message: string}      $test ConnectionTest::run() for the destination
     * @param DestinationUse                                               $use  the jobs that name a destination, and their locks
     */
    public function __construct(DestinationStore $store, callable $scan, callable $test, DestinationUse $use)
    {
        $this->store = $store;
        $this->scan = $scan;
        $this->test = $test;
        $this->use = $use;
    }

    /** On a server: ssh-keyscan and ConnectionTest with the extension's key. */
    public static function fromPlesk(DestinationStore $store): self
    {
        return new self($store, [self::class, 'keyscan'], [self::class, 'connectionTest'], DestinationUse::fromPlesk());
    }

    /** ssh-keyscan's output for the destination (argv, no shell, killed after KEYSCAN_TIMEOUT). */
    public static function keyscan(Destination $destination): string
    {
        $keyscan = Installer::findTool(new LocalProbe(), Paths::SSH_KEYSCAN);
        $result = Process::capture($destination->keyscanArgv($keyscan, 10), self::KEYSCAN_TIMEOUT);
        if ($result['timed_out']) {
            throw new RuntimeException(sprintf('%s did not answer within %d seconds', $destination->knownHostsName(), self::KEYSCAN_TIMEOUT));
        }

        return $result['stdout'];
    }

    /**
     * ConnectionTest::run() with the extension's key and the destination's
     * known_hosts file, as probe.php ran it in 0.3.0.
     *
     * @return array{ok: bool, message: string}
     */
    public static function connectionTest(Destination $destination): array
    {
        $sftp = is_file($destination->knownHosts) && is_file(Paths::SSH_KEY) ? Installer::findTool(new LocalProbe(), Paths::SFTP) : '';

        return ConnectionTest::run($destination, $sftp, Paths::SSH_KEY, [Process::class, 'capture']);
    }

    /**
     * The host key the host offers now, and whether the record named by
     * `id` has exactly that key pinned.
     *
     * @param array{id: ?string, host: string, port: int} $payload DestinationRecord::scanPayload()
     * @return array{host: string, port: int, fingerprint: string, pinned: bool}
     */
    public function scan(array $payload): array
    {
        $known = $payload['id'] !== null ? $this->store->knownHostsPath($payload['id']) : $this->scratchPath();
        $destination = Destination::fromRecord(['host' => $payload['host'], 'port' => $payload['port'], 'user' => 'relical', 'path' => 'relical'], $known);
        $key = HostKey::fromKeyscan(($this->scan)($destination), $destination);
        $line = $key->knownHostsLine($destination);

        return [
            'host' => $destination->host,
            'port' => $destination->port,
            'fingerprint' => $key->fingerprint(),
            'pinned' => $payload['id'] !== null && $this->store->get($payload['id']) !== null && KnownHosts::pinned($destination, $line),
        ];
    }

    /**
     * Tests values that are not stored (the form as typed); stores nothing.
     *
     * @param array{id: ?string, connection: array{host: string, port: int, user: string, path: string}, fingerprint: string} $payload DestinationRecord::testPayload()
     * @return array{ok: bool, message: string}
     */
    public function test(array $payload): array
    {
        $record = $payload['id'] !== null ? $this->store->require($payload['id']) : null;
        try {
            $line = $this->line($payload['connection'], $payload['fingerprint'], $record);

            return $this->tryWith($payload['connection'], $line);
        } catch (RuntimeException $e) {
            return ['ok' => false, 'message' => $e->getMessage()];
        }
    }

    /**
     * Adds a destination when its test passes.
     *
     * @param array{rev: ?int, values: array{name: string, preset: string, host: string, port: int, user: string, path: string}, fingerprint: string} $payload DestinationRecord::savePayload()
     * @return array{ok: bool, message: string, record: ?array<string, mixed>}
     */
    public function add(string $actor, array $payload): array
    {
        Command::actor($actor);
        $values = $payload['values'];
        $tried = $this->tried('destination-add', $actor, null, function () use ($values, $payload): array {
            $this->refuseTakenName($values['name'], null);

            return $this->lineAndTest($values, $payload['fingerprint'], null);
        });
        if (!$tried['ok']) {
            return ['ok' => false, 'message' => $tried['message'], 'record' => null];
        }

        return ['ok' => true, 'message' => $tried['message'], 'record' => $this->store->add($actor, $values, $tried['line'], $this->outcome($tried))];
    }

    /**
     * Changes a saved destination when its test passes, refusing before
     * anything connects a change built from an older revision, a change of
     * where a destination a job names points, and any change while a run of
     * such a job holds its lock. When the change is stored, the job locks
     * stay held until release().
     *
     * @param array{rev: ?int, values: array{name: string, preset: string, host: string, port: int, user: string, path: string}, fingerprint: string} $payload DestinationRecord::savePayload()
     * @return array{ok: bool, message: string, record: ?array<string, mixed>}
     */
    public function set(string $id, string $actor, array $payload): array
    {
        Command::actor($actor);
        $values = $payload['values'];
        try {
            $tried = $this->tried('destination-set', $actor, $id, function () use ($id, $values, $payload): array {
                if ($payload['rev'] === null) {
                    throw new InvalidArgumentException('a change of a destination needs the revision it was built from');
                }
                $record = $this->store->current($id, $payload['rev']);
                $this->refuseTakenName($values['name'], $id);
                $this->use->refuseMove($record, $values);
                $this->use->hold($id);

                return $this->lineAndTest($values, $payload['fingerprint'], $record);
            });
            if (!$tried['ok']) {
                $this->use->release();

                return ['ok' => false, 'message' => $tried['message'], 'record' => null];
            }

            return ['ok' => true, 'message' => $tried['message'], 'record' => $this->store->set($id, $actor, (int) $payload['rev'], $values, $tried['line'], $this->outcome($tried))];
        } catch (Throwable $e) {
            $this->use->release();
            throw $e;
        }
    }

    /**
     * Pins the key a fresh scan of a saved destination finds, only when it
     * has the confirmed fingerprint and the connection test with it passes
     * (hostkey.php trust <fingerprint> <id>), never while a run of a job
     * that names the destination holds its lock.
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
     * Tests the saved destination with its own known_hosts file and keeps
     * the outcome as the record's last test, audited with the login acting
     * (Test connection on its page: destinations.php test-saved <id>
     * <login>).
     *
     * @return array{ok: bool, message: string}
     */
    public function testSaved(string $id, string $actor): array
    {
        Command::actor($actor);
        $result = ($this->test)($this->store->destination($id));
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
     * The line to pin and the test with it; a host that answers with
     * another key or not at all is a failed test.
     *
     * @param array{host: string, port: int, user: string, path: string} $connection
     * @param ?array<string, mixed> $record
     * @return array{ok: bool, message: string, line: string}
     */
    private function lineAndTest(array $connection, string $fingerprint, ?array $record): array
    {
        try {
            $line = $this->line($connection, $fingerprint, $record);

            return $this->tryWith($connection, $line) + ['line' => $line];
        } catch (RuntimeException $e) {
            return ['ok' => false, 'message' => $e->getMessage(), 'line' => ''];
        }
    }

    /**
     * The known_hosts line the destination would be pinned with.
     *
     * @param array{host: string, port: int, user: string, path: string} $connection
     * @param ?array<string, mixed> $record the saved record, when the values change one
     * @throws InvalidArgumentException CHECK_FIRST
     * @throws RuntimeException when the host now offers another key than the confirmed one, or does not answer
     */
    private function line(array $connection, string $fingerprint, ?array $record): string
    {
        $destination = Destination::fromRecord($connection, $this->scratchPath());
        if ($fingerprint !== '') {
            try {
                return HostKey::trustedLine(($this->scan)($destination), $destination, $fingerprint);
            } catch (InvalidArgumentException $e) {
                // A scan without the one key expected is an answer of the host, not a refused value.
                throw new RuntimeException($e->getMessage(), 0, $e);
            }
        }
        if ($record !== null && $record['sftp']['host'] === $connection['host'] && $record['sftp']['port'] === $connection['port']) {
            $pinned = $this->store->pinnedLine((string) $record['id']);
            if ($pinned !== null) {
                return $pinned;
            }
        }
        throw new InvalidArgumentException(self::CHECK_FIRST);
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
