<?php

declare(strict_types=1);

namespace Noiz\Relical;

use InvalidArgumentException;
use LogicException;
use RuntimeException;
use Throwable;

/**
 * Reads and writes the settings files of design 4.6 as root: one
 * SubscriptionSettings file per Plesk subscription id and one
 * DomainSettings record per domain GUID, each 0600 in a 0700 directory,
 * written with RootFile::write under flock(<file>.lock).
 *
 * Every write:
 * - runs only as root (the web process reads and writes these files only
 *   through the root script subscription-settings.php);
 * - checks with Plesk, as root, that the subscription or domain is live and
 *   that the login acting may change it (SettingsPanel);
 * - takes the subscription lock before the domain lock when it needs both
 *   (a domain lock is never held while a subscription lock is taken);
 * - refuses the client's writes (set-client, set-client-domain) while an
 *   archive of the subscription is frozen (plan 5.9 item 8: by the
 *   administrator's freeze, a freeze of the control interface or the
 *   panel's suspension), whoever acts; the administrator's own writes stay
 *   open, so the freeze can be lifted;
 * - refuses a payload built from an older `rev` than the file's, so a page
 *   that is out of date never overwrites a newer change;
 * - appends one line to the panel audit (PanelAudit) with the section
 *   before and after and the result, refusals included. The audit file is
 *   opened before anything changes, so no change is made that cannot be
 *   audited.
 *
 * A refusal is an InvalidArgumentException with a plain message; a file
 * that cannot be read, a lock that stays busy (SettingsBusy) or a failed
 * write is a RuntimeException. A file that cannot be read is never
 * overwritten.
 *
 * The control interface's flags (setApiDomain()) are written by ApiOps,
 * which audits the call itself in the shape of contract 7b.1.
 */
final class SettingsStore
{
    /** The refusal of a client write while the subscription's archive is frozen. */
    public const FROZEN = 'the email archive is not available at the moment, so its settings cannot be changed';

    /** How long a write waits for another writer of the same file, in seconds. */
    public const LOCK_WAIT = 10.0;

    private string $subscriptionDir;
    private string $domainDir;
    private PanelAudit $audit;
    private SettingsPanel $panel;
    private Settings $global;
    /** @var callable(): string */
    private $now;
    /** @var callable(string, string): mixed */
    private $onLock;
    private float $lockWait;
    /** @var callable(): bool */
    private $isRoot;
    private int $domainLocks = 0;

    /**
     * @param callable(string, ?string): ?string $global  reads one global setting (pm_Settings::get)
     * @param ?callable(): string                $now     the time as the contract writes it
     * @param ?callable(string, string): mixed   $onLock  told each lock taken (kind, lock file), for tests
     * @param ?callable(): bool                  $isRoot  whether this process runs as root
     */
    public function __construct(
        string $subscriptionDir,
        string $domainDir,
        PanelAudit $audit,
        SettingsPanel $panel,
        callable $global,
        ?callable $now = null,
        ?callable $onLock = null,
        float $lockWait = self::LOCK_WAIT,
        ?callable $isRoot = null
    ) {
        $this->subscriptionDir = rtrim($subscriptionDir, '/');
        $this->domainDir = rtrim($domainDir, '/');
        $this->audit = $audit;
        $this->panel = $panel;
        $this->global = new Settings($global);
        $this->now = $now ?? static fn (): string => gmdate('Y-m-d\TH:i:s\Z');
        $this->onLock = $onLock ?? static fn (string $kind, string $path): mixed => null;
        $this->lockWait = $lockWait;
        $this->isRoot = $isRoot ?? static fn (): bool => function_exists('posix_geteuid') && posix_geteuid() === 0;
    }

    public static function fromPlesk(): self
    {
        return new self(
            Paths::SUBSCRIPTION_SETTINGS_DIR,
            Paths::DOMAIN_SETTINGS_DIR,
            PanelAudit::fromPlesk(),
            SettingsPanel::fromPlesk(),
            static fn (string $name, ?string $default): ?string => \pm_Settings::get($name, $default)
        );
    }

