<?php

declare(strict_types=1);

use Noiz\Relical\AdminSubscriptionPanel;
use Noiz\Relical\ArchiveAccess;
use Noiz\Relical\ArchiveFlow;
use Noiz\Relical\ArchiveJob;
use Noiz\Relical\ArchiveRequest;
use Noiz\Relical\Command;
use Noiz\Relical\Coverage;
use Noiz\Relical\CustomerArchiveView;
use Noiz\Relical\DomainSettings;
use Noiz\Relical\EffectiveSettings;
use Noiz\Relical\JobStartLog;
use Noiz\Relical\PleskDomains;
use Noiz\Relical\RestoreRecord;
use Noiz\Relical\RestoreRequest;
use Noiz\Relical\RootScripts;
use Noiz\Relical\Settings;
use Noiz\Relical\SubscriptionSettings;

/**
 * The customer's email archive screens (design 8.3), opened from the
 * "Email archive" button on a subscription: the overview of every archived
 * domain, the settings the client may change, and a restore of archived
 * mail into a new folder of a live mailbox of the subscription.
 *
 * Every request is bound to the viewer's own subscription before anything
 * else happens (ArchiveAccess, from the `dom_id` or `site_id` the button
 * passes): a domain the viewer cannot access, or a viewer without the
 * permission, is refused with "Permission denied". init() runs no root
 * script; every action starts with its gate (ArchiveFlow). The
 * subscription comes from the domain, never from the form; which of its
 * domains are archived comes from the core (archive-read.php `domains`),
 * and every value a form sends back is checked against what the core
 * listed (ArchiveRequest).
 *
 * Like the restore screens, the controller never runs relical or restic
 * itself: it reads through archive-read.php, restore-read.php and
 * subscription-settings.php, writes the client's settings through
 * subscription-settings.php (which checks them again as root), starts a
 * restore detached through restore-run.php and the removal dry run as an
 * archive job (archive-job.php). No JavaScript of its own.
 */
class ArchiveController extends pm_Controller_Action
{
    /** How long the screens wait for a root script. */
    private const SCRIPT_TIMEOUT = 60.0;

    /** Seconds between reloads of a status page while a restore or job runs. */
    private const REFRESH_SECONDS = 5;

    private ArchiveAccess $access;
    private int $domainId = 0;

    public function init()
    {
        parent::init();

        require_once __DIR__ . '/../library/autoload.php';

        $params = $this->getRequest()->getParams();
        $this->domainId = PleskDomains::domainId($params);
        $this->access = PleskDomains::archiveAccess($params);
        if (!$this->access->allowed()) {
            throw new pm_Exception('Permission denied');
        }

        $this->view->pageTitle = 'Email archive of ' . $this->access->subscription();
        $this->view->subscription = $this->access->subscription();
        $this->view->indexUrl = $this->url('index');
        $this->view->settingsUrl = $this->access->maySettings() ? $this->url('settings') : '';
        $this->view->restoreUrl = $this->url('restore');
    }

    /** The archived domains, their facts and mailboxes. */
    public function indexAction()
    {
        if (!$this->gate('index')) {
            return;
        }
        $domains = $this->archivedDomainsNow();
        $this->view->error = $domains['error'];
        $statuses = $this->statuses($domains['domains']);
        $this->view->overview = CustomerArchiveView::overview($domains['domains'], $statuses, $this->graceAge($statuses));
    }

