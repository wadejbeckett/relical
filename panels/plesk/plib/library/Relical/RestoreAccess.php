<?php

declare(strict_types=1);

namespace Noiz\Relical;

use InvalidArgumentException;

/**
 * Who may use the customer restore screens for which subscription.
 *
 * The restore button carries a `dom_id` (or `site_id`) from the request,
 * which the viewer controls, so nothing is trusted until these checks pass,
 * in this order:
 *
 * 1. the id is a positive number;
 * 2. the viewer may access that domain and holds the PERMISSION for it
 *    (before the subscription is even looked up);
 * 3. the domain resolves to its subscription (webspace), and the restore
 *    acts on that subscription, never on the domain the request named;
 * 4. the viewer may access the subscription as well;
 * 5. its name is a valid subscription name (never `_server`, which holds
 *    the Plesk configuration and is the administrator's alone);
 * 6. the subscription is covered (Coverage). A customer whose plan does
 *    not include Relical is refused with NOT_COVERED, so the screen can say
 *    so plainly; an administrator may act on any subscription with every
 *    unit, since older backups can outlive the plan item.
 * 7. a subscription without web hosting (a mail-only customer) has no
 *    home directory to restore website files or databases into, so those
 *    units are taken away from everyone, administrators included, and the
 *    screens say so (withoutHosting()); mail stays.
 *
 * Pure: the Plesk session and domain lookups come in as callables.
 */
final class RestoreAccess
{
    public const NO_DOMAIN = 'no-domain';
    public const NO_ACCESS = 'no-access';
    public const BAD_NAME = 'bad-name';
    public const NOT_COVERED = 'not-covered';

    /** Declared by Modules_Relical_Permissions (plib/hooks/Permissions.php). */
    public const PERMISSION = 'relical_restore';

    private ?string $subscription;
    /** @var list<string> */
    private array $features;
    private ?string $refusal;
    private bool $admin;
    private bool $covered;
    /** @var list<string> */
    private array $withoutHosting;

    /**
     * @param list<string> $features
     * @param list<string> $withoutHosting
     */
    private function __construct(?string $subscription, array $features, ?string $refusal, bool $admin, bool $covered = false, array $withoutHosting = [])
    {
        $this->subscription = $subscription;
        $this->features = $features;
        $this->refusal = $refusal;
        $this->admin = $admin;
        $this->covered = $covered;
        $this->withoutHosting = $withoutHosting;
    }

    /**
     * Files and databases need the subscription's home directory: without
     * web hosting they are taken out of $features and returned as the
     * second element, so the screens can say why.
     *
     * @param list<string> $features
     * @return array{0: list<string>, 1: list<string>}
     */
    private static function hostingOnly(array $features, bool $hosting): array
    {
        if ($hosting) {
            return [$features, []];
        }
        $web = [Coverage::FEATURE_FILES, Coverage::FEATURE_DB];

        return [array_values(array_diff($features, $web)), array_values(array_intersect($features, $web))];
    }

    /**
     * @param callable(int): bool $hasAccess pm_Client::hasAccessToDomain
     * @param callable(int): bool $hasPermission whether the viewer holds PERMISSION for the domain
     *        (pm_Client::hasPermission; false when that cannot be asked)
     * @param callable(int): ?array{id: int, name: string, plan_items: list<string>, hosting?: bool} $webspaceOf
     *        the subscription a domain id belongs to (itself for a main
     *        domain), or null when there is no such domain; `hosting`
     *        false for a subscription without web hosting (missing: hosted)
     * @param string $scope the Settings scope (Coverage::SCOPE_*)
     */
    public static function decide(bool $isAdmin, callable $hasAccess, callable $hasPermission, int $domainId, callable $webspaceOf, string $scope): self
    {
        if ($domainId <= 0) {
            return self::refuse(self::NO_DOMAIN, $isAdmin);
        }
        if (!$isAdmin && ($hasAccess($domainId) !== true || $hasPermission($domainId) !== true)) {
            return self::refuse(self::NO_ACCESS, $isAdmin);
        }
        $webspace = $webspaceOf($domainId);
        if (!is_array($webspace) || (int) ($webspace['id'] ?? 0) <= 0) {
            return self::refuse(self::NO_DOMAIN, $isAdmin);
        }
        // The permission is checked on the subscription too: asked of a
        // subdomain's domain object, Plesk may answer its default.
        if (!$isAdmin && ($hasAccess((int) $webspace['id']) !== true || $hasPermission((int) $webspace['id']) !== true)) {
            return self::refuse(self::NO_ACCESS, $isAdmin);
        }
        $name = (string) ($webspace['name'] ?? '');
        try {
            Command::domain($name);
        } catch (InvalidArgumentException $e) {
            return self::refuse(self::BAD_NAME, $isAdmin);
        }

        try {
            $features = Coverage::restoreFeatures($scope, array_values(array_map('strval', (array) ($webspace['plan_items'] ?? []))));
        } catch (InvalidArgumentException $e) {
            $features = []; // an unknown scope covers nothing
        }
        $hosting = ($webspace['hosting'] ?? true) !== false;
        if ($isAdmin) {
            [$units, $withoutHosting] = self::hostingOnly(Coverage::ALL_FEATURES, $hosting);

            return new self($name, $units, null, true, $features !== [], $withoutHosting);
        }
        if ($features === []) {
            return new self($name, [], self::NOT_COVERED, false);
        }
        [$units, $withoutHosting] = self::hostingOnly($features, $hosting);

        return new self($name, $units, null, false, true, $withoutHosting);
    }

    private static function refuse(string $reason, bool $isAdmin): self
    {
        return new self(null, [], $reason, $isAdmin);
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

    /**
     * The subscription the restore acts on. Set when allowed, and also for
     * NOT_COVERED (so the page can name it); null for every other refusal.
     */
    public function subscription(): ?string
    {
        return $this->subscription;
    }

    /** @return list<string> the units the viewer may restore (mail, files, db) */
    public function features(): array
    {
        return $this->features;
    }

    /**
     * The units the viewer would have but for the subscription having no
     * web hosting (files and db, as far as the plan or an administrator
     * allows them); empty for a hosted subscription.
     *
     * @return list<string>
     */
    public function withoutHosting(): array
    {
        return $this->withoutHosting;
    }

    public function may(string $unit): bool
    {
        return $this->allowed() && in_array($unit, $this->features, true);
    }

    /**
     * Whether the subscription's plan includes Relical (the "Backups"
     * button is shown only then, also to an administrator).
     */
    public function covered(): bool
    {
        return $this->covered;
    }

    public function isAdmin(): bool
    {
        return $this->admin;
    }
}
