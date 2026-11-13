<?php

declare(strict_types=1);

namespace Noiz\Relical\Tests;

use Noiz\Relical\Destination;
use Noiz\Relical\DestinationWriteTest;
use Noiz\Relical\FolderPath;
use PHPUnit\Framework\TestCase;

/**
 * The connection test of a destination record (rule 30; SCREENS-3 4d):
 * one file of its own under a name nobody has, written, read back,
 * compared and removed, and nothing else in the folder listed, changed or
 * removed. SFTP against a fake server that answers as OpenSSH's sftp does
 * in batch mode; a folder on this server in a temporary tree with its own
 * kept folders.
 */
final class DestinationWriteTestTest extends TestCase
{
    /** The test file's name when the random bytes are 0x01 ... 0x08 (the name) and then 0x01 ... (the content). */
    private const NAME = '.relical-test-0102030405060708';

    private DestinationFakes $f;
    private string $tmp;

    protected function setUp(): void
    {
        $this->f = new DestinationFakes();
        $this->tmp = $this->f->dir . '/tree';
        mkdir($this->tmp, 0700);
        mkdir($this->f->dir . '/etc/ssh', 0700, true);
        file_put_contents($this->f->dir . '/etc/ssh/id_ed25519', "key\n");
        file_put_contents($this->f->dir . '/etc/ssh/known_hosts.d1', 'backup.example.test ssh-ed25519 ' . DestinationFakes::KEY . "\n");
    }

    protected function tearDown(): void
    {
        $this->f->remove();
    }

    /** Random bytes 1, 2, 3, ... on every call, so the test file's name is NAME. */
    private static function random(): callable
    {
        return static fn (int $n): string => implode('', array_map('chr', range(1, $n)));
    }

    private function tester(?callable $write = null, ?callable $lstat = null): DestinationWriteTest
    {
        return new DestinationWriteTest(
            new FolderPath([$this->tmp . '/kept' => 'which holds the subscriptions\' websites'], [], []),
            $this->f->dir . '/etc/ssh',
            $this->f->sftpCapture(),
            static fn (): string => '/usr/bin/sftp',
            $this->f->dir . '/etc/ssh/id_ed25519',
            self::random(),
            $write,
            $lstat
        );
    }

    private function destination(string $path = 'relical', string $host = 'backup.example.test', int $port = 22): Destination
    {
        return Destination::fromRecord(['host' => $host, 'port' => $port, 'user' => 'relical', 'path' => $path], $this->f->dir . '/etc/ssh/known_hosts.d1');
    }

    /** The commands of a session, without their leading "-". */
    private function commands(int $session): array
    {
        return array_values(array_filter(explode("\n", $this->f->sessions[$session]['stdin']), 'strlen'));
    }

    /** No scratch file is left beside the known_hosts files. */
    private function assertNoScratchLeft(): void
    {
        self::assertSame(['id_ed25519', 'known_hosts.d1'], array_values(array_diff(scandir($this->f->dir . '/etc/ssh') ?: [], ['.', '..'])));
    }

    // ----- SFTP -----

    public function testTheFirstSessionChangesNothingAndNamesOnlyTheFolderAndTheTestFile(): void
    {
        $this->f->remoteDirs[] = '/home/relical/relical';
        $this->f->remoteFiles['/home/relical/relical/config'] = 'repository';

        $out = $this->tester()->sftp($this->destination());

        self::assertSame(['ok' => true, 'message' => 'Relical wrote, read back and removed a test file in relical on backup.example.test.'], $out);
        self::assertCount(2, $this->f->sessions);
        self::assertSame(['-ls "relical/' . self::NAME . '"', 'cd "relical"'], $this->commands(0));
        foreach ($this->commands(0) as $command) {
            self::assertMatchesRegularExpression('/^(-ls "relical\/\.relical-test-[0-9a-f]{16}"|cd "relical")$/', $command, 'only the test file and the folder are named');
            self::assertStringNotContainsString('*', $command);
            self::assertStringNotContainsString(' -', $command, 'no ls -a or other flag');
        }
        $argv = $this->f->sessions[0]['argv'];
        self::assertSame(['/usr/bin/sftp', '-F', '/dev/null', '-b', '-'], array_slice($argv, 0, 5));
        self::assertContains('UserKnownHostsFile=' . $this->f->dir . '/etc/ssh/known_hosts.d1', $argv);
        self::assertContains('StrictHostKeyChecking=yes', $argv);
        self::assertContains('BatchMode=yes', $argv);
        self::assertSame(20.0, $this->f->sessions[0]['timeout']);
        self::assertSame(20.0, $this->f->sessions[1]['timeout']);
        self::assertSame(['/home/relical/relical/config' => 'repository'], $this->f->remoteFiles, 'the repository is as it was and the test file is gone');
        $this->assertNoScratchLeft();
    }