    /**
     * GET: the settings the client may change. POST: saves them through
     * subscription-settings.php (set-client, set-client-domain). While an
     * archive of the subscription is frozen (plan 5.9 item 8), for
     * customers and administrators alike: one sentence, no form, nothing
     * saved; the root script refuses the writes too.
     */
    public function settingsAction()
    {
        if (!$this->gate('settings')) {
            return;
        }
        $this->view->pageTitle = 'Email archive settings of ' . $this->access->subscription();
        $this->view->form = null;
        $this->view->page = null;
        $this->view->frozen = false;
        $this->view->removalUrl = '';
        $domains = $this->archivedDomains();
        if ($domains['error'] !== '') {
            $this->view->error = $domains['error'];
            return;
        }
        $page = $this->settingsPage();
        if ($page === null) {
            return;
        }
        if (ArchiveFlow::settingsFrozen($page['doc'], $domains['domains'])) {
            $this->view->frozen = true;
            return;
        }
        $form = $this->settingsForm($page);
        $request = $this->getRequest();
        if ($request->isPost() && $form !== null && $form->isValid($request->getPost())) {
            if ($this->saveSettings($page, $form)) {
                $this->_helper->json(['redirect' => $this->url('settings')]);
                return;
            }
        }
        $this->view->page = $page['view'];
        $this->view->form = $form;
        $this->view->removalUrl = $page['view']['mode']['value'] === 'copy-delete' ? $this->url('removal') : '';
    }

    /**
     * The removal dry run of one domain (an archive job): GET asks which
     * domain, POST starts it, GET `?job=<id>` shows how it is getting on.
     * It reads only; nothing is removed.
     */
    public function removalAction()
    {
        if (!$this->gate('removal')) {
            return;
        }
        $this->view->pageTitle = 'What would be removed: ' . $this->access->subscription();
        $request = $this->getRequest();
        $job = (string) $request->getParam('job');
        if ($job !== '' && !$request->isPost()) {
            $this->removalStatus($job);
            return;
        }
        $this->view->status = null;
        $this->view->form = null;
        $domains = $this->archivedDomains();
        $this->view->error = $domains['error'];
        $restorable = ArchiveFlow::restorable($domains['domains']);
        if ($restorable === []) {
            return;
        }
        $form = new pm_Form_Simple();
        $form->setAction($this->url('removal'));
        $form->addElement('select', 'domain', [
            'label' => 'Domain',
            'multiOptions' => array_combine($restorable, $restorable),
            'required' => true,
        ]);
        $form->addControlButtons(['sendTitle' => 'Show what would be removed', 'cancelLink' => $this->url('settings')]);
        if ($request->isPost() && $form->isValid($request->getPost())) {
            $domain = (string) $form->getValue('domain');
            try {
                ArchiveRequest::restorableDomain($domains['domains'], $domain);
                $actor = Command::actor((string) pm_Session::getClient()->getLogin());
            } catch (InvalidArgumentException $e) {
                $form->getElement('domain')->addError($e->getMessage());
                $this->view->form = $form;
                return;
            }
            $id = ArchiveJob::newId(time(), random_bytes(3));
            $args = [$id, 'removal-dry-run', $this->subscription(), $actor, '--domain', $domain];
            $error = ArchiveJob::startError(RootScripts::run('archive-job.php', array_merge([ArchiveJob::CHECK_FLAG], $args), self::SCRIPT_TIMEOUT), $this->access->isAdmin());
            if ($error === null && !RootScripts::startJobInBackground($args, JobStartLog::fromPlesk())) {
                $error = ArchiveJob::CANNOT_START;
            }
            if ($error !== null) {
                $this->_status->addMessage('error', $error);
                $this->_helper->json(['redirect' => $this->url('settings')]);
                return;
            }
            $this->_helper->json(['redirect' => $this->url('removal', ['job' => $id])]);
            return;
        }
        $this->view->form = $form;
    }

