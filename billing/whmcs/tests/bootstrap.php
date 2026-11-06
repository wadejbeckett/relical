<?php

declare(strict_types=1);

require_once __DIR__ . '/../vendor/autoload.php';
require_once __DIR__ . '/stubs/whmcs-functions.php';
require_once __DIR__ . '/stubs/WhmcsClassDoubles.php';
require_once __DIR__ . '/stubs/WhmcsCapsule.php';

// The entry files stop unless WHMCS has defined this constant, as WHMCS does
// before it loads a module.
if (!defined('WHMCS')) {
    define('WHMCS', true);
}