    public function testTheSecondSessionWritesReadsAndRemovesOnlyTheTestFile(): void
    {
        $this->f->remoteDirs[] = '/home/relical/relical';

        $this->tester()->sftp($this->destination());

        $commands = $this->commands(1);
        self::assertCount(3, $commands);
        self::assertMatchesRegularExpression('#^-put "' . preg_quote($this->f->dir, '#') . '/etc/ssh/\.relical-test-[0-9a-f]{16}\.sent" "relical/' . preg_quote(self::NAME, '#') . '"$#', $commands[0]);
        self::assertMatchesRegularExpression('#^-get "relical/' . preg_quote(self::NAME, '#') . '" "' . preg_quote($this->f->dir, '#') . '/etc/ssh/\.relical-test-[0-9a-f]{16}\.received"$#', $commands[1]);
        self::assertSame('rm "relical/' . self::NAME . '"', $commands[2], 'the removal runs whatever the put and the get did');
    }

    public function testTheSecondSessionMakesOnlyTheMissingPartsOfTheFolder(): void
    {
        $this->f->remoteDirs[] = '/srv';
        $this->f->remoteDirs[] = '/srv/backups';

        $out = $this->tester()->sftp($this->destination('/srv/backups/relical/host1'));

        self::assertSame(['-ls "/srv/backups/relical/host1/' . self::NAME . '"', 'cd "/"', 'cd "srv"', 'cd "backups"', 'cd "relical"', 'cd "host1"'], $this->commands(0));
        self::assertSame(['mkdir "/srv/backups/relical"', 'mkdir "/srv/backups/relical/host1"'], array_slice($this->commands(1), 0, 2));
        self::assertCount(5, $this->commands(1));
        self::assertSame(['ok' => true, 'message' => 'Relical created the folder /srv/backups/relical/host1 on backup.example.test, then wrote, read back and removed a test file in it.'], $out);
        self::assertContains('/srv/backups/relical/host1', $this->f->remoteDirs);
        self::assertSame([], $this->f->remoteFiles);
    }

    public function testARelativeFolderIsMadeFromTheUsersHome(): void
    {
        $out = $this->tester()->sftp($this->destination('relical/host1'));

        self::assertSame(['mkdir "relical"', 'mkdir "relical/host1"'], array_slice($this->commands(1), 0, 2));
        self::assertTrue($out['ok']);
        self::assertContains('/home/relical/relical/host1', $this->f->remoteDirs);
    }

    public function testATestFileAlreadyThereIsLeftAndNothingIsWritten(): void
    {
        $this->f->remoteDirs[] = '/home/relical/relical';
        $this->f->remoteFiles['/home/relical/relical/' . self::NAME] = 'not ours';

        $out = $this->tester()->sftp($this->destination());

        self::assertSame(['ok' => false, 'message' => 'A file named ' . self::NAME . ' is already in relical on backup.example.test. Relical left it as it is and wrote nothing. Test again: the next test uses another name.'], $out);
        self::assertCount(1, $this->f->sessions, 'the second session never runs');
        self::assertSame('not ours', $this->f->remoteFiles['/home/relical/relical/' . self::NAME]);
        $this->assertNoScratchLeft();
    }

