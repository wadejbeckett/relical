<?php

// SPDX-License-Identifier: GPL-3.0-or-later

declare(strict_types=1);

namespace WHMCS\Module\Server\Relical\Billing;

use Illuminate\Database\Connection;
use WHMCS\Module\Server\Relical\Api\ControlClient;
use WHMCS\Module\Server\Relical\Api\Exception\ApiException;
use WHMCS\Module\Server\Relical\Api\Result\Usage;
use WHMCS\Module\Server\Relical\Api\Result\UsageArchive;
use WHMCS\Module\Server\Relical\Client\ArchiveRuns;
use WHMCS\Module\Server\Relical\Support\DifferenceRecorder;
use WHMCS\Module\Server\Relical\Support\DifferenceTable;
use WHMCS\Module\Server\Relical\Support\Factory;
use WHMCS\Module\Server\Relical\Support\Module;
use WHMCS\Module\Server\Relical\Support\ServerResolutionException;
use WHMCS\Module\Server\Relical\Support\ServerResolver;
use WHMCS\Module\Server\Relical\Support\Settings;
use WHMCS\Module\Server\Relical\Whmcs\BindingRow;
use WHMCS\Module\Server\Relical\Whmcs\CapsuleRepository;
use WHMCS\Module\Server\Relical\Whmcs\Repository;

/**
 * Reads what every archived domain stores and keeps one reading per addon
 * per local day (plan D3.1). Invoice creation never calls Plesk: it bills
 * from these rows.
 *
 * - One usage call, for the whole server, per Relical server record that
 *   a live binding in scope names, through the server's circuit breaker:
 *   after one transport failure in this process the server is not called
 *   again, and every addon on it carries its last figure.
 * - An addon's entry is found by its binding's domain GUID only, never by
 *   name or id: a renamed domain or one with a new id is still found, and
 *   a reused name never reaches another domain's archive.
 * - The billed bytes follow archive_billed_size. "stored": on the
 *   provider's storage, bytes_at_provider with stored_bytes_measured_at;
 *   the contract says it equals stored_bytes there, and when it does not,
 *   the difference is recorded and the higher of the two is billed, so a
 *   wrong figure from Plesk never bills less. "archived": archived_bytes
 *   with archived_bytes_measured_at on the provider's storage. On the
 *   client's own destination the figure is 0 either way. A setting that
 *   cannot be read records no new figure: the last one is carried, and
 *   the setting is recorded once per run.
 * - The client's own destination is a fact as of the document's writing:
 *   its 0 sits on the day of the document's generated time, never on an
 *   older measured time, so it never zeroes days billed from a figure on
 *   the provider's storage.
 * - A reading sits on the local day of its measured time (a time after
 *   the read is taken as the time of the read), and the day keeps its
 *   highest figure (ReadingStore). A figure is never written over a day
 *   before the one it was measured on.
 * - Nothing new is recorded, and the day carries the last known figure,
 *   when the server cannot be reached or resolved, the document cannot be
 *   read, the domain is missing from it, its archive is blocked (two
 *   archives carry its binding), or the size was never measured. Before
 *   any reading nothing is written: a failed read is never zero.
 * - The binding's archive id is filled from the entry the first time one
 *   is seen; a different id later is recorded, never written over it.
 * - A figure in force that was measured more than stale_alert_days days
 *   ago is recorded as a stale reading (by its measured time, not by when
 *   the module read it), once a day.
 *
 * Differences go to reconciliation group 9 (readings) and, for an archive
 * id that changed, group 8 (domains); the daily reconciliation mails them.
 * A scope setting that cannot be read stops every reading and is recorded
 * as such. A difference that cannot be recorded (the table cannot be
 * written) goes to the activity log and never stops a reading.
 */
final class UsageReader
{
    /** PreInvoicingGenerateInvoiceItems reads again when the day's row is older (D3.1). */
    public const REFRESH_SECONDS = 6 * 3600;

    public const GROUP_READINGS = 9;

    public const GROUP_DOMAINS = 8;

    public const KIND_STALE = 'stale-reading';