    /**
     * GET: the archived mailboxes to restore from; with `?domain=D&mbx=N`,
     * the restore form for that mailbox. POST: starts the restore.
     */
    public function restoreAction()
    {
        if (!$this->gate('restore')) {
            return;
        }
        $this->view->pageTitle = 'Restore archived mail: ' . $this->access->subscription();
        $request = $this->getRequest();
        $this->view->form = null;
        $this->view->choices = [];
        $domains = $this->archivedDomainsNow();
        $this->view->error = $domains['error'];
        if ($domains['error'] !== '') {
            return;
        }
        $domain = (string) $request->getParam('domain');
        $mbx = (string) $request->getParam('mbx');
        if ($domain === '' || $mbx === '') {
            $statuses = $this->statuses($domains['domains']);
            $this->view->choices = $this->mailboxChoices(CustomerArchiveView::overview($domains['domains'], $statuses, 0));
            return;
        }
        try {
            // The core's own state counts over the usage document's.
            $status = ArchiveRequest::restoreStatus($domains['domains'], $domain, $mbx, fn (string $name): array => $this->status($name));
            $points = $this->read('archive-read.php', ['points', $this->subscription(), $domain, Command::mailboxNumber($mbx)]);
            $mailboxes = RestoreRequest::mailboxes($this->read('restore-read.php', ['mailboxes', $this->subscription()]));
        } catch (InvalidArgumentException $e) {
            $this->_status->addMessage('error', $e->getMessage());
            $this->redirectTo($this->url('restore'));
            return;
        } catch (RuntimeException $e) {
            $this->view->error = $this->safeError($e->getMessage());
            return;
        }
        if ($mailboxes === []) {
            $this->view->error = 'This subscription has no mailbox to restore into.';
            return;
        }

        $form = $this->restoreForm($domain, $mbx, $status, $points, $mailboxes);
        if ($request->isPost() && $form->isValid($request->getPost())) {
            $id = RestoreRequest::newId(time(), random_bytes(12));
            try {
                $args = ArchiveRequest::restore($this->subscription(), $form->getValues(), $domains['domains'], $status, $points, $mailboxes, $this->access->isAdmin(), $id);
            } catch (InvalidArgumentException $e) {
                ($form->getElement(self::fieldOf($e->getMessage())) ?? $form->getElement('what'))->addError($e->getMessage());
                $args = null;
            }
            if ($args !== null) {
                $this->start($id, $args);
                return;
            }
        }
        $this->view->domain = $domain;
        $this->view->mailbox = ArchiveRequest::mailboxOptions($status)[$mbx];
        $this->view->form = $form;
    }

    /** GET `?id=ID`: how a restore from the archive is getting on; reloads itself until it has finished. */
    public function statusAction()
    {
        if (!$this->gate('status')) {
            return;
        }
        $this->view->pageTitle = 'Restore archived mail: ' . $this->access->subscription();
        $id = (string) $this->getRequest()->getParam('id');
        $record = null;
        $this->view->readError = '';
        try {
            Command::restoreId($id);
            $result = RootScripts::run('restore-result.php', [$id], self::SCRIPT_TIMEOUT);
            if ($result['code'] === 0 && ($result['data']['found'] ?? false) === true && is_array($result['data']['record'] ?? null)) {
                // Only a restore from the archive is shown here.
                $record = ($result['data']['record']['unit'] ?? null) === RestoreRecord::ARCHIVE_UNIT ? $result['data']['record'] : ['subscription' => null];
            } elseif ($result['code'] !== 0) {
                $this->view->readError = $this->safeError(RootScripts::error($result));
            }
        } catch (InvalidArgumentException $e) {
            $id = '';
        }
        $view = RestoreRecord::view($record, $this->subscription(), RestoreRequest::startedAt($id), time(), $this->access->isAdmin());
        if ($this->view->readError !== '') {
            $view['refresh'] = true;
        }
        $this->view->id = $id;
        $this->view->restore = $view;
        $this->view->refreshUrl = $id !== '' ? $this->url('status', ['id' => $id]) : '';
        $this->view->refreshSeconds = self::REFRESH_SECONDS;
    }

    // ----- helpers -----

    /** ArchiveFlow's decision for this action, before anything else runs. */
    private function gate(string $action): bool
    {
        if (ArchiveFlow::gate($this->access, $action) !== ArchiveFlow::PROCEED) {
            throw new pm_Exception('Permission denied');
        }

        return true;
    }

    private function subscription(): string
    {
        return (string) $this->access->subscription();
    }

    /** @return array{domains: list<array{id: string, name: string, guid: string, archive: ?string, state: string}>, error: string} */
    private function archivedDomains(): array
    {
        try {
            $data = $this->read('archive-read.php', ['domains', (string) $this->access->subscriptionId(), $this->subscription()]);

            return ['domains' => ArchiveFlow::domains($data, (string) $this->access->subscriptionId(), $this->subscription()), 'error' => ''];
        } catch (RuntimeException $e) {
            return ['domains' => [], 'error' => $this->safeError($e->getMessage())];
        }
    }

