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
 * (the caller answers `internal`, never `not_found`). So is a subscription
 * Plesk read only in part (`unanswered`: an add-on listing or a mail
 * service it could not report), which would otherwise leave domains out or
 * read their mail as off; a domain left out because Plesk reported it
 * without a valid name or GUID stays left out. Of what a lookup throws,
 * only Plesk's own "not found" (notFound()) reads as none; anything else
 * is passed on. A login Plesk cannot check is not an administrator.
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
    /** What pm_Domain::getByDomainId/getByName and pm_Client::getByLogin/getByClientId throw for an object that does not exist. */
    private const NOT_FOUND = '/^Can not find (?:domain|client) by (?:id|name|login) /';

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
     * @param callable(string): ?array<string, mixed> $subscription     id => as subscription() returns it, with `unanswered` (a list of
     *                                                                   what Plesk could not report, empty when it answered everything),
     *                                                                   null when there is none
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
        $unanswered = $found['unanswered'] ?? [];
        if (!is_array($unanswered) || $unanswered !== []) {
            throw new RuntimeException(sprintf(
                'Plesk could not report all of subscription %s: %s',
                $id,
                is_array($unanswered) ? implode('; ', array_map('strval', $unanswered)) : 'it did not say what'
            ));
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

    /** Whether the login is a Plesk administrator; false when Plesk cannot say. */
    public function isAdmin(string $login): bool
    {
        if ($login === '') {
            return false;
        }
        try {
            return ($this->isAdmin)($login) === true;
        } catch (Throwable $e) {
            return false;
        }
    }

    /**
     * Whether a lookup threw Plesk's own "not found": the SDK's
     * pm_Exception "Can not find domain by id N" (by name 'D', client by
     * login 'L', by id N), as the Docker image answered for each.
     */
    public static function notFound(Throwable $e): bool
    {
        return get_class($e) === 'pm_Exception' && preg_match(self::NOT_FOUND, $e->getMessage()) === 1;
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
                    'unanswered' => $read['unanswered'],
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

    /** A lookup that throws Plesk's "not found" reads as none; any other failure is passed on. */
    private static function ask(callable $lookup): mixed
    {
        try {
            return $lookup();
        } catch (Throwable $e) {
            if (self::notFound($e)) {
                return null;
            }
            throw $e;
        }
    }
}
