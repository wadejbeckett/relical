<?php

// SPDX-License-Identifier: GPL-3.0-or-later

declare(strict_types=1);

namespace WHMCS\Module\Server\Relical\Support;

use Illuminate\Database\Connection;
use WHMCS\Module\Server\Relical\Billing\Day;

/**
 * The DifferenceRecorder of a running WHMCS: one row of
 * mod_relical_differences per difference (plan 4.1), on the installation's
 * local day, for the daily reconciliation to list and mail (D4).
 *
 * The same difference recorded again on the same day (same group, kind,
 * addon and detail, not yet resolved) is kept once: the usage reader runs
 * in PreCronJob and again before invoices are generated, and an
 * administrator is told once a day what is still wrong, not once per run.
 *
 * The connection is taken when the first difference is written, so a hook
 * can build its HookGuard before anything touches the database.
 */
final class DifferenceTable implements DifferenceRecorder
{
    private const TABLE = 'mod_relical_differences';

    /** @var \Closure(): Connection */
    private readonly \Closure $db;

    /** @var \Closure(): \DateTimeImmutable */
    private readonly \Closure $clock;

    /**
     * @param (\Closure(): Connection)|null $db WHMCS's own connection when null
     * @param (\Closure(): \DateTimeImmutable)|null $clock Factory::now() when null
     */
    public function __construct(?\Closure $db = null, private readonly ?\DateTimeZone $zone = null, ?\Closure $clock = null)
    {
        $this->db = $db ?? static function (): Connection {
            $connection = \WHMCS\Database\Capsule::connection();
            if (!$connection instanceof Connection) {
                throw new \LogicException('WHMCS gave no database connection');
            }

            return $connection;
        };
        $this->clock = $clock ?? static fn (): \DateTimeImmutable => Factory::now();
    }

    public function record(int $group, string $kind, string $detail, ?int $addonId = null): void
    {
        $db = ($this->db)();
        $day = Day::of(($this->clock)(), $this->zone ?? Day::installationZone());
        $same = $db->table(self::TABLE)
            ->where('day', $day)
            ->where('group', $group)
            ->where('kind', $kind)
            ->where('detail', $detail)
            ->whereNull('resolved_at');
        if ($addonId === null) {
            $same->whereNull('addon_id');
        } else {
            $same->where('addon_id', $addonId);
        }
        if ($same->exists()) {
            return;
        }
        $db->table(self::TABLE)->insert([
            'day' => $day,
            'group' => $group,
            'kind' => $kind,
            'addon_id' => $addonId,
            'detail' => $detail,
        ]);
    }
}
