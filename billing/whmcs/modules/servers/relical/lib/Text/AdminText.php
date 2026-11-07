<?php

// SPDX-License-Identifier: GPL-3.0-or-later

declare(strict_types=1);

namespace WHMCS\Module\Server\Relical\Text;

use WHMCS\Module\Server\Relical\Reconcile\Difference;
use WHMCS\Module\Server\Relical\Support\Module;
use WHMCS\Module\Server\Relical\Whmcs\CurrencyRow;

/**
 * Every string of the daily reconciliation the administrator reads (plan
 * D4): the lines it finds, the groups' titles, and the mail. Amounts are in
 * the currency they are billed in, written as WHMCS writes that currency
 * (its prefix, else its code); sizes in decimal GB, as storage is billed.
 *
 * Nothing here carries a secret: the lines are built from domain names,
 * addon, invoice and server record ids, amounts and sizes. A detail taken
 * from a row another part of the module recorded is put on one line and
 * bounded.
 */
final class AdminText
{
    /** The subject every reconciliation mail starts with. */
    public const SUBJECT = Module::DISPLAY_NAME . ': daily reconciliation';

    /** The longest detail a mail line keeps, in characters. */
    public const MAX_DETAIL_CHARS = 600;

    private const TITLES = [
        Difference::GROUP_UNBILLED => 'Archived with no WHMCS add-on',
        Difference::GROUP_PAID_NOT_RUNNING => 'Paid but not running',
        Difference::GROUP_NOT_COLLECTED => 'Storage not yet collected',
        Difference::GROUP_BELOW_PRICE => 'Billed below the price',
        Difference::GROUP_OVERDUE => 'Overdue and not ended',
        Difference::GROUP_CLIENT_WRONGED => 'Client wronged',
        Difference::GROUP_STATE => 'State differences',
        Difference::GROUP_DOMAINS => 'Domains',
        Difference::GROUP_READINGS => 'Readings',
        Difference::GROUP_INTENTS => 'Waiting for Plesk',
        Difference::GROUP_SETTINGS => 'Settings',
        Difference::GROUP_REBILLS => 'Storage charged again',
        Difference::GROUP_ALIASES => 'Mail aliases of archived domains',
        Difference::GROUP_HOOK_ERRORS => 'Errors caught in hooks',
    ];

    private const PER_CYCLE = [
        'monthly' => 'a month',
        'quarterly' => 'a quarter',
        'semiannually' => 'every six months',
        'annually' => 'a year',
        'biennially' => 'every two years',
        'triennially' => 'every three years',
    ];

    private function __construct()
    {
    }

    public static function title(int $group): string
    {
        return self::TITLES[$group] ?? throw new \InvalidArgumentException('not a reconciliation group: ' . $group);
    }

    /**
     * An amount as WHMCS writes the currency: R95, R1,320, €0.50; a
     * currency without a prefix is written with its code (95.00 XTE).
     * Whole amounts drop the cents.
     */
    public static function money(int $cents, string $code, ?CurrencyRow $currency = null): string
    {
        if ($cents < 0) {
            throw new \InvalidArgumentException('An amount at stake is not negative: ' . $cents);
        }
        $number = $cents % 100 === 0
            ? number_format(intdiv($cents, 100), 0, '.', ',')
            : number_format(intdiv($cents, 100), 0, '.', ',') . '.' . str_pad((string) ($cents % 100), 2, '0', STR_PAD_LEFT);
        $prefix = $currency !== null && $currency->code === $code ? trim($currency->prefix) : '';
        if ($prefix !== '') {
            return $prefix . $number;
        }

        return $number . ' ' . $code;
    }

    /** A size in decimal GB to one decimal: 40 GB, 141.7 GB. */
    public static function size(int $bytes): string
    {
        if ($bytes < 0) {
            throw new \InvalidArgumentException('A size cannot be negative: ' . $bytes);
        }
        $tenths = intdiv($bytes + 50_000_000, 100_000_000);
        $whole = intdiv($tenths, 10);
        $fraction = $tenths % 10;

        return number_format($whole, 0, '.', ',') . ($fraction === 0 ? '' : '.' . $fraction) . ' GB';
    }

