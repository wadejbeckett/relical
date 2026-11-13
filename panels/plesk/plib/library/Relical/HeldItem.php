<?php

declare(strict_types=1);

namespace Noiz\Relical;

use InvalidArgumentException;

/**
 * One held item, `/etc/relical/held/<id>.json` (WORKING-MODEL 4.6;
 * contract 0.4.0, "Held item"): backups that no Keep thins any more,
 * kept until a person purges them from `purge_from` on.
 *
 * Declared ahead: slice 8 writes them as root (0600 in a 0700 folder).
 * This class only reads them, strictly, and a held item that cannot be
 * read fails the whole read, as a job record does (contract 4.6b), so
 * nothing is ever listed or decided without it.
 */
final class HeldItem
{
    /** Held item ids: h1, h2, ...; also the file name. */
    public const ID = '/^h[1-9][0-9]{0,8}$/D';

    /** A record's keys, in the order a file is written. */
    public const KEYS = [
        'id', 'what', 'job', 'job_name_at_hold', 'subscription', 'name_at_hold', 'parts', 'destination',
        'repository', 'snapshots', 'reason', 'held_since', 'purge_from', 'purged',
    ];

    /** What is held: a job's backups, backups made before the upgrade, an old server's backups. */
    public const WHAT = ['job-backups', 'pre-upgrade-backups', 'old-server-backups'];

    /** Why it is held. */
    public const REASONS = [
        'left-the-job', 'excepted', 'switched-off', 'subscription-deleted', 'subscription-recreated',
        'part-unticked', 'destination-changed', 'job-deleted', 'keep-lowered', 'keep-every-to-rows',
        'own-schedule-off', 'schedule-permission-lost', 'own-store-changed', 'made-before-upgrade',
        'from-old-server',
    ];

    /**
     * Every held item in the folder, by id; none when the folder is
     * absent. Only files named `<id>.json` are records.
     *
     * @return list<array<string, mixed>>
     * @throws \RuntimeException when the folder or one record cannot be read
     */
    public static function readAll(string $dir): array
    {
        $dir = rtrim($dir, '/');
        $items = [];
        foreach (RecordFields::names($dir, self::ID, static fn (string $a, string $b): int => (int) substr($a, 1) <=> (int) substr($b, 1)) as $id) {
            $path = $dir . '/' . $id . '.json';
            $json = RecordFields::readFile($path);
            if ($json === null) {
                continue;
            }
            try {
                $items[] = self::decode($json, $id);
            } catch (InvalidArgumentException $e) {
                throw RecordFields::unreadable($path, $e);
            }
        }

        return $items;
    }

    /**
     * A record file, read as strictly as it is written.
     *
     * @return array<string, mixed>
     * @throws InvalidArgumentException naming what is wrong
     */
    public static function decode(string $json, string $id): array
    {
        $f = StrictJson::fields(StrictJson::object($json, 'the held item'), self::KEYS, 'the held item');
        if ($f['id'] !== $id) {
            throw new InvalidArgumentException(sprintf('the held item is not the record of %s', StrictJson::matching($id, self::ID, 'the file name', 'a held item id')));
        }
        $what = StrictJson::oneOf($f['what'], self::WHAT, 'what');
        $job = $f['job'] === null ? null : StrictJson::matching($f['job'], BackupJobRules::ID, 'job', 'null or a job id');
        if ($job === null && $what === 'job-backups') {
            throw new InvalidArgumentException('job must name the job whose backups are held');
        }
        if (($job === null) !== ($f['job_name_at_hold'] === null)) {
            throw new InvalidArgumentException('job_name_at_hold must be the job\'s name when job names one, and null when it does not');
        }
        $parts = [];
        foreach (RecordFields::list($f['parts'], 'parts') as $part) {
            $parts[] = RecordFields::unit($part, 'parts entry', false);
        }
        if ($parts === [] || count(array_unique($parts)) !== count($parts)) {
            throw new InvalidArgumentException('parts must name at least one part, each once');
        }
        // Backups made before the upgrade and an old server's backups carry
        // no GUID (0.3.0 tags none, and a subscription deleted before the
        // upgrade has none left to read), and 0.3.0's own panel copies are
        // the server's, `_server` (WORKING-MODEL rule 57).
        $subscription = null;
        if ($f['subscription'] !== null || $what === 'job-backups') {
            $subscription = RecordFields::guid($f['subscription'], 'subscription');
        }
        if ($f['name_at_hold'] === RecordFields::SERVER) {
            if ($subscription !== null || $parts !== ['panel-config']) {
                throw new InvalidArgumentException('name_at_hold may be _server only for the server\'s own panel configuration: subscription null and parts ["panel-config"]');
            }
            $name = RecordFields::SERVER;
        } else {
            $name = RecordFields::subscriptionName($f['name_at_hold'], 'name_at_hold');
        }
        $purged = null;
        if ($f['purged'] !== null) {
            $p = StrictJson::fields($f['purged'], ['time', 'by'], 'purged');
            $purged = ['time' => StrictJson::time($p['time'], 'purged.time'), 'by' => RecordFields::login($p['by'], 'purged.by')];
        }

        return [
            'id' => $id,
            'what' => $what,
            'job' => $job,
            'job_name_at_hold' => $job === null ? null : RecordFields::text($f['job_name_at_hold'], 'job_name_at_hold'),
            'subscription' => $subscription,
            'name_at_hold' => $name,
            'parts' => $parts,
            'destination' => StrictJson::matching($f['destination'], DestinationRecord::ID, 'destination', 'a destination id (d1, d2, ...)'),
            'repository' => RecordFields::text($f['repository'], 'repository'),
            'snapshots' => RecordFields::distinct($f['snapshots'], RecordFields::SNAPSHOT, 'snapshots', 'a snapshot id of 64 hexadecimal digits'),
            'reason' => StrictJson::oneOf($f['reason'], self::REASONS, 'reason'),
            'held_since' => StrictJson::time($f['held_since'], 'held_since'),
            'purge_from' => StrictJson::time($f['purge_from'], 'purge_from'),
            'purged' => $purged,
        ];
    }
}
