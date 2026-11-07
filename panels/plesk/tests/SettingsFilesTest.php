<?php

declare(strict_types=1);

namespace Noiz\Relical\Tests;

use Noiz\Relical\EffectiveSettings;
use Noiz\Relical\Inventory;
use Noiz\Relical\Settings;
use Noiz\Relical\SettingsFiles;
use Noiz\Relical\SubscriptionSettings;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * inventory.php's read of the settings directories (SettingsFiles) and
 * the backup retention it puts in the inventory from them
 * (Inventory::withSettings, through EffectiveSettings).
 */
final class SettingsFilesTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/relical-settings-files-' . bin2hex(random_bytes(6));
        mkdir($this->dir, 0700);
    }

    protected function tearDown(): void
    {
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->dir, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST) as $file) {
            $file->isDir() && !$file->isLink() ? rmdir($file->getPathname()) : unlink($file->getPathname());
        }
        rmdir($this->dir);
    }

    private static function fixture(string $name): string
    {
        return (string) file_get_contents(__DIR__ . '/fixtures/contract/' . $name);
    }

    public function testEveryFileOfTheDirectoryIsReadAndBrokenOnesAreNamed(): void
    {
        mkdir($this->dir . '/subscriptions', 0700);
        $d = $this->dir . '/subscriptions/';
        file_put_contents($d . '17.json', self::fixture('subscription-settings.json'));
        file_put_contents($d . '17.json.lock', '');
        file_put_contents($d . '18.json', '{"format": "relical-subscription-settings"}');
        file_put_contents($d . '19.json', self::fixture('subscription-settings.json')); // the file of 17 under 19's name
        symlink($d . '17.json', $d . '20.json');
        file_put_contents($d . '017.json', self::fixture('subscription-settings.json'));
        file_put_contents($d . 'notes.txt', 'x');

        $got = SettingsFiles::subscriptions($this->dir . '/subscriptions');

        self::assertSame(['17'], array_map('strval', array_keys($got['files'])));
        self::assertSame(7, $got['files']['17']['rev']);
        self::assertSame(['18', '19', '20'], array_map('strval', array_keys($got['unreadable'])));
        self::assertStringContainsString('18.json cannot be read', $got['unreadable']['18']);
        self::assertStringContainsString('not those of subscription 19', $got['unreadable']['19']);
        self::assertStringContainsString('not a regular file', $got['unreadable']['20']);
    }

    public function testTheDomainRecordsAreReadByGUID(): void
    {
        mkdir($this->dir . '/domains', 0700);
        file_put_contents($this->dir . '/domains/' . SettingsFakes::SHOP_GUID . '.json', self::fixture('domain-settings.json'));
        file_put_contents($this->dir . '/domains/' . SettingsFakes::OTHER_GUID . '.json', self::fixture('domain-settings.json'));

        $got = SettingsFiles::domains($this->dir . '/domains');

        self::assertSame([SettingsFakes::SHOP_GUID], array_keys($got['files']));
        self::assertSame('on', $got['files'][SettingsFakes::SHOP_GUID]['api']['archive']);
        self::assertSame([SettingsFakes::OTHER_GUID], array_keys($got['unreadable']));
    }

    public function testAMissingDirectoryHoldsNothing(): void
    {
        self::assertSame(['files' => [], 'unreadable' => []], SettingsFiles::subscriptions($this->dir . '/none'));
    }

    public function testADirectoryThatCannotBeReadIsAnError(): void
    {
        symlink($this->dir, $this->dir . '/link');
        try {
            SettingsFiles::subscriptions($this->dir . '/link');
            self::fail('a symlinked directory was read');
        } catch (RuntimeException $e) {
            self::assertStringContainsString('symbolic link', $e->getMessage());
        }
        file_put_contents($this->dir . '/file', 'x');
        $this->expectException(RuntimeException::class);
        SettingsFiles::subscriptions($this->dir . '/file');
    }

    // ----- the inventory -----

    /** @return array<string, mixed> an inventory of 17 (example.test) and 18 (other.example.test) */
    private static function inventory(): array
    {
        $sub = static fn (string $id, string $name): array => ['id' => $id, 'name' => $name, 'retention' => null];

        return ['version' => 2, 'subscriptions' => [$sub('17', 'example.test'), $sub('18', 'other.example.test')], 'skipped' => []];
    }

    private static function effective(array $global = []): EffectiveSettings
    {
        return EffectiveSettings::fromSettings(new Settings(static fn (string $n, ?string $d): ?string => $global[$n] ?? $d));
    }

    public function testTheInventoryCarriesEachSubscriptionsRetention(): void
    {
        $doc = SubscriptionSettings::decode(self::fixture('subscription-settings.json'), '17');
        $want = json_decode(self::fixture('inventory.json'), true)['subscriptions'][0]['retention'];

        $got = Inventory::withSettings(self::inventory(), ['17' => $doc], [], null, self::effective());

        self::assertSame($want, $got['subscriptions'][0]['retention'], "the client's backup copies");
        self::assertNull($got['subscriptions'][1]['retention'], 'no file: the server retention');
        self::assertSame([], $got['skipped']);

        // The same file under limits that no longer allow 40 copies: ignored, not clamped.
        $got = Inventory::withSettings(self::inventory(), ['17' => $doc], [], null, self::effective(['backup_last_max' => '20']));
        self::assertNull($got['subscriptions'][0]['retention']);

        $doc['admin']['backup_retention'] = ['daily' => 7, 'weekly' => 0, 'monthly' => 0, 'last' => 0];
        $doc['admin']['locks'][] = 'copies';
        $got = Inventory::withSettings(self::inventory(), ['17' => $doc], [], null, self::effective());
        self::assertSame(['daily' => 7, 'weekly' => 0, 'monthly' => 0, 'last' => 0], $got['subscriptions'][0]['retention']);
    }

    public function testAnUnreadableFileKeepsEverySnapshotAndFailsTheRun(): void
    {
        $got = Inventory::withSettings(self::inventory(), [], ['18' => '/etc/relical/subscriptions/18.json cannot be read (bad)'], null, self::effective());

        self::assertNull($got['subscriptions'][0]['retention']);
        self::assertSame(Inventory::KEEP_EVERYTHING, $got['subscriptions'][1]['retention']);
        self::assertCount(1, $got['skipped']);
        self::assertSame('other.example.test', $got['skipped'][0]['name']);
        self::assertTrue($got['skipped'][0]['invalid']);
        self::assertStringContainsString('18.json cannot be read (bad)', $got['skipped'][0]['reason']);
        self::assertStringContainsString('keep every snapshot', $got['skipped'][0]['reason']);
    }

    public function testAnUnreadableDirectoryKeepsEverySnapshotOfEverySubscription(): void
    {
        $got = Inventory::withSettings(self::inventory(), [], [], 'could not read the directory /etc/relical/subscriptions', self::effective());

        foreach ($got['subscriptions'] as $subscription) {
            self::assertSame(Inventory::KEEP_EVERYTHING, $subscription['retention']);
        }
        self::assertCount(2, $got['skipped']);
        foreach ($got['skipped'] as $skip) {
            self::assertTrue($skip['invalid']);
        }
    }

    public function testKeepingEverythingIsAValidRetentionForTheCore(): void
    {
        $r = Inventory::KEEP_EVERYTHING;
        self::assertSame(\Noiz\Relical\ConfigWriter::retention($r), $r);
    }

    public function testTheInventoryScriptUsesTheSameResolution(): void
    {
        $source = (string) file_get_contents(__DIR__ . '/../plib/scripts/inventory.php');

        self::assertStringContainsString('SettingsFiles::subscriptions(Paths::SUBSCRIPTION_SETTINGS_DIR)', $source);
        self::assertStringContainsString('Inventory::withSettings(', $source);
        self::assertStringContainsString('$settings = Settings::fromPlesk();', $source);
        self::assertStringContainsString('$effective = EffectiveSettings::fromSettings($settings);', $source);
        self::assertStringContainsString('Inventory::withSettings($inventory, $settingsFiles[\'files\'], $settingsFiles[\'unreadable\'], $settingsError, $effective)', $source);
        self::assertLessThan(strpos($source, 'echo json_encode($inventory'), strpos($source, 'Inventory::withSettings('));
    }
}
