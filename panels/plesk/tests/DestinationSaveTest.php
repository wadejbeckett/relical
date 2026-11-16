<?php

declare(strict_types=1);

namespace Noiz\Relical\Tests;

use InvalidArgumentException;
use Noiz\Relical\DestinationRecord;
use Noiz\Relical\DestinationSave;
use Noiz\Relical\DestinationStore;
use Noiz\Relical\HostNoAnswer;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * What DestinationSave does with the type of a destination, as
 * destinations.php, probe.php and hostkey.php reach it: a folder on this
 * server is tested, added and changed with its own write test and no host
 * key, a change never changes a saved record's type, and a folder record
 * has no host key to pin. Each refusal comes before anything connects and
 * leaves the record byte for byte. And a key scan that runs out of time
 * keeps its 0.3.0 words for hostkey.php.
 */
final class DestinationSaveTest extends TestCase
{
    private DestinationFakes $f;

    protected function setUp(): void
    {
        $this->f = new DestinationFakes();
        $this->f->keys = ['backup.example.test' => DestinationFakes::KEY];
    }

    protected function tearDown(): void
    {
        $this->f->remove();
    }

    /** d1, a folder on this server, stored by the store itself. */
    private function addFolder(): string
    {
        $this->f->store()->add('admin', DestinationFakes::FOLDER, '', ['time' => DestinationFakes::NOW, 'ok' => true, 'message' => 'Written and read back.'], 'folder');

        return (string) file_get_contents($this->f->dir . '/etc/destinations/d1.json');
    }

    /** @return array{type: string, rev: ?int, values: array<string, string|int>, fingerprint: string} */
    private static function folderPayload(?int $rev): array
    {
        return DestinationRecord::savePayload(
            json_encode(array_merge(['type' => 'folder'], $rev === null ? [] : ['rev' => $rev], ['name' => 'Local disk', 'path' => '/var/backups/relical']), JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES),
            $rev !== null
        );
    }

    /**
     * Test connection, Save and a saved change of a folder on this server
     * run the folder's write test on its path, never the SFTP one and no
     * host key, and store the record alone after it passed.
     */
    public function testAFolderIsTestedAddedAndChangedWithItsOwnWriteTest(): void
    {
        $test = $this->f->save()->test(DestinationRecord::testPayload('{"type":"folder","id":"","path":"/var/backups/relical"}'));
        self::assertSame($this->f->folderAnswer, $test);
        self::assertSame([], $this->f->files(), 'a test stores nothing');

        $added = $this->f->save()->add('admin', self::folderPayload(null));
        self::assertTrue($added['ok'], $added['message']);
        self::assertSame(['etc/destinations/d1.json'], $this->f->files(), 'no known_hosts file');
        self::assertSame(['time' => DestinationFakes::NOW, 'ok' => true, 'message' => $this->f->folderAnswer['message']], $added['record']['last_test']);
        self::assertSame(['path' => '/var/backups/relical'], $added['record']['folder']);

        $this->f->folderAnswer = ['ok' => true, 'message' => 'Relical created the folder /var/backups/relical2, then wrote, read back and removed a test file in it.'];
        $changed = $this->f->save()->set('d1', 'admin', DestinationRecord::savePayload('{"type":"folder","rev":1,"name":"Local disk","path":"/var/backups/relical2"}', true));
        self::assertTrue($changed['ok'], $changed['message']);
        self::assertSame(2, $changed['record']['rev']);
        self::assertSame(['path' => '/var/backups/relical2'], $changed['record']['folder']);

        self::assertSame(['/var/backups/relical', '/var/backups/relical', '/var/backups/relical2'], $this->f->folderTests);
        self::assertSame([], $this->f->tests, 'never tested as an SFTP server');
        self::assertSame(['destination-add', 'destination-set'], array_column($this->f->auditLines(), 'kind'));
    }

    public function testAFolderWhoseTestFailsIsNotStored(): void
    {
        $this->f->folderAnswer = ['ok' => false, 'message' => 'Relical could not create the folder /var/backups/relical: permission denied. Check that the disk is mounted and writable, then test again.'];

        $out = $this->f->save()->add('admin', self::folderPayload(null));

        self::assertSame(['ok' => false, 'message' => $this->f->folderAnswer['message'], 'record' => null], $out);
        self::assertSame([], $this->f->files());
        $line = $this->f->auditLines()[0];
        self::assertSame(['destination-add', 'failed: ' . $this->f->folderAnswer['message']], [$line['kind'], $line['result']]);
    }

