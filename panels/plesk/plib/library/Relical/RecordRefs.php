<?php

declare(strict_types=1);

namespace Noiz\Relical;

/**
 * Who uses a destination, from the records (WORKING-MODEL 4.2 to 4.6):
 * the jobs that store there, the held items kept there (purged or not),
 * the server copy when the saved recovery record sends one there,
 * whether Settings names it as the store of own schedules (whether or not
 * one is saved yet), and the own schedules then, since an own schedule
 * writes there (4.5). The Held list (slice 8) and Remove (slice 9) ask it; nothing calls
 * it in slice 3.
 *
 * usersOf() is pure; fromFiles() reads each record once, as root (the
 * held, recovery, settings and own-schedule files are root's 0600
 * records), and fails when one of them cannot be read.
 */
final class RecordRefs
{
    /**
     * @param list<array<string, mixed>> $jobs     job records (BackupJobStore::all())
     * @param list<array<string, mixed>> $held     held items (HeldItem::readAll())
     * @param array<string, mixed>       $recovery the recovery record in force (RecoveryRecord::read())
     * @param array<string, mixed>       $settings the settings in force (ServerSettingsRecord::read())
     * @param list<array<string, mixed>> $own      own schedules (OwnSchedule::readAll())
     * @return array{jobs: list<string>, held: list<string>, server_copy: bool, own_schedule_store: bool, own_schedules: list<string>}
     */
    public static function usersOf(string $destinationId, array $jobs, array $held, array $recovery, array $settings, array $own): array
    {
        $jobIds = [];
        foreach ($jobs as $job) {
            if (($job['destination'] ?? null) === $destinationId) {
                $jobIds[] = (string) $job['id'];
            }
        }
        sort($jobIds, SORT_STRING);

        $heldIds = [];
        foreach ($held as $item) {
            if (($item['destination'] ?? null) === $destinationId) {
                $heldIds[] = (string) $item['id'];
            }
        }
        sort($heldIds, SORT_STRING);

        $serverCopy = ($recovery['saved'] ?? false) === true
            && in_array($destinationId, $recovery['server_copy']['destinations'] ?? [], true);

        $guids = [];
        if (($settings['own_schedule_destination'] ?? null) === $destinationId) {
            foreach ($own as $schedule) {
                $guids[] = (string) $schedule['subscription'];
            }
        }
        sort($guids, SORT_STRING);

        return [
            'jobs' => $jobIds,
            'held' => $heldIds,
            'server_copy' => $serverCopy,
            'own_schedule_store' => ($settings['own_schedule_destination'] ?? null) === $destinationId,
            'own_schedules' => $guids,
        ];
    }

    /**
     * usersOf() over the records on this server, each read once.
     *
     * @return array{jobs: list<string>, held: list<string>, server_copy: bool, own_schedule_store: bool, own_schedules: list<string>}
     * @throws \RuntimeException when a record cannot be read
     */
    public static function fromFiles(
        string $destinationId,
        string $jobsDir = Paths::BACKUP_JOBS_DIR,
        string $heldDir = Paths::HELD_DIR,
        string $recoveryPath = Paths::RECOVERY,
        string $settingsPath = Paths::SERVER_SETTINGS,
        string $ownDir = Paths::OWN_DIR
    ): array {
        $jobs = (new BackupJobStore($jobsDir, new PanelAudit(Paths::PANEL_AUDIT)))->all();

        // The defaults' destinations do not matter here: an unsaved
        // recovery record sends no server copy anywhere.
        return self::usersOf(
            $destinationId,
            $jobs,
            HeldItem::readAll($heldDir),
            RecoveryRecord::read($recoveryPath, []),
            ServerSettingsRecord::read($settingsPath),
            OwnSchedule::readAll($ownDir)
        );
    }
}
