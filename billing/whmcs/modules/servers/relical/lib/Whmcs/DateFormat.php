<?php

// SPDX-License-Identifier: GPL-3.0-or-later

declare(strict_types=1);

namespace WHMCS\Module\Server\Relical\Whmcs;

use WHMCS\Module\Server\Relical\Billing\Day;

/**
 * WHMCS's configured date format (tblconfiguration `DateFormat`, for
 * example DD/MM/YYYY; plan 5.2), used both to write the dates of the
 * storage lines and to read the period at the end of an addon's own line
 * ("... (01/11/2026 - 30/11/2026)", plan D3.3).
 *
 * The format is made of DD, MM and YYYY joined by one separator. A format
 * this class does not know writes days as YYYY-MM-DD and reads none, so a
 * line whose period cannot be read is billed by its due date instead
 * (InvoiceCharger), never by a guess.
 */
final class DateFormat
{
    private const ISO = 'Y-m-d';

    private function __construct(private readonly ?string $php)
    {
    }

    public static function of(?string $whmcsFormat): self
    {
        $format = strtoupper(trim((string) $whmcsFormat));
        if (preg_match('/^(DD|MM|YYYY)([\/.\-])(DD|MM|YYYY)\2(DD|MM|YYYY)$/D', $format, $m) !== 1) {
            return new self(null);
        }
        $parts = [$m[1], $m[3], $m[4]];
        sort($parts);
        if ($parts !== ['DD', 'MM', 'YYYY']) {
            return new self(null);
        }
        $map = ['DD' => 'd', 'MM' => 'm', 'YYYY' => 'Y'];

        return new self($map[$m[1]] . $m[2] . $map[$m[3]] . $m[2] . $map[$m[4]]);
    }

    public static function fromWhmcs(Repository $whmcs): self
    {
        return self::of($whmcs->configuration('DateFormat'));
    }

    public function known(): bool
    {
        return $this->php !== null;
    }

    /** A day (YYYY-MM-DD) as WHMCS shows it. */
    public function format(string $day): string
    {
        $date = \DateTimeImmutable::createFromFormat('!' . self::ISO, Day::check($day), new \DateTimeZone('UTC'));
        if ($date === false) {
            throw new \InvalidArgumentException('Not a calendar day: "' . $day . '"');
        }

        return $date->format($this->php ?? self::ISO);
    }

    /**
     * A date as WHMCS shows it, as a day (YYYY-MM-DD); null when it is not
     * exactly a date in this format.
     */
    public function parse(string $text): ?string
    {
        if ($this->php === null) {
            return null;
        }
        $date = \DateTimeImmutable::createFromFormat('!' . $this->php, $text, new \DateTimeZone('UTC'));
        if ($date === false || $date->format($this->php) !== $text) {
            return null;
        }

        return $date->format(self::ISO);
    }

    /**
     * The period an addon's invoice line names at the end of its
     * description, "(start - end)", as two days; null when there is none
     * in this format, or it ends before it starts.
     *
     * @return array{0: string, 1: string}|null
     */
    public function period(string $description): ?array
    {
        if (preg_match('/\(\s*([^()\s]+)\s+-\s+([^()\s]+)\s*\)\s*$/D', $description, $m) !== 1) {
            return null;
        }
        $start = $this->parse($m[1]);
        $end = $this->parse($m[2]);
        if ($start === null || $end === null || strcmp($start, $end) > 0) {
            return null;
        }

        return [$start, $end];
    }
}
