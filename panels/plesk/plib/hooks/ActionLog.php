<?php

declare(strict_types=1);

/**
 * The events the control interface submits to Plesk's Action Log when a
 * call changed a domain's archiving (contract 7b.1; ApiOps::EVENTS), and
 * the event of a purge made from the archives page (design 6.4;
 * ArchiveJob::PURGE_EVENT, submitted by archive-job.php). The
 * full record of every call, reads and refusals included, is the
 * extension's own audit, /var/lib/relical/panel/audit.jsonl.
 */

use Noiz\Relical\ApiOps;
use Noiz\Relical\ArchiveJob;

require_once __DIR__ . '/../library/autoload.php';

class Modules_Relical_ActionLog extends pm_Hook_ActionLog
{
    public function getEvents()
    {
        $titles = [
            'archive-enable' => 'Email archiving switched on through the control interface',
            'archive-freeze' => 'Email archiving frozen through the control interface',
            'archive-unfreeze' => 'Email archiving unfrozen through the control interface',
            'archive-end' => 'Email archiving ended through the control interface',
        ];
        $events = [];
        foreach (ApiOps::EVENTS as $operation => $event) {
            $events[$event] = $titles[$operation];
        }
        $events[ArchiveJob::PURGE_EVENT] = 'Email archive purged from the archives page';

        return $events;
    }
}
