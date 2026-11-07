<?php

// SPDX-License-Identifier: GPL-3.0-or-later

declare(strict_types=1);

namespace WHMCS\Module\Server\Relical\Admin;

use Illuminate\Database\Connection;
use WHMCS\Module\Server\Relical\Api\ControlClient;
use WHMCS\Module\Server\Relical\Api\Result\HeldArchive;
use WHMCS\Module\Server\Relical\Api\Target;
use WHMCS\Module\Server\Relical\Billing\Day;
use WHMCS\Module\Server\Relical\Billing\Recovery;
use WHMCS\Module\Server\Relical\Billing\RecoveryRefusedException;
use WHMCS\Module\Server\Relical\Billing\TermsStore;
use WHMCS\Module\Server\Relical\Binding\BindingRefusedException;
use WHMCS\Module\Server\Relical\Binding\Resolver;
use WHMCS\Module\Server\Relical\Client\SubscriptionCache;
use WHMCS\Module\Server\Relical\Lifecycle\Actions;
use WHMCS\Module\Server\Relical\Lifecycle\Converger;
use WHMCS\Module\Server\Relical\Lifecycle\IntentRow;
use WHMCS\Module\Server\Relical\Lifecycle\IntentStore;
use WHMCS\Module\Server\Relical\Reconcile\Difference;
use WHMCS\Module\Server\Relical\Reconcile\Reconciler;
use WHMCS\Module\Server\Relical\Support\ConnectionTest;
use WHMCS\Module\Server\Relical\Support\Factory;
use WHMCS\Module\Server\Relical\Support\Module;
use WHMCS\Module\Server\Relical\Support\ResolvedServer;
use WHMCS\Module\Server\Relical\Support\ServerResolutionException;
use WHMCS\Module\Server\Relical\Support\ServerResolver;
use WHMCS\Module\Server\Relical\Support\Settings;
use WHMCS\Module\Server\Relical\Text\AdminText;
use WHMCS\Module\Server\Relical\Whmcs\AddonRow;
use WHMCS\Module\Server\Relical\Whmcs\BindingRow;
use WHMCS\Module\Server\Relical\Whmcs\CapsuleRepository;
use WHMCS\Module\Server\Relical\Whmcs\Repository;
use WHMCS\Module\Server\Relical\Whmcs\ServiceRow;

/**
 * The module page, Addons > Relical for WHMCS (plan D6, W17), in six tabs:
 *
 * - Archived domains: one row per archiving addon, its facts exactly as
 *   AddonFacts gives them (the same facts as the addon's admin tab fields,
 *   so the page holds them where WHMCS does not render those fields);
 *   filtered by a group of differences; addon=<id> (AddonFacts::modulePage)
 *   opens on that addon's row, drawn first and marked. Each row has its
 *   own "Check state" (archive-get, kept in StateSnapshots, as the addon's
 *   own button keeps it), so Plesk's state is shown here even where WHMCS
 *   renders neither the addon's tab fields nor its custom buttons.
 * - Differences: the reconciliation's open list, in the order of its mail.
 * - Held archives: Plesk's held archives, matched to WHMCS by GUID, with
 *   the recovery fees raised for them and "Raise recovery fee" for each
 *   client whose add-on archived the domain; then every recovery fee paid
 *   and not used, with "Mark credited" for one credited to the client.
 * - Charges: the ledger by addon and slot, with invoice, item and billable
 *   item links, void reasons and what bills a void charge again.
 * - Pending: Pending addons with their reason, and the states Plesk has not
 *   confirmed, with "Retry now", "Set domain" and, for an addon with a
 *   domain, "Raise recovery fee".
 * - Servers: each Relical server record with Test Connection, the version
 *   it last found, the last usage read and the certificate pin.
 *
 * Every load first freezes the saved settings into terms
 * (TermsStore::sync('admin:<id>'), as after a settings save). Nothing else
 * changes on a GET: every action is a POST, acted on only when the caller
 * confirms WHMCS's CSRF token, and an action named in a GET is ignored.
 * "Set domain" writes a chosen binding only for a Pending addon that
 * archives no domain; "Retry now" sends one open intent by the converger's
 * own rules; "Check state" reads archive-get by AddonView's own rules;
 * "Test Connection" reads info. None of them charges or voids anything;
 * "Raise recovery fee" alone raises a billable item, the recovery fee, by
 * Billing\Recovery's own rules (the archive read from Plesk, one open
 * recovery per archive). "Mark credited" only records that the
 * administrator credited a paid, unused fee to the client in WHMCS: the
 * fee then resumes no archive and stops no other being raised.
 *
 * Every value is escaped (Html); a fault in a tab or an action is shown as
 * a notice and never stops WHMCS's page; the server key never reaches the
 * page.
 */
final class AdminPage
{
    public const TAB_DOMAINS = 'domains';
    public const TAB_DIFFERENCES = 'differences';
    public const TAB_HELD = 'held';
    public const TAB_CHARGES = 'charges';
    public const TAB_PENDING = 'pending';
    public const TAB_SERVERS = 'servers';

    public const TABS = [
        self::TAB_DOMAINS => 'Archived domains',
        self::TAB_DIFFERENCES => 'Differences',
        self::TAB_HELD => 'Held archives',
        self::TAB_CHARGES => 'Charges',
        self::TAB_PENDING => 'Pending',
        self::TAB_SERVERS => 'Servers',
    ];

    public const ACTION_RETRY = 'retry';
    public const ACTION_SET_DOMAIN = 'set-domain';
    public const ACTION_TEST = 'test-connection';
    public const ACTION_CHECK_STATE = 'check-state';
    public const ACTION_RAISE_RECOVERY = 'raise-recovery';
    public const ACTION_CREDIT_RECOVERY = 'credit-recovery';

    public const RETRY = 'Retry now';
    public const SET_DOMAIN = 'Set domain';
    public const TEST = 'Test Connection';
    public const CHECK_STATE = AddonView::CHECK_STATE;
    public const RAISE_RECOVERY = 'Raise recovery fee';
    public const CREDIT_RECOVERY = Recovery::CREDIT;

    /** The charges shown without an addon filter, newest first. */
    public const CHARGE_LIMIT = 500;

    private const DOMAIN_LENGTH = 253;

    /** @var \Closure(): \DateTimeImmutable */
    private readonly \Closure $clock;

    /** @var \Closure(): Converger */
    private readonly \Closure $converger;

    /** @var \Closure(): AddonView */
    private readonly \Closure $addonView;

    /** @var \Closure(): Recovery */
    private readonly \Closure $recovery;

    /** @var \Closure(string): void */
    private readonly \Closure $activity;

    /** @var array<int, string> client names by id, read once per page */
    private array $clients = [];

