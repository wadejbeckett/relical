<?php

// SPDX-License-Identifier: GPL-3.0-or-later

declare(strict_types=1);

namespace Relical\Whmcs\Tests\Support;

use WHMCS\Module\Server\Relical\Api\Credentials;
use WHMCS\Module\Server\Relical\Api\Envelope;
use WHMCS\Module\Server\Relical\Api\Exception\ResponseTooLargeException;
use WHMCS\Module\Server\Relical\Api\Exception\TransportException;
use WHMCS\Module\Server\Relical\Api\HttpTransportInterface;

/**
 * A behavioural double of Relical for Plesk's control interface (plan D7,
 * level 3): Plesk's agent.php with the extension's ApiRpc hook behind it, as
 * contract docs/contract/0.3.0.md sections 4.5, 4.6 and 7b state them.
 *
 * sampleServer() is the contract's sample server, read in place from the
 * shared fixtures under panels/plesk/tests/fixtures/contract/: the panel
 * from inventory.json (subscriptions, owners, domains and GUIDs, the plan
 * item, the switches the inventory shows) and domain-settings.json (the
 * domain record it holds), the core from usage.json (the usage document
 * the extension answers from) and config.json (the hold period). Nothing of
 * the api/ fixtures is read: they are what FakeRelicalPleskTest requires
 * the answers to be.
 *
 * State per domain GUID: subscription, id, name, mail, mode, destination
 * owner, and the domain record (administrator switch, client switch-off,
 * api.archive, api.frozen, since, last request, owner account). State per
 * subscription: name, owner account, panel status, plan item, the
 * administrator's freeze, and whether its clients may switch a domain off.
 * The archive state is the usage document; coreRun() plays the core's next
 * run on it (holds, resumes, freezes, names). Tests script renames, moves,
 * removals and faults; whatever the contract does not state (an unknown
 * operation, busy on a read, the core state "blocked" in archive-get) throws
 * a LogicException so that a test can never pass on invented behaviour.
 */
final class FakeRelicalPlesk implements HttpTransportInterface
{
    /** The shared contract fixtures, read in place. */
    public const FIXTURES = __DIR__ . '/../../../../panels/plesk/tests/fixtures/contract';

    /** The administrator's secret key of the sample server. */
    public const ADMIN_KEY = 'example-admin-key';

    public const KEY_ADMIN = 'admin';

    /** A customer's key: Plesk passes the call, the hook refuses it with 1006 (F38, F39). */
    public const KEY_CUSTOMER = 'customer';

    /** A key used from an address it is not bound to: refused by Plesk with 11003 (F40). */
    public const KEY_OTHER_ADDRESS = 'other-address';

    /** The answer never arrives; nothing changed. */
    public const FAULT_TIMEOUT = 'timeout';

    /** The call is carried out and its answer lost: the caller cannot tell it from FAULT_TIMEOUT. */
    public const FAULT_TIMEOUT_AFTER_CHANGE = 'timeout-after-change';

    public const FAULT_OVERSIZE = 'oversize';

    /** An answer that is not XML. */
    public const FAULT_MALFORMED = 'malformed';

    /** An answer whose <json> holds no JSON. */
    public const FAULT_NOT_JSON = 'not-json';

    /** The hook's pm_Exception('Permission denied', 1006). */
    public const FAULT_PERMISSION_DENIED = 'permission-denied';

    /** The settings lock was not obtained (only where a control call takes it). */
    public const FAULT_BUSY = 'busy';

    public const FAULT_INTERNAL = 'internal';

    public const API_VERSION = 1;

    public const OPERATIONS = [
        'info', 'subscription-get', 'archive-get', 'archive-enable', 'archive-freeze', 'archive-unfreeze', 'archive-end', 'usage',
    ];

    /** Contract 7b.2: subscription pair, domain pair, request_id. */
    private const TAKES = [
        'info' => ['none', 'none', false],
        'subscription-get' => ['required', 'none', true],
        'archive-get' => ['required', 'required', true],
        'archive-enable' => ['required', 'required', true],
        'archive-freeze' => ['required', 'required', true],
        'archive-unfreeze' => ['required', 'required', true],
        'archive-end' => ['required', 'required', true],
        'usage' => ['optional', 'optional', true],
    ];

    private const CONTROL = ['archive-enable', 'archive-freeze', 'archive-unfreeze', 'archive-end'];

    private const FIELDS = ['subscription_id', 'subscription_name', 'domain_id', 'domain_name', 'request_id'];

    private const ID = '/^[1-9][0-9]{0,9}$/D';

    private const NAME = '/^(?=.{1,253}$)[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?(?:\.[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?)*$/D';

    private const REQUEST_ID = '/^[A-Za-z0-9][A-Za-z0-9._:-]{0,127}$/D';

    private const APPLIES = 'at the next archive run, within one hour';

    private const TRANSPORT_FAULTS = [self::FAULT_TIMEOUT, self::FAULT_OVERSIZE];

    /** @var array<string, string> key => role */
    private array $keys = [self::ADMIN_KEY => self::KEY_ADMIN];

    /** @var array<string, array{id: string, login: string, type: string}> */
    private array $accounts = [];

    /** @var array<string, array{id: string, name: string, account: string, panel_status: string, plan_item: bool, admin_frozen: bool, domain_off_allowed: bool, main: string}> */
    private array $subscriptions = [];

    /** @var array<string, array{guid: string, id: string, name: string, subscription: string, mail: bool, mode: string, destination_owner: string}> */
    private array $domains = [];

    /** @var array<string, array{account_id: string, admin: string, client_off: bool, api: string, api_frozen: bool, since: ?string, last_request: ?string}> */
    private array $records = [];

    /** @var array<string, mixed> the usage document of contract 4.5 */
    private array $usage;

    /** @var array<string, array<string, mixed>> the last domains[] entry of each held archive, by archive id */
    private array $heldEntries = [];

    private bool $usageReadable = true;

    private int $holdDays = 365;

    private string $now = '2026-11-06T13:00:00Z';

    private string $extensionVersion = '0.3.0-1';

    /** @var list<string> */
    private array $faults = [];

    /** @var list<array{operation: string, fields: array<string, ?string>}> */
    private array $calls = [];

    /** An empty server: no subscription, an empty usage document. */
    public function __construct(string $serverId = 'host.example.test')
    {
        $this->usage = [
            'format' => 'relical-usage', 'version' => 1, 'generated' => $this->now, 'server_id' => $serverId,
            'relical' => '0.3.0', 'domains' => [], 'subscriptions' => [], 'held_archives' => [],
        ];
    }

