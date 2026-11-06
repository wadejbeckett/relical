<?php

// SPDX-License-Identifier: GPL-3.0-or-later

declare(strict_types=1);

namespace WHMCS\Module\Server\Relical\Api\Result;

/**
 * A Plesk domain: its id, its name (punycode) and its GUID. The GUID is
 * what a binding is keyed by (plan D2): it survives renames and moves, and a
 * reused name gets another one.
 */
final class DomainRef
{
    private function __construct(
        public readonly string $id,
        public readonly string $name,
        public readonly string $guid,
    ) {
    }

    public static function read(Reader $object): self
    {
        return new self($object->string('id'), $object->string('name'), $object->string('guid'));
    }
}
