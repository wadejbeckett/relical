<?php

// SPDX-License-Identifier: GPL-3.0-or-later

declare(strict_types=1);

namespace Relical\Whmcs\Tests\Unit;

use PHPUnit\Framework\TestCase;

/**
 * Plan W21 and D8: tools/release.sh builds relical-for-whmcs-VERSION.zip
 * from `git archive` of tag whmcs-vVERSION, holding exactly the two module
 * folders, LICENSE, README.md, CHANGELOG.md and the administrator's guides
 * docs/INSTALL.md and docs/BILLING.md (W22), with a .sha256 beside it,
 * and refuses an untagged version, a dirty tree and a version mismatch.
 *
 * Each test runs the real script inside a throwaway Git repository that holds
 * a copy of this repository's Relical for WHMCS files (tests, composer files
 * and all), so the package is proved against the real layout without a tag
 * ever being made in this repository.
 */
final class ReleaseScriptTest extends TestCase
{
    private const VERSION = '0.1.0';

    private const PREFIX = 'relical-for-whmcs-0.1.0/';

    private string $fixture;

    private string $out;

    protected function setUp(): void
    {
        $base = sys_get_temp_dir() . '/relical-whmcs-release-' . bin2hex(random_bytes(6));
        $this->fixture = $base . '/repo';
        $this->out = $base . '/out';
        mkdir($this->fixture, 0o700, true);

        $source = self::sourceRoot();
        $files = self::exec(['git', 'ls-files', '-z', '--cached', '--others', '--exclude-standard', '--', 'billing/whmcs', 'LICENSE'], $source);
        self::assertSame(0, $files['code'], $files['err']);
        foreach (array_filter(explode("\0", $files['out'])) as $file) {
            if (!is_file($source . '/' . $file)) {
                continue; // deleted in the working tree but still in the index
            }
            $target = $this->fixture . '/' . $file;
            if (!is_dir(dirname($target))) {
                mkdir(dirname($target), 0o700, true);
            }
            copy($source . '/' . $file, $target);
            chmod($target, fileperms($source . '/' . $file) & 0o777);
        }
        // The repository's own README, which must not be the one shipped.
        file_put_contents($this->fixture . '/README.md', "# The repository README\n");
        // A changelog whose newest entry is released, as at a real tag.
        $this->setChangelogHeading('## 0.1.0 (2026-11-06)');

        $this->git(['init', '-q', '-b', 'trunk']);
        $this->git(['add', '-A']);
        $this->git(['commit', '-q', '-m', 'Fixture']);
    }

    protected function tearDown(): void
    {
        self::exec(['rm', '-rf', dirname($this->fixture)], sys_get_temp_dir());
    }

    public function testRefusesAVersionThatHasNoTag(): void
    {
        $this->git(['tag', 'v0.1.0']); // the Plesk extension's tag form is not this module's

        $r = $this->release(self::VERSION);

        self::assertSame(2, $r['code']);
        self::assertStringContainsString('tag whmcs-v0.1.0 does not exist', $r['err']);
        self::assertNothingWritten();
    }

    public function testRefusesAMalformedVersion(): void
    {
        $this->git(['tag', 'whmcs-v0.1']);

        foreach (['0.1', 'v0.1.0', '0.1.0-rc1', '01.0.0'] as $bad) {
            $r = $this->release($bad);

            self::assertSame(2, $r['code'], $bad);
            self::assertStringContainsString('VERSION must look like 1.2.3', $r['err'], $bad);
        }
        self::assertNothingWritten();
    }

    public function testRefusesAnUncommittedChange(): void
    {
        $this->git(['tag', 'whmcs-v0.1.0']);
        file_put_contents($this->fixture . '/billing/whmcs/modules/servers/relical/relical.php', "\n", FILE_APPEND);

        $r = $this->release(self::VERSION);

        self::assertSame(2, $r['code']);
        self::assertStringContainsString('uncommitted changes', $r['err']);
        self::assertNothingWritten();
    }

    public function testRefusesAStagedChange(): void
    {
        $this->git(['tag', 'whmcs-v0.1.0']);
        file_put_contents($this->fixture . '/LICENSE', "\n", FILE_APPEND);
        $this->git(['add', 'LICENSE']);

        $r = $this->release(self::VERSION);

        self::assertSame(2, $r['code']);
        self::assertStringContainsString('uncommitted changes', $r['err']);
        self::assertNothingWritten();
    }