    /**
     * @param \Closure(): Converger $converger built only when "Retry now" is pressed
     * @param \Closure(): AddonView $addonView built only when "Check state" is pressed
     * @param \Closure(): Recovery $recovery built only when "Raise recovery fee" is pressed
     * @param (\Closure(): \DateTimeImmutable)|null $clock Factory::now() when null
     * @param (\Closure(string): void)|null $activity logActivity() when null
     */
    public function __construct(
        private readonly Connection $db,
        private readonly Repository $whmcs,
        private readonly Settings $settings,
        private readonly TermsStore $terms,
        private readonly AddonFacts $facts,
        private readonly ServerResolver $servers,
        private readonly Resolver $resolver,
        private readonly IntentStore $intents,
        private readonly SubscriptionCache $subscriptions,
        private readonly HeldArchives $held,
        private readonly ServerChecks $checks,
        private readonly \DateTimeZone $zone,
        \Closure $converger,
        \Closure $addonView,
        \Closure $recovery,
        ?\Closure $clock = null,
        ?\Closure $activity = null,
    ) {
        $this->converger = $converger;
        $this->addonView = $addonView;
        $this->recovery = $recovery;
        $this->clock = $clock ?? static fn (): \DateTimeImmutable => Factory::now();
        $this->activity = $activity ?? static function (string $message): void {
            if (function_exists('logActivity')) {
                logActivity($message);
            }
        };
    }

    /** The page on WHMCS's own database, settings, time zone and clock. */
    public static function fromWhmcs(): self
    {
        $db = \WHMCS\Database\Capsule::connection();
        if (!$db instanceof Connection) {
            throw new \LogicException('WHMCS gave no database connection');
        }
        $clock = static fn (): \DateTimeImmutable => Factory::now();
        $zone = Day::installationZone();
        $whmcs = new CapsuleRepository($db, $clock);
        $settings = Settings::load($whmcs);
        $servers = new ServerResolver($whmcs, $settings->tlsPins());

        return new self(
            $db,
            $whmcs,
            $settings,
            new TermsStore($db, $whmcs, $clock),
            AddonFacts::fromWhmcs(),
            $servers,
            new Resolver($whmcs, $clock),
            new IntentStore($db, $clock),
            new SubscriptionCache($db, $clock),
            new HeldArchives($whmcs, $servers, $settings->verboseUsageLog()),
            new ServerChecks($db),
            $zone,
            static fn (): Converger => Converger::fromWhmcs(),
            static fn (): AddonView => AddonView::fromWhmcs(),
            static fn (): Recovery => Recovery::fromWhmcs(),
            $clock,
        );
    }

    /**
     * The page for one request.
     *
     * @param array<string, mixed> $query the request's GET values
     * @param array<string, mixed>|null $post its POST values; null for a GET
     * @param bool $tokenValid whether WHMCS confirmed the POST's CSRF token
     * @param string $actor admin:<id> of the administrator, or admin
     * @param string $link the module page's address (WHMCS's modulelink)
     * @param string $token WHMCS's CSRF token for the page's forms
     */
    public function render(array $query, ?array $post, bool $tokenValid, string $actor, string $link, string $token): string
    {
        $notices = [];
        try {
            $this->terms->sync($actor);
        } catch (\Throwable $e) {
            $notices[] = Html::notice('danger', 'The saved settings could not be frozen into terms: ' . $e->getMessage());
        }

        $tab = self::choice($post['tab'] ?? null) ?? self::choice($query['tab'] ?? null) ?? self::TAB_DOMAINS;
        if ($post !== null) {
            $notices[] = $tokenValid
                ? $this->act($post, $actor)
                : Html::notice('danger', 'This form could not be confirmed as sent from this page (its security token is missing or expired); nothing was changed. Open the page again and repeat the action.');
        }

        $html = '<div class="relical-admin">';
        $html .= $this->banners();
        $html .= implode('', $notices);
        $tabs = [];
        foreach (self::TABS as $key => $label) {
            $tabs[$key] = ['label' => $label, 'url' => self::url($link, ['tab' => $key])];
        }
        $html .= Html::tabs($tabs, $tab);
        $html .= '<div class="tab-content" style="padding-top:12px">';
        try {
            $html .= match ($tab) {
                self::TAB_DOMAINS => $this->domains($link, $query, $token),
                self::TAB_DIFFERENCES => $this->differences($link),
                self::TAB_HELD => $this->heldArchives($link, $token),
                self::TAB_CHARGES => $this->charges($link, $query),
                self::TAB_PENDING => $this->pending($link, $token),
                self::TAB_SERVERS => $this->serverList($link, $token),
            };
        } catch (\Throwable $e) {
            $html .= Html::notice('danger', sprintf('The tab %s could not be shown: %s', self::TABS[$tab], $e->getMessage()));
        }

        return $html . '</div></div>';
    }

    // ---- actions (POST only) ---------------------------------------------

    /** @param array<string, mixed> $post */
    private function act(array $post, string $actor): string
    {
        $action = is_string($post['action'] ?? null) ? $post['action'] : '';
        try {
            return match ($action) {
                self::ACTION_RETRY => $this->retry(self::id($post['addon'] ?? null), $actor),
                self::ACTION_SET_DOMAIN => $this->setDomain(
                    self::id($post['addon'] ?? null),
                    is_string($post['domain'] ?? null) ? trim($post['domain']) : '',
                    $actor
                ),
                self::ACTION_TEST => $this->testConnection(self::id($post['server'] ?? null), $actor),
                self::ACTION_CHECK_STATE => $this->checkState(self::id($post['addon'] ?? null), $actor),
                self::ACTION_RAISE_RECOVERY => $this->raiseRecovery($post, $actor),
                self::ACTION_CREDIT_RECOVERY => $this->creditRecovery(self::id($post['recovery'] ?? null), $actor),
                default => Html::notice('warning', 'The page did not name an action it knows; nothing was changed.'),
            };
        } catch (\Throwable $e) {
            return Html::notice('danger', 'The action could not be completed: ' . $e->getMessage());
        }
    }

    private function retry(?int $addonId, string $actor): string
    {
        if ($addonId === null) {
            return Html::notice('warning', 'No add-on was named; nothing was retried.');
        }
        $intent = $this->intents->get($addonId);
        if ($intent === null || !$intent->isOpen()) {
            return Html::notice('info', sprintf('Add-on %d has no state waiting for Plesk; nothing was sent.', $addonId));
        }
        $this->log(sprintf('%s: %s asked to retry add-on %d (%s) now', Module::DISPLAY_NAME, $actor, $addonId, $intent->desired));
        ($this->converger)()->retry($addonId);
        $after = $this->intents->get($addonId);
        if ($after === null || !$after->isOpen()) {
            return Html::notice('success', sprintf('Plesk confirmed the state of add-on %d: %s.', $addonId, $after === null ? $intent->desired : $after->desired));
        }

        return Html::notice('warning', sprintf(
            'Plesk has not confirmed the state of add-on %d (%s): %s The cron tries again%s.',
            $addonId,
            $after->desired,
            self::sentence($after->lastError ?? 'no answer was recorded.'),
            $after->nextAt === null ? '' : ' from ' . $this->time($after->nextAt)
        ));
    }

