<?php

declare(strict_types=1);

namespace Noiz\Relical\Tests;

use Noiz\Relical\ApiCall;
use Noiz\Relical\ApiHook;
use Noiz\Relical\ApiOps;
use Noiz\Relical\ControlPanel;
use Noiz\Relical\PanelAudit;
use Noiz\Relical\SettingsPanel;
use Noiz\Relical\SettingsStore;

/**
 * The contract's sample server (docs/contract/0.3.0.md, "Fixtures") for
 * the control interface's tests: Plesk as arrays (ControlPanel), the
 * settings files and domain records in a temporary directory, and the
 * usage document. The settings of example.test are
 * fixtures/contract/subscription-settings.json, the record of
 * shop.example.test is domain-settings.json, the usage document is
 * usage.json; nohost.example.test carries the administrator's switch Off.
 *
 * call() runs one call the way the hook does it: Plesk's parameters go
 * through ApiCall to the argument of control.php and back, then ApiOps
 * answers as root; hook() runs ApiHook with control.php played the same
 * way.
 */
final class ApiWorld
{
    public const SUB_GUID = '6f1c2d3e-4b5a-4c6d-8e7f-9a0b1c2d3e4f';
    public const SHOP_GUID = '0a1b2c3d-4e5f-4a6b-8c7d-9e0f1a2b3c4d';
    public const NOHOST_GUID = '7d8e9f0a-1b2c-4d3e-8f4a-5b6c7d8e9f0a';
    public const SECOND_GUID = '1e2f3a4b-5c6d-4e7f-8a9b-0c1d2e3f4a5b';
    public const NOW = '2026-11-06T13:00:00Z';
    public const ADDRESS = '192.0.2.10';

    public string $dir;

    /** @var array<string, array<string, mixed>> subscription id => as ControlPanel::subscription() */
    public array $subscriptions;

    /** @var array<string, string> login => whether it is an administrator */
    public array $admins = ['admin' => true];

    /** @var array<string, mixed> the global settings */
    public array $global = [];

    public bool $pleskDown = false;

    /** Plesk fails (not "not found") in the lookups by name and by domain id. */
    public bool $lookupsDown = false;

    /** @var list<array{string, int, array<string, string>, array<string, string>}> */
    public array $actionLog = [];

    public float $lockWait = 0.3;

    /** The size at which the control interface's audit files are rotated, and how many are kept. */
    public int $auditMaxBytes = PanelAudit::MAX_BYTES;
    public int $auditKeep = PanelAudit::KEEP;

    public function __construct()
    {
        $this->dir = sys_get_temp_dir() . '/relical-api-' . bin2hex(random_bytes(6));
        mkdir($this->dir, 0700);
        mkdir($this->dir . '/etc/subscriptions', 0700, true);
        mkdir($this->dir . '/etc/domains', 0700, true);
        mkdir($this->dir . '/var', 0700, true);
        $this->subscriptions = [
            '17' => self::subscription('17', 'example.test', ['id' => '5', 'login' => 'cust1', 'type' => 'customer'], true, [
                self::domain('17', self::SUB_GUID, 'example.test', true),
                self::domain('23', self::SHOP_GUID, 'shop.example.test', false),
            ]),
            '31' => self::subscription('31', 'nohost.example.test', ['id' => '8', 'login' => 'cust4', 'type' => 'customer'], false, [
                self::domain('31', self::NOHOST_GUID, 'nohost.example.test', true),
            ]),
        ];
        copy(self::fixture('subscription-settings.json'), $this->dir . '/etc/subscriptions/17.json');
        copy(self::fixture('domain-settings.json'), $this->dir . '/etc/domains/' . self::SHOP_GUID . '.json');
        $this->writeRecord(self::NOHOST_GUID, [
            'domain_id' => '31', 'name_at_write' => 'nohost.example.test', 'subscription_id_at_write' => '31', 'account_id' => '8', 'rev' => 1,
            'admin' => ['archive' => 'off'], 'updated' => '2026-11-04T10:00:00Z', 'updated_by' => 'admin',
        ]);
        copy(self::fixture('usage.json'), $this->usagePath());
    }

    public static function fixture(string $name): string
    {
        return __DIR__ . '/fixtures/contract/' . $name;
    }

    /** @return array<string, mixed> */
    public static function load(string $name): array
    {
        return json_decode((string) file_get_contents(self::fixture($name)), true, 512, JSON_THROW_ON_ERROR);
    }