    public function testAFailedGetStillRemovesTheTestFile(): void
    {
        $this->f->remoteDirs[] = '/home/relical/relical';
        $this->f->sftpFails = ['get' => 'Permission denied'];

        $out = $this->tester()->sftp($this->destination());

        self::assertSame('rm "relical/' . self::NAME . '"', $this->commands(1)[2]);
        self::assertSame([], $this->f->remoteFiles, 'removed');
        self::assertSame(['ok' => false, 'message' => 'The test file read back from relical on backup.example.test differs from the one written, so this destination cannot hold backups safely. Relical removed its test file.'], $out);
        $this->assertNoScratchLeft();
    }

    public function testADifferingReadBackSaysSoAfterTheRemoval(): void
    {
        $this->f->remoteDirs[] = '/home/relical/relical';
        $this->f->sftpFails = ['corrupt' => true];

        $out = $this->tester()->sftp($this->destination());

        self::assertSame([], $this->f->remoteFiles);
        self::assertSame(['ok' => false, 'message' => 'The test file read back from relical on backup.example.test differs from the one written, so this destination cannot hold backups safely. Relical removed its test file.'], $out);
    }

    public function testAPutThatFailsPartWayStillSendsTheRemoval(): void
    {
        $this->f->remoteDirs[] = '/home/relical/relical';
        $this->f->sftpFails = ['partial' => 10, 'put' => 'No space left on device'];

        $out = $this->tester()->sftp($this->destination());

        self::assertSame('rm "relical/' . self::NAME . '"', $this->commands(1)[2]);
        self::assertSame([], $this->f->remoteFiles, 'the part written is removed');
        self::assertSame(['ok' => false, 'message' => 'Relical could not write a test file in relical on backup.example.test: no space left on device. Let the user relical write to that folder, or choose another folder, then test again.'], $out);
    }

    public function testAPutThatFailsPartWayAfterABannerGivesThePutsOwnReason(): void
    {
        $this->f->remoteDirs[] = '/home/relical/relical';
        $this->f->sftpFails = ['banner' => 'Welcome to the backup server', 'partial' => 10, 'put' => 'Disk quota exceeded'];

        $out = $this->tester()->sftp($this->destination());

        self::assertSame([], $this->f->remoteFiles, 'the part written is removed');
        self::assertSame(['ok' => false, 'message' => 'Relical could not write a test file in relical on backup.example.test: disk quota exceeded. Let the user relical write to that folder, or choose another folder, then test again.'], $out);
    }

    public function testADifferingReadBackAfterABannerIsNotCalledWriteRefused(): void
    {
        $this->f->remoteDirs[] = '/home/relical/relical';
        $this->f->sftpFails = ['banner' => 'Welcome to the backup server', 'corrupt' => true];

        $out = $this->tester()->sftp($this->destination());

        self::assertSame([], $this->f->remoteFiles);
        self::assertSame(['ok' => false, 'message' => 'The test file read back from relical on backup.example.test differs from the one written, so this destination cannot hold backups safely. Relical removed its test file.'], $out);
    }

    public function testAPartWrittenThatCannotBeRemovedIsNotCalledWriteRefused(): void
    {
        $this->f->remoteDirs[] = '/home/relical/relical';
        $this->f->sftpFails = ['partial' => 10, 'put' => 'No space left on device', 'rm' => 'Permission denied'];

        $out = $this->tester()->sftp($this->destination());

        self::assertSame(['ok' => false, 'message' => 'Relical wrote and read back a test file in relical on backup.example.test, but could not remove it: permission denied. Remove the file ' . self::NAME . ' on the backup server, then test again.'], $out);
    }