    private function setDomain(?int $addonId, string $domain, string $actor): string
    {
        if ($addonId === null) {
            return Html::notice('warning', 'No add-on was named; no domain was set.');
        }
        $addon = $this->archivingAddon($addonId);
        if ($addon === null) {
            return Html::notice('warning', sprintf('Add-on %d is not an Email Archiving add-on of %s; no domain was set.', $addonId, Module::DISPLAY_NAME));
        }
        if ($addon->status !== 'Pending') {
            return Html::notice('warning', sprintf('Add-on %d is %s: a domain is set here only for a Pending add-on; nothing was changed.', $addonId, $addon->status));
        }
        $binding = $this->whmcs->binding($addonId);
        if ($binding !== null && $binding->live()) {
            return Html::notice('warning', sprintf('Add-on %d already has %s (%s); nothing was changed.', $addonId, $binding->domainName, $binding->state));
        }
        if ($domain === '') {
            return Html::notice('warning', sprintf('Enter the domain add-on %d is to archive; nothing was changed.', $addonId));
        }
        $service = $this->whmcs->service($addon->serviceId);
        if ($service === null || $service->clientId !== $addon->clientId) {
            return Html::notice('warning', sprintf('The hosting service of add-on %d was not found; nothing was changed.', $addonId));
        }

        $server = $this->serverOf($addon, $service);
        try {
            $client = ControlClient::forServer($server->credentials, $this->settings->verboseUsageLog());
            $subscription = $client->subscriptionGet(Target::subscription(null, $this->resolver->asciiName($service->domain)));
            $chosen = $this->resolver->chooseFrom($subscription, $addon, $service, $server->serverId, $domain, $actor);
        } catch (BindingRefusedException $refused) {
            return Html::notice('warning', sprintf('%s cannot be set for add-on %d: %s. Nothing was changed.', $domain, $addonId, $server->credentials->mask($refused->getMessage())));
        } catch (\Throwable $e) {
            return Html::notice('danger', sprintf('%s could not be set for add-on %d: %s', $domain, $addonId, $server->credentials->mask($e->getMessage())));
        }
        $this->subscriptions->forget($service->id);
        $this->log(sprintf('%s: add-on %d, %s: domain chosen by %s', Module::DISPLAY_NAME, $addonId, $chosen->domainName, $actor));

        return Html::notice('success', sprintf(
            'Add-on %d will archive %s: the domain is chosen, and the cron switches archiving on once the add-on\'s order invoice is paid.',
            $addonId,
            $chosen->domainName
        ));
    }

    /**
     * archive-get for the addon's domain by AddonView's own rules (the same
     * call as the addon's "Check state" button), the answer kept for the
     * facts; nothing else is written.
     */
    private function checkState(?int $addonId, string $actor): string
    {
        if ($addonId === null) {
            return Html::notice('warning', 'No add-on was named; nothing was checked.');
        }
        if ($this->archivingAddon($addonId) === null) {
            return Html::notice('warning', sprintf('Add-on %d is not an Email Archiving add-on of %s; nothing was checked.', $addonId, Module::DISPLAY_NAME));
        }
        $binding = $this->whmcs->binding($addonId);
        if ($binding === null || $binding->domainGuid === '') {
            return Html::notice('info', sprintf('Add-on %d archives no domain yet: there is nothing to check in Plesk.', $addonId));
        }
        try {
            $answer = ($this->addonView)()->checkState($addonId);
        } catch (\Throwable $e) {
            return Html::notice('danger', sprintf('The state of add-on %d could not be checked in Plesk: %s', $addonId, $this->masked($binding->serverId, $e->getMessage())));
        }
        if ($answer !== Actions::SUCCESS) {
            return Html::notice('warning', self::sentence($this->masked($binding->serverId, $answer)));
        }
        $this->log(sprintf('%s: %s checked the state of add-on %d on the module page', Module::DISPLAY_NAME, $actor, $addonId));
        $last = $this->facts->of($addonId)[AddonFacts::STATE];

        return Html::notice('success', sprintf('Plesk\'s state of add-on %d was read: %s.', $addonId, explode(',', $last, 2)[0]));
    }

    /**
     * "Raise recovery fee": on a Pending addon (addon), or on a held archive
     * (server, archive, client). The archive, its purge date and its
     * domain are read from Plesk by Billing\Recovery, never taken from the
     * form.
     *
     * @param array<string, mixed> $post
     */
    private function raiseRecovery(array $post, string $actor): string
    {
        $addonId = self::id($post['addon'] ?? null);
        $serverId = self::id($post['server'] ?? null);
        $clientId = self::id($post['client'] ?? null);
        $archiveId = is_string($post['archive'] ?? null) ? trim($post['archive']) : '';
        if ($addonId === null && ($serverId === null || $clientId === null || $archiveId === '')) {
            return Html::notice('warning', 'No add-on or held archive was named; no recovery fee was raised.');
        }
        try {
            $recovery = $addonId !== null
                ? ($this->recovery)()->raiseForAddon($addonId, $actor)
                : ($this->recovery)()->raiseForArchive((int) $serverId, $archiveId, (int) $clientId, $actor);
        } catch (RecoveryRefusedException $refused) {
            return Html::notice('warning', $refused->getMessage());
        }
        $this->readClients([$recovery->clientId]);

        return Html::notice('success', sprintf(
            'Recovery fee #%d for %s raised: %s to client %s, on WHMCS\'s next cron invoice%s.',
            $recovery->id,
            $recovery->domainName,
            AdminText::money($recovery->amountCents, $recovery->currencyCode),
            $this->clientName($recovery->clientId),
            $recovery->pendingAddonId === null
                ? '. Once it is paid, an Email archiving add-on ordered for the domain resumes the held archive'
                : '. Once it is paid, the cron creates add-on ' . $recovery->pendingAddonId . ', which resumes the held archive'
        ));
    }

    /**
     * "Mark credited": records that the administrator credited a paid,
     * unused recovery fee to the client, so it resumes no archive and stops
     * no other fee. Nothing is billed, credited or sent in WHMCS.
     */
    private function creditRecovery(?int $recoveryId, string $actor): string
    {
        $recovery = $recoveryId === null ? null : $this->whmcs->recovery($recoveryId);
        if ($recovery === null) {
            return Html::notice('warning', 'No recovery fee was named; nothing was changed.');
        }
        if (!$this->whmcs->creditRecovery($recovery->id, $actor, ($this->clock)()->format('Y-m-d H:i:s'))) {
            return Html::notice('warning', sprintf('Recovery fee #%d for %s is not paid and unused (used, credited already, or not paid); nothing was changed.', $recovery->id, $recovery->domainName));
        }
        $this->log(sprintf('%s: %s marked recovery fee #%d for %s (%s) credited to client #%d', Module::DISPLAY_NAME, $actor, $recovery->id, $recovery->domainName, AdminText::money($recovery->amountCents, $recovery->currencyCode), $recovery->clientId));

        return Html::notice('success', sprintf(
            'Recovery fee #%d for %s (%s) is marked credited: it resumes no archive and stops no other fee being raised.',
            $recovery->id,
            $recovery->domainName,
            AdminText::money($recovery->amountCents, $recovery->currencyCode)
        ));
    }

