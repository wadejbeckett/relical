<?php

declare(strict_types=1);

namespace Noiz\Relical;

use InvalidArgumentException;

/**
 * A user's own schedule, `/etc/relical/own/<subscription GUID>.json`
 * (WORKING-MODEL 3.6 and 4.5; contract 0.4.0, "The user's own schedule"):
 * one per subscription, written to the configuration as a job of that one
 * subscription at the store Settings names. Its Keep is stored but not
 * used: until the owner rules (question 9) the configuration gets Keep
 * everything, so `everything` here is always false.
 *
 * Declared ahead: slice 13 writes them as root (0600 in a 0700 folder).
 * This class only reads them, strictly, and an own schedule that cannot
 * be read fails the whole read, as a job record does (contract 4.6b).
 */
final class OwnSchedule
{
    /** A record's keys, in the order a file is written. */
    public const KEYS = [
        'subscription', 'name_at_save', 'enabled', 'whole_subscription', 'sources', 'runs', 'runs_since',
        'keep', 'job_id', 'rev', 'created', 'changed', 'changed_by',
    ];

    /**
     * Keep's keys: the six counts (hours, days, weeks, months, years,
     * newest) and everything. Its own list, not BackupJobRules', which a
     * job's form changes.
     */
    public const KEEP_KEYS = ['hourly', 'daily', 'weekly', 'monthly', 'yearly', 'last', 'everything'];

    public const KEEP_MAX = 999;

    /**
     * Every own schedule in the folder, by subscription GUID; none when
     * the folder is absent. Only files named `<GUID>.json` are records.
     *
     * @return list<array<string, mixed>>
     * @throws \RuntimeException when the folder or one record cannot be read
     */
    public static function readAll(string $dir): array
    {
        $dir = rtrim($dir, '/');
        $out = [];
        foreach (RecordFields::names($dir, CoreRules::GUID, static fn (string $a, string $b): int => strcmp($a, $b)) as $guid) {
            $path = $dir . '/' . $guid . '.json';
            $json = RecordFields::readFile($path);
            if ($json === null) {
                continue;
            }
            try {
                $out[] = self::decode($json, $guid);
            } catch (InvalidArgumentException $e) {
                throw RecordFields::unreadable($path, $e);
            }
        }

        return $out;
    }

    /**
     * A record file, read as strictly as it is written.
     *
     * @return array<string, mixed>
     * @throws InvalidArgumentException naming what is wrong
     */
    public static function decode(string $json, string $guid): array
    {
        $f = StrictJson::fields(StrictJson::object($json, 'the own schedule'), self::KEYS, 'the own schedule');
        if ($f['subscription'] !== $guid) {
            throw new InvalidArgumentException('subscription must be the GUID the file is named by');
        }
        $sources = StrictJson::subset($f['sources'], RecordFields::PARTS, 'sources');
        if ($sources === []) {
            throw new InvalidArgumentException('sources must name at least one part');
        }
        if ($f['runs'] === null) {
            throw new InvalidArgumentException('runs must be set: an own schedule always runs on its own');
        }
        $runs = BackupJobRules::runs(StrictJson::fields($f['runs'], BackupJobRules::RUNS_KEYS, 'runs'));

        return [
            'subscription' => RecordFields::guid($f['subscription'], 'subscription'),
            'name_at_save' => RecordFields::subscriptionName($f['name_at_save'], 'name_at_save'),
            'enabled' => StrictJson::bool($f['enabled'], 'enabled'),
            'whole_subscription' => StrictJson::bool($f['whole_subscription'], 'whole_subscription'),
            'sources' => $sources,
            'runs' => $runs,
            'runs_since' => StrictJson::time($f['runs_since'], 'runs_since'),
            'keep' => self::keep($f['keep']),
            'job_id' => StrictJson::matching($f['job_id'], BackupJobRules::ID, 'job_id', 'a job id'),
        ] + RecordFields::stamps($f);
    }

    /**
     * The six counts, 0 to 999 with one above 0, and everything false.
     *
     * @return array<string, int|bool>
     */
    private static function keep(mixed $value): array
    {
        $k = StrictJson::fields($value, self::KEEP_KEYS, 'keep');
        $out = [];
        $sum = 0;
        foreach (self::KEEP_KEYS as $key) {
            if ($key === 'everything') {
                if (StrictJson::bool($k[$key], 'keep.everything')) {
                    throw new InvalidArgumentException('keep.everything must be false: an own schedule keeps by its rows');
                }
                $out[$key] = false;
                continue;
            }
            $out[$key] = StrictJson::int($k[$key], 0, self::KEEP_MAX, 'keep.' . $key);
            $sum += $out[$key];
        }
        if ($sum === 0) {
            throw new InvalidArgumentException('keep must keep at least one backup: set one count above 0');
        }

        return $out;
    }
}