    /**
     * archivedDomains() with the administrator's freeze applied at once
     * (ArchiveFlow::withAdminFreeze()), for the overview and the restore
     * page: the core's recorded state follows only at the next archive
     * run. Settings that cannot be read show as an error, never as open.
     *
     * @return array{domains: list<array{id: string, name: string, guid: string, archive: ?string, state: string}>, error: string}
     */
    private function archivedDomainsNow(): array
    {
        $domains = $this->archivedDomains();
        if ($domains['error'] !== '' || $domains['domains'] === []) {
            return $domains;
        }
        try {
            $doc = $this->settingsDoc();
        } catch (RuntimeException $e) {
            return ['domains' => [], 'error' => $this->safeError($e->getMessage())];
        }

        return ['domains' => ArchiveFlow::withAdminFreeze($domains['domains'], $doc), 'error' => ''];
    }

    /**
     * archive-status of each archived domain that is active (a frozen one
     * shows one sentence and is not read).
     *
     * @param list<array{name: string, state: string}> $domains
     * @return array<string, array{data: ?array<mixed>, error: string}>
     */
    private function statuses(array $domains): array
    {
        $out = [];
        foreach ($domains as $domain) {
            if ($domain['state'] !== 'active') {
                continue;
            }
            try {
                $out[$domain['name']] = ['data' => $this->status($domain['name']), 'error' => ''];
            } catch (RuntimeException $e) {
                $out[$domain['name']] = ['data' => null, 'error' => $this->safeError($e->getMessage())];
            }
        }

        return $out;
    }

    /** @return array<mixed> archive-status of one domain of the subscription */
    private function status(string $domain): array
    {
        return $this->read('archive-read.php', ['status', $this->subscription(), Command::domain($domain)]);
    }

    /**
     * One read through a root script: its JSON, or a RuntimeException with
     * what the viewer may read (the server's words for an administrator).
     *
     * @param list<string> $args
     * @return array<mixed>
     */
    private function read(string $script, array $args): array
    {
        $result = RootScripts::run($script, $args, self::SCRIPT_TIMEOUT);
        if ($result['code'] !== 0 || !is_array($result['data'])) {
            throw new RuntimeException($this->safeError(RootScripts::error($result)));
        }

        return $result['data'];
    }

    /** The server's words for an administrator; a plain sentence for a customer (CustomerArchiveView::safeError()). */
    private function safeError(string $message): string
    {
        return CustomerArchiveView::safeError($message, $this->access->isAdmin());
    }

    /**
     * The age in force, for the grace notices (read only when a domain has
     * a removal waiting).
     *
     * @param array<string, array{data: ?array<mixed>, error: string}> $statuses
     */
    private function graceAge(array $statuses): int
    {
        foreach ($statuses as $status) {
            if (is_array($status['data']['grace'] ?? null)) {
                try {
                    $doc = $this->settingsDoc();
                } catch (RuntimeException $e) {
                    return Settings::fromPlesk()->archiveDefaults()['age_days'];
                }

                return EffectiveSettings::fromSettings(Settings::fromPlesk())->subscription($doc)['age_days']['value'];
            }
        }

        return 0;
    }

    /**
     * The subscription's settings file as root reads it, decoded again as
     * strictly here.
     *
     * @return array<string, mixed>
     * @throws RuntimeException when it cannot be read
     */
    private function settingsDoc(): array
    {
        $id = (string) $this->access->subscriptionId();
        $data = $this->read('subscription-settings.php', ['get', $id]);
        if (!is_bool($data['exists'] ?? null) || !is_array($data['settings'] ?? null)) {
            throw new RuntimeException($this->safeError('the settings could not be read'));
        }
        try {
            return $data['exists']
                ? SubscriptionSettings::decode((string) json_encode($data['settings'], JSON_UNESCAPED_SLASHES), $id)
                : SubscriptionSettings::blank($id);
        } catch (InvalidArgumentException $e) {
            throw new RuntimeException($this->safeError($e->getMessage()));
        }
    }