    /** The sample server of the contract, at 13:00 on 6 November 2026, before the control-interface calls. */
    public static function sampleServer(): self
    {
        $usage = self::readJson('usage.json');
        $inventory = self::readJson('inventory.json');
        $record = self::readJson('domain-settings.json');
        $config = self::readJson('config.json');

        $fake = new self(self::string($usage['server_id'] ?? null));
        $fake->usage = $usage;
        $archive = $config['archive'] ?? null;
        $fake->holdDays = is_array($archive) && is_int($archive['hold_days'] ?? null) ? $archive['hold_days'] : 365;
        $usageArchives = [];
        foreach (self::listOf($usage['domains'] ?? null) as $entry) {
            $usageArchives[self::string($entry['domain']['guid'] ?? null)] = $entry['archive'];
        }

        $known = [];
        foreach (self::listOf($inventory['skipped'] ?? null) as $skip) {
            foreach (self::listOf($skip['guids'] ?? null) as $guid) {
                $known[] = $guid;
            }
        }
        $off = [];
        foreach (self::listOf($inventory['domains_off'] ?? null) as $entry) {
            $off[self::string($entry['guid'] ?? null)] = self::listOf($entry['off_by'] ?? null);
        }

        $unplaced = [];
        foreach (self::listOf($inventory['subscriptions'] ?? null) as $subscription) {
            $owner = $subscription['owner'];
            $fake->addAccount(self::string($owner['id']), self::string($owner['login']), self::string($owner['type']));
            $id = self::string($subscription['id']);
            $name = self::string($subscription['name']);
            $archive = $subscription['archive'] ?? null;
            $listed = is_array($archive) ? self::listOf($archive['domains'] ?? null) : [];
            $mode = is_array($archive) ? self::string($archive['mode']) : 'copy';
            $main = null;
            foreach ($listed as $domain) {
                if ($domain['name'] === $name) {
                    $main = $domain;
                }
            }
            if ($main === null) {
                $unplaced[] = $id;
                $main = ['id' => $id, 'name' => $name, 'guid' => ''];
            }
            $fake->subscriptions[$id] = [
                'id' => $id, 'name' => $name, 'account' => self::string($owner['id']),
                'panel_status' => self::string($subscription['panel_status']), 'plan_item' => false, 'admin_frozen' => false,
                'domain_off_allowed' => false, 'main' => self::string($main['guid']),
            ];
            $domains = [$main];
            foreach ($listed as $domain) {
                if ($domain !== $main) {
                    $domains[] = $domain;
                }
            }
            foreach ($domains as $domain) {
                $guid = self::string($domain['guid']);
                $fake->domains[$guid] = [
                    'guid' => $guid, 'id' => self::string($domain['id']), 'name' => self::string($domain['name']),
                    'subscription' => $id, 'mail' => in_array($domain['name'], self::listOf($subscription['mail_domains'] ?? null), true),
                    'mode' => $mode,
                    'destination_owner' => self::string($usageArchives[$guid]['destination_owner'] ?? 'provider'),
                ];
                $known[] = $guid;
                $enabledBy = self::listOf($domain['enabled_by'] ?? []);
                $frozenBy = self::listOf($domain['frozen_by'] ?? []);
                if (in_array('plan', $enabledBy, true) && $guid === $fake->subscriptions[$id]['main']) {
                    $fake->subscriptions[$id]['plan_item'] = true;
                }
                if (in_array('api', $enabledBy, true) || in_array('admin', $enabledBy, true) || in_array('api', $frozenBy, true)) {
                    $fake->records[$guid] = self::defaultRecord(self::string($owner['id']));
                    $fake->records[$guid]['api'] = in_array('api', $enabledBy, true) ? 'on' : 'none';
                    $fake->records[$guid]['admin'] = in_array('admin', $enabledBy, true) ? 'on' : 'auto';
                    $fake->records[$guid]['api_frozen'] = in_array('api', $frozenBy, true);
                }
            }
        }

        // A subscription without an archive object names its main domain only
        // by name; its GUID is the one domains_off entry no skip entry and no
        // archive names (nohost.example.test, switched off by the administrator).
        $loose = array_values(array_diff(array_keys($off), $known));
        if (count($unplaced) !== count($loose) || count($loose) > 1) {
            throw new \RuntimeException('the sample inventory no longer pairs its domains_off GUIDs with its subscriptions');
        }
        foreach ($unplaced as $i => $id) {
            $guid = $loose[$i];
            $placeholder = $fake->domains[''];
            unset($fake->domains['']);
            $placeholder['guid'] = $guid;
            $fake->domains[$guid] = $placeholder;
            $fake->subscriptions[$id]['main'] = $guid;
        }
        foreach ($off as $guid => $by) {
            if (!isset($fake->domains[$guid])) {
                continue;
            }
            $account = $fake->subscriptions[$fake->domains[$guid]['subscription']]['account'];
            $fake->records[$guid] ??= self::defaultRecord($account);
            if (in_array('admin', $by, true)) {
                $fake->records[$guid]['admin'] = 'off';
            }
            if (in_array('client', $by, true)) {
                $fake->records[$guid]['client_off'] = true;
                $fake->subscriptions[$fake->domains[$guid]['subscription']]['domain_off_allowed'] = true;
            }
            if (in_array('api', $by, true)) {
                $fake->records[$guid]['api'] = 'ended';
            }
        }

        $guid = self::string($record['guid'] ?? null);
        if (!isset($fake->domains[$guid])) {
            throw new \RuntimeException('the sample domain record names a domain the inventory does not list');
        }
        $api = $record['api'];
        $fake->records[$guid] = [
            'account_id' => self::string($record['account_id']), 'admin' => self::string($record['admin']['archive']),
            'client_off' => (bool) $record['client']['off'], 'api' => self::string($api['archive']), 'api_frozen' => (bool) $api['frozen'],
            'since' => is_string($api['since']) ? $api['since'] : null,
            'last_request' => is_string($api['last_request']) ? $api['last_request'] : null,
        ];

        return $fake;
    }

    // ---- the transport -------------------------------------------------

