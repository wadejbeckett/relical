<?php

declare(strict_types=1);

namespace Noiz\Relical;

use RuntimeException;

/**
 * The caller of the control interface is not a Plesk administrator. The
 * ApiRpc hook turns it into Plesk's own error 1006, "Permission denied"
 * (contract 7b.1, F38 and F39), the only refusal that is not a JSON answer.
 */
final class ApiDenied extends RuntimeException
{
    public function __construct()
    {
        parent::__construct('Permission denied');
    }
}
