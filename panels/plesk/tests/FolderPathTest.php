<?php

declare(strict_types=1);

namespace Noiz\Relical\Tests;

use InvalidArgumentException;
use Noiz\Relical\FolderPath;
use PHPUnit\Framework\TestCase;

/**
 * The path rule of a folder on this server (WORKING-MODEL 4.1, SCREENS-3
 * 4e and the amendment of 13 November 2026): the lexical part on the
 * typed path, and the part on disk that follows links from the deepest
 * part that exists, on a temporary tree with fake roots.
 */
final class FolderPathTest extends TestCase
{
    private const EXAMPLE = 'Choose a folder outside it, for example /var/backups/relical';

    private string $tree = '';

    protected function tearDown(): void
    {
        if ($this->tree !== '') {
            self::rmTree($this->tree);
        }
    }

    /** @return iterable<string, array{string, string}> 4e's rows from "Path empty" to "Path inside a kept folder", each without its final full stop */
    public static function refusals(): iterable
    {
        yield 'empty' => ['', 'Path is required: the folder on this server that will hold the backups'];
        yield 'only spaces' => ['   ', 'Path is required: the folder on this server that will hold the backups'];
        yield 'not absolute' => ['var/backups/relical', 'Use a full path that starts with /, for example /var/backups/relical'];
        yield 'a name' => ['relical', 'Use a full path that starts with /, for example /var/backups/relical'];
        yield '/ itself' => ['/', 'Choose a folder, not / itself'];
        yield 'only slashes' => ['///', 'Choose a folder, not / itself'];
        yield 'a space' => ['/var/backups/my backups', 'Path may hold only letters, digits, "_", ".", "/" and "-"'];
        yield 'a quote' => ['/var/backups/x"y', 'Path may hold only letters, digits, "_", ".", "/" and "-"'];
        yield 'a ..' => ['/var/backups/../www', 'Path must not have an empty, "." or ".." part, or a part named _archive or _escrow'];
        yield 'an empty part' => ['/var//backups', 'Path must not have an empty, "." or ".." part, or a part named _archive or _escrow'];
        yield 'an _archive part' => ['/var/backups/_archive', 'Path must not have an empty, "." or ".." part, or a part named _archive or _escrow'];
        yield 'an _escrow part' => ['/srv/_escrow/x', 'Path must not have an empty, "." or ".." part, or a part named _archive or _escrow'];
        yield 'the sheet\'s example' => ['/var/www/vhosts/x', '/var/www/vhosts/x is inside /var/www/vhosts, which holds the subscriptions\' websites. ' . self::EXAMPLE];
        yield 'the websites root' => ['/var/www/vhosts', '/var/www/vhosts is inside /var/www/vhosts, which holds the subscriptions\' websites. ' . self::EXAMPLE];
        yield 'the websites root with a slash' => ['/var/www/vhosts/', '/var/www/vhosts is inside /var/www/vhosts, which holds the subscriptions\' websites. ' . self::EXAMPLE];
        yield 'the mailboxes' => ['/var/qmail/mailnames/example.test', '/var/qmail/mailnames/example.test is inside /var/qmail/mailnames, which holds the mailboxes. ' . self::EXAMPLE];
        yield 'the settings' => ['/etc/relical/backups', '/etc/relical/backups is inside /etc/relical, where Relical keeps its settings. ' . self::EXAMPLE];
        yield 'the working files' => ['/var/lib/relical/restore', '/var/lib/relical/restore is inside /var/lib/relical, where Relical keeps its working files and cleans them up by itself. ' . self::EXAMPLE];
        yield 'the program' => ['/usr/local/lib/relical', '/usr/local/lib/relical is inside /usr/local/lib/relical, which is removed when Relical is uninstalled. ' . self::EXAMPLE];
        yield 'a system folder' => ['/etc/backups', '/etc/backups is inside /etc, which the system manages. ' . self::EXAMPLE];
        yield 'Plesk\'s own' => ['/var/lib/psa/dumps', '/var/lib/psa/dumps is inside /var/lib/psa, which the system manages. ' . self::EXAMPLE];
        yield 'a shared folder' => ['/var/backups', 'Choose a folder of its own inside /var/backups, for example /var/backups/relical'];
        yield 'a shared folder with a slash' => ['/mnt/', 'Choose a folder of its own inside /mnt, for example /mnt/relical'];
    }

    /** @dataProvider refusals */
    public function testEachRefusalOfTheSheetWordForWord(string $path, string $message): void
    {
        try {
            FolderPath::lexical($path);
            self::fail('accepted ' . $path);
        } catch (InvalidArgumentException $e) {
            self::assertSame($message, $e->getMessage());
        }
    }