    /**
     * Everything the settings page shows, read now. Null after an error on
     * the page.
     *
     * @return ?array{doc: array<string, mixed>, view: array<string, mixed>, limits: array<string, mixed>, effective: EffectiveSettings, copies: bool}
     */
    private function settingsPage(): ?array
    {
        $id = (string) $this->access->subscriptionId();
        try {
            $doc = $this->settingsDoc();
        } catch (RuntimeException $e) {
            $this->view->error = $this->safeError($e->getMessage());
            return null;
        }
        $settings = Settings::fromPlesk();
        $effective = EffectiveSettings::fromSettings($settings);
        $limits = $settings->clientLimits();
        $webspace = PleskDomains::webspaceOf((int) $id);
        $copies = $webspace !== null && $webspace['hosting']
            && in_array(Coverage::FEATURE_FILES, Coverage::features($settings->scope(), $webspace['plan_items']), true);
        $rows = [];
        if ($effective->clientMay('domain_off', $doc['admin']['locks'])) {
            try {
                $facts = AdminSubscriptionPanel::fromPlesk()->read($id);
            } catch (RuntimeException $e) {
                $facts = null;
            }
            if ($facts !== null) {
                $records = [];
                foreach ($facts['domains'] as $domain) {
                    if ($domain['mail']) {
                        $records[$domain['guid']] = $this->domainRecord($domain['guid']);
                    }
                }
                $rows = CustomerArchiveView::domainRows($facts, $records, $doc, $effective);
            }
        }
        $this->view->error = '';

        return [
            'doc' => $doc,
            'view' => CustomerArchiveView::settings($doc, $effective, $limits, $copies, $settings->archiveHoldDays(), $rows),
            'limits' => $limits,
            'effective' => $effective,
            'copies' => $copies,
        ];
    }

    /** @return array{record: ?array<string, mixed>, error: string} */
    private function domainRecord(string $guid): array
    {
        try {
            $data = $this->read('subscription-settings.php', ['get-domain', $guid]);
            if (!is_bool($data['exists'] ?? null) || !is_array($data['record'] ?? null)) {
                return ['record' => null, 'error' => 'not read'];
            }

            return ['record' => $data['exists'] ? DomainSettings::decode((string) json_encode($data['record'], JSON_UNESCAPED_SLASHES), $guid) : DomainSettings::blank($guid), 'error' => ''];
        } catch (RuntimeException | InvalidArgumentException $e) {
            return ['record' => null, 'error' => $this->safeError($e->getMessage())];
        }
    }

    /** The settings form: only the choices the client may make; null when there are none. */
    private function settingsForm(array $page): ?pm_Form_Simple
    {
        $v = $page['view'];
        $form = new pm_Form_Simple();
        $form->setAction($this->url('settings'));
        $form->addElement('hidden', 'rev', ['value' => (string) $v['rev']]);
        $any = false;
        if ($v['interval']['allowed']) {
            $any = true;
            $form->addElement('select', 'interval_hours', [
                'label' => 'How often mail is archived',
                'multiOptions' => $v['interval']['options'],
                'value' => $v['interval']['value'],
                'required' => true,
            ]);
        }
        if ($v['mode']['allowed']) {
            $any = true;
            $form->addElement('radio', 'mode', [
                'label' => 'Mail in the mailboxes',
                'multiOptions' => [
                    'copy' => 'Keep a copy and leave the mail in the mailboxes',
                    'copy-delete' => 'Keep a copy and remove mail older than the age below from the mailboxes',
                ],
                'value' => $v['mode']['value'],
                'required' => true,
            ]);
            $form->addElement('checkbox', 'single_copy_ack', [
                'label' => 'I understand that mail removed from the mailboxes is then kept only in the archive.',
                'value' => $v['mode']['ack'] && $v['mode']['value'] === 'copy-delete' ? '1' : '0',
            ]);
        }
        if ($v['mode']['age_allowed']) {
            $any = true;
            $form->addElement('text', 'age_days', [
                'label' => 'Remove mail older than (days)',
                'value' => $v['mode']['age'],
                'description' => sprintf('%d to %d days (10 years). Only with "remove mail older than the age below".', $v['mode']['age_min'], $v['mode']['age_max']),
            ]);
        }
        if ($v['copies']['allowed']) {
            $any = true;
            $form->addElement('text', 'backup_last', [
                'label' => 'Backup copies to keep',
                'value' => $v['copies']['value'],
                'description' => sprintf('1 to %d. Leave it empty for your provider\'s choice.', $v['copies']['max']),
            ]);
        }
        foreach ($v['domains'] as $n => $row) {
            if (!$row['editable']) {
                continue;
            }
            $any = true;
            $form->addElement('hidden', 'guid_' . $n, ['value' => $row['guid']]);
            $form->addElement('hidden', 'rev_' . $n, ['value' => (string) $row['rev']]);
            $form->addElement('checkbox', 'off_' . $n, [
                'label' => 'Switch archiving off for ' . $row['name'],
                'value' => $row['off'] ? '1' : '0',
            ]);
        }
        if (!$any) {
            return null;
        }
        $form->addControlButtons(['sendTitle' => 'Save', 'cancelLink' => $this->url('index')]);

        return $form;
    }