    public const KIND_PROVIDER_BYTES = 'provider-bytes-differ';

    public const KIND_READ_FAILED = 'usage-read-failed';

    public const KIND_READ_SKIPPED = 'usage-read-skipped';

    public const KIND_NOT_RECORDED = 'reading-not-recorded';

    public const KIND_UNKNOWN_OWNER = 'unknown-destination-owner';

    public const KIND_ARCHIVE_CHANGED = 'archive-id-changed';

    /** @var \Closure(): \DateTimeImmutable */
    private readonly \Closure $clock;

    /** @var \Closure(string): void */
    private readonly \Closure $log;

    /**
     * @param (\Closure(): \DateTimeImmutable)|null $clock Factory::now() when null
     * @param (\Closure(string): void)|null $log logActivity() when null
     */
    public function __construct(
        private readonly Repository $whmcs,
        private readonly ReadingStore $readings,
        private readonly DifferenceRecorder $differences,
        private readonly ServerResolver $servers,
        private readonly \DateTimeZone $zone,
        ?\Closure $clock = null,
        ?\Closure $log = null,
        private readonly ?ArchiveRuns $runs = null,
    ) {
        $this->clock = $clock ?? static fn (): \DateTimeImmutable => Factory::now();
        $this->log = $log ?? static function (string $message): void {
            logActivity($message);
        };
    }

    /** The reader on WHMCS's own database, settings, time zone and clock. */
    public static function fromWhmcs(): self
    {
        $db = \WHMCS\Database\Capsule::connection();
        if (!$db instanceof Connection) {
            throw new \LogicException('WHMCS gave no database connection');
        }
        $whmcs = new CapsuleRepository($db);
        $zone = Day::installationZone();

        return new self(
            $whmcs,
            new ReadingStore($db, $zone),
            new DifferenceTable(static fn (): Connection => $db, $zone),
            new ServerResolver($whmcs, Settings::load($whmcs)->tlsPins()),
            $zone,
            null,
            null,
            new ArchiveRuns($db),
        );
    }

    /** Reads every server (PreCronJob). */
    public function readAll(): UsageRun
    {
        return $this->run(false);
    }

    /**
     * Reads again only the servers on which an addon has no new figure for
     * today: no row, a row that is not a measured figure (a carried row: an
     * earlier read, perhaps in another process, failed or found nothing
     * new; in this process the breaker skips a server that failed; an
     * assumed one), or one read more than REFRESH_SECONDS ago
     * (PreInvoicingGenerateInvoiceItems).
     */
    public function refresh(): UsageRun
    {
        return $this->run(true);
    }

    private function run(bool $onlyWhenOld): UsageRun
    {
        $now = ($this->clock)();
        $today = Day::of($now, $this->zone);
        $settings = Settings::load($this->whmcs);
        $run = new UsageRun();
        if (!$settings->scopeValid()) {
            $this->record(
                self::GROUP_READINGS,
                self::KIND_READ_SKIPPED,
                sprintf(
                    'No usage is read until the setting is corrected: %s',
                    $settings->problems()['scope_client_ids'] ?? 'Only these clients cannot be read.'
                ),
            );

            return $run;
        }
        if ($settings->billedSize() === null) {
            // Archive ids and carried rows are still kept; no new size is.
            $this->record(
                self::GROUP_READINGS,
                self::KIND_READ_SKIPPED,
                sprintf(
                    'No new size is recorded until the setting is corrected: %s',
                    $settings->problems()['archive_billed_size'] ?? 'Billed size cannot be read.'
                ),
            );
        }

        /** @var array<int, list<int>> $byServer server record id => addon ids */
        $byServer = [];
        foreach ($this->whmcs->relicalAddons($settings->scopeClientIds()) as $addon) {
            if (!$settings->inScope($addon->clientId)) {
                continue;
            }
            $binding = $this->whmcs->binding($addon->id);
            if ($binding === null || !$binding->live()) {
                continue;
            }
            $byServer[$binding->serverId][] = $addon->id;
        }
        ksort($byServer);

        foreach ($byServer as $serverId => $addonIds) {
            if ($onlyWhenOld && !$this->old($addonIds, $today, $now)) {
                $run->serversSkipped[] = $serverId;
                continue;
            }
            $usage = $this->usage($serverId, $settings, $run);
            foreach ($addonIds as $addonId) {
                $this->recordOne($addonId, $serverId, $usage, $settings, $now, $today, $run);
            }
        }

        return $run;
    }