    /** $message with the key of server record $serverId masked; unmasked only when the record cannot be read at all. */
    private function masked(int $serverId, string $message): string
    {
        try {
            return $this->servers->forServer($serverId)->credentials->mask($message);
        } catch (\Throwable) {
            return $message;
        }
    }

    private function testConnection(?int $serverId, string $actor): string
    {
        if ($serverId === null) {
            return Html::notice('warning', 'No server record was named; nothing was tested.');
        }
        try {
            $server = $this->servers->forServer($serverId);
        } catch (ServerResolutionException $e) {
            $this->checks->save($serverId, false, null, $e->getMessage(), ($this->clock)());

            return Html::notice('danger', $e->getMessage());
        }
        $result = ConnectionTest::check($server->credentials);
        $error = $server->credentials->mask($result['error']);
        $this->checks->save($serverId, $result['success'], $result['version'], $error, ($this->clock)());
        $this->log(sprintf('%s: %s ran Test Connection on server record #%d: %s', Module::DISPLAY_NAME, $actor, $serverId, $result['success'] ? 'passed' : 'failed'));

        return $result['success']
            ? Html::notice('success', sprintf('Test Connection to server record #%d passed: Relical for Plesk %s.', $serverId, (string) $result['version']))
            : Html::notice('danger', sprintf('Test Connection to server record #%d failed: %s', $serverId, $error));
    }

    // ---- the tabs ----------------------------------------------------------

    /** @param array<string, mixed> $query */
    private function domains(string $link, array $query, string $token): string
    {
        $addons = $this->whmcs->relicalAddons();
        $action = self::url($link, ['tab' => self::TAB_DOMAINS]);
        $open = $this->openGroupsByAddon();
        $group = self::id($query['diff'] ?? null);
        if ($group !== null && !in_array($group, Difference::GROUPS, true)) {
            $group = null;
        }
        $wanted = self::id($query['addon'] ?? null);

        $html = '<p>Filter by difference: ';
        $filters = [($group === null ? '<strong>All</strong>' : Html::link(self::url($link, ['tab' => self::TAB_DOMAINS]), 'All'))];
        foreach (Difference::GROUPS as $g) {
            $count = 0;
            foreach ($open as $groups) {
                $count += isset($groups[$g]) ? 1 : 0;
            }
            if ($count === 0) {
                continue;
            }
            $label = sprintf('%s (%d)', self::groupTitle($g), $count);
            $filters[] = $g === $group ? '<strong>' . Html::e($label) . '</strong>' : Html::link(self::url($link, ['tab' => self::TAB_DOMAINS, 'diff' => (string) $g]), $label);
        }
        $html .= implode(' | ', $filters) . '</p>';

        $notice = '';
        if ($wanted !== null && !in_array($wanted, array_map(static fn (AddonRow $a): int => $a->id, $addons), true)) {
            $notice = Html::notice('warning', sprintf('Add-on %d is not an Email Archiving add-on of %s.', $wanted, Module::DISPLAY_NAME));
        }

        if ($wanted !== null) {
            // The addon the link names comes first, the others in their order.
            usort($addons, static fn (AddonRow $a, AddonRow $b): int => (int) ($b->id === $wanted) <=> (int) ($a->id === $wanted));
        }

        $head = ['Add-on', 'Client', 'Service', 'WHMCS status', ...AddonFacts::LABELS, 'Charges', ''];
        $rows = [];
        $this->readClients(array_map(static fn (AddonRow $a): int => $a->clientId, $addons));
        foreach ($addons as $addon) {
            if ($group !== null && !isset($open[$addon->id][$group])) {
                continue;
            }
            $attributes = ['id' => 'relical-addon-' . $addon->id, 'data-addon' => (string) $addon->id];
            if ($addon->id === $wanted) {
                $attributes['class'] = 'info';
            }
            $cells = [
                Html::cell(Html::link(self::addonUrl($addon), '#' . $addon->id)),
                Html::cell(Html::link('clientssummary.php?userid=' . $addon->clientId, $this->clientName($addon->clientId))),
                Html::cell(Html::link('clientsservices.php?userid=' . $addon->clientId . '&id=' . $addon->serviceId, '#' . $addon->serviceId)),
                Html::text($addon->status),
            ];
            try {
                foreach ($this->facts->of($addon->id) as $label => $value) {
                    $cells[] = Html::text($value, ['data-fact' => $label]);
                }
            } catch (\Throwable $e) {
                $cells[] = Html::text('The facts of this add-on could not be read: ' . $e->getMessage(), ['colspan' => (string) count(AddonFacts::LABELS)]);
            }
            $cells[] = Html::cell(Html::link(self::url($link, ['tab' => self::TAB_CHARGES, 'addon' => (string) $addon->id]), 'Charges'));
            $cells[] = Html::cell(Html::form($action, $token, ['action' => self::ACTION_CHECK_STATE, 'addon' => (string) $addon->id, 'tab' => self::TAB_DOMAINS], self::CHECK_STATE));
            $rows[] = ['cells' => $cells, 'attributes' => $attributes];
        }

        return $html . $notice . Html::table($head, $rows, $group === null ? 'No Email Archiving add-on exists yet.' : 'No add-on has an open difference in this group.');
    }

