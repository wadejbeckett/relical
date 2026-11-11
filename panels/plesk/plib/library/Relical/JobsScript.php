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
    /**
     * @param list<string>             $args           checked by Command::scriptArgs('jobs.php', ...)
     * @param callable(): list<string> $destinationIds the ids of the destination records
     * @param callable(): void         $writeConfig    writes config.json again (ConfigFiles::writeSaved)
     * @return array{0: int, 1: array<string, mixed>} the exit code and the JSON answer
     */
    public static function run(array $args, BackupJobStore $store, callable $destinationIds, callable $writeConfig): array
    {
        try {
            switch ($args[0]) {
                case 'list':
                    return [0, ['jobs' => $store->all()]];
                case 'get':
                    return [0, ['record' => $store->require($args[1])]];
                case 'add':
                    $record = $store->add($args[1], BackupJobRules::addPayload($args[2]), $destinationIds());
                    break;
                default: // set, the last of Command::JOB_OPERATIONS
                    $payload = BackupJobRules::setPayload($args[3]);
                    $record = $store->rename($args[1], $args[2], $payload['rev'], $payload['name']);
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

        return ConfigFiles::afterSave('jobs', 'job', ['ok' => true, 'message' => sprintf('Job %s saved', $record['name']), 'record' => $record], $writeConfig);
    }
}