    /** @return iterable<string, array{string}> */
    public static function sftpPayloadsOnAFolder(): iterable
    {
        yield 'an SFTP payload' => ['{"type":"sftp","rev":1,"name":"Local disk","host":"backup.example.test","port":22,"user":"relical","path":"relical","fingerprint":"' . DestinationFakes::FINGERPRINT . '"}'];
        yield 'a payload without type' => ['{"rev":1,"name":"Local disk","host":"backup.example.test","port":22,"user":"relical","path":"relical","fingerprint":"' . DestinationFakes::FINGERPRINT . '"}'];
    }

    /**
     * A saved type never changes: an SFTP payload on a folder record is
     * refused before the jobs that name it are asked (refuseMove) and
     * before a host key is looked for, so its folder block is never read
     * as an sftp one, and the store refuses it again.
     *
     * @dataProvider sftpPayloadsOnAFolder
     */
    public function testASetOfAnotherTypeIsRefusedBeforeAnythingReadsTheRecordsBlock(string $json): void
    {
        $record = $this->addFolder();
        $this->f->jobs = [ConfigWriterTest::jobRecord('d1')];

        try {
            $this->f->save()->set('d1', 'admin', DestinationRecord::savePayload($json, true));
            self::fail('a folder became an SFTP server');
        } catch (InvalidArgumentException $e) {
            self::assertSame(DestinationRecord::TYPE_FIXED, $e->getMessage(), 'not the refusal of a move, which reads the record\'s block');
        }
        self::assertSame([], $this->f->tests);
        self::assertSame($record, file_get_contents($this->f->dir . '/etc/destinations/d1.json'));
        self::assertSame(['etc/destinations/d1.json'], $this->f->files());
        $line = array_slice($this->f->auditLines(), -1)[0];
        self::assertSame(['destination-set', 'd1', 'refused: ' . DestinationRecord::TYPE_FIXED], [$line['kind'], $line['destination'], $line['result']]);
        self::assertSame('folder', $this->f->store()->require('d1')['type'], 'the list still reads');
    }

    /** @return iterable<string, array{string}> */
    public static function sftpTestsOnAFolder(): iterable
    {
        foreach (['' => 'without a fingerprint', DestinationFakes::FINGERPRINT => 'with a fingerprint'] as $fingerprint => $what) {
            yield 'an SFTP test ' . $what => ['{"type":"sftp","id":"d1","host":"backup.example.test","port":22,"user":"relical","path":"relical","fingerprint":"' . $fingerprint . '"}'];
            yield 'a test without type ' . $what => ['{"id":"d1","host":"backup.example.test","port":22,"user":"relical","path":"relical","fingerprint":"' . $fingerprint . '"}'];
        }
    }

    /**
     * Test connection of the form, with the id of a folder record and SFTP
     * values: refused like a set of another type, before the record's
     * block is read as an sftp one and before anything connects.
     *
     * @dataProvider sftpTestsOnAFolder
     */
    public function testAnSftpTestWithTheIdOfAFolderIsRefused(string $json): void
    {
        $record = $this->addFolder();
        $files = $this->f->files();

        try {
            $this->f->save()->test(DestinationRecord::testPayload($json));
            self::fail('a folder was tested as an SFTP server');
        } catch (InvalidArgumentException $e) {
            self::assertSame(DestinationRecord::TYPE_FIXED, $e->getMessage());
        }
        self::assertSame([], $this->f->tests, 'nothing was tested');
        self::assertSame($files, $this->f->files());
        self::assertSame($record, file_get_contents($this->f->dir . '/etc/destinations/d1.json'));
    }

    public function testAFolderPayloadOnAnSftpRecordIsRefused(): void
    {
        $out = $this->f->save()->add('admin', DestinationRecord::savePayload('{"name":"Backup host","host":"backup.example.test","port":22,"user":"relical","path":"relical","fingerprint":"' . DestinationFakes::FINGERPRINT . '"}', false));
        self::assertTrue($out['ok'], $out['message']);
        $record = (string) file_get_contents($this->f->dir . '/etc/destinations/d1.json');
        $tests = count($this->f->tests);

        try {
            $this->f->save()->set('d1', 'admin', self::folderPayload(1));
            self::fail('an SFTP server became a folder');
        } catch (InvalidArgumentException $e) {
            self::assertSame(DestinationRecord::TYPE_FIXED, $e->getMessage());
        }
        try {
            $this->f->save()->test(DestinationRecord::testPayload('{"type":"folder","id":"d1","path":"/var/backups/relical"}'));
            self::fail('an SFTP server was tested as a folder');
        } catch (InvalidArgumentException $e) {
            self::assertSame(DestinationRecord::TYPE_FIXED, $e->getMessage());
        }
        self::assertSame($tests, count($this->f->tests));
        self::assertSame([], $this->f->folderTests);
        self::assertSame($record, file_get_contents($this->f->dir . '/etc/destinations/d1.json'));
    }

