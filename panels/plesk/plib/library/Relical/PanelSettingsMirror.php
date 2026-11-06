<?php

declare(strict_types=1);

namespace Noiz\Relical;

use JsonException;
use RuntimeException;

/**
 * The copy of the extension's pm_Settings kept in
 * /etc/relical/panel-settings.json (0600, root), which survives an
 * uninstall: Plesk drops pm_Settings with the extension, so a reinstall
 * puts them back from here (Installer::savedSettings()), and a rollback
 * runbook reads the values from it.
 *
 * The document is {"version": 1, "settings": {"<key>": "<value>", ...}}
 * with the keys of Settings::ALL_KEYS in that order. Only the extension reads
 * it; the core never does.
 */
final class PanelSettingsMirror
{
    public const VERSION = 1;

    /** pm_Settings values are capped at 5,000 characters. */
    private const MAX_VALUE = 5000;

    private const KEY = '/^[a-z][a-z0-9_]{0,63}$/D';

    /**
     * The settings Plesk holds now, for every key of Settings::ALL_KEYS that is
     * set.
     *
     * @param callable(string): ?string $get reads one setting, null when it is not set
     * @return array<string, string>
     */
    public static function stored(callable $get): array
    {
        $out = [];
        foreach (Settings::ALL_KEYS as $key) {
            $value = $get($key);
            if ($value !== null) {
                $out[$key] = (string) $value;
            }
        }

        return $out;
    }

    /**
     * @param array<string, string> $values setting => value; keys that are not settings are left out
     */
    public static function encode(array $values): string
    {
        $settings = [];
        foreach (Settings::ALL_KEYS as $key) {
            if (array_key_exists($key, $values)) {
                $settings[$key] = (string) $values[$key];
            }
        }

        return json_encode(
            ['version' => self::VERSION, 'settings' => $settings === [] ? new \stdClass() : $settings],
            JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR
        ) . "\n";
    }

    /**
     * The settings the mirror holds, in Settings::ALL_KEYS order. A key this
     * version does not know (written by a later one) is left out.
     *
     * @return array<string, string>
     * @throws RuntimeException when the document is not a mirror this version can trust
     */
    public static function decode(string $json): array
    {
        try {
            $doc = json_decode($json, true, 8, JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            throw new RuntimeException('it is not JSON');
        }
        if (!is_array($doc) || array_is_list($doc) && $doc !== []) {
            throw new RuntimeException('it is not a JSON object');
        }
        $extra = array_diff(array_keys($doc), ['version', 'settings']);
        if ($extra !== []) {
            throw new RuntimeException(sprintf('it has the unknown key "%s"', (string) reset($extra)));
        }
        if (($doc['version'] ?? null) !== self::VERSION) {
            throw new RuntimeException(sprintf('it is not version %d', self::VERSION));
        }
        $settings = $doc['settings'] ?? null;
        if (!is_array($settings) || ($settings !== [] && array_is_list($settings))) {
            throw new RuntimeException('its "settings" is not an object');
        }
        foreach ($settings as $key => $value) {
            if (!is_string($key) || preg_match(self::KEY, $key) !== 1) {
                throw new RuntimeException('it holds a setting whose name is not a plain name');
            }
            if (!is_string($value)) {
                throw new RuntimeException(sprintf('the setting "%s" is not a string', $key));
            }
            if (strlen($value) > self::MAX_VALUE || preg_match('/[\x00-\x1f\x7f]/', $value) === 1) {
                throw new RuntimeException(sprintf('the setting "%s" is longer than %d characters or holds a control character', $key, self::MAX_VALUE));
            }
        }

        $out = [];
        foreach (Settings::ALL_KEYS as $key) {
            if (array_key_exists($key, $settings)) {
                $out[$key] = $settings[$key];
            }
        }

        return $out;
    }
}