    private function differences(string $link): string
    {
        $rows = [];
        foreach ($this->db->table('mod_relical_differences')->whereNull('resolved_at')->get() as $row) {
            $rows[] = (array) $row;
        }
        usort($rows, static function (array $a, array $b): int {
            $amountA = $a['amount_cents'] === null ? -1 : (int) $a['amount_cents'];
            $amountB = $b['amount_cents'] === null ? -1 : (int) $b['amount_cents'];

            return [(int) $a['group'], -$amountA, (int) $a['id']] <=> [(int) $b['group'], -$amountB, (int) $b['id']];
        });
        $currencies = [];
        foreach ($this->whmcs->currencies() as $currency) {
            $currencies[$currency->code] = $currency;
        }

        $out = [];
        foreach ($rows as $row) {
            $group = (int) $row['group'];
            $addonId = $row['addon_id'] === null ? null : (int) $row['addon_id'];
            $amount = '';
            if ($row['amount_cents'] !== null && is_string($row['currency_code']) && $row['currency_code'] !== '') {
                $amount = AdminText::money((int) $row['amount_cents'], $row['currency_code'], $currencies[$row['currency_code']] ?? null);
            }
            $subject = $addonId !== null
                ? Html::link(self::url($link, ['tab' => self::TAB_DOMAINS, 'addon' => (string) $addonId]) . '#relical-addon-' . $addonId, 'Add-on #' . $addonId)
                : Html::e($row['domain_guid'] === null ? '' : 'GUID ' . $row['domain_guid']);
            $out[] = ['cells' => [
                Html::text(self::groupTitle($group)),
                Html::text((string) $row['day']),
                Html::text((string) $row['detail']),
                Html::text($amount),
                Html::cell($subject),
                Html::text($row['mailed_at'] === null ? 'not yet' : (string) $row['mailed_at']),
            ], 'attributes' => ['data-kind' => (string) $row['kind']]];
        }

        return '<p>The daily reconciliation\'s open list, in the order of its mail: by group, the most at stake first. A difference that is resolved leaves the list at the next reconciliation.</p>'
            . Html::table(['Group', 'Recorded', 'Difference', 'At stake per month', 'Add-on or domain', 'Mailed'], $out, 'The reconciliation lists no difference.');
    }

    private function heldArchives(string $link, string $token): string
    {
        $now = ($this->clock)();
        $action = self::url($link, ['tab' => self::TAB_HELD]);
        $html = '<p>The archives Relical for Plesk holds after their archiving ended, read from each server now. Plesk purges an archive only when its administrator does so after the purge date; nothing here deletes or purges.</p>';
        foreach ($this->held->read() as $server) {
            $html .= '<h4>' . Html::e('Server record ' . $server['server']) . '</h4>';
            if ($server['error'] !== null) {
                $html .= Html::notice('warning', 'The held archives of this server could not be read: ' . $server['error']);
                continue;
            }
            $rows = [];
            foreach ($server['held'] as $entry) {
                $cells = $this->heldCells($entry['archive'], $entry['bindings'], $entry['recoveries'], $link, $now);
                $cells[] = Html::cell(implode(' ', $this->raiseForms($server['serverId'], $entry['archive'], $entry['bindings'], $entry['recoveries'], $action, $token, $now)));
                $rows[] = ['cells' => $cells, 'attributes' => ['data-archive' => $entry['archive']->archiveId]];
            }
            $html .= Html::table(
                ['Archive', 'Last domain', 'Last subscription', 'Last account login', 'Held because', 'Held since', 'Purge due', 'Whose storage', 'Stored size', 'WHMCS', 'Recovery fees', ''],
                $rows,
                'Plesk holds no archive on this server.'
            );
        }

        return $html . $this->paidFees($action, $token);
    }

    /**
     * Every recovery fee paid and neither used nor credited, whether or not
     * Plesk still holds its archive, with "Mark credited": a fee paid
     * twice, or paid after Plesk let go of the archive, is credited to the
     * client in WHMCS and then marked here.
     */
    private function paidFees(string $action, string $token): string
    {
        $fees = $this->whmcs->paidUnusedRecoveries();
        $this->readClients(array_map(static fn (\WHMCS\Module\Server\Relical\Whmcs\RecoveryRow $r): int => $r->clientId, $fees));
        $rows = [];
        foreach ($fees as $fee) {
            $rows[] = ['cells' => [
                Html::text('#' . $fee->id),
                Html::text($fee->domainName),
                Html::text($fee->archiveId),
                Html::cell(Html::link('clientssummary.php?userid=' . $fee->clientId, $this->clientName($fee->clientId))),
                Html::text(AdminText::money($fee->amountCents, $fee->currencyCode)),
                Html::cell(Html::e((string) $fee->paidAt) . ($fee->invoiceId === null ? '' : ' ' . Html::link('invoices.php?action=edit&id=' . $fee->invoiceId, 'invoice #' . $fee->invoiceId))),
                Html::text($fee->pendingAddonId === null ? '' : 'add-on ' . $fee->pendingAddonId),
                Html::cell(Html::form($action, $token, ['action' => self::ACTION_CREDIT_RECOVERY, 'recovery' => (string) $fee->id, 'tab' => self::TAB_HELD], self::CREDIT_RECOVERY)),
            ], 'attributes' => ['data-recovery' => (string) $fee->id]];
        }

        return '<h4>' . Html::e('Recovery fees paid and not used') . '</h4>'
            . '<p>' . Html::e('A paid fee resumes its archive when the add-on waiting for it is created. One paid twice, or paid after Plesk let go of the archive, is credited to the client in WHMCS and then marked credited here, so it resumes nothing later.') . '</p>'
            . Html::table(['Fee', 'Domain', 'Archive', 'Client', 'Amount', 'Paid', 'Waiting', ''], $rows, 'No recovery fee is paid and waiting.');
    }

    /**
     * One "Raise recovery fee" per client whose add-on archived the domain,
     * while the archive is not past its purge date and no recovery for it
     * is open; Billing\Recovery checks all of it again when it is pressed.
     *
     * @param list<BindingRow> $bindings
     * @param list<\WHMCS\Module\Server\Relical\Whmcs\RecoveryRow> $recoveries
     * @return list<string>
     */
    private function raiseForms(int $serverId, HeldArchive $archive, array $bindings, array $recoveries, string $action, string $token, \DateTimeImmutable $now): array
    {
        if (new \DateTimeImmutable($archive->purgeDue) <= $now) {
            return [];
        }
        foreach ($recoveries as $recovery) {
            if ($recovery->blocks()) {
                return [];
            }
        }
        $forms = [];
        $clients = [];
        foreach ($bindings as $binding) {
            if (isset($clients[$binding->clientId])) {
                continue;
            }
            $clients[$binding->clientId] = true;
            $forms[] = Html::form($action, $token, [
                'action' => self::ACTION_RAISE_RECOVERY,
                'server' => (string) $serverId,
                'archive' => $archive->archiveId,
                'client' => (string) $binding->clientId,
                'tab' => self::TAB_HELD,
            ], count($bindings) > 1 ? self::RAISE_RECOVERY . ' (' . $this->clientName($binding->clientId) . ')' : self::RAISE_RECOVERY);
        }

        return $forms;
    }

