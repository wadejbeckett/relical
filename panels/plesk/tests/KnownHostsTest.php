<?php

declare(strict_types=1);

namespace Noiz\Relical\Tests;

use Noiz\Relical\ConfigWriter;
use Noiz\Relical\ConnectionTest;
use Noiz\Relical\Destination;
use Noiz\Relical\DestinationRecord;
use Noiz\Relical\KnownHosts;
use Noiz\Relical\Paths;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * Each destination pins its host key in its own known_hosts file
 * (hostkey.php trust, KnownHosts::pin): the 0.3.0 destination in
 * Paths::KNOWN_HOSTS, a destination record in known_hosts.<id>, named in
 * its sftp_args. Pinning one never rewrites another's.
 */
final class KnownHostsTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/relical-known-hosts-' . bin2hex(random_bytes(6));
        mkdir($this->dir . '/ssh', 0700, true);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->dir . '/ssh/{,.}*', GLOB_BRACE) ?: [] as $file) {
            if (is_file($file)) {
                unlink($file);
            }
        }
        @rmdir($this->dir . '/ssh');
        @rmdir($this->dir);
    }

    private function record(string $id, string $host, int $port): Destination
    {
        return Destination::fromRecord(['host' => $host, 'port' => $port, 'user' => 'relical', 'path' => 'relical'], $this->dir . '/ssh/known_hosts.' . $id);
    }

    private static function scan(Destination $d, string $key): string
    {
        return '# ' . $d->host . "\n" . $d->knownHostsName() . ' ssh-ed25519 ' . $key . "\n";
    }

    public function testPinningASecondDestinationLeavesTheFirstFileByteIdentical(): void
    {
        $legacy = Destination::fromInput(['sftp_host' => 'u000000-sub1.your-storagebox.example', 'sftp_port' => 23, 'sftp_user' => 'u000000-sub1', 'sftp_path' => 'relical']);
        self::assertSame(Paths::KNOWN_HOSTS, $legacy->knownHosts, 'the 0.3.0 destination keeps its file');
        $legacyCopy = $this->dir . '/ssh/known_hosts';
        file_put_contents($legacyCopy, self::scan($legacy, DestinationFakes::OTHER_KEY));

        $first = $this->record('d1', 'backup.example.test', 22);
        KnownHosts::pin($first, self::scan($first, DestinationFakes::KEY), DestinationFakes::FINGERPRINT);
        $firstBytes = (string) file_get_contents($first->knownHosts);
        $legacyBytes = (string) file_get_contents($legacyCopy);
        self::assertSame('backup.example.test ssh-ed25519 ' . DestinationFakes::KEY . "\n", $firstBytes);

        $second = $this->record('d2', 'other.example.test', 2222);
        $line = KnownHosts::pin($second, self::scan($second, DestinationFakes::OTHER_KEY), DestinationFakes::OTHER_FINGERPRINT);

        self::assertSame('[other.example.test]:2222 ssh-ed25519 ' . DestinationFakes::OTHER_KEY . "\n", $line);
        self::assertSame($line, file_get_contents($second->knownHosts));
        self::assertSame($firstBytes, file_get_contents($first->knownHosts));
        self::assertSame($legacyBytes, file_get_contents($legacyCopy));
        self::assertTrue(KnownHosts::pinned($first, $firstBytes));
        self::assertFalse(KnownHosts::pinned($second, $firstBytes));
        self::assertSame(0600, fileperms($second->knownHosts) & 0777);
    }

    public function testAKeyThatIsNotTheConfirmedOneWritesNothing(): void
    {
        $first = $this->record('d1', 'backup.example.test', 22);
        try {
            KnownHosts::pin($first, self::scan($first, DestinationFakes::OTHER_KEY), DestinationFakes::FINGERPRINT);
            self::fail('pinned a key that was not confirmed');
        } catch (RuntimeException $e) {
            self::assertStringContainsString('nothing was pinned', $e->getMessage());
        }
        self::assertFileDoesNotExist($first->knownHosts);
    }

    public function testTheFingerprintOfAPinnedLine(): void
    {
        self::assertSame(DestinationFakes::FINGERPRINT, KnownHosts::fingerprint('backup.example.test ssh-ed25519 ' . DestinationFakes::KEY . "\n"));
        self::assertNull(KnownHosts::fingerprint(null));
        self::assertNull(KnownHosts::fingerprint("a ssh-rsa AAAA\n"));
        self::assertNull(KnownHosts::fingerprint("a ssh-ed25519 AAAA\nb ssh-ed25519 AAAA\n"));
    }

    public function testARecordNamesItsOwnFileInItsSftpArgsAndItsProbe(): void
    {
        $record = ['id' => 'd7', 'sftp' => ['host' => 'backup.example.test', 'port' => 2222, 'user' => 'relical', 'path' => 'relical']];

        self::assertSame('/etc/relical/ssh/known_hosts.d7', Paths::destinationKnownHosts('d7'));
        self::assertSame(
            '-F /dev/null -p 2222 -i /etc/relical/ssh/id_ed25519 -o IdentitiesOnly=yes -o UserKnownHostsFile=/etc/relical/ssh/known_hosts.d7'
            . ' -o StrictHostKeyChecking=yes -o ConnectTimeout=30 -o ServerAliveInterval=30 -o ServerAliveCountMax=4 -o BatchMode=yes',
            DestinationRecord::sftpArgs($record)
        );
        // The 0.3.0 destination's options are unchanged.
        self::assertSame(str_replace(['2222', 'known_hosts.d7'], ['23', 'known_hosts'], DestinationRecord::sftpArgs($record)), ConfigWriter::sftpArgs(23));
        self::assertContains('UserKnownHostsFile=/etc/relical/ssh/known_hosts.d7', Destination::fromRecord($record['sftp'], Paths::destinationKnownHosts('d7'))->sftpProbeArgv('/usr/bin/sftp'));
    }

    public function testTheConnectionTestUsesTheDestinationsOwnFile(): void
    {
        $first = $this->record('d1', 'backup.example.test', 22);
        $key = $this->dir . '/ssh/id_ed25519';
        $calls = [];
        $capture = static function (array $argv, float $timeout, string $stdin) use (&$calls): array {
            $calls[] = $argv;

            return ['code' => 0, 'stdout' => '', 'stderr' => '', 'timed_out' => false];
        };

        self::assertSame(
            ['ok' => false, 'message' => 'No host key is pinned yet: check the connection and trust the host key first.'],
            ConnectionTest::run($first, '/usr/bin/sftp', $key, $capture)
        );
        KnownHosts::write($first->knownHosts, "x\n");
        self::assertFalse(ConnectionTest::run($first, '/usr/bin/sftp', $key, $capture)['ok'], 'no key yet');
        file_put_contents($key, 'k');
        self::assertSame(
            ['ok' => true, 'message' => 'Connected to relical@backup.example.test:relical (port 22) with the extension key and the pinned host key.'],
            ConnectionTest::run($first, '/usr/bin/sftp', $key, $capture)
        );
        self::assertContains('UserKnownHostsFile=' . $first->knownHosts, $calls[0]);

        $failed = ConnectionTest::run($first, '/usr/bin/sftp', $key, static fn (): array => ['code' => 255, 'stdout' => '', 'stderr' => "Permission denied (publickey).\nConnection closed\n", 'timed_out' => false]);
        self::assertSame(['ok' => false, 'message' => 'The connection to relical@backup.example.test:relical (port 22) failed (exit 255): Permission denied (publickey). Connection closed'], $failed);
    }
}
