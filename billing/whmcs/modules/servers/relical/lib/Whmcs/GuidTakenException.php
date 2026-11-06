<?php

// SPDX-License-Identifier: GPL-3.0-or-later

declare(strict_types=1);

namespace WHMCS\Module\Server\Relical\Whmcs;

/**
 * The guid of a live binding was already held by another addon (plan D2.7);
 * nothing was written. $holder is the addon holding it, or null when it was
 * taken by a write that finished after this one began.
 */
final class GuidTakenException extends \RuntimeException
{
    public function __construct(
        public readonly string $guid,
        public readonly ?int $holder,
    ) {
        parent::__construct(
            $holder === null
                ? "the domain $guid is already archived by another add-on"
                : "the domain $guid is already archived by add-on $holder"
        );
    }
}