    /**
     * @param list<BindingRow> $bindings
     * @param list<\WHMCS\Module\Server\Relical\Whmcs\RecoveryRow> $recoveries
     * @return list<string>
     */
    private function heldCells(HeldArchive $archive, array $bindings, array $recoveries, string $link, \DateTimeImmutable $now): array
    {
        $purge = new \DateTimeImmutable($archive->purgeDue);
        $matches = [];
        $this->readClients(array_map(static fn (BindingRow $b): int => $b->clientId, $bindings));
        foreach ($bindings as $binding) {
            $matches[] = sprintf(
                '%s, %s (add-on %s, binding %s)',
                Html::link('clientssummary.php?userid=' . $binding->clientId, $this->clientName($binding->clientId)),
                Html::e($binding->domainName),
                Html::link(self::url($link, ['tab' => self::TAB_DOMAINS, 'addon' => (string) $binding->addonId]) . '#relical-addon-' . $binding->addonId, '#' . $binding->addonId),
                Html::e($binding->state)
            );
        }
        $fees = [];
        foreach ($recoveries as $recovery) {
            $state = $recovery->usedAt !== null ? 'used ' . $recovery->usedAt
                : ($recovery->paidAt !== null ? 'paid ' . $recovery->paidAt
                    : ($recovery->voidedAt !== null ? 'void ' . $recovery->voidedAt . ' (' . (string) $recovery->voidReason . ')' : 'open'));
            $fees[] = Html::e(sprintf(
                '#%d %s raised %s by %s, %s%s',
                $recovery->id,
                AdminText::money($recovery->amountCents, $recovery->currencyCode),
                $recovery->raisedAt,
                $recovery->raisedBy,
                $state,
                $recovery->pendingAddonId === null ? '' : ', for add-on ' . $recovery->pendingAddonId
            )) . ($recovery->invoiceId === null ? '' : ' ' . Html::link('invoices.php?action=edit&id=' . $recovery->invoiceId, 'invoice #' . $recovery->invoiceId));
        }

        return [
            Html::text($archive->archiveId),
            Html::text(sprintf('%s (GUID %s)', $archive->lastDomain->name, $archive->lastDomain->guid)),
            Html::text($archive->lastSubscription->name),
            Html::text($archive->lastAccount->login),
            Html::text($archive->heldReason),
            Html::text($this->time(new \DateTimeImmutable($archive->heldSince))),
            Html::text($this->time($purge) . ($purge <= $now ? ' (past: Plesk may purge it)' : '')),
            Html::text($archive->destinationOwner === 'client' ? "the client's own storage" : 'our storage'),
            Html::text(AdminText::size($archive->storedBytes)),
            Html::cell($matches === [] ? Html::e('no WHMCS add-on archived this domain') : implode('<br>', $matches)),
            Html::cell($fees === [] ? Html::e('none raised') : implode('<br>', $fees)),
        ];
    }

    /** @param array<string, mixed> $query */
    private function charges(string $link, array $query): string
    {
        $addonId = self::id($query['addon'] ?? null);
        $builder = $this->db->table('mod_relical_charges');
        if ($addonId !== null) {
            $builder->where('addon_id', $addonId);
        }
        $rows = [];
        foreach ($builder->orderByDesc('id')->limit(self::CHARGE_LIMIT + 1)->get() as $row) {
            $rows[] = (array) $row;
        }
        $html = '';
        if ($addonId !== null) {
            $html .= '<p>' . Html::e(sprintf('The charges of add-on %d.', $addonId)) . ' ' . Html::link(self::url($link, ['tab' => self::TAB_CHARGES]), 'Every add-on') . '</p>';
        }
        if (count($rows) > self::CHARGE_LIMIT) {
            array_pop($rows);
            $html .= Html::notice('info', sprintf('The newest %d charges are shown; open the charges of one add-on from Archived domains to see all of its own.', self::CHARGE_LIMIT));
        }
        if ($rows === []) {
            return $html . '<p>' . Html::e($addonId === null ? 'No storage has been charged yet.' : 'No storage has been charged for this add-on yet.') . '</p>';
        }

        // What each charge bills again, and what bills it again.
        $ids = array_map(static fn (array $r): int => (int) $r['id'], $rows);
        $billsAgain = [];
        $billedAgainBy = [];
        foreach (array_chunk($ids, 500) as $chunk) {
            foreach ($this->db->table('mod_relical_rebills')->whereIn('rebill_id', $chunk)->orWhereIn('void_id', $chunk)->get() as $rebill) {
                $l = (array) $rebill;
                $billsAgain[(int) $l['rebill_id']][] = sprintf('#%d (%d blocks)', (int) $l['void_id'], (int) $l['blocks']);
                $billedAgainBy[(int) $l['void_id']][] = sprintf('#%d (%d blocks)', (int) $l['rebill_id'], (int) $l['blocks']);
            }
        }

        // The slots, grouped by addon then slot, oldest first.
        $groups = [];
        foreach ($rows as $row) {
            $groups[(int) $row['addon_id']][(string) $row['slot_start']][] = $row;
        }
        ksort($groups);
        $out = [];
        foreach ($groups as $id => $slots) {
            ksort($slots);
            $addon = $this->whmcs->addon($id);
            $binding = $this->whmcs->binding($id);
            foreach ($slots as $start => $charges) {
                usort($charges, static fn (array $a, array $b): int => (int) $a['id'] <=> (int) $b['id']);
                $slot = (array) ($this->db->table('mod_relical_slots')->where('addon_id', $id)->where('slot_start', $start)->first() ?? []);
                $currency = is_string($slot['currency_code'] ?? null) ? $slot['currency_code'] : '';
                $out[] = ['cells' => [Html::cell(
                    '<strong>' . Html::link(self::url($link, ['tab' => self::TAB_DOMAINS, 'addon' => (string) $id]) . '#relical-addon-' . $id, 'Add-on #' . $id) . '</strong> '
                    . Html::e(sprintf(
                        '%s, slot %s to %s: %s',
                        $binding->domainName ?? 'no domain',
                        $start,
                        (string) ($slot['slot_end'] ?? '?'),
                        $slot === [] ? 'the slot is not stored' : sprintf(
                            '%d blocks charged, %s per block of %s, minimum %d',
                            (int) $slot['charged_blocks'],
                            AdminText::money((int) $slot['block_cents'], $currency),
                            AdminText::size((int) $slot['block_bytes']),
                            (int) $slot['floor_blocks']
                        )
                    )),
                    ['colspan' => '11']
                )], 'attributes' => ['class' => 'active', 'data-slot' => $id . ':' . $start]];
                foreach ($charges as $charge) {
                    $out[] = ['cells' => $this->chargeCells($charge, $addon, $currency, $billsAgain, $billedAgainBy), 'attributes' => ['data-charge' => (string) $charge['id']]];
                }
            }
        }

        return $html . Html::table(
            ['Charge', 'Kind', 'Blocks', 'Amount', 'State', 'Invoice', 'Invoice item', 'Billable item', 'Bills again', 'Billed again by', 'Recorded'],
            $out,
            ''
        );
    }

