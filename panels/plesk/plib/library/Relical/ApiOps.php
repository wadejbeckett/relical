<?php

declare(strict_types=1);

namespace Noiz\Relical;

use InvalidArgumentException;
use Throwable;

/**
 * The operations of the control interface (contract 7b.2), as root in
 * control.php: what a billing system reads and the four flags it may set
 * on a domain record. It reads Plesk (ControlPanel), the settings files
 * and domain records (SettingsStore), and the usage document the core
 * wrote (UsageDocument); it writes only a domain record's `api` section,
 * through SettingsStore::setApiDomain(). Nothing here runs restic or
 * doveadm, and nothing can delete an archive, a record or mail: the
 * strongest call, `archive-end`, sets `api.archive` to `ended`, after which
 * the core holds the archive by its normal rule.
 *
 * Every call is audited (7b.1), reads and refusals included, with the
 * values as they were sent; a value that is not a string or not printable
 * ASCII is written as its refusal, never raw. The audit file is opened
 * before anything else, so nothing is changed that cannot be audited.
 *
 * A call refused because its session is not an administrator's goes to a
 * file of its own (`audit-denied.jsonl`, DENIED_MAX_BYTES, DENIED_KEEP),
 * as one short line without the values sent: anyone with valid Plesk
 * credentials can send such calls, and they must never rotate the record
 * of settings writes and control calls (`audit.jsonl`) out of existence.
 *
 * A call through the hook names its caller and carries the verdict of
 * Plesk's session; before it reads or writes anything, root refuses the
 * call unless that verdict is "administrator" and Plesk also says the
 * login is an administrator's (handle() answers EXIT_DENIED, which the
 * hook turns into Plesk's error 1006). A call on this server's command line has no
 * caller and runs as root (LOCAL_ACTOR).
 */
final class ApiOps
{
    public const API_VERSION = 1;
    /** This package's version and release (meta.xml), as `info` reports it. */
    public const EXTENSION_VERSION = '0.4.0-1';

    public const OPERATIONS = [
        'info', 'subscription-get', 'archive-get', 'archive-enable', 'archive-freeze', 'archive-unfreeze', 'archive-end', 'usage',
    ];
    /** The calls that set a flag of the domain record (the rest only read). */
    public const CONTROL = ['archive-enable', 'archive-freeze', 'archive-unfreeze', 'archive-end'];
    public const FUNCTIONS = ['archive', 'backup'];
    public const FIELDS = ['subscription_id', 'subscription_name', 'domain_id', 'domain_name', 'request_id'];
    public const APPLIES = 'at the next archive run, within one hour';

    /** The Action Log event of each control call that changed something (ActionLog hook). */
    public const EVENTS = [
        'archive-enable' => 'relical_archive_enabled',
        'archive-freeze' => 'relical_archive_frozen',
        'archive-unfreeze' => 'relical_archive_unfrozen',
        'archive-end' => 'relical_archive_ended',
    ];

    /** Who a call on the command line is, in the audit and as the record's `updated_by`. */
    public const LOCAL_ACTOR = 'root';

    /** control.php's exit code when the caller is not an administrator (the hook answers 1006). */
    public const EXIT_DENIED = 3;

    /** The size at which the audit of refusals is rotated, and how many rotated files are kept. */
    public const DENIED_MAX_BYTES = 4 * 1024 * 1024;
    public const DENIED_KEEP = 1;

    /** What each operation takes (the table of 7b.2): subscription, domain, request_id. */
    private const TAKES = [
        'info' => ['none', 'none', 'none'],
        'subscription-get' => ['required', 'none', 'optional'],
        'archive-get' => ['required', 'required', 'optional'],
        'archive-enable' => ['required', 'required', 'optional'],
        'archive-freeze' => ['required', 'required', 'optional'],
        'archive-unfreeze' => ['required', 'required', 'optional'],
        'archive-end' => ['required', 'required', 'optional'],
        'usage' => ['optional', 'optional', 'optional'],
    ];

    private ControlPanel $panel;
    private SettingsStore $store;
    private PanelAudit $audit;
    private PanelAudit $denied;
    private string $usagePath;
    /** @var callable(): string */
    private $serverId;

