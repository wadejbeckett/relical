<?php

declare(strict_types=1);

namespace Noiz\Relical\Tests;

use Noiz\Relical\Action;
use Noiz\Relical\InstallRunner;
use Noiz\Relical\Installer;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class InstallRunnerTest extends TestCase
{
    private string $dir;
    /** @var resource */
    private $out;
    /** @var resource */
    private $err;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/relical-runner-' . bin2hex(random_bytes(6));
        mkdir($this->dir, 0700);
        $this->out = tmpfile();
        $this->err = tmpfile();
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

    /** @param resource $stream */
    private static function contents($stream): string
    {
        rewind($stream);

        return (string) stream_get_contents($stream);
    }

    public function testCarriesOutEachStepAndPrintsIt(): void
    {
        file_put_contents($this->dir . '/src', 'binary');
        $lib = $this->dir . '/lib';

        (new InstallRunner($this->out, $this->err))->run([
            Action::note('installing'),
            Action::ensureDir($lib, 0755),
            Action::installBinary($this->dir . '/src', $lib . '/relical', hash('sha256', 'binary')),
            Action::writeFile($this->dir . '/unit.timer', "[Timer]\n", 0644),
            Action::run(['/bin/true']),
        ]);

        self::assertSame('binary', file_get_contents($lib . '/relical'));
        self::assertSame(0755, fileperms($lib . '/relical') & 0777);
        self::assertSame(0644, fileperms($this->dir . '/unit.timer') & 0777);
        $printed = self::contents($this->out);
        self::assertStringContainsString("Relical: installing\n", $printed);
        self::assertStringContainsString('Relical: install ' . $lib . '/relical', $printed);
        self::assertStringContainsString("Relical: run /bin/true\n", $printed);
    }

    public function testAFailedStepStopsTheRun(): void
    {
        file_put_contents($this->dir . '/src', 'tampered');

        try {
            (new InstallRunner($this->out, $this->err))->run([
                Action::installBinary($this->dir . '/src', $this->dir . '/relical', hash('sha256', 'binary')),
                Action::writeFile($this->dir . '/after', 'x', 0644),
            ]);
            self::fail('the run went on after a failed step');
        } catch (RuntimeException $e) {
            self::assertStringContainsString('checksum', $e->getMessage());
        }
        self::assertFileDoesNotExist($this->dir . '/relical');
        self::assertFileDoesNotExist($this->dir . '/after');
    }

    public function testAFailureNamesWhatWasCompletedWhatWasNotAndHowToRerun(): void
    {
        file_put_contents($this->dir . '/a.new', 'a');

        try {
            (new InstallRunner($this->out, $this->err))->run([
                Action::note('installing'),
                Action::rename($this->dir . '/a.new', $this->dir . '/a'),
                Action::rename($this->dir . '/b.new', $this->dir . '/b'),
                Action::writeFile($this->dir . '/after', 'x', 0644),
            ], 'Run post-install.php again.');
            self::fail('the run went on after a failed step');
        } catch (RuntimeException $e) {
            $message = $e->getMessage();
            self::assertStringStartsWith('rename ' . $this->dir . '/b.new to ' . $this->dir . '/b failed: could not rename', $message);
            self::assertStringContainsString('Completed: rename ' . $this->dir . '/a.new to ' . $this->dir . '/a.', $message);
            self::assertStringContainsString('Not done: rename ' . $this->dir . '/b.new to ' . $this->dir . '/b; write ' . $this->dir . '/after (0644).', $message);
            self::assertStringEndsWith('Run post-install.php again.', $message);
        }
        self::assertSame('a', file_get_contents($this->dir . '/a'));
        self::assertFileDoesNotExist($this->dir . '/after');
    }

    public function testAFailureOnTheFirstChangeSaysNothingWasChanged(): void
    {
        $this->expectExceptionMessage('Nothing was changed.');
        (new InstallRunner($this->out, $this->err))->run([Action::note('x'), Action::run(['/bin/false'])]);
    }

    public function testUninstallDeletesOnlyItsOwnLeftoversAndKeepsADirectoryWithOtherFiles(): void
    {
        $lib = $this->dir . '/lib';
        mkdir($lib);
        foreach (['.relical.new', '.restic.new', '.relical.0123456789ab.tmp', '..restic.new.abcdef012345.tmp', 'admin-notes.txt', '.relical.new.bak'] as $name) {
            file_put_contents($lib . '/' . $name, 'x');
        }

        $runner = new InstallRunner($this->out, $this->err);
        $runner->run([Action::removeDir($lib, true, Installer::OWN_LIB_FILES)]);

        self::assertSame([], $runner->warnings(), 'files Relical did not install are a note, not a failure');
        self::assertSame(['.relical.new.bak', 'admin-notes.txt'], array_values(array_diff(scandir($lib), ['.', '..'])));
        self::assertStringContainsString('note: kept ' . $lib . ' because it holds files Relical did not install: .relical.new.bak, admin-notes.txt', self::contents($this->err));
    }

    public function testUninstallRemovesTheDirectoryOnceOnlyItsOwnLeftoversWereThere(): void
    {
        $lib = $this->dir . '/lib';
        mkdir($lib);
        file_put_contents($lib . '/.restic.new', 'x');

        $runner = new InstallRunner($this->out, $this->err);
        $runner->run([Action::removeDir($lib, true, Installer::OWN_LIB_FILES)]);

        self::assertDirectoryDoesNotExist($lib);
        self::assertSame([], $runner->warnings());
    }

    public function testACommandThatExitsNonZeroFails(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('exit 1');
        (new InstallRunner($this->out, $this->err))->run([Action::run(['/bin/false'])]);
    }

    public function testAnOptionalFailureIsAWarningAndTheRunGoesOn(): void
    {
        mkdir($this->dir . '/lib');
        file_put_contents($this->dir . '/lib/leftover', 'x');
        file_put_contents($this->dir . '/unit', 'x');

        $runner = new InstallRunner($this->out, $this->err);
        $runner->run([
            Action::run(['/bin/false'], true),
            Action::removeDir($this->dir . '/lib', true),
            Action::removeFile($this->dir . '/unit', true),
            Action::removeFile($this->dir . '/not-there', true),
        ]);

        self::assertCount(2, $runner->warnings());
        self::assertDirectoryExists($this->dir . '/lib', 'a directory that is not empty is left alone');
        self::assertFileDoesNotExist($this->dir . '/unit');
        self::assertStringContainsString('warning: run /bin/false failed: exit 1', self::contents($this->err));
    }

    public function testCopyOnceCopiesTheBytesRootOnlyAndNeverReplacesACopy(): void
    {
        $from = $this->dir . '/config.json';
        $to = $this->dir . '/config.json.pre-0.3.0';
        file_put_contents($from, "{\"version\": 2}\n");
        chmod($from, 0644);

        (new InstallRunner($this->out, $this->err))->run([Action::copyOnce($from, $to, 0600)]);
        self::assertSame("{\"version\": 2}\n", file_get_contents($to));
        self::assertSame(0600, fileperms($to) & 0777);

        file_put_contents($from, "{\"version\": 2, \"archive\": {}}\n");
        (new InstallRunner($this->out, $this->err))->run([Action::copyOnce($from, $to, 0600)]);
        self::assertSame("{\"version\": 2}\n", file_get_contents($to), 'the first copy is kept');
        self::assertStringContainsString('kept the existing ' . $to, self::contents($this->out));
        self::assertSame(['config.json', 'config.json.pre-0.3.0'], array_values(array_diff(scandir($this->dir), ['.', '..'])), 'no temporary file is left');
    }

    public function testCopyOnceRefusesASymbolicLink(): void
    {
        file_put_contents($this->dir . '/elsewhere', 'secret');
        symlink($this->dir . '/elsewhere', $this->dir . '/config.json');

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('symbolic link');
        (new InstallRunner($this->out, $this->err))->run([Action::copyOnce($this->dir . '/config.json', $this->dir . '/copy', 0600)]);
    }

    public function testRestoreSettingsPutsEachValueBack(): void
    {
        $set = [];
        $runner = new InstallRunner($this->out, $this->err, 'Relical: ', static function (string $key, string $value) use (&$set): void {
            $set[$key] = $value;
        });
        $runner->run([Action::restoreSettings(['sftp_host' => 'u000000-sub1.your-storagebox.example', 'sftp_port' => '23'], '/etc/relical/panel-settings.json')]);

        self::assertSame(['sftp_host' => 'u000000-sub1.your-storagebox.example', 'sftp_port' => '23'], $set);
        self::assertStringContainsString('restore 2 settings from /etc/relical/panel-settings.json', self::contents($this->out));
        self::assertStringNotContainsString('your-storagebox', self::contents($this->out), 'the values are not printed');
    }

    public function testRestoreSettingsWithoutAStoreFails(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Nothing was changed.');
        (new InstallRunner($this->out, $this->err))->run([Action::restoreSettings(['sftp_port' => '23'], '/etc/relical/panel-settings.json')]);
    }
}
