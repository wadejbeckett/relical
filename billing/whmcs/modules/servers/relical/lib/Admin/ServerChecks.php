<?php

// SPDX-License-Identifier: GPL-3.0-or-later

declare(strict_types=1);

namespace WHMCS\Module\Server\Relical\Admin;

use Illuminate\Database\Connection;

/**
 * The last Test Connection the module page ran for each Relical server
 * record (plan D6, Servers): when, whether it passed, the Relical for
 * Plesk version Plesk named, and the error. Kept in the module's cache
 * table (`mod_relical_cache`, key `test-connection`, one row per server)
 * for KEEP_DAYS days, so the tab shows the version without calling Plesk
 * on every view. Nothing here is billing.
 */
final class ServerChecks
{
    public const KEEP_DAYS = 400;

    public const KEY = 'test-connection';

    private const TABLE = 'mod_relical_cache';

    private const TIME = 'Y-m-d H:i:s';

    public function __construct(private readonly Connection $db)
    {
    }

    /** Keeps the outcome of a Test Connection of server record $serverId run at $at. */
    public function save(int $serverId, bool $success, ?string $version, string $error, \DateTimeImmutable $at): void
    {
        $body = json_encode([
            'checked_at' => $at->format(DATE_ATOM),
            'success' => $success,
            'version' => $version,
            'error' => $error,
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
        $this->db->transaction(function () use ($serverId, $body, $at): void {
            $this->db->table(self::TABLE)->where('server_id', $serverId)->where('cache_key', self::KEY)->delete();
            $this->db->table(self::TABLE)->insert([
                'server_id' => $serverId,
                'cache_key' => self::KEY,
                'body' => $body,
                'expires_at' => $at->setTimezone(new \DateTimeZone('UTC'))->modify('+' . self::KEEP_DAYS . ' days')->format(self::TIME),
            ]);
        });
    }

    /**
     * The last outcome kept for the server, or null.
     *
     * @return array{at: \DateTimeImmutable, success: bool, version: ?string, error: string}|null
     */
    public function last(int $serverId, \DateTimeImmutable $now): ?array
    {
        $row = $this->db->table(self::TABLE)
            ->where('server_id', $serverId)
            ->where('cache_key', self::KEY)
            ->where('expires_at', '>', $now->setTimezone(new \DateTimeZone('UTC'))->format(self::TIME))
            ->first();
        if ($row === null) {
            return null;
        }
        $body = json_decode((string) ((array) $row)['body'], true);
        if (!is_array($body) || !is_string($body['checked_at'] ?? null) || !is_bool($body['success'] ?? null)) {
            return null;
        }
        try {
            $at = new \DateTimeImmutable($body['checked_at']);
        } catch (\Exception) {
            return null;
        }

        return [
            'at' => $at,
            'success' => $body['success'],
            'version' => is_string($body['version'] ?? null) ? $body['version'] : null,
            'error' => is_string($body['error'] ?? null) ? $body['error'] : '',
        ];
    }
}