    /**
     * @param PanelAudit         $audit    the audit of every call an administrator or this server's command line makes
     * @param PanelAudit         $denied   the audit of calls refused because the session is not an administrator's
     * @param callable(): string $serverId this server's name (config.json `server_id`)
     */
    public function __construct(ControlPanel $panel, SettingsStore $store, PanelAudit $audit, PanelAudit $denied, string $usagePath, callable $serverId)
    {
        $this->panel = $panel;
        $this->store = $store;
        $this->audit = $audit;
        $this->denied = $denied;
        $this->usagePath = $usagePath;
        $this->serverId = $serverId;
    }

    public static function fromPlesk(): self
    {
        return new self(
            ControlPanel::fromPlesk(),
            SettingsStore::fromPlesk(),
            PanelAudit::fromPlesk(),
            new PanelAudit(Paths::PANEL_AUDIT_DENIED, null, self::DENIED_MAX_BYTES, self::DENIED_KEEP),
            Paths::USAGE,
            static function (): string {
                $config = json_decode((string) @file_get_contents(Paths::CONFIG), true);
                $id = is_array($config) ? ($config['server_id'] ?? null) : null;
                if (!is_string($id) || $id === '') {
                    throw new \RuntimeException(sprintf('%s names no server_id', Paths::CONFIG));
                }

                return $id;
            }
        );
    }

    /**
     * Answers and audits one call.
     *
     * @return array{code: int, answer: ?array<string, mixed>}
     *   code 0 with the answer (`ok` true or false), or EXIT_DENIED with no answer
     */
    public function handle(ApiCall $call): array
    {
        if (!$call->isLocal() && !($call->callerAdmin() === true && $this->panel->isAdmin((string) $call->callerLogin()))) {
            $this->denied->append(self::deniedLine($call));

            return ['code' => self::EXIT_DENIED, 'answer' => null];
        }
        $handle = $this->audit->open();
        try {
            $line = self::auditLine($call);
            try {
                $answer = $this->dispatch($call, $line);
                $line['result'] ??= 'ok';
            } catch (ApiError $e) {
                $answer = $e->answer();
                $line['result'] = $e->apiCode() . ': ' . $e->getMessage() . ($e->getPrevious() !== null ? ' (' . $e->getPrevious()->getMessage() . ')' : '');
            } catch (SettingsBusy $e) {
                $error = new ApiError('busy', 'the settings are being changed by another request; try again');
                $answer = $error->answer();
                $line['result'] = 'busy: ' . $error->getMessage();
            } catch (Throwable $e) {
                $answer = (new ApiError('internal', 'the request could not be carried out'))->answer();
                $line['result'] = 'internal: ' . $e->getMessage();
            }
            $this->audit->write($handle, $line);

            return ['code' => 0, 'answer' => $answer];
        } finally {
            fclose($handle);
        }
    }

    /**
     * The Action Log event of an answer (ActionLog hook), or null: only a
     * control call that changed the domain record has one.
     *
     * @param array<string, mixed> $answer
     * @return ?array{event: string, object_id: int, old: array<string, string>, new: array<string, string>}
     */
    public static function actionLogEvent(string $operation, array $answer): ?array
    {
        if (!isset(self::EVENTS[$operation]) || ($answer['ok'] ?? false) !== true || ($answer['request']['changed'] ?? false) !== true) {
            return null;
        }

        return [
            'event' => self::EVENTS[$operation],
            'object_id' => (int) $answer['domain']['id'],
            'old' => [],
            'new' => [
                'domain' => (string) $answer['domain']['name'],
                'subscription' => (string) $answer['subscription']['name'],
                'archiving' => (string) $answer['archive']['state'],
                'request_id' => (string) ($answer['request']['request_id'] ?? ''),
            ],
        ];
    }

    // ----- dispatch -----

