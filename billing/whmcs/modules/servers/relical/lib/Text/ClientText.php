<?php

// SPDX-License-Identifier: GPL-3.0-or-later

declare(strict_types=1);

namespace WHMCS\Module\Server\Relical\Text;

use WHMCS\Module\Server\Relical\Whmcs\DateFormat;

/**
 * Every string a client reads: on an invoice or a billable item (plan
 * D3.3, "Text the client reads"): what the line is for, the domain, the
 * space and the days, in WHMCS's configured date format; and on the
 * service's panel and the client page (plan D6): the domain, its state,
 * the space, the price before ordering, and what to do next. Nothing else:
 * no company name, no tax wording, no rule or mechanism behind an amount.
 * The client area prints no English of its own: every word comes from here.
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

    // ---- the service's panel and the client page (plan D6) ----

    public const CYCLES = [
        'Monthly' => 'a month',
        'Quarterly' => 'every 3 months',
        'Semi-Annually' => 'every 6 months',
        'Annually' => 'a year',
        'Biennially' => 'every 2 years',
        'Triennially' => 'every 3 years',
    ];

    public function title(): string
    {
        return 'Email archiving';
    }

    public function noDomainYet(): string
    {
        return 'No domain chosen yet';
    }

    public function statusActive(): string
    {
        return 'Active';
    }

    public function statusSuspended(): string
    {
        return 'Suspended';
    }

    public function statusAwaitingDomain(): string
    {
        return 'Awaiting your choice of domain';
    }

    public function statusAwaitingActivation(): string
    {
        return 'Awaiting activation';
    }

    /** `Space used: 141.7 GB, billed as 200 GB` */
    public function spaceUsed(string $usedGb, string $billedGb): string
    {
        return sprintf('Space used: %s GB, billed as %s GB', $usedGb, $billedGb);
    }

    public function ownStorage(): string
    {
        return 'Stored on your own storage';
    }

    public function notMeasured(): string
    {
        return 'Space used: not measured yet';
    }

    public function lastArchived(string $day): string
    {
        return 'Last archived: ' . $this->dates->format($day);
    }

    public function notArchivedYet(): string
    {
        return 'Last archived: not yet';
    }

    public function manage(): string
    {
        return 'Manage archiving and restore mail in your control panel';
    }

    public function chooseDomain(): string
    {
        return 'Choose the domain';
    }

    public function archiveAnother(): string
    {
        return 'Archive another domain';
    }

    public function backToService(): string
    {
        return 'Back to the service';
    }

    /** `Choose a domain of example.test to archive.` */
    public function orderIntro(string $serviceDomain): string
    {
        return sprintf('Choose a domain of %s to archive.', self::domain($serviceDomain));
    }

    /**
     * The price a buyer needs, in the client's currency:
     * `R60.00 a month for each domain, plus R10.00 a month for every 100 GB
     * the archive uses on our storage, at least 100 GB; nothing extra on
     * your own storage.` A setup fee, when the add-on has one, is named.
     */
    public function price(string $base, string $cycle, ?string $setup, string $storage, string $blockGb, ?string $minimumGb): string
    {
        $words = self::CYCLES[$cycle] ?? throw new \InvalidArgumentException('No wording for the cycle ' . $cycle);

        return sprintf(
            '%s %s for each domain%s, plus %s a month for every %s GB the archive uses on our storage%s; nothing extra on your own storage.',
            $base,
            $words,
            $setup === null ? '' : sprintf(' and a one-time setup fee of %s', $setup),
            $storage,
            $blockGb,
            $minimumGb === null ? '' : sprintf(', at least %s GB', $minimumGb),
        );
    }

    public function order(): string
    {
        return 'Order';
    }

    public function acceptTerms(): string
    {
        return 'I have read and agree to the Terms of Service';
    }

    /** `No other domain of example.test can be archived.` */
    public function noDomains(string $serviceDomain): string
    {
        return sprintf('No other domain of %s can be archived.', self::domain($serviceDomain));
    }

    public function chooseIntro(): string
    {
        return 'Choose the domain this email archiving add-on archives.';
    }

    public function choose(): string
    {
        return 'Choose';
    }

    /** `Your order for example.test is placed. Archiving starts once its invoice is paid.` */
    public function ordered(string $domain): string
    {
        return sprintf('Your order for %s is placed. Archiving starts once its invoice is paid.', self::domain($domain));
    }

    public function viewInvoice(): string
    {
        return 'View the invoice';
    }

    /** `example.test is chosen. Archiving starts once the add-on is paid for.` */
    public function chosen(string $domain): string
    {
        return sprintf('%s is chosen. Archiving starts once the add-on is paid for.', self::domain($domain));
    }

    public function notFound(): string
    {
        return 'This service was not found.';
    }

    public function notAvailable(): string
    {
        return 'Email archiving cannot be ordered for this service here. Please contact support.';
    }

    public function domainUnavailable(): string
    {
        return 'That domain cannot be archived from here. Please choose another.';
    }

    public function termsRequired(): string
    {
        return 'Please accept the Terms of Service to order.';
    }

    public function busy(): string
    {
        return 'Too many requests. Please try again in a minute.';
    }

    public function failed(): string
    {
        return 'Your request could not be completed. Please try again later or contact support.';
    }

    public function expired(): string
    {
        return 'Your session has expired. Please try again.';
    }

    public function nothingToChoose(): string
    {
        return 'This add-on needs no choice of domain.';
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
