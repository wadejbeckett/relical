<?php

declare(strict_types=1);

namespace Noiz\Relical;

use InvalidArgumentException;

/**
 * Who may use the customer email archive screens (ArchiveController) for
 * which subscription (design 8.3, contract 4.6 "Who the client is").
 *
 * The "Email archive" button carries a `dom_id` (or `site_id`) from the
 * request, which the viewer controls, so nothing is trusted until these
 * checks pass, in this order:
 *
 * 1. the id is a positive number;
 * 2. the viewer may access that domain (Plesk grants the subscription's
 *    owner and the reseller who owns that customer; additional users are
 *    refused, as for the restore screens) and holds PERMISSION for it;
 * 3. the domain resolves to its subscription (webspace), and the screens
 *    act on that subscription, never on the domain the request named;
 * 4. the viewer may access the subscription and holds PERMISSION for it;
 * 5. its name is a valid subscription name (never `_server`).
 *
 * Changing the settings also needs SETTINGS_PERMISSION on the
 * subscription (subscription-settings.php checks it again as root).
 * Administrators pass every check. Unlike the restore screens, the plan's
 * backup coverage plays no part: archiving is switched on per domain
 * (4.6), and which domains are archived is read by the screens, not here.
 *
 * Pure: the Plesk session and domain lookups come in as callables.
 */
final class ArchiveAccess
{
    public const NO_DOMAIN = 'no-domain';
    public const NO_ACCESS = 'no-access';
    public const BAD_NAME = 'bad-name';

    /** The archive pages (overview, restore). Declared by Modules_Relical_Permissions. */
    public const PERMISSION = 'relical_archive';
    /** The archive settings page. Declared by Modules_Relical_Permissions. */
    public const SETTINGS_PERMISSION = SubscriptionSettings::PERMISSION;

    private ?string $subscription;
    private ?string $subscriptionId;
    private ?string $refusal;
    private bool $admin;
    private bool $settings;

    private function __construct(?string $subscription, ?string $subscriptionId, ?string $refusal, bool $admin, bool $settings)
    {
        $this->subscription = $subscription;
        $this->subscriptionId = $subscriptionId;
        $this->refusal = $refusal;
        $this->admin = $admin;
        $this->settings = $settings;
    }

    /**
     * @param callable(int): bool         $hasAccess     pm_Client::hasAccessToDomain
     * @param callable(int, string): bool $hasPermission whether the viewer holds the permission for the domain (false when that cannot be asked)
     * @param callable(int): ?array{id: int, name: string} $subscriptionOf the subscription a domain id belongs to (itself for a main domain), null when there is no such domain
     */
    public static function decide(bool $isAdmin, callable $hasAccess, callable $hasPermission, int $domainId, callable $subscriptionOf): self
    {
        if ($domainId <= 0) {
            return new self(null, null, self::NO_DOMAIN, $isAdmin, false);
        }
        if (!$isAdmin && ($hasAccess($domainId) !== true || $hasPermission($domainId, self::PERMISSION) !== true)) {
            return new self(null, null, self::NO_ACCESS, false, false);
        }
        $subscription = $subscriptionOf($domainId);
        $id = is_array($subscription) ? (int) ($subscription['id'] ?? 0) : 0;
        if ($id <= 0) {
            return new self(null, null, self::NO_DOMAIN, $isAdmin, false);
        }
        // Asked of the subscription too: of a subdomain's domain object,
        // Plesk may answer a permission's default.
        if (!$isAdmin && ($hasAccess($id) !== true || $hasPermission($id, self::PERMISSION) !== true)) {
            return new self(null, null, self::NO_ACCESS, false, false);
        }
        $name = (string) ($subscription['name'] ?? '');
        try {
            Command::domain($name);
        } catch (InvalidArgumentException $e) {
            return new self(null, null, self::BAD_NAME, $isAdmin, false);
        }
        $settings = $isAdmin || $hasPermission($id, self::SETTINGS_PERMISSION) === true;

        return new self($name, (string) $id, null, $isAdmin, $settings);
    }

    public function allowed(): bool
    {
        return $this->refusal === null;
    }

    /** Why the viewer was refused (one of the constants), or null. */
    public function refusal(): ?string
    {
        return $this->refusal;
    }

    /** The subscription the screens act on; null when refused. */
    public function subscription(): ?string
    {
        return $this->subscription;
    }

    /** The subscription's Plesk id (as the settings files are named); null when refused. */
    public function subscriptionId(): ?string
    {
        return $this->subscriptionId;
    }

    /** Whether the viewer may change the archive settings (SETTINGS_PERMISSION). */
    public function maySettings(): bool
    {
        return $this->allowed() && $this->settings;
    }

    public function isAdmin(): bool
    {
        return $this->admin;
    }
}
