<?php

declare(strict_types=1);

namespace Relical\Whmcs\Tests\Module;

use WHMCS\Module\Server\Relical\Support\Module;

/**
 * The module's version is written in four places (D8): Module::VERSION, the
 * server module's whmcs.json, the addon module's _config, and the changelog's
 * newest entry. They must agree, or a release would ship two versions.
 */
final class VersionAgreesTest extends ModuleTestCase
{
    private const ROOT = __DIR__ . '/../..';

    public function testVersionIsSemantic(): void
    {
        self::assertMatchesRegularExpression('/^(0|[1-9]\d*)\.(0|[1-9]\d*)\.(0|[1-9]\d*)$/', Module::VERSION);
    }

    public function testWhmcsJsonAgrees(): void
    {
        $json = json_decode(
            (string) file_get_contents(self::ROOT . '/modules/servers/relical/whmcs.json'),
            true,
            512,
            JSON_THROW_ON_ERROR
        );
        self::assertIsArray($json);

        self::assertSame(Module::VERSION, $json['version']);
        self::assertSame('relical', $json['name']);
        self::assertSame('whmcs-servers', $json['type']);
        self::assertSame('provisioning', $json['category']);
        self::assertSame('GPL-3.0-or-later', $json['license']);
    }

    public function testAddonConfigAgrees(): void
    {
        self::assertSame(Module::VERSION, relicalbilling_config()['version']);
    }

    public function testChangelogNewestEntryAgrees(): void
    {
        $changelog = (string) file_get_contents(self::ROOT . '/CHANGELOG.md');
        self::assertSame(1, preg_match('/^## (\S+)/m', $changelog, $m), 'CHANGELOG.md has no version entry');

        self::assertSame(Module::VERSION, $m[1]);
    }
}
