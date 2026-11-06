<?php

declare(strict_types=1);

namespace Relical\Whmcs\Tests\Module;

use Relical\Whmcs\Tests\Stubs\HookRegistry;
use WHMCS\Module\Server\Relical\Support\Factory;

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
        self::assertSame([], $config['fields']);
    }

    public function testHooksFileRegistersNothingYet(): void
    {
        $this->loadHooks();

        self::assertSame([], HookRegistry::all());
    }

    public function testTransportSeamIsOffByDefault(): void
    {
        self::assertNull(Factory::$transportFactory);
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
            '[{"DisplayName":"Relical for WHMCS","APIVersion":"1.1","RequiresServer":true},[],"0.1.0",false]',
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
