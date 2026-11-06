<?php

declare(strict_types=1);

namespace Noiz\Relical\Tests;

use InvalidArgumentException;
use Noiz\Relical\ArchiveJob;
use Noiz\Relical\JobStartLog;
use Noiz\Relical\JobStore;
use Noiz\Relical\RootScripts;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class JobStoreTest extends TestCase
{
    private const ID = 'j20261106T091200Z-3fa8c2';
    private const ARCHIVE = 'a3f9c2e17b4d5a608';

    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/relical-job-store-' . bin2hex(random_bytes(4));
    }

    protected function tearDown(): void
    {
        self::remove($this->dir);
    }

    private static function remove(string $path): void
    {
        if (is_link($path) || is_file($path)) {
            unlink($path);
            return;
        }
        if (!is_dir($path)) {
            return;
        }
        foreach (scandir($path) ?: [] as $name) {
            if ($name !== '.' && $name !== '..') {
                self::remove($path . '/' . $name);
            }
        }
        rmdir($path);
    }

    /** @return array<string, mixed> */
    private static function record(string $id = self::ID): array
    {
        $job = ArchiveJob::parseArgs([$id, 'archive', 'example.test', 'admin', '--domain', 'example.test']);

        return ArchiveJob::running($job, 1793956320);
    }

    public function testRecordsAreWrittenRootOnlyAndReadBack(): void
    {
        $store = new JobStore($this->dir . '/jobs');
        $store->ensure();
        $record = self::record();

        self::assertTrue($store->create($record));
        self::assertSame(0700, fileperms($this->dir . '/jobs') & 0777);
        self::assertSame(0600, fileperms($store->recordPath(self::ID)) & 0777);
        self::assertSame($record, $store->read(self::ID));
        self::assertTrue($store->exists(self::ID));
        self::assertNull($store->read('j20261106T091200Z-000000'));
        self::assertFalse($store->exists('j20261106T091200Z-000000'));

        $record['state'] = 'done';
        $store->write($record);
        self::assertSame('done', $store->read(self::ID)['state']);
    }

    public function testAJobIdIsNeverUsedTwice(): void
    {
        $store = new JobStore($this->dir);
        $store->ensure();
        self::assertTrue($store->create(self::record()));

        $other = self::record();
        $other['kind'] = 'purge';
        self::assertFalse($store->create($other), 'create never replaces a record');
        self::assertSame('archive', $store->read(self::ID)['kind']);
    }

    public function testNamesAreValidatedBeforeAnyPathIsBuilt(): void
    {
        $store = new JobStore($this->dir);
        $paths = [
            static fn () => $store->recordPath('../../etc/passwd'),
            static fn () => $store->recordPath('20261106091200-0123456789abcdef01234567'),
            static fn () => $store->recordPath('j20261106T091200Z-3FA8C2'),
            static fn () => $store->lockPath('../x'),
            static fn () => $store->lockPath('_server'),
            static fn () => $store->lockPath('Example.test'),
        ];
        foreach ($paths as $path) {
            try {
                $path();
                self::fail('accepted');
            } catch (InvalidArgumentException $e) {
                self::assertNotSame('', $e->getMessage());
            }
        }
    }

    public function testARecordThatIsALinkOrNamesAnotherJobIsNotRead(): void
    {
        $store = new JobStore($this->dir);
        $store->ensure();
        $other = 'j20261106T091200Z-000001';
        self::assertTrue($store->create(self::record($other)));

        symlink($store->recordPath($other), $store->recordPath(self::ID));
        self::assertNull($store->read(self::ID), 'a link is never followed');
        unlink($store->recordPath(self::ID));

        copy($store->recordPath($other), $store->recordPath(self::ID));
        self::assertNull($store->read(self::ID), 'the record of another job under this name');
        self::assertCount(1, $store->records());
    }

    public function testOneJobPerSubscriptionAtATime(): void
    {
        $store = new JobStore($this->dir);
        $store->ensure();

        $lock = $store->lock('example.test');
        self::assertNotNull($lock);
        self::assertNull($store->lock('example.test'), 'a second job of the subscription');
        $other = $store->lock('other.example.test');
        self::assertNotNull($other, 'another subscription is not held up');
        self::assertTrue($store->isRunning('example.test'));

        JobStore::unlock($lock);
        JobStore::unlock($other);
        self::assertFalse($store->isRunning('example.test'));
        $again = $store->lock('example.test');
        self::assertNotNull($again);
        JobStore::unlock($again);
    }

    public function testALinkedLockIsRefused(): void
    {
        $store = new JobStore($this->dir);
        $store->ensure();
        symlink('/etc/passwd', $store->lockPath('example.test'));

        $this->expectException(RuntimeException::class);
        $store->lock('example.test');
    }

    public function testAskingWhetherAJobRunsTakesNoLock(): void
    {
        $asked = 0;
        $store = new JobStore($this->dir, static function () use (&$asked): string {
            $asked++;
            return '';
        });
        $store->ensure();
        touch($store->lockPath('example.test'));

        self::assertFalse($store->isRunning('example.test'));
        self::assertSame(1, $asked, 'answered from /proc/locks');
        self::assertFalse($store->isRunning('other.example.test'), 'no lock file: not running');
    }

    public function testPruneRemovesOnlyOldRecords(): void
    {
        $store = new JobStore($this->dir);
        $store->ensure();
        $old = 'j20261001T000000Z-000001';
        $store->create(self::record($old));
        $store->create(self::record());
        $now = 1793956320;
        touch($store->recordPath($old), $now - JobStore::MAX_AGE - 1);
        touch($store->recordPath(self::ID), $now - 60);
        touch($store->lockPath('example.test'), $now - JobStore::MAX_AGE - 1);

        self::assertSame(1, $store->prune($now));
        self::assertNull($store->read($old));
        self::assertNotNull($store->read(self::ID));
        self::assertFileExists($store->lockPath('example.test'), 'locks are not records');
    }

    /** /proc/locks with one flock on $path held by $pid. */
    private static function procLocks(string $path, int $pid, bool $waiter = false): string
    {
        $stat = (array) stat($path);
        $dev = (int) $stat['dev'];
        $major = (($dev >> 8) & 0xfff) | (($dev >> 32) & ~0xfff);
        $minor = ($dev & 0xff) | (($dev >> 12) & ~0xff);

        return sprintf("1: %sFLOCK  ADVISORY  WRITE %d %02x:%02x:%d 0 EOF\n", $waiter ? '-> ' : '', $pid, $major, $minor & 0xfffff, (int) $stat['ino']);
    }

    public function testAJobWaitsWhileAnotherProcessHoldsItsArchivesRunLock(): void
    {
        $archives = $this->dir . '/archive';
        mkdir($archives . '/' . self::ARCHIVE, 0700, true);
        $runLock = $archives . '/' . self::ARCHIVE . '/run.lock';
        touch($runLock);
        $record = self::record();
        $record['archive'] = self::ARCHIVE;
        $record['pid'] = 4242;

        $held = static fn (int $pid, bool $waiter = false): JobStore => new JobStore($archives, static fn (): string => self::procLocks($runLock, $pid, $waiter));

        self::assertTrue($held(5151)->waiting($record, $archives), 'the hourly run holds it');
        self::assertFalse($held(4242)->waiting($record, $archives), 'the job\'s own core holds it: it runs');
        self::assertFalse($held(5151, true)->waiting($record, $archives), 'a waiter holds nothing');
        self::assertFalse((new JobStore($archives, static fn (): string => ''))->waiting($record, $archives), 'nobody holds it');

        $done = $record;
        $done['state'] = 'done';
        self::assertFalse($held(5151)->waiting($done, $archives), 'only a running job waits');
        $noPid = $record;
        $noPid['pid'] = null;
        self::assertFalse($held(5151)->waiting($noPid, $archives), 'the core has not started yet');
        $noArchive = $record;
        $noArchive['archive'] = null;
        self::assertFalse($held(5151)->waiting($noArchive, $archives), 'the archive is not known');
        $badArchive = $record;
        $badArchive['archive'] = '../' . self::ARCHIVE;
        self::assertFalse($held(5151)->waiting($badArchive, $archives), 'never a path outside the archive state');
    }

    public function testWaitingSeesARealFlockOfAnotherProcess(): void
    {
        if (!is_readable('/proc/locks')) {
            self::markTestSkipped('needs Linux /proc/locks');
        }
        $archives = $this->dir . '/archive';
        mkdir($archives . '/' . self::ARCHIVE, 0700, true);
        $runLock = $archives . '/' . self::ARCHIVE . '/run.lock';
        $handle = fopen($runLock, 'c');
        self::assertIsResource($handle);
        $record = self::record();
        $record['archive'] = self::ARCHIVE;
        $store = new JobStore($archives);
        try {
            flock($handle, LOCK_EX);
            $record['pid'] = getmypid() + 1;
            self::assertTrue($store->waiting($record, $archives), 'held by this test process, not by the job');
            $record['pid'] = getmypid();
            self::assertFalse($store->waiting($record, $archives), 'held by the job itself');
        } finally {
            fclose($handle);
        }
    }

    public function testStartLogsAreFreshAndReadAsOneLine(): void
    {
        $logs = new JobStartLog($this->dir . '/job-starts');
        $path = $logs->prepare(self::ID);

        self::assertSame(0700, fileperms($this->dir . '/job-starts') & 0777);
        self::assertSame(0600, fileperms($path) & 0777);
        self::assertSame('', $logs->read(self::ID));
        file_put_contents($path, "mod_wrapper: argument refused\n\nrelical-root: script \"x\" is not allowed\x1b[31m\n");
        self::assertSame('mod_wrapper: argument refused; relical-root: script "x" is not allowed?[31m', $logs->read(self::ID));

        try {
            $logs->prepare(self::ID);
            self::fail('a start log was reused');
        } catch (RuntimeException $e) {
            self::assertStringContainsString('exists already', $e->getMessage());
        }
        self::assertSame('', $logs->read('j20261106T091200Z-000000'), 'none yet');
    }

    public function testAStartLogIsCutAndNeverFollowedThroughALink(): void
    {
        $logs = new JobStartLog($this->dir);
        $logs->ensure();
        file_put_contents($this->dir . '/secret', 'root only');
        symlink($this->dir . '/secret', $logs->path(self::ID));
        self::assertSame('', $logs->read(self::ID));
        try {
            $logs->prepare(self::ID);
            self::fail('a link was prepared');
        } catch (RuntimeException $e) {
            self::assertStringContainsString('exists already', $e->getMessage());
        }

        $long = 'j20261106T091200Z-000002';
        file_put_contents($logs->path($long), str_repeat('x', JobStartLog::MAX_BYTES * 2));
        self::assertSame(JobStartLog::MAX_BYTES, strlen($logs->read($long)));
    }

    public function testOldStartLogsArePruned(): void
    {
        $logs = new JobStartLog($this->dir);
        $now = 1793956320;
        $old = $logs->prepare('j20261001T000000Z-000001');
        $new = $logs->prepare(self::ID);
        touch($old, $now - JobStartLog::MAX_AGE - 1);

        self::assertSame(1, $logs->prune($now));
        self::assertFileDoesNotExist($old);
        self::assertFileExists($new);
    }

    public function testStartingAJobPrunesOldStartLogs(): void
    {
        $logs = new JobStartLog($this->dir);
        $old = $logs->prepare('j20261001T000000Z-000001');
        touch($old, time() - JobStartLog::MAX_AGE - 60);
        // The job's own start log exists already, so the start is refused
        // before anything is run; the prune comes first all the same.
        $current = $logs->prepare(self::ID);

        self::assertFalse(RootScripts::startJobInBackground([self::ID], $logs));
        self::assertFileDoesNotExist($old, 'a stale start log is removed when a job starts');
        self::assertFileExists($current);
    }
}
