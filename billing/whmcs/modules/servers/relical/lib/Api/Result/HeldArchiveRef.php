<?php

// SPDX-License-Identifier: GPL-3.0-or-later

declare(strict_types=1);

namespace WHMCS\Module\Server\Relical\Api\Result;

/**
 * held_archive of an archive-get answer: the held archive whose last domain
 * has the asked domain's GUID (contract 7b.2), with when it was held and
 * when it is due to be purged.
 */
final class HeldArchiveRef
{
    private function __construct(
        public readonly string $id,
        public readonly string $heldSince,
        public readonly string $purgeDue,
    ) {
    }

    public static function read(Reader $object): self
    {
        return new self($object->string('id'), $object->time('held_since'), $object->time('purge_due'));
    }
}