    /** @return iterable<string, array{array<string, mixed>, string}> */
    public static function failures(): iterable
    {
        yield 'key refused' => [
            ['connect' => [255, "relical@backup.example.test: Permission denied (publickey).\r\nConnection closed\n"]],
            'The backup server refused this server\'s key. Add the key above to .ssh/authorized_keys of the user relical, then test again.',
        ];
        yield 'host key changed' => [
            ['connect' => [255, "@@@@@@@@@@@@@@@@@@@@@@@@@@@@@@@@@@@@@@@@@@@@@@@@@@@@@@@@@@@\nHost key verification failed.\nConnection closed\n"]],
            'The backup server offered another host key than the one checked. Press Check host key and compare the new key with the one the backup server shows, then test again.',
        ];
        yield 'no answer, first session' => [
            ['timeout' => [1, 0]],
            'No answer from backup.example.test on port 22 within 20 seconds. Check the host name and the port, and that the backup server lets this server in, then test again.',
        ];
        yield 'folder not made' => [
            ['mkdir' => 'Permission denied'],
            'Relical could not create the folder relical/host1 on backup.example.test: permission denied. Create it on the backup server, or choose a folder the user relical may write to, then test again.',
        ];
        yield 'write refused' => [
            ['put' => 'Permission denied'],
            'Relical could not write a test file in relical/host1 on backup.example.test: permission denied. Let the user relical write to that folder, or choose another folder, then test again.',
        ];
        yield 'write refused, after a banner' => [
            ['banner' => 'Welcome to the backup server', 'put' => 'Permission denied'],
            'Relical could not write a test file in relical/host1 on backup.example.test: permission denied. Let the user relical write to that folder, or choose another folder, then test again.',
        ];
        yield 'write refused in other words, after a banner' => [
            ['banner' => 'Welcome to the backup server', 'putLine' => 'open "%s": Read-only file system'],
            'Relical could not write a test file in relical/host1 on backup.example.test: read-only file system. Let the user relical write to that folder, or choose another folder, then test again.',
        ];
        yield 'not removed' => [
            ['rm' => 'Permission denied'],
            'Relical wrote and read back a test file in relical/host1 on backup.example.test, but could not remove it: permission denied. Remove the file ' . self::NAME . ' on the backup server, then test again.',
        ];
        yield 'no answer after the put started' => [
            ['timeout' => [2, 1]],
            'Relical wrote and read back a test file in relical/host1 on backup.example.test, but could not remove it: no answer within 20 seconds. Remove the file ' . self::NAME . ' on the backup server, then test again.',
        ];
        yield 'connection lost after the put started' => [
            ['drop' => [2, 1]],
            'Relical wrote and read back a test file in relical/host1 on backup.example.test, but could not remove it: connection closed. Remove the file ' . self::NAME . ' on the backup server, then test again.',
        ];
        yield 'connection lost after the put started, after a banner' => [
            ['banner' => 'Welcome to the backup server', 'drop' => [2, 1]],
            'Relical wrote and read back a test file in relical/host1 on backup.example.test, but could not remove it: connection closed. Remove the file ' . self::NAME . ' on the backup server, then test again.',
        ];
        yield 'other failure' => [
            ['connect' => [255, "ssh: connect to host backup.example.test port 22: Connection refused\nConnection closed.\n"]],
            'The connection to relical@backup.example.test:relical/host1 (port 22) failed (exit 255): ssh: connect to host backup.example.test port 22: Connection refused Connection closed. Check the values above, then test again.',
        ];
    }

    /**
     * Each failure of SCREENS-3 4d, letter for letter.
     *
     * @dataProvider failures
     * @param array<string, mixed> $fails
     */
    public function testEachFailureSaysWhatHappenedInTheSheetsWords(array $fails, string $message): void
    {
        $this->f->remoteDirs[] = '/home/relical/relical';
        if (!isset($fails['mkdir'])) {
            $this->f->remoteDirs[] = '/home/relical/relical/host1';
        }
        $this->f->sftpFails = $fails;

        self::assertSame(['ok' => false, 'message' => $message], $this->tester()->sftp($this->destination('relical/host1')));
        $this->assertNoScratchLeft();
    }

    public function testWithoutAPinnedKeyTheHostKeyIsNotChecked(): void
    {
        unlink($this->f->dir . '/etc/ssh/known_hosts.d1');

        self::assertSame(
            ['ok' => false, 'message' => 'The host key is not checked yet. Press Check host key, compare the key with the one the backup server shows, then test again.'],
            $this->tester()->sftp($this->destination())
        );
        self::assertSame([], $this->f->sessions);
    }