    public function testRefusesATagWhoseModuleVersionDiffers(): void
    {
        $this->git(['tag', 'whmcs-v0.2.0']);

        $r = $this->release('0.2.0');

        self::assertSame(2, $r['code']);
        self::assertStringContainsString('Module::VERSION at whmcs-v0.2.0 is "0.1.0", not "0.2.0"', $r['err']);
        self::assertNothingWritten();
    }

    public function testRefusesATagWhoseWhmcsJsonDiffers(): void
    {
        $path = $this->fixture . '/billing/whmcs/modules/servers/relical/whmcs.json';
        $json = (string) file_get_contents($path);
        file_put_contents($path, str_replace('"version": "0.1.0"', '"version": "0.0.9"', $json, $count));
        self::assertSame(1, $count);
        $this->commitAll('Mismatch');
        $this->git(['tag', 'whmcs-v0.1.0']);

        $r = $this->release(self::VERSION);

        self::assertSame(2, $r['code']);
        self::assertStringContainsString('whmcs.json at whmcs-v0.1.0 has version "0.0.9", not "0.1.0"', $r['err']);
        self::assertNothingWritten();
    }

    public function testRefusesAChangelogWhoseNewestEntryIsAnotherVersion(): void
    {
        $this->setChangelogHeading('## 0.0.9 (2026-11-01)');
        $this->commitAll('Old changelog');
        $this->git(['tag', 'whmcs-v0.1.0']);

        $r = $this->release(self::VERSION);

        self::assertSame(2, $r['code']);
        self::assertStringContainsString('newest entry of CHANGELOG.md at whmcs-v0.1.0 is "0.0.9", not "0.1.0"', $r['err']);
        self::assertNothingWritten();
    }

    public function testRefusesAChangelogEntryStillMarkedUnreleased(): void
    {
        $this->setChangelogHeading('## 0.1.0 (unreleased)');
        $this->commitAll('Unreleased changelog');
        $this->git(['tag', 'whmcs-v0.1.0']);

        $r = $this->release(self::VERSION);

        self::assertSame(2, $r['code']);
        self::assertStringContainsString('CHANGELOG.md at whmcs-v0.1.0 still marks 0.1.0 as unreleased', $r['err']);
        self::assertNothingWritten();
    }

    public function testPackageHoldsExactlyTheTwoModuleFoldersAndTheAdministratorDocuments(): void
    {
        $this->git(['tag', 'whmcs-v0.1.0']);

        $r = $this->release(self::VERSION);

        self::assertSame(0, $r['code'], $r['err']);
        $zip = $this->out . '/relical-for-whmcs-0.1.0.zip';
        self::assertFileExists($zip);

        $tracked = $this->git(['ls-files', '--', 'billing/whmcs/modules/servers/relical', 'billing/whmcs/modules/addons/relicalbilling']);
        $expected = [
            self::PREFIX . 'LICENSE',
            self::PREFIX . 'README.md',
            self::PREFIX . 'CHANGELOG.md',
            self::PREFIX . 'docs/INSTALL.md',
            self::PREFIX . 'docs/BILLING.md',
        ];
        foreach (array_filter(explode("\n", $tracked)) as $file) {
            $expected[] = self::PREFIX . substr($file, strlen('billing/whmcs/'));
        }
        sort($expected);

        $entries = $this->zipEntries($zip);
        self::assertSame($expected, $entries);

        foreach ([
            'modules/servers/relical/relical.php',
            'modules/servers/relical/whmcs.json',
            'modules/servers/relical/lib/autoload.php',
            'modules/servers/relical/lib/Support/Module.php',
            'modules/addons/relicalbilling/relicalbilling.php',
            'modules/addons/relicalbilling/hooks.php',
        ] as $required) {
            self::assertContains(self::PREFIX . $required, $entries);
        }
        // The developers' documents stay in the repository.
        self::assertNotContains(self::PREFIX . 'docs/TESTING.md', $entries);
        foreach ($entries as $entry) {
            self::assertDoesNotMatchRegularExpression(
                '#(^|/)(tests|vendor|tools|\.phpunit\.cache)/|(^|/)(composer\.(json|lock)|phpunit\.xml(\.dist)?|phpstan\.neon(\.dist)?|\.gitignore|\.gitattributes)$#',
                $entry
            );
        }
    }