    /**
     * Reads one addon now, for the administrator's "Read usage now" (plan
     * D6), by the rules of readAll(): the usage document of its binding's
     * server, the entry found by GUID, the day keeping its highest figure,
     * the last figure carried and the failure recorded when the server
     * cannot be read. Only this addon's rows are written, and no charge is
     * raised: invoices bill from the readings as they do after the cron.
     *
     * @throws \DomainException naming why the addon is not read (scope guard, no live binding, a setting
     *                           that cannot be read); nothing is called or written then
     */
    public function readAddon(int $addonId): UsageRun
    {
        $now = ($this->clock)();
        $today = Day::of($now, $this->zone);
        $settings = Settings::load($this->whmcs);
        if (!$settings->scopeValid()) {
            throw new \DomainException(sprintf(
                'no usage is read until the setting is corrected: %s',
                $settings->problems()['scope_client_ids'] ?? 'Only these clients cannot be read.'
            ));
        }
        $addon = $this->whmcs->addon($addonId);
        if ($addon === null) {
            throw new \DomainException('it does not exist in WHMCS');
        }
        if (!$settings->inScope($addon->clientId)) {
            throw new \DomainException(Module::DISPLAY_NAME . ' is limited to test clients');
        }
        $binding = $this->whmcs->binding($addonId);
        if ($binding === null) {
            throw new \DomainException('it archives no domain yet');
        }
        if (!$binding->live()) {
            throw new \DomainException('it archives no domain any more');
        }
        if ($settings->billedSize() === null) {
            throw new \DomainException(sprintf(
                'no new size is recorded until the setting is corrected: %s',
                $settings->problems()['archive_billed_size'] ?? 'Billed size cannot be read.'
            ));
        }

        $run = new UsageRun();
        $usage = $this->usage($binding->serverId, $settings, $run);
        $this->recordOne($addonId, $binding->serverId, $usage, $settings, $now, $today, $run);

        return $run;
    }

    /** Records one addon's reading; a fault is kept in the run and recorded, never thrown. */
    private function recordOne(
        int $addonId,
        int $serverId,
        ?Usage $usage,
        Settings $settings,
        \DateTimeImmutable $now,
        string $today,
        UsageRun $run,
    ): void {
        try {
            $this->recordAddon($addonId, $serverId, $usage, $settings, $now, $today, $run);
        } catch (\Throwable $fault) {
            $message = $fault::class . ': ' . $fault->getMessage();
            $run->faults[$addonId] = $message;
            $this->record(
                self::GROUP_READINGS,
                self::KIND_NOT_RECORDED,
                sprintf('The reading of addon #%d could not be recorded: %s', $addonId, $message),
                $addonId,
            );
        }
    }

    /** @param list<int> $addonIds */
    private function old(array $addonIds, string $today, \DateTimeImmutable $now): bool
    {
        $limit = $now->getTimestamp() - self::REFRESH_SECONDS;
        foreach ($addonIds as $addonId) {
            $row = $this->readings->onDay($addonId, $today);
            if ($row === null || $row->source() !== Reading::SOURCE_READ || $row->readAt()->getTimestamp() < $limit) {
                return true;
            }
        }

        return false;
    }

    private function usage(int $serverId, Settings $settings, UsageRun $run): ?Usage
    {
        $server = null;
        try {
            $server = $this->servers->forServer($serverId);
            $usage = ControlClient::forServer($server->credentials, $settings->verboseUsageLog())->usage();
            $run->serversRead[] = $serverId;

            return $usage;
        } catch (ApiException | ServerResolutionException $failure) {
            $why = $failure->getMessage();
        } catch (\Throwable $fault) {
            // Anything else keeps the other servers' readings going.
            $why = $fault::class . ': ' . $fault->getMessage();
        }
        // The server key never reaches a log, a difference or a button.
        $this->failed($serverId, $server !== null ? $server->credentials->mask($why) : $why, $run);

        return null;
    }

