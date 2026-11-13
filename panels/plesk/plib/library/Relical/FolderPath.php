<?php

declare(strict_types=1);

namespace Noiz\Relical;

use InvalidArgumentException;

/**
 * The path rule of a destination of type "A folder on this server"
 * (WORKING-MODEL 4.1; SCREENS-3 4e): a full path that keeps a repository
 * out of the folders Relical keeps or cleans by itself, the websites and
 * the mailboxes, the folders the system manages, and the shared folders
 * themselves (a folder of its own inside one is fine).
 *
 * Two parts:
 * - lexical(), pure, on the typed path (DestinationRecord, ConfigWriter):
 *   absolute, not "/", the characters and parts of ConfigWriter::path(),
 *   then not equal to or under a kept or system folder (whole components;
 *   the most specific folder names the reason), and not one of the shared
 *   folders itself;
 * - check(), as root, before a record is stored (DestinationStore, under
 *   its lock) and before a folder is tested: the lexical part, then the
 *   same folders on the real path, found from realpath() of the deepest
 *   part of the path that exists with the missing rest appended, so a
 *   symbolic link cannot get round the rule.
 *
 * Every refusal is an InvalidArgumentException with the sheet's words
 * without the final full stop (the page adds it, as for every refusal of
 * DestinationRecord).
 */
final class FolderPath
{
    /** The example folder every refusal suggests. */
    public const EXAMPLE = '/var/backups/relical';

    public const EMPTY = 'Path is required: the folder on this server that will hold the backups';
    public const NOT_ABSOLUTE = 'Use a full path that starts with /, for example ' . self::EXAMPLE;
    public const TOP = 'Choose a folder, not / itself';

    /** The folders MODEL 4.1 keeps a repository out of, with why. */
    public const KEPT = [
        Paths::FILES_ROOT => 'which holds the subscriptions\' websites',
        Paths::MAIL_ROOT => 'which holds the mailboxes',
        Paths::ETC_DIR => 'where Relical keeps its settings',
        Paths::STATE_DIR => 'where Relical keeps its working files and cleans them up by itself',
        Paths::LIB_DIR => 'which is removed when Relical is uninstalled',
    ];

    /** The folders the system manages (the amendment of 13 November 2026). */
    public const SYSTEM = [
        '/etc', '/usr', '/boot', '/bin', '/sbin', '/lib', '/lib64', '/dev', '/proc', '/sys', '/run', '/tmp',
        '/var/tmp', '/var/lib/psa', '/var/lib/mysql', '/opt/psa', '/usr/local/psa',
    ];

    public const SYSTEM_WHY = 'which the system manages';

    /** Folders shared by many programs: refused as a destination themselves, a folder inside them is fine. */
    public const SHARED = ['/var', '/var/lib', '/var/backups', '/home', '/opt', '/srv', '/mnt', '/media', '/root'];

    /** @var array<string, string> folder => why */
    private array $roots;
    /** @var list<string> */
    private array $shared;
    /** @var callable(string): (string|false) */
    private $realpath;
    /** @var callable(string): bool */
    private $exists;

    /**
     * @param array<string, string>               $kept     folder => why
     * @param list<string>                         $system   folders the system manages
     * @param list<string>                         $shared   shared folders
     * @param ?callable(string): (string|false)    $realpath realpath()
     * @param ?callable(string): bool              $exists   whether a path is there (a link that points nowhere is)
     */
    public function __construct(array $kept, array $system, array $shared, ?callable $realpath = null, ?callable $exists = null)
    {
        $this->roots = $kept;
        foreach ($system as $folder) {
            $this->roots[$folder] ??= self::SYSTEM_WHY;
        }
        $this->shared = $shared;
        $this->realpath = $realpath ?? static function (string $path): string|false {
            clearstatcache(true);

            return realpath($path);
        };
        $this->exists = $exists ?? static fn (string $path): bool => file_exists($path) || is_link($path);
    }

    /** The server's folders and filesystem. */
    public static function fromPlesk(): self
    {
        return new self(self::KEPT, self::SYSTEM, self::SHARED);
    }

    /**
     * The lexical rule with the server's folders.
     *
     * @return string the path, trimmed and without a trailing "/"
     * @throws InvalidArgumentException with the refusal
     */
    public static function lexical(string $path): string
    {
        return self::fromPlesk()->typed($path);
    }

    /**
     * The whole rule, as root: the lexical part, then the folders on the
     * real path.
     *
     * @return string the path, trimmed and without a trailing "/"
     * @throws InvalidArgumentException with the refusal
     */
    public function check(string $path): string
    {
        $path = $this->typed($path);
        $real = $this->real($path);
        if ($real === $path) {
            return $path;
        }
        if ($real === '/') {
            throw new InvalidArgumentException(sprintf('%s leads to /. %s', $path, self::TOP));
        }
        $root = $this->rootOf($real);
        if ($root !== null) {
            throw new InvalidArgumentException(sprintf(
                '%s leads to %s, which is inside %s, %s. Choose a folder outside it, for example %s',
                $path,
                $real,
                $root,
                $this->roots[$root],
                self::EXAMPLE
            ));
        }
        if (in_array($real, $this->shared, true)) {
            throw new InvalidArgumentException(self::sharedRefusal($path));
        }

        return $path;
    }

    /** The lexical rule with this rule's folders. */
    private function typed(string $path): string
    {
        $path = trim($path);
        if ($path === '') {
            throw new InvalidArgumentException(self::EMPTY);
        }
        if ($path[0] !== '/') {
            throw new InvalidArgumentException(self::NOT_ABSOLUTE);
        }
        if (rtrim($path, '/') === '') {
            throw new InvalidArgumentException(self::TOP);
        }
        $path = ConfigWriter::path($path, 'Path');
        $root = $this->rootOf($path);
        if ($root !== null) {
            throw new InvalidArgumentException(sprintf(
                '%s is inside %s, %s. Choose a folder outside it, for example %s',
                $path,
                $root,
                $this->roots[$root],
                self::EXAMPLE
            ));
        }
        if (in_array($path, $this->shared, true)) {
            throw new InvalidArgumentException(self::sharedRefusal($path));
        }

        return $path;
    }

    /**
     * The real path: realpath() of the deepest part that exists, with the
     * missing rest appended.
     */
    private function real(string $path): string
    {
        $existing = $path;
        $rest = '';
        while ($existing !== '/' && !($this->exists)($existing)) {
            $slash = (int) strrpos($existing, '/');
            $rest = substr($existing, $slash) . $rest;
            $existing = $slash === 0 ? '/' : substr($existing, 0, $slash);
        }
        $resolved = ($this->realpath)($existing);
        if (!is_string($resolved) || $resolved === '' || $resolved[0] !== '/') {
            throw new InvalidArgumentException(sprintf(
                '%s leads through %s, a link to a folder that is not there. Choose another folder, for example %s',
                $path,
                $existing,
                self::EXAMPLE
            ));
        }
        $real = rtrim($resolved, '/') . $rest;

        return $real === '' ? '/' : $real;
    }

    /** The most specific kept or system folder $path is equal to or under, by whole components. */
    private function rootOf(string $path): ?string
    {
        $found = null;
        foreach (array_keys($this->roots) as $root) {
            $root = (string) $root;
            if (($path === $root || str_starts_with($path, $root . '/')) && ($found === null || strlen($root) > strlen($found))) {
                $found = $root;
            }
        }

        return $found;
    }

    private static function sharedRefusal(string $path): string
    {
        return sprintf('Choose a folder of its own inside %s, for example %s/relical', $path, $path);
    }
}