    public function post(Credentials $credentials, string $packet): string
    {
        $fault = $this->faults[0] ?? null;
        if ($fault !== null && in_array($fault, self::TRANSPORT_FAULTS, true)) {
            array_shift($this->faults);
            if ($fault === self::FAULT_OVERSIZE) {
                throw new ResponseTooLargeException('the fake Relical for Plesk answered more than the size cap');
            }
            throw new TransportException('Plesk at ' . $credentials->serverKey() . ' could not be reached: timed out');
        }

        $role = null;
        foreach ($this->keys as $key => $keyRole) {
            if ($credentials->keyHeader() === 'KEY: ' . $key) {
                $role = $keyRole;
            }
        }
        if ($role === null) {
            return Envelope::systemErrorResponse(1001, 'Incorrect username or password. Try again.');
        }
        if ($role === self::KEY_OTHER_ADDRESS) {
            return Envelope::systemErrorResponse(11003, 'PleskAPIInvalidSecretKeyException : Invalid secret key usage. Please check logs for details.');
        }

        [$operation, $given] = $this->readPacket($packet);
        $this->calls[] = ['operation' => $operation, 'fields' => array_map(
            static fn (array|string $value): ?string => is_string($value) ? $value : null,
            $given
        )];
        if ($role === self::KEY_CUSTOMER) {
            return Envelope::errorResponse(1006, 'Permission denied');
        }
        if (!in_array($operation, self::OPERATIONS, true)) {
            throw new \LogicException('the contract has no operation ' . $operation);
        }

        $fault = array_shift($this->faults);
        switch ($fault) {
            case self::FAULT_PERMISSION_DENIED:
                return Envelope::errorResponse(1006, 'Permission denied');
            case self::FAULT_MALFORMED:
                return '<html><body>502 Bad Gateway</body></html>';
            case self::FAULT_NOT_JSON:
                return Envelope::response($operation, '{"ok": true,');
            case self::FAULT_INTERNAL:
                return $this->answer($operation, self::error('internal', 'the request could not be completed'));
        }

        $refusal = $this->check($operation, $given);
        if ($refusal !== null) {
            return $this->answer($operation, $refusal);
        }
        /** @var array<string, string> $fields */
        $fields = $given;
        if ($fault === self::FAULT_BUSY) {
            if (!in_array($operation, self::CONTROL, true)) {
                throw new \LogicException('the contract has busy only for a control call that takes the settings lock, not ' . $operation);
            }

            return $this->answer($operation, self::error('busy', 'the settings are being changed by another request; try again'));
        }

        $answer = $this->handle($operation, $fields);
        if ($fault === self::FAULT_TIMEOUT_AFTER_CHANGE) {
            throw new TransportException('Plesk at ' . $credentials->serverKey() . ' could not be reached: timed out');
        }

        return $this->answer($operation, $answer);
    }

    // ---- scripting -----------------------------------------------------

    public function addKey(string $key, string $role): void
    {
        if (!in_array($role, [self::KEY_ADMIN, self::KEY_CUSTOMER, self::KEY_OTHER_ADDRESS], true)) {
            throw new \InvalidArgumentException('unknown key role ' . $role);
        }
        $this->keys[$key] = $role;
    }

    /** The time control calls record as api.since. */
    public function setNow(string $iso): void
    {
        $this->now = self::time($iso);
    }

    public function setExtensionVersion(string $version): void
    {
        $this->extensionVersion = $version;
    }

    /**
     * The next $times calls fail with $fault (a FAULT_* constant), in order
     * after any fault already queued.
     */
    public function failNext(string $fault, int $times = 1): void
    {
        $all = [
            self::FAULT_TIMEOUT, self::FAULT_TIMEOUT_AFTER_CHANGE, self::FAULT_OVERSIZE, self::FAULT_MALFORMED,
            self::FAULT_NOT_JSON, self::FAULT_PERMISSION_DENIED, self::FAULT_BUSY, self::FAULT_INTERNAL,
        ];
        if (!in_array($fault, $all, true) || $times < 1) {
            throw new \InvalidArgumentException('unknown fault ' . $fault);
        }
        for ($i = 0; $i < $times; $i++) {
            $this->faults[] = $fault;
        }
    }

    /** While false, every answer that needs the usage document is internal (contract 7b.2). */
    public function setUsageReadable(bool $readable): void
    {
        $this->usageReadable = $readable;
    }

    public function addAccount(string $id, string $login, string $type = 'customer'): void
    {
        $this->accounts[$id] = ['id' => $id, 'login' => $login, 'type' => $type];
    }

    /** A subscription with its main domain, whose id is the subscription's and whose GUID is $mainGuid. */
    public function addSubscription(string $id, string $name, string $accountId, string $mainGuid, bool $mail = true): void
    {
        if (isset($this->subscriptions[$id]) || isset($this->domains[$mainGuid]) || !isset($this->accounts[$accountId])) {
            throw new \InvalidArgumentException('subscription ' . $id . ' cannot be added');
        }
        $this->subscriptions[$id] = [
            'id' => $id, 'name' => $name, 'account' => $accountId, 'panel_status' => 'active', 'plan_item' => false,
            'admin_frozen' => false, 'domain_off_allowed' => false, 'main' => $mainGuid,
        ];
        $this->domains[$mainGuid] = [
            'guid' => $mainGuid, 'id' => $id, 'name' => $name, 'subscription' => $id, 'mail' => $mail,
            'mode' => 'copy', 'destination_owner' => 'provider',
        ];
    }

    public function addDomain(string $subscriptionId, string $id, string $name, string $guid, bool $mail = true): void
    {
        $this->subscription($subscriptionId);
        if (isset($this->domains[$guid])) {
            throw new \InvalidArgumentException('a domain with GUID ' . $guid . ' exists');
        }
        $this->domains[$guid] = [
            'guid' => $guid, 'id' => $id, 'name' => $name, 'subscription' => $subscriptionId, 'mail' => $mail,
            'mode' => 'copy', 'destination_owner' => 'provider',
        ];
    }

    /** Renames the subscription and its main domain (Plesk keeps both ids and GUIDs, F26-F29). */
    public function renameSubscription(string $id, string $name): void
    {
        $subscription = $this->subscription($id);
        $this->subscriptions[$id]['name'] = $name;
        $this->domains[$subscription['main']]['name'] = $name;
    }

    public function renameDomain(string $guid, string $name): void
    {
        $domain = $this->domain($guid);
        $this->domains[$guid]['name'] = $name;
        if ($this->subscriptions[$domain['subscription']]['main'] === $guid) {
            $this->subscriptions[$domain['subscription']]['name'] = $name;
        }
    }

    /**
     * Moves a domain to another subscription. By default it keeps its id and
     * GUID, which the contract assumes and Plesk has not shown (open fact O1);
     * $newId or $newGuid script the other outcome.
     */
    public function moveDomain(string $guid, string $toSubscriptionId, ?string $newId = null, ?string $newGuid = null): void
    {
        $domain = $this->domain($guid);
        $this->subscription($toSubscriptionId);
        if ($this->subscriptions[$domain['subscription']]['main'] === $guid) {
            throw new \InvalidArgumentException('a main domain does not move without its subscription');
        }
        $domain['subscription'] = $toSubscriptionId;
        $domain['id'] = $newId ?? $domain['id'];
        unset($this->domains[$guid]);
        $domain['guid'] = $newGuid ?? $guid;
        $this->domains[$domain['guid']] = $domain;
    }

    public function removeDomain(string $guid): void
    {
        $domain = $this->domain($guid);
        if ($this->subscriptions[$domain['subscription']]['main'] === $guid) {
            throw new \InvalidArgumentException('a main domain is removed with its subscription');
        }
        unset($this->domains[$guid]);
    }

    public function removeSubscription(string $id): void
    {
        $this->subscription($id);
        foreach ($this->domains as $guid => $domain) {
            if ($domain['subscription'] === $id) {
                unset($this->domains[$guid]);
            }
        }
        unset($this->subscriptions[$id]);
    }