    /** @return iterable<string, array{string}> */
    public static function systemFolders(): iterable
    {
        foreach (['/etc', '/usr', '/boot', '/bin', '/sbin', '/lib', '/lib64', '/dev', '/proc', '/sys', '/run', '/tmp', '/var/tmp', '/var/lib/psa', '/var/lib/mysql', '/opt/psa', '/usr/local/psa'] as $root) {
            yield $root => [$root];
        }
    }

    /** @dataProvider systemFolders */
    public function testEverySystemFolderAndAPathInsideItAreRefused(string $root): void
    {
        foreach ([$root, $root . '/backups'] as $path) {
            try {
                FolderPath::lexical($path);
                self::fail('accepted ' . $path);
            } catch (InvalidArgumentException $e) {
                self::assertSame($path . ' is inside ' . $root . ', which the system manages. ' . self::EXAMPLE, $e->getMessage());
            }
        }
    }

    /** @return iterable<string, array{string}> */
    public static function sharedFolders(): iterable
    {
        foreach (['/var', '/var/lib', '/var/backups', '/home', '/opt', '/srv', '/mnt', '/media', '/root'] as $path) {
            yield $path => [$path];
        }
    }

    /** @dataProvider sharedFolders */
    public function testEverySharedFolderItselfIsRefused(string $path): void
    {
        try {
            FolderPath::lexical($path);
            self::fail('accepted ' . $path);
        } catch (InvalidArgumentException $e) {
            self::assertSame('Choose a folder of its own inside ' . $path . ', for example ' . $path . '/relical', $e->getMessage());
        }
    }

    public function testTheMoreSpecificKeptFolderWinsOverTheSystemFolderAroundIt(): void
    {
        foreach ([
            '/etc/relical' => '/etc/relical is inside /etc/relical, where Relical keeps its settings. ' . self::EXAMPLE,
            '/usr/local/lib/relical/bin' => '/usr/local/lib/relical/bin is inside /usr/local/lib/relical, which is removed when Relical is uninstalled. ' . self::EXAMPLE,
            '/usr/local/psa/x' => '/usr/local/psa/x is inside /usr/local/psa, which the system manages. ' . self::EXAMPLE,
        ] as $path => $message) {
            try {
                FolderPath::lexical($path);
                self::fail('accepted ' . $path);
            } catch (InvalidArgumentException $e) {
                self::assertSame($message, $e->getMessage());
            }
        }
    }

    /** Whole components only: a name that starts like a root is not inside it, and a parent of a root is allowed. */
    public function testPathsOutsideEveryFolderPass(): void
    {
        foreach ([
            '/var/backups/relical-lab', '/var/backups/relical', '/mnt/disk1/relical', '/var/www/vhostsx', '/var/www',
            '/var/qmail', '/var/lib/relicalx', '/var/lib/backup-disk', '/etc2/relical', '/home/backups', '/srv/relical',
            '/opt/backups', '/tmpx', '/backup',
        ] as $path) {
            self::assertSame($path, FolderPath::lexical($path), $path);
        }
        self::assertSame('/var/backups/relical', FolderPath::lexical(' /var/backups/relical/ '), 'trimmed, without the trailing slash');
    }

    // ----- on disk -----

    /**
     * A tree with fake roots: vhosts (kept), sysdir (a system folder),
     * shared (a shared folder) and elsewhere (none of them).
     *
     * @return array{FolderPath, string}
     */
    private function tree(): array
    {
        $base = sys_get_temp_dir() . '/relical-folderpath-' . bin2hex(random_bytes(6));
        mkdir($base . '/vhosts/site', 0700, true);
        mkdir($base . '/sysdir', 0700);
        mkdir($base . '/shared', 0700);
        mkdir($base . '/elsewhere', 0700);
        mkdir($base . '/plain', 0700);
        $this->tree = $base;
        $t = (string) realpath($base);
        $rule = new FolderPath(
            [$t . '/vhosts' => 'which holds the subscriptions\' websites'],
            [$t . '/sysdir'],
            [$t . '/shared']
        );

        return [$rule, $t];
    }

    public function testAMissingFolderUnderALinkIntoAKeptFolderIsRefusedWithItsRealPath(): void
    {
        [$rule, $t] = $this->tree();
        symlink($t . '/vhosts/site', $t . '/backups');

        try {
            $rule->check($t . '/backups/relical');
            self::fail('a link into a kept folder got round the rule');
        } catch (InvalidArgumentException $e) {
            self::assertSame(
                $t . '/backups/relical leads to ' . $t . '/vhosts/site/relical, which is inside ' . $t . '/vhosts, which holds the subscriptions\' websites. ' . self::EXAMPLE,
                $e->getMessage()
            );
        }
        // The link itself is the deepest part that exists.
        try {
            $rule->check($t . '/backups');
            self::fail('a link into a kept folder got round the rule');
        } catch (InvalidArgumentException $e) {
            self::assertSame($t . '/backups leads to ' . $t . '/vhosts/site, which is inside ' . $t . '/vhosts, which holds the subscriptions\' websites. ' . self::EXAMPLE, $e->getMessage());
        }
        self::assertFileDoesNotExist($t . '/vhosts/site/relical', 'the rule makes nothing');
    }

