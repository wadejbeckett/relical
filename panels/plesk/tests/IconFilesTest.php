<?php

declare(strict_types=1);

namespace Noiz\Relical\Tests;

use PHPUnit\Framework\TestCase;

/**
 * The extension's stand-in icon (shortlist option 2, "Kept R") until the
 * owner picks one: the three files Plesk reads from _meta/icons, and the
 * Backups button's icon in htdocs/images. Each is the shortlist's file
 * byte for byte; the shortlist lies outside the repository, so its files
 * are pinned here by their SHA-256.
 */
final class IconFilesTest extends TestCase
{
    private const PANEL = __DIR__ . '/../';

    /** Each shipped file: its size in pixels and the SHA-256 of the shortlist file it was copied from. */
    private const FILES = [
        // 2-kept-r-tile-32.png
        '_meta/icons/32x32.png' => [32, '1eb694abb162f4488539e9d5523ec8c8236ca2e2778d0f1345c2a804146f74c3'],
        // 2-kept-r-tile-64.png
        '_meta/icons/64x64.png' => [64, 'fc9916bc5aa30d775742c021c6bf5cd1cc1f27e76e745e6612116988783e556b'],
        // 2-kept-r-tile-128.png
        '_meta/icons/128x128.png' => [128, '773ca29a78bac54a8aad3a9a1421416c413a26d08b1b185b1e018d4c1bd30048'],
        // 2-kept-r-32.png
        'htdocs/images/backups.png' => [32, '7079ef09ec71624821765951f325be58786752953fc7e26d260384caa0e0cc18'],
    ];

    /** @return iterable<string, array{string, int, string}> */
    public static function files(): iterable
    {
        foreach (self::FILES as $path => [$size, $sha]) {
            yield $path => [$path, $size, $sha];
        }
    }

    /** @dataProvider files */
    public function testTheIconIsAPngOfItsSizeCopiedFromTheShortlist(string $path, int $size, string $sha): void
    {
        $file = self::PANEL . $path;
        self::assertFileExists($file);
        $info = getimagesize($file);
        self::assertIsArray($info, $path);
        self::assertSame([$size, $size], [$info[0], $info[1]], $path);
        self::assertSame(IMAGETYPE_PNG, $info[2], $path);
        self::assertSame($sha, hash_file('sha256', $file), $path . ' is the shortlist file byte for byte');
    }

    public function testTheReadmeSaysTheIconIsAStandIn(): void
    {
        $readme = (string) file_get_contents(self::PANEL . '_meta/icons/README.md');

        self::assertStringNotContainsString('not drawn yet', $readme);
        self::assertStringContainsString('stand-in', $readme);
        self::assertStringContainsString('htdocs/images/backups.png', $readme);
        foreach (['32x32.png', '64x64.png', '128x128.png'] as $name) {
            self::assertStringContainsString($name, $readme);
        }
    }
}