    private function failed(int $serverId, string $why, UsageRun $run): void
    {
        $run->serversFailed[$serverId] = $why;
        $this->record(
            self::GROUP_READINGS,
            self::KIND_READ_FAILED,
            sprintf(
                'The usage of server record #%d could not be read (%s); its domains carry their last sizes.',
                $serverId,
                $why
            ),
        );
        $this->logLine(sprintf(
            '%s: the usage of server record #%d could not be read; its domains carry their last sizes: %s',
            Module::DISPLAY_NAME,
            $serverId,
            $why
        ));
    }

    private function recordAddon(
        int $addonId,
        int $serverId,
        ?Usage $usage,
        Settings $settings,
        \DateTimeImmutable $now,
        string $today,
        UsageRun $run,
    ): void {
        $lastSuccess = null;
        $this->whmcs->transaction(function () use ($addonId, $serverId, $usage, $settings, $now, $today, $run, &$lastSuccess): void {
            $binding = $this->whmcs->lockBinding($addonId);
            if ($binding === null || !$binding->live() || $binding->serverId !== $serverId) {
                // Changed since the run listed it; the next run reads it where it is now.
                return;
            }
            $entry = $usage?->domainByGuid($binding->domainGuid);
            if ($usage !== null && $entry === null) {
                $run->missing[] = $addonId;
            }
            if ($usage !== null && $entry !== null) {
                $this->archiveId($binding, $entry);
                $lastSuccess = $entry->lastSuccess;
                $reading = $this->billed($binding, $entry, $usage, $settings, $now, $run);
                if ($reading !== null && $this->readings->keep($addonId, $reading)) {
                    $run->measured[] = $addonId;
                }
            }
            if ($this->readings->carryTo($addonId, $today, $now) !== null) {
                $run->carried[] = $addonId;
            }
            $this->stale($binding, $today, $settings->staleAlertDays());
        });
        if ($this->runs !== null && is_string($lastSuccess)) {
            // For the client panel's "Last archived" (plan D6), after the
            // reading is kept: nothing here may stop a reading.
            try {
                $this->runs->keep($addonId, $serverId, $lastSuccess, $now);
            } catch (\Throwable $e) {
                $this->logLine(sprintf('%s: could not keep the last archive run of add-on %d: %s', Module::DISPLAY_NAME, $addonId, $e->getMessage()));
            }
        }
    }

