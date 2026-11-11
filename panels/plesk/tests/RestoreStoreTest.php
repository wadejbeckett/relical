<?php

declare(strict_types=1);

namespace Noiz\Relical\Tests;

use InvalidArgumentException;
use Noiz\Relical\Paths;
use Noiz\Relical\RestoreRecord;
use Noiz\Relical\RestoreStore;
use PHPUnit\Framework\TestCase;

final class RestoreStoreTest extends TestCase
{
    private const ID = '20261029104000-0123456789abcdef01234567';

    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/relical-restore-store-' . bin2hex(random_bytes(4));
    }

    protected function tearDown(): void
    {
        foreach (glob($this->dir . '/{,.}*', GLOB_BRACE) ?: [] as $file) {
            if (is_file($file) || is_link($file)) {
                unlink($file);
            }
        }
        if (is_dir($this->dir)) {
            rmdir($this->dir);
        }
    }

    public function testRecordsAreWrittenRootOnlyAndReadBack(): void
    {
        $store = new RestoreStore($this->dir);
        $store->ensure();
        $record = RestoreRecord::running(self::ID, ['restore', '--subscription', 'example.test', '--unit', 'db', '--database', 'example_wp'], 1793275200);
        $store->write($record);

        self::assertSame(0700, fileperms($this->dir) & 0777);
        self::assertSame(0600, fileperms($store->recordPath(self::ID)) & 0777);
        self::assertSame($record, $store->read(self::ID));
        self::assertNull($store->read('20261029104000-ffffffffffffffffffffffff'));
    }

    public function testNamesAreValidatedBeforeAnyPathIsBuilt(): void
    {
        $store = new RestoreStore($this->dir);
        foreach ([static fn () => $store->recordPath('../../etc/passwd'), static fn () => $store->lockPath('../x'), static fn () => $store->lockPath('_server')] as $path) {
            try {
                $path();
                self::fail('accepted');
            } catch (InvalidArgumentException $e) {
                self::assertNotSame('', $e->getMessage());
            }
        }
    }

    public function testASymlinkedRecordIsNotRead(): void
    {
        $store = new RestoreStore($this->dir);
        $store->ensure();
        file_put_contents($this->dir . '/target', '{"id": "x"}');
        symlink($this->dir . '/target', $store->recordPath(self::ID));

        self::assertNull($store->read(self::ID));
    }

    public function testTheLockStopsASecondRestoreOfTheSameSubscription(): void
    {
        $store = new RestoreStore($this->dir);
        self::assertFalse($store->isRunning('example.test'), 'no directory yet: nothing runs');
        $store->ensure();

        $lock = $store->lock('example.test');
        self::assertNotNull($lock);
        self::assertSame(0600, fileperms($store->lockPath('example.test')) & 0777);
        self::assertNull($store->lock('example.test'));
        self::assertTrue($store->isRunning('example.test'));
        self::assertFalse($store->isRunning('other.example.test'));

        RestoreStore::unlock($lock);
        self::assertFalse($store->isRunning('example.test'));
    }

    public function testPruneRemovesOnlyOldRecords(): void
    {
        $store = new RestoreStore($this->dir);
        $store->ensure();
        $old = '20260901000000-0123456789abcdef01234567';
        $store->write(['id' => $old]);
        $store->write(['id' => self::ID]);
        $now = time();
        touch($store->recordPath($old), $now - RestoreStore::MAX_AGE - 10);

        self::assertSame(1, $store->prune($now));
        self::assertNull($store->read($old));
        self::assertNotNull($store->read(self::ID));
    }

    public function testTheServerRunsAtMostTwoRestores(): void
    {
        $store = new RestoreStore($this->dir);
        $store->ensure();

        $first = $store->slot();
        $second = $store->slot();
        self::assertNotNull($first);
        self::assertNotNull($second);
        self::assertTrue($store->serverBusy());
        // A third subscription gets its own lock but no slot.
        $third = $store->lock('third.example.test');
        self::assertNotNull($third);
        self::assertNull($store->slot());

        RestoreStore::unlock($first);
        self::assertFalse($store->serverBusy());
        $again = $store->slot();
        self::assertNotNull($again);
        foreach ([$second, $third, $again] as $lock) {
            RestoreStore::unlock($lock);
        }
    }

    public function testAskingWhetherARestoreRunsTakesNoLock(): void
    {
        $asked = 0;
        $store = new RestoreStore($this->dir, static function () use (&$asked): string {
            $asked++;
            return (string) file_get_contents('/proc/locks');
        });
        $store->ensure();
        $lock = $store->lock('example.test');
        self::assertNotNull($lock);
        RestoreStore::unlock($lock);

        self::assertFalse($store->isRunning('example.test'));
        self::assertSame(1, $asked, 'answered from /proc/locks');
        self::assertFalse($store->serverBusy(), 'no slot file yet: not busy');
    }

    public function testASecondReadOfTheSameSubscriptionIsRefused(): void
    {
        $store = new RestoreStore($this->dir);
        $store->ensure();

        $read = $store->readLock('example.test');
        self::assertNotNull($read);
        self::assertNull($store->readLock('example.test'));
        $other = $store->readLock('other.example.test');
        self::assertNotNull($other);
        self::assertNotNull($store->lock('example.test'), 'a read does not block a restore');

        RestoreStore::unlock($read);
        RestoreStore::unlock($other);
    }

    public function testTheCacheIsReusedForFiveMinutesAndOnlyForItsSubscription(): void
    {
        $store = new RestoreStore($this->dir);
        $store->ensure();
        $now = 1793275200;

        self::assertNull($store->cached('example.test', 'snapshots', $now));
        $store->cache('example.test', 'snapshots', '[{"id":"abcdef12"}]', $now);
        self::assertSame(0600, fileperms($store->cachePath('example.test', 'snapshots')) & 0777);
        self::assertSame('[{"id":"abcdef12"}]', $store->cached('example.test', 'snapshots', $now + 299));
        self::assertNull($store->cached('example.test', 'snapshots', $now + 300), 'stale');
        self::assertNull($store->cached('example.test', 'snapshots', $now - 10), 'from the future');
        self::assertNull($store->cached('example.test', 'mailboxes', $now));
        self::assertNull($store->cached('other.example.test', 'snapshots', $now));

        // An entry stored for another subscription is never returned, even under this name.
        copy($store->cachePath('example.test', 'snapshots'), $store->cachePath('other.example.test', 'snapshots'));
        self::assertNull($store->cached('other.example.test', 'snapshots', $now));
    }

    public function testOnlySnapshotsMailboxesAndLsAreCached(): void
    {
        $store = new RestoreStore($this->dir);
        foreach ([['restore', ''], ['ls', ''], ['snapshots', 'x']] as [$kind, $key]) {
            try {
                $store->cachePath('example.test', $kind, $key);
                self::fail(sprintf('%s with key "%s" was accepted', $kind, $key));
            } catch (InvalidArgumentException $e) {
                self::assertNotSame('', $e->getMessage());
            }
        }
    }

    public function testTheArchiveReadsAreCachedPerSubscriptionAndTheHeldListForTheServer(): void
    {
        $store = new RestoreStore($this->dir);
        $store->ensure();
        $now = 1793275200;

        $store->cache('example.test', 'archive-status', '{"s":1}', $now, 'example.test');
        $store->cache('example.test', 'archive-points', '{"p":4}', $now, "example.test\0" . '4');
        $store->cache(Paths::SERVER_REPO, 'archive-list', '[]', $now);
        self::assertSame('{"s":1}', $store->cached('example.test', 'archive-status', $now + 299, 'example.test'));
        self::assertNull($store->cached('example.test', 'archive-status', $now + 300, 'example.test'));
        self::assertNull($store->cached('example.test', 'archive-status', $now, 'shop.example.test'), 'per domain');
        self::assertNull($store->cached('other.example.test', 'archive-status', $now, 'example.test'), 'per subscription');
        self::assertSame('{"p":4}', $store->cached('example.test', 'archive-points', $now, "example.test\0" . '4'));
        self::assertNull($store->cached('example.test', 'archive-points', $now, "example.test\0" . '5'), 'per mailbox');
        self::assertSame('[]', $store->cached(Paths::SERVER_REPO, 'archive-list', $now));
        self::assertSame($this->dir . '/cache-_server_archive-list.cache', $store->cachePath(Paths::SERVER_REPO, 'archive-list'));

        foreach ([['example.test', 'archive-list', ''], [Paths::SERVER_REPO, 'archive-status', 'example.test'], [Paths::SERVER_REPO, 'snapshots', ''], ['example.test', 'archive-status', ''], ['example.test', 'archive-points', ''], [Paths::SERVER_REPO, 'archive-list', 'x'], ['example.test', 'usage', ''], [Paths::SERVER_REPO, 'usage', 'x']] as [$subscription, $kind, $key]) {
            try {
                $store->cachePath($subscription, $kind, $key);
                self::fail(sprintf('%s of %s with key "%s" was accepted', $kind, $subscription, $key));
            } catch (InvalidArgumentException $e) {
                self::assertNotSame('', $e->getMessage());
            }
        }
    }

    public function testClearingASubscriptionClearsItsArchiveAnswersButNotTheHeldList(): void
    {
        $store = new RestoreStore($this->dir);
        $store->ensure();
        $store->cache('example.test', 'archive-status', '{}', 1, 'example.test');
        $store->cache('example.test', 'snapshots', '[]', 1);
        $store->cache('other.example.test', 'archive-status', '{}', 1, 'other.example.test');
        $store->cache(Paths::SERVER_REPO, 'archive-list', '[]', 1);

        self::assertSame(2, $store->clearCache('example.test'));
        self::assertSame(1, $store->clearCache(Paths::SERVER_REPO));
        self::assertSame(1, $store->clearCache());
    }

    public function testArchiveReadLocksAreTheirOwnFiles(): void
    {
        $store = new RestoreStore($this->dir);
        $store->ensure();

        self::assertSame($this->dir . '/aread-example.test.lock', $store->archiveReadLockPath('example.test'));
        self::assertSame($this->dir . '/aread-_server.lock', $store->archiveReadLockPath(Paths::SERVER_REPO));
        self::assertNotSame($store->readLockPath('example.test'), $store->archiveReadLockPath('example.test'));
        $held = $store->archiveReadLock('example.test');
        self::assertNotNull($held);
        self::assertNull($store->archiveReadLock('example.test'));
        self::assertNotNull($other = $store->readLock('example.test'), 'a restore read is not held up');
        RestoreStore::unlock($other);
        RestoreStore::unlock($held);

        $this->expectException(InvalidArgumentException::class);
        $store->archiveReadLockPath('../x');
    }

    public function testLsIsCachedPerRestorePointAndFolder(): void
    {
        $store = new RestoreStore($this->dir);
        $store->ensure();
        $now = 1793275200;
        $top = 'abcdef12';
        $docs = "abcdef12\0httpdocs";

        $store->cache('example.test', 'ls', '["top"]', $now, $top);
        $store->cache('example.test', 'ls', '["docs"]', $now, $docs);

        self::assertSame('["top"]', $store->cached('example.test', 'ls', $now + 299, $top));
        self::assertSame('["docs"]', $store->cached('example.test', 'ls', $now + 299, $docs));
        self::assertNull($store->cached('example.test', 'ls', $now + 300, $top), 'stale after five minutes');
        self::assertNull($store->cached('example.test', 'ls', $now, "abcdef12\0other"));
        self::assertNull($store->cached('example.test', 'ls', $now, '99999999'));
        self::assertNull($store->cached('other.example.test', 'ls', $now, $top));

        // A file copied under another key is not returned for it.
        copy($store->cachePath('example.test', 'ls', $top), $store->cachePath('example.test', 'ls', '99999999'));
        self::assertNull($store->cached('example.test', 'ls', $now, '99999999'));
    }

    /**
     * The restore points of a job are cached per job: a job's list is never
     * served for the copies without a job (0.3.0) or for another job, and
     * the 0.3.0 list keeps its 0.3.0 file name.
     */
    public function testSnapshotsAreCachedPerJob(): void
    {
        $store = new RestoreStore($this->dir);
        $store->ensure();
        $now = 1793275200;

        $store->cache('example.test', 'snapshots', '["0.3.0"]', $now);
        $store->cache('example.test', 'snapshots', '["j1"]', $now, 'j1');

        self::assertSame($this->dir . '/cache-example.test_snapshots.cache', $store->cachePath('example.test', 'snapshots'));
        self::assertNotSame($store->cachePath('example.test', 'snapshots'), $store->cachePath('example.test', 'snapshots', 'j1'));
        self::assertNotSame($store->cachePath('example.test', 'snapshots', 'j1'), $store->cachePath('example.test', 'snapshots', 'j2'));
        self::assertSame('["0.3.0"]', $store->cached('example.test', 'snapshots', $now + 1));
        self::assertSame('["j1"]', $store->cached('example.test', 'snapshots', $now + 1, 'j1'));
        self::assertNull($store->cached('example.test', 'snapshots', $now + 1, 'j2'));
        self::assertNull($store->cached('other.example.test', 'snapshots', $now + 1, 'j1'));

        // A job's file copied under another job (or under no job) is not returned for it.
        copy($store->cachePath('example.test', 'snapshots', 'j1'), $store->cachePath('example.test', 'snapshots', 'j2'));
        self::assertNull($store->cached('example.test', 'snapshots', $now + 1, 'j2'));
        copy($store->cachePath('example.test', 'snapshots', 'j1'), $store->cachePath('example.test', 'snapshots'));
        self::assertNull($store->cached('example.test', 'snapshots', $now + 1));

        // Only a job id keys them.
        foreach (['J1', 'j1/..', "abcdef12\0httpdocs", '-j1'] as $key) {
            try {
                $store->cachePath('example.test', 'snapshots', $key);
                self::fail($key . ' was accepted');
            } catch (InvalidArgumentException $e) {
                self::assertNotSame('', $e->getMessage());
            }
        }

        // A restore of the subscription forgets every job's list too (and the copy made above).
        self::assertSame(3, $store->clearCache('example.test'));
    }

    public function testAtMostFourReadsRunOnTheServer(): void
    {
        $store = new RestoreStore($this->dir);
        $store->ensure();

        $held = [];
        for ($i = 0; $i < RestoreStore::READ_SLOTS; $i++) {
            $slot = $store->readSlot();
            self::assertNotNull($slot);
            $held[] = $slot;
        }
        self::assertSame(4, RestoreStore::READ_SLOTS);
        self::assertNull($store->readSlot());
        self::assertNotNull($restore = $store->slot(), 'reads do not take restore slots');
        RestoreStore::unlock($restore);

        RestoreStore::unlock(array_pop($held));
        $again = $store->readSlot();
        self::assertNotNull($again);
        RestoreStore::unlock($again);
        foreach ($held as $slot) {
            RestoreStore::unlock($slot);
        }
    }

    public function testClearingTheCache(): void
    {
        $store = new RestoreStore($this->dir);
        $store->ensure();
        $store->cache('example.test', 'snapshots', '[]', 1);
        $store->cache('example.test', 'mailboxes', '[]', 1);
        $store->cache('example.test', 'ls', '[]', 1, 'abcdef12');
        $store->cache('other.example.test', 'snapshots', '[]', 1);
        $store->cache('example.test.example', 'snapshots', '[]', 1);

        self::assertSame(3, $store->clearCache('example.test'));
        self::assertSame(2, $store->clearCache());
        self::assertSame([], glob($this->dir . '/*.cache'));
    }

    public function testRunAndReadLocksNeverShareAFile(): void
    {
        $store = new RestoreStore($this->dir);

        self::assertSame($this->dir . '/run-example.test.lock', $store->lockPath('example.test'));
        self::assertSame($this->dir . '/read-example.test.lock', $store->readLockPath('example.test'));
        // The old names made x.example.read's restore lock the read lock of x.example.
        self::assertNotSame($store->lockPath('x.example.read'), $store->readLockPath('x.example'));
        self::assertNotSame($store->lockPath('read-x.example'), $store->readLockPath('x.example'));
    }

    public function testRecordsAreReadForTheDailyCount(): void
    {
        $store = new RestoreStore($this->dir);
        $store->ensure();
        $args = ['restore', '--subscription', 'example.test', '--unit', 'files', '--snapshot', 'abcdef12'];
        $now = strtotime('2026-10-29T12:00:00Z');
        foreach (['20261029110000-000000000000000000000001', '20261029110100-000000000000000000000002', '20261029110200-000000000000000000000003'] as $id) {
            $store->write(RestoreRecord::running($id, $args, $now - 600));
        }
        file_put_contents($this->dir . '/20261029110300-000000000000000000000004.json', 'not json');
        symlink($this->dir . '/20261029110000-000000000000000000000001.json', $this->dir . '/20261029110400-000000000000000000000005.json');

        self::assertCount(3, $store->records(), 'malformed records and links are left out');
        self::assertSame(3, RestoreRecord::recentCustomerRestores($store->records(), 'example.test', $now));
    }

    public function testRestoredFoldersAreCountedByName(): void
    {
        mkdir($this->dir, 0700);
        $home = $this->dir . '/home';
        mkdir($home);
        mkdir($home . '/httpdocs');
        mkdir($home . '/restored-2026-10-27-11111111');
        mkdir($home . '/restored-2026-10-28-22222222');
        touch($home . '/restored-notes.txt');
        symlink('/', $home . '/restored-link');

        self::assertSame(4, RestoreStore::restoredFolders($home));
        self::assertSame(0, RestoreStore::restoredFolders($this->dir . '/none'));

        foreach (['restored-2026-10-27-11111111', 'restored-2026-10-28-22222222', 'httpdocs'] as $d) {
            rmdir($home . '/' . $d);
        }
        unlink($home . '/restored-notes.txt');
        unlink($home . '/restored-link');
        rmdir($home);
    }
}
