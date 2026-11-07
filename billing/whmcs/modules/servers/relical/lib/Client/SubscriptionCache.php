<?php

// SPDX-License-Identifier: GPL-3.0-or-later

declare(strict_types=1);

namespace WHMCS\Module\Server\Relical\Client;

use Illuminate\Database\Connection;
use WHMCS\Module\Server\Relical\Api\Result\Subscription;

/**
 * subscription-get answers for the client page, kept per hosting service
 * for MINUTES minutes in mod_relical_cache (plan 4.1, D6): showing the page
 * again within that time does not call Plesk. Ordering and choosing always
 * call Plesk live and drop the service's answer.
 */
final class SubscriptionCache
{
    public const MINUTES = 5;

    private const TABLE = 'mod_relical_cache';

    private const TIME = 'Y-m-d H:i:s';

    /** @var \Closure(): \DateTimeImmutable */
    private readonly \Closure $clock;

    /** @param \Closure(): \DateTimeImmutable $clock */
    public function __construct(private readonly Connection $db, \Closure $clock)
    {
        $this->clock = $clock;
    }

    public static function key(int $serviceId): string
    {
        return 'subscription-get:service:' . $serviceId;
    }

    /**
     * The service's answer from server record $serverId kept less than
     * MINUTES minutes ago, else $fetch's, which is then kept.
     *
     * @param \Closure(): Subscription $fetch
     */
    public function get(int $serverId, int $serviceId, \Closure $fetch): Subscription
    {
        $now = ($this->clock)();
        $row = $this->db->table(self::TABLE)
            ->where('server_id', $serverId)
            ->where('cache_key', self::key($serviceId))
            ->where('expires_at', '>', self::utc($now))
            ->first();
        if ($row !== null) {
            $answer = json_decode((string) ((array) $row)['body'], true);
            if (is_array($answer)) {
                try {
                    return Subscription::fromAnswer($answer);
                } catch (\Throwable) {
                    // Kept by another version and no longer readable: asked again.
                }
            }
        }

        $subscription = $fetch();
        $this->put($serverId, $serviceId, $subscription, $now);

        return $subscription;
    }

    /** Keeps an answer just read live, for the next MINUTES minutes. */
    public function put(int $serverId, int $serviceId, Subscription $subscription, \DateTimeImmutable $at): void
    {
        $body = json_encode($subscription->raw(), JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
        $key = self::key($serviceId);
        $this->db->transaction(function () use ($serverId, $key, $body, $at): void {
            $this->db->table(self::TABLE)->where('cache_key', $key)->delete();
            $this->db->table(self::TABLE)->insert([
                'server_id' => $serverId,
                'cache_key' => $key,
                'body' => $body,
                'expires_at' => self::utc($at->modify('+' . self::MINUTES . ' minutes')),
            ]);
        });
    }

    public function forget(int $serviceId): void
    {
        $this->db->table(self::TABLE)->where('cache_key', self::key($serviceId))->delete();
    }

    private static function utc(\DateTimeImmutable $at): string
    {
        return $at->setTimezone(new \DateTimeZone('UTC'))->format(self::TIME);
    }
}
