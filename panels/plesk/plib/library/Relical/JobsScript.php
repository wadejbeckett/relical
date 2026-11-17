<?php

declare(strict_types=1);

namespace Noiz\Relical;

use InvalidArgumentException;
use Throwable;

/**
 * What jobs.php does and answers, so each answer can be tested (contract
 * 0.4.0, 4.6b). The script checks its arguments, becomes root and prints
 * what run() returns: exit 0 with the answer, or ScriptIO::fail() with
 * the `error` and the exit code.
 */
final class JobsScript
{
    /** The message after Turn off (SCREENS-3 section 10, J8). */
    public const TURNED_OFF = '%s is off: it makes no new backups. What it stored stays restorable; nothing is deleted.';
    /** The message after Turn on (the mockup's). */
    public const TURNED_ON = '%s is on';

    /**
     * @param list<string>             $args           checked by Command::scriptArgs('jobs.php', ...)
     * @param callable(): list<string> $destinationIds the ids of the destination records
     * @param callable(): void         $writeConfig    writes config.json again (ConfigFiles::writeSaved)
     * @param callable(): void         $jobsTimer      installs and starts the jobs timer
     *                                                 (Installer::jobsUnitActions run as root)
     * @param callable(list<string>): array<string, mixed> $members the subscriptions in the jobs of these
     *                                                 ids (JobMembersView::read(), which only reads), for
     *                                                 `list` and `get` alone (SCREENS-4 5a, 5b, 6a)
     * @return array{0: int, 1: array<string, mixed>} the exit code and the JSON answer
     */
    public static function run(array $args, BackupJobStore $store, callable $destinationIds, callable $writeConfig, callable $jobsTimer, callable $members): array
    {
        try {
            switch ($args[0]) {
                case 'list':
                    $jobs = $store->all();

                    return [0, ['jobs' => $jobs, 'members' => $members(array_map(static fn (array $job): string => (string) $job['id'], $jobs))]];
                case 'get':
                    $record = $store->require($args[1]);

                    return [0, ['record' => $record, 'members' => $members([(string) $record['id']])]];
                case 'add':
                    $record = $store->add($args[1], BackupJobRules::addPayload($args[2]), $destinationIds());
                    $message = sprintf('Job %s saved', $record['name']);
                    break;
                case 'set':
                    $payload = BackupJobRules::setPayload($args[3]);
                    $record = $store->set($args[1], $args[2], $payload['rev'], $payload['name'], $payload['runs'], $payload['leave_out_logs']);
                    $message = sprintf('Job %s saved', $record['name']);
                    break;
                case 'turn-off':
                    $record = $store->turnOff($args[1], $args[2], BackupJobRules::revPayload($args[3]));
                    $message = sprintf(self::TURNED_OFF, $record['name']);
                    break;
                default: // turn-on, the last of Command::JOB_OPERATIONS
                    $record = $store->turnOn($args[1], $args[2], BackupJobRules::revPayload($args[3]));
                    $message = sprintf(self::TURNED_ON, $record['name']);
            }
        } catch (BackupJobRefused $e) {
            // Refused at Save (GENERIC-JOB 2.6): shown under each field.
            // It extends InvalidArgumentException, so it is caught first.
            return [0, ['ok' => false, 'message' => $e->getMessage(), 'errors' => $e->errors]];
        } catch (InvalidArgumentException $e) {
            return [2, ['error' => 'refused: ' . $e->getMessage()]];
        } catch (Throwable $e) {
            return [1, ['error' => 'jobs: ' . $e->getMessage()]];
        }

        $answer = ConfigFiles::afterSave('jobs', 'job', ['ok' => true, 'message' => $message, 'record' => $record], $writeConfig);
        if ($args[0] !== 'add' || $answer[0] !== 0) {
            return $answer;
        }
        // The jobs timer is installed while a job exists: an add makes sure
        // it is there once the record is stored and config.json written,
        // so `backup --due` finds the job. Set, Turn off and Turn on leave
        // it as it is; a server with every job off keeps it.
        try {
            $jobsTimer();
        } catch (Throwable $e) {
            return [1, ['error' => sprintf('jobs: job %s was saved, but the jobs timer was not installed: %s', (string) $record['id'], $e->getMessage())]];
        }

        return $answer;
    }
}