    /**
     * @param array<string, mixed> $line the audit line, given before and after by a control call
     * @return array<string, mixed>
     */
    private function dispatch(ApiCall $call, array &$line): array
    {
        [$op, $f] = $this->request($call);
        switch ($op) {
            case 'info':
                return [
                    'ok' => true,
                    'api_version' => self::API_VERSION,
                    'extension_version' => self::EXTENSION_VERSION,
                    'server_id' => $this->serverIdOrFail(),
                    'operations' => self::OPERATIONS,
                    'functions' => self::FUNCTIONS,
                    'plan_item' => Coverage::ITEM_MAIL,
                ];
            case 'usage':
                return $this->usageAnswer($f);
            case 'subscription-get':
                return $this->subscriptionAnswer($this->subscription($f));
        }

        [$sub, $domain, $movedFrom] = $this->target($f, $this->subscription($f));
        $requestId = $f['request_id'] ?? null;
        $changed = false;
        // Everything the answer needs is read before a control call writes,
        // so a call is either refused with nothing changed or carried out
        // and answered as carried out.
        $read = $this->read($sub);
        if ($op === 'archive-get') {
            $usage = $this->usage(false);
        } else {
            // Billing keeps control of archiving whatever state the core's
            // document is in: a control call that cannot read it is still
            // carried out, answered as for a document not written yet, and
            // audited with the reason.
            $unread = null;
            try {
                $usage = $this->usage(false);
            } catch (ApiError $e) {
                $usage = null;
                $unread = $e->getPrevious() !== null ? $e->getPrevious()->getMessage() : $e->getMessage();
            }
            $live = [
                'id' => $domain['id'], 'guid' => $domain['guid'], 'name' => $domain['name'],
                'subscription_id' => $sub['id'], 'account_id' => $sub['account']['id'],
            ];
            try {
                $write = $this->store->setApiDomain($live, $call->callerLogin() ?? self::LOCAL_ACTOR, $op, $requestId);
            } catch (SettingsBusy $e) {
                throw $e;
            } catch (Throwable $e) {
                throw new ApiError('internal', 'the archiving settings of the domain could not be saved', $e);
            }
            $changed = $write['changed'];
            if ($changed) {
                $read['records'][$domain['guid']] = $write['record'];
            }
            $line['before'] = $write['before'];
            $line['after'] = $write['after'];
            if ($unread !== null) {
                $line['result'] = sprintf('ok; the usage document could not be read (%s)', $unread);
            }
        }

        return $this->archiveAnswer($op, $sub, $domain, $read, $usage, $requestId, $changed, $movedFrom);
    }

    /**
     * The operation and its fields, checked: values that are not strings
     * or not printable ASCII first (amendment A8), then unknown fields,
     * then the table of 7b.2, then each value's pattern, then what is
     * required.
     *
     * @return array{0: string, 1: array<string, string>}
     */
    private function request(ApiCall $call): array
    {
        if ($call->operations() !== 1) {
            throw new ApiError('bad_request', 'send exactly one operation');
        }
        $op = ApiCall::text((array) $call->op());
        if ($op === null || !in_array($op, self::OPERATIONS, true)) {
            throw new ApiError('bad_request', sprintf('%s is not an operation of the control interface', self::label((array) $call->op())));
        }
        $pairs = $call->fields();
        if ($pairs === null) {
            throw new ApiError('bad_request', sprintf('the %s element must hold fields, not text', $op));
        }
        if ($call->hasMoreFields()) {
            throw new ApiError('bad_request', 'the request has more fields than any operation takes');
        }
        foreach ($pairs as [$name, $value]) {
            $label = ApiCall::text($name) ?? self::label($name);
            if ($value[0] === 'nested') {
                throw new ApiError('bad_request', sprintf('%s must be a single text value', $label));
            }
            if ($value[0] === 'long') {
                throw new ApiError('bad_request', sprintf('%s is too long', $label));
            }
            if (ApiCall::text($value) === null) {
                throw new ApiError('bad_request', sprintf('%s must be printable ASCII', $label));
            }
        }
        $f = [];
        foreach ($pairs as [$name, $value]) {
            $field = ApiCall::text($name);
            if ($field === null || !in_array($field, self::FIELDS, true)) {
                throw new ApiError('bad_request', sprintf('%s is not a field of the control interface', self::label($name)));
            }
            $f[$field] = (string) ApiCall::text($value);
        }
        [$subscription, $domain, $request] = self::TAKES[$op];
        $groups = [
            [$subscription, ['subscription_id', 'subscription_name']],
            [$domain, ['domain_id', 'domain_name']],
            [$request, ['request_id']],
        ];
        foreach ($groups as [$rule, $names]) {
            foreach ($names as $name) {
                if ($rule === 'none' && isset($f[$name])) {
                    throw new ApiError('bad_request', sprintf('%s does not take %s', $op, $name));
                }
            }
        }
        foreach ($f as $name => $value) {
            try {
                ApiCall::checkValue($name, $value);
            } catch (InvalidArgumentException $e) {
                throw new ApiError('bad_request', $e->getMessage());
            }
        }
        foreach ($groups as [$rule, $names]) {
            if ($rule === 'required' && array_intersect($names, array_keys($f)) === []) {
                throw new ApiError('bad_request', implode(' or ', $names) . ' is required');
            }
        }
        $hasSubscription = isset($f['subscription_id']) || isset($f['subscription_name']);
        if (!$hasSubscription && (isset($f['domain_id']) || isset($f['domain_name']))) {
            throw new ApiError('bad_request', 'domain_id or domain_name needs subscription_id or subscription_name');
        }

        return [$op, $f];
    }

