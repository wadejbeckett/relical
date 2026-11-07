<?php

// SPDX-License-Identifier: GPL-3.0-or-later

declare(strict_types=1);

namespace WHMCS\Module\Server\Relical\Admin;

use Illuminate\Database\Connection;
use WHMCS\Module\Server\Relical\Api\ControlClient;
use WHMCS\Module\Server\Relical\Api\Credentials;
use WHMCS\Module\Server\Relical\Billing\Day;
use WHMCS\Module\Server\Relical\Billing\UsageReader;
use WHMCS\Module\Server\Relical\Binding\Binding;
use WHMCS\Module\Server\Relical\Lifecycle\Actions;
use WHMCS\Module\Server\Relical\Support\DifferenceTable;
use WHMCS\Module\Server\Relical\Support\Factory;
use WHMCS\Module\Server\Relical\Support\Module;
use WHMCS\Module\Server\Relical\Support\ServerResolver;
use WHMCS\Module\Server\Relical\Support\Settings;
use WHMCS\Module\Server\Relical\Whmcs\CapsuleRepository;
use WHMCS\Module\Server\Relical\Whmcs\Repository;

/**
 * The administrator's view of one archiving addon in the client's profile
 * (plan D6, W20): the custom buttons "Check state" and "Read usage now",
 * and the fields of the addon's admin tab.
 *
 * Neither button changes billing. "Check state" sends archive-get, a read,
 * and keeps the answer for the fields (StateSnapshots); a domain renamed or
 * moved within its account is followed on the binding as every other call
 * follows it (Binding), and one moved to another account or removed is
 * marked as such, which keeps its addon billed until a person decides.
 * "Read usage now" reads the addon's usage by the cron's own rules
 * (UsageReader::readAddon): the day keeps its highest figure, a failure
 * carries the last figure and never records zero, and no charge, slot,
 * invoice or billable item is written. Nothing is ever written to the
 * addon's admin notes.
 *
 * A button answers "success" or the error WHMCS shows, with the server key
 * masked; the tab fields never call Plesk and turn any fault into one
 * field, so neither can stop WHMCS's page.
 */
final class AddonView
{
    public const CHECK_STATE = 'Check state';
    public const READ_USAGE = 'Read usage now';

    /** The field that links to the module page, and that carries a fault. */
    public const LINK_FIELD = Module::DISPLAY_NAME;

    /** @var \Closure(): \DateTimeImmutable */
    private readonly \Closure $clock;

    /** @var \Closure(string): void */
    private readonly \Closure $activity;

    /**
     * @param (\Closure(): \DateTimeImmutable)|null $clock Factory::now() when null
     * @param (\Closure(string): void)|null $activity logActivity() when null
     */
    public function __construct(
        private readonly Repository $whmcs,
        private readonly Binding $binding,
        private readonly ServerResolver $servers,
        private readonly StateSnapshots $states,
        private readonly bool $verboseUsageLog,
        ?\Closure $clock = null,
        ?\Closure $activity = null,
    ) {
        $this->clock = $clock ?? static fn (): \DateTimeImmutable => Factory::now();
        $this->activity = $activity ?? static function (string $message): void {
            if (function_exists('logActivity')) {
                logActivity($message);
            }
        };
    }

    /** The view on WHMCS's own database, settings and clock. */
    public static function fromWhmcs(): self
    {
        $db = self::connection();
        $clock = static fn (): \DateTimeImmutable => Factory::now();
        $whmcs = new CapsuleRepository($db, $clock);
        $settings = Settings::load($whmcs);
        $differences = new DifferenceTable(static fn (): Connection => $db, Day::installationZone(), $clock);

        return new self(
            $whmcs,
            new Binding($whmcs, $differences),
            new ServerResolver($whmcs, $settings->tlsPins()),
            new StateSnapshots($db),
            $settings->verboseUsageLog(),
            $clock,
        );
    }

    /** @return array<string, string> the custom buttons: label => the suffix of the relical_ function */
    public static function buttons(): array
    {
        return [self::CHECK_STATE => 'CheckState', self::READ_USAGE => 'ReadUsageNow'];
    }

    /**
     * relical_CheckState: archive-get for the addon's domain, the answer
     * kept for the fields.
     *
     * @param array<string, mixed> $params
     */
    public static function checkStateCall(array $params): string
    {
        $addonId = self::addonId($params);
        if ($addonId === null) {
            return Actions::NOT_AN_ADDON;
        }
        try {
            return self::fromWhmcs()->checkState($addonId);
        } catch (\Throwable $e) {
            return self::mask(sprintf('%s could not check the state of add-on %d: %s', Module::DISPLAY_NAME, $addonId, $e->getMessage()), $params);
        }
    }

    /**
     * relical_ReadUsageNow: the addon's usage read now.
     *
     * @param array<string, mixed> $params
     */
    public static function readUsageCall(array $params): string
    {
        $addonId = self::addonId($params);
        if ($addonId === null) {
            return Actions::NOT_AN_ADDON;
        }
        try {
            $reader = UsageReader::fromWhmcs();

            return self::mask(self::fromWhmcs()->readUsage($reader, $addonId), $params);
        } catch (\Throwable $e) {
            return self::mask(self::usageFailed($addonId, $e->getMessage()), $params);
        }
    }

