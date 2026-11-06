<?php

// SPDX-License-Identifier: GPL-3.0-or-later

declare(strict_types=1);

namespace WHMCS\Module\Server\Relical\Api\Result;

/** A Plesk subscription named by id and name, as usage entries and moved_from carry it. */
final class NamedRef
{
    private function __construct(
        public readonly string $id,
        public readonly string $name,
    ) {
    }

    public static function read(Reader $object): self
    {
        return new self($object->string('id'), $object->string('name'));
    }
}