    /** "a month", "a year", ...: the period an addon's recurring amount is for. */
    public static function perCycle(string $cycle): string
    {
        $key = strtolower((string) preg_replace('/[\s-]+/', '', $cycle));

        return self::PER_CYCLE[$key] ?? 'per ' . $cycle;
    }

    // ---- the lines the reconciliation finds --------------------------

    /**
     * Group 1 (D3 example 9): `shop.example.test (40 GB on our storage) - R95 a month not billed`,
     * `blog.example.test (client's own storage) - R85 a month not billed`.
     */
    public static function unbilled(string $domain, bool $onProvider, int $bytes, ?string $amount, ?string $why = null): string
    {
        $where = $onProvider ? self::size($bytes) . ' on our storage' : 'client\'s own storage';
        $line = sprintf('%s (%s) - %s', $domain, $where, $amount === null ? 'not billed' : $amount . ' a month not billed');

        return $why === null ? $line : $line . '; ' . $why;
    }

    public static function overriddenAfterEnd(int $addonId, string $status): string
    {
        return sprintf('kept on by the Plesk administrator\'s switch after add-on %d ended (%s)', $addonId, $status);
    }

    public static function noArchiveAddon(): string
    {
        return 'the Email Archiving add-on ID is not set to one Relical for WHMCS add-on, so the add-on\'s price is not known';
    }

    public static function noBasePrice(string $code): string
    {
        return sprintf('the archiving add-on has no Monthly price in %s, so only its storage is counted', $code);
    }

    public static function paidPending(int $addonId, string $domain, int $hours, string $reason, string $amount, string $cycle): string
    {
        return sprintf(
            'Add-on %d (%s) was paid %d hours ago and is still Pending: %s - %s %s paid, archiving not running',
            $addonId,
            $domain,
            $hours,
            self::oneLine($reason),
            $amount,
            self::perCycle($cycle)
        );
    }

    public static function stillAdding(int $addonId, int $invoiceId, string $since, string $amount): string
    {
        return sprintf(
            'Storage of add-on %d (%s) is still being added to invoice %d since %s; the next cron run confirms or releases it',
            $addonId,
            $amount,
            $invoiceId,
            $since
        );
    }

    public static function caughtUp(int $addonId, string $domain, string $amount): string
    {
        return sprintf(
            '%s of add-on %d: %s of storage no invoice picked up was raised as a billable item today',
            $domain,
            $addonId,
            $amount
        );
    }

    public static function recurringBelow(int $addonId, string $domain, string $recurring, string $price, string $gap, string $cycle): string
    {
        return sprintf(
            'Add-on %d (%s) recurs at %s, its price is %s - %s %s below the price',
            $addonId,
            $domain,
            $recurring,
            $price,
            $gap,
            self::perCycle($cycle)
        );
    }

    public static function recurringAbove(int $addonId, string $domain, string $recurring, string $price, string $gap, string $cycle): string
    {
        return sprintf(
            'Add-on %d (%s) recurs at %s, its price is %s - %s %s above the price',
            $addonId,
            $domain,
            $recurring,
            $price,
            $gap,
            self::perCycle($cycle)
        );
    }

    public static function promotionLine(int $invoiceId, int $addonId, string $domain, string $type, string $amount): string
    {
        return sprintf(
            'Invoice %d: a line of type %s takes off %s from the line of add-on %d (%s); a promotion applies to the archiving add-on',
            $invoiceId,
            $type,
            $amount,
            $addonId,
            $domain
        );
    }

    /**
     * @param array<int, string> $addons the archiving add-ons the discount covers: id => domain
     */
    public static function agencyLine(int $invoiceId, string $whole, string $share, array $addons): string
    {
        [$list, $plural] = self::ourLines($addons, false);

        return sprintf(
            'Invoice %d: Agency Discount takes off %s on the invoice, %s of it from %s; '
                . 'Agency Discount\'s settings list the archiving add-on, so its discount covers %s',
            $invoiceId,
            $whole,
            $share,
            $list,
            $plural ? 'those lines' : 'that line'
        );
    }