    /**
     * @param array<string, mixed> $charge
     * @param array<int, list<string>> $billsAgain
     * @param array<int, list<string>> $billedAgainBy
     * @return list<string>
     */
    private function chargeCells(array $charge, ?AddonRow $addon, string $currency, array $billsAgain, array $billedAgainBy): array
    {
        $id = (int) $charge['id'];
        $state = (string) $charge['state'];
        if ($state === 'void') {
            $state .= sprintf(' (%s, %s)', (string) ($charge['void_reason'] ?? 'no reason'), (string) ($charge['voided_at'] ?? ''));
        }
        $invoice = $charge['invoice_id'] === null ? Html::e('none') : Html::link('invoices.php?action=edit&id=' . (int) $charge['invoice_id'], '#' . (int) $charge['invoice_id']);
        $billable = Html::e('none');
        if ($charge['billable_id'] !== null) {
            $billable = $addon === null
                ? Html::e('#' . (int) $charge['billable_id'])
                : Html::link('clientsbillableitems.php?userid=' . $addon->clientId . '&action=manage&id=' . (int) $charge['billable_id'], '#' . (int) $charge['billable_id']);
        }
        $again = $billsAgain[$id] ?? [];
        if ($charge['rebill_of'] !== null && $again === []) {
            $again[] = '#' . (int) $charge['rebill_of'];
        }

        return [
            Html::text('#' . $id),
            Html::text((string) $charge['kind']),
            Html::text((string) (int) $charge['delta_blocks']),
            Html::text($currency === '' ? (string) (int) $charge['amount_cents'] . ' cents' : AdminText::money((int) $charge['amount_cents'], $currency)),
            Html::text($state),
            Html::cell($invoice),
            Html::text($charge['invoice_item_id'] === null ? 'none' : '#' . (int) $charge['invoice_item_id']),
            Html::cell($billable),
            Html::text($again === [] ? '' : implode(', ', $again)),
            Html::text(implode(', ', $billedAgainBy[$id] ?? [])),
            Html::text(sprintf('%s%s', (string) $charge['created_at'], $charge['confirmed_at'] === null ? '' : ', confirmed ' . (string) $charge['confirmed_at'])),
        ];
    }

    private function pending(string $link, string $token): string
    {
        $action = self::url($link, ['tab' => self::TAB_PENDING]);
        $pending = array_values(array_filter($this->whmcs->relicalAddons(), static fn (AddonRow $a): bool => $a->status === 'Pending'));
        $this->readClients(array_map(static fn (AddonRow $a): int => $a->clientId, $pending));
        $rows = [];
        foreach ($pending as $addon) {
            $binding = $this->whmcs->binding($addon->id);
            $intent = $this->intents->get($addon->id);
            $buttons = [];
            if ($intent !== null && $intent->isOpen()) {
                $buttons[] = Html::form($action, $token, ['action' => self::ACTION_RETRY, 'addon' => (string) $addon->id, 'tab' => self::TAB_PENDING], self::RETRY);
            }
            if ($binding === null || !$binding->live()) {
                $buttons[] = Html::form(
                    $action,
                    $token,
                    ['action' => self::ACTION_SET_DOMAIN, 'addon' => (string) $addon->id, 'tab' => self::TAB_PENDING],
                    self::SET_DOMAIN,
                    Html::input('domain', 'domain.example', self::DOMAIN_LENGTH)
                );
            } else {
                $buttons[] = Html::form($action, $token, ['action' => self::ACTION_RAISE_RECOVERY, 'addon' => (string) $addon->id, 'tab' => self::TAB_PENDING], self::RAISE_RECOVERY);
            }
            $rows[] = ['cells' => [
                Html::cell(Html::link(self::addonUrl($addon), '#' . $addon->id)),
                Html::cell(Html::link('clientssummary.php?userid=' . $addon->clientId, $this->clientName($addon->clientId))),
                Html::text($binding === null ? 'none chosen yet' : sprintf('%s (%s)', $binding->domainName, $binding->state)),
                Html::text(Reconciler::pendingReasonOf($this->db, $addon->id, $binding)),
                Html::text($intent === null ? 'none' : $this->intentText($intent)),
                Html::cell(implode(' ', $buttons)),
            ], 'attributes' => ['data-addon' => (string) $addon->id]];
        }
        $html = '<h4>Pending add-ons</h4>'
            . '<p>An add-on stays Pending until a domain is chosen for it and its order invoice is paid, or while Plesk holds an archive of its domain until its recovery fee is paid. Set domain chooses the domain of a Pending add-on that has none; the cron then switches archiving on once its order invoice is paid. Raise recovery fee raises the fee for the archive Plesk holds of the add-on\'s domain; once it is paid, the cron creates the add-on, which resumes the archive.</p>'
            . Html::table(['Add-on', 'Client', 'Domain', 'Why it is Pending', 'State waiting for Plesk', ''], $rows, 'No Email Archiving add-on is Pending.');

        $waiting = [];
        foreach ($this->intents->unconfirmed() as $intent) {
            $addon = $this->whmcs->addon($intent->addonId);
            $binding = $this->whmcs->binding($intent->addonId);
            $waiting[] = ['cells' => [
                Html::cell($addon === null ? Html::e('#' . $intent->addonId . ' (deleted in WHMCS)') : Html::link(self::addonUrl($addon), '#' . $intent->addonId)),
                Html::text($addon === null ? 'deleted' : $addon->status),
                Html::text($binding->domainName ?? 'none'),
                Html::text($this->intentText($intent)),
                Html::cell(Html::form($action, $token, ['action' => self::ACTION_RETRY, 'addon' => (string) $intent->addonId, 'tab' => self::TAB_PENDING], self::RETRY)),
            ], 'attributes' => ['data-intent' => (string) $intent->addonId]];
        }

        return $html . '<h4>States waiting for Plesk</h4>'
            . '<p>WHMCS\'s status of each add-on is sent to Plesk by the cron, retried after 5, 15 and 60 minutes and then hourly. Retry now sends it at once.</p>'
            . Html::table(['Add-on', 'WHMCS status', 'Domain', 'State', ''], $waiting, 'Plesk has confirmed every state.');
    }