    public function subscriptionPath(string $id): string
    {
        return $this->subscriptionDir . '/' . SubscriptionSettings::id($id) . '.json';
    }

    public function domainPath(string $guid): string
    {
        return $this->domainDir . '/' . DomainSettings::guid($guid) . '.json';
    }

    // ----- reads -----

    /**
     * The subscription's file and what is in force from it
     * (EffectiveSettings::subscription()).
     *
     * @return array{exists: bool, settings: array<string, mixed>, effective: array<string, mixed>}
     */
    public function subscription(string $id): array
    {
        $doc = $this->readSubscription($id) ?? SubscriptionSettings::blank($id);

        return ['exists' => $doc['rev'] > 0, 'settings' => $doc, 'effective' => $this->effective()->subscription($doc)];
    }

    /** @return array{exists: bool, record: array<string, mixed>} */
    public function domain(string $guid): array
    {
        $record = $this->readDomain($guid);

        return ['exists' => $record !== null, 'record' => $record ?? DomainSettings::blank($guid)];
    }

    /**
     * Whether an archive of the subscription is frozen now, as the client's
     * writes are refused on it (refuseWhileFrozen()): the administrator's
     * freeze, the control interface's freeze in a record of the current
     * owner, or the panel's suspension of the webspace, the main domain or
     * an archived domain. restore-run.php asks it as root before an
     * archive restore (ArchiveRequest::frozenCheck()). Reads only.
     *
     * @throws RuntimeException when the subscription is not live, a file cannot be read or Plesk cannot say whether it is suspended
     */
    public function frozen(string $subscriptionId): bool
    {
        $live = $this->panel->subscription($subscriptionId);
        if ($live === null) {
            throw new RuntimeException(sprintf('there is no subscription with id %s', $subscriptionId));
        }

        return $this->frozenNow($subscriptionId, $live['account_id'], $this->readSubscription($subscriptionId) ?? SubscriptionSettings::blank($subscriptionId));
    }

    // ----- writes -----

    /**
     * The administrator's section of a subscription (level 2).
     *
     * @param array{rev: int, admin: array<string, mixed>} $payload from SubscriptionSettings::adminPayload()
     * @return array<string, mixed> the file as written
     */
    public function setAdmin(string $id, string $actor, array $payload): array
    {
        return $this->audited('set-admin', $actor, function (array &$line) use ($id, $actor, $payload): array {
            $live = $this->liveSubscription($id, $line);
            if (!$this->panel->isAdmin($actor)) {
                throw new InvalidArgumentException('only an administrator changes these settings');
            }

            return $this->withSubscriptionLock($id, function () use ($id, $actor, $payload, $live, &$line): array {
                $doc = $this->readSubscription($id) ?? SubscriptionSettings::blank($id);
                $line['before'] = ['rev' => $doc['rev'], 'admin' => $doc['admin']];
                self::sameRev($doc['rev'], $payload['rev']);
                $new = SubscriptionSettings::withAdmin($doc, $payload['admin'], $live['name'], $actor, ($this->now)());
                $this->writeFile($this->subscriptionPath($id), SubscriptionSettings::encode($new));
                $line['after'] = ['rev' => $new['rev'], 'admin' => $new['admin']];

                return $new;
            });
        });
    }