    /** 'active' or 'suspended' (Plesk suspended or disabled, contract 4.2). */
    public function setPanelStatus(string $subscriptionId, string $status): void
    {
        if (!in_array($status, ['active', 'suspended'], true)) {
            throw new \InvalidArgumentException('panel_status is active or suspended');
        }
        $this->subscription($subscriptionId);
        $this->subscriptions[$subscriptionId]['panel_status'] = $status;
    }

    /** Whether the subscription's plans carry relical-mail. */
    public function setPlanItem(string $subscriptionId, bool $on): void
    {
        $this->subscription($subscriptionId);
        $this->subscriptions[$subscriptionId]['plan_item'] = $on;
    }

    /** The subscription file's admin.frozen. */
    public function setAdminFrozen(string $subscriptionId, bool $frozen): void
    {
        $this->subscription($subscriptionId);
        $this->subscriptions[$subscriptionId]['admin_frozen'] = $frozen;
    }

    /** domain_off in the subscription's client_may and not locked. */
    public function setClientMayDomainOff(string $subscriptionId, bool $may): void
    {
        $this->subscription($subscriptionId);
        $this->subscriptions[$subscriptionId]['domain_off_allowed'] = $may;
    }

    /** The administrator's switch: auto, on or off. An administrator write gives the record the current owner. */
    public function setAdminSwitch(string $guid, string $switch): void
    {
        if (!in_array($switch, ['auto', 'on', 'off'], true)) {
            throw new \InvalidArgumentException('the administrator switch is auto, on or off');
        }
        $this->writeRecord($guid, ['admin' => $switch]);
    }

    /** The client's switch-off, which counts only where setClientMayDomainOff allows it. */
    public function setClientOff(string $guid, bool $off): void
    {
        $record = $this->records[$guid] ?? self::defaultRecord($this->subscriptions[$this->domain($guid)['subscription']]['account']);
        $record['client_off'] = $off;
        $this->records[$guid] = $record;
    }

    /** Switches the domain's mail service on or off in Plesk. */
    public function setMail(string $guid, bool $mail): void
    {
        $this->domain($guid);
        $this->domains[$guid]['mail'] = $mail;
    }

    public function setMode(string $guid, string $mode): void
    {
        $this->domain($guid);
        $this->domains[$guid]['mode'] = $mode;
    }

    public function setDestinationOwner(string $guid, string $owner): void
    {
        $this->domain($guid);
        $this->domains[$guid]['destination_owner'] = $owner;
    }

    /** Sets the hold period the core applies (config archive.hold_days). */
    public function setHoldDays(int $days): void
    {
        $this->holdDays = $days;
    }

    /**
     * Sets the sizes of the domain's archive in the usage document, as the
     * core measures them (bytes_at_provider follows its destination owner).
     */
    public function setSizes(string $guid, int $archivedBytes, int $storedBytes, string $measuredAt): void
    {
        $at = self::time($measuredAt);
        foreach ($this->usageDomains() as $i => $entry) {
            if ($entry['domain']['guid'] === $guid) {
                $archive = $entry['archive'];
                $archive['archived_bytes'] = $archivedBytes;
                $archive['archived_bytes_measured_at'] = $at;
                $archive['stored_bytes'] = $storedBytes;
                $archive['stored_bytes_measured_at'] = $at;
                $archive['bytes_at_provider'] = $archive['destination_owner'] === 'provider' ? $storedBytes : 0;
                $this->usage['domains'][$i]['archive'] = $archive;

                return;
            }
        }
        throw new \InvalidArgumentException('no archive in the usage document for ' . $guid);
    }

    /**
     * Adds a held archive to the usage document as Plesk would list it,
     * with the names given (tests of how the module shows values that
     * come straight from Plesk). It is listed only; no domain is changed.
     */
    public function addHeldArchive(string $archiveId, string $guid, string $domain, string $subscription, string $login, string $reason): void
    {
        $at = $this->now;
        $this->usage['held_archives'][] = [
            'archive' => $archiveId,
            'last_domain' => ['id' => '901', 'name' => $domain, 'guid' => $guid],
            'last_subscription' => ['id' => '902', 'name' => $subscription],
            'last_account' => ['id' => '903', 'login' => $login, 'type' => 'customer'],
            'state' => 'held', 'held_reason' => $reason, 'held_since' => $at,
            'purge_due' => (new \DateTimeImmutable($at))->modify('+' . $this->holdDays . ' days')->format('Y-m-d\TH:i:s\Z'),
            'destination_owner' => 'provider', 'archived_bytes' => 2048, 'stored_bytes' => 1024, 'bytes_at_provider' => 1024,
        ];
    }

    /**
     * Purges a held archive, as Plesk's administrator does with the typed
     * purge action (phase 3 6.4): it leaves held_archives[] and can no
     * longer be resumed.
     */
    public function purgeArchive(string $archiveId): void
    {
        $held = self::listOf($this->usage['held_archives'] ?? []);
        $kept = array_values(array_filter($held, static fn (mixed $entry): bool => !is_array($entry) || ($entry['archive'] ?? null) !== $archiveId));
        if (count($kept) === count($held)) {
            throw new \InvalidArgumentException('no held archive ' . $archiveId);
        }
        $this->usage['held_archives'] = $kept;
        unset($this->heldEntries[$archiveId]);
    }

    /** Sets when the domain's archive last ran and last succeeded, as the usage document gives them. */
    public function setLastSuccess(string $guid, string $at): void
    {
        $at = self::time($at);
        foreach ($this->usageDomains() as $i => $entry) {
            if ($entry['domain']['guid'] === $guid) {
                $this->usage['domains'][$i]['archive']['last_run'] = $at;
                $this->usage['domains'][$i]['archive']['last_success'] = $at;

                return;
            }
        }
        throw new \InvalidArgumentException('no archive in the usage document for ' . $guid);
    }

    /**
     * Sets bytes_at_provider of the domain's archive in the usage document
     * apart from its stored bytes (the provider's storage holding more than
     * the archive's packed size, until the core's next run).
     */
    public function setBytesAtProvider(string $guid, int $bytes): void
    {
        foreach ($this->usageDomains() as $i => $entry) {
            if ($entry['domain']['guid'] === $guid) {
                $this->usage['domains'][$i]['archive']['bytes_at_provider'] = $bytes;

                return;
            }
        }
        throw new \InvalidArgumentException('no archive in the usage document for ' . $guid);
    }