    private function serverList(string $link, string $token): string
    {
        $action = self::url($link, ['tab' => self::TAB_SERVERS]);
        $now = ($this->clock)();
        $pins = $this->settings->tlsPins();
        $rows = [];
        foreach ($this->whmcs->relicalServers() as $server) {
            $host = $server->hostname !== '' ? $server->hostname : $server->ipAddress;
            $check = $this->checks->last($server->id, $now);
            $checkText = 'not run from this page yet';
            if ($check !== null) {
                $checkText = sprintf(
                    '%s %s%s',
                    $check['success'] ? 'passed' : 'failed',
                    $this->time($check['at']),
                    $check['success'] ? '' : ': ' . $check['error']
                );
            }
            $lastRead = $this->db->table('mod_relical_readings')
                ->join('mod_relical_bindings', 'mod_relical_bindings.addon_id', '=', 'mod_relical_readings.addon_id')
                ->where('mod_relical_bindings.server_id', $server->id)
                ->where('mod_relical_readings.source', 'read')
                ->max('mod_relical_readings.read_at');
            $live = $this->db->table('mod_relical_bindings')
                ->where('server_id', $server->id)
                ->whereIn('state', BindingRow::LIVE_STATES)
                ->count();
            $rows[] = ['cells' => [
                Html::cell(Html::link('configservers.php?action=manage&id=' . $server->id, sprintf('#%d %s', $server->id, $server->name))),
                Html::text(sprintf('%s:%d%s', $host, $server->port ?? 8443, $server->disabled ? ' (disabled)' : '')),
                Html::text($check === null || $check['version'] === null ? 'not known yet' : $check['version']),
                Html::text($checkText),
                Html::text(is_string($lastRead) && $lastRead !== '' ? $lastRead : 'never'),
                Html::text((string) $live),
                Html::text(isset($pins[strtolower($host)]) ? 'SHA-256 ' . $pins[strtolower($host)] : 'none: the certificate is verified against its authority'),
                Html::cell(Html::form($action, $token, ['action' => self::ACTION_TEST, 'server' => (string) $server->id, 'tab' => self::TAB_SERVERS], self::TEST)),
            ], 'attributes' => ['data-server' => (string) $server->id]];
        }

        return '<p>Each WHMCS server record of type Relical for WHMCS. The certificate pins are set in the module\'s settings (certificate pins); the secret key is kept in the record\'s Password field.</p>'
            . Html::table(['Server record', 'Host', 'Relical for Plesk', 'Last Test Connection', 'Last usage read', 'Domains bound', 'Certificate pin', ''], $rows, 'No server record of type Relical for WHMCS exists yet.');
    }

    // ---- helpers ---------------------------------------------------------

    /** What the page says above every tab: a billing pause, and settings to correct. */
    private function banners(): string
    {
        $html = '';
        if ($this->settings->billingPaused()) {
            $html .= Html::notice('warning', 'Billing is paused (setting billing_paused): no storage is charged until it is switched off; what is owed is charged then.');
        }
        foreach ($this->settings->problems() as $problem) {
            $html .= Html::notice('warning', 'Settings: ' . $problem);
        }

        return $html;
    }

    /**
     * The groups of the open differences of each addon.
     *
     * @return array<int, array<int, true>>
     */
    private function openGroupsByAddon(): array
    {
        $out = [];
        foreach ($this->db->table('mod_relical_differences')->whereNull('resolved_at')->whereNotNull('addon_id')->get(['group', 'addon_id']) as $row) {
            $r = (array) $row;
            $out[(int) $r['addon_id']][(int) $r['group']] = true;
        }

        return $out;
    }

    /** The archiving addon $addonId, or null when it is none of this module's. */
    private function archivingAddon(int $addonId): ?AddonRow
    {
        $addon = $this->whmcs->addon($addonId);
        if ($addon === null) {
            return null;
        }
        $product = $this->whmcs->addonProduct($addon->addonProductId);

        return $product !== null && $product->module === Settings::ADDON_MODULE ? $addon : null;
    }

    /** The server of an addon: its own record, else the one its service's live bindings use, else the record of its service's host. */
    private function serverOf(AddonRow $addon, ServiceRow $service): ResolvedServer
    {
        try {
            return $this->servers->forAddon($addon->id);
        } catch (ServerResolutionException) {
            foreach ($this->whmcs->bindingsForService($service->id) as $binding) {
                if ($binding->live() && $binding->clientId === $service->clientId) {
                    return $this->servers->forServer($binding->serverId);
                }
            }

            return $this->servers->forService($service);
        }
    }

    private function intentText(IntentRow $intent): string
    {
        $text = sprintf('%s (%s), recorded %s', $intent->desired, $intent->reason, $this->time($intent->createdAt));
        if (!$intent->isOpen()) {
            return $text . ', confirmed ' . ($intent->confirmedAt === null ? '' : $this->time($intent->confirmedAt));
        }
        $text .= sprintf(', %d attempt%s', $intent->attempts, $intent->attempts === 1 ? '' : 's');
        if ($intent->nextAt !== null) {
            $text .= ', next ' . $this->time($intent->nextAt);
        }
        if ($intent->lastError !== null && $intent->lastError !== '') {
            $text .= ', last error: ' . $intent->lastError;
        }

        return $text;
    }

    /** @param list<int> $ids */
    private function readClients(array $ids): void
    {
        $missing = array_values(array_unique(array_filter($ids, fn (int $id): bool => !isset($this->clients[$id]))));
        foreach (array_chunk($missing, 500) as $chunk) {
            foreach ($this->db->table('tblclients')->whereIn('id', $chunk)->get(['id', 'firstname', 'lastname', 'companyname']) as $row) {
                $r = (array) $row;
                $name = trim(trim((string) $r['firstname']) . ' ' . trim((string) $r['lastname']));
                $company = trim((string) $r['companyname']);
                if ($company !== '') {
                    $name = $name === '' ? $company : $name . ' (' . $company . ')';
                }
                $this->clients[(int) $r['id']] = $name === '' ? 'Client #' . (int) $r['id'] : $name;
            }
        }
    }

    private function clientName(int $clientId): string
    {
        return $this->clients[$clientId] ?? 'Client #' . $clientId;
    }

    private function time(\DateTimeImmutable $at): string
    {
        return $at->setTimezone($this->zone)->format('Y-m-d H:i');
    }

    private function log(string $message): void
    {
        try {
            ($this->activity)($message);
        } catch (\Throwable) {
            // The activity log is a record, never a reason to fail the page.
        }
    }

    /** The addon's page in WHMCS's admin area. */
    private static function addonUrl(AddonRow $addon): string
    {
        return 'clientsservices.php?userid=' . $addon->clientId . '&id=' . $addon->serviceId . '&aid=' . $addon->id;
    }

    /** @param array<string, string> $values */
    private static function url(string $link, array $values): string
    {
        return $link . (str_contains($link, '?') ? '&' : '?') . http_build_query($values);
    }

    private static function choice(mixed $tab): ?string
    {
        return is_string($tab) && array_key_exists($tab, self::TABS) ? $tab : null;
    }

    /** "3. Storage not yet collected"; a group the module does not know is named by its number. */
    private static function groupTitle(int $group): string
    {
        return in_array($group, Difference::GROUPS, true) ? sprintf('%d. %s', $group, AdminText::title($group)) : sprintf('Group %d', $group);
    }

    private static function sentence(string $text): string
    {
        $text = trim($text);

        return $text === '' || str_ends_with($text, '.') ? $text : $text . '.';
    }

    private static function id(mixed $value): ?int
    {
        if (is_int($value)) {
            return $value > 0 ? $value : null;
        }
        if (is_string($value) && preg_match('/^[1-9][0-9]{0,9}$/D', $value) === 1 && (int) $value <= 4_294_967_295) {
            return (int) $value;
        }

        return null;
    }
}