    /**
     * The client's section of a subscription (level 3), checked against the
     * global limits and the administrator's locks as root.
     *
     * @param array{rev: int, client: array<string, mixed>} $payload from SubscriptionSettings::clientPayload()
     * @return array<string, mixed> the file as written
     */
    public function setClient(string $id, string $actor, array $payload): array
    {
        return $this->audited('set-client', $actor, function (array &$line) use ($id, $actor, $payload): array {
            $live = $this->liveSubscription($id, $line);
            $this->mayManage($actor, $id);

            return $this->withSubscriptionLock($id, function () use ($id, $actor, $payload, $live, &$line): array {
                $doc = $this->readSubscription($id) ?? SubscriptionSettings::blank($id);
                $line['before'] = ['rev' => $doc['rev'], 'client' => $doc['client']];
                $this->refuseWhileFrozen($id, $live['account_id'], $doc);
                self::sameRev($doc['rev'], $payload['rev']);
                $new = SubscriptionSettings::withClient($doc, $payload['client'], $this->effective(), $this->global->clientLimits(), $live['name'], $actor, ($this->now)());
                $this->writeFile($this->subscriptionPath($id), SubscriptionSettings::encode($new));
                $line['after'] = ['rev' => $new['rev'], 'client' => $new['client']];

                return $new;
            });
        });
    }

    /**
     * The administrator's switch of a domain (Automatic, On, Off). The
     * record is taken over for the domain's current owner account.
     *
     * @param array{rev: int, admin: array{archive: string}} $payload from DomainSettings::adminPayload()
     * @return array<string, mixed> the record as written
     */
    public function setAdminDomain(string $guid, string $actor, array $payload): array
    {
        return $this->audited('set-admin-domain', $actor, function (array &$line) use ($guid, $actor, $payload): array {
            $live = $this->liveDomain($guid, $line);
            if (!$this->panel->isAdmin($actor)) {
                throw new InvalidArgumentException('only an administrator changes these settings');
            }

            return $this->withDomainLock($guid, function () use ($guid, $actor, $payload, $live, &$line): array {
                return $this->writeDomain($guid, 'admin', $payload, $live, $actor, $line);
            });
        });
    }

    /**
     * The client's switch-off of a domain, where the global `client_may`
     * has `domain_off` and the subscription does not lock it. Refused for a
     * record set under another account: those switches are the
     * administrator's to take over.
     *
     * @param array{rev: int, client: array{off: bool}} $payload from DomainSettings::clientPayload()
     * @return array<string, mixed> the record as written
     */
    public function setClientDomain(string $guid, string $actor, array $payload): array
    {
        return $this->audited('set-client-domain', $actor, function (array &$line) use ($guid, $actor, $payload): array {
            $live = $this->liveDomain($guid, $line);
            $subscriptionId = $live['subscription_id'];
            $this->mayManage($actor, $subscriptionId);

            return $this->withSubscriptionLock($subscriptionId, function () use ($guid, $actor, $payload, $live, $subscriptionId, &$line): array {
                $doc = $this->readSubscription($subscriptionId) ?? SubscriptionSettings::blank($subscriptionId);
                $this->refuseWhileFrozen($subscriptionId, $live['account_id'], $doc);
                $locks = $doc['admin']['locks'];

                return $this->withDomainLock($guid, function () use ($guid, $actor, $payload, $live, $locks, &$line): array {
                    $record = $this->readDomain($guid) ?? DomainSettings::blank($guid);
                    if (!DomainSettings::applies($record, $live['account_id'])) {
                        throw new InvalidArgumentException('the archiving switches of this domain were set under another account; ask your provider');
                    }
                    $allowed = $this->effective()->clientMay('domain_off', $locks);
                    if ($record['client'] !== $payload['client'] && !$allowed) {
                        throw new InvalidArgumentException('switching archiving off for a domain is set by your provider');
                    }

                    return $this->writeDomain($guid, 'client', $payload, $live, $actor, $line);
                });
            });
        });
    }

