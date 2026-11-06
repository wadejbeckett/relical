<?php

// SPDX-License-Identifier: GPL-3.0-or-later

declare(strict_types=1);

namespace WHMCS\Module\Server\Relical\Whmcs;

use Illuminate\Database\QueryException;

/**
 * Whether a failed write broke a primary or unique key, read from the
 * driver's error rather than from the exception's class:
 * UniqueConstraintViolationException exists only from illuminate/database
 * 10.x, and the version WHMCS bundles is not known (plan 5.3 item 18).
 * SQLSTATE 23000 alone also covers a missing value or a foreign key, so the
 * driver's own code decides: MariaDB 1062 (and 1586, the same with the
 * key's name), SQLite 2067 and 1555 (unique and primary key), or its plain
 * 19 with a UNIQUE constraint named.
 */
final class DuplicateKey
{
    private function __construct()
    {
    }

    public static function is(QueryException $e): bool
    {
        $info = is_array($e->errorInfo) ? $e->errorInfo : [];
        if (($info[0] ?? null) !== '23000' || !is_numeric($info[1] ?? null)) {
            return false;
        }
        $code = (int) $info[1];
        if (in_array($code, [1062, 1586, 2067, 1555], true)) {
            return true;
        }
        return $code === 19 && is_string($info[2] ?? null) && str_contains($info[2], 'UNIQUE constraint failed');
    }
}
