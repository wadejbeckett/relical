<?php

declare(strict_types=1);

namespace Noiz\Relical;

use Throwable;

/**
 * What SettingsStore asks Plesk, as root, before it writes a settings
 * file: whether the subscription or domain is live and who owns it now,
 * and whether the login acting may change it. Every answer is checked
 * here, so a lookup that fails or answers something else reads as "no".
 *
 * fromPlesk() asks the SDK. It never calls pm_Domain::getPlanItems(),
 * which logs errors from other extensions' hooks on every call from the
 * command line (delta P1).
 */
final class SettingsPanel
{
    private const ID = '/^[1-9][0-9]{0,9}$/D';
    /** A domain GUID as AdminSubscriptionPanel reads it (lower case). */
    private const GUID = '/^[0-9a-f][0-9a-f-]{7,63}$/D';

    /** @var callable(string): ?array<string, mixed> */
    private $subscription;
    /** @var callable(string): ?array<string, mixed> */
    private $domain;
    /** @var callable(string): bool */
    private $isAdmin;
    /** @var callable(string, string): bool */
    private $mayManage;
    /** @var callable(string): ?array<string, mixed> */
    private $standing;

    /**
     * @param callable(string): ?array<string, mixed> $subscription id => {id, name, account_id}, null when there is none
     * @param callable(string): ?array<string, mixed> $domain       GUID => {id, guid, name, subscription_id, account_id}, null when there is none
     * @param callable(string): bool                  $isAdmin      whether the login is the administrator
     * @param callable(string, string): bool          $mayManage    whether the login may change the client settings of the subscription
     * @param callable(string): ?array<string, mixed> $standing     subscription id => {suspended, domains: list<{guid, main, suspended}>}, null when there is none
     */
    public function __construct(callable $subscription, callable $domain, callable $isAdmin, callable $mayManage, callable $standing)
    {
        $this->subscription = $subscription;
        $this->domain = $domain;
        $this->isAdmin = $isAdmin;
        $this->mayManage = $mayManage;
        $this->standing = $standing;
    }

    /** @return ?array{id: string, name: string, account_id: string} the live subscription */
    public function subscription(string $id): ?array
    {
        $found = self::ask(fn () => ($this->subscription)($id));
        if (!is_array($found)) {
            return null;
        }
        $out = [
            'id' => (string) ($found['id'] ?? ''),
            'name' => (string) ($found['name'] ?? ''),
            'account_id' => (string) ($found['account_id'] ?? ''),
        ];

        return $out['id'] === $id && CoreRules::validDomain($out['name']) && preg_match(self::ID, $out['account_id']) === 1 ? $out : null;
    }

    /** @return ?array{id: string, guid: string, name: string, subscription_id: string, account_id: string} the live domain with that GUID */
    public function domain(string $guid): ?array
    {
        $found = self::ask(fn () => ($this->domain)($guid));
        if (!is_array($found)) {
            return null;
        }
        $out = [
            'id' => (string) ($found['id'] ?? ''),
            'guid' => (string) ($found['guid'] ?? ''),
            'name' => (string) ($found['name'] ?? ''),
            'subscription_id' => (string) ($found['subscription_id'] ?? ''),
            'account_id' => (string) ($found['account_id'] ?? ''),
        ];
        foreach (['id', 'subscription_id', 'account_id'] as $key) {
            if (preg_match(self::ID, $out[$key]) !== 1) {
                return null;
            }
        }

        return $out['guid'] === $guid && CoreRules::validDomain($out['name']) ? $out : null;
    }

