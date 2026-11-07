<?php

// SPDX-License-Identifier: GPL-3.0-or-later

declare(strict_types=1);

namespace WHMCS\Module\Server\Relical\Client;

use WHMCS\Module\Server\Relical\Support\DifferenceRecorder;

/**
 * What the client page tells the administrator: one activity log line per
 * order, and every failure and every order whose domain could not be
 * chosen recorded for the reconciliation. The client reads none of it
 * (ClientText holds what the client reads), so the page's own classes hold
 * no text of their own.
 */
final class PageLog
{
    /** A domain an order could not be given (D4 group 8, Domains). */
    public const GROUP_DOMAINS = 8;

    /** An error the page met (D4 group 14). */
    public const GROUP_ERRORS = 14;

    public const SERVER = 'could not find the Plesk server';
    public const SUBSCRIPTION = 'could not read the Plesk subscription';
    public const CHOICE = 'could not choose the domain';
    public const ORDER = 'could not order the archiving add-on';

    /** @var \Closure(string): void */
    private readonly \Closure $activity;

    /** @param (\Closure(string): void)|null $activity logActivity by default */
    public function __construct(private readonly DifferenceRecorder $differences, ?\Closure $activity = null)
    {
        $this->activity = $activity ?? static function (string $message): void {
            if (function_exists('logActivity')) {
                logActivity($message);
            }
        };
    }

    /** A failure the client is told only that the request failed about; never throws. */
    public function failed(int $clientId, int $serviceId, string $what, string $why, ?int $addonId = null): void
    {
        $detail = sprintf(
            'Client page of client %d, service %d%s: %s: %s',
            $clientId,
            $serviceId,
            $addonId === null ? '' : ', add-on ' . $addonId,
            $what,
            $why
        );
        try {
            ($this->activity)('Relical for WHMCS: ' . $detail);
            $this->differences->record(self::GROUP_ERRORS, 'client-page-error', $detail, $addonId);
        } catch (\Throwable) {
            // The client still gets an answer.
        }
    }

    /** @param list<int> $addonIds */
    public function ordered(int $clientId, int $serviceId, string $domain, array $addonIds, ?int $invoiceId): void
    {
        ($this->activity)(sprintf(
            'Relical for WHMCS: client %d ordered email archiving for %s on service %d (add-on %s, invoice %s)',
            $clientId,
            $domain,
            $serviceId,
            $addonIds === [] ? 'none' : implode(', ', $addonIds),
            $invoiceId === null ? 'none' : (string) $invoiceId
        ));
    }

    /**
     * An order placed whose domain is not chosen for its addon: AddOrder
     * answered other than one addon, or the choice was refused.
     *
     * @param list<int> $addonIds
     */
    public function unbound(int $clientId, int $serviceId, string $domain, array $addonIds, ?int $addonId, ?string $why): void
    {
        $this->differences->record(self::GROUP_DOMAINS, 'order-unbound', $addonId === null
            ? sprintf(
                'The order of client %d for %s on service %d returned add-on ids [%s], not one add-on: choose its domain on the module page',
                $clientId,
                $domain,
                $serviceId,
                implode(', ', $addonIds)
            )
            : sprintf(
                '%s, ordered by client %d as add-on %d, could not be chosen for it (%s): choose its domain on the module page',
                $domain,
                $clientId,
                $addonId,
                (string) $why
            ), $addonId);
    }

    public static function refused(string $operation, string $name, string $why): string
    {
        return sprintf('Plesk refused %s for %s: %s', $operation, $name, $why);
    }

    public static function addOrderRefused(?string $message): string
    {
        return 'AddOrder answered: ' . ($message ?? 'no message');
    }
}
