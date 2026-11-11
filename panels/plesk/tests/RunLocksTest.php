<?php

declare(strict_types=1);

namespace Noiz\Relical\Tests;

use Noiz\Relical\Paths;
use Noiz\Relical\RunLocks;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * What running.php answers (RunLocks::read): whether a run holds
 * relical.lock, and which jobs' runs hold their locks/job-<id>.lock,
 * read from /proc/locks with real flocks in a temporary state directory.
 */
final class RunLocksTest extends TestCase
{
    private string $dir;
    /** @var list<resource> */
    private array $handles = [];

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/relical-runlocks-' . bin2hex(random_bytes(6));
        mkdir($this->dir . '/locks', 0700, true);
    }

    protected function tearDown(): void
    {
        foreach ($this->handles as $handle) {
            fclose($handle);
        }
        foreach (glob($this->dir . '/{,locks/}*', GLOB_BRACE) ?: [] as $file) {
            if (is_file($file)) {
                unlink($file);
            }
        }
        rmdir($this->dir . '/locks');
        rmdir($this->dir);
    }

    private function hold(string $path): void
    {
        $handle = fopen($path, 'c');
        self::assertIsResource($handle);
        self::assertTrue(flock($handle, LOCK_EX | LOCK_NB));
        $this->handles[] = $handle;
    }

    /** @return array{running: bool, jobs?: list<string>} */
    private function read(?callable $procLocks = null): array
    {
        return RunLocks::read($this->dir . '/relical.lock', $this->dir . '/locks', $procLocks ?? static fn (): string => (string) file_get_contents('/proc/locks'));
    }

    public function testNothingThereIsNotRunningAndReadsNoLocks(): void
    {
        $read = false;
        self::assertSame(['running' => false], $this->read(static function () use (&$read): string {
            $read = true;
            return '';
        }));
        self::assertFalse($read, '/proc/locks is not read when no lock file exists');
    }

    public function testFreeLockFilesAnswerAs030(): void
    {
        touch($this->dir . '/relical.lock');
        touch($this->dir . '/locks/job-j1.lock');
        // A mailbox lock of a restore shares the folder and is not a job.
        touch($this->dir . '/locks/mailbox-example.test.lock');

        self::assertSame('{"running":false}', json_encode($this->read()), 'a server with no run answers exactly as 0.3.0');
    }

    public function testTheRunLockAlone(): void
    {
        $this->hold($this->dir . '/relical.lock');
        touch($this->dir . '/locks/job-j1.lock');

        self::assertSame(['running' => true], $this->read());
    }

    public function testEachHeldJobLockIsNamed(): void
    {
        $this->hold($this->dir . '/relical.lock');
        $this->hold($this->dir . '/locks/job-j2.lock');
        touch($this->dir . '/locks/job-j10.lock');
        $this->hold($this->dir . '/locks/job-j1.lock');

        self::assertSame(['running' => true, 'jobs' => ['j1', 'j2']], $this->read());
    }

    public function testAJobLockWithoutTheRunLock(): void
    {
        // A job's run takes its own lock first, then relical.lock.
        $this->hold($this->dir . '/locks/job-j1.lock');

        self::assertSame(['running' => false, 'jobs' => ['j1']], $this->read());
    }

    public function testFilesThatAreNotAJobsLockAreLeftOut(): void
    {
        foreach (['job-.lock', 'job-J1.lock', 'job-x1.lock', 'job-j1.lock.tmp', 'jobj1.lock'] as $name) {
            $this->hold($this->dir . '/locks/' . $name);
        }
        symlink($this->dir . '/locks/job-x1.lock', $this->dir . '/locks/job-j3.lock');

        self::assertSame(['running' => false], $this->read());
    }

    public function testAProcLocksThatCannotBeReadIsAnError(): void
    {
        touch($this->dir . '/relical.lock');

        $this->expectException(RuntimeException::class);
        $this->read(static function (): string {
            throw new RuntimeException('could not read /proc/locks');
        });
    }

    public function testTheJobLockPathIsTheCores(): void
    {
        // core/internal/job/jobs.go JobLock: <state dir>/locks/job-<id>.lock
        self::assertSame('/var/lib/relical/locks/job-j1.lock', Paths::jobLock('j1'));
        $this->expectException(\InvalidArgumentException::class);
        Paths::jobLock('../j1');
    }
}