    /**
     * relical_AdminServicesTabFields: the facts of the addon, escaped, and a
     * link to the module page; a fault is one field.
     *
     * @param array<string, mixed> $params
     * @return array<string, string>
     */
    public static function tabFieldsCall(array $params): array
    {
        $addonId = self::addonId($params);
        if ($addonId === null) {
            return [self::LINK_FIELD => self::html(Actions::NOT_AN_ADDON)];
        }
        try {
            return self::tabFields(AddonFacts::fromWhmcs()->of($addonId), $addonId);
        } catch (\Throwable $e) {
            return [self::LINK_FIELD => self::html(self::mask(sprintf('The facts of add-on %d could not be read: %s', $addonId, $e->getMessage()), $params))];
        }
    }

    /**
     * The tab fields of facts: every value escaped, then the link.
     *
     * @param array<string, string> $facts
     * @return array<string, string>
     */
    public static function tabFields(array $facts, int $addonId): array
    {
        $fields = array_map(self::html(...), $facts);
        $fields[self::LINK_FIELD] = sprintf('<a href="%s">Open in %s</a>', self::html(AddonFacts::modulePage($addonId)), self::html(Module::DISPLAY_NAME));

        return $fields;
    }

    public function checkState(int $addonId): string
    {
        $binding = $this->whmcs->binding($addonId);
        if ($binding === null || $binding->domainGuid === '') {
            return sprintf('Add-on %d archives no domain yet: there is nothing to check in Plesk', $addonId);
        }
        $client = ControlClient::forServer($this->credentials($binding->serverId), $this->verboseUsageLog);
        if ($binding->live()) {
            // Renames and moves are followed as every call follows them.
            $answer = $this->binding->call(
                $client,
                $binding,
                static fn ($target) => $client->archiveGet($target, $addonId)
            );
            $status = $answer->status;
            $domain = $answer->binding->domainName;
        } else {
            // An ended or released binding is history: it is asked about,
            // never changed.
            $status = $client->archiveGet(Binding::target($binding), $addonId);
            $domain = $binding->domainName;
        }
        $this->states->save($addonId, $binding->serverId, $status, ($this->clock)());
        $this->log($addonId, $domain, 'state checked in Plesk: ' . $status->state);

        return Actions::SUCCESS;
    }

    public function readUsage(UsageReader $reader, int $addonId): string
    {
        try {
            $run = $reader->readAddon($addonId);
        } catch (\DomainException $refused) {
            return self::usageFailed($addonId, $refused->getMessage());
        }
        if ($run->serversFailed !== []) {
            return self::usageFailed($addonId, implode('; ', $run->serversFailed));
        }
        if (isset($run->faults[$addonId])) {
            return self::usageFailed($addonId, $run->faults[$addonId]);
        }
        $binding = $this->whmcs->binding($addonId);
        $domain = $binding->domainName ?? 'its domain';
        if (in_array($addonId, $run->missing, true)) {
            return self::usageFailed($addonId, sprintf('Plesk lists no archive for %s; its last size is carried', $domain));
        }
        if (isset($run->unrecorded[$addonId])) {
            return self::usageFailed($addonId, sprintf(
                'Plesk gives no measured size for %s (%s); its last size is carried',
                $domain,
                $run->unrecorded[$addonId]
            ));
        }
        $this->log($addonId, $domain, 'usage read from Plesk');

        return Actions::SUCCESS;
    }

    private function credentials(int $serverId): Credentials
    {
        return $this->servers->forServer($serverId)->credentials;
    }

    private function log(int $addonId, string $domain, string $what): void
    {
        try {
            ($this->activity)(sprintf('%s: add-on %d, %s: %s', Module::DISPLAY_NAME, $addonId, $domain, $what));
        } catch (\Throwable) {
            // The activity log is a record, never a reason to fail a button.
        }
    }

    private static function usageFailed(int $addonId, string $why): string
    {
        return sprintf('%s could not read the usage of add-on %d: %s', Module::DISPLAY_NAME, $addonId, $why);
    }

    private static function html(string $text): string
    {
        return htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    private static function connection(): Connection
    {
        $db = \WHMCS\Database\Capsule::connection();
        if (!$db instanceof Connection) {
            throw new \LogicException('WHMCS gave no database connection');
        }

        return $db;
    }

    /**
     * The addon a call is for; null for a call that carries none (a
     * product's call).
     *
     * @param array<string, mixed> $params
     */
    private static function addonId(array $params): ?int
    {
        $id = $params['addonId'] ?? null;
        if (is_int($id)) {
            return $id > 0 ? $id : null;
        }
        if (is_string($id) && preg_match('/^[1-9][0-9]{0,9}$/D', $id) === 1) {
            return (int) $id;
        }

        return null;
    }

    /**
     * $message with the server key WHMCS passed replaced by ***.
     *
     * @param array<string, mixed> $params
     */
    private static function mask(string $message, array $params): string
    {
        $key = $params['serverpassword'] ?? null;

        return is_string($key) && $key !== '' ? str_replace($key, '***', $message) : $message;
    }
}
