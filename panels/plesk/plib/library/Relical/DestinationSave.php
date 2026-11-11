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
 */
final class DestinationSave
{
    /** The refusal of a save or test before the host key was checked. */
    public const CHECK_FIRST = 'Check the host key first: press Check host key, compare the fingerprint with the one the server shows, then save';

    private DestinationStore $store;
    /** @var callable(Destination): string */
    private $scan;
    /** @var callable(Destination): array{ok: bool, message: string} */
    private $test;

    /**
     * @param callable(Destination): string                               $scan ssh-keyscan's output for the destination
     * @param callable(Destination): array{ok: bool, message: string}      $test ConnectionTest::run() for the destination
     */
    public function __construct(DestinationStore $store, callable $scan, callable $test)
    {
        $this->store = $store;
        $this->scan = $scan;
        $this->test = $test;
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
        $this->refuseTakenName($values['name'], null);
        try {
            $line = $this->line($values, $payload['fingerprint'], null);
            $test = $this->tryWith($values, $line);
        } catch (RuntimeException $e) {
            return ['ok' => false, 'message' => $e->getMessage(), 'record' => null];
        }
        if (!$test['ok']) {
            return ['ok' => false, 'message' => $test['message'], 'record' => null];
        }

        return ['ok' => true, 'message' => $test['message'], 'record' => $this->store->add($actor, $values, $line, $this->outcome($test))];
    }

    /**
     * Changes a saved destination when its test passes, refusing a change
     * built from an older revision before anything connects.
     *
     * @param array{rev: ?int, values: array{name: string, preset: string, host: string, port: int, user: string, path: string}, fingerprint: string} $payload DestinationRecord::savePayload()
     * @return array{ok: bool, message: string, record: ?array<string, mixed>}
     */
    public function set(string $id, string $actor, array $payload): array
    {
        Command::actor($actor);
        if ($payload['rev'] === null) {
            throw new InvalidArgumentException('a change of a destination needs the revision it was built from');
        }
        $record = $this->store->current($id, $payload['rev']);
        $values = $payload['values'];
        $this->refuseTakenName($values['name'], $id);
        try {
            $line = $this->line($values, $payload['fingerprint'], $record);
            $test = $this->tryWith($values, $line);
        } catch (RuntimeException $e) {
            return ['ok' => false, 'message' => $e->getMessage(), 'record' => null];
        }
        if (!$test['ok']) {
            return ['ok' => false, 'message' => $test['message'], 'record' => null];
        }

        return ['ok' => true, 'message' => $test['message'], 'record' => $this->store->set($id, $actor, $payload['rev'], $values, $line, $this->outcome($test))];
    }

    // ----- internals -----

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
