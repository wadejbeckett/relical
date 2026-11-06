<?php

// SPDX-License-Identifier: GPL-3.0-or-later

declare(strict_types=1);

namespace WHMCS\Module\Server\Relical\Api;

/**
 * What a control call is about (contract 7b.2): a subscription named by its
 * id, its name or both, and for the domain operations a domain named the same
 * way. When both of a pair are sent the extension checks that the name still
 * matches the id; a binding sends all four, so a renamed domain is refused
 * with name_mismatch and a domain moved within the account is followed with
 * moved_from (plan D2). The values are checked against their 7b.2 patterns by
 * ControlClient before anything is sent.
 */
final class Target
{
    private function __construct(
        public readonly ?string $subscriptionId,
        public readonly ?string $subscriptionName,
        public readonly ?string $domainId,
        public readonly ?string $domainName,
    ) {
    }

    public static function subscription(?string $id, ?string $name = null): self
    {
        return new self($id, $name, null, null);
    }

    public static function domain(?string $subscriptionId, ?string $subscriptionName, ?string $domainId, ?string $domainName): self
    {
        return new self($subscriptionId, $subscriptionName, $domainId, $domainName);
    }

    public function namesSubscription(): bool
    {
        return $this->subscriptionId !== null || $this->subscriptionName !== null;
    }

    public function namesDomain(): bool
    {
        return $this->domainId !== null || $this->domainName !== null;
    }

    /**
     * The fields of 7b.2 this target names, in the contract's order.
     *
     * @return array<string, string>
     */
    public function fields(): array
    {
        return array_filter([
            'subscription_id' => $this->subscriptionId,
            'subscription_name' => $this->subscriptionName,
            'domain_id' => $this->domainId,
            'domain_name' => $this->domainName,
        ], static fn (?string $value): bool => $value !== null);
    }
}
