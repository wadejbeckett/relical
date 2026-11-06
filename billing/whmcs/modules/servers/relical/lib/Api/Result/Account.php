<?php

// SPDX-License-Identifier: GPL-3.0-or-later

declare(strict_types=1);

namespace WHMCS\Module\Server\Relical\Api\Result;

/** A Plesk account (client) as the control interface names it: id, login and type. */
final class Account
{
    private function __construct(
        public readonly string $id,
        public readonly string $login,
        public readonly string $type,
    ) {
    }

    public static function read(Reader $object): self
    {
        return new self($object->string('id'), $object->string('login'), $object->string('type'));
    }
}