    /**
     * The control interface's flags of a domain (contract 7b.2), for
     * ApiOps, which has read the domain from Plesk as root ($live) and
     * audits the call itself. `archive-enable` sets `api.archive` to `on`,
     * `archive-end` to `ended`, `archive-freeze` and `archive-unfreeze` set
     * `api.frozen`; nothing else in the record can be changed here, and
     * nothing here deletes a record or an archive.
     *
     * Idempotent by state: when the flag already has its value in the record
     * as it applies to the domain's current owner, nothing is written and
     * `changed` is false. A record set under another account does not
     * apply, so the write starts from a blank record (keeping its `rev`):
     * the switches set under the other account never come to apply to the
     * new owner. The write takes only the domain's lock.
     *
     * @param array{id: string, guid: string, name: string, subscription_id: string, account_id: string} $live
     * @return array{changed: bool, before: array<string, mixed>, after: array<string, mixed>, record: array<string, mixed>}
     *   before and after are the record's `api` section as it applied
     */
    public function setApiDomain(array $live, string $actor, string $operation, ?string $requestId): array
    {
        if (!($this->isRoot)()) {
            throw new RuntimeException('the settings files are written only as root, through control.php');
        }
        [$key, $value] = match ($operation) {
            'archive-enable' => ['archive', 'on'],
            'archive-end' => ['archive', 'ended'],
            'archive-freeze' => ['frozen', true],
            'archive-unfreeze' => ['frozen', false],
            default => throw new InvalidArgumentException(sprintf('"%s" does not change a domain record', $operation)),
        };
        $guid = DomainSettings::guid($live['guid']);

        return $this->withDomainLock($guid, function () use ($guid, $live, $actor, $key, $value, $requestId): array {
            $stored = $this->readDomain($guid);
            $record = $stored !== null && DomainSettings::applies($stored, $live['account_id'])
                ? $stored
                : array_replace(DomainSettings::blank($guid), ['rev' => $stored['rev'] ?? 0]);
            $before = $record['api'];
            if ($before[$key] === $value) {
                return ['changed' => false, 'before' => $before, 'after' => $before, 'record' => $record];
            }
            $now = ($this->now)();
            $after = array_replace($before, [$key => $value, 'since' => $now, 'last_request' => $requestId]);
            $new = DomainSettings::with($record, 'api', $after, $live, $actor, $now);
            $this->writeFile($this->domainPath($guid), DomainSettings::encode($new));

            return ['changed' => true, 'before' => $before, 'after' => $new['api'], 'record' => $new];
        });
    }

    /** The resolution of design 4.6 with the global settings as they are now. */
    public function effectiveSettings(): EffectiveSettings
    {
        return $this->effective();
    }

    // ----- locks -----

    /**
     * Runs $fn holding the subscription file's lock. Never under a domain
     * lock: the order is subscription first, then domain.
     *
     * @template T
     * @param callable(): T $fn
     * @return T
     */
    public function withSubscriptionLock(string $id, callable $fn): mixed
    {
        if ($this->domainLocks > 0) {
            throw new LogicException('a subscription lock is never taken while a domain lock is held');
        }

        return $this->locked('subscription', $this->subscriptionPath($id) . '.lock', $fn);
    }

    /**
     * Runs $fn holding the domain record's lock.
     *
     * @template T
     * @param callable(): T $fn
     * @return T
     */
    public function withDomainLock(string $guid, callable $fn): mixed
    {
        $path = $this->domainPath($guid) . '.lock';
        $this->domainLocks++;
        try {
            return $this->locked('domain', $path, $fn);
        } finally {
            $this->domainLocks--;
        }
    }

    // ----- internals -----

    /** The resolution of design 4.6 with the global settings as they are now. */
    private function effective(): EffectiveSettings
    {
        return EffectiveSettings::fromSettings($this->global);
    }

    /**
     * @param array{rev: int}&array<string, mixed>                                                    $payload
     * @param array{id: string, guid: string, name: string, subscription_id: string, account_id: string} $live
     * @param array<string, mixed>                                                                    $line
     * @return array<string, mixed>
     */
    private function writeDomain(string $guid, string $section, array $payload, array $live, string $actor, array &$line): array
    {
        $record = $this->readDomain($guid) ?? DomainSettings::blank($guid);
        $line['before'] = ['rev' => $record['rev'], 'account_id' => $record['account_id'], $section => $record[$section]];
        self::sameRev($record['rev'], $payload['rev']);
        $new = DomainSettings::with($record, $section, $payload[$section], $live, $actor, ($this->now)());
        $this->writeFile($this->domainPath($guid), DomainSettings::encode($new));
        $line['after'] = ['rev' => $new['rev'], 'account_id' => $new['account_id'], $section => $new[$section]];

        return $new;
    }

