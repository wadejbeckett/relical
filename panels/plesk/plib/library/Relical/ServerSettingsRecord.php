<?php

declare(strict_types=1);

namespace Noiz\Relical;

use InvalidArgumentException;

/**
 * The server-wide settings record of the Settings tab,
 * `/etc/relical/settings.json` (WORKING-MODEL 3.4 and 4.4; contract
 * 0.4.0, "Server-wide settings record"). The upload limit, the email
 * archive's hold period and the recovery keys are not in it: they stay
 * 0.3.0 settings (Settings), one owner each.
 *
 * Declared ahead: slice 7 writes it as root (0600 in a 0700 folder). This
 * class only reads it, strictly: exactly the keys, each value of its type
 * and range.
 */
final class ServerSettingsRecord
{
    /** A record's keys, in the order a file is written. */
    public const KEYS = [
        'jobs_at_once', 'low_priority', 'notify', 'download_days', 'customer_restores_a_day',
        'customer_backup_now_a_day', 'backup_now_most', 'own_schedule_destination', 'own_schedule_most',
        'held_hold_days', 'rev', 'created', 'changed', 'changed_by',
    ];

    /** Each whole-number setting's range. */
    public const RANGES = [
        'jobs_at_once' => [1, 16],
        'download_days' => [1, 30],
        'customer_restores_a_day' => [0, 20],
        'customer_backup_now_a_day' => [0, 10],
        'backup_now_most' => [1, 999],
        'own_schedule_most' => [1, 999],
        'held_hold_days' => [30, 3650],
    ];

    /**
     * The defaults of WORKING-MODEL 3.4. `notify` "" means the Plesk
     * administrator's address; `own_schedule_destination` null means own
     * schedules are not available until a store is chosen.
     */
    public const DEFAULTS = [
        'jobs_at_once' => 2,
        'low_priority' => true,
        'notify' => '',
        'download_days' => 3,
        'customer_restores_a_day' => 3,
        'customer_backup_now_a_day' => 1,
        'backup_now_most' => 10,
        'own_schedule_destination' => null,
        'own_schedule_most' => 60,
        'held_hold_days' => 365,
    ];

    /**
     * The settings in force: the saved record with `saved` true, or the
     * defaults with `saved` false when there is no file.
     *
     * @return array<string, mixed>
     * @throws \RuntimeException when the file is there and cannot be read
     */
    public static function read(string $path): array
    {
        $json = RecordFields::readFile($path);
        if ($json === null) {
            return self::DEFAULTS + RecordFields::UNSAVED_STAMPS + ['saved' => false];
        }
        try {
            return self::decode($json) + ['saved' => true];
        } catch (InvalidArgumentException $e) {
            throw RecordFields::unreadable($path, $e);
        }
    }

    /**
     * A record file, read as strictly as it is written.
     *
     * @return array<string, mixed>
     * @throws InvalidArgumentException naming what is wrong
     */
    public static function decode(string $json): array
    {
        $f = StrictJson::fields(StrictJson::object($json, 'the settings record'), self::KEYS, 'the settings record');
        $out = [];
        foreach (array_keys(self::DEFAULTS) as $key) {
            $value = $f[$key];
            if (isset(self::RANGES[$key])) {
                [$min, $max] = self::RANGES[$key];
                $out[$key] = StrictJson::int($value, $min, $max, $key);
                continue;
            }
            $out[$key] = match ($key) {
                'low_priority' => StrictJson::bool($value, $key),
                'notify' => self::notify($value),
                default => $value === null ? null
                    : StrictJson::matching($value, DestinationRecord::ID, $key, 'null or a destination id (d1, d2, ...)'),
            };
        }

        return $out + RecordFields::stamps($f);
    }

    /** "" (the Plesk administrator's address) or one plain mail address. */
    private static function notify(mixed $value): string
    {
        if (!is_string($value) || ($value !== '' && Notify::validEmail($value) !== $value)) {
            throw new InvalidArgumentException('notify must be "" or one mail address');
        }

        return $value;
    }
}
