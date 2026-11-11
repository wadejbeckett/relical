<?php

declare(strict_types=1);

namespace Noiz\Relical;

use RuntimeException;

/**
 * The known_hosts file that pins one destination's host key: the 0.3.0
 * destination's Paths::KNOWN_HOSTS, or a destination record's own
 * Paths::destinationKnownHosts(<id>). Each holds the one line of its
 * destination and is written whole (0600, atomically, RootFile), so pinning
 * one destination never touches another destination's file.
 */
final class KnownHosts
{
    /** A known_hosts file holds one line of about 100 bytes; anything far longer is not ours. */
    private const READ_LIMIT = 4096;

    /**
     * Pins the key a fresh scan finds for $destination in its own file,
     * only when it has the fingerprint the administrator confirmed
     * (HostKey::trustedLine); otherwise nothing is written.
     *
     * @return string the line written
     * @throws \InvalidArgumentException when the scan holds no single ed25519 key for the destination
     * @throws RuntimeException when the key is not the confirmed one, or the file cannot be written
     */
    public static function pin(Destination $destination, string $scanOutput, string $confirmed): string
    {
        $line = HostKey::trustedLine($scanOutput, $destination, $confirmed);
        self::write($destination->knownHosts, $line);

        return $line;
    }

    /** Writes $line as the whole file at $path (0600, in a 0700 directory). */
    public static function write(string $path, string $line): void
    {
        RootFile::ensureDir(dirname($path), 0700);
        RootFile::write($path, $line, 0600);
    }

    /**
     * The file's content, or null when there is none.
     *
     * @throws RuntimeException for a symbolic link or a file that cannot be read
     */
    public static function read(string $path): ?string
    {
        if (is_link($path)) {
            throw new RuntimeException(sprintf('%s is a symbolic link', $path));
        }
        if (!is_file($path)) {
            return null;
        }
        $content = @file_get_contents($path, false, null, 0, self::READ_LIMIT);
        if ($content === false) {
            throw new RuntimeException(sprintf('could not read %s', $path));
        }

        return $content;
    }

    /** Whether $destination's file holds exactly $line. */
    public static function pinned(Destination $destination, string $line): bool
    {
        try {
            return self::read($destination->knownHosts) === $line;
        } catch (RuntimeException $e) {
            return false;
        }
    }

    /**
     * The fingerprint of the ed25519 key in a known_hosts line, or null when
     * $content is not one such line.
     */
    public static function fingerprint(?string $content): ?string
    {
        if ($content === null || preg_match('/^\S+ ' . HostKey::TYPE . ' ([A-Za-z0-9+\/=]+)\n?$/D', $content, $m) !== 1) {
            return null;
        }
        try {
            return HostKey::fromBase64($m[1])->fingerprint();
        } catch (\InvalidArgumentException $e) {
            return null;
        }
    }
}
