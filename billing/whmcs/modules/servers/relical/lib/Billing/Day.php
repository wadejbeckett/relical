<?php

// SPDX-License-Identifier: GPL-3.0-or-later

declare(strict_types=1);

namespace WHMCS\Module\Server\Relical\Billing;

/**
 * A calendar day of the WHMCS installation, as a "YYYY-MM-DD" string.
 *
 * Readings, slots and the span are days (plan D3.1, D3.2): a reading's day is
 * the installation's local date of its measured time, and a slot runs from
 * the start of one local day to the end of another. Strings of this form
 * compare in calendar order, so the rest of the billing code compares them
 * with strcmp; this class does the arithmetic, in UTC, where every day has
 * 24 hours.
 */
final class Day
{
    private function __construct()
    {
    }

    /**
     * The WHMCS installation's time zone: PHP's configured zone of the
     * process WHMCS runs in (plan D3.1).
     */
    public static function installationZone(): \DateTimeZone
    {
        return new \DateTimeZone(date_default_timezone_get());
    }

    /**
     * The day itself, after checking it is a real calendar day.
     *
     * @throws \InvalidArgumentException for anything else
     */
    public static function check(string $day): string
    {
        if (preg_match('/^([0-9]{4})-([0-9]{2})-([0-9]{2})$/D', $day, $m) !== 1
            || !checkdate((int) $m[2], (int) $m[3], (int) $m[1])) {
            throw new \InvalidArgumentException('Not a calendar day: "' . $day . '"');
        }

        return $day;
    }

    /**
     * The local date of a moment in the installation's time zone.
     */
    public static function of(\DateTimeInterface $moment, \DateTimeZone $zone): string
    {
        return \DateTimeImmutable::createFromInterface($moment)->setTimezone($zone)->format('Y-m-d');
    }

    /**
     * The first moment of a day in the installation's time zone.
     */
    public static function startOf(string $day, \DateTimeZone $zone): \DateTimeImmutable
    {
        $start = \DateTimeImmutable::createFromFormat('!Y-m-d', self::check($day), $zone);
        if ($start === false) {
            throw new \InvalidArgumentException('Not a calendar day: "' . $day . '"');
        }

        return $start;
    }

    public static function addDays(string $day, int $days): string
    {
        $date = self::utc($day);
        $interval = new \DateInterval('P' . abs($days) . 'D');

        return ($days < 0 ? $date->sub($interval) : $date->add($interval))->format('Y-m-d');
    }

    /**
     * Whole days from $from to $to: negative when $to is earlier.
     */
    public static function between(string $from, string $to): int
    {
        $diff = self::utc($from)->diff(self::utc($to));
        $days = $diff->days;
        if ($days === false) {
            throw new \LogicException('No day count between ' . $from . ' and ' . $to);
        }

        return $diff->invert === 1 ? -$days : $days;
    }

    public static function lastOfMonth(int $year, int $month): int
    {
        if ($month < 1 || $month > 12) {
            throw new \InvalidArgumentException('Not a month: ' . $month);
        }

        return (int) self::utc(sprintf('%04d-%02d-01', $year, $month))->format('t');
    }

    public static function isLastOfMonth(string $day): bool
    {
        [$year, $month, $date] = self::parts($day);

        return $date === self::lastOfMonth($year, $month);
    }

    /**
     * @return array{int, int, int} year, month, day of month
     */
    public static function parts(string $day): array
    {
        self::check($day);

        return [(int) substr($day, 0, 4), (int) substr($day, 5, 2), (int) substr($day, 8, 2)];
    }

    public static function earlier(string $a, string $b): string
    {
        return strcmp($a, $b) <= 0 ? $a : $b;
    }

    public static function later(string $a, string $b): string
    {
        return strcmp($a, $b) >= 0 ? $a : $b;
    }

    private static function utc(string $day): \DateTimeImmutable
    {
        return self::startOf($day, new \DateTimeZone('UTC'));
    }
}
