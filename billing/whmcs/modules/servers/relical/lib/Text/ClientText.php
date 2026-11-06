<?php

// SPDX-License-Identifier: GPL-3.0-or-later

declare(strict_types=1);

namespace WHMCS\Module\Server\Relical\Text;

use WHMCS\Module\Server\Relical\Whmcs\DateFormat;

/**
 * Every string a client reads on an invoice or a billable item (plan
 * D3.3, "Text the client reads"): what the line is for, the domain, the
 * space and the days, in WHMCS's configured date format. Nothing else: no
 * company name, no tax wording, no rule or mechanism behind the amount.
 */
final class ClientText
{
    public function __construct(private readonly DateFormat $dates)
    {
    }

    /**
     * The space of $blocks blocks of $blockBytes bytes in decimal GB, as the
     * settings give block sizes in whole GB.
     */
    public static function gb(int $blocks, int $blockBytes): int
    {
        if ($blocks < 0 || $blockBytes < 1) {
            throw new \InvalidArgumentException('Blocks and block size cannot be negative');
        }

        return intdiv($blocks * $blockBytes, 1_000_000_000);
    }

    /** `Email archiving storage for example.test: 200 GB, 03/12/2026 - 02/01/2027` */
    public function advance(string $domain, int $gb, string $from, string $to): string
    {
        return sprintf(
            'Email archiving storage for %s: %d GB, %s - %s',
            self::domain($domain),
            $gb,
            $this->dates->format($from),
            $this->dates->format($to),
        );
    }

    /**
     * Top-up and catch-up:
     * `Email archiving storage for example.test: additional 100 GB used, 03/11/2026 - 02/12/2026`
     */
    public function additional(string $domain, int $gb, string $from, string $to): string
    {
        return sprintf(
            'Email archiving storage for %s: additional %d GB used, %s - %s',
            self::domain($domain),
            $gb,
            $this->dates->format($from),
            $this->dates->format($to),
        );
    }

    /** `Email archiving storage for example.test: additional 100 GB used to 26/07/2027` */
    public function final(string $domain, int $gb, string $to): string
    {
        return sprintf(
            'Email archiving storage for %s: additional %d GB used to %s',
            self::domain($domain),
            $gb,
            $this->dates->format($to),
        );
    }

    /**
     * A final charge over several months, one part per run of months that
     * charged the same extra space, so the amount follows from the text:
     * `Email archiving storage for example.test: additional 200 GB a month used from 03/02/2027 to 28/03/2027`
     *
     * @param non-empty-list<array{0: int, 1: string, 2: string, 3: int}> $runs [GB, first day, last day, months]
     */
    public function finalMonths(string $domain, array $runs): string
    {
        $parts = [];
        foreach ($runs as [$gb, $from, $to, $months]) {
            $parts[] = sprintf(
                'additional %d GB%s used from %s to %s',
                $gb,
                $months > 1 ? ' a month' : '',
                $this->dates->format($from),
                $this->dates->format($to),
            );
        }

        return sprintf('Email archiving storage for %s: %s', self::domain($domain), implode('; ', $parts));
    }

    /** `Email archive recovery for old.example.test` */
    public function recovery(string $domain): string
    {
        return sprintf('Email archive recovery for %s', self::domain($domain));
    }

    private static function domain(string $domain): string
    {
        $domain = trim((string) preg_replace('/[\x00-\x1F\x7F]+/', '', $domain));
        if ($domain === '') {
            throw new \InvalidArgumentException('A storage line names its domain');
        }

        return $domain;
    }
}
