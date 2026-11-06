<?php

// SPDX-License-Identifier: GPL-3.0-or-later

declare(strict_types=1);

namespace WHMCS\Module\Server\Relical\Lifecycle;

/**
 * One addon's desired Plesk state as recorded (plan 4.1
 * mod_relical_intents, D4): open until Plesk has confirmed it, then kept as
 * the state last applied. $nextAt is when the converger may try an open
 * intent again; it is null once the intent is confirmed. $generation counts
 * the intents the addon has had: each new intent (a new state, or a state
 * opened again) takes the next one, so an answer to an intent that was
 * since replaced, even by the same state, is told apart from an answer to
 * the intent now open. $alertedAt is when the administrator was last
 * mailed that this intent is still not applied (the converger's alert
 * after one hour and daily); a new intent starts with none.
 */
final class IntentRow
{
    public function __construct(
        public readonly int $addonId,
        public readonly string $desired,
        public readonly string $reason,
        public readonly int $generation,
        public readonly ?string $requestId,
        public readonly int $attempts,
        public readonly ?\DateTimeImmutable $nextAt,
        public readonly ?string $lastError,
        public readonly \DateTimeImmutable $createdAt,
        public readonly ?\DateTimeImmutable $confirmedAt,
        public readonly ?\DateTimeImmutable $alertedAt = null,
    ) {
    }

    /** Whether Plesk has yet to confirm this state. */
    public function isOpen(): bool
    {
        return $this->confirmedAt === null;
    }
}
