<?php

// SPDX-License-Identifier: GPL-3.0-or-later

declare(strict_types=1);

namespace WHMCS\Module\Server\Relical\Admin;

use Illuminate\Database\Connection;
use WHMCS\Module\Server\Relical\Api\Result\ArchiveStatus;

/**
 * The last archive-get answer of each addon, as the administrator's
 * "Check state" received it (plan D6), kept in the module's cache table
 * (`mod_relical_cache`, key `archive-get:addon:<id>`) so the addon's admin
 * fields and the module page show Plesk's state without calling Plesk on
 * every page view. An answer is shown for KEEP_DAYS days after it was
 * received, always with the time it was received.
 *
 * Nothing here is billing: the readings, slots and charges are never read
 * from or written by it.
 */
final class StateSnapshots
{
    public const KEEP_DAYS = 30;

    private const TABLE = 'mod_relical_cache';

    private const TIME = 'Y-m-d H:i:s';

    public function __construct(private readonly Connection $db)
    {
    }

    public static function key(int $addonId): string
    {
        return 'archive-get:addon:' . $addonId;
    }

    /** Keeps $status as the addon's state, received at $at from server record $serverId. */
    public function save(int $addonId, int $serverId, ArchiveStatus $status, \DateTimeImmutable $at): void
    {
        $body = json_encode([
            'checked_at' => $at->format(DATE_ATOM),
            'answer' => $status->raw(),
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
        $key = self::key($addonId);
        $this->db->transaction(function () use ($key, $serverId, $body, $at): void {
            $this->db->table(self::TABLE)->where('cache_key', $key)->delete();
            $this->db->table(self::TABLE)->insert([
                'server_id' => $serverId,
                'cache_key' => $key,
                'body' => $body,
                'expires_at' => self::utc($at->modify('+' . self::KEEP_DAYS . ' days')),
            ]);
        });
    }

    /**
     * The addon's last state received before it expired, or null. An answer
     * that can no longer be read as archive-get is not shown.
     *
     * @return array{0: ArchiveStatus, 1: \DateTimeImmutable}|null the state and when it was received
     */
    public function last(int $addonId, \DateTimeImmutable $now): ?array
    {
        $row = $this->db->table(self::TABLE)
            ->where('cache_key', self::key($addonId))
            ->where('expires_at', '>', self::utc($now))
            ->orderByDesc('expires_at')
            ->first();
        if ($row === null) {
            return null;
        }
        $body = json_decode((string) ((array) $row)['body'], true);
        if (!is_array($body) || !is_string($body['checked_at'] ?? null) || !is_array($body['answer'] ?? null)) {
            return null;
        }
        try {
            /** @var array<string, mixed> $answer */
            $answer = $body['answer'];

            return [ArchiveStatus::fromAnswer('archive-get', $answer), new \DateTimeImmutable($body['checked_at'])];
        } catch (\Throwable) {
            return null;
        }
    }

    /** Expiry times are kept in UTC, whatever the zone of the clock. */
    private static function utc(\DateTimeImmutable $at): string
    {
        return $at->setTimezone(new \DateTimeZone('UTC'))->format(self::TIME);
    }
}
