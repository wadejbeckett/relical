<?php

declare(strict_types=1);

namespace Noiz\Relical;

use InvalidArgumentException;

/**
 * How the three levels of design 4.6 resolve: the global defaults and
 * limits (pm_Settings, Settings), the administrator's overrides and locks
 * and the client's choices (SubscriptionSettings), and the per-domain
 * switches (DomainSettings). Pure: it reads nothing and writes nothing, so
 * the screens, the root script subscription-settings.php and inventory.php
 * all use this one class and cannot disagree.
 *
 * Settings (subscription()): per setting, the client's value if the client
 * may choose it and it is within the global limits; else the
 * administrator's override; else the global default. A client value
 * outside the limits is ignored, never clamped, and the answer says why.
 *
 * Domains (domain()): the first row of the 4.6 table that matches decides
 * whether archiving is on, and which sources switched it on (`enabled_by`)
 * or off (`off_by`). When on, it is frozen by the panel's suspension, the
 * administrator's freeze of the subscription or the control interface's
 * freeze. A freeze never switches archiving on.
 */
final class EffectiveSettings
{
    public const SOURCE_CLIENT = 'client';
    public const SOURCE_ADMIN = 'admin';
    public const SOURCE_GLOBAL = 'global';

    /** What clientMay() can be asked about. */
    public const CLIENT_CHOICES = ['mode', 'age', 'interval', 'copies', 'domain_off'];

    /**
     * The orders the inventory and the control interface list the sources
     * in (contract 4.2 and 4.6): `enabled_by` in the order of the rows of
     * the 4.6 table that switch archiving on (2, 5, 6).
     */
    private const ENABLED_ORDER = ['admin', 'api', 'plan'];
    private const OFF_ORDER = ['admin', 'api', 'client'];
    private const FROZEN_ORDER = ['panel', 'admin', 'api'];

    /** @var array{mode: string, age_days: int, interval_hours: int, keep_flagged: bool} */
    private array $defaults;
    /** @var array{client_may: list<string>, client_intervals: list<int>, client_min_age_days: int, backup_last_max: int} */
    private array $limits;

    /**
     * @param array{mode: string, age_days: int, interval_hours: int, keep_flagged: bool}                                  $defaults Settings::archiveDefaults()
     * @param array{client_may: list<string>, client_intervals: list<int>, client_min_age_days: int, backup_last_max: int} $limits   Settings::clientLimits()
     */
    public function __construct(array $defaults, array $limits)
    {
        $this->defaults = $defaults;
        $this->limits = $limits;
    }

    public static function fromSettings(Settings $settings): self
    {
        return new self($settings->archiveDefaults(), $settings->clientLimits());
    }

    /**
     * Whether the client may choose $what under the administrator's
     * $locks: `interval`, `copies` and `domain_off` when the global
     * `client_may` has them and they are not locked; `mode` when
     * `client_may` has `mode` and `mode` is not locked; `age` when
     * `client_may` has `mode` (the client chooses the mode with its age)
     * and `age` is not locked.
     *
     * @param list<string> $locks the subscription file's admin.locks
     */
    public function clientMay(string $what, array $locks): bool
    {
        if (!in_array($what, self::CLIENT_CHOICES, true)) {
            throw new InvalidArgumentException(sprintf('a client cannot be allowed "%s"', $what));
        }
        $granted = $what === 'age' ? 'mode' : $what;

        return in_array($granted, $this->limits['client_may'], true) && !in_array($what, $locks, true);
    }

