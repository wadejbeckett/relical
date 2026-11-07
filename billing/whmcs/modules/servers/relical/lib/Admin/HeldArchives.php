<?php

// SPDX-License-Identifier: GPL-3.0-or-later

declare(strict_types=1);

namespace WHMCS\Module\Server\Relical\Admin;

use WHMCS\Module\Server\Relical\Api\ControlClient;
use WHMCS\Module\Server\Relical\Api\Result\HeldArchive;
use WHMCS\Module\Server\Relical\Support\ServerResolver;
use WHMCS\Module\Server\Relical\Whmcs\BindingRow;
use WHMCS\Module\Server\Relical\Whmcs\RecoveryRow;
use WHMCS\Module\Server\Relical\Whmcs\Repository;

/**
 * The archives Plesk holds (plan D4 "The 12-month hold", D6 "Held
 * archives"): the held_archives[] of one usage call per Relical server
 * record, each matched to WHMCS by its last domain's GUID through the
 * module's bindings, with the recovery fees raised for it.
 *
 * It reads only: usage is a read in Plesk, and nothing here writes to the
 * module's tables, WHMCS or Plesk. It is called when the administrator
 * opens the tab, never by a hook.
 */
final class HeldArchives
{
    public function __construct(
        private readonly Repository $whmcs,
        private readonly ServerResolver $servers,
        private readonly bool $verboseUsageLog,
    ) {
    }

    /**
     * Per server record: the held archives with their matches, or the
     * reason the server could not be read.
     *
     * @return list<array{serverId: int, server: string, error: ?string, held: list<array{archive: HeldArchive, bindings: list<BindingRow>, recoveries: list<RecoveryRow>}>}>
     */
    public function read(): array
    {
        $out = [];
        foreach ($this->whmcs->relicalServers() as $server) {
            $name = sprintf('#%d %s', $server->id, $server->hostname !== '' ? $server->hostname : $server->ipAddress);
            if ($server->disabled) {
                $out[] = ['serverId' => $server->id, 'server' => $name, 'error' => 'The server record is disabled in WHMCS; it is not asked.', 'held' => []];
                continue;
            }
            $credentials = null;
            try {
                $credentials = $this->servers->forServer($server->id)->credentials;
                $usage = ControlClient::forServer($credentials, $this->verboseUsageLog)->usage();
            } catch (\Throwable $e) {
                $message = $credentials === null ? $e->getMessage() : $credentials->mask($e->getMessage());
                $out[] = ['serverId' => $server->id, 'server' => $name, 'error' => $message, 'held' => []];
                continue;
            }
            $held = [];
            foreach ($usage->heldArchives as $archive) {
                $held[] = [
                    'archive' => $archive,
                    'bindings' => $this->bindings($archive),
                    'recoveries' => $this->whmcs->recoveriesForArchive($archive->archiveId),
                ];
            }
            $out[] = ['serverId' => $server->id, 'server' => $name, 'error' => null, 'held' => $held];
        }

        return $out;
    }

    /**
     * The bindings of the archive's last domain (its GUID), once each, by
     * addon id.
     *
     * @return list<BindingRow>
     */
    private function bindings(HeldArchive $archive): array
    {
        $found = [];
        foreach ($this->whmcs->bindingsForGuid($archive->lastDomain->guid) as $binding) {
            $found[$binding->addonId] = $binding;
        }
        ksort($found);

        return array_values($found);
    }
}
