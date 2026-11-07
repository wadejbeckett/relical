<?php

// SPDX-License-Identifier: GPL-3.0-or-later

declare(strict_types=1);

namespace WHMCS\Module\Server\Relical\Client;

use Illuminate\Database\Connection;
use Illuminate\Database\QueryException;
use WHMCS\Module\Server\Relical\Whmcs\DuplicateKey;

/**
 * Writes one row of mod_relical_cache, keyed (server_id, cache_key), so
 * that two requests writing the same key at the same moment both succeed:
 * the row is inserted, and when another writer inserted it first, updated
 * in place. Deleting and inserting again would let the other writer's
 * insert land in between and fail one of the two on the key, and on
 * MariaDB two such transactions can deadlock on the gap locks.
 */
final class CacheRow
{
    private const TABLE = 'mod_relical_cache';

    private function __construct()
    {
    }

    /**
     * Keeps $body under $key for server record $serverId until $expiresAt
     * (UTC, Y-m-d H:i:s), and drops the key's rows kept for any other
     * server record (a service or addon moved to another server).
     */
    public static function write(Connection $db, int $serverId, string $key, string $body, string $expiresAt): void
    {
        $db->table(self::TABLE)->where('cache_key', $key)->where('server_id', '!=', $serverId)->delete();
        try {
            $db->table(self::TABLE)->insert([
                'server_id' => $serverId,
                'cache_key' => $key,
                'body' => $body,
                'expires_at' => $expiresAt,
            ]);
        } catch (QueryException $e) {
            if (!DuplicateKey::is($e)) {
                throw $e;
            }
            $db->table(self::TABLE)->where('server_id', $serverId)->where('cache_key', $key)->update([
                'body' => $body,
                'expires_at' => $expiresAt,
            ]);
        }
    }
}