    /**
     * @param array{id: string, login: string, type: string}  $account
     * @param list<array<string, mixed>>                      $domains
     * @return array<string, mixed>
     */
    public static function subscription(string $id, string $name, array $account, bool $planItem, array $domains, bool $suspended = false): array
    {
        return ['id' => $id, 'name' => $name, 'account' => $account, 'webspace_suspended' => $suspended, 'plan_item' => $planItem, 'domains' => $domains];
    }

    /** @return array<string, mixed> */
    public static function domain(string $id, string $guid, string $name, bool $main, bool $suspended = false, bool $mail = true): array
    {
        return ['id' => $id, 'guid' => $guid, 'name' => $name, 'main' => $main, 'mail' => $mail, 'suspended' => $suspended];
    }

    public function usagePath(): string
    {
        return $this->dir . '/var/usage.json';
    }

    public function auditPath(): string
    {
        return $this->dir . '/var/panel/audit.jsonl';
    }

    /** Where the refused calls of a session that is not an administrator's are audited. */
    public function deniedPath(): string
    {
        return $this->dir . '/var/panel/audit-denied.jsonl';
    }

    public function recordPath(string $guid): string
    {
        return $this->dir . '/etc/domains/' . $guid . '.json';
    }

    /** @param array<string, mixed> $usage */
    public function writeUsage(array $usage): void
    {
        file_put_contents($this->usagePath(), json_encode($usage, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
    }

    /**
     * Writes a domain record: the blank record with $over replaced.
     *
     * @param array<string, mixed> $over
     */
    public function writeRecord(string $guid, array $over): void
    {
        $record = array_replace([
            'format' => 'relical-domain-settings', 'version' => 1, 'guid' => $guid,
            'domain_id' => null, 'name_at_write' => null, 'subscription_id_at_write' => null, 'account_id' => null, 'rev' => 1,
            'admin' => ['archive' => 'auto'], 'client' => ['off' => false],
            'api' => ['archive' => 'none', 'frozen' => false, 'since' => null, 'last_request' => null],
            'updated' => self::NOW, 'updated_by' => 'admin',
        ], $over);
        file_put_contents($this->recordPath($guid), json_encode($record, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n");
    }

    /** @return ?array<string, mixed> */
    public function record(string $guid): ?array
    {
        $path = $this->recordPath($guid);

        return is_file($path) ? json_decode((string) file_get_contents($path), true, 32, JSON_THROW_ON_ERROR) : null;
    }

    /** @return list<array<string, mixed>> */
    public function auditLines(): array
    {
        return self::lines($this->auditPath());
    }

    /** @return list<array<string, mixed>> the refusals (deniedPath()) */
    public function deniedLines(): array
    {
        return self::lines($this->deniedPath());
    }

    /** @return list<array<string, mixed>> */
    private static function lines(string $path): array
    {
        if (!is_file($path)) {
            return [];
        }
        $out = [];
        foreach (array_filter(explode("\n", (string) file_get_contents($path)), 'strlen') as $line) {
            $out[] = json_decode($line, true, 32, JSON_THROW_ON_ERROR);
        }

        return $out;
    }

    /** The settings store, root. */
    public function store(): SettingsStore
    {
        $none = static fn (): ?array => null;

        return new SettingsStore(
            $this->dir . '/etc/subscriptions',
            $this->dir . '/etc/domains',
            new PanelAudit($this->dir . '/var/panel/settings-audit.jsonl', static fn (): string => self::NOW),
            new SettingsPanel($none, $none, static fn (): bool => false, static fn (): bool => false, $none),
            fn (string $name, ?string $default): ?string => array_key_exists($name, $this->global) ? (string) $this->global[$name] : $default,
            static fn (): string => self::NOW,
            null,
            $this->lockWait,
            static fn (): bool => true
        );
    }

    public function panel(): ControlPanel
    {
        $down = function (): void {
            if ($this->pleskDown) {
                throw new \RuntimeException('Plesk API-RPC error: the panel did not answer');
            }
        };
        $lookupDown = function (): void {
            if ($this->lookupsDown) {
                throw new \RuntimeException('Plesk SDK error: the database did not answer');
            }
        };
        $byId = function (string $id) use ($lookupDown): ?array {
            $lookupDown();
            foreach ($this->subscriptions as $sub) {
                foreach ($sub['domains'] as $d) {
                    if ($d['id'] === $id) {
                        return ['id' => $id, 'name' => $d['name'], 'guid' => $d['guid'], 'subscription_id' => $sub['id']];
                    }
                }
            }

            return null;
        };

        return new ControlPanel(
            function (string $id) use ($down): ?array {
                $down();

                return $this->subscriptions[$id] ?? null;
            },
            function (string $id) use ($lookupDown): ?string {
                $lookupDown();

                return $this->subscriptions[$id]['name'] ?? null;
            },
            function (string $name) use ($lookupDown): ?string {
                $lookupDown();
                foreach ($this->subscriptions as $sub) {
                    if ($sub['name'] === $name) {
                        return $sub['id'];
                    }
                }

                return null;
            },
            $byId,
            fn (string $login): bool => $this->admins[$login] ?? false
        );
    }

    public function ops(): ApiOps
    {
        return new ApiOps(
            $this->panel(),
            $this->store(),
            new PanelAudit($this->auditPath(), static fn (): string => self::NOW, $this->auditMaxBytes, $this->auditKeep),
            new PanelAudit($this->deniedPath(), static fn (): string => self::NOW, $this->auditMaxBytes, $this->auditKeep),
            $this->usagePath(),
            static fn (): string => 'host.example.test'
        );
    }

    /**
     * One call as the hook hands it to control.php, answered as root.
     *
     * @param array<string, mixed> $fields
     * @return array{code: int, answer: ?array<string, mixed>}
     */
    public function call(string $operation, array $fields, string $login = 'admin'): array
    {
        return $this->callParams([$operation => $fields], $login);
    }

    /** @return array{code: int, answer: ?array<string, mixed>} */
    public function callParams(mixed $params, string $login = 'admin'): array
    {
        $arg = ApiCall::fromPlesk($params, true, $login, self::ADDRESS)->toArg();

        return $this->ops()->handle(ApiCall::fromArgs(['--call', $arg]));
    }

    /**
     * The hook, with control.php played by ApiOps in this world.
     *
     * @param ?callable(list<string>): array<string, mixed> $run another control.php
     */
    public function hook(?callable $run = null): ApiHook
    {
        $run ??= function (array $args): array {
            $out = $this->ops()->handle(ApiCall::fromArgs($args));
            if ($out['answer'] === null) {
                return ['code' => ApiOps::EXIT_DENIED, 'data' => null, 'stdout' => '{"error": "permission denied"}', 'stderr' => 'permission denied', 'timed_out' => false];
            }
            $json = json_encode($out['answer'], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);

            return ['code' => $out['answer']['ok'] ? 0 : 1, 'data' => $out['answer'], 'stdout' => $json . "\n", 'stderr' => '', 'timed_out' => false];
        };

        return new ApiHook($run, function (string $event, int $id, array $old, array $new): void {
            $this->actionLog[] = [$event, $id, $old, $new];
        });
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

    /**
     * The usage document at 15:10 (contract timeline): the run of 15:00
     * held the archive of example.test, which therefore left `domains`.
     *
     * @return array<string, mixed>
     */
    public static function usageAfterTheHold(): array
    {
        $usage = self::load('usage.json');
        $entry = null;
        foreach ($usage['domains'] as $i => $d) {
            if ($d['domain']['guid'] === self::SUB_GUID) {
                $entry = $d;
                unset($usage['domains'][$i]);
            }
        }
        $usage['domains'] = array_values($usage['domains']);
        $a = $entry['archive'];
        $usage['held_archives'][] = [
            'archive' => $a['id'], 'last_domain' => $entry['domain'], 'last_subscription' => $entry['subscription'],
            'last_account' => $entry['account'], 'state' => 'held', 'held_reason' => 'off',
            'held_since' => '2026-11-06T15:00:00Z', 'purge_due' => '2027-11-06T15:00:00Z',
            'destination_owner' => $a['destination_owner'], 'archived_bytes' => $a['archived_bytes'],
            'stored_bytes' => $a['stored_bytes'], 'bytes_at_provider' => $a['bytes_at_provider'],
            'last_run' => $a['last_run'], 'last_success' => $a['last_success'],
        ];
        $usage['generated'] = '2026-11-06T15:00:00Z';

        return $usage;
    }
}