    /**
     * A name as a message shows it: quoted, with every byte that is not
     * printable ASCII as "?", or its length when it was too long to pass.
     *
     * @param array{0: string, 1?: string|int} $item
     */
    private static function label(array $item): string
    {
        return $item[0] === 'long'
            ? sprintf('a name of %d bytes', (int) $item[1])
            : '"' . ApiCall::printable((string) ($item[1] ?? '')) . '"';
    }

    // ----- lookups -----

    /**
     * The live subscription the fields name.
     *
     * @param array<string, string> $f
     * @return array<string, mixed> as ControlPanel::subscription()
     */
    private function subscription(array $f): array
    {
        $name = $f['subscription_name'] ?? null;
        $id = $f['subscription_id'] ?? null;
        if ($id === null) {
            $id = $this->plesk(fn () => $this->panel->subscriptionId((string) $name));
            if ($id === null) {
                throw new ApiError('not_found', sprintf('no subscription named %s', $name));
            }
        }
        $sub = $this->plesk(fn () => $this->panel->subscription($id));
        if ($sub === null) {
            throw new ApiError('not_found', $name !== null && !isset($f['subscription_id']) ? sprintf('no subscription named %s', $name) : sprintf('no subscription with id %s', $id));
        }
        if ($name !== null && $sub['name'] !== $name) {
            throw new ApiError('name_mismatch', sprintf('subscription %s is %s, not %s', $id, $sub['name'], $name));
        }

        return $sub;
    }

    /**
     * The domain the fields name in that subscription, or where it moved
     * to: a call that names the domain by both its id and its name and
     * finds it in another subscription of the same account is answered
     * for the subscription it is in now, with `moved_from` (7b.2); in
     * another account's subscription, `moved`. A domain named by one field
     * only is looked for in the named subscription alone.
     *
     * @param array<string, string> $f
     * @param array<string, mixed>  $sub
     * @return array{0: array<string, mixed>, 1: array<string, mixed>, 2: ?array{id: string, name: string}}
     */
    private function target(array $f, array $sub): array
    {
        $id = $f['domain_id'] ?? null;
        $name = $f['domain_name'] ?? null;
        foreach ($sub['domains'] as $d) {
            if ($id !== null ? $d['id'] === $id : $d['name'] === $name) {
                if ($name !== null && $d['name'] !== $name) {
                    throw new ApiError('name_mismatch', sprintf('domain %s is %s, not %s', $d['id'], $d['name'], $name));
                }

                return [$sub, $d, null];
            }
        }
        if ($id === null || $name === null) {
            throw new ApiError('not_found', $id !== null
                ? sprintf('subscription %s has no domain with id %s', $sub['id'], $id)
                : sprintf('subscription %s has no domain named %s', $sub['id'], $name));
        }
        $live = $this->plesk(fn () => $this->panel->domain($id));
        if ($live === null) {
            throw new ApiError('not_found', sprintf('no domain with id %s', $id));
        }
        if ($live['name'] !== $name) {
            throw new ApiError('name_mismatch', sprintf('domain %s is %s, not %s', $id, $live['name'], $name));
        }
        $now = $this->plesk(fn () => $this->panel->subscription($live['subscription_id']));
        $found = null;
        foreach ($now['domains'] ?? [] as $d) {
            if ($d['id'] === $id && $d['guid'] === $live['guid'] && $d['name'] === $name) {
                $found = $d;
            }
        }
        if ($now === null || $found === null) {
            throw new ApiError('not_found', sprintf('no domain with id %s', $id));
        }
        if ($now['account']['id'] !== $sub['account']['id']) {
            throw new ApiError('moved', 'the domain now belongs to another account');
        }

        return [$now, $found, ['id' => $sub['id'], 'name' => $sub['name']]];
    }