    /**
     * The figure Plesk measured for the entry, or null when there is none
     * to record (the last figure is then carried, and the run says why).
     */
    private function billed(BindingRow $binding, UsageArchive $entry, Usage $usage, Settings $settings, \DateTimeImmutable $now, UsageRun $run): ?Reading
    {
        $size = $settings->billedSize();
        if ($size === null) {
            $run->unrecorded[$binding->addonId] = 'the billed size setting cannot be read';

            return null;
        }
        if ($entry->state === 'blocked') {
            $run->unrecorded[$binding->addonId] = 'its archive is blocked';

            return null;
        }
        $owner = $entry->destinationOwner;
        if ($owner !== Blocks::OWNER_PROVIDER && $owner !== Blocks::OWNER_CLIENT) {
            $this->record(
                self::GROUP_READINGS,
                self::KIND_UNKNOWN_OWNER,
                sprintf('%s: Plesk names an unknown destination owner "%s"; the last size is carried.', $binding->domainName, $owner),
                $binding->addonId,
            );
            $run->unrecorded[$binding->addonId] = sprintf('unknown destination owner "%s"', $owner);

            return null;
        }
        $expected = $owner === Blocks::OWNER_PROVIDER ? $entry->storedBytes : 0;
        if ($entry->bytesAtProvider !== $expected) {
            $this->record(
                self::GROUP_READINGS,
                self::KIND_PROVIDER_BYTES,
                sprintf(
                    '%s: Plesk gives %d bytes at the provider but %d bytes stored on the %s\'s storage; %s.',
                    $binding->domainName,
                    $entry->bytesAtProvider,
                    $entry->storedBytes,
                    $owner,
                    $owner === Blocks::OWNER_PROVIDER ? 'the higher is billed' : 'nothing is billed for the client\'s own storage'
                ),
                $binding->addonId,
            );
        }

        $measuredAt = $size === Settings::BILLED_ARCHIVED ? $entry->archivedBytesMeasuredAt : $entry->storedBytesMeasuredAt;
        if ($owner === Blocks::OWNER_CLIENT) {
            // The client's own destination bills nothing whatever its size;
            // the owner is a fact as of the document's writing, so the 0
            // sits there and never on an older measured day.
            $bytes = 0;
            $measuredAt = $usage->generated;
        } elseif ($measuredAt === null) {
            $run->unrecorded[$binding->addonId] = 'its size has not been measured yet';

            return null;
        } else {
            $bytes = $size === Settings::BILLED_ARCHIVED
                ? $entry->archivedBytes
                : max($entry->bytesAtProvider, $entry->storedBytes);
        }

        $measured = new \DateTimeImmutable($measuredAt);
        if ($measured > $now) {
            $measured = $now;
        }

        return Reading::measured($bytes, $owner, $measured, $now, $this->zone);
    }

    private function archiveId(BindingRow $binding, UsageArchive $entry): void
    {
        if ($entry->archiveId === null || $entry->archiveId === $binding->archiveId) {
            return;
        }
        if ($binding->archiveId !== null) {
            $this->record(
                self::GROUP_DOMAINS,
                self::KIND_ARCHIVE_CHANGED,
                sprintf(
                    '%s: Plesk lists archive %s for the domain, the binding holds archive %s.',
                    $binding->domainName,
                    $entry->archiveId,
                    $binding->archiveId
                ),
                $binding->addonId,
            );

            return;
        }
        $this->whmcs->saveBinding(new BindingRow(
            $binding->addonId,
            $binding->serviceId,
            $binding->clientId,
            $binding->serverId,
            $binding->subscriptionId,
            $binding->subscriptionName,
            $binding->domainId,
            $binding->domainName,
            $binding->domainGuid,
            $entry->archiveId,
            $binding->state,
            $binding->chosenBy,
            $binding->chosenAt,
            $binding->boundAt,
        ));
    }

    private function stale(BindingRow $binding, string $today, int $staleDays): void
    {
        $inForce = $this->readings->onDay($binding->addonId, $today);
        if ($inForce === null) {
            return;
        }
        $measuredDay = Day::of($inForce->measuredAt(), $this->zone);
        $age = Day::between($measuredDay, $today);
        if ($age <= $staleDays) {
            return;
        }
        $this->record(
            self::GROUP_READINGS,
            self::KIND_STALE,
            sprintf(
                '%s: the size billed was last measured on %s, %d days ago; it is carried until Plesk measures it again.',
                $binding->domainName,
                $measuredDay,
                $age
            ),
            $binding->addonId,
        );
    }

    /**
     * Records a difference; when it cannot be recorded, the activity log
     * gets it instead and the reading goes on.
     */
    private function record(int $group, string $kind, string $detail, ?int $addonId = null): void
    {
        try {
            $this->differences->record($group, $kind, $detail, $addonId);
        } catch (\Throwable $fault) {
            $this->logLine(sprintf(
                '%s: a difference (group %d, %s%s) could not be recorded (%s: %s): %s',
                Module::DISPLAY_NAME,
                $group,
                $kind,
                $addonId === null ? '' : ', addon #' . $addonId,
                $fault::class,
                $fault->getMessage(),
                $detail
            ));
        }
    }

    private function logLine(string $message): void
    {
        try {
            ($this->log)($message);
        } catch (\Throwable) {
            // The activity log failed: the difference is recorded already.
        }
    }
}
