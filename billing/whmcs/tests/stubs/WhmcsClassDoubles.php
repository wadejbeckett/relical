<?php

/**
 * Doubles of the WHMCS classes the modules receive. WHMCS's own classes are
 * encoded and absent from the tests, so these declare only what
 * developers.whmcs.com shows of them, nothing more; a member a page does not
 * show is left out, so code that relies on one fails here first. Never shipped.
 *
 * https://developers.whmcs.com/provisioning-modules/service-properties/
 * "an object that represents the target service or addon is passed to all
 * module function invocations" as $params['model']; its serviceProperties
 * reads a property with get('Name') and writes with save(['Name' => value]),
 * and for an addon a property that does not exist yet is created as a custom
 * field on save().
 */

declare(strict_types=1);

namespace Relical\Whmcs\Tests\Stubs {
    /**
     * $params['model']->serviceProperties: get() and save() as the Service
     * Properties page shows them.
     */
    final class ServicePropertiesDouble
    {
        /** @var list<array<string, string>> every save() in order */
        public array $saves = [];

        /** @param array<string, string> $values */
        public function __construct(private array $values = [])
        {
        }

        public function get(string $name): ?string
        {
            return $this->values[$name] ?? null;
        }

        /** @param array<string, string> $values */
        public function save(array $values): void
        {
            $this->saves[] = $values;
            $this->values = array_replace($this->values, $values);
        }
    }
}

namespace Relical\Whmcs\Tests\Stubs {
    /**
     * Who is logged in to the client area, for the CurrentUser double: the
     * user's id (null: no user), the id of the user who owns the client
     * account of $_SESSION['uid'], and whether an administrator is logged in
     * as the client. By default the account's owner is logged in.
     */
    final class Users
    {
        public static ?int $userId = 1;

        public static ?int $ownerUserId = 1;

        public static bool $masquerading = false;

        public static function reset(): void
        {
            self::$userId = 1;
            self::$ownerUserId = 1;
            self::$masquerading = false;
        }
    }
}

namespace WHMCS\User {
    /**
     * A user of the client area (WHMCS 8): the login, which may belong to
     * several client accounts.
     * https://developers.whmcs.com/advanced/authentication/
     */
    class User
    {
        public function __construct(public readonly int $id)
        {
        }
    }

    /**
     * A client account; isOwnedBy() as the class reference shows it:
     * "Is client owned by a given user?"
     * https://developers.whmcs.com/classes/whmcs/user/client/
     */
    class Client
    {
        public function __construct(public readonly int $id, private readonly ?int $ownerUserId)
        {
        }

        public function isOwnedBy(User $user): bool
        {
            return $this->ownerUserId !== null && $this->ownerUserId === $user->id;
        }
    }
}

namespace WHMCS\Authentication {
    use Relical\Whmcs\Tests\Stubs\Users;
    use WHMCS\User\Client;
    use WHMCS\User\User;

    /**
     * The authentication state of the request: user() and client() return
     * null when there is none; isMasqueradingAdmin() is true while an
     * administrator is logged in as the client.
     * https://developers.whmcs.com/advanced/authentication/
     */
    class CurrentUser
    {
        public function user(): ?User
        {
            return Users::$userId === null ? null : new User(Users::$userId);
        }

        public function client(): ?Client
        {
            $uid = $_SESSION['uid'] ?? null;

            return is_numeric($uid) && (int) $uid > 0 ? new Client((int) $uid, Users::$ownerUserId) : null;
        }

        public function isMasqueradingAdmin(): bool
        {
            return Users::$masquerading;
        }
    }
}

namespace WHMCS\Service {
    use Relical\Whmcs\Tests\Stubs\ServicePropertiesDouble;

    /** The model passed for a hosting service (Service Properties page). */
    class Service
    {
        public ServicePropertiesDouble $serviceProperties;

        public function __construct(?ServicePropertiesDouble $properties = null)
        {
            $this->serviceProperties = $properties ?? new ServicePropertiesDouble();
        }
    }

    /** The model passed for a product addon (Service Properties page). */
    class Addon
    {
        public ServicePropertiesDouble $serviceProperties;

        public function __construct(?ServicePropertiesDouble $properties = null)
        {
            $this->serviceProperties = $properties ?? new ServicePropertiesDouble();
        }
    }
}