    // ----- a folder on this server -----

    /**
     * Every file under $dir with its sha256, mode, size and times, and every
     * folder with its mode (a folder's own times change when a file is
     * made in it), sorted.
     *
     * @return list<string>
     */
    private static function snapshot(string $dir, bool $top = true): array
    {
        $out = [];
        foreach (array_diff(scandir($dir) ?: [], ['.', '..']) as $entry) {
            $path = $dir . '/' . $entry;
            clearstatcache(true, $path);
            $stat = lstat($path);
            if (is_link($path)) {
                $out[] = sprintf('%s link %s', $path, readlink($path));
            } elseif (is_dir($path)) {
                $out[] = sprintf('%s dir %o %d', $path, $stat['mode'], $stat['mtime']);
                $out = array_merge($out, self::snapshot($path, false));
            } else {
                $out[] = sprintf('%s file %o %d %d %d %s', $path, $stat['mode'], $stat['size'], $stat['mtime'], $stat['ctime'], hash_file('sha256', $path));
            }
        }
        sort($out);

        return $out;
    }

    public function testTenTestsLeaveTheFilesAndARepositoryInTheFolderByteForByte(): void
    {
        $folder = $this->tmp . '/backups';
        foreach (['', '/keys', '/data', '/data/0a', '/locks', '/snapshots'] as $sub) {
            mkdir($folder . $sub, 0700);
        }
        file_put_contents($folder . '/config', random_bytes(200));
        file_put_contents($folder . '/keys/9f1c', random_bytes(300));
        file_put_contents($folder . '/data/0a/0a11', random_bytes(4000));
        file_put_contents($folder . '/locks/77aa', random_bytes(100));
        file_put_contents($folder . '/notes.txt', "kept\n");
        symlink($folder . '/config', $folder . '/config.link');
        $before = self::snapshot($folder);
        $tester = new DestinationWriteTest(new FolderPath([$this->tmp . '/kept' => 'why'], [], []), $this->f->dir . '/etc/ssh', $this->f->sftpCapture(), static fn (): string => '/usr/bin/sftp', $this->f->dir . '/etc/ssh/id_ed25519');

        for ($i = 0; $i < 10; $i++) {
            self::assertSame(['ok' => true, 'message' => 'Relical wrote, read back and removed a test file in ' . $folder . '.'], $tester->folder($folder));
        }

        self::assertSame($before, self::snapshot($folder));
        $this->assertNoScratchLeft();
    }

    public function testAFileOrALinkNamedLikeTheTestFileIsLeftAndNothingIsWritten(): void
    {
        $folder = $this->tmp . '/backups';
        mkdir($folder, 0700);
        foreach (['file' => fn (string $p) => file_put_contents($p, 'not ours'), 'link' => fn (string $p) => symlink($this->tmp . '/elsewhere', $p)] as $what => $make) {
            $make($folder . '/' . self::NAME);
            $before = self::snapshot($folder);

            self::assertSame(
                ['ok' => false, 'message' => 'A file named ' . self::NAME . ' is already in ' . $folder . '. Relical left it as it is and wrote nothing. Test again: the next test uses another name.'],
                $this->tester()->folder($folder),
                $what
            );
            self::assertSame($before, self::snapshot($folder), $what);
            self::assertFileDoesNotExist($this->tmp . '/elsewhere', 'nothing written through the link');
            unlink($folder . '/' . self::NAME);
        }
    }

    public function testAPathInsideAKeptFolderIsRefusedBeforeAnythingIsMade(): void
    {
        mkdir($this->tmp . '/kept', 0700);
        symlink($this->tmp . '/kept', $this->tmp . '/link');

        self::assertSame(
            ['ok' => false, 'message' => $this->tmp . '/kept/new/x is inside ' . $this->tmp . '/kept, which holds the subscriptions\' websites. Choose a folder outside it, for example /var/backups/relical.'],
            $this->tester()->folder($this->tmp . '/kept/new/x')
        );
        self::assertSame(
            ['ok' => false, 'message' => $this->tmp . '/link/new leads to ' . $this->tmp . '/kept/new, which is inside ' . $this->tmp . '/kept, which holds the subscriptions\' websites. Choose a folder outside it, for example /var/backups/relical.'],
            $this->tester()->folder($this->tmp . '/link/new')
        );
        self::assertSame([], array_values(array_diff(scandir($this->tmp . '/kept') ?: [], ['.', '..'])), 'nothing made');
    }

