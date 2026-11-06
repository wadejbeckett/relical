<?php

// SPDX-License-Identifier: GPL-3.0-or-later

declare(strict_types=1);

namespace WHMCS\Module\Server\Relical\Api\Exception;

/**
 * Relical for Plesk answered the call and refused it ("ok": false, contract
 * 7b.2). errorCode() is what callers act on: not_found, name_mismatch,
 * moved, bad_request, busy (the settings lock was not obtained; the client
 * has already retried once) or internal. The extension's English message is
 * kept for the administrator; it names no secret.
 */
final class ControlRefusedException extends ApiException
{
    public const NOT_FOUND = 'not_found';

    public const NAME_MISMATCH = 'name_mismatch';

    public const MOVED = 'moved';

    public const BAD_REQUEST = 'bad_request';

    public const BUSY = 'busy';

    public const INTERNAL = 'internal';

    public function __construct(
        private readonly string $operation,
        private readonly string $errorCode,
        private readonly string $errorMessage,
    ) {
        parent::__construct(sprintf('Relical for Plesk refused %s: %s (%s)', $operation, $errorCode, $errorMessage));
    }

    public function operation(): string
    {
        return $this->operation;
    }

    public function errorCode(): string
    {
        return $this->errorCode;
    }

    public function errorMessage(): string
    {
        return $this->errorMessage;
    }
}