    /**
     * Whether Plesk has the subscription's webspace suspended, and each of
     * its domains with its GUID and its own suspension (amendment A3: a
     * suspension of the main domain, or of an archived domain, freezes the
     * subscription's archives too).
     *
     * @return ?array{suspended: bool, domains: list<array{guid: string, main: bool, suspended: bool}>}
     *         null when Plesk did not answer as it should
     */
    public function standing(string $id): ?array
    {
        $found = self::ask(fn () => ($this->standing)($id));
        if (!is_array($found) || !is_bool($found['suspended'] ?? null) || !is_array($found['domains'] ?? null) || !array_is_list($found['domains'])) {
            return null;
        }
        $domains = [];
        foreach ($found['domains'] as $domain) {
            if (!is_array($domain) || !is_string($domain['guid'] ?? null) || preg_match(self::GUID, $domain['guid']) !== 1
                || !is_bool($domain['main'] ?? null) || !is_bool($domain['suspended'] ?? null)) {
                return null;
            }
            $domains[] = ['guid' => $domain['guid'], 'main' => $domain['main'], 'suspended' => $domain['suspended']];
        }

        return ['suspended' => $found['suspended'], 'domains' => $domains];
    }

    public function isAdmin(string $login): bool
    {
        return self::ask(fn () => ($this->isAdmin)($login)) === true;
    }

    public function mayManage(string $login, string $subscriptionId): bool
    {
        return self::ask(fn () => ($this->mayManage)($login, $subscriptionId)) === true;
    }

    public static function fromPlesk(): self
    {
        $owner = static fn (object $domain): string => (string) $domain->getClient()->getId();
        $subscriptionOf = static function (object $domain): string {
            $webspace = (int) $domain->getProperty('webspace_id');

            return (string) ($webspace > 0 ? $webspace : (int) $domain->getId());
        };

        return new self(
            static function (string $id) use ($owner): ?array {
                $domain = \pm_Domain::getByDomainId((int) $id);
                $webspace = (int) $domain->getProperty('webspace_id');
                if ($webspace > 0 && $webspace !== (int) $id) {
                    return null; // a domain inside a subscription, not a subscription
                }

                return ['id' => (string) $domain->getId(), 'name' => (string) $domain->getName(), 'account_id' => $owner($domain)];
            },
            static function (string $guid) use ($owner, $subscriptionOf): ?array {
                $domain = self::byGuid($guid);
                if ($domain === null) {
                    return null;
                }

                return [
                    'id' => (string) $domain->getId(),
                    'guid' => strtolower((string) $domain->getGuid()),
                    'name' => (string) $domain->getName(),
                    'subscription_id' => $subscriptionOf($domain),
                    'account_id' => $owner($domain),
                ];
            },
            static fn (string $login): bool => (bool) \pm_Client::getByLogin($login)->isAdmin(),
            static function (string $login, string $subscriptionId): bool {
                $client = \pm_Client::getByLogin($login);
                if ((bool) $client->isAdmin()) {
                    return true;
                }

                return (bool) $client->hasAccessToDomain((int) $subscriptionId)
                    && PleskDomains::hasPermission($client, (int) $subscriptionId, SubscriptionSettings::PERMISSION);
            },
            static function (string $id): ?array {
                // Without the plan items: pm_Domain::getPlanItems() logs
                // other extensions' errors from the command line (delta P1).
                $facts = AdminSubscriptionPanel::fromPlesk(false)->read($id);
                if ($facts === null) {
                    return null;
                }

                return [
                    'suspended' => $facts['webspace_suspended'],
                    'domains' => array_map(static fn (array $d): array => ['guid' => $d['guid'], 'main' => $d['main'], 'suspended' => $d['suspended']], $facts['domains']),
                ];
            }
        );
    }

    /** The domain with this GUID: pm_Domain::getByGuid() where the SDK has it, else a search of every domain. */
    private static function byGuid(string $guid): ?object
    {
        if (method_exists(\pm_Domain::class, 'getByGuid')) {
            $domain = \pm_Domain::getByGuid($guid);

            return strtolower((string) $domain->getGuid()) === $guid ? $domain : null;
        }
        foreach (\pm_Domain::getAllDomains() as $domain) {
            if (strtolower((string) $domain->getGuid()) === $guid) {
                return $domain;
            }
        }

        return null;
    }

    private static function ask(callable $lookup): mixed
    {
        try {
            return $lookup();
        } catch (Throwable $e) {
            return null;
        }
    }
}
