<?php

declare(strict_types=1);

namespace Noiz\Relical;

use InvalidArgumentException;
use RuntimeException;

/**
 * Reads every settings file of one directory at once, for inventory.php
 * (design 4.6: one scandir and one small read per file): the
 * subscription files (SubscriptionSettings, named by subscription id) or
 * the domain records (DomainSettings, named by GUID). Read-only; only
 * SettingsStore writes them.
 *
 * A file that cannot be read is reported with its reason instead of being
 * left out silently: the caller must not read it as "nothing set", which
 * would put defaults in force that the administrator or client changed.
 * Lock files and other names are ignored.
 */
final class SettingsFiles
{
    private const SUBSCRIPTION_FILE = '/^([1-9][0-9]{0,9})\.json$/D';
    private const DOMAIN_FILE = '/^([0-9a-f][0-9a-f-]{7,63})\.json$/D';

    /**
     * @return array{files: array<string, array<string, mixed>>, unreadable: array<string, string>}
     *         subscription id => SubscriptionSettings::decode(); id => why it cannot be read
     * @throws RuntimeException when the directory itself cannot be read
     */
    public static function subscriptions(string $dir): array
    {
        return self::read($dir, self::SUBSCRIPTION_FILE, static fn (string $json, string $id): array => SubscriptionSettings::decode($json, $id));
    }

    /**
     * @return array{files: array<string, array<string, mixed>>, unreadable: array<string, string>}
     *         domain GUID => DomainSettings::decode(); GUID => why it cannot be read
     * @throws RuntimeException when the directory itself cannot be read
     */
    public static function domains(string $dir): array
    {
        return self::read($dir, self::DOMAIN_FILE, static fn (string $json, string $guid): array => DomainSettings::decode($json, $guid));
    }

    /**
     * @param callable(string, string): array<string, mixed> $decode
     * @return array{files: array<string, array<string, mixed>>, unreadable: array<string, string>}
     */
    private static function read(string $dir, string $pattern, callable $decode): array
    {
        $dir = rtrim($dir, '/');
        if (is_link($dir)) {
            throw new RuntimeException(sprintf('%s is a symbolic link', $dir));
        }
        if (!file_exists($dir)) {
            return ['files' => [], 'unreadable' => []];
        }
        $names = is_dir($dir) ? @scandir($dir) : false;
        if ($names === false) {
            throw new RuntimeException(sprintf('could not read the directory %s', $dir));
        }
        $files = [];
        $unreadable = [];
        foreach ($names as $name) {
            if (preg_match($pattern, $name, $m) !== 1) {
                continue;
            }
            $key = $m[1];
            $path = $dir . '/' . $name;
            if (is_link($path) || !is_file($path)) {
                $unreadable[$key] = sprintf('%s is not a regular file', $path);
                continue;
            }
            $json = @file_get_contents($path);
            if ($json === false) {
                $unreadable[$key] = sprintf('could not read %s', $path);
                continue;
            }
            try {
                $files[$key] = $decode($json, $key);
            } catch (InvalidArgumentException $e) {
                $unreadable[$key] = sprintf('%s cannot be read (%s)', $path, $e->getMessage());
            }
        }
        ksort($files, SORT_STRING);
        ksort($unreadable, SORT_STRING);

        return ['files' => $files, 'unreadable' => $unreadable];
    }
}
