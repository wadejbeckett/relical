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
 * after one hour and daily); a new intent starts with none. $endedAt is,
 * for an ended intent, when the addon's end was first recorded: an end
 * recorded again while the intent is ended keeps it. $activationFailedAt is
 * set while the converger's status update to Active after its create has
 * failed and not yet been made. $overdueInvoiceId is, for a suspension the
 * overdue fallback made (frozen, reason "overdue"), the overdue invoice it
 * was made for: only that invoice's payment lifts it.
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
        public readonly ?\DateTimeImmutable $endedAt = null,
        public readonly ?\DateTimeImmutable $activationFailedAt = null,
        public readonly ?int $overdueInvoiceId = null,
    ) {
    }

    /**
     * The end the final charge bills up to: when the end was first
     * recorded (a row written before ended_at existed: its creation).
     */
    public function end(): \DateTimeImmutable
    {
        return $this->endedAt ?? $this->createdAt;
    }

    /** Whether Plesk has yet to confirm this state. */
    public function isOpen(): bool
    {
        return $this->confirmedAt === null;
    }
}