    /**
     * The Monero discount line (XMRDirect) beside the add-ons' lines.
     *
     * @param array<int, string> $addons id => domain
     */
    public static function moneroLine(int $invoiceId, string $whole, string $share, array $addons, bool $storage, bool $archiving = true): string
    {
        return sprintf(
            'Invoice %d: a line of type XmrDirectDiscount takes off %s on the invoice, %s of it from %s; '
                . 'it is a percentage of every line but the domains',
            $invoiceId,
            $whole,
            $share,
            self::ourLines($addons, $storage, $archiving)[0]
        );
    }

    /**
     * Another negative line beside the add-ons' lines, whose share of them
     * is not known.
     *
     * @param array<int, string> $addons id => domain
     */
    public static function otherNegativeLine(int $invoiceId, string $type, string $whole, string $upTo, array $addons, bool $storage, bool $archiving = true): string
    {
        [$list, $plural] = self::ourLines($addons, $storage, $archiving);

        return sprintf(
            'Invoice %d: %s takes off %s on the invoice beside %s; how much of it falls on %s is not known, so up to %s is listed',
            $invoiceId,
            $type === '' ? 'a line with no type' : 'a line of type ' . self::oneLine($type),
            $whole,
            $list,
            $plural ? 'those lines' : 'that line',
            $upTo
        );
    }

    /**
     * "the archiving line of add-on 201 (example.test)", "the archiving
     * lines of add-ons 201 (...) and 202 (...)", "the archiving and storage
     * lines of add-on 201 (...)", and whether that is more than one line.
     *
     * @param array<int, string> $addons id => domain
     * @return array{0: string, 1: bool}
     */
    private static function ourLines(array $addons, bool $storage, bool $archiving = true): array
    {
        $named = [];
        foreach ($addons as $addonId => $domain) {
            $named[] = sprintf('%d (%s)', $addonId, $domain);
        }
        $plural = ($storage && $archiving) || count($named) > 1;
        $which = count($named) === 1
            ? 'add-on ' . $named[0]
            : 'add-ons ' . implode(', ', array_slice($named, 0, -1)) . ' and ' . $named[count($named) - 1];

        return [
            match (true) {
                $storage && $archiving => 'the archiving and storage lines of ',
                $storage => $plural ? 'the storage lines of ' : 'the storage line of ',
                default => $plural ? 'the archiving lines of ' : 'the archiving line of ',
            } . $which,
            $plural,
        ];
    }

    public static function suspendedTooLong(int $addonId, string $domain, int $days, int $terminationDays, ?string $amount, bool $daysSet = true): string
    {
        return sprintf(
            '%s of add-on %d has been Suspended for %d days, past %s + 2 - %s',
            $domain,
            $addonId,
            $days,
            $daysSet ? sprintf('Termination Days (%d)', $terminationDays) : sprintf('%d days (Termination Days is not set)', $terminationDays),
            $amount === null ? 'its archive is kept while nothing is billed' : $amount . ' a month of storage kept while nothing is billed'
        );
    }

    public static function terminationDaysUnset(string $setting, string $value, int $days): string
    {
        return sprintf(
            'WHMCS\'s automation setting %s is "%s", not a number of days: add-ons Suspended for longer than %d days + 2 are listed as not ended',
            $setting,
            $value,
            $days
        );
    }

    public static function activeNotArchiving(int $addonId, string $domain, string $state, string $amount, string $cycle): string
    {
        return sprintf(
            '%s of add-on %d is Active in WHMCS but its archive is %s in Plesk - %s %s billed for archiving that is not running',
            $domain,
            $addonId,
            $state,
            $amount,
            self::perCycle($cycle)
        );
    }

    public static function activeFrozen(int $addonId, string $domain, string $amount, string $cycle): string
    {
        return sprintf(
            '%s of add-on %d is Active in WHMCS but frozen by the API in Plesk; the unfreeze is sent again - %s %s billed while frozen',
            $domain,
            $addonId,
            $amount,
            self::perCycle($cycle)
        );
    }