    /**
     * The settings in force for a subscription, each with where it comes
     * from and, when the client chose something that is not in force, why.
     *
     * @param array<string, mixed> $doc SubscriptionSettings::decode() or blank()
     * @return array{
     *   mode: array{value: string, source: string, ignored: ?string},
     *   age_days: array{value: int, source: string, ignored: ?string},
     *   interval_hours: array{value: int, source: string, ignored: ?string},
     *   keep_flagged: array{value: bool, source: string, ignored: ?string},
     *   retention: array{value: ?array{daily: int, weekly: int, monthly: int, last: int}, source: string, ignored: ?string},
     *   single_copy_ack: bool
     * }
     */
    public function subscription(array $doc): array
    {
        $admin = $doc['admin'];
        $client = $doc['client'];
        $locks = $admin['locks'];

        $mode = $this->pick($client['mode'], $admin['mode'], $this->defaults['mode'], function (string $value) use ($locks, $client): ?string {
            if (!$this->clientMay('mode', $locks)) {
                return $this->notAllowed('mode', $locks, 'whether mail is removed from the mailboxes');
            }
            if ($value === 'copy-delete' && $client['single_copy_ack'] === null) {
                return 'removing mail from the mailboxes needs the tick that it is then kept only in the archive';
            }

            return null;
        });
        $age = $this->pick($client['age_days'], $admin['age_days'], $this->defaults['age_days'], function (int $value) use ($locks): ?string {
            if (!$this->clientMay('age', $locks)) {
                return $this->notAllowed('age', $locks, 'the age from which mail is removed');
            }
            if ($value < $this->limits['client_min_age_days']) {
                return sprintf('%d days is below the %d days clients may choose at least', $value, $this->limits['client_min_age_days']);
            }

            return null;
        });
        $interval = $this->pick($client['interval_hours'], $admin['interval_hours'], $this->defaults['interval_hours'], function (int $value) use ($locks): ?string {
            if (!$this->clientMay('interval', $locks)) {
                return $this->notAllowed('interval', $locks, 'how often mail is archived');
            }
            if (!in_array($value, $this->limits['client_intervals'], true)) {
                return sprintf('every %d hours is not among the intervals clients may choose', $value);
            }

            return null;
        });
        // keep_flagged is the administrator's alone.
        $keepFlagged = $admin['keep_flagged'] !== null
            ? ['value' => $admin['keep_flagged'], 'source' => self::SOURCE_ADMIN, 'ignored' => null]
            : ['value' => $this->defaults['keep_flagged'], 'source' => self::SOURCE_GLOBAL, 'ignored' => null];

        return [
            'mode' => $mode,
            'age_days' => $age,
            'interval_hours' => $interval,
            'keep_flagged' => $keepFlagged,
            'retention' => $this->retentionOf($client['backup_last'], $admin['backup_retention'], $locks),
            'single_copy_ack' => $client['single_copy_ack'] !== null,
        ];
    }

    /**
     * What a subscription with no settings of its own gets: the global
     * defaults (the settings page shows it under the email archiving
     * section).
     *
     * @return array<string, mixed> as subscription()
     */
    public function withoutOwnSettings(): array
    {
        return $this->subscription([
            'admin' => [
                'mode' => null, 'age_days' => null, 'keep_flagged' => null, 'interval_hours' => null,
                'backup_retention' => null, 'locks' => [], 'frozen' => false,
            ],
            'client' => ['mode' => null, 'age_days' => null, 'interval_hours' => null, 'backup_last' => null, 'single_copy_ack' => null],
        ]);
    }

    /**
     * The values of the inventory's `archive` object that come from the
     * settings (contract 4.2): mode, age_days, keep_flagged,
     * interval_hours and single_copy_ack.
     *
     * @param array<string, mixed> $doc
     * @return array{mode: string, age_days: int, keep_flagged: bool, interval_hours: int, single_copy_ack: bool}
     */
    public function archiveValues(array $doc): array
    {
        $s = $this->subscription($doc);

        return [
            'mode' => $s['mode']['value'],
            'age_days' => $s['age_days']['value'],
            'keep_flagged' => $s['keep_flagged']['value'],
            'interval_hours' => $s['interval_hours']['value'],
            'single_copy_ack' => $s['single_copy_ack'],
        ];
    }

    /**
     * The subscription's backup retention for the inventory: null for the
     * server's own (config.json).
     *
     * @param array<string, mixed> $doc
     * @return ?array{daily: int, weekly: int, monthly: int, last: int}
     */
    public function retention(array $doc): ?array
    {
        return $this->subscription($doc)['retention']['value'];
    }