    /**
     * Runs a Plesk lookup; Plesk not answering is `internal`.
     *
     * @template T
     * @param callable(): T $lookup
     * @return T
     */
    private function plesk(callable $lookup): mixed
    {
        try {
            return $lookup();
        } catch (Throwable $e) {
            throw new ApiError('internal', 'Plesk could not report the subscription', $e);
        }
    }

    /** The usage document; a document the core has not written yet reads as empty unless $required. */
    private function usage(bool $required): ?UsageDocument
    {
        try {
            $usage = UsageDocument::load($this->usagePath);
        } catch (Throwable $e) {
            throw new ApiError('internal', 'the usage document could not be read', $e);
        }
        if ($usage === null && $required) {
            throw new ApiError('internal', 'the usage document could not be read', new \RuntimeException(sprintf('%s does not exist yet', $this->usagePath)));
        }

        return $usage;
    }

    private function serverIdOrFail(): string
    {
        try {
            return ($this->serverId)();
        } catch (Throwable $e) {
            throw new ApiError('internal', 'the server name could not be read', $e);
        }
    }

    /**
     * The settings file of a subscription, the record of each of its
     * domains (null where there is none) and the global settings, or
     * `internal` when any of them cannot be read.
     *
     * @param array<string, mixed> $sub
     * @return array{doc: array<string, mixed>, records: array<string, ?array<string, mixed>>, effective: EffectiveSettings}
     */
    private function read(array $sub): array
    {
        try {
            $doc = $this->store->subscription($sub['id'])['settings'];
            $records = [];
            foreach ($sub['domains'] as $d) {
                $found = $this->store->domain($d['guid']);
                $records[$d['guid']] = $found['exists'] ? $found['record'] : null;
            }
            $effective = $this->store->effectiveSettings();
        } catch (Throwable $e) {
            throw new ApiError('internal', 'the archiving settings could not be read', $e);
        }

        return ['doc' => $doc, 'records' => $records, 'effective' => $effective];
    }

    /**
     * The settings and records of one subscription and how each domain
     * resolves (4.6). `panel_status` is `suspended` when Plesk suspended
     * the webspace, its main domain, or a domain that archives (amendment
     * A3); the resolution of each domain is then taken with that status.
     *
     * @param array<string, mixed> $sub
     * @param array{doc: array<string, mixed>, records: array<string, ?array<string, mixed>>, effective: EffectiveSettings} $read from read()
     * @return array{doc: array<string, mixed>, records: array<string, ?array<string, mixed>>, resolved: array<string, array<string, mixed>>, panel_status: string, mode: string}
     */
    private function view(array $sub, array $read): array
    {
        ['doc' => $doc, 'records' => $records, 'effective' => $effective] = $read;
        $facts = static fn (array $d, bool $suspended): array => [
            'account_id' => $sub['account']['id'],
            'main' => $d['main'],
            'plan_item' => $sub['plan_item'],
            'panel_suspended' => $suspended,
        ];
        $suspended = $sub['webspace_suspended'];
        foreach ($sub['domains'] as $d) {
            if ($d['suspended'] && ($d['main'] || $effective->domain($doc, $records[$d['guid']], $facts($d, false))['on'])) {
                $suspended = true;
            }
        }
        $resolved = [];
        foreach ($sub['domains'] as $d) {
            $resolved[$d['guid']] = $effective->domain($doc, $records[$d['guid']], $facts($d, $suspended));
        }

        return [
            'doc' => $doc,
            'records' => $records,
            'resolved' => $resolved,
            'panel_status' => $suspended ? 'suspended' : 'active',
            'mode' => $effective->subscription($doc)['mode']['value'],
        ];
    }

    // ----- answers -----