    /**
     * Writes the client's choices (POST only).
     *
     * @return bool false when a value was refused (the form then carries the errors)
     */
    private function saveSettings(array $page, pm_Form_Simple $form): bool
    {
        $values = $form->getValues();
        $out = ArchiveRequest::clientSettings($page['doc'], $values, $page['effective'], $page['limits'], $page['copies']);
        if ($out['errors'] !== []) {
            foreach ($out['errors'] as $field => $message) {
                if ($form->getElement($field) !== null) {
                    $form->getElement($field)->addError($message);
                }
            }
            return false;
        }
        try {
            $actor = Command::actor((string) pm_Session::getClient()->getLogin());
            // The page's own revisions, so a change made meanwhile is never overwritten.
            $rev = (string) ($values['rev'] ?? '');
            $payload = $out['payload'];
            $payload['rev'] = ctype_digit($rev) ? (int) $rev : -1;
            $rows = [];
            foreach ($page['view']['domains'] as $n => $row) {
                if ($row['editable'] && ($values['guid_' . $n] ?? null) === $row['guid'] && ctype_digit((string) ($values['rev_' . $n] ?? ''))) {
                    $row['rev'] = (int) $values['rev_' . $n];
                } elseif ($row['editable']) {
                    $row['editable'] = false;
                }
                $rows[$n] = $row;
            }
            $changes = ArchiveRequest::domainChanges($rows, $values);
        } catch (InvalidArgumentException $e) {
            $this->_status->addMessage('error', 'The settings were not saved: ' . $e->getMessage());
            return true;
        }
        $saved = false;
        $stored = $page['doc']['client'];
        $sent = $payload['client'];
        $sent['single_copy_ack'] = $sent['single_copy_ack'] ? 'ticked' : null;
        $stored['single_copy_ack'] = $stored['single_copy_ack'] !== null ? 'ticked' : null;
        if ($sent !== $stored) {
            $result = RootScripts::run('subscription-settings.php', ['set-client', (string) $this->access->subscriptionId(), $actor, (string) json_encode($payload, JSON_UNESCAPED_SLASHES)], self::SCRIPT_TIMEOUT);
            if ($result['code'] !== 0) {
                $this->_status->addMessage('error', 'The settings were not saved: ' . $this->settingsError(RootScripts::error($result)));
                return true;
            }
            $saved = true;
        }
        foreach ($changes as $change) {
            $result = RootScripts::run('subscription-settings.php', ['set-client-domain', $change['guid'], $actor, $change['payload']], self::SCRIPT_TIMEOUT);
            if ($result['code'] !== 0) {
                $this->_status->addMessage('error', sprintf('Archiving of %s was not changed: %s', $change['name'], $this->settingsError(RootScripts::error($result))));
                continue;
            }
            $saved = true;
        }
        $this->_status->addMessage('info', $saved ? 'The settings are saved. ' . CustomerArchiveView::TAKES_EFFECT : 'Nothing was changed.');

        return true;
    }

