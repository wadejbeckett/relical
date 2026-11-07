<?php

declare(strict_types=1);

namespace Relical\Whmcs\Tests\Module;

use PHPUnit\Framework\TestCase;
use Relical\Whmcs\Tests\Stubs\ActivityLog;
use Relical\Whmcs\Tests\Stubs\Csrf;
use Relical\Whmcs\Tests\Stubs\HookRegistry;
use Relical\Whmcs\Tests\Stubs\LocalApi;
use Relical\Whmcs\Tests\Stubs\ModuleCallLog;
use Relical\Whmcs\Tests\Stubs\Users;
use WHMCS\Module\Server\Relical\Support\Factory;

require_once __DIR__ . '/../../modules/servers/relical/relical.php';
require_once __DIR__ . '/../../modules/addons/relicalbilling/relicalbilling.php';

/**
 * Base of the module tests: they call the real entry points (relical_*(),
 * relicalbilling_*(), the callbacks hooks.php registers) with WHMCS doubled
 * and, once the control client exists, only the HTTP transport replaced
 * through Factory::$transportFactory (and the time through Factory::$clock
 * where a test plays days of cron runs). Every double and the seams are reset
 * around each test, so no test sees another's calls.
 */
abstract class ModuleTestCase extends TestCase
{
    protected const SERVER_KEY = 'example-secret-key-0000';

    protected function setUp(): void
    {
        self::resetDoubles();
    }

    protected function tearDown(): void
    {
        self::resetDoubles();
    }

    private static function resetDoubles(): void
    {
        ModuleCallLog::reset();
        HookRegistry::reset();
        ActivityLog::reset();
        LocalApi::reset();
        Csrf::reset();
        Users::reset();
        Factory::$transportFactory = null;
        Factory::$clock = null;
        Factory::$finalChargerFactory = null;
    }

    /**
     * Registers what the addon module's hooks.php adds, on an empty registry,
     * as WHMCS does when it loads the file.
     */
    protected function loadHooks(): void
    {
        HookRegistry::reset();
        require __DIR__ . '/../../modules/addons/relicalbilling/hooks.php';
    }

    /**
     * $params for a module call made for a product addon, with example values.
     * The keys are those of the module parameters page
     * (https://developers.whmcs.com/provisioning-modules/module-parameters/);
     * addonId and an Addon model are what a call for an addon carries
     * (plan 5.3 item 1, confirmed only by the licensed run).
     *
     * @param array<string, mixed> $overrides
     * @return array<string, mixed>
     */
    protected function addonParams(array $overrides = []): array
    {
        return array_replace([
            'serviceid' => 101,
            'addonId' => 201,
            'userid' => 301,
            'domain' => 'example.test',
            'serverid' => 1,
            'serverhostname' => 'panel.example.test',
            'serverip' => '192.0.2.10',
            'serversecure' => true,
            'serverusername' => '',
            'serverpassword' => self::SERVER_KEY,
            'serveraccesshash' => '',
            'model' => new \WHMCS\Service\Addon(),
        ], $overrides);
    }
}
