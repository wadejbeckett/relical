<?php

// SPDX-License-Identifier: GPL-3.0-or-later

declare(strict_types=1);

namespace WHMCS\Module\Server\Relical\Reconcile;

/**
 * One line of the daily reconciliation (plan D4): what differs between
 * WHMCS and Relical for Plesk, in one of the fourteen groups, with the
 * amount at stake where there is one, in the currency it is billed in.
 *
 * $detail is the line the administrator reads (the mail, the module page),
 * without the group's title. $amountCents is the monthly amount at stake
 * (unbilled, billed below the price, paid for archiving that is not
 * running), or the amount a listed charge or line comes to; null only where
 * no amount is at stake.
 */
final class Difference
{
    public const GROUP_UNBILLED = 1;
    public const GROUP_PAID_NOT_RUNNING = 2;
    public const GROUP_NOT_COLLECTED = 3;
    public const GROUP_BELOW_PRICE = 4;
    public const GROUP_OVERDUE = 5;
    public const GROUP_CLIENT_WRONGED = 6;
    public const GROUP_STATE = 7;
    public const GROUP_DOMAINS = 8;
    public const GROUP_READINGS = 9;
    public const GROUP_INTENTS = 10;
    public const GROUP_SETTINGS = 11;
    public const GROUP_REBILLS = 12;
    public const GROUP_ALIASES = 13;
    public const GROUP_HOOK_ERRORS = 14;

    public const GROUPS = [
        self::GROUP_UNBILLED, self::GROUP_PAID_NOT_RUNNING, self::GROUP_NOT_COLLECTED, self::GROUP_BELOW_PRICE,
        self::GROUP_OVERDUE, self::GROUP_CLIENT_WRONGED, self::GROUP_STATE, self::GROUP_DOMAINS, self::GROUP_READINGS,
        self::GROUP_INTENTS, self::GROUP_SETTINGS, self::GROUP_REBILLS, self::GROUP_ALIASES, self::GROUP_HOOK_ERRORS,
    ];

    // ---- the kinds the reconciliation itself finds each day ----

    /** Group 1: a domain archived in Plesk that no live addon bills. */
    public const KIND_UNBILLED = 'unbilled-archive';

    /** Group 1: the same, kept on by the Plesk administrator's switch after its addon ended. */
    public const KIND_UNBILLED_OVERRIDDEN = 'unbilled-overridden';

    /** Group 2: a paid addon Pending longer than pending_alert_hours. */
    public const KIND_PENDING_PAID = 'paid-pending';

    /** Group 3: storage rows still `adding` after the resolver's wait. */
    public const KIND_STILL_ADDING = 'storage-still-adding';

    /** Group 3: a catch-up raised by today's daily run (D3.3). */
    public const KIND_CAUGHT_UP = 'storage-caught-up';

    /** Group 4: an addon's recurring amount differs from its price. */
    public const KIND_RECURRING_DIFFERS = 'recurring-differs';

    /** Group 4: a discount or promotion line beside a Relical line (D3.6). */
    public const KIND_DISCOUNTED = 'discount-line';

    /** Group 5: Suspended longer than Termination Days + 2. */
    public const KIND_OVERDUE_NOT_ENDED = 'suspended-not-ended';

    /** Group 6: an Active addon whose archive is off, held, blocked or not found. */
    public const KIND_ACTIVE_NOT_ARCHIVING = 'active-not-archiving';

    /** Group 6: an Active addon frozen by the API. */
    public const KIND_ACTIVE_FROZEN = 'active-frozen-by-api';

    /** Group 7: a Suspended addon not frozen by the API. */
    public const KIND_SUSPENDED_NOT_FROZEN = 'suspended-not-frozen';

    /** Group 7: an ended addon whose archive is still on. */
    public const KIND_ENDED_STILL_ON = 'ended-still-archived';

    /** Group 7: the Plesk administrator's switch decides, not WHMCS's status. */
    public const KIND_ADMIN_OVERRIDES = 'admin-switch-overrides';

    /** Group 8: a binding whose server is not the parent service's. */
    public const KIND_SERVER_DIFFERS = 'binding-server-differs';

    /** Group 9: a server whose usage the reconciliation could not read. */
    public const KIND_USAGE_UNREAD = 'reconcile-usage-failed';