    /**
     * What a customer reads when subscription-settings.php refused a
     * change: its plain refusals (they name only the choice and the
     * limits), else a plain sentence.
     */
    private function settingsError(string $message): string
    {
        if ($this->access->isAdmin()) {
            return $message;
        }
        if (str_starts_with($message, 'refused: ')) {
            $why = substr($message, strlen('refused: '));
            if (preg_match('/^(?:the email archive is not available|these settings were changed since the page was opened|whether mail|the age|how often|the number of backup|mail can be|you can keep|removing mail|switching archiving off|the archiving switches)/', $why) === 1) {
                return ucfirst($why) . '.';
            }
        }

        return 'The server could not save them just now. Try again later; if it keeps happening, contact your hosting provider.';
    }

    /** The removal dry run's status page. */
    private function removalStatus(string $job): void
    {
        $answer = null;
        $this->view->readError = '';
        try {
            Command::taskId($job);
            $result = RootScripts::run('archive-job.php', [ArchiveJob::RESULT_FLAG, $job], self::SCRIPT_TIMEOUT);
            if ($result['code'] === 0 && is_array($result['data'])) {
                $answer = $result['data'];
            } else {
                $this->view->readError = $this->safeError(RootScripts::error($result));
            }
            $startLog = JobStartLog::fromPlesk()->read($job);
        } catch (InvalidArgumentException $e) {
            $job = '';
            $startLog = '';
        }
        $view = ArchiveJob::view($answer, $this->subscription(), $job, time(), $startLog, $this->access->isAdmin());
        if ($view['state'] !== 'missing' && $view['kind'] !== 'removal-dry-run') {
            $view = ArchiveJob::view(null, $this->subscription(), '', time(), '', false);
        }
        if ($this->view->readError !== '' && $job !== '') {
            $view['refresh'] = true;
        }
        $this->view->job = $job;
        $this->view->status = $view;
        $this->view->summary = CustomerArchiveView::removalSummary($view['state'] === 'done' ? $view['result'] : null);
        $this->view->form = null;
        $this->view->error = '';
        $this->view->refreshUrl = $job !== '' ? $this->url('removal', ['job' => $job]) : '';
        $this->view->refreshSeconds = self::REFRESH_SECONDS;
    }

    /**
     * The restore form of one archived mailbox.
     *
     * @param array<mixed> $status
     * @param array<mixed> $points
     * @param array<string, array{domain: string, mailbox: string}> $mailboxes
     */
    private function restoreForm(string $domain, string $mbx, array $status, array $points, array $mailboxes): pm_Form_Simple
    {
        $form = new pm_Form_Simple();
        $form->setAction($this->url('restore', ['domain' => $domain, 'mbx' => $mbx]));
        $form->addElement('hidden', 'domain', ['value' => $domain]);
        $form->addElement('hidden', 'mbx', ['value' => $mbx]);
        $what = [ArchiveRequest::WHAT_ALL => 'Everything archived'];
        $folders = ArchiveRequest::folderOptions($points);
        $runs = ArchiveRequest::runOptions($points);
        if ($folders !== []) {
            $what[ArchiveRequest::WHAT_FOLDER] = 'One folder';
        }
        if ($runs !== []) {
            $what[ArchiveRequest::WHAT_RUN] = 'The mailbox as it was on';
        }
        $form->addElement('radio', 'what', [
            'label' => 'What to restore',
            'multiOptions' => $what,
            'value' => ArchiveRequest::WHAT_ALL,
            'required' => true,
        ]);
        if ($folders !== []) {
            $form->addElement('select', 'folder', ['label' => 'Folder', 'multiOptions' => $folders]);
        }
        if ($runs !== []) {
            $form->addElement('select', 'run', ['label' => 'As it was on', 'multiOptions' => $runs]);
        }
        $form->addElement('text', 'since', ['label' => 'Only mail received from', 'description' => 'Optional, YYYY-MM-DD.']);
        $form->addElement('text', 'before', ['label' => 'Only mail received before', 'description' => 'Optional, YYYY-MM-DD.']);
        $form->addElement('select', 'into', [
            'label' => 'Restore into',
            'multiOptions' => array_combine(array_keys($mailboxes), array_keys($mailboxes)),
            'value' => ArchiveRequest::defaultInto($status, $mbx, $mailboxes),
            'required' => true,
            'description' => 'The messages go into a new folder of this mailbox. Nothing in the mailbox is changed.',
        ]);
        if ($this->access->isAdmin()) {
            $form->addElement('checkbox', 'ignore_quota', ['label' => 'Ignore the mailbox\'s quota', 'value' => '0']);
        }
        $form->addControlButtons(['sendTitle' => 'Restore', 'cancelLink' => $this->url('restore')]);

        return $form;
    }