    public function testShippedDocumentsAreTheModulesOwn(): void
    {
        $this->git(['tag', 'whmcs-v0.1.0']);

        $r = $this->release(self::VERSION);

        self::assertSame(0, $r['code'], $r['err']);
        $zip = $this->out . '/relical-for-whmcs-0.1.0.zip';
        self::assertSame(
            file_get_contents($this->fixture . '/billing/whmcs/README.md'),
            $this->unzipFile($zip, self::PREFIX . 'README.md')
        );
        self::assertSame(
            file_get_contents($this->fixture . '/billing/whmcs/CHANGELOG.md'),
            $this->unzipFile($zip, self::PREFIX . 'CHANGELOG.md')
        );
        self::assertSame(
            file_get_contents($this->fixture . '/LICENSE'),
            $this->unzipFile($zip, self::PREFIX . 'LICENSE')
        );
        foreach (['docs/INSTALL.md', 'docs/BILLING.md'] as $guide) {
            self::assertSame(
                file_get_contents($this->fixture . '/billing/whmcs/' . $guide),
                $this->unzipFile($zip, self::PREFIX . $guide)
            );
        }
    }

    public function testChecksumFileMatchesTheArchive(): void
    {
        $this->git(['tag', 'whmcs-v0.1.0']);

        $r = $this->release(self::VERSION);

        self::assertSame(0, $r['code'], $r['err']);
        $zip = $this->out . '/relical-for-whmcs-0.1.0.zip';
        self::assertSame(
            hash_file('sha256', $zip) . "  relical-for-whmcs-0.1.0.zip\n",
            file_get_contents($zip . '.sha256')
        );
    }

    public function testPackageIsBuiltFromTheTagNotFromTheTree(): void
    {
        $this->git(['tag', 'whmcs-v0.1.0']);
        $path = $this->fixture . '/billing/whmcs/modules/servers/relical/relical.php';
        $tagged = (string) file_get_contents($path);
        file_put_contents($path, $tagged . "// committed after the tag\n");
        file_put_contents($this->fixture . '/billing/whmcs/modules/servers/relical/lib/Later.php', "<?php\n");
        $this->commitAll('After the tag');
        file_put_contents($this->fixture . '/billing/whmcs/modules/addons/relicalbilling/untracked.php', "<?php\n");

        $r = $this->release(self::VERSION);

        self::assertSame(0, $r['code'], $r['err']);
        $zip = $this->out . '/relical-for-whmcs-0.1.0.zip';
        self::assertSame($tagged, $this->unzipFile($zip, self::PREFIX . 'modules/servers/relical/relical.php'));
        self::assertNotContains(self::PREFIX . 'modules/servers/relical/lib/Later.php', $this->zipEntries($zip));
        self::assertNotContains(self::PREFIX . 'modules/addons/relicalbilling/untracked.php', $this->zipEntries($zip));
    }

    public function testRebuildingGivesTheSameArchive(): void
    {
        $this->git(['tag', 'whmcs-v0.1.0']);

        $first = $this->release(self::VERSION);
        self::assertSame(0, $first['code'], $first['err']);
        $hash = hash_file('sha256', $this->out . '/relical-for-whmcs-0.1.0.zip');
        $second = $this->release(self::VERSION);

        self::assertSame(0, $second['code'], $second['err']);
        self::assertSame($hash, hash_file('sha256', $this->out . '/relical-for-whmcs-0.1.0.zip'));
    }

    public function testRebuildingUnderAnotherUmaskGivesTheSameArchive(): void
    {
        $this->git(['tag', 'whmcs-v0.1.0']);
        $zip = $this->out . '/relical-for-whmcs-0.1.0.zip';

        $open = $this->releaseUnderUmask('022', self::VERSION);
        self::assertSame(0, $open['code'], $open['err']);
        $hash = hash_file('sha256', $zip);
        $tight = $this->releaseUnderUmask('077', self::VERSION);

        self::assertSame(0, $tight['code'], $tight['err']);
        self::assertSame($hash, hash_file('sha256', $zip));
    }

    public function testFailsAndKeepsNoPackageWhenATestFileIsTrackedInsideAModule(): void
    {
        $path = $this->fixture . '/billing/whmcs/modules/servers/relical/tests/Example.php';
        mkdir(dirname($path), 0o700, true);
        file_put_contents($path, "<?php\n");
        $this->commitAll('A test inside the module');
        $this->git(['tag', 'whmcs-v0.1.0']);

        $r = $this->release(self::VERSION);

        self::assertSame(1, $r['code'], $r['err']);
        self::assertStringContainsString('archive holds development files', $r['err']);
        self::assertNoPackage();
    }

