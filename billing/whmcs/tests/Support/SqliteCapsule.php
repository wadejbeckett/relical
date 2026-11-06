<?php

declare(strict_types=1);

namespace Relical\Whmcs\Tests\Support;

use Illuminate\Database\Connection;
use WHMCS\Database\Capsule;

/**
 * A fresh SQLite database in memory behind WHMCS's Capsule, as each test
 * that touches tables needs one: the WHMCS tables of the column list
 * (WhmcsTables) are created empty, the module's own tables are not (the
 * tests create them through Schema or the activation entry point). SQLite
 * ignores lockForUpdate, so row locks are proven on MariaDB by the live
 * harness (plan D7 level 6), not here.
 */
final class SqliteCapsule
{
    private function __construct()
    {
    }

    public static function connection(bool $withWhmcsTables = true): Connection
    {
        $capsule = new Capsule();
        $capsule->addConnection(['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']);
        $capsule->setAsGlobal();
        $db = $capsule->getConnection();
        if (!$db instanceof Connection) {
            throw new \LogicException('Capsule gave no Illuminate connection');
        }
        if ($withWhmcsTables) {
            WhmcsTables::create($db->getSchemaBuilder());
        }
        return $db;
    }
}
