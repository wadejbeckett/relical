<?php

// SPDX-License-Identifier: GPL-3.0-or-later

declare(strict_types=1);

namespace WHMCS\Module\Server\Relical\Client;

use Illuminate\Database\Connection;

/**
 * The client page's calls to Plesk, at most LIMIT per client in any WINDOW
 * seconds (plan D6), so that a client reloading the page or a script
 * driving it cannot load the Plesk server through WHMCS. Each client's
 * calls of the last minute are kept as one row of mod_relical_cache
 * (server 0, key client-calls:<id>), changed under its row lock.
 */
final class CallBudget
{
    public const LIMIT = 10;

    public const WINDOW = 60;

    private const TABLE = 'mod_relical_cache';

    /** @var \Closure(): \DateTimeImmutable */
    private readonly \Closure $clock;

    /** @param \Closure(): \DateTimeImmutable $clock */
    public function __construct(private readonly Connection $db, \Closure $clock)
    {
        $this->clock = $clock;
    }

    public static function key(int $clientId): string
    {
        return 'client-calls:' . $clientId;
    }

    /** Takes one call for the client: true when it is within the limit (and counted), false when refused. */
    public function take(int $clientId): bool
    {
        $now = ($this->clock)();
        $stamp = $now->getTimestamp();
        $key = self::key($clientId);

        return (bool) $this->db->transaction(function () use ($key, $stamp, $now): bool {
            $row = $this->db->table(self::TABLE)->where('server_id', 0)->where('cache_key', $key)->lockForUpdate()->first();
            $calls = [];
            if ($row !== null) {
                $body = json_decode((string) ((array) $row)['body'], true);
                foreach (is_array($body) ? $body : [] as $at) {
                    if (is_int($at) && $at > $stamp - self::WINDOW && $at <= $stamp) {
                        $calls[] = $at;
                    }
                }
            }
            if (count($calls) >= self::LIMIT) {
                return false;
            }
            $calls[] = $stamp;
            $this->db->table(self::TABLE)->where('server_id', 0)->where('cache_key', $key)->delete();
            $this->db->table(self::TABLE)->insert([
                'server_id' => 0,
                'cache_key' => $key,
                'body' => json_encode($calls, JSON_THROW_ON_ERROR),
                'expires_at' => $now->setTimezone(new \DateTimeZone('UTC'))->modify('+' . self::WINDOW . ' seconds')->format('Y-m-d H:i:s'),
            ]);

            return true;
        });
    }
}