    public function testFailsAndKeepsNoPackageWhenTheArchiveLeavesOutATrackedFile(): void
    {
        file_put_contents($this->fixture . '/.gitattributes', "billing/whmcs/modules/servers/relical/whmcs.json export-ignore\n");
        $this->commitAll('Export-ignore a module file');
        $this->git(['tag', 'whmcs-v0.1.0']);

        $r = $this->release(self::VERSION);

        self::assertSame(1, $r['code'], $r['err']);
        self::assertStringContainsString('archive contents differ from the files tracked at whmcs-v0.1.0', $r['err']);
        self::assertNoPackage();
    }

    private function assertNoPackage(): void
    {
        self::assertFileDoesNotExist($this->out . '/relical-for-whmcs-0.1.0.zip');
        self::assertFileDoesNotExist($this->out . '/relical-for-whmcs-0.1.0.zip.sha256');
    }

    private function assertNothingWritten(): void
    {
        self::assertDirectoryDoesNotExist($this->out);
    }

    private function setChangelogHeading(string $heading): void
    {
        $path = $this->fixture . '/billing/whmcs/CHANGELOG.md';
        $text = (string) file_get_contents($path);
        $text = (string) preg_replace('/^## .*$/m', $heading, $text, 1, $count);
        self::assertSame(1, $count, 'CHANGELOG.md has no version entry');
        file_put_contents($path, $text);
    }

    private function commitAll(string $message): void
    {
        $this->git(['add', '-A']);
        $this->git(['commit', '-q', '-m', $message]);
    }

    /** @return array{code: int, out: string, err: string} */
    private function release(string $version): array
    {
        return self::exec(['billing/whmcs/tools/release.sh', $version, $this->out], $this->fixture);
    }

    /**
     * Runs the script with the given umask in force, as a builder whose
     * shell is set that way would.
     *
     * @return array{code: int, out: string, err: string}
     */
    private function releaseUnderUmask(string $umask, string $version): array
    {
        return self::exec(['sh', '-c', 'umask ' . $umask . ' && exec "$0" "$@"', 'billing/whmcs/tools/release.sh', $version, $this->out], $this->fixture);
    }

    /** @param list<string> $args */
    private function git(array $args): string
    {
        $r = self::exec(array_merge(['git', '-c', 'user.name=Example', '-c', 'user.email=alice@example.test', '-c', 'commit.gpgsign=false', '-c', 'tag.gpgsign=false'], $args), $this->fixture);
        self::assertSame(0, $r['code'], 'git ' . implode(' ', $args) . ': ' . $r['err']);

        return $r['out'];
    }

    /** @return list<string> */
    private function zipEntries(string $zip): array
    {
        $r = self::exec(['unzip', '-Z1', $zip], $this->fixture);
        self::assertSame(0, $r['code'], $r['err']);
        $entries = array_values(array_filter(explode("\n", $r['out'])));
        sort($entries);

        return $entries;
    }

    private function unzipFile(string $zip, string $entry): string
    {
        $r = self::exec(['unzip', '-p', $zip, $entry], $this->fixture);
        self::assertSame(0, $r['code'], $r['err']);

        return $r['out'];
    }

    private static function sourceRoot(): string
    {
        $r = self::exec(['git', 'rev-parse', '--show-toplevel'], __DIR__);
        self::assertSame(0, $r['code'], $r['err']);

        return trim($r['out']);
    }

    /**
     * Runs a command without a shell, with Git's global and system settings
     * kept out so the user's own configuration cannot change the result.
     *
     * @param list<string> $command
     * @return array{code: int, out: string, err: string}
     */
    private static function exec(array $command, string $cwd): array
    {
        $env = [
            'PATH' => (string) getenv('PATH'),
            'HOME' => sys_get_temp_dir(),
            'LC_ALL' => 'C',
            'GIT_CONFIG_NOSYSTEM' => '1',
            'GIT_CONFIG_GLOBAL' => '/dev/null',
        ];
        $proc = proc_open($command, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $cwd, $env);
        self::assertIsResource($proc);
        $out = (string) stream_get_contents($pipes[1]);
        $err = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);

        return ['code' => proc_close($proc), 'out' => $out, 'err' => $err];
    }
}
