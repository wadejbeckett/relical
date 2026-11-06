<?php

/**
 * The double of WHMCS's database class. "WHMCS provides a Capsule ... based
 * on Laravel's database component" and modules reach it as
 * WHMCS\Database\Capsule with Capsule::table(), Capsule::schema() and
 * Capsule::connection() (https://developers.whmcs.com/advanced/db-interaction/),
 * so the double is Illuminate's own Capsule manager under WHMCS's name; the
 * tests give it an SQLite connection (tests/Support/SqliteCapsule.php).
 * Needs illuminate/database from composer. Never shipped.
 */

declare(strict_types=1);

namespace WHMCS\Database;

class Capsule extends \Illuminate\Database\Capsule\Manager
{
}