    public static function suspendedNotFrozen(int $addonId, string $domain, bool $resent): string
    {
        return sprintf(
            '%s of add-on %d is Suspended in WHMCS but not frozen by the API in Plesk%s',
            $domain,
            $addonId,
            $resent ? '; the freeze is sent again' : ''
        );
    }

    public static function endedStillOn(int $addonId, string $domain, string $status, bool $resent): string
    {
        return sprintf(
            '%s of add-on %d is %s in WHMCS but still archived in Plesk%s',
            $domain,
            $addonId,
            $status,
            $resent ? '; the end is sent again' : ''
        );
    }

    public static function adminOverrides(int $addonId, string $domain, string $status, string $state): string
    {
        return sprintf(
            '%s of add-on %d: the Plesk administrator\'s switch keeps it %s while WHMCS has the add-on %s',
            $domain,
            $addonId,
            $state,
            $status
        );
    }

    public static function serverDiffers(int $addonId, string $domain, int $bindingServer, int $parentServer, int $serviceId): string
    {
        return sprintf(
            '%s of add-on %d is bound on Relical server record %d, but its hosting service %d is on the server of Relical server record %d '
            . '(the service was moved to another Plesk server)',
            $domain,
            $addonId,
            $bindingServer,
            $serviceId,
            $parentServer
        );
    }

    public static function usageUnread(int $serverId, string $why): string
    {
        return sprintf(
            'The usage of Relical server record %d could not be read (%s); its domains were not compared today',
            $serverId,
            self::oneLine($why)
        );
    }

    public static function intentOpen(int $addonId, string $domain, string $desired, string $since, ?string $lastError): string
    {
        return sprintf(
            'The Plesk state "%s" of add-on %d (%s) is not confirmed since %s%s',
            $desired,
            $addonId,
            $domain,
            $since,
            $lastError === null || $lastError === '' ? '' : ': ' . self::oneLine($lastError)
        );
    }

    public static function setting(string $problem): string
    {
        return self::oneLine($problem);
    }

    public static function quantity(int $addonId, int $qty): string
    {
        return sprintf('Add-on %d has a quantity of %d: one Email archiving add-on archives one domain', $addonId, $qty);
    }

    public static function refusedCycle(int $addonId, string $cycle): string
    {
        return sprintf('Add-on %d is billed %s: its storage needs a recurring billing cycle', $addonId, $cycle);
    }

    public static function paused(): string
    {
        return 'Billing is paused: no storage line, catch-up, final charge or recovery fee is raised until "Pause billing" is '
            . 'switched off; nothing planned is lost.';
    }

    // ---- the mail ----------------------------------------------------

    /**
     * The subject of the day's mail.
     */
    public static function subject(int $count, string $day): string
    {
        return sprintf('%s, %s: %d %s', self::SUBJECT, $day, $count, $count === 1 ? 'difference' : 'differences');
    }

    /**
     * The mail's text: when billing is paused, that first; then each group
     * in the order of D4, its title before its first line, one line per
     * difference, a blank line between groups.
     *
     * @param list<array{group: int, line: string}> $lines in the order to be mailed
     */
    public static function body(array $lines, bool $paused): string
    {
        $out = [];
        if ($paused) {
            $out[] = self::paused();
            $out[] = '';
        }
        $current = null;
        foreach ($lines as ['group' => $group, 'line' => $line]) {
            $line = self::oneLine($line);
            if ($group !== $current) {
                if ($current !== null) {
                    $out[] = '';
                }
                $out[] = self::title($group) . ': ' . $line;
                $current = $group;
                continue;
            }
            $out[] = $line;
        }

        return rtrim(implode("\n", $out)) . "\n";
    }

    /** A stored detail on one line, bounded. */
    public static function oneLine(string $text): string
    {
        $text = trim((string) preg_replace('/\s+/u', ' ', $text));
        if (preg_match('//u', $text) !== 1) {
            $text = (string) preg_replace('/[\x80-\xFF]/', '?', $text);
        }
        if (preg_match('/^.{' . self::MAX_DETAIL_CHARS . '}(?=.)/su', $text, $cut) === 1) {
            return $cut[0] . '…';
        }

        return $text;
    }
}
