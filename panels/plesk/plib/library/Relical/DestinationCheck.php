<?php

declare(strict_types=1);

namespace Noiz\Relical;

use RuntimeException;

/**
 * What hostkey.php and probe.php do with their arguments (checked first by
 * Command::scriptArgs()), as root.
 *
 * Without a destination id they work on the 0.3.0 destination of the saved
 * settings, pinned in Paths::KNOWN_HOSTS, exactly as 0.3.0 did: `scan`
 * reads the key the host offers, `trust <fingerprint>` pins it when it has
 * that fingerprint, and probe runs the 0.3.0 list-only test
 * (ConnectionTest); nothing else is written. With an id last they work on
 * that destination record and its own known_hosts.<id>, and no other file:
 * `trust` pins through DestinationSave::pin() (the write test with the key
 * must pass, the pin is written under the destinations lock and audited,
 * and it is refused while a run of a job that names the destination holds
 * its lock), and probe runs the write test of the record's type
 * (DestinationWriteTest) and keeps its outcome as the record's last test,
 * audited as root.
 */
final class DestinationCheck
{
    /** @var callable(): array<string, mixed> */
    private $settings;
    private DestinationStore $store;
    private DestinationSave $save;
    /** @var callable(Destination): string */
    private $scan;
    /** @var callable(Destination): array{ok: bool, message: string} */
    private $listTest;
    private string $knownHosts;

    /**
     * @param callable(): array<string, mixed>                      $settings   Settings::configInput() of the saved settings
     * @param callable(Destination): string                          $scan       ssh-keyscan's output for a destination
     * @param callable(Destination): array{ok: bool, message: string} $writeTest  the write test of an SFTP destination record (DestinationWriteTest::sftp())
     * @param callable(Destination): array{ok: bool, message: string} $listTest   the 0.3.0 list-only test of the 0.3.0 destination (DestinationSave::connectionTest())
     * @param DestinationUse                                         $use        the jobs that name a destination, and their locks
     * @param string                                                 $knownHosts the 0.3.0 destination's known_hosts file
     * @param ?callable(string): array{ok: bool, message: string}    $folderTest the write test of a folder on this server (DestinationWriteTest::folder())
     */
    public function __construct(callable $settings, DestinationStore $store, callable $scan, callable $writeTest, callable $listTest, DestinationUse $use, string $knownHosts = Paths::KNOWN_HOSTS, ?callable $folderTest = null)
    {
        $this->settings = $settings;
        $this->store = $store;
        $this->save = new DestinationSave($store, $scan, $writeTest, $use, $folderTest);
        $this->scan = $scan;
        $this->listTest = $listTest;
        $this->knownHosts = $knownHosts;
    }

    public static function fromPlesk(): self
    {
        $store = DestinationStore::fromPlesk();
        $write = DestinationWriteTest::fromPlesk($store->sshDir());

        return new self(
            static fn (): array => Settings::fromPlesk()->configInput(),
            $store,
            [DestinationSave::class, 'keyscan'],
            [$write, 'sftp'],
            [DestinationSave::class, 'connectionTest'],
            DestinationUse::fromPlesk(),
            Paths::KNOWN_HOSTS,
            [$write, 'folder']
        );
    }

    /** The 0.3.0 destination without an id, the record's with one. */
    public function destination(?string $id): Destination
    {
        return $id === null
            ? Destination::fromInput(($this->settings)(), $this->knownHosts)
            : $this->store->destination($id);
    }

    /**
     * hostkey.php: `scan [<id>]` prints {host, port, fingerprint, pinned};
     * `trust <fingerprint> [<id>]` prints {ok: true, fingerprint}.
     *
     * @param list<string> $args
     * @return array<string, mixed>
     * @throws RuntimeException when the key is not the confirmed one, or the record's test failed (nothing pinned)
     */
    public function hostkey(array $args): array
    {
        $trust = $args[0] === 'trust';
        $id = $trust ? ($args[2] ?? null) : ($args[1] ?? null);
        if ($trust && $id !== null) {
            $out = $this->save->pin($id, 'root', $args[1]);
            if (!$out['ok']) {
                throw new RuntimeException($out['message'] . '; nothing was pinned');
            }

            return ['ok' => true, 'fingerprint' => $args[1]];
        }
        $destination = $this->destination($id);
        $scan = ($this->scan)($destination);
        if ($trust) {
            // Throws, and nothing is written, unless the fresh scan has the confirmed key.
            KnownHosts::pin($destination, $scan, $args[1]);

            return ['ok' => true, 'fingerprint' => $args[1]];
        }
        $key = HostKey::fromKeyscan($scan, $destination);

        return [
            'host' => $destination->host,
            'port' => $destination->port,
            'fingerprint' => $key->fingerprint(),
            'pinned' => KnownHosts::pinned($destination, $key->knownHostsLine($destination)),
        ];
    }

    /**
     * probe.php `[<id>]`: {ok, message}. Without an id the 0.3.0 list-only
     * test of the 0.3.0 destination; with one the write test of that
     * record, its outcome kept as the record's last test, audited as root
     * (the panel's Test connection runs destinations.php test-saved with
     * its login instead).
     *
     * @param list<string> $args
     * @return array{ok: bool, message: string}
     */
    public function probe(array $args): array
    {
        $id = $args[0] ?? null;
        if ($id !== null) {
            return $this->save->testSaved($id, 'root');
        }
        $result = ($this->listTest)($this->destination(null));

        return ['ok' => $result['ok'], 'message' => $result['message']];
    }
}
