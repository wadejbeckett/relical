<?php

declare(strict_types=1);

namespace Noiz\Relical;

use RuntimeException;
use Throwable;

/**
 * What the control interface (ApiOps, as root in control.php) asks Plesk:
 * one subscription with its domains, the id of a subscription name, where
 * a domain id lives now, and whether a login is an administrator. Every
 * answer is checked here; a lookup that answers something else reads as
 * "none", and a Plesk that cannot answer at all is a RuntimeException
 * (the caller answers `internal`, never `not_found`).
 *
 * fromPlesk() reads one subscription through AdminSubscriptionPanel (the
 * administrator's subscription page reads it the same way, for this
 * subscription only, never the whole server) and the owner's type through
 * pm_Client.
 */
final class ControlPanel
{
    private const ID = '/^[1-9][0-9]{0,9}$/D';
    private const GUID = '/^[0-9a-f][0-9a-f-]{7,63}$/D';
    private const TYPES = ['admin', 'reseller', 'customer'];

    /** @var callable(string): ?array<string, mixed> */
    private $subscription;
    /** @var callable(string): ?string */
    private $subscriptionName;
    /** @var callable(string): ?string */
    private $subscriptionId;
    /** @var callable(string): ?array<string, mixed> */
    private $domain;
    /** @var callable(string): bool */
    private $isAdmin;

    /**
     * @param callable(string): ?array<string, mixed> $subscription     id => as subscription() returns it, null when there is none
     * @param callable(string): ?string               $subscriptionName id => the subscription's name, null when there is none
     * @param callable(string): ?string               $subscriptionId   name => the id of the subscription of that name, null when there is none
     * @param callable(string): ?array<string, mixed> $domain           id => {id, name, guid, subscription_id}, null when there is none
     * @param callable(string): bool                  $isAdmin          whether the login is a Plesk administrator
     */
    public function __construct(callable $subscription, callable $subscriptionName, callable $subscriptionId, callable $domain, callable $isAdmin)
    {
        $this->subscription = $subscription;
        $this->subscriptionName = $subscriptionName;
        $this->subscriptionId = $subscriptionId;
        $this->domain = $domain;
        $this->isAdmin = $isAdmin;
    }

    /**
     * The live subscription with its domains, the main domain first.
     *
     * @return ?array{id: string, name: string, account: array{id: string, login: string, type: string},
     *                webspace_suspended: bool, plan_item: bool,
     *                domains: list<array{id: string, guid: string, name: string, main: bool, mail: bool, suspended: bool}>}
     * @throws RuntimeException when Plesk does not answer as it should
     */
    public function subscription(string $id): ?array
    {
        if (preg_match(self::ID, $id) !== 1) {
            return null;
        }
        $found = ($this->subscription)($id);
        if ($found === null) {
            return null;
        }
        if (!is_array($found)) {
            throw new RuntimeException(sprintf('Plesk did not report subscription %s as it should', $id));
        }
        $account = $found['account'] ?? null;
        if (
            ($found['id'] ?? null) !== $id || !is_string($found['name'] ?? null) || !CoreRules::validDomain($found['name'])
            || !is_array($account) || !is_string($account['id'] ?? null) || preg_match(self::ID, $account['id']) !== 1
            || !is_string($account['login'] ?? null) || $account['login'] === '' || !in_array($account['type'] ?? null, self::TYPES, true)
            || !is_bool($found['webspace_suspended'] ?? null) || !is_bool($found['plan_item'] ?? null) || !is_array($found['domains'] ?? null)
        ) {
            throw new RuntimeException(sprintf('Plesk did not report subscription %s as it should', $id));
        }
        $domains = [];
        $main = 0;
        foreach ($found['domains'] as $d) {
            if (
                !is_array($d) || !is_string($d['id'] ?? null) || preg_match(self::ID, $d['id']) !== 1
                || !is_string($d['guid'] ?? null) || preg_match(self::GUID, $d['guid']) !== 1
                || !is_string($d['name'] ?? null) || !CoreRules::validDomain($d['name'])
                || !is_bool($d['main'] ?? null) || !is_bool($d['mail'] ?? null) || !is_bool($d['suspended'] ?? null)
            ) {
                throw new RuntimeException(sprintf('Plesk did not report the domains of subscription %s as it should', $id));
            }
            $main += $d['main'] ? 1 : 0;
            $domains[] = ['id' => $d['id'], 'guid' => $d['guid'], 'name' => $d['name'], 'main' => $d['main'], 'mail' => $d['mail'], 'suspended' => $d['suspended']];
        }
        if ($main !== 1 || !$domains[0]['main'] || $domains[0]['id'] !== $id || $domains[0]['name'] !== $found['name']) {
            throw new RuntimeException(sprintf('Plesk did not report the main domain of subscription %s first', $id));
        }

        return [
            'id' => $id,
            'name' => $found['name'],
            'account' => ['id' => $account['id'], 'login' => $account['login'], 'type' => $account['type']],
            'webspace_suspended' => $found['webspace_suspended'],
            'plan_item' => $found['plan_item'],
            'domains' => $domains,
        ];
    }