    public function testALinkDeeperInThePathIsFollowedToo(): void
    {
        [$rule, $t] = $this->tree();
        mkdir($t . '/plain/a', 0700);
        symlink($t . '/vhosts', $t . '/plain/a/b');

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage($t . '/plain/a/b/c/d leads to ' . $t . '/vhosts/c/d, which is inside ' . $t . '/vhosts,');
        $rule->check($t . '/plain/a/b/c/d');
    }

    public function testALinkIntoASystemOrSharedFolderIsRefused(): void
    {
        [$rule, $t] = $this->tree();
        symlink($t . '/sysdir', $t . '/s');
        symlink($t . '/shared', $t . '/m');

        try {
            $rule->check($t . '/s/relical');
            self::fail('a link into a system folder got round the rule');
        } catch (InvalidArgumentException $e) {
            self::assertSame($t . '/s/relical leads to ' . $t . '/sysdir/relical, which is inside ' . $t . '/sysdir, which the system manages. ' . self::EXAMPLE, $e->getMessage());
        }
        try {
            $rule->check($t . '/m');
            self::fail('a link to a shared folder got round the rule');
        } catch (InvalidArgumentException $e) {
            self::assertSame('Choose a folder of its own inside ' . $t . '/m, for example ' . $t . '/m/relical', $e->getMessage());
        }
        self::assertSame($t . '/m/relical', $rule->check($t . '/m/relical'), 'a folder of its own inside it passes');
    }

    public function testALinkThatPointsOutsideEveryFolderPasses(): void
    {
        [$rule, $t] = $this->tree();
        symlink($t . '/elsewhere', $t . '/out');

        self::assertSame($t . '/out/relical', $rule->check($t . '/out/relical'));
        self::assertSame($t . '/out', $rule->check($t . '/out/'));
    }

    public function testAMissingPathWhoseParentExistsPasses(): void
    {
        [$rule, $t] = $this->tree();

        self::assertSame($t . '/plain/new', $rule->check($t . '/plain/new'));
        self::assertSame($t . '/plain/new/deeper', $rule->check($t . '/plain/new/deeper'));
        self::assertSame($t . '/plain', $rule->check($t . '/plain'));
        self::assertFileDoesNotExist($t . '/plain/new');
    }

    public function testAPathTypedInsideAKeptFolderIsRefusedBeforeTheDisk(): void
    {
        [$rule, $t] = $this->tree();

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage($t . '/vhosts/site/x is inside ' . $t . '/vhosts, which holds the subscriptions\' websites. ' . self::EXAMPLE);
        $rule->check($t . '/vhosts/site/x');
    }

    public function testALinkThatPointsNowhereIsRefused(): void
    {
        [$rule, $t] = $this->tree();
        symlink($t . '/vhosts/gone', $t . '/dangling');

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage($t . '/dangling/relical leads through ' . $t . '/dangling, a link to a folder that is not there. Choose another folder, for example /var/backups/relical');
        $rule->check($t . '/dangling/relical');
    }

    public function testALinkToTheTopFolderIsRefused(): void
    {
        [$rule, $t] = $this->tree();
        symlink('/', $t . '/top');

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage($t . '/top leads to /. Choose a folder, not / itself');
        $rule->check($t . '/top');
    }

    /** The filesystem calls come from the constructor, so the store's tests can name links that are not on disk. */
    public function testTheFilesystemCallsAreTheOnesGiven(): void
    {
        $rule = new FolderPath(
            ['/var/www/vhosts' => 'which holds the subscriptions\' websites'],
            [],
            [],
            static fn (string $path): string|false => $path === '/srv/link' ? '/var/www/vhosts/example.test' : $path,
            static fn (string $path): bool => in_array($path, ['/', '/srv', '/srv/link'], true)
        );

        self::assertSame('/srv/other/relical', $rule->check('/srv/other/relical'));
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('/srv/link/relical leads to /var/www/vhosts/example.test/relical, which is inside /var/www/vhosts,');
        $rule->check('/srv/link/relical');
    }

    public function testFromPleskUsesTheServersFolders(): void
    {
        $rule = FolderPath::fromPlesk();
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('/var/www/vhosts/x is inside /var/www/vhosts, which holds the subscriptions\' websites');
        $rule->check('/var/www/vhosts/x');
    }

    private static function rmTree(string $path): void
    {
        if (is_dir($path) && !is_link($path)) {
            foreach (scandir($path) ?: [] as $entry) {
                if ($entry !== '.' && $entry !== '..') {
                    self::rmTree($path . '/' . $entry);
                }
            }
            @rmdir($path);

            return;
        }
        @unlink($path);
    }
}
