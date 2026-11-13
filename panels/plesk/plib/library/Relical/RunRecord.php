<?php

declare(strict_types=1);

namespace Noiz\Relical;

use InvalidArgumentException;

/**
 * The run record, `/var/lib/relical/runs.jsonl` beside `relical.log`
 * (WORKING-MODEL 4.7; contract 0.4.0, "Run record"): one line per finished
 * run of a job or of the server copy, with who started it, what each
 * subscription and part did and what the forget removed. Runs are grouped
 * by this record, never by a restic tag (rule 10).
 *
 * Declared ahead: slice 7 writes it. This class only reads it, strictly:
 * a line that cannot be read fails the whole read, naming the line.
 */
final class RunRecord
{
    /** A line's keys, in the order it is written. */
    public const KEYS = ['run', 'job', 'trigger', 'by', 'started', 'ended', 'results', 'forget', 'warnings'];

    /** A run id (contract 4.3's run id): the start time in UTC and six random hexadecimal digits. */
    public const RUN_ID = '/^r[0-9]{8}T[0-9]{6}Z-[0-9a-f]{6}$/D';

    /** What started the run; `server-copy` is the one run without a job. */
    public const TRIGGERS = ['timer', 'run-now', 'run-all', 'backup-now', 'own-schedule', 'server-copy'];

    public const RESULT_KEYS = ['subscription', 'part', 'ok', 'snapshot', 'added_bytes', 'error'];
    public const FORGET_KEYS = ['subscription', 'removed', 'note'];

    /**
     * Every run in the file, in its order; none when there is no file.
     *
     * @return list<array<string, mixed>>
     * @throws \RuntimeException when the file or one line cannot be read
     */
    public static function read(string $path): array
    {
        $text = RecordFields::readFile($path);
        if ($text === null || $text === '') {
            return [];
        }
        $lines = explode("\n", str_ends_with($text, "\n") ? substr($text, 0, -1) : $text);
        $runs = [];
        foreach ($lines as $i => $line) {
            try {
                $runs[] = self::decodeLine($line);
            } catch (InvalidArgumentException $e) {
                throw RecordFields::unreadable($path, new InvalidArgumentException(sprintf('line %d: %s', $i + 1, $e->getMessage()), 0, $e));
            }
        }

        return $runs;
    }

    /**
     * One line, read as strictly as it is written.
     *
     * @return array<string, mixed>
     * @throws InvalidArgumentException naming what is wrong
     */
    public static function decodeLine(string $json): array
    {
        $f = StrictJson::fields(StrictJson::object($json, 'the run'), self::KEYS, 'the run');
        $trigger = StrictJson::oneOf($f['trigger'], self::TRIGGERS, 'trigger');
        $job = $f['job'] === null ? null : StrictJson::matching($f['job'], BackupJobRules::ID, 'job', 'null or a job id');
        if (($job === null) !== ($trigger === 'server-copy')) {
            throw new InvalidArgumentException('job must be null for the server copy and a job id for every other run');
        }

        $results = [];
        foreach (RecordFields::list($f['results'], 'results') as $i => $result) {
            $where = 'results ' . $i;
            $r = StrictJson::fields($result, self::RESULT_KEYS, $where);
            $ok = StrictJson::bool($r['ok'], $where . '.ok');
            $error = RecordFields::text($r['error'], $where . '.error', true);
            if ($ok !== ($error === '')) {
                throw new InvalidArgumentException(sprintf('%s.error must be "" when ok is true and say what failed when it is false', $where));
            }
            $results[] = [
                'subscription' => self::subscription($r['subscription'], $where . '.subscription'),
                'part' => RecordFields::unit($r['part'], $where . '.part'),
                'ok' => $ok,
                'snapshot' => $r['snapshot'] === null ? null
                    : StrictJson::matching($r['snapshot'], RecordFields::SNAPSHOT, $where . '.snapshot', 'null or a snapshot id of 64 hexadecimal digits'),
                'added_bytes' => StrictJson::int($r['added_bytes'], 0, PHP_INT_MAX, $where . '.added_bytes'),
                'error' => $error,
            ];
        }

        $forget = [];
        foreach (RecordFields::list($f['forget'], 'forget') as $i => $entry) {
            $where = 'forget ' . $i;
            $g = StrictJson::fields($entry, self::FORGET_KEYS, $where);
            $removed = $g['removed'] === null ? null
                : RecordFields::distinct($g['removed'], RecordFields::SNAPSHOT, $where . '.removed', 'a snapshot id of 64 hexadecimal digits');
            $note = RecordFields::text($g['note'], $where . '.note', $removed !== null);
            $forget[] = [
                'subscription' => self::subscription($g['subscription'], $where . '.subscription'),
                'removed' => $removed,
                'note' => $note,
            ];
        }

        $warnings = [];
        foreach (RecordFields::list($f['warnings'], 'warnings') as $i => $warning) {
            $warnings[] = RecordFields::text($warning, 'warnings ' . $i);
        }

        return [
            'run' => StrictJson::matching($f['run'], self::RUN_ID, 'run', 'a run id (rYYYYMMDDTHHMMSSZ-<6 hexadecimal digits>)'),
            'job' => $job,
            'trigger' => $trigger,
            'by' => $f['by'] === null ? null : RecordFields::login($f['by'], 'by'),
            'started' => StrictJson::time($f['started'], 'started'),
            'ended' => StrictJson::time($f['ended'], 'ended'),
            'results' => $results,
            'forget' => $forget,
            'warnings' => $warnings,
        ];
    }

    /** A subscription's name, or `_server` for the server's own backups. */
    private static function subscription(mixed $value, string $where): string
    {
        return $value === RecordFields::SERVER ? RecordFields::SERVER : RecordFields::subscriptionName($value, $where);
    }
}