    /**
     * @param array<string, mixed> $sub
     * @return array<string, mixed>
     */
    private function subscriptionAnswer(array $sub): array
    {
        $view = $this->view($sub, $this->read($sub));
        $domains = [];
        foreach ($sub['domains'] as $d) {
            $domains[] = [
                'id' => $d['id'], 'name' => $d['name'], 'guid' => $d['guid'],
                'main' => $d['main'], 'mail' => $d['mail'], 'archive' => $view['resolved'][$d['guid']]['state'],
            ];
        }

        return [
            'ok' => true,
            'subscription' => [
                'id' => $sub['id'],
                'name' => $sub['name'],
                'panel_status' => $view['panel_status'],
                'account' => $sub['account'],
                'domains' => $domains,
            ],
        ];
    }

    /**
     * The answer of archive-get and of every control call (7b.2): the
     * extension's resolution now and what the core last recorded.
     *
     * @param array<string, mixed>               $sub
     * @param array<string, mixed>               $domain
     * @param array<string, mixed>               $read     from read(), with the record a control call wrote
     * @param ?array{id: string, name: string}   $movedFrom
     * @return array<string, mixed>
     */
    private function archiveAnswer(string $op, array $sub, array $domain, array $read, ?UsageDocument $usage, ?string $requestId, bool $changed, ?array $movedFrom): array
    {
        $view = $this->view($sub, $read);
        $guid = $domain['guid'];
        $r = $view['resolved'][$guid];
        $record = $r['record_applies'] ? $view['records'][$guid] : null;
        $live = $usage?->domainArchive($guid);
        if ($live !== null && $live['state'] === 'blocked') {
            // Two archives carry the binding: no archive is this domain's
            // until an administrator resolves it (usage shows it blocked).
            $live = null;
        }
        $held = $usage?->heldArchive($guid);
        $coreState = $live !== null ? $live['state'] : ($held !== null ? 'held' : null);
        $times = $live ?? $held ?? [];

        $answer = [
            'ok' => true,
            'subscription' => ['id' => $sub['id'], 'name' => $sub['name'], 'panel_status' => $view['panel_status']],
            'domain' => ['id' => $domain['id'], 'name' => $domain['name'], 'guid' => $guid],
            'archive' => [
                'on' => $r['on'],
                'state' => $r['state'],
                'enabled_by' => $r['enabled_by'],
                'frozen_by' => $r['frozen_by'],
                'sources' => [
                    'plan_item' => $domain['main'] && $sub['plan_item'],
                    'admin_switch' => $record['admin']['archive'] ?? 'auto',
                    'client_off' => $record['client']['off'] ?? false,
                    'api' => $record['api']['archive'] ?? 'none',
                    'api_frozen' => $record['api']['frozen'] ?? false,
                    'admin_frozen' => $view['doc']['admin']['frozen'],
                ],
                'mode' => $view['mode'],
                'destination_owner' => $live['destination_owner'] ?? $held['destination_owner'] ?? 'provider',
                'archive_id' => $live['id'] ?? $held['archive'] ?? null,
                'core_state' => $coreState,
                'core_state_at' => match ($coreState) {
                    'active' => $live['active_since'],
                    'frozen' => $live['frozen_since'],
                    'held' => $held['held_since'],
                    default => null,
                },
                'on_since' => $r['on'] && $live !== null ? $live['active_since'] : null,
                'frozen_since' => $live['frozen_since'] ?? null,
                'held_since' => $live === null ? ($held['held_since'] ?? null) : null,
                'last_run' => $times['last_run'] ?? null,
                'last_success' => $times['last_success'] ?? null,
            ],
            'held_archive' => $held === null ? null : ['id' => $held['archive'], 'held_since' => $held['held_since'], 'purge_due' => $held['purge_due']],
            'applies' => self::APPLIES,
            'request' => ['request_id' => $requestId, 'changed' => $changed],
            'overridden' => $op !== 'archive-get' && in_array($r['row'], [1, 2], true),
        ];
        if ($movedFrom !== null) {
            $answer['moved_from'] = $movedFrom;
        }

        return $answer;
    }

