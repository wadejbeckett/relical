<?php

// SPDX-License-Identifier: GPL-3.0-or-later

declare(strict_types=1);

namespace WHMCS\Module\Server\Relical\Api\Result;

/**
 * What decided a domain's archiving (archive.sources of contract 7b.2):
 * the plan item, the administrator's switch (auto, on or off), the client's
 * switch-off, the API flags this module sets, and the administrator's freeze.
 */
final class Sources
{
    private function __construct(
        public readonly bool $planItem,
        public readonly string $adminSwitch,
        public readonly bool $clientOff,
        public readonly string $api,
        public readonly bool $apiFrozen,
        public readonly bool $adminFrozen,
    ) {
    }

    public static function read(Reader $object): self
    {
        return new self(
            $object->bool('plan_item'),
            $object->oneOf('admin_switch', 'auto', 'on', 'off'),
            $object->bool('client_off'),
            $object->oneOf('api', 'none', 'on', 'ended'),
            $object->bool('api_frozen'),
            $object->bool('admin_frozen'),
        );
    }
}
