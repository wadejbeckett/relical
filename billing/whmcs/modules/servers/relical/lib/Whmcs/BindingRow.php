<?php

// SPDX-License-Identifier: GPL-3.0-or-later

declare(strict_types=1);

namespace WHMCS\Module\Server\Relical\Whmcs;

/**
 * One row of mod_relical_bindings: which mail domain an Email Archiving
 * addon archives, keyed by the domain's Plesk GUID (plan D2). A binding is
 * live in the states chosen, bound, moved-away and not-found, and exactly
 * then holds its GUID in mod_relical_guid_locks; ended and released hold
 * nothing. Times are 'Y-m-d H:i:s' in the WHMCS installation's time zone;
 * $updatedAt is set by the repository when the row is saved.
 */
final class BindingRow
{
    public const CHOSEN = 'chosen';
    public const BOUND = 'bound';
    public const MOVED_AWAY = 'moved-away';
    public const NOT_FOUND = 'not-found';
    public const ENDED = 'ended';
    public const RELEASED = 'released';

    public const STATES = [self::CHOSEN, self::BOUND, self::MOVED_AWAY, self::NOT_FOUND, self::ENDED, self::RELEASED];
    public const LIVE_STATES = [self::CHOSEN, self::BOUND, self::MOVED_AWAY, self::NOT_FOUND];

    public function __construct(
        public readonly int $addonId,
        public readonly int $serviceId,
        public readonly int $clientId,
        public readonly int $serverId,
        public readonly ?int $subscriptionId,
        public readonly string $subscriptionName,
        public readonly ?int $domainId,
        public readonly string $domainName,
        public readonly string $domainGuid,
        public readonly ?string $archiveId,
        public readonly string $state,
        public readonly ?string $chosenBy = null,
        public readonly ?string $chosenAt = null,
        public readonly ?string $boundAt = null,
        public readonly ?string $updatedAt = null,
    ) {
        if (!in_array($state, self::STATES, true)) {
            throw new \InvalidArgumentException("unknown binding state $state");
        }
        if ($addonId <= 0) {
            throw new \InvalidArgumentException("a binding needs an addon id, not $addonId");
        }
    }

    public static function isLive(string $state): bool
    {
        return in_array($state, self::LIVE_STATES, true);
    }

    public function live(): bool
    {
        return self::isLive($this->state);
    }
}
