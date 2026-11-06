<?php

declare(strict_types=1);

namespace Noiz\Relical\Tests;

use Noiz\Relical\PanelAudit;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * The panel audit file (design 6.5): appended only to a regular file,
 * 0600 in a 0700 directory; a symbolic link, a directory or a FIFO at its
 * path is refused without being followed or blocking.
 */
final class PanelAuditTest extends TestCase
{
    private string $dir;
    private string $path;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/relical-audit-' . bin2hex(random_bytes(6));
        mkdir($this->dir, 0700);
        $this->path = $this->dir . '/panel/audit.jsonl';
    }

    protected function tearDown(): void
    {
        $it = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($this->dir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($it as $file) {
            $file->isDir() && !$file->isLink() ? rmdir($file->getPathname()) : unlink($file->getPathname());
        }
        rmdir($this->dir);
    }

    private function audit(): PanelAudit
    {
        return new PanelAudit($this->path, static fn (): string => '2026-11-06T09:12:00Z');
    }

    /**
     * The file never grows without bound, whoever sends calls: once it
     * reaches its size it becomes audit.jsonl.1, the older ones move up,
     * and only KEEP of them are kept. No line is lost below that.
     */
    public function testAFullFileIsRotatedAndOnlyAFewAreKept(): void
    {
        $audit = new PanelAudit($this->path, static fn (): string => '2026-11-06T09:12:00Z', 200, 2);
        $lines = [];
        for ($i = 0; $i < 40; $i++) {
            $audit->append(['n' => $i, 'pad' => str_repeat('x', 40)]);
            $lines[] = $i;
        }
        clearstatcache();
        $files = array_map('basename', glob(dirname($this->path) . '/audit.jsonl*') ?: []);
        sort($files);
        self::assertSame(['audit.jsonl', 'audit.jsonl.1', 'audit.jsonl.2', 'audit.jsonl.lock'], $files);
        $kept = [];
        foreach (['.2', '.1', ''] as $suffix) {
            $file = $this->path . $suffix;
            self::assertSame(0600, fileperms($file) & 0777, $suffix);
            self::assertLessThan(200 + 100, filesize($file), 'a file passes its size by one line at most');
            foreach (array_filter(explode("\n", (string) file_get_contents($file)), 'strlen') as $line) {
                $kept[] = json_decode($line, true, 8, JSON_THROW_ON_ERROR)['n'];
            }
        }
        self::assertSame(range(39 - count($kept) + 1, 39), $kept, 'the newest lines, in order, none lost in between');
        self::assertGreaterThan(4, count($kept));
        self::assertSame(0600, fileperms($this->path . '.lock') & 0777);
    }

    public function testTheDefaultSizeBoundsTheAudit(): void
    {
        self::assertSame(32 * 1024 * 1024, PanelAudit::MAX_BYTES);
        self::assertSame(4, PanelAudit::KEEP);
    }

    public function testASymlinkAtTheLockIsRefused(): void
    {
        mkdir(dirname($this->path), 0700);
        file_put_contents($this->path, str_repeat('x', 300));
        $target = $this->dir . '/elsewhere';
        symlink($target, $this->path . '.lock');
        try {
            (new PanelAudit($this->path, null, 200, 2))->open();
            self::fail('a symlinked lock was followed');
        } catch (RuntimeException $e) {
            self::assertStringContainsString('symbolic link', $e->getMessage());
        }
        self::assertFileDoesNotExist($target);
        self::assertSame(300, filesize($this->path), 'nothing was rotated');
    }

    public function testACreatedFileIs0600InA0700Directory(): void
    {
        $this->audit()->append(['actor' => 'admin', 'result' => 'ok']);
        $this->audit()->append(['actor' => 'cust1', 'result' => 'ok']);
        clearstatcache();

        self::assertSame(0600, fileperms($this->path) & 0777);
        self::assertSame(0700, fileperms(dirname($this->path)) & 0777);
        self::assertSame(
            '{"time":"2026-11-06T09:12:00Z","actor":"admin","result":"ok"}' . "\n"
            . '{"time":"2026-11-06T09:12:00Z","actor":"cust1","result":"ok"}' . "\n",
            file_get_contents($this->path),
            'appended, never truncated'
        );
    }

    public function testAnExistingFileAndDirectoryAreTightened(): void
    {
        mkdir(dirname($this->path), 0755);
        file_put_contents($this->path, "{\"time\":\"2026-11-05T09:12:00Z\"}\n");
        chmod($this->path, 0644);

        $this->audit()->append(['actor' => 'admin']);
        clearstatcache();

        self::assertSame(0600, fileperms($this->path) & 0777);
        self::assertSame(0700, fileperms(dirname($this->path)) & 0777);
        self::assertStringStartsWith("{\"time\":\"2026-11-05T09:12:00Z\"}\n{", (string) file_get_contents($this->path));
    }

    public function testASymlinkedPathIsRefusedAndNotFollowed(): void
    {
        mkdir(dirname($this->path), 0700);
        $target = $this->dir . '/elsewhere';
        file_put_contents($target, '');
        chmod($target, 0644);
        symlink($target, $this->path);

        try {
            $this->audit()->open();
            self::fail('a symbolic link was opened');
        } catch (RuntimeException $e) {
            self::assertStringContainsString('symbolic link', $e->getMessage());
        }
        self::assertSame('', file_get_contents($target));
        self::assertSame(0644, fileperms($target) & 0777, 'the target is not touched');
    }

    public function testADanglingSymlinkIsRefusedAndNothingIsCreated(): void
    {
        mkdir(dirname($this->path), 0700);
        $target = $this->dir . '/created-through-the-link';
        symlink($target, $this->path);

        try {
            $this->audit()->open();
            self::fail('a symbolic link was opened');
        } catch (RuntimeException $e) {
            self::assertStringContainsString('symbolic link', $e->getMessage());
        }
        self::assertFileDoesNotExist($target);
    }

    public function testADirectoryAtThePathIsRefused(): void
    {
        mkdir($this->path, 0700, true);

        $this->expectException(RuntimeException::class);
        $this->audit()->open();
    }

    public function testAFIFOAtThePathIsRefusedWithoutBlocking(): void
    {
        mkdir(dirname($this->path), 0700);
        self::assertTrue(posix_mkfifo($this->path, 0600));

        // An open that blocks is interrupted after 3 seconds (the handler
        // does not restart the call), so a regression fails instead of
        // hanging the suite.
        pcntl_signal(SIGALRM, static function (): void {
        }, false);
        pcntl_alarm(3);
        $start = microtime(true);
        try {
            $this->audit()->open();
            self::fail('a FIFO was opened');
        } catch (RuntimeException $e) {
            self::assertStringContainsString('is not a file this extension can write', $e->getMessage());
        } finally {
            pcntl_alarm(0);
            pcntl_signal(SIGALRM, SIG_DFL);
        }
        self::assertLessThan(3.0, microtime(true) - $start);
    }
}