    /**
     * The core's next run at $at, as far as the contract states it: an
     * archive whose domain no longer resolves on (or no longer exists) is
     * held with reason off, one whose domain changed account with reason
     * owner-changed (4.6); a held archive whose own domain (same GUID, same
     * account) resolves on resumes (6.2); a domain that resolves on with
     * mail and has no archive gets a new one; states, freezes, names, the
     * mode and the destination owner (with bytes_at_provider) follow the
     * panel; the usage document is written at $at.
     */
    public function coreRun(string $at): void
    {
        $at = self::time($at);
        $purge = (new \DateTimeImmutable($at))->modify('+' . $this->holdDays . ' days')->format('Y-m-d\TH:i:s\Z');
        $domains = [];
        $held = self::listOf($this->usage['held_archives'] ?? []);
        $archived = [];

        foreach ($this->usageDomains() as $entry) {
            $guid = self::string($entry['domain']['guid']);
            $archived[$guid] = true;
            $domain = $this->domains[$guid] ?? null;
            $resolution = $domain === null ? null : $this->resolve($guid);
            if ($entry['archive']['state'] === 'blocked') {
                if ($domain !== null) {
                    $domains[] = $this->followPanel($entry, $guid);
                }
                continue;
            }
            $owner = $domain === null ? null : $this->subscriptions[$domain['subscription']]['account'];
            if ($resolution === null || !$resolution['on'] || $owner !== $entry['account']['id']) {
                $reason = $resolution !== null && $resolution['on'] ? 'owner-changed' : 'off';
                $held[] = $this->hold($entry, $reason, $at, $purge);
                continue;
            }
            $entry = $this->followPanel($entry, $guid);
            $archive = $entry['archive'];
            if ($resolution['state'] === 'frozen' && $archive['state'] !== 'frozen') {
                $archive['frozen_since'] = $at;
            } elseif ($resolution['state'] === 'active') {
                $archive['frozen_since'] = null;
            }
            $archive['state'] = $resolution['state'];
            $archive['enabled_by'] = $resolution['enabled_by'];
            $archive['frozen_by'] = $resolution['frozen_by'];
            $entry['archive'] = $archive;
            $domains[] = $entry;
        }

        // The last held archive of each GUID, found once per run.
        $ownHeldOf = [];
        foreach ($held as $i => $entry) {
            $ownHeldOf[self::string($entry['last_domain']['guid'])] = $i;
        }
        foreach ($this->domains as $guid => $domain) {
            $resolution = $this->resolve($guid);
            if (isset($archived[$guid]) || !$resolution['on']) {
                continue;
            }
            $account = $this->subscriptions[$domain['subscription']]['account'];
            $ownHeld = $ownHeldOf[$guid] ?? null;
            if ($ownHeld !== null) {
                $entry = $held[$ownHeld];
                if ($entry['last_account']['id'] !== $account || !isset($this->heldEntries[self::string($entry['archive'])])) {
                    continue;
                }
                unset($held[$ownHeld]);
                $resumed = $this->heldEntries[self::string($entry['archive'])];
                unset($this->heldEntries[self::string($entry['archive'])]);
                $resumed = $this->followPanel($resumed, $guid);
                $resumed['archive'] = array_merge($resumed['archive'], [
                    'state' => $resolution['state'], 'enabled_by' => $resolution['enabled_by'], 'frozen_by' => $resolution['frozen_by'],
                    'active_since' => $at, 'frozen_since' => $resolution['state'] === 'frozen' ? $at : null,
                    'held_since' => null, 'purge_due' => null,
                ]);
                $domains[] = $resumed;
                continue;
            }
            if (!$domain['mail']) {
                continue;
            }
            $domains[] = $this->followPanel([
                'domain' => [], 'subscription' => [], 'account' => [],
                'archive' => [
                    'id' => 'a' . substr(hash('sha256', $guid . $at), 0, 16), 'state' => $resolution['state'],
                    'enabled_by' => $resolution['enabled_by'], 'frozen_by' => $resolution['frozen_by'],
                    'mode' => $domain['mode'], 'destination_owner' => $domain['destination_owner'],
                    'archived_bytes' => 0, 'archived_bytes_measured_at' => null, 'stored_bytes' => 0, 'stored_bytes_measured_at' => null,
                    'stored_bytes_method' => 'packed-sum', 'bytes_at_provider' => 0, 'mailboxes' => 0, 'messages' => 0,
                    'oldest_message' => null, 'newest_message' => null, 'active_since' => $at,
                    'frozen_since' => $resolution['state'] === 'frozen' ? $at : null, 'held_since' => null, 'purge_due' => null,
                    'last_run' => null, 'last_success' => null, 'first_pass_complete' => false,
                ],
            ], $guid);
        }

        $this->usage['generated'] = $at;
        $this->usage['domains'] = $domains;
        $this->usage['subscriptions'] = $this->usageSubscriptions($domains);
        $this->usage['held_archives'] = array_values($held);
    }

    // ---- observation ---------------------------------------------------

    /**
     * Every call that reached the hook, in order, with its fields as the hook
     * was given them (null for a value Plesk passed as an array).
     *
     * @return list<array{operation: string, fields: array<string, ?string>}>
     */
    public function calls(): array
    {
        return $this->calls;
    }

    /**
     * The stored domain record, whether or not it applies, or null.
     *
     * @return array{account_id: string, admin: string, client_off: bool, api: string, api_frozen: bool, since: ?string, last_request: ?string}|null
     */
    public function domainRecord(string $guid): ?array
    {
        return $this->records[$guid] ?? null;
    }

    /** The id of the subscription the domain now belongs to. */
    public function subscriptionOf(string $guid): string
    {
        return $this->domain($guid)['subscription'];
    }

    // ---- the hook ------------------------------------------------------

    /**
     * The operation and its fields as Plesk gives them to the hook (F42,
     * F46): a repeated element keeps its last value, an element holding
     * elements or nothing is an array.
     *
     * @return array{string, array<string, string|array<never, never>>}
     */
    private function readPacket(string $packet): array
    {
        $document = new \DOMDocument();
        $previous = libxml_use_internal_errors(true);
        try {
            $loaded = stripos($packet, '<!DOCTYPE') === false && $document->loadXML($packet, LIBXML_NONET);
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }
        $path = ['packet', 'extension', 'call', Envelope::EXTENSION];
        $node = $loaded ? $document->documentElement : null;
        foreach ($path as $depth => $name) {
            if ($node === null || $node->nodeName !== $name) {
                throw new \LogicException('the fake Relical for Plesk was sent a packet that is not a call of the relical extension');
            }
            if ($depth < count($path) - 1) {
                $node = self::children($node)[0] ?? null;
            }
        }
        $operations = self::children($node);
        if (count($operations) !== 1) {
            throw new \LogicException('the fake Relical for Plesk was sent a call with ' . count($operations) . ' operations');
        }
        $fields = [];
        foreach (self::children($operations[0]) as $field) {
            $fields[$field->nodeName] = self::children($field) !== [] || $field->textContent === '' ? [] : $field->textContent;
        }

        return [$operations[0]->nodeName, $fields];
    }

    /** @return list<\DOMElement> */
    private static function children(\DOMElement $element): array
    {
        $children = [];
        foreach ($element->childNodes as $child) {
            if ($child instanceof \DOMElement) {
                $children[] = $child;
            }
        }

        return $children;
    }

