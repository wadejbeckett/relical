<?php

declare(strict_types=1);

namespace Noiz\Relical;

/**
 * What Inventory::build() needs to resolve each domain's archiving (design
 * 4.6) besides Plesk's own facts: the resolution with the global settings,
 * and the two settings directories as inventory.php read them once each
 * (SettingsFiles). A file that could not be read is passed with its reason,
 * never as "nothing set", and a directory that could not be read with the
 * reason it could not.
 */
final class ArchiveSettings
{
    /**
     * @param array<string, array<string, mixed>> $subscriptions       subscription id => SubscriptionSettings::decode()
     * @param array<string, string>               $subscriptionsUnread subscription id => why its file cannot be read
     * @param ?string                             $subscriptionsError  why the subscription directory cannot be read
     * @param array<string, array<string, mixed>> $domains             domain GUID => DomainSettings::decode()
     * @param array<string, string>               $domainsUnread       domain GUID => why its record cannot be read
     * @param ?string                             $domainsError        why the domain directory cannot be read
     */
    public function __construct(
        public readonly EffectiveSettings $effective,
        public readonly array $subscriptions = [],
        public readonly array $subscriptionsUnread = [],
        public readonly ?string $subscriptionsError = null,
        public readonly array $domains = [],
        public readonly array $domainsUnread = [],
        public readonly ?string $domainsError = null,
    ) {
    }
}
