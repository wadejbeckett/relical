<?php

// SPDX-License-Identifier: GPL-3.0-or-later

declare(strict_types=1);

namespace WHMCS\Module\Server\Relical\Client;

/**
 * What the user logged in to the client area may do on the client account
 * (WHMCS 8 users): the account's owner may do everything, as may an
 * administrator logged in as the client; a user the owner invited only what
 * the owner granted. The client page orders only with ORDERS ("orders",
 * placing new orders) and chooses a domain only with PRODUCTS ("products",
 * the products and services), as WHMCS's own client area does. A list that
 * cannot be read grants nothing.
 *
 * https://developers.whmcs.com/advanced/authentication/ (CurrentUser)
 * https://developers.whmcs.com/api-reference/getuserpermissions/
 * https://developers.whmcs.com/api-reference/getpermissionslist/
 */
final class UserRights
{
    public const ORDERS = 'orders';

    public const PRODUCTS = 'products';

    /** @param list<string>|null $permissions null: every permission */
    private function __construct(private readonly ?array $permissions)
    {
    }

    public static function all(): self
    {
        return new self(null);
    }

    /** @param list<string> $permissions */
    public static function only(array $permissions): self
    {
        return new self(array_values($permissions));
    }

    public function may(string $permission): bool
    {
        return $this->permissions === null || in_array($permission, $this->permissions, true);
    }

    /**
     * The rights of the logged-in user on client $clientId.
     *
     * @param (\Closure(string, array<string, mixed>): array<string, mixed>)|null $api localAPI by default
     */
    public static function fromWhmcs(int $clientId, ?\Closure $api = null): self
    {
        if ($clientId <= 0 || !class_exists(\WHMCS\Authentication\CurrentUser::class)) {
            return self::only([]);
        }
        $current = new \WHMCS\Authentication\CurrentUser();
        if ($current->isMasqueradingAdmin()) {
            return self::all();
        }
        $user = $current->user();
        $client = $current->client();
        if ($user === null || $client === null || (int) $client->id !== $clientId) {
            return self::only([]);
        }
        if ($client->isOwnedBy($user)) {
            return self::all();
        }
        $api ??= static fn (string $command, array $values): array => localAPI($command, $values);
        try {
            $answer = $api('GetUserPermissions', ['user_id' => (int) $user->id, 'client_id' => $clientId]);
        } catch (\Throwable) {
            return self::only([]);
        }

        return self::only(($answer['result'] ?? null) === 'success' ? self::names($answer['permissions'] ?? null) : []);
    }

    /**
     * The permission names of GetUserPermissions' answer: a list, a list
     * under "permission" (as GetPermissionsList answers), or names
     * separated by commas (as UpdateUserPermissions takes them).
     *
     * @return list<string>
     */
    private static function names(mixed $value): array
    {
        if (is_array($value) && array_key_exists('permission', $value)) {
            $value = $value['permission'];
        }
        $parts = is_array($value) ? $value : (is_string($value) ? explode(',', $value) : []);
        $names = [];
        foreach ($parts as $part) {
            if (is_string($part) && trim($part) !== '') {
                $names[] = strtolower(trim($part));
            }
        }

        return $names;
    }
}