    /**
     * Whether archiving is on for one domain, by the table of 4.6.
     *
     * @param array<string, mixed>  $doc    the settings of the subscription Plesk lists the domain in now
     * @param ?array<string, mixed> $record the domain's record (by its GUID), null when it has none
     * @param array{account_id: string, main: bool, plan_item: bool, panel_suspended: bool} $facts
     *        what Plesk says now: the owner account of the domain, whether it is
     *        the subscription's main domain, whether the subscription's plans
     *        carry `relical-mail`, and whether the subscription is suspended
     *        or disabled
     * @return array{
     *   on: bool, row: int, state: string,
     *   enabled_by: list<string>, off_by: list<string>, frozen_by: list<string>,
     *   record_applies: bool, other_account: bool
     * }
     *   state is `active`, `frozen` or `off`; other_account is true when the
     *   domain has a record written under another account, which is then
     *   ignored ("switches set under another account")
     */
    public function domain(array $doc, ?array $record, array $facts): array
    {
        $applies = $record !== null && DomainSettings::applies($record, $facts['account_id']);
        $otherAccount = $record !== null && !$applies;
        $adminSwitch = $applies ? $record['admin']['archive'] : 'auto';
        $clientOff = $applies && $record['client']['off'] === true && $this->clientMay('domain_off', $doc['admin']['locks']);
        $api = $applies ? $record['api']['archive'] : 'none';
        $apiFrozen = $applies && $record['api']['frozen'] === true;
        $plan = $facts['main'] === true && $facts['plan_item'] === true;

        // Rows 3 to 7: what the domain would be without the administrator's switch.
        if ($clientOff) {
            [$row, $on, $enabled] = [3, false, []];
        } elseif ($api === 'ended') {
            [$row, $on, $enabled] = [4, false, []];
        } elseif ($api === 'on') {
            [$row, $on, $enabled] = [5, true, $plan ? ['api', 'plan'] : ['api']];
        } elseif ($plan) {
            [$row, $on, $enabled] = [6, true, ['plan']];
        } else {
            [$row, $on, $enabled] = [7, false, []];
        }
        if ($adminSwitch === 'off') {
            [$row, $on, $enabled] = [1, false, []];
        } elseif ($adminSwitch === 'on') {
            [$row, $on, $enabled] = [2, true, array_merge(['admin'], $on ? $enabled : [])];
        }

        $offBy = [];
        $frozenBy = [];
        if ($on) {
            if ($facts['panel_suspended'] === true) {
                $frozenBy[] = 'panel';
            }
            if ($doc['admin']['frozen'] === true) {
                $frozenBy[] = 'admin';
            }
            if ($apiFrozen) {
                $frozenBy[] = 'api';
            }
        } else {
            if ($adminSwitch === 'off') {
                $offBy[] = 'admin';
            }
            if ($api === 'ended') {
                $offBy[] = 'api';
            }
            if ($clientOff) {
                $offBy[] = 'client';
            }
        }

        return [
            'on' => $on,
            'row' => $row,
            'state' => !$on ? 'off' : ($frozenBy === [] ? 'active' : 'frozen'),
            'enabled_by' => self::ordered($enabled, self::ENABLED_ORDER),
            'off_by' => self::ordered($offBy, self::OFF_ORDER),
            'frozen_by' => self::ordered($frozenBy, self::FROZEN_ORDER),
            'record_applies' => $applies,
            'other_account' => $otherAccount,
        ];
    }

    /**
     * The client's value if it is set and $why finds nothing against it,
     * else the administrator's, else the default.
     *
     * @template T of string|int
     * @param ?T                   $client
     * @param ?T                   $admin
     * @param T                    $default
     * @param callable(T): ?string $why why the client's value is not in force, null when it is
     * @return array{value: T, source: string, ignored: ?string}
     */
    private function pick(mixed $client, mixed $admin, mixed $default, callable $why): array
    {
        $ignored = null;
        if ($client !== null) {
            $ignored = $why($client);
            if ($ignored === null) {
                return ['value' => $client, 'source' => self::SOURCE_CLIENT, 'ignored' => null];
            }
        }
        if ($admin !== null) {
            return ['value' => $admin, 'source' => self::SOURCE_ADMIN, 'ignored' => $ignored];
        }

        return ['value' => $default, 'source' => self::SOURCE_GLOBAL, 'ignored' => $ignored];
    }

    /**
     * Copies: the client's `backup_last` as "keep the newest N" when the
     * client may choose it and 1 <= N <= backup_last_max; else the
     * administrator's retention; else null (the server's).
     *
     * @param ?array{daily: int, weekly: int, monthly: int, last: int} $admin
     * @param list<string>                                             $locks
     * @return array{value: ?array{daily: int, weekly: int, monthly: int, last: int}, source: string, ignored: ?string}
     */
    private function retentionOf(?int $last, ?array $admin, array $locks): array
    {
        $ignored = null;
        if ($last !== null) {
            if (!$this->clientMay('copies', $locks)) {
                $ignored = $this->notAllowed('copies', $locks, 'the number of backup copies');
            } elseif ($last < 1) {
                $ignored = 'keeping no backup copy is not a choice';
            } elseif ($last > $this->limits['backup_last_max']) {
                $ignored = sprintf('%d is more than the %d backup copies clients may keep', $last, $this->limits['backup_last_max']);
            } else {
                return ['value' => ['daily' => 0, 'weekly' => 0, 'monthly' => 0, 'last' => $last], 'source' => self::SOURCE_CLIENT, 'ignored' => null];
            }
        }
        if ($admin !== null) {
            return ['value' => $admin, 'source' => self::SOURCE_ADMIN, 'ignored' => $ignored];
        }

        return ['value' => null, 'source' => self::SOURCE_GLOBAL, 'ignored' => $ignored];
    }

    /** @param list<string> $locks */
    private function notAllowed(string $what, array $locks, string $label): string
    {
        return in_array($what, $locks, true)
            ? sprintf('%s is locked by the administrator for this subscription', $label)
            : sprintf('clients may not choose %s', $label);
    }

    /**
     * @param list<string> $have
     * @param list<string> $order
     * @return list<string>
     */
    private static function ordered(array $have, array $order): array
    {
        return array_values(array_filter($order, static fn (string $s): bool => in_array($s, $have, true)));
    }
}