    /** Group 10: an intent unconfirmed for more than an hour. */
    public const KIND_INTENT_OPEN = 'intent-unconfirmed';

    /** Group 11: a setting missing or invalid. */
    public const KIND_SETTING = 'setting-problem';

    /** Group 11: a currency priced neither by a setting nor by a rate. */
    public const KIND_CURRENCY = 'currency-unpriced';

    /** Group 11: an addon with a quantity above 1, or a cycle the module refuses. */
    public const KIND_ADDON_REFUSED = 'addon-refused';

    /** Group 11: billing_paused is on; the mail says so first (D8). */
    public const KIND_BILLING_PAUSED = 'billing-paused';

    /**
     * Group 6: a recovery fee still asked of the client for an archive past
     * its purge date, or one Plesk no longer holds.
     */
    public const KIND_RECOVERY_ARCHIVE_GONE = 'recovery-archive-gone';

    /**
     * Group 6: a recovery fee paid and neither used nor credited that
     * resumed nothing: the add-on it was raised for is no longer Pending,
     * or Plesk no longer holds its archive.
     */
    public const KIND_RECOVERY_PAID_UNUSED = 'recovery-paid-unused';

    /**
     * Group 6: a void recovery fee whose line an invoice asks of the client
     * again (its cancelled invoice set Unpaid), so the client may pay it
     * beside another fee of the same archive.
     */
    public const KIND_RECOVERY_ASKED_TWICE = 'recovery-asked-twice';

    /** Group 14: a part of the reconciliation stopped on an error; the rest went on. */
    public const KIND_STEP_FAILED = 'reconcile-step-failed';

    /**
     * Every kind the reconciliation finds itself: recomputed in full each
     * day, so a row of these kinds that is not found again is resolved.
     */
    public const OWN_KINDS = [
        self::KIND_UNBILLED, self::KIND_UNBILLED_OVERRIDDEN, self::KIND_PENDING_PAID, self::KIND_STILL_ADDING,
        self::KIND_CAUGHT_UP, self::KIND_RECURRING_DIFFERS, self::KIND_DISCOUNTED, self::KIND_OVERDUE_NOT_ENDED,
        self::KIND_ACTIVE_NOT_ARCHIVING, self::KIND_ACTIVE_FROZEN, self::KIND_SUSPENDED_NOT_FROZEN,
        self::KIND_ENDED_STILL_ON, self::KIND_ADMIN_OVERRIDES, self::KIND_SERVER_DIFFERS, self::KIND_USAGE_UNREAD,
        self::KIND_INTENT_OPEN, self::KIND_SETTING, self::KIND_CURRENCY, self::KIND_ADDON_REFUSED,
        self::KIND_BILLING_PAUSED, self::KIND_STEP_FAILED, self::KIND_RECOVERY_ARCHIVE_GONE,
        self::KIND_RECOVERY_PAID_UNUSED, self::KIND_RECOVERY_ASKED_TWICE,
    ];

    /**
     * The reconciliation's own kinds that record something that happened
     * on one day (a catch-up raised, a server that could not be read, a
     * step that stopped) rather than a state found again each day: a row of
     * these kinds stays until it has been mailed once.
     */
    public const EVENT_KINDS = [self::KIND_CAUGHT_UP, self::KIND_USAGE_UNREAD, self::KIND_STEP_FAILED];

    public function __construct(
        public readonly int $group,
        public readonly string $kind,
        public readonly string $detail,
        public readonly ?int $addonId = null,
        public readonly ?string $domainGuid = null,
        public readonly ?int $amountCents = null,
        public readonly ?string $currencyCode = null,
    ) {
        if (!in_array($group, self::GROUPS, true)) {
            throw new \InvalidArgumentException('not a reconciliation group: ' . $group);
        }
        if ($amountCents !== null && ($amountCents < 0 || $currencyCode === null || $currencyCode === '')) {
            throw new \InvalidArgumentException('an amount at stake is not negative and names its currency');
        }
    }

    /**
     * What makes two rows the same difference: a row found again the same
     * day is kept once.
     */
    public function key(): string
    {
        return implode("\x1f", [
            $this->group,
            $this->kind,
            $this->addonId ?? '',
            $this->domainGuid ?? '',
            $this->detail,
            $this->amountCents ?? '',
            $this->currencyCode ?? '',
        ]);
    }
}
