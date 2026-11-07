<?php

// SPDX-License-Identifier: GPL-3.0-or-later

declare(strict_types=1);

namespace WHMCS\Module\Server\Relical\Client;

use Illuminate\Database\Connection;

/**
 * When each addon's archive last ran successfully, as the daily usage read
 * found it (Billing\UsageReader), for the client panel's "Last archived"
 * (plan D6). One row per addon in mod_relical_cache, key
 * last-archived:addon:<id>, kept KEEP_DAYS days after the read that wrote it.
 */
final class ArchiveRuns
{
    public const KEEP_DAYS = 400;

    private const TABLE = 'mod_relical_cache';

    private const TIME = 'Y-m-d H:i:s';

    public function __construct(private readonly Connection $db)
    {
    }

    public static function key(int $addonId): string
    {
        return 'last-archived:addon:' . $addonId;
    }

    /** Keeps $lastSuccess (an ISO 8601 time from the usage document) for the addon. */
    public function keep(int $addonId, int $serverId, string $lastSuccess, \DateTimeImmutable $readAt): void
    {
        $at = new \DateTimeImmutable($lastSuccess);
        $key = self::key($addonId);
        $this->db->transaction(function () use ($key, $serverId, $at, $readAt): void {
            $this->db->table(self::TABLE)->where('cache_key', $key)->delete();
            $this->db->table(self::TABLE)->insert([
                'server_id' => $serverId,
                'cache_key' => $key,
                'body' => json_encode(['last_success' => $at->format(DATE_ATOM)], JSON_THROW_ON_ERROR),
                'expires_at' => self::utc($readAt->modify('+' . self::KEEP_DAYS . ' days')),
            ]);
        });
    }

    /** The addon's last successful run, or null when none is known. */
    public function last(int $addonId, \DateTimeImmutable $now): ?\DateTimeImmutable
    {
        $row = $this->db->table(self::TABLE)
            ->where('cache_key', self::key($addonId))
            ->where('expires_at', '>', self::utc($now))
            ->first();
        if ($row === null) {
            return null;
        }
        $body = json_decode((string) ((array) $row)['body'], true);
        if (!is_array($body) || !is_string($body['last_success'] ?? null)) {
            return null;
        }
        try {
            return new \DateTimeImmutable($body['last_success']);
        } catch (\Throwable) {
            return null;
        }
    }

    private static function utc(\DateTimeImmutable $at): string
    {
        return $at->setTimezone(new \DateTimeZone('UTC'))->format(self::TIME);
    }
}
