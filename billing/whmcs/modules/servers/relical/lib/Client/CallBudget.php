<?php

// SPDX-License-Identifier: GPL-3.0-or-later

declare(strict_types=1);

namespace WHMCS\Module\Server\Relical\Client;

use Illuminate\Database\Connection;
use Illuminate\Database\QueryException;
use WHMCS\Module\Server\Relical\Whmcs\DuplicateKey;

/**
 * The client page's calls to Plesk, at most LIMIT per client in any WINDOW
 * seconds (plan D6), so that a client reloading the page or a script
 * driving it cannot load the Plesk server through WHMCS. Each client's
 * calls of the last minute are kept as one row of mod_relical_cache
 * (server 0, key client-calls:<id>), created once and then changed under
 * its row lock, so that two calls at the same moment are both counted.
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
        $expires = $now->setTimezone(new \DateTimeZone('UTC'))->modify('+' . self::WINDOW . ' seconds')->format('Y-m-d H:i:s');

        $this->ensureRow($key, $expires);

        return (bool) $this->db->transaction(function () use ($key, $stamp, $expires): bool {
            $row = $this->db->table(self::TABLE)->where('server_id', 0)->where('cache_key', $key)->lockForUpdate()->first();
            if ($row === null) {
                // Nothing deletes a client's row once it is created.
                throw new \LogicException('no count of the client page\'s calls to Plesk under ' . $key);
            }
            $calls = [];
            $body = json_decode((string) ((array) $row)['body'], true);
            foreach (is_array($body) ? $body : [] as $at) {
                if (is_int($at) && $at > $stamp - self::WINDOW && $at <= $stamp) {
                    $calls[] = $at;
                }
            }
            if (count($calls) >= self::LIMIT) {
                return false;
            }
            $calls[] = $stamp;
            $this->db->table(self::TABLE)->where('server_id', 0)->where('cache_key', $key)->update([
                'body' => json_encode($calls, JSON_THROW_ON_ERROR),
                'expires_at' => $expires,
            ]);

            return true;
        });
    }

    /**
     * Creates the client's row when there is none, outside the transaction
     * that counts: of two first calls at the same moment one inserts and
     * the other finds the row, so neither fails on the key and both are
     * counted under the row lock.
     */
    private function ensureRow(string $key, string $expires): void
    {
        if ($this->db->table(self::TABLE)->where('server_id', 0)->where('cache_key', $key)->exists()) {
            return;
        }
        try {
            $this->db->table(self::TABLE)->insert([
                'server_id' => 0,
                'cache_key' => $key,
                'body' => '[]',
                'expires_at' => $expires,
            ]);
        } catch (QueryException $e) {
            if (!DuplicateKey::is($e)) {
                throw $e;
            }
        }
    }
}