    /**
     * Runs one write with its audit line.
     *
     * @param callable(array<string, mixed>&): array<string, mixed> $write
     * @return array<string, mixed>
     */
    private function audited(string $kind, string $actor, callable $write): array
    {
        if (!($this->isRoot)()) {
            throw new RuntimeException('the settings files are written only as root, through subscription-settings.php');
        }
        $handle = $this->audit->open();
        $line = [
            'actor' => $actor, 'kind' => $kind, 'subscription' => null, 'domain' => null,
            'before' => null, 'after' => null, 'request' => null, 'source_address' => null, 'result' => 'ok',
        ];
        try {
            $out = $write($line);
        } catch (InvalidArgumentException $e) {
            $line['after'] = null;
            $line['result'] = 'refused: ' . $e->getMessage();
            $this->audit->write($handle, $line);
            fclose($handle);
            throw $e;
        } catch (Throwable $e) {
            $line['after'] = null;
            $line['result'] = 'failed: ' . $e->getMessage();
            $this->audit->write($handle, $line);
            fclose($handle);
            throw $e;
        }
        try {
            $this->audit->write($handle, $line);
        } finally {
            fclose($handle);
        }

        return $out;
    }

    /**
     * @param array<string, mixed> $line
     * @return array{id: string, name: string, account_id: string}
     */
    private function liveSubscription(string $id, array &$line): array
    {
        $line['subscription'] = ['id' => $id, 'name' => null];
        $live = $this->panel->subscription($id);
        if ($live === null) {
            throw new InvalidArgumentException(sprintf('there is no subscription with id %s', $id));
        }
        $line['subscription'] = ['id' => $id, 'name' => $live['name']];

        return $live;
    }

    /**
     * @param array<string, mixed> $line
     * @return array{id: string, guid: string, name: string, subscription_id: string, account_id: string}
     */
    private function liveDomain(string $guid, array &$line): array
    {
        $line['domain'] = ['guid' => $guid, 'id' => null, 'name' => null];
        $live = $this->panel->domain($guid);
        if ($live === null) {
            throw new InvalidArgumentException(sprintf('no live domain has the GUID %s', $guid));
        }
        $line['domain'] = ['guid' => $guid, 'id' => $live['id'], 'name' => $live['name']];
        $subscription = $this->panel->subscription($live['subscription_id']);
        $line['subscription'] = ['id' => $live['subscription_id'], 'name' => $subscription['name'] ?? null];

        return $live;
    }

    /**
     * Refuses a client write while an archive of the subscription is
     * frozen (frozenNow()). Called under the subscription lock.
     *
     * @param array<string, mixed> $doc the subscription's settings
     * @throws InvalidArgumentException FROZEN
     * @throws RuntimeException when Plesk cannot say whether the subscription is suspended
     */
    private function refuseWhileFrozen(string $subscriptionId, string $accountId, array $doc): void
    {
        if ($this->frozenNow($subscriptionId, $accountId, $doc)) {
            throw new InvalidArgumentException(self::FROZEN);
        }
    }