    /**
     * `usage`: the document of 4.5, for the whole server, one
     * subscription, or one domain of it. A subscription is found in Plesk
     * or, when Plesk no longer has it, in the document itself (the held
     * archive of a removed subscription is still billed).
     *
     * @param array<string, string> $f
     * @return array<string, mixed>
     */
    private function usageAnswer(array $f): array
    {
        $usage = $this->usage(true);
        $id = $f['subscription_id'] ?? null;
        $name = $f['subscription_name'] ?? null;
        if ($id === null && $name === null) {
            return ['ok' => true] + $usage->document();
        }
        if ($id === null) {
            $id = $this->plesk(fn () => $this->panel->subscriptionId((string) $name)) ?? $usage->subscriptionId((string) $name);
            if ($id === null) {
                throw new ApiError('not_found', sprintf('no subscription named %s', $name));
            }
        } else {
            $known = $this->plesk(fn () => $this->panel->subscriptionName($id)) ?? $usage->subscriptionName($id);
            if ($known === null) {
                throw new ApiError('not_found', sprintf('no subscription with id %s', $id));
            }
            if ($name !== null && $known !== $name) {
                throw new ApiError('name_mismatch', sprintf('subscription %s is %s, not %s', $id, $known, $name));
            }
        }
        $domainId = $f['domain_id'] ?? null;
        $domainName = $f['domain_name'] ?? null;
        if ($domainId !== null && $domainName !== null) {
            foreach ($usage->filtered($id, $domainId)['domains'] as $d) {
                if ($d['domain']['name'] !== $domainName) {
                    throw new ApiError('name_mismatch', sprintf('domain %s is %s, not %s', $domainId, $d['domain']['name'], $domainName));
                }
            }
        }

        return ['ok' => true] + $usage->filtered($id, $domainId, $domainName);
    }

    // ----- audit -----

    /**
     * The line of a refused call (`audit-denied.jsonl`): who sent it, from
     * where, the operation, and how many fields of how many bytes, never
     * the values, so a refusal costs a few hundred bytes whatever was sent.
     *
     * @return array<string, mixed>
     */
    private static function deniedLine(ApiCall $call): array
    {
        $bytes = 0;
        foreach ($call->fields() ?? [] as [$name, $value]) {
            $bytes += self::size($name) + self::size($value);
        }

        return [
            'op' => $call->op() === null ? null : ApiCall::audited($call->op()),
            'caller_login' => ApiCall::audited(['text', (string) $call->callerLogin()]),
            'caller_admin' => $call->callerAdmin(),
            'source_address' => ApiCall::audited(['text', (string) $call->sourceAddress()]),
            'fields' => count($call->fields() ?? []),
            'more' => $call->hasMoreFields(),
            'bytes' => $bytes,
            'result' => 'permission_denied',
        ];
    }

    /**
     * How many bytes an item held as sent (a value that was not a string
     * counts none).
     *
     * @param array{0: string, 1?: string|int} $item
     */
    private static function size(array $item): int
    {
        return match ($item[0]) {
            'text' => strlen((string) $item[1]),
            'long' => (int) $item[1],
            default => 0,
        };
    }

    /**
     * The audit line of a call (7b.1), before its outcome: the fields as
     * sent, each refused value as its refusal.
     *
     * @return array<string, mixed>
     */
    private static function auditLine(ApiCall $call): array
    {
        $sent = [];
        $other = [];
        foreach ($call->fields() ?? [] as [$name, $value]) {
            $field = ApiCall::text($name);
            if ($field !== null && in_array($field, self::FIELDS, true)) {
                $sent[$field] = ApiCall::audited($value);
            } else {
                $other[] = [ApiCall::audited($name), ApiCall::audited($value)];
            }
        }
        $pair = static function (string $id, string $name) use ($sent): ?array {
            $out = [];
            foreach (['id' => $id, 'name' => $name] as $key => $field) {
                if (array_key_exists($field, $sent)) {
                    $out[$key] = $sent[$field];
                }
            }

            return $out === [] ? null : $out;
        };

        return [
            'op' => $call->op() === null ? null : ApiCall::audited($call->op()),
            'subscription' => $pair('subscription_id', 'subscription_name'),
            'domain' => $pair('domain_id', 'domain_name'),
            'request_id' => $sent['request_id'] ?? null,
            'caller_login' => $call->isLocal() ? self::LOCAL_ACTOR : ApiCall::audited(['text', (string) $call->callerLogin()]),
            'source_address' => $call->isLocal() ? null : ApiCall::audited(['text', (string) $call->sourceAddress()]),
            'result' => null,
            'before' => null,
            'after' => null,
            'other_fields' => $other,
        ];
    }
}