    /** The live subscription's name, or null. */
    public function subscriptionName(string $id): ?string
    {
        if (preg_match(self::ID, $id) !== 1) {
            return null;
        }
        $name = self::ask(fn () => ($this->subscriptionName)($id));

        return is_string($name) && CoreRules::validDomain($name) ? $name : null;
    }

    /** The id of the live subscription with this name, or null. */
    public function subscriptionId(string $name): ?string
    {
        if (!CoreRules::validDomain($name)) {
            return null;
        }
        $id = self::ask(fn () => ($this->subscriptionId)($name));

        return is_string($id) && preg_match(self::ID, $id) === 1 ? $id : null;
    }

    /**
     * Where the live domain with this id is now, or null.
     *
     * @return ?array{id: string, name: string, guid: string, subscription_id: string}
     */
    public function domain(string $id): ?array
    {
        if (preg_match(self::ID, $id) !== 1) {
            return null;
        }
        $found = self::ask(fn () => ($this->domain)($id));
        if (
            !is_array($found) || ($found['id'] ?? null) !== $id || !is_string($found['name'] ?? null) || !CoreRules::validDomain($found['name'])
            || !is_string($found['guid'] ?? null) || preg_match(self::GUID, $found['guid']) !== 1
            || !is_string($found['subscription_id'] ?? null) || preg_match(self::ID, $found['subscription_id']) !== 1
        ) {
            return null;
        }

        return ['id' => $id, 'name' => $found['name'], 'guid' => $found['guid'], 'subscription_id' => $found['subscription_id']];
    }

    public function isAdmin(string $login): bool
    {
        return $login !== '' && self::ask(fn () => ($this->isAdmin)($login)) === true;
    }

    public static function fromPlesk(): self
    {
        $page = AdminSubscriptionPanel::fromPlesk();
        $subscriptionOf = static function (object $domain): string {
            $webspace = (int) $domain->getProperty('webspace_id');

            return (string) ($webspace > 0 ? $webspace : (int) $domain->getId());
        };

        return new self(
            static function (string $id) use ($page): ?array {
                $read = $page->read($id);
                if ($read === null) {
                    return null;
                }
                $client = \pm_Client::getByClientId((int) $read['account']['id']);
                $type = $client->isAdmin() ? 'admin' : ($client->isReseller() ? 'reseller' : 'customer');

                return [
                    'id' => $read['id'],
                    'name' => $read['name'],
                    'account' => ['id' => $read['account']['id'], 'login' => (string) $client->getLogin(), 'type' => $type],
                    'webspace_suspended' => $read['webspace_suspended'],
                    'plan_item' => $read['plan_item'],
                    'domains' => $read['domains'],
                ];
            },
            static function (string $id) use ($subscriptionOf): ?string {
                $domain = \pm_Domain::getByDomainId((int) $id);

                return $subscriptionOf($domain) === $id ? (string) $domain->getName() : null;
            },
            static function (string $name) use ($subscriptionOf): ?string {
                $domain = \pm_Domain::getByName($name);
                $id = (string) $domain->getId();

                return $subscriptionOf($domain) === $id && (string) $domain->getName() === $name ? $id : null;
            },
            static function (string $id) use ($subscriptionOf): ?array {
                $domain = \pm_Domain::getByDomainId((int) $id);

                return [
                    'id' => (string) $domain->getId(),
                    'name' => (string) $domain->getName(),
                    'guid' => strtolower((string) $domain->getGuid()),
                    'subscription_id' => $subscriptionOf($domain),
                ];
            },
            static fn (string $login): bool => (bool) \pm_Client::getByLogin($login)->isAdmin()
        );
    }

    /** A lookup that throws (Plesk's "not found") reads as none. */
    private static function ask(callable $lookup): mixed
    {
        try {
            return $lookup();
        } catch (Throwable $e) {
            return null;
        }
    }
}