    /**
     * The refusal of a call whose fields do not fit its operation, or null.
     *
     * @param array<string, string|array<never, never>> $given
     * @return array<string, mixed>|null
     */
    private function check(string $operation, array $given): ?array
    {
        foreach ($given as $name => $value) {
            if (!is_string($value)) {
                return self::error('bad_request', 'field ' . $name . ' is not a string');
            }
            if (preg_match('/^[\x20-\x7e]+$/D', $value) !== 1) {
                return self::error('bad_request', 'field ' . $name . ' is not printable ASCII');
            }
        }
        [$subscription, $domain, $requestId] = self::TAKES[$operation];
        foreach (array_keys($given) as $name) {
            if (!in_array($name, self::FIELDS, true)) {
                return self::error('bad_request', 'unknown field ' . $name);
            }
            $takes = match ($name) {
                'subscription_id', 'subscription_name' => $subscription !== 'none',
                'domain_id', 'domain_name' => $domain !== 'none',
                default => $requestId,
            };
            if (!$takes) {
                return self::error('bad_request', $operation . ' does not take ' . $name);
            }
        }
        foreach ($given as $name => $value) {
            $pattern = match ($name) {
                'subscription_id', 'domain_id' => self::ID,
                'subscription_name', 'domain_name' => self::NAME,
                default => self::REQUEST_ID,
            };
            if (preg_match($pattern, (string) $value) !== 1) {
                return self::error('bad_request', $name . ' is malformed');
            }
        }
        $hasSubscription = isset($given['subscription_id']) || isset($given['subscription_name']);
        $hasDomain = isset($given['domain_id']) || isset($given['domain_name']);
        if ($subscription === 'required' && !$hasSubscription) {
            return self::error('bad_request', 'subscription_id or subscription_name is required');
        }
        if ($domain === 'required' && !$hasDomain) {
            return self::error('bad_request', 'domain_id or domain_name is required');
        }
        if ($hasDomain && !$hasSubscription) {
            return self::error('bad_request', 'domain_id or domain_name needs subscription_id or subscription_name');
        }

        return null;
    }

    /**
     * @param array<string, string> $fields
     * @return array<string, mixed>
     */
    private function handle(string $operation, array $fields): array
    {
        if ($operation === 'info') {
            return [
                'ok' => true, 'api_version' => self::API_VERSION, 'extension_version' => $this->extensionVersion,
                'server_id' => $this->usage['server_id'], 'operations' => self::OPERATIONS,
                'functions' => ['archive', 'backup'], 'plan_item' => 'relical-mail',
            ];
        }
        $subscription = null;
        if (isset($fields['subscription_id']) || isset($fields['subscription_name'])) {
            $subscription = $this->findSubscription($fields['subscription_id'] ?? null, $fields['subscription_name'] ?? null);
            if (isset($subscription['ok'])) {
                return $subscription;
            }
        }
        if ($operation === 'subscription-get') {
            return $this->subscriptionGet(self::string($subscription['id'] ?? null));
        }
        $guid = null;
        $movedFrom = null;
        if ($subscription !== null && (isset($fields['domain_id']) || isset($fields['domain_name']))) {
            $found = $this->findDomain(self::string($subscription['id']), $fields['domain_id'] ?? null, $fields['domain_name'] ?? null);
            if (isset($found['ok'])) {
                return $found;
            }
            $guid = self::string($found['guid']);
            if ($this->domains[$guid]['subscription'] !== $subscription['id']) {
                $movedFrom = ['id' => $subscription['id'], 'name' => $subscription['name']];
                // Every operation answers for the domain where it now is.
                $subscription = $this->subscriptions[$this->domains[$guid]['subscription']];
            }
        }
        if (!$this->usageReadable) {
            return self::error('internal', 'the usage document could not be read');
        }
        if ($operation === 'usage') {
            $answer = ['ok' => true] + $this->filteredUsage($subscription === null ? null : self::string($subscription['id']), $guid);
        } else {
            $guid = self::string($guid);
            $changed = false;
            if ($operation !== 'archive-get') {
                $changed = $this->control($operation, $guid, $fields['request_id'] ?? null);
            }
            $answer = $this->archiveAnswer($guid, $operation, $fields['request_id'] ?? null, $changed);
        }
        if ($movedFrom !== null) {
            $answer['moved_from'] = $movedFrom;
        }

        return $answer;
    }

    /** @return array<string, mixed> the subscription, or the error answer */
    private function findSubscription(?string $id, ?string $name): array
    {
        if ($id !== null) {
            $subscription = $this->subscriptions[$id] ?? null;
            if ($subscription === null) {
                return self::error('not_found', 'no subscription with id ' . $id);
            }
            if ($name !== null && $subscription['name'] !== $name) {
                return self::error('name_mismatch', 'subscription ' . $id . ' is ' . $subscription['name'] . ', not ' . $name);
            }

            return $subscription;
        }
        foreach ($this->subscriptions as $subscription) {
            if ($subscription['name'] === $name) {
                return $subscription;
            }
        }

        return self::error('not_found', 'no subscription named ' . $name);
    }

    /**
     * The domain named by the call (contract 7b.2, "A domain that moved").
     *
     * @return array<string, mixed> the domain, or the error answer
     */
    private function findDomain(string $subscriptionId, ?string $id, ?string $name): array
    {
        if ($id !== null && $name !== null) {
            $domain = null;
            foreach ($this->domains as $candidate) {
                if ($candidate['id'] === $id) {
                    $domain = $candidate;
                }
            }
            if ($domain === null) {
                return self::error('not_found', 'no domain with id ' . $id);
            }
            if ($domain['name'] !== $name) {
                return self::error('name_mismatch', 'domain ' . $id . ' is ' . $domain['name'] . ', not ' . $name);
            }
            $now = $this->subscriptions[$domain['subscription']]['account'];
            if ($domain['subscription'] !== $subscriptionId && $now !== $this->subscriptions[$subscriptionId]['account']) {
                return self::error('moved', 'the domain now belongs to another account');
            }

            return $domain;
        }
        foreach ($this->domains as $domain) {
            if ($domain['subscription'] === $subscriptionId && ($id !== null ? $domain['id'] === $id : $domain['name'] === $name)) {
                return $domain;
            }
        }

        return self::error('not_found', 'subscription ' . $subscriptionId . ' has no domain ' . ($id !== null ? 'with id ' . $id : 'named ' . $name));
    }

    /** @return array<string, mixed> */
    private function subscriptionGet(string $id): array
    {
        $subscription = $this->subscriptions[$id];
        $domains = [];
        foreach ($this->domains as $guid => $domain) {
            if ($domain['subscription'] === $id) {
                $domains[] = [
                    'id' => $domain['id'], 'name' => $domain['name'], 'guid' => $guid, 'main' => $subscription['main'] === $guid,
                    'mail' => $domain['mail'], 'archive' => $this->resolve($guid)['state'],
                ];
            }
        }

        return ['ok' => true, 'subscription' => [
            'id' => $id, 'name' => $subscription['name'], 'panel_status' => $subscription['panel_status'],
            'account' => $this->accounts[$subscription['account']], 'domains' => $domains,
        ]];
    }