    public function testAMissingFolderIsMade0700PartByPartAndTheResultSaysSo(): void
    {
        $out = $this->tester()->folder($this->tmp . '/disk/relical/host1');

        self::assertSame(['ok' => true, 'message' => 'Relical created the folder ' . $this->tmp . '/disk/relical/host1, then wrote, read back and removed a test file in it.'], $out);
        foreach (['/disk', '/disk/relical', '/disk/relical/host1'] as $part) {
            clearstatcache(true, $this->tmp . $part);
            self::assertSame('700', sprintf('%o', fileperms($this->tmp . $part) & 0777), $part);
        }
        self::assertSame([], array_values(array_diff(scandir($this->tmp . '/disk/relical/host1') ?: [], ['.', '..'])), 'the test file is gone');
        self::assertSame(['ok' => true, 'message' => 'Relical wrote, read back and removed a test file in ' . $this->tmp . '/disk/relical/host1.'], $this->tester()->folder($this->tmp . '/disk/relical/host1'));
    }

    public function testAFolderThatCannotBeMadeOrWrittenSaysSo(): void
    {
        file_put_contents($this->tmp . '/plain', 'a file');
        self::assertSame(
            ['ok' => false, 'message' => 'Relical could not create the folder ' . $this->tmp . '/plain/relical: not a directory. Check that the disk is mounted and writable, then test again.'],
            $this->tester()->folder($this->tmp . '/plain/relical')
        );
    }

    /** @return iterable<string, array{string}> */
    public static function otherFiles(): iterable
    {
        yield 'another inode' => ['ino'];
        yield 'another device' => ['dev'];
        yield 'not a plain file' => ['mode'];
    }

    /**
     * The file opened is not the one at the path (a rename or a link in
     * between): it is left as it is, nothing is written and nothing unlinked.
     *
     * @dataProvider otherFiles
     */
    public function testAnOpenedFileThatIsNotThePathIsLeftAndNothingIsUnlinked(string $differs): void
    {
        $folder = $this->tmp . '/backups';
        mkdir($folder, 0700);
        $lstat = static function (string $path) use ($differs): array|false {
            $stat = @lstat($path);
            if ($stat === false) {
                return false;
            }
            $stat[$differs] = $differs === 'mode' ? 0120777 : $stat[$differs] + 1;

            return $stat;
        };
        $writes = 0;
        $write = static function ($handle, string $content) use (&$writes): int|false {
            $writes++;

            return fwrite($handle, $content);
        };

        $out = $this->tester($write, $lstat)->folder($folder);

        self::assertSame(['ok' => false, 'message' => 'A file named ' . self::NAME . ' is already in ' . $folder . '. Relical left it as it is and wrote nothing. Test again: the next test uses another name.'], $out);
        self::assertSame(0, $writes, 'nothing written');
        self::assertSame([self::NAME], array_values(array_diff(scandir($folder) ?: [], ['.', '..'])), 'nothing unlinked');
        self::assertSame('', file_get_contents($folder . '/' . self::NAME));
    }

    public function testAFailedWriteLeavesNoTestFile(): void
    {
        $folder = $this->tmp . '/backups';
        mkdir($folder, 0700);

        $out = $this->tester(static fn ($handle, string $content): int|false => false)->folder($folder);

        self::assertFalse($out['ok']);
        self::assertStringStartsWith('Relical could not write a test file in ' . $folder . ': ', $out['message']);
        self::assertStringEndsWith('. Check that the disk is mounted and writable, then test again.', $out['message']);
        self::assertSame([], array_values(array_diff(scandir($folder) ?: [], ['.', '..'])), 'no test file left');
    }
}
