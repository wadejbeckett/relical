<?php

declare(strict_types=1);

namespace Relical\Whmcs\Tests\Module;

use Relical\Whmcs\Tests\Stubs\HookRegistry;
use WHMCS\Module\Server\Relical\Support\Factory;
use WHMCS\Module\Server\Relical\Support\Settings;

final class MetaDataTest extends ModuleTestCase
{
    private const ROOT = __DIR__ . '/../..';

    public function testServerModuleMetaData(): void
    {
        self::assertSame(
            [
                'DisplayName' => 'Relical for WHMCS',
                'APIVersion' => '1.1',
                'RequiresServer' => true,
            ],
            relical_MetaData()
        );
    }

    public function testServerModuleHasNoConfigOptionsYet(): void
    {
        self::assertSame([], relical_ConfigOptions());
    }

    public function testAddonModuleConfig(): void
    {
        $config = relicalbilling_config();

        self::assertSame('Relical for WHMCS', $config['name']);
        self::assertSame('Noiz', $config['author']);
        self::assertSame('0.1.0', $config['version']);
        self::assertIsString($config['description']);
        self::assertNotSame('', $config['description']);
        self::assertSame(Settings::KEYS, array_keys($config['fields']));
        self::assertSame([
            'archive_addon_id', 'archive_block_price', 'archive_prices_other', 'archive_block_gb',
            'archive_floor_blocks', 'archive_billed_size', 'recovery_fee', 'stale_alert_days', 'catchup_days',
            'pending_alert_hours', 'overdue_fallback', 'scope_client_ids', 'billing_paused', 'verbose_usage_log',
            'tls_pins', 'alert_type',
        ], Settings::KEYS);
    }

    public function testHooksFileRegistersTheSchemaRepairTheTermsFreezeTheUsageReadsTheInvoiceAndStatusHooksTheCatchUpTheReconciliationAndTheClientPanel(): void
    {
        $this->loadHooks();

        self::assertSame(
            [
                'DailyCronJob', 'AdminAreaPage', 'PreCronJob', 'PreInvoicingGenerateInvoiceItems',
                'InvoiceCreation', 'InvoiceCancelled', 'InvoiceRefunded', 'InvoiceSplit', 'InvoiceUnpaid', 'AfterCronJob',
                'AddonActivated', 'AddonSuspended', 'AddonUnsuspended', 'AddonTerminated', 'AddonCancelled', 'AddonDeleted',
                'InvoicePaid', 'ClientAreaProductDetailsOutput',
            ],
            array_keys(HookRegistry::all())
        );
        self::assertCount(4, HookRegistry::for('DailyCronJob'));
        self::assertCount(1, HookRegistry::for('AdminAreaPage'));
        self::assertCount(1, HookRegistry::for('PreCronJob'));
        self::assertCount(1, HookRegistry::for('PreInvoicingGenerateInvoiceItems'));
    }

    public function testTheSeamsAreOffByDefault(): void
    {
        self::assertNull(Factory::$transportFactory);
        self::assertNull(Factory::$clock);
        self::assertNull(Factory::$finalChargerFactory);
        self::assertInstanceOf(\WHMCS\Module\Server\Relical\Billing\FinalCharger::class, Factory::finalCharger());
    }

    /**
     * @return array<string, array{string}>
     */
    public static function entryFiles(): array
    {
        return [
            'server module' => ['modules/servers/relical/relical.php'],
            'addon module' => ['modules/addons/relicalbilling/relicalbilling.php'],
            'addon hooks' => ['modules/addons/relicalbilling/hooks.php'],
        ];
    }