    /** Applies a control call to the domain record; true when it changed the record. */
    private function control(string $operation, string $guid, ?string $requestId): bool
    {
        $record = $this->appliedRecord($guid);
        [$key, $value] = match ($operation) {
            'archive-enable' => ['api', 'on'],
            'archive-end' => ['api', 'ended'],
            'archive-freeze' => ['api_frozen', true],
            default => ['api_frozen', false],
        };
        if ($record[$key] === $value) {
            return false;
        }
        // The write starts from the record as it applies: a record set under
        // another account is replaced, so its switches never come to apply
        // to the new owner (a freeze, an unfreeze or an end never turns
        // archiving on, 4.6 and 7b.2).
        $record[$key] = $value;
        $record['since'] = $this->now;
        $record['last_request'] = $requestId;
        $this->records[$guid] = $record;

        return true;
    }

    /**
     * The answer of the archive-get shape (contract 7b.2).
     *
     * @return array<string, mixed>
     */
    private function archiveAnswer(string $guid, string $operation, ?string $requestId, bool $changed): array
    {
        $domain = $this->domains[$guid];
        $subscription = $this->subscriptions[$domain['subscription']];
        $resolution = $this->resolve($guid);
        $record = $this->appliedRecord($guid);

        $live = null;
        foreach ($this->usageDomains() as $entry) {
            if ($entry['domain']['guid'] === $guid) {
                $live = $entry['archive'];
            }
        }
        $held = null;
        foreach (self::listOf($this->usage['held_archives'] ?? []) as $entry) {
            if ($entry['last_domain']['guid'] === $guid) {
                $held = $entry;
            }
        }
        if ($live !== null && !in_array($live['state'], ['active', 'frozen'], true)) {
            throw new \LogicException('the contract gives archive-get no core_state for an archive in state ' . self::string($live['state']));
        }
        $coreState = $live !== null ? $live['state'] : ($held !== null ? 'held' : null);
        $times = $live ?? ($held !== null ? ($this->heldEntries[self::string($held['archive'])]['archive'] ?? []) : []);

        return [
            'ok' => true,
            'subscription' => ['id' => $subscription['id'], 'name' => $subscription['name'], 'panel_status' => $subscription['panel_status']],
            'domain' => ['id' => $domain['id'], 'name' => $domain['name'], 'guid' => $guid],
            'archive' => [
                'on' => $resolution['on'],
                'state' => $resolution['state'],
                'enabled_by' => $resolution['enabled_by'],
                'frozen_by' => $resolution['frozen_by'],
                'sources' => [
                    'plan_item' => $resolution['plan'], 'admin_switch' => $record['admin'], 'client_off' => $record['client_off'],
                    'api' => $record['api'], 'api_frozen' => $record['api_frozen'], 'admin_frozen' => $subscription['admin_frozen'],
                ],
                'mode' => $domain['mode'],
                'destination_owner' => $domain['destination_owner'],
                'archive_id' => $live !== null ? $live['id'] : ($held['archive'] ?? null),
                'core_state' => $coreState,
                'core_state_at' => match ($coreState) {
                    'active' => $live['active_since'] ?? null,
                    'frozen' => $live['frozen_since'] ?? null,
                    'held' => $held['held_since'] ?? null,
                    default => null,
                },
                'on_since' => $resolution['on'] && $live !== null ? $live['active_since'] : null,
                'frozen_since' => $live['frozen_since'] ?? null,
                'held_since' => $live === null ? ($held['held_since'] ?? null) : null,
                'last_run' => $times['last_run'] ?? null,
                'last_success' => $times['last_success'] ?? null,
            ],
            'held_archive' => $held === null ? null : ['id' => $held['archive'], 'held_since' => $held['held_since'], 'purge_due' => $held['purge_due']],
            'applies' => self::APPLIES,
            'request' => ['request_id' => $requestId, 'changed' => $changed],
            'overridden' => $operation !== 'archive-get' && in_array($record['admin'], ['on', 'off'], true),
        ];
    }

    /**
     * The precedence table of contract 4.6 (rows 1-7) and the freezes.
     *
     * @return array{on: bool, state: string, enabled_by: list<string>, frozen_by: list<string>, plan: bool}
     */
    private function resolve(string $guid): array
    {
        $domain = $this->domains[$guid];
        $subscription = $this->subscriptions[$domain['subscription']];
        $record = $this->appliedRecord($guid);
        $plan = $subscription['main'] === $guid && $subscription['plan_item'];
        $api = $record['api'] === 'on';

        $enabledBy = [];
        if ($record['admin'] === 'off') {
            $on = false;
        } elseif ($record['admin'] === 'on') {
            $on = true;
            $enabledBy = array_merge(['admin'], $api ? ['api'] : [], $plan ? ['plan'] : []);
        } elseif ($subscription['domain_off_allowed'] && $record['client_off']) {
            $on = false;
        } elseif ($record['api'] === 'ended') {
            $on = false;
        } elseif ($api) {
            $on = true;
            $enabledBy = array_merge(['api'], $plan ? ['plan'] : []);
        } elseif ($plan) {
            $on = true;
            $enabledBy = ['plan'];
        } else {
            $on = false;
        }
        $frozenBy = [];
        if ($on) {
            if ($subscription['panel_status'] !== 'active') {
                $frozenBy[] = 'panel';
            }
            if ($subscription['admin_frozen']) {
                $frozenBy[] = 'admin';
            }
            if ($record['api_frozen']) {
                $frozenBy[] = 'api';
            }
        }

        return [
            'on' => $on, 'state' => !$on ? 'off' : ($frozenBy === [] ? 'active' : 'frozen'),
            'enabled_by' => $enabledBy, 'frozen_by' => $frozenBy, 'plan' => $plan,
        ];
    }

    /**
     * The domain record as the resolution reads it: a record applies only
     * while the domain's owner account is its account_id (contract 4.6).
     *
     * @return array{account_id: string, admin: string, client_off: bool, api: string, api_frozen: bool, since: ?string, last_request: ?string}
     */
    private function appliedRecord(string $guid): array
    {
        $account = $this->subscriptions[$this->domain($guid)['subscription']]['account'];
        $record = $this->records[$guid] ?? null;

        return $record !== null && $record['account_id'] === $account ? $record : self::defaultRecord($account);
    }

    /** @param array<string, string|bool|null> $changes an administrator write, which sets account_id to the current owner */
    private function writeRecord(string $guid, array $changes): void
    {
        $account = $this->subscriptions[$this->domain($guid)['subscription']]['account'];
        $record = array_merge($this->records[$guid] ?? self::defaultRecord($account), $changes, ['account_id' => $account]);
        /** @var array{account_id: string, admin: string, client_off: bool, api: string, api_frozen: bool, since: ?string, last_request: ?string} $record */
        $this->records[$guid] = $record;
    }