    /** Which field of the restore form a refusal of ArchiveRequest::restore() belongs to. */
    private static function fieldOf(string $message): string
    {
        return match (true) {
            str_contains($message, 'folder') => 'folder',
            str_contains($message, 'dates in the list') => 'run',
            str_contains($message, 'date') => 'since',
            str_contains($message, 'restore into') => 'into',
            default => 'what',
        };
    }

    /**
     * The archived mailboxes of each restorable domain, with the link to
     * their restore form.
     *
     * @param array{domains: list<array<string, mixed>>} $overview
     * @return list<array{domain: string, available: bool, message: string, mailboxes: list<array{address: string, live: string, url: string}>}>
     */
    private function mailboxChoices(array $overview): array
    {
        $out = [];
        foreach ($overview['domains'] as $row) {
            $boxes = [];
            foreach ($row['restore'] ? $row['mailboxes'] : [] as $box) {
                $boxes[] = ['address' => $box['address'], 'live' => $box['live'], 'url' => $this->url('restore', ['domain' => $row['name'], 'mbx' => $box['mbx']])];
            }
            $out[] = ['domain' => $row['name'], 'available' => $row['restore'], 'message' => $row['message'], 'mailboxes' => $boxes];
        }

        return $out;
    }

    /**
     * Starts a restore detached and goes to its status page; refuses while
     * another restore of the subscription runs, and after the day's three
     * restores from the archive (restore-run.php counts them again as root).
     *
     * @param list<string> $args from ArchiveRequest::restore()
     */
    private function start(string $id, array $args): void
    {
        $admin = $this->access->isAdmin();
        $state = RootScripts::run('restore-running.php', [$this->subscription()], self::SCRIPT_TIMEOUT);
        $refusal = RestoreRecord::startRefusal($state['code'] === 0 ? $state['data'] : null, RestoreRecord::ARCHIVE_UNIT, $admin);
        if ($refusal !== null) {
            $this->_status->addMessage('warning', $refusal);
            $this->_helper->json(['redirect' => $this->url('restore')]);
            return;
        }
        $marker = $admin ? [Command::ADMIN_FLAG] : [];
        $check = RootScripts::run('restore-run.php', array_merge([Command::CHECK_FLAG, $id], $marker, $args), self::SCRIPT_TIMEOUT);
        $error = RestoreRecord::startError($check, $admin);
        if ($error === null && !RootScripts::startScriptInBackground('restore-run.php', array_merge([$id], $marker, $args))) {
            $error = RestoreRecord::CANNOT_START;
        }
        if ($error !== null) {
            $this->_status->addMessage('error', $error);
            $this->_helper->json(['redirect' => $this->url('restore')]);
            return;
        }
        $this->_helper->json(['redirect' => $this->url('status', ['id' => $id])]);
    }

    /**
     * A URL of this controller for the viewer's domain.
     *
     * @param array<string, string> $query
     */
    private function url(string $action, array $query = []): string
    {
        return pm_Context::getActionUrl('archive', $action) . '?' . http_build_query(['dom_id' => $this->domainId] + $query, '', '&', PHP_QUERY_RFC3986);
    }

    private function redirectTo(string $url): void
    {
        if ($this->getRequest()->isPost()) {
            $this->_helper->json(['redirect' => $url]);
            return;
        }
        $this->_helper->viewRenderer->setNoRender(true);
        $this->_redirect($url, ['prependBase' => false]);
    }
}
