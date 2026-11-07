<?php

// SPDX-License-Identifier: GPL-3.0-or-later

declare(strict_types=1);

namespace WHMCS\Module\Server\Relical\Client;

use Illuminate\Database\Connection;
use Illuminate\Database\QueryException;
use WHMCS\Module\Server\Relical\Whmcs\DuplicateKey;
use WHMCS\Module\Server\Relical\Whmcs\Repository;

/**
 * The hold the client page puts on a domain while it orders the addon for
 * it (plan D2.3). The binding is keyed by the addon id, which WHMCS gives
 * only in AddOrder's answer, so the domain's GUID is held first here: a
 * row of mod_relical_cache keyed order:<GUID>, inserted in one transaction
 * with the check that no live binding holds the GUID. A second click or a
 * second tab finds the key taken and orders nothing. The hold is given up
 * once the binding holds the GUID or the order failed, and lapses after
 * MINUTES minutes should the request die between the two. While it is
 * held the service's main domain is not taken for an addon WHMCS creates
 * (Resolver, D2.1b): it may be this order's addon, created inside AddOrder.
 */
final class OrderReservations
{
    public const MINUTES = 10;

    private const TABLE = 'mod_relical_cache';

    private const TIME = 'Y-m-d H:i:s';

    /** @var \Closure(): \DateTimeImmutable */
    private readonly \Closure $clock;

    /** @param \Closure(): \DateTimeImmutable $clock */
    public function __construct(private readonly Connection $db, private readonly Repository $whmcs, \Closure $clock)
    {
        $this->clock = $clock;
    }

    public static function key(string $guid): string
    {
        return 'order:' . $guid;
    }

    /** Holds the GUID for an order; false when a live binding or another order holds it. */
    public function take(string $guid, int $clientId, int $serviceId): bool
    {
        $now = self::utc(($this->clock)());
        $key = self::key($guid);
        try {
            return (bool) $this->db->transaction(function () use ($guid, $key, $now, $clientId, $serviceId): bool {
                if ($this->whmcs->guidHolder($guid) !== null) {
                    return false;
                }
                $this->db->table(self::TABLE)->where('cache_key', $key)->where('expires_at', '<=', $now)->delete();
                // Server 0: a GUID is held once, whichever server it is on.
                $this->db->table(self::TABLE)->insert([
                    'server_id' => 0,
                    'cache_key' => $key,
                    'body' => json_encode(['client_id' => $clientId, 'service_id' => $serviceId], JSON_THROW_ON_ERROR),
                    'expires_at' => self::utc(($this->clock)()->modify('+' . self::MINUTES . ' minutes')),
                ]);

                return true;
            });
        } catch (QueryException $e) {
            if (DuplicateKey::is($e)) {
                return false;
            }
            throw $e;
        }
    }

    /** Whether an order holds the GUID now. */
    public function held(string $guid): bool
    {
        return $this->db->table(self::TABLE)
            ->where('cache_key', self::key($guid))
            ->where('expires_at', '>', self::utc(($this->clock)()))
            ->exists();
    }

    /** Whether an order holds a GUID for the service now. */
    public function heldForService(int $serviceId): bool
    {
        $bodies = $this->db->table(self::TABLE)
            ->where('server_id', 0)
            ->where('cache_key', 'like', self::key('') . '%')
            ->where('expires_at', '>', self::utc(($this->clock)()))
            ->pluck('body');
        foreach ($bodies as $body) {
            $hold = json_decode((string) $body, true);
            if (is_array($hold) && ($hold['service_id'] ?? null) === $serviceId) {
                return true;
            }
        }

        return false;
    }

    public function release(string $guid): void
    {
        $this->db->table(self::TABLE)->where('cache_key', self::key($guid))->delete();
    }

    private static function utc(\DateTimeImmutable $at): string
    {
        return $at->setTimezone(new \DateTimeZone('UTC'))->format(self::TIME);
    }
}