    /** @return array{account_id: string, admin: string, client_off: bool, api: string, api_frozen: bool, since: ?string, last_request: ?string} */
    private static function defaultRecord(string $account): array
    {
        return ['account_id' => $account, 'admin' => 'auto', 'client_off' => false, 'api' => 'none', 'api_frozen' => false, 'since' => null, 'last_request' => null];
    }

    /**
     * The usage document of contract 4.5, filtered as 7b.2 says.
     *
     * @return array<string, mixed>
     */
    private function filteredUsage(?string $subscriptionId, ?string $guid): array
    {
        $usage = $this->usage;
        if ($subscriptionId === null) {
            return $usage;
        }
        $usage['domains'] = array_values(array_filter(
            $this->usageDomains(),
            static fn (array $entry): bool => $entry['subscription']['id'] === $subscriptionId
                && ($guid === null || $entry['domain']['guid'] === $guid)
        ));
        $usage['subscriptions'] = array_values(array_filter(
            self::listOf($usage['subscriptions'] ?? []),
            static fn (array $entry): bool => $entry['id'] === $subscriptionId
        ));
        $usage['held_archives'] = array_values(array_filter(
            self::listOf($usage['held_archives'] ?? []),
            static fn (array $entry): bool => $entry['last_subscription']['id'] === $subscriptionId
        ));

        return $usage;
    }

    /**
     * @param array<string, mixed> $entry a domains[] entry
     * @return array<string, mixed> the held_archives[] entry for it
     */
    private function hold(array $entry, string $reason, string $at, string $purge): array
    {
        $archive = $entry['archive'];
        $this->heldEntries[self::string($archive['id'])] = $entry;

        return [
            'archive' => $archive['id'], 'last_domain' => $entry['domain'], 'last_subscription' => $entry['subscription'],
            'last_account' => $entry['account'], 'state' => 'held', 'held_reason' => $reason, 'held_since' => $at,
            'purge_due' => $purge, 'destination_owner' => $archive['destination_owner'], 'archived_bytes' => $archive['archived_bytes'],
            'stored_bytes' => $archive['stored_bytes'], 'bytes_at_provider' => $archive['bytes_at_provider'],
        ];
    }

    /**
     * @param array<string, mixed> $entry
     * @return array<string, mixed> the entry with the panel's names, subscription and account
     */
    private function followPanel(array $entry, string $guid): array
    {
        $domain = $this->domains[$guid];
        $subscription = $this->subscriptions[$domain['subscription']];
        $entry['domain'] = ['id' => $domain['id'], 'name' => $domain['name'], 'guid' => $guid];
        $entry['subscription'] = ['id' => $subscription['id'], 'name' => $subscription['name']];
        $entry['account'] = $this->accounts[$subscription['account']];
        $archive = $entry['archive'];
        $archive['mode'] = $domain['mode'];
        $archive['destination_owner'] = $domain['destination_owner'];
        $archive['bytes_at_provider'] = $domain['destination_owner'] === 'provider' ? $archive['stored_bytes'] : 0;
        $entry['archive'] = $archive;

        return $entry;
    }

    /**
     * subscriptions[] after a run: every panel subscription, its backup
     * part kept (a new one has nothing measured).
     *
     * @param list<array<string, mixed>> $domains
     * @return list<array<string, mixed>>
     */
    private function usageSubscriptions(array $domains): array
    {
        $before = [];
        foreach (self::listOf($this->usage['subscriptions'] ?? []) as $entry) {
            $before[self::string($entry['id'])] = $entry;
        }
        // Indexed once per run, so a run is linear in the estate.
        $listed = [];
        foreach ($domains as $entry) {
            $listed[self::string($entry['domain']['guid'])] = true;
        }
        $archivedOf = [];
        foreach ($this->domains as $guid => $domain) {
            if (isset($listed[$guid])) {
                $archivedOf[$domain['subscription']][] = $domain['name'];
            }
        }
        $result = [];
        foreach ($this->subscriptions as $subscription) {
            $id = $subscription['id'];
            $archivedDomains = $archivedOf[$id] ?? [];
            $result[] = [
                'id' => $id, 'name' => $subscription['name'], 'panel_status' => $subscription['panel_status'],
                'account' => $this->accounts[$subscription['account']], 'archived_domains' => $archivedDomains,
                'backup' => $before[$id]['backup'] ?? [
                    'units' => [], 'destination_owner' => 'provider', 'stored_bytes' => 0, 'stored_bytes_measured_at' => null,
                    'bytes_at_provider' => 0, 'retention' => null,
                ],
            ];
        }

        return $result;
    }

    /** @return list<array<string, mixed>> */
    private function usageDomains(): array
    {
        return self::listOf($this->usage['domains'] ?? []);
    }

    /** @param array<string, mixed> $answer */
    private function answer(string $operation, array $answer): string
    {
        return Envelope::response($operation, json_encode($answer, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
    }

    /** @return array{ok: false, error: array{code: string, message: string}} */
    private static function error(string $code, string $message): array
    {
        return ['ok' => false, 'error' => ['code' => $code, 'message' => $message]];
    }

    /** @return array{id: string, name: string, account: string, panel_status: string, plan_item: bool, admin_frozen: bool, domain_off_allowed: bool, main: string} */
    private function subscription(string $id): array
    {
        return $this->subscriptions[$id] ?? throw new \InvalidArgumentException('no subscription ' . $id);
    }

    /** @return array{guid: string, id: string, name: string, subscription: string, mail: bool, mode: string, destination_owner: string} */
    private function domain(string $guid): array
    {
        return $this->domains[$guid] ?? throw new \InvalidArgumentException('no domain with GUID ' . $guid);
    }

    /** @return array<string, mixed> */
    private static function readJson(string $name): array
    {
        $text = file_get_contents(self::FIXTURES . '/' . $name);
        if ($text === false) {
            throw new \RuntimeException('the contract fixture ' . $name . ' cannot be read');
        }
        $value = json_decode($text, true, 512, JSON_THROW_ON_ERROR);
        if (!is_array($value)) {
            throw new \RuntimeException('the contract fixture ' . $name . ' is not an object');
        }

        /** @var array<string, mixed> $value */
        return $value;
    }

    /** @return list<mixed> */
    private static function listOf(mixed $value): array
    {
        if (!is_array($value) || !array_is_list($value)) {
            throw new \RuntimeException('a list in the contract fixtures is not a list');
        }

        return $value;
    }

    private static function string(mixed $value): string
    {
        if (!is_string($value)) {
            throw new \RuntimeException('a value in the contract fixtures or the fake is not a string');
        }

        return $value;
    }

    private static function time(string $iso): string
    {
        if (preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z$/D', $iso) !== 1) {
            throw new \InvalidArgumentException('a time is written as YYYY-MM-DDTHH:MM:SSZ');
        }

        return $iso;
    }
}
