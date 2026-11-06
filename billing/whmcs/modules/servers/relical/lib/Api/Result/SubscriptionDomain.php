<?php

// SPDX-License-Identifier: GPL-3.0-or-later

declare(strict_types=1);

namespace WHMCS\Module\Server\Relical\Api\Result;

/**
 * One domain of a subscription-get answer: whether it is the main domain,
 * whether it has mail, and the extension's resolution of its archiving now
 * (active, frozen or off).
 */
final class SubscriptionDomain
{
    private function __construct(
        public readonly DomainRef $domain,
        public readonly bool $main,
        public readonly bool $mail,
        public readonly string $archive,
    ) {
    }

    public static function read(Reader $object): self
    {
        return new self(
            DomainRef::read($object),
            $object->bool('main'),
            $object->bool('mail'),
            $object->oneOf('archive', 'active', 'frozen', 'off'),
        );
    }
}
