<?php

// SPDX-License-Identifier: GPL-3.0-or-later

declare(strict_types=1);

namespace WHMCS\Module\Server\Relical\Api\Result;

/** The answer to subscription-get (contract 7b.2): the subscription, its owner and every domain. */
final class Subscription
{
    /** @param list<SubscriptionDomain> $domains */
    private function __construct(
        public readonly string $id,
        public readonly string $name,
        public readonly string $panelStatus,
        public readonly Account $account,
        public readonly array $domains,
    ) {
    }

    /** @param array<array-key, mixed> $answer */
    public static function fromAnswer(array $answer): self
    {
        $subscription = Reader::of($answer, 'the answer to subscription-get')->object('subscription');

        return new self(
            $subscription->string('id'),
            $subscription->string('name'),
            $subscription->oneOf('panel_status', 'active', 'suspended'),
            Account::read($subscription->object('account')),
            array_map(SubscriptionDomain::read(...), $subscription->objects('domains')),
        );
    }

    public function domainByGuid(string $guid): ?SubscriptionDomain
    {
        foreach ($this->domains as $domain) {
            if ($domain->domain->guid === $guid) {
                return $domain;
            }
        }

        return null;
    }

    public function domainByName(string $name): ?SubscriptionDomain
    {
        foreach ($this->domains as $domain) {
            if ($domain->domain->name === $name) {
                return $domain;
            }
        }

        return null;
    }
}