    /**
     * Opened directly, outside WHMCS, an entry file stops before it defines
     * or runs anything.
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('entryFiles')]
    public function testEntryFileStopsOutsideWhmcs(string $file): void
    {
        $code = sprintf(
            'require %s; echo "\nREACHED";',
            var_export(self::ROOT . '/' . $file, true)
        );
        [$exit, $out] = self::php($code);

        self::assertSame(0, $exit, $out);
        self::assertStringContainsString('This file cannot be accessed directly', $out);
        self::assertStringNotContainsString('REACHED', $out);
    }

    /**
     * The shipped modules load and answer with nothing from composer: only
     * their own files, as they are copied into a WHMCS installation.
     */
    public function testShippedModulesNeedNoComposer(): void
    {
        $code = sprintf(
            'define("WHMCS", true);'
            . ' function add_hook(string $p, int $q, $f): void { echo "HOOK $p\n"; }'
            . ' require %s; require %s; require %s;'
            . ' echo json_encode([relical_MetaData(), relical_ConfigOptions(), relicalbilling_config()["version"],'
            . ' class_exists("Composer\\\\Autoload\\\\ClassLoader", false)]);',
            var_export(self::ROOT . '/modules/servers/relical/relical.php', true),
            var_export(self::ROOT . '/modules/addons/relicalbilling/relicalbilling.php', true),
            var_export(self::ROOT . '/modules/addons/relicalbilling/hooks.php', true)
        );
        [$exit, $out] = self::php($code);

        self::assertSame(0, $exit, $out);
        self::assertSame(
            "HOOK DailyCronJob\nHOOK AdminAreaPage\nHOOK PreCronJob\nHOOK PreInvoicingGenerateInvoiceItems\n"
            . "HOOK InvoiceCreation\nHOOK InvoiceCancelled\nHOOK InvoiceRefunded\nHOOK InvoiceSplit\nHOOK InvoiceUnpaid\nHOOK AfterCronJob\n"
            . "HOOK DailyCronJob\nHOOK AddonActivated\nHOOK AddonSuspended\nHOOK AddonUnsuspended\nHOOK AddonTerminated\n"
            . "HOOK AddonCancelled\nHOOK AddonDeleted\nHOOK InvoicePaid\nHOOK DailyCronJob\nHOOK DailyCronJob\nHOOK ClientAreaProductDetailsOutput\n"
            . '[{"DisplayName":"Relical for WHMCS","APIVersion":"1.1","RequiresServer":true},[],"0.1.0",false]',
            $out
        );
    }

    /**
     * WHMCS can load the addon module without the server module (its
     * settings page, _config): on its own, in a fresh process with nothing
     * from composer, it finds the shared library through the lib/ autoloader
     * it requires itself.
     */
    public function testAddonModuleLoadsByItself(): void
    {
        $code = sprintf(
            'define("WHMCS", true);'
            . ' require %s;'
            . ' echo json_encode([relicalbilling_config()["name"], relicalbilling_config()["version"],'
            . ' function_exists("relical_MetaData"),'
            . ' class_exists("Composer\\\\Autoload\\\\ClassLoader", false)]);',
            var_export(self::ROOT . '/modules/addons/relicalbilling/relicalbilling.php', true)
        );
        [$exit, $out] = self::php($code);

        self::assertSame(0, $exit, $out);
        self::assertSame('["Relical for WHMCS","0.1.0",false,false]', $out);
    }

    /**
     * WHMCS includes an active addon's hooks.php on its own: loaded alone, in
     * a fresh process with nothing from composer, it registers the daily
     * schema repair, the terms freeze and the two usage reads, and makes the
     * shared library, HookGuard and Schema among it, loadable.
     */
    public function testHooksFileLoadsByItself(): void
    {
        $code = sprintf(
            'define("WHMCS", true);'
            . ' function add_hook(string $p, int $q, $f): void { echo "HOOK $p\n"; }'
            . ' require %s;'
            . ' echo json_encode([function_exists("relicalbilling_config"),'
            . ' class_exists("WHMCS\\\\Module\\\\Server\\\\Relical\\\\Support\\\\HookGuard"),'
            . ' class_exists("WHMCS\\\\Module\\\\Server\\\\Relical\\\\Whmcs\\\\Schema"),'
            . ' class_exists("Composer\\\\Autoload\\\\ClassLoader", false)]);',
            var_export(self::ROOT . '/modules/addons/relicalbilling/hooks.php', true)
        );
        [$exit, $out] = self::php($code);

        self::assertSame(0, $exit, $out);
        self::assertSame(
            "HOOK DailyCronJob\nHOOK AdminAreaPage\nHOOK PreCronJob\nHOOK PreInvoicingGenerateInvoiceItems\n"
            . "HOOK InvoiceCreation\nHOOK InvoiceCancelled\nHOOK InvoiceRefunded\nHOOK InvoiceSplit\nHOOK InvoiceUnpaid\nHOOK AfterCronJob\n"
            . "HOOK DailyCronJob\nHOOK AddonActivated\nHOOK AddonSuspended\nHOOK AddonUnsuspended\nHOOK AddonTerminated\n"
            . "HOOK AddonCancelled\nHOOK AddonDeleted\nHOOK InvoicePaid\nHOOK DailyCronJob\nHOOK DailyCronJob\nHOOK ClientAreaProductDetailsOutput\n"
            . '[false,true,true,false]',
            $out
        );
    }

    /**
     * Runs $code in a fresh PHP process without this suite's autoloader.
     *
     * @return array{int, string}
     */
    private static function php(string $code): array
    {
        $process = proc_open(
            [PHP_BINARY, '-d', 'display_errors=stderr', '-r', $code],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes
        );
        self::assertIsResource($process);
        $out = (string) stream_get_contents($pipes[1]);
        $err = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $exit = proc_close($process);

        return [$exit, $out . $err];
    }
}