    /**
     * Whether an archive of the subscription is frozen: the
     * administrator's freeze of the subscription; the panel's suspension
     * of the webspace, of the main domain or of a domain that is archived
     * (amendment A3); or the control interface's freeze of one of its
     * domains, in a record written under the current owner.
     *
     * @param array<string, mixed> $doc the subscription's settings
     * @throws RuntimeException when Plesk cannot say whether the subscription is suspended
     */
    private function frozenNow(string $subscriptionId, string $accountId, array $doc): bool
    {
        if ($doc['admin']['frozen'] === true) {
            return true;
        }
        $standing = $this->panel->standing($subscriptionId);
        if ($standing === null) {
            throw new RuntimeException(sprintf('Plesk could not say whether subscription %s is suspended', $subscriptionId));
        }
        if ($standing['suspended']) {
            return true;
        }
        foreach ($standing['domains'] as $domain) {
            $record = $this->readDomain($domain['guid']);
            $applies = $record !== null && DomainSettings::applies($record, $accountId);
            if ($applies && $record['api']['frozen'] === true) {
                return true;
            }
            if ($domain['suspended'] !== true) {
                continue;
            }
            // Only the main domain can be switched on by the plan item, and
            // its suspension counts whether it is archived or not.
            if ($domain['main'] || ($applies && $this->effective()->domain($doc, $record, [
                'account_id' => $accountId, 'main' => false, 'plan_item' => false, 'panel_suspended' => false,
            ])['on'])) {
                return true;
            }
        }

        return false;
    }

    private function mayManage(string $actor, string $subscriptionId): void
    {
        if (!$this->panel->mayManage($actor, $subscriptionId)) {
            throw new InvalidArgumentException(sprintf('you may not change the settings of subscription %s', $subscriptionId));
        }
    }

    private static function sameRev(int $stored, int $sent): void
    {
        if ($stored !== $sent) {
            throw new InvalidArgumentException('these settings were changed since the page was opened; open it again and repeat the change');
        }
    }

    /** @return ?array<string, mixed> */
    private function readSubscription(string $id): ?array
    {
        $json = $this->readFile($this->subscriptionPath($id));
        try {
            return $json === null ? null : SubscriptionSettings::decode($json, $id);
        } catch (InvalidArgumentException $e) {
            throw new RuntimeException(sprintf('%s cannot be read (%s); it is left as it is', $this->subscriptionPath($id), $e->getMessage()));
        }
    }

    /** @return ?array<string, mixed> */
    private function readDomain(string $guid): ?array
    {
        $json = $this->readFile($this->domainPath($guid));
        try {
            return $json === null ? null : DomainSettings::decode($json, $guid);
        } catch (InvalidArgumentException $e) {
            throw new RuntimeException(sprintf('%s cannot be read (%s); it is left as it is', $this->domainPath($guid), $e->getMessage()));
        }
    }

    private function readFile(string $path): ?string
    {
        if (is_link($path)) {
            throw new RuntimeException(sprintf('%s is a symbolic link', $path));
        }
        if (!file_exists($path)) {
            return null;
        }
        $json = @file_get_contents($path);
        if ($json === false) {
            throw new RuntimeException(sprintf('could not read %s', $path));
        }

        return $json;
    }

    private function writeFile(string $path, string $content): void
    {
        RootFile::ensureDir(dirname($path), 0700);
        RootFile::write($path, $content, 0600);
    }

    /**
     * @template T
     * @param callable(): T $fn
     * @return T
     */
    private function locked(string $kind, string $path, callable $fn): mixed
    {
        RootFile::ensureDir(dirname($path), 0700);
        if (is_link($path)) {
            throw new RuntimeException(sprintf('%s is a symbolic link', $path));
        }
        $previousUmask = umask(0077);
        try {
            $handle = @fopen($path, 'c');
        } finally {
            umask($previousUmask);
        }
        if ($handle === false) {
            throw new RuntimeException(sprintf('could not open %s', $path));
        }
        try {
            $deadline = microtime(true) + $this->lockWait;
            while (!flock($handle, LOCK_EX | LOCK_NB)) {
                if (microtime(true) >= $deadline) {
                    throw new SettingsBusy('busy: another change to these settings is being saved; try again in a moment');
                }
                usleep(50000);
            }
            ($this->onLock)($kind, $path);
            try {
                return $fn();
            } finally {
                flock($handle, LOCK_UN);
            }
        } finally {
            fclose($handle);
        }
    }
}
