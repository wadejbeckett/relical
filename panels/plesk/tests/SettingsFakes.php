<?php

declare(strict_types=1);

namespace Noiz\Relical\Tests;

use Noiz\Relical\PanelAudit;
use Noiz\Relical\SettingsPanel;
use Noiz\Relical\SettingsStore;

/**
 * A settings store in a temporary directory with a panel made of arrays,
 * for SubscriptionSettingsTest and DomainSettingsTest.
 *
 * The panel: subscription 17 (example.test) and 18 (other.example.test),
 * owned by the customers cust1 (account 5) and cust2 (account 6); the
 * domains example.test (17, the subscription itself) and
 * shop.example.test (23) in subscription 17, other.example.test (18) in
 * subscription 18. `admin` is the administrator; a customer manages the
 * subscriptions of its own account.
 */
final class SettingsFakes
{
    public const SUB_GUID = '6f1c2d3e-4b5a-4c6d-8e7f-9a0b1c2d3e4f';
    public const SHOP_GUID = '0a1b2c3d-4e5f-4a6b-8c7d-9e0f1a2b3c4d';
    public const OTHER_GUID = '7d8e9f0a-1b2c-4d3e-8f4a-5b6c7d8e9f0a';
    public const NOW = '2026-11-06T09:12:00Z';

    public string $dir;

    /** @var array<string, array{id: string, name: string, account_id: string}> */
    public array $subscriptions = [
        '17' => ['id' => '17', 'name' => 'example.test', 'account_id' => '5'],
        '18' => ['id' => '18', 'name' => 'other.example.test', 'account_id' => '6'],
    ];

    /** @var array<string, array{id: string, guid: string, name: string, subscription_id: string, account_id: string}> */
    public array $domains = [
        self::SUB_GUID => ['id' => '17', 'guid' => self::SUB_GUID, 'name' => 'example.test', 'subscription_id' => '17', 'account_id' => '5'],
        self::SHOP_GUID => ['id' => '23', 'guid' => self::SHOP_GUID, 'name' => 'shop.example.test', 'subscription_id' => '17', 'account_id' => '5'],
        self::OTHER_GUID => ['id' => '18', 'guid' => self::OTHER_GUID, 'name' => 'other.example.test', 'subscription_id' => '18', 'account_id' => '6'],
    ];

    /**
     * What Plesk says about each subscription's suspension (SettingsPanel::standing()):
     * the webspace and each of its domains. A subscription missing here
     * reads as "Plesk did not answer".
     *
     * @var array<string, array{suspended: bool, domains: list<array{guid: string, main: bool, suspended: bool}>}>
     */
    public array $standing = [
        '17' => ['suspended' => false, 'domains' => [
            ['guid' => self::SUB_GUID, 'main' => true, 'suspended' => false],
            ['guid' => self::SHOP_GUID, 'main' => false, 'suspended' => false],
        ]],
        '18' => ['suspended' => false, 'domains' => [
            ['guid' => self::OTHER_GUID, 'main' => true, 'suspended' => false],
        ]],
    ];

    /** @var array<string, string> customer login => account id */
    public array $accounts = ['cust1' => '5', 'cust2' => '6'];

    /** @var array<string, mixed> the global settings (pm_Settings) the client limits are read from */
    public array $global = [];

    /** @var list<string> every lock taken, as "kind:file name" */
    public array $locks = [];

    public bool $root = true;

    public function __construct()
    {
        $this->dir = sys_get_temp_dir() . '/relical-settings-' . bin2hex(random_bytes(6));
        mkdir($this->dir, 0700);
    }

    public function store(float $lockWait = 0.3): SettingsStore
    {
        $panel = new SettingsPanel(
            fn (string $id): ?array => $this->subscriptions[$id] ?? null,
            fn (string $guid): ?array => $this->domains[$guid] ?? null,
            static fn (string $login): bool => $login === 'admin',
            function (string $login, string $subscriptionId): bool {
                if ($login === 'admin') {
                    return true;
                }

                return isset($this->accounts[$login], $this->subscriptions[$subscriptionId])
                    && $this->subscriptions[$subscriptionId]['account_id'] === $this->accounts[$login];
            },
            fn (string $id): ?array => $this->standing[$id] ?? null
        );

        return new SettingsStore(
            $this->dir . '/etc/subscriptions',
            $this->dir . '/etc/domains',
            new PanelAudit($this->audit(), static fn (): string => self::NOW),
            $panel,
            fn (string $name, ?string $default): ?string => array_key_exists($name, $this->global) ? (string) $this->global[$name] : $default,
            static fn (): string => self::NOW,
            fn (string $kind, string $path) => $this->locks[] = $kind . ':' . basename($path),
            $lockWait,
            fn (): bool => $this->root
        );
    }

    public function audit(): string
    {
        return $this->dir . '/var/panel/audit.jsonl';
    }

    /** @return list<array<string, mixed>> */
    public function auditLines(): array
    {
        if (!is_file($this->audit())) {
            return [];
        }
        $lines = array_filter(explode("\n", (string) file_get_contents($this->audit())), 'strlen');

        return array_values(array_map(static fn (string $l): array => json_decode($l, true, 32, JSON_THROW_ON_ERROR), $lines));
    }

    public function subscriptionFile(string $id): string
    {
        return $this->dir . '/etc/subscriptions/' . $id . '.json';
    }

    public function domainFile(string $guid): string
    {
        return $this->dir . '/etc/domains/' . $guid . '.json';
    }

    public function cleanUp(): void
    {
        $it = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($this->dir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($it as $file) {
            $file->isDir() && !$file->isLink() ? rmdir($file->getPathname()) : unlink($file->getPathname());
        }
        rmdir($this->dir);
    }

    /** @param array<string, mixed> $value */
    public static function json(array $value): string
    {
        return json_encode($value, JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR);
    }

    /** @return array<string, mixed> an administrator section that sets nothing */
    public static function admin(array $over = []): array
    {
        return array_replace([
            'mode' => null, 'age_days' => null, 'keep_flagged' => null, 'interval_hours' => null,
            'backup_retention' => null, 'locks' => [], 'frozen' => false,
        ], $over);
    }

    /** @return array<string, mixed> a client payload section that chooses nothing */
    public static function client(array $over = []): array
    {
        return array_replace([
            'mode' => null, 'age_days' => null, 'interval_hours' => null, 'backup_last' => null,
            'single_copy_ack' => false,
        ], $over);
    }
}