    /** hostkey.php trust <fingerprint> <folder id>: refused with the store's words, right after the record is read. */
    public function testTrustingAHostKeyForAFolderIsRefused(): void
    {
        $record = $this->addFolder();
        $files = $this->f->files();

        try {
            $this->f->check([], $this->f->legacyKnownHosts())->hostkey(['trust', DestinationFakes::FINGERPRINT, 'd1']);
            self::fail('pinned a host key for a folder');
        } catch (InvalidArgumentException $e) {
            self::assertSame(DestinationStore::NO_HOST_KEY, $e->getMessage());
            self::assertSame('a folder on this server has no host key', $e->getMessage());
        }
        self::assertSame([], $this->f->tests);
        self::assertSame($files, $this->f->files());
        self::assertSame($record, file_get_contents($this->f->dir . '/etc/destinations/d1.json'));
        $line = array_slice($this->f->auditLines(), -1)[0];
        self::assertSame(['destination-pin', 'refused: ' . DestinationStore::NO_HOST_KEY], [$line['kind'], $line['result']]);
    }

    /** hostkey.php scan <folder id> is refused, not run as SFTP. */
    public function testAFolderIsNeverReachedAsAnSftpServer(): void
    {
        $this->addFolder();

        try {
            $this->f->check([], $this->f->legacyKnownHosts())->hostkey(['scan', 'd1']);
            self::fail('hostkey scan ran on a folder');
        } catch (InvalidArgumentException $e) {
            self::assertSame('destination d1 is a folder on this server, not an SFTP server', $e->getMessage());
        }
        self::assertSame([], $this->f->tests);
    }

    /**
     * probe.php <folder id> and Test connection on its page run the
     * folder's write test on the saved path and keep it as the last test,
     * without a new revision.
     */
    public function testASavedFolderIsTestedOnItsPathAndTheOutcomeKept(): void
    {
        $this->addFolder();
        $this->f->folderAnswer = ['ok' => false, 'message' => 'Relical could not write a test file in /var/backups/relical: read-only file system. Check that the disk is mounted and writable, then test again.'];

        self::assertSame($this->f->folderAnswer, $this->f->check([], $this->f->legacyKnownHosts())->probe(['d1']));
        self::assertFalse($this->f->store()->require('d1')['last_test']['ok']);
        $this->f->folderAnswer = ['ok' => true, 'message' => 'Relical wrote, read back and removed a test file in /var/backups/relical.'];
        self::assertSame($this->f->folderAnswer, $this->f->save()->testSaved('d1', 'admin'));

        self::assertSame(['/var/backups/relical', '/var/backups/relical'], $this->f->folderTests);
        self::assertSame([], $this->f->tests);
        $record = $this->f->store()->require('d1');
        self::assertSame(['time' => DestinationFakes::NOW, 'ok' => true, 'message' => 'Relical wrote, read back and removed a test file in /var/backups/relical.'], $record['last_test']);
        self::assertSame(1, $record['rev']);
        $lines = array_slice($this->f->auditLines(), -2);
        self::assertSame([['destination-test', 'root'], ['destination-test', 'admin']], [[$lines[0]['kind'], $lines[0]['actor']], [$lines[1]['kind'], $lines[1]['actor']]]);
    }

    /** hostkey.php keeps printing what it printed when a key scan runs out of time. */
    public function testAKeyScanThatTimesOutKeepsItsWordsForHostkey(): void
    {
        $this->f->silent = ['quiet.example.test'];
        $settings = ['sftp_host' => 'quiet.example.test', 'sftp_port' => 23, 'sftp_user' => 'u000000-sub1', 'sftp_path' => 'relical'];

        try {
            $this->f->check($settings, $this->f->legacyKnownHosts())->hostkey(['scan']);
            self::fail('a scan that timed out answered');
        } catch (HostNoAnswer $e) {
            self::assertInstanceOf(RuntimeException::class, $e, 'hostkey.php prints it as any failure');
            self::assertSame('[quiet.example.test]:23 did not answer within 15 seconds', $e->getMessage());
        }
    }
}
