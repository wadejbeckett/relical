<?php

declare(strict_types=1);

use Noiz\Relical\AdminSubscriptionPanel;
use Noiz\Relical\AdminSubscriptionView;
use Noiz\Relical\ArchiveJob;
use Noiz\Relical\ArchiveRequest;
use Noiz\Relical\ArchivesView;
use Noiz\Relical\BackupJobsView;
use Noiz\Relical\Cleanup;
use Noiz\Relical\Command;
use Noiz\Relical\CoreRules;
use Noiz\Relical\Coverage;
use Noiz\Relical\Destination;
use Noiz\Relical\DestinationRecord;
use Noiz\Relical\DestinationsView;
use Noiz\Relical\DomainSettings;
use Noiz\Relical\EffectiveSettings;
use Noiz\Relical\EscrowUpload;
use Noiz\Relical\HostKey;
use Noiz\Relical\JobMembersView;
use Noiz\Relical\JobStartLog;
use Noiz\Relical\Overview;
use Noiz\Relical\Paths;
use Noiz\Relical\PleskDomains;
use Noiz\Relical\Report;
use Noiz\Relical\RestoreRequest;
use Noiz\Relical\RootScripts;
use Noiz\Relical\RunAllJobs;
use Noiz\Relical\Settings;
use Noiz\Relical\Status;
use Noiz\Relical\SubscriptionSettings;
use Noiz\Relical\Tabs;

/**
 * The administrator's screens: the Overview tab (index/index), the
 * Destinations tab and its pages, and the 0.3.0 screens: settings (at
 * index/settings since 0.4.0), the Storage Box connection, the
 * status of every subscription's backups and email archives (with a banner
 * for the report's critical entries), "Back up now", the log, each
 * subscription's archiving page with its long archive jobs and the
 * clean-up by date, and the archives page (held archives and duplicate
 * bindings: adopt, restore into a mailbox, purge).
 *
 * Administrators only. The controller never runs relical, restic or ssh
 * itself: every privileged step goes through a root script
 * (sbin/relical-root through Plesk's mod_wrapper, argv, validated by
 * Command), and backups start detached in the background. Every change is a
 * POST through a pm_Form (with Plesk's forgery token); GET pages only read.
 */
class IndexController extends pm_Controller_Action
{
    /** How long the screens wait for a root script (keyscan 15 s, probe 20 s inside). */
    private const SCRIPT_TIMEOUT = 60.0;

    /** The hidden field that tells the email archiving form's POST from the main settings form's. */
    private const FORM_FIELD = 'relical_form';
    private const ARCHIVE_FORM = 'archive';
    /** The subscription page's two forms. */
    private const SWITCHES_FORM = 'switches';
    private const SETTINGS_FORM = 'settings';

    /** Seconds between reloads of an archive job's status page while it runs. */
    private const REFRESH_SECONDS = 5;

    public function init()
    {
        parent::init();

        if (!pm_Session::getClient()->isAdmin()) {
            throw new pm_Exception('Permission denied');
        }

        require_once __DIR__ . '/../library/autoload.php';

        $this->view->pageTitle = 'Relical for Plesk';
    }

    /**
     * The Overview tab (SCREENS-3.md section 1): on top, "Set up backups in
     * three steps" with a state per step (Overview::setupSteps, from the
     * job records and the destination records, one read each) and the
     * recover line; once a job exists, the Jobs tile, the toolbar with Run
     * all jobs now and the Subscriptions table (Overview). It only reads:
     * the job records (jobs.php), the destination records
     * (destinations.php), the core's report for the job results (cli.php
     * report, from state-jobs.json), the held job locks (running.php) and
     * Plesk's subscriptions. A jobs read error leaves only its line and the
     * link; a destinations read error stands in place of the set-up block
     * only. Run all jobs now posts to jobs/run-all
     * (JobsController::runAllAction) with Plesk's forgery token, read from
     * a form that is only rendered for it (runAllForm()). The 0.3.0
     * settings page is at index/settings, linked from here in every state.
     */
    public function indexAction()
    {
        $this->view->tabs = $this->tabs('overview');
        $this->view->zone = DestinationsView::zoneLine(self::zone(), new DateTimeImmutable('now'));
        $this->view->settingsUrl = self::settingsUrl();
        $this->view->destinationAddUrl = pm_Context::getActionUrl('index', 'destination-add');
        $this->view->jobAddUrl = pm_Context::getActionUrl('jobs', 'add');
        $this->view->jobsUrl = pm_Context::getActionUrl('jobs', 'index');
        $this->view->error = '';
        $this->view->destinationsError = '';
        $this->view->steps = [];
        $this->view->hasJobs = false;
        $this->view->tile = null;
        $this->view->rows = [];
        $this->view->subscriptionsError = '';
        $this->view->resultsMessage = '';
        $this->view->runAllUrl = pm_Context::getActionUrl('jobs', 'run-all');
        $this->view->tokenForm = $this->runAllForm();

        $jobs = RootScripts::run('jobs.php', ['list'], self::SCRIPT_TIMEOUT);
        if ($jobs['code'] !== 0 || !is_array($jobs['data']['jobs'] ?? null)) {
            $this->view->error = 'The jobs could not be read: ' . RootScripts::error($jobs);
            return;
        }
        $records = array_values(array_filter($jobs['data']['jobs'], 'is_array'));
        // The subscriptions in each job now, read with the records (SCREENS-4 8a, third row).
        $members = JobMembersView::fromAnswer($jobs['data'], array_map(static fn (array $record): string => (string) $record['id'], $records));
        $destinations = RootScripts::run('destinations.php', ['list'], self::SCRIPT_TIMEOUT);
        if ($destinations['code'] !== 0 || !is_array($destinations['data']['destinations'] ?? null)) {
            $this->view->destinationsError = 'The destinations could not be read: ' . RootScripts::error($destinations);
        } else {
            $this->view->steps = Overview::setupSteps(array_values(array_filter($destinations['data']['destinations'], 'is_array')), $records, self::zone());
        }
        if ($records === []) {
            return;
        }
        $this->view->hasJobs = true;
        $report = RootScripts::run('cli.php', ['report'], self::reportTimeout());
        $results = Overview::readable(BackupJobsView::results($report['code'], $report['stdout'], $report['timed_out']));
        $this->view->resultsMessage = $results['message'];
        $running = RootScripts::run('running.php', [], self::SCRIPT_TIMEOUT);
        $locks = BackupJobsView::locks($running['code'] === 0 ? $running['data'] : null, RootScripts::error($running));
        $this->view->tile = Overview::jobsTile($records, $results, self::zone(), new DateTimeImmutable('now'), $locks['jobs']);
        try {
            $subscriptions = [];
            foreach (pm_Domain::getAllDomains(true) as $domain) {
                $subscriptions[] = ['id' => (int) $domain->getId(), 'name' => (string) $domain->getName()];
            }
        } catch (Throwable $e) {
            $this->view->subscriptionsError = 'The subscriptions could not be read: ' . $e->getMessage();
            return;
        }
        $this->view->rows = Overview::subscriptionRows(
            $subscriptions,
            $records,
            $results,
            static fn (int $id): string => pm_Context::getActionUrl('restore', 'index') . '?' . http_build_query(['dom_id' => $id], '', '&', PHP_QUERY_RFC3986),
            self::zone(),
            new DateTimeImmutable('now'),
            $members
        );
    }

    /**
     * The form of Run all jobs now as Plesk draws it, rendered by the
     * Overview only for its forgery token (the page draws no Plesk form);
     * JobsController::runAllAction checks the token with the same form.
     */
    private function runAllForm(): pm_Form_Simple
    {
        $form = new pm_Form_Simple();
        $form->setAction(pm_Context::getActionUrl('jobs', 'run-all'));
        $form->addControlButtons([
            'sendTitle' => RunAllJobs::RUN_ALL,
            'cancelLink' => pm_Context::getActionUrl('index', 'index'),
            'cancelHidden' => true,
            'hideLegend' => true,
        ]);

        return $form;
    }

    /**
     * The 0.3.0 settings page, unchanged at its own address since 0.4.0
     * (Overview took index/index): settings, email archiving, the public
     * key, the connection, the status table and the last report. Its saves
     * come back to it, as every 0.3.0 screen does (settingsUrl()).
     */
    public function settingsAction()
    {
        $form = $this->settingsForm();
        $archiveForm = $this->archiveForm();

        if ($this->getRequest()->isPost()) {
            $post = $this->getRequest()->getPost();
            $archive = ($post[self::FORM_FIELD] ?? '') === self::ARCHIVE_FORM;
            $saved = $archive
                ? $archiveForm->isValid($post) && $this->saveArchiveSettings($archiveForm)
                : $form->isValid($post) && $this->saveSettings($form);
            if ($saved) {
                $this->_helper->json(['redirect' => self::settingsUrl()]);
                return;
            }
            // Invalid: Plesk answers the AJAX POST with the field errors of
            // the view's `form`, so that is the form that was sent (seen in
            // the Docker Plesk test: with the main form there, the archive
            // form's errors came back as "formMessages": null).
            $posted = $archive ? $archiveForm : $form;
        }

        $settings = Settings::fromPlesk();
        // What a subscription with no settings of its own gets, by the one resolution of design 4.6.
        $this->view->archiveForm = $archiveForm;
        $this->view->archiveDefaults = EffectiveSettings::fromSettings($settings)->withoutOwnSettings();
        try {
            $destination = Destination::fromInput($settings->configInput());
        } catch (InvalidArgumentException $e) {
            $destination = null;
        }

        $this->view->settingsForm = $form;
        $this->view->form = $posted ?? $form;
        $this->view->destination = $destination?->display();
        $overview = RootScripts::run('overview.php', [], Overview::TIMEOUT);
        $parts = Overview::parse($overview['data'], RootScripts::error($overview));
        $this->view->publicKey = $this->publicKey($parts['public_key']);
        // The report first: its `archives` fill the status table's Archive column, and its `critical` the banner.
        $this->view->report = Report::fromCli($parts['report']['code'], $parts['report']['stdout'], $parts['report']['stderr']);
        $this->view->status = $this->statusRows($parts['status'], $this->view->report['archives']);
        $this->view->escrow = $this->escrowSummary($parts['status'], $parts['escrow_record']);
        $this->view->escrowRecipients = count($settings->escrowRecipients());
        $this->view->escrowUrl = pm_Context::getActionUrl('index', 'escrow');
        $this->view->configDestination = $parts['config_destination'];
        $this->view->headline = Overview::headline($this->view->status['rows'], $this->view->report, $parts['last_failure']);
        $this->view->connectionUrl = pm_Context::getActionUrl('index', 'connection');
        $this->view->probeUrl = pm_Context::getActionUrl('index', 'probe');
        $this->view->backupUrl = pm_Context::getActionUrl('index', 'backup');
        $this->view->logUrl = pm_Context::getActionUrl('index', 'log');
        $this->view->archivesUrl = pm_Context::getActionUrl('index', 'archives');
    }

    /**
     * Checking and trusting the Storage Box's host key, in POSTs only, so a
     * link from elsewhere cannot make the server connect out:
     *
     * - GET: a "Check connection" form.
     * - POST without a fingerprint: scans the host key (hostkey.php scan)
     *   and goes to GET `?fingerprint=...&pinned=0|1`.
     * - GET with a fingerprint: shows it with a "Trust this host key" form.
     *   It runs nothing, so a fingerprint typed into the URL can do no harm:
     * - POST with a fingerprint: pins the key only if a fresh scan still has
     *   that fingerprint (HostKey::trustedLine), then tests the connection.
     */
    public function connectionAction()
    {
        $request = $this->getRequest();
        $url = pm_Context::getActionUrl('index', 'connection');

        $trust = new pm_Form_Simple();
        $trust->setAction($url);
        $trust->addElement('hidden', 'fingerprint', ['required' => true]);
        $trust->addControlButtons(['sendTitle' => 'Trust this host key', 'cancelLink' => self::settingsUrl()]);

        $check = new pm_Form_Simple();
        $check->setAction($url);
        $check->addElement('hidden', 'scan', ['value' => '1']);
        $check->addControlButtons(['sendTitle' => 'Check connection', 'cancelLink' => self::settingsUrl()]);

        if ($request->isPost()) {
            $post = $request->getPost();
            if (isset($post['fingerprint'])) {
                if ($trust->isValid($post)) {
                    $this->trustHostKey((string) $trust->getValue('fingerprint'));
                }
                $this->_helper->json(['redirect' => self::settingsUrl()]);
                return;
            }
            $this->_helper->json(['redirect' => $check->isValid($post) ? $this->scanHostKey($url) : $url]);
            return;
        }

        $this->view->pageTitle = 'Relical for Plesk: Storage Box connection';
        $this->view->backUrl = self::settingsUrl();
        $this->view->scan = null;
        $this->view->form = $check;

        $fingerprint = (string) $request->getParam('fingerprint');
        if ($fingerprint === '') {
            return;
        }
        try {
            $fingerprint = HostKey::fingerprintArg($fingerprint);
            $destination = Destination::fromInput(Settings::fromPlesk()->configInput());
        } catch (InvalidArgumentException $e) {
            $this->_status->addMessage('error', $e->getMessage());
            return;
        }
        $this->view->scan = [
            'host' => $destination->host,
            'port' => $destination->port,
            'fingerprint' => $fingerprint,
            'pinned' => (string) $request->getParam('pinned') === '1',
        ];
        $trust->getElement('fingerprint')->setValue($fingerprint);
        $this->view->form = $trust;
    }

    /** Scans the host key; returns where to go next (the fingerprint page, or back with an error). */
    private function scanHostKey(string $url): string
    {
        $result = RootScripts::run('hostkey.php', ['scan'], self::SCRIPT_TIMEOUT);
        $data = $result['data'];
        try {
            if ($result['code'] !== 0 || !is_array($data) || !is_string($data['fingerprint'] ?? null)) {
                throw new InvalidArgumentException('The host key could not be read: ' . RootScripts::error($result));
            }
            $fingerprint = HostKey::fingerprintArg($data['fingerprint']);
        } catch (InvalidArgumentException $e) {
            $this->_status->addMessage('error', $e->getMessage());
            return $url;
        }

        return $url . '?' . http_build_query(['fingerprint' => $fingerprint, 'pinned' => ($data['pinned'] ?? false) === true ? '1' : '0'], '', '&', PHP_QUERY_RFC3986);
    }

    /**
     * GET: offers to test the connection. POST: tests it (an sftp session
     * that lists the backup path and changes nothing) and returns to the
     * settings with the result. A POST, so a link from elsewhere cannot make
     * the server connect out (Task 8 review finding 9).
     */
    public function probeAction()
    {
        $form = new pm_Form_Simple();
        $form->setAction(pm_Context::getActionUrl('index', 'probe'));
        $form->addControlButtons([
            'sendTitle' => 'Test connection',
            'cancelLink' => self::settingsUrl(),
        ]);

        if ($this->getRequest()->isPost()) {
            if ($form->isValid($this->getRequest()->getPost())) {
                $this->reportProbe();
            }
            $this->_helper->json(['redirect' => self::settingsUrl()]);
            return;
        }

        $this->view->pageTitle = 'Relical for Plesk: test connection';
        $this->view->form = $form;
    }

    // ----- destinations (CONTENT s-destinations, s-destination-add, s-destination-storagebox) -----

    /** The Destinations tab: the list of destination records. */
    public function destinationsAction()
    {
        $this->view->tabs = $this->tabs('destinations');
        $this->view->zone = DestinationsView::zoneLine(self::zone(), new DateTimeImmutable('now'));
        $this->view->addUrl = pm_Context::getActionUrl('index', 'destination-add');
        $this->view->rows = [];
        $this->view->error = '';
        $result = RootScripts::run('destinations.php', ['list'], self::SCRIPT_TIMEOUT);
        if ($result['code'] !== 0 || !is_array($result['data']['destinations'] ?? null)) {
            $this->view->error = 'The destinations could not be read: ' . RootScripts::error($result);
            return;
        }
        $this->view->rows = DestinationsView::rows($result['data']['destinations'], [$this, 'destinationUrl'], self::zone(), new DateTimeImmutable('now'));
    }

    /**
     * Add a destination (SCREENS-3.md section 4). GET: the empty form.
     * POST: Save runs the connection test as root and stores the
     * destination only when it passes; a failed test keeps the form as
     * typed and stores nothing.
     */
    public function destinationAddAction()
    {
        $form = $this->destinationForm(null);
        if ($this->getRequest()->isPost()) {
            if ($form->isValid($this->getRequest()->getPost()) && $this->saveDestination($form, null)) {
                $this->_helper->json(['redirect' => pm_Context::getActionUrl('index', 'destinations')]);
                return;
            }
        }
        $this->view->pageTitle = DestinationsView::ADD;
        $this->view->zone = DestinationsView::zoneLine(self::zone(), new DateTimeImmutable('now'));
        $this->view->form = $form;
        $this->view->checkUrl = pm_Context::getActionUrl('index', 'destination-check');
        $result = RootScripts::run('destinations.php', ['list'], self::SCRIPT_TIMEOUT);
        $this->view->publicKey = $this->publicKey(is_array($result['data']['public_key'] ?? null)
            ? $result['data']['public_key'] + ['key' => '', 'error' => '']
            : ['key' => '', 'error' => RootScripts::error($result)]);
    }

    /**
     * One destination's page (`?id=d1`): its facts, the form (Save runs the
     * test, as on Add destination), Test connection and Check host key.
     */
    public function destinationAction()
    {
        $id = (string) $this->getRequest()->getParam('id');
        try {
            DestinationRecord::id($id);
        } catch (InvalidArgumentException $e) {
            throw new pm_Exception('There is no such destination.');
        }
        $result = RootScripts::run('destinations.php', ['get', $id], self::SCRIPT_TIMEOUT);
        if ($result['code'] !== 0 || !is_array($result['data']['record'] ?? null)) {
            throw new pm_Exception('The destination could not be read: ' . RootScripts::error($result));
        }
        $record = $result['data']['record'];
        $form = $this->destinationForm($record);
        if ($this->getRequest()->isPost()) {
            if ($form->isValid($this->getRequest()->getPost()) && $this->saveDestination($form, $record)) {
                $this->_helper->json(['redirect' => $this->destinationUrl($id)]);
                return;
            }
        }
        // The name holds no "<" or ">" (DestinationRecord), so it is safe whether Plesk escapes the title or not.
        $this->view->pageTitle = (string) $record['name'];
        $this->view->zone = DestinationsView::zoneLine(self::zone(), new DateTimeImmutable('now'));
        $this->view->destinationId = $id;
        $this->view->destinationType = (string) $record['type'];
        $this->view->facts = DestinationsView::facts($record, is_string($result['data']['host_key'] ?? null) ? $result['data']['host_key'] : null, self::zone());
        $this->view->form = $form;
        $this->view->checkUrl = pm_Context::getActionUrl('index', 'destination-check');
        $this->view->publicKey = $this->publicKey(is_array($result['data']['public_key'] ?? null)
            ? $result['data']['public_key'] + ['key' => '', 'error' => '']
            : ['key' => '', 'error' => RootScripts::error($result)]);
    }

    /**
     * The page script's buttons, POST only (Plesk's forgery token), each
     * answered as JSON: `op=scan` (Check host key: the host key the typed
     * host offers now, and whether it is the trusted one), `op=test` (Test
     * connection of the values of the chosen type as typed, on Add a
     * destination; stores nothing) and `op=probe` (Test connection of a
     * saved destination, `id`; kept as its last test). DestinationsView::check
     * builds each request and its answer.
     */
    public function destinationCheckAction()
    {
        $request = $this->getRequest();
        if (!$request->isPost()) {
            $this->_helper->json(['ok' => false, 'message' => 'Use the buttons of the destination page.']);
            return;
        }
        // As the administrator acting, so a saved record's test is audited with the login (test-saved runs as root).
        $this->_helper->json(DestinationsView::check($request->getPost(), $this->actor(), static fn (array $args): array => RootScripts::run('destinations.php', $args, self::SCRIPT_TIMEOUT), self::zone()));
    }

    /** A destination's page. Public for DestinationsView::rows(). */
    public function destinationUrl(string $id): string
    {
        return pm_Context::getActionUrl('index', 'destination') . '?' . http_build_query(['id' => $id], '', '&', PHP_QUERY_RFC3986);
    }

    /** @param ?array<string, mixed> $record the saved record, null on Add destination */
    private function destinationForm(?array $record): pm_Form_Simple
    {
        $form = new pm_Form_Simple();
        foreach (DestinationsView::formFields($record) as $field) {
            // Every refusal under a field is the record's or the page's
            // (SCREENS-3 4a, 4e), never Zend's: a required field gets no
            // NotEmpty (a folder's Save leaves Host empty) and the select no
            // InArray (DestinationRecord refuses a type no screen offers).
            $options = ['label' => $field['label'], 'value' => $field['value'], 'required' => $field['required']];
            if ($field['required']) {
                $options['autoInsertNotEmptyValidator'] = false;
            }
            if ($field['options'] !== []) {
                $options['multiOptions'] = $field['options'];
                $options['registerInArrayValidator'] = false;
            }
            if ($field['disabled'] !== []) {
                $options['disable'] = $field['disabled'];
            }
            if ($field['description'] !== '') {
                $options['description'] = $field['description'];
            }
            $form->addElement($field['type'], $field['name'], $options);
        }
        $form->addElement('hidden', DestinationsView::FINGERPRINT_ELEMENT, ['value' => '']);
        if ($record !== null) {
            $form->addElement('hidden', DestinationsView::REV_ELEMENT, ['value' => (string) $record['rev']]);
        }
        $form->addControlButtons([
            'sendTitle' => 'Save',
            'cancelLink' => pm_Context::getActionUrl('index', 'destinations'),
        ]);

        return $form;
    }

    /**
     * Has root test and store the form's destination (destinations.php add
     * or set), reading only the fields of its type (SCREENS-3 4a, 4f). A
     * refused value goes under its field; a refusal of the save or a
     * failed test under Host (SFTP) or Path (a folder), with the form kept
     * as typed and nothing stored. A refusal queues no status message:
     * Plesk's form post is answered as JSON with the field errors only, so
     * a queued message would wait for the next page.
     *
     * @param ?array<string, mixed> $record the saved record, null for a new one
     * @return bool whether it was stored
     */
    private function saveDestination(pm_Form_Simple $form, ?array $record): bool
    {
        $input = DestinationsView::posted([$form, 'getValue'], $record === null ? null : (string) $record['type']);
        $type = (string) ($input['type'] ?? DestinationRecord::TYPE_SFTP);
        $errors = DestinationRecord::errors($input);
        foreach ($errors as $field => $message) {
            $this->destinationError($form, DestinationsView::errorElement($field), $message . '.');
        }
        if ($errors !== []) {
            return false;
        }
        $values = DestinationRecord::values($input);
        $fingerprint = trim((string) $form->getValue(DestinationsView::FINGERPRINT_ELEMENT));
        $rev = $record === null ? null : (int) $form->getValue(DestinationsView::REV_ELEMENT);
        try {
            $payload = DestinationsView::savePayload($values, $fingerprint, $rev, $input['type'] ?? null);
            $args = $record === null ? ['add', $this->actor(), $payload] : ['set', (string) $record['id'], $this->actor(), $payload];
        } catch (Throwable $e) {
            $this->destinationError($form, DestinationsView::testElement($type), ucfirst($e->getMessage()) . '.');
            return false;
        }
        $result = RootScripts::run('destinations.php', $args, self::SCRIPT_TIMEOUT);
        $data = $result['data'];
        if ($result['code'] !== 0 || !is_array($data)) {
            $message = DestinationsView::refusal(RootScripts::error($result));
            $this->destinationError($form, DestinationsView::refusalElement($type, $message), $message . '.');
            return false;
        }
        if (($data['ok'] ?? false) !== true) {
            $message = DestinationsView::notSaved((string) ($data['message'] ?? ''));
            $this->destinationError($form, DestinationsView::testElement($type), $message);
            return false;
        }
        $this->_status->addMessage('info', DestinationsView::saved((string) $values['name'], $record === null));

        return true;
    }

    /** $message under the destination form's $element, or under Name when the page has no such field. */
    private function destinationError(pm_Form_Simple $form, string $element, string $message): void
    {
        $field = $form->getElement($element) ?? $form->getElement(DestinationsView::ELEMENTS['name']);
        $field->addError($message);
    }

    /**
     * The administrator's tabs with $current marked (Tabs).
     *
     * @return list<array<string, mixed>>
     */
    private function tabs(string $current): array
    {
        return Tabs::admin($current, static fn (string $controller, string $action): string => pm_Context::getActionUrl($controller, $action));
    }

    /** The 0.3.0 settings page, where every 0.3.0 screen's back link, Cancel and redirect lead. */
    private static function settingsUrl(): string
    {
        return pm_Context::getActionUrl('index', 'settings');
    }

    private static function zone(): DateTimeZone
    {
        return new DateTimeZone(date_default_timezone_get());
    }

    /**
     * GET: asks to confirm a backup of one subscription (`?subscription=S`)
     * or of everything (`?all=1`). POST: starts it in the background, unless
     * a run already holds the lock.
     */
    public function backupAction()
    {
        $request = $this->getRequest();
        $all = (string) $request->getParam('all') === '1';
        $subscription = trim((string) $request->getParam('subscription'));
        try {
            $args = $all ? ['backup', '--all'] : ['backup', '--subscription', Command::subscription($subscription)];
            Command::parse($args);
        } catch (InvalidArgumentException $e) {
            $this->_status->addMessage('error', 'Back up now: ' . $e->getMessage());
            $this->_helper->viewRenderer->setNoRender(true);
            $this->_redirect(self::settingsUrl(), ['prependBase' => false]);
            return;
        }

        $form = new pm_Form_Simple();
        $form->setAction(pm_Context::getActionUrl('index', 'backup'));
        if ($all) {
            $form->addElement('hidden', 'all', ['value' => '1']);
        } else {
            $form->addElement('hidden', 'subscription', ['value' => $subscription]);
        }
        $form->addControlButtons([
            'sendTitle' => $all ? 'Run everything now' : 'Back up now',
            'cancelLink' => self::settingsUrl(),
        ]);

        if ($request->isPost()) {
            if ($form->isValid($request->getPost())) {
                if ($this->runInProgress()) {
                    $this->_status->addMessage('warning', 'A backup run is already in progress (from the nightly timer or an earlier "Back up now"). Start this one when it has finished; the status table shows when it is done.');
                } elseif ($all) {
                    // The nightly unit itself (run-all.php), so the run is the timer's in every respect.
                    $result = RootScripts::run('run-all.php', [], self::SCRIPT_TIMEOUT);
                    if ($result['code'] === 0) {
                        $this->_status->addMessage('info', 'A backup of every subscription has started in the background. The status table shows the result when it has finished.');
                    } else {
                        $this->_status->addMessage('error', 'Run everything now: ' . RootScripts::error($result));
                    }
                } else {
                    RootScripts::startInBackground($args);
                    $this->_status->addMessage('info', sprintf('A backup of %s', $subscription)
                        . ' has started in the background. The status table shows the result when it has finished.');
                }
            }
            $this->_helper->json(['redirect' => self::settingsUrl()]);
            return;
        }

        $this->view->pageTitle = 'Relical for Plesk: back up now';
        $this->view->what = $all ? 'every subscription, then the Plesk configuration' : $subscription;
        $this->view->running = $this->runInProgress();
        $this->view->form = $form;
        $this->view->backUrl = self::settingsUrl();
    }

    /**
     * "Upload now" of the key escrow. GET: asks to confirm. POST: starts the
     * daily upload unit through escrow-run.php, which returns at once; the
     * settings page shows the result when it has finished. A POST, so a
     * link from elsewhere cannot make the server upload.
     */
    public function escrowAction()
    {
        $recipients = count(Settings::fromPlesk()->escrowRecipients());
        $form = new pm_Form_Simple();
        $form->setAction(pm_Context::getActionUrl('index', 'escrow'));
        $form->addControlButtons([
            'sendTitle' => 'Upload now',
            'cancelLink' => self::settingsUrl(),
        ]);

        if ($this->getRequest()->isPost()) {
            if ($form->isValid($this->getRequest()->getPost())) {
                $message = EscrowUpload::now(
                    $recipients,
                    static fn (string $script, array $args): array => RootScripts::run($script, $args, self::SCRIPT_TIMEOUT)
                );
                $this->_status->addMessage($message['level'], $message['message']);
            }
            $this->_helper->json(['redirect' => self::settingsUrl()]);
            return;
        }

        $this->view->pageTitle = 'Relical for Plesk: key escrow upload';
        $this->view->recipients = $recipients;
        $this->view->form = $form;
        $this->view->backUrl = self::settingsUrl();
    }

    /**
     * GET `?subscription=S`: asks to confirm adopting the subscription's
     * repository. POST: runs `cli.php adopt --subscription S`, which records
     * the subscription's Plesk id with its repository key so the core backs
     * it up again. Offered on a status row whose last error is the core's
     * ownerless-key refusal (Status::ADOPT_HINT).
     */
    public function adoptAction()
    {
        $request = $this->getRequest();
        $subscription = trim((string) $request->getParam('subscription'));
        try {
            $args = ['adopt', '--subscription', Command::domain($subscription)];
            Command::parse($args);
        } catch (InvalidArgumentException $e) {
            $this->_status->addMessage('error', 'Adopt repository: ' . $e->getMessage());
            $this->_helper->viewRenderer->setNoRender(true);
            $this->_redirect(self::settingsUrl(), ['prependBase' => false]);
            return;
        }

        $form = new pm_Form_Simple();
        $form->setAction(pm_Context::getActionUrl('index', 'adopt'));
        $form->addElement('hidden', 'subscription', ['value' => $subscription]);
        $form->addControlButtons([
            'sendTitle' => 'Adopt repository',
            'cancelLink' => self::settingsUrl(),
        ]);

        if ($request->isPost()) {
            if ($form->isValid($request->getPost())) {
                if ($this->runInProgress()) {
                    $this->_status->addMessage('warning', 'A backup run is in progress. Adopt the repository when it has finished.');
                } else {
                    $this->reportAdopt($subscription, RootScripts::run('cli.php', $args, self::SCRIPT_TIMEOUT));
                }
            }
            $this->_helper->json(['redirect' => self::settingsUrl()]);
            return;
        }

        $this->view->pageTitle = 'Relical for Plesk: adopt repository';
        $this->view->subscription = $subscription;
        $this->view->form = $form;
        $this->view->backUrl = self::settingsUrl();
    }

    /**
     * The subscription page (design 8.2), `?id=<Plesk subscription id>`
     * (or `?name=<subscription>` from the status table): the domains with
     * their switches and what decides them, the settings with locks and
     * overrides, and each archive's facts and actions.
     *
     * GET reads only: Plesk for this one subscription, the settings files
     * (subscription-settings.php get, get-domain) and the archives
     * (archive-read.php status, cached). POST saves one of the page's two
     * forms (switches or settings) through subscription-settings.php, which
     * checks and audits every write as root, then returns to the page.
     */
    public function subscriptionAction()
    {
        $id = $this->subscriptionId();
        if ($id === null) {
            return;
        }
        $request = $this->getRequest();
        $page = $this->subscriptionPage($id, !$request->isPost());
        if ($page === null) {
            return;
        }
        $switches = $this->switchesForm($page);
        $settingsForm = $this->subscriptionSettingsForm($page);

        if ($request->isPost()) {
            $post = $request->getPost();
            if (($post[self::FORM_FIELD] ?? '') === self::SWITCHES_FORM) {
                if ($switches !== null && $switches->isValid($post)) {
                    $this->saveSwitchesPost($page, $post);
                } else {
                    $this->_status->addMessage('error', AdminSubscriptionView::invalidSwitches($page['view']['domains'], $switches?->getMessages() ?? []));
                }
                $this->_helper->json(['redirect' => $this->subscriptionUrl($id)]);
                return;
            }
            if ($settingsForm->isValid($post) && $this->saveSubscriptionSettingsPost($page, $settingsForm)) {
                $this->_helper->json(['redirect' => $this->subscriptionUrl($id)]);
                return;
            }
            // Invalid: Plesk answers the AJAX POST with the field errors of the view's `form`.
            $page = $this->subscriptionPage($id, true) ?? $page;
        }

        $this->view->pageTitle = 'Relical for Plesk: ' . $page['facts']['name'];
        $this->view->page = $page['view'];
        $this->view->switchesForm = $switches;
        $this->view->settingsForm = $settingsForm;
        $this->view->form = $settingsForm;
        $this->view->jobUrl = pm_Context::getActionUrl('index', 'job');
        $this->view->graceUrl = pm_Context::getActionUrl('index', 'grace') . '?id=' . rawurlencode($id);
        // The customer's restore form (ArchiveController), which shows an
        // administrator every archived mailbox, deleted ones included, and
        // "ignore the quota".
        $this->view->archiveRestoreUrl = pm_Context::getActionUrl('archive', 'restore') . '?dom_id=' . rawurlencode($id);
        $this->view->cleanupUrl = pm_Context::getActionUrl('index', 'cleanup') . '?id=' . rawurlencode($id);
        $this->view->archivesUrl = pm_Context::getActionUrl('index', 'archives');
        $this->view->backUrl = self::settingsUrl();
    }

    /**
     * One long archive job of a domain of a subscription (ArchiveJob):
     * `?id=<subscription id>&domain=<name>&kind=<kind>` with `alarm=<id>`
     * for an acknowledgement and `after=<job id>` for the rebuild or repair
     * that follows its dry run. GET shows what will run and asks to confirm
     * (with the reason, for an acknowledgement); POST starts it detached,
     * after `--check`, and goes to its status page. What may run is what
     * the subscription page offers for that domain now
     * (AdminSubscriptionView::jobFlags); nothing is taken from the form but
     * the choice and the reason.
     */
    public function jobAction()
    {
        $id = $this->subscriptionId();
        if ($id === null) {
            return;
        }
        $request = $this->getRequest();
        $domain = (string) $request->getParam('domain');
        $kind = (string) $request->getParam('kind');
        $alarm = (string) $request->getParam('alarm');
        $after = (string) $request->getParam('after');
        $page = $this->subscriptionPage($id, true, $domain);
        if ($page === null) {
            return;
        }
        $row = null;
        foreach ($page['view']['domains'] as $candidate) {
            if ($candidate['name'] === $domain) {
                $row = $candidate;
            }
        }
        $dryRun = null;
        if ($after !== '') {
            try {
                $result = RootScripts::run('archive-job.php', [ArchiveJob::RESULT_FLAG, Command::taskId($after)], self::SCRIPT_TIMEOUT);
                $dryRun = ($result['data']['found'] ?? false) === true && is_array($result['data']['record'] ?? null) ? $result['data']['record'] : null;
            } catch (InvalidArgumentException $e) {
                $dryRun = null;
            }
        }
        try {
            if ($row === null) {
                throw new InvalidArgumentException(sprintf('%s is not a mail domain of %s', $domain, $page['facts']['name']));
            }
            // The reason is checked on the POST; the GET only shows the form.
            AdminSubscriptionView::jobFlags($row, $kind, ['alarm' => $alarm, 'reason' => 'checking the offer'], $dryRun);
        } catch (InvalidArgumentException $e) {
            $this->_status->addMessage('error', ($row !== null ? AdminSubscriptionView::JOB_LABELS[$kind] ?? 'Job' : 'Job') . ': ' . $e->getMessage());
            $this->redirectTo($this->subscriptionUrl($id));
            return;
        }

        $form = new pm_Form_Simple();
        $form->setAction(pm_Context::getActionUrl('index', 'job'));
        foreach (['id' => $id, 'domain' => $domain, 'kind' => $kind, 'alarm' => $alarm, 'after' => $after] as $name => $value) {
            $form->addElement('hidden', $name, ['value' => $value]);
        }
        if ($kind === 'ack') {
            $form->addElement('textarea', 'reason', [
                'label' => 'Reason',
                'required' => true,
                'rows' => 3,
                'description' => sprintf('Why the alarm can be acknowledged (at most %d characters). It is kept in the panel\'s audit with your login.', AdminSubscriptionView::REASON_MAX),
            ]);
        }
        $form->addControlButtons([
            'sendTitle' => AdminSubscriptionView::JOB_LABELS[$kind],
            'cancelLink' => $this->subscriptionUrl($id),
        ]);

        if ($request->isPost()) {
            if ($form->isValid($request->getPost())) {
                $this->startJobPost($page, $row, $kind, $alarm, (string) $form->getValue('reason'), $dryRun, $form);
                if ($form->getMessages() === []) {
                    return;
                }
            }
        }

        $this->view->pageTitle = 'Relical for Plesk: ' . AdminSubscriptionView::JOB_LABELS[$kind];
        $this->view->kind = $kind;
        $this->view->row = $row;
        $this->view->alarm = $alarm;
        $this->view->dryRunSummary = isset(AdminSubscriptionView::AFTER_DRY_RUN[$kind]) && $dryRun !== null
            ? AdminSubscriptionView::jobSummary(AdminSubscriptionView::AFTER_DRY_RUN[$kind], is_array($dryRun['result'] ?? null) ? $dryRun['result'] : null)
            : null;
        $this->view->form = $form;
        $this->view->backUrl = $this->subscriptionUrl($id);
    }

    /**
     * GET `?job=<job id>&domain=<name>`: how an archive job is getting on
     * (ArchiveJob::view, as an administrator sees it); reloads itself every
     * five seconds while it runs. Reads only.
     */
    public function jobStatusAction()
    {
        $job = (string) $this->getRequest()->getParam('job');
        $domain = (string) $this->getRequest()->getParam('domain');
        $domain = CoreRules::validDomain($domain) ? $domain : '';
        $answer = null;
        $this->view->readError = '';
        try {
            Command::taskId($job);
            $result = RootScripts::run('archive-job.php', [ArchiveJob::RESULT_FLAG, $job], self::SCRIPT_TIMEOUT);
            if ($result['code'] === 0 && is_array($result['data'])) {
                $answer = $result['data'];
            } else {
                $this->view->readError = RootScripts::error($result);
            }
            $startLog = JobStartLog::fromPlesk()->read($job);
        } catch (InvalidArgumentException $e) {
            $job = '';
            $startLog = '';
        }
        $view = ArchiveJob::view($answer, null, $job, time(), $startLog, true);
        if ($this->view->readError !== '' && $job !== '') {
            $view['refresh'] = true;
        }
        $record = ($answer['found'] ?? false) === true && is_array($answer['record'] ?? null) ? $answer['record'] : [];
        $subscription = is_string($record['subscription'] ?? null) ? $record['subscription'] : '';

        $this->view->pageTitle = 'Relical for Plesk: archive job';
        $this->view->job = $job;
        $this->view->status = $view;
        $this->view->label = AdminSubscriptionView::allJobLabels()[$view['kind']] ?? $view['kind'];
        $this->view->summary = AdminSubscriptionView::jobSummary($view['kind'], $view['result']);
        $this->view->next = '';
        $base = pm_Context::getActionUrl('index', 'job') . '?';
        $query = static fn (array $q): string => http_build_query($q, '', '&', PHP_QUERY_RFC3986);
        $archive = is_string($record['archive'] ?? null) ? $record['archive'] : '';
        if ($view['state'] === 'done' && $subscription !== '') {
            $next = array_search($view['kind'], AdminSubscriptionView::AFTER_DRY_RUN, true);
            if ($next !== false) {
                $this->view->next = $base . $query(['name' => $subscription, 'domain' => $view['domain'] !== '' ? $view['domain'] : $domain, 'kind' => $next, 'after' => $job]);
                $this->view->nextLabel = AdminSubscriptionView::JOB_LABELS[$next];
            } elseif ($view['kind'] === 'cleanup-dry-run' && $view['domain'] !== '') {
                // The run of the dry run's plan, with the domain name typed.
                $this->view->next = pm_Context::getActionUrl('index', 'cleanup') . '?' . $query(['name' => $subscription, 'domain' => $view['domain'], 'after' => $job]);
                $this->view->nextLabel = Cleanup::JOB_LABELS['cleanup'];
            } elseif ($view['kind'] === 'purge-dry-run' && $archive !== '' && !ArchivesView::purgeGuards(is_array($view['result']) ? $view['result'] : [])['blocked']) {
                $this->view->next = pm_Context::getActionUrl('index', 'archives') . '?' . $query(['archive' => $archive, 'do' => 'purge', 'after' => $job]);
                $this->view->nextLabel = ArchivesView::JOB_LABELS['purge'];
            }
        }
        $this->view->refreshUrl = $job !== '' ? pm_Context::getActionUrl('index', 'job-status') . '?' . $query(['job' => $job, 'domain' => $domain]) : '';
        $this->view->refreshSeconds = self::REFRESH_SECONDS;
        if (isset(ArchivesView::JOB_LABELS[$view['kind']])) {
            $this->view->backUrl = pm_Context::getActionUrl('index', 'archives');
        } else {
            $this->view->backUrl = $subscription !== ''
                ? pm_Context::getActionUrl('index', 'subscription') . '?name=' . rawurlencode($subscription)
                : self::settingsUrl();
        }
    }

    /**
     * The clean-up by date of one domain (design 5.4, 8.2; Cleanup):
     * `?id=<subscription id>&domain=<name>` (or `?name=`). Without
     * `after`: GET asks for the date or the age and the optional mailbox,
     * POST starts the dry run. With `after=<dry run job id>`: GET shows that
     * dry run's plan and asks for the domain name, POST starts the run of
     * that plan. Each start is a long job (ArchiveJob), after `--check`.
     */
    public function cleanupAction()
    {
        $id = $this->subscriptionId();
        if ($id === null) {
            return;
        }
        $request = $this->getRequest();
        $domain = (string) $request->getParam('domain');
        $after = (string) $request->getParam('after');
        $page = $this->subscriptionPage($id, true, $domain);
        if ($page === null) {
            return;
        }
        $row = null;
        foreach ($page['view']['domains'] as $candidate) {
            if ($candidate['name'] === $domain) {
                $row = $candidate;
            }
        }
        if ($row === null || !Cleanup::offered($row)) {
            $this->_status->addMessage('error', sprintf('Clean-up: %s is not a domain of %s with an active archive.', $domain, $page['facts']['name']));
            $this->redirectTo($this->subscriptionUrl($id));
            return;
        }
        $status = is_array($page['statuses'][$domain]['data'] ?? null) ? $page['statuses'][$domain]['data'] : [];
        $dryRun = null;
        if ($after !== '') {
            try {
                $result = RootScripts::run('archive-job.php', [ArchiveJob::RESULT_FLAG, Command::taskId($after)], self::SCRIPT_TIMEOUT);
                $dryRun = ($result['data']['found'] ?? false) === true && is_array($result['data']['record'] ?? null) ? $result['data']['record'] : null;
            } catch (InvalidArgumentException $e) {
                $dryRun = null;
            }
        }

        $form = new pm_Form_Simple();
        $form->setAction(pm_Context::getActionUrl('index', 'cleanup'));
        foreach (['id' => $id, 'domain' => $domain, 'after' => $after] as $name => $value) {
            $form->addElement('hidden', $name, ['value' => $value]);
        }
        if ($after === '') {
            $form->addElement('radio', 'when', [
                'label' => 'Remove mail',
                'multiOptions' => ['date' => 'received before a date', 'days' => 'older than a number of days'],
                'value' => 'days',
                'required' => true,
            ]);
            $form->addElement('text', 'date', ['label' => 'Date', 'description' => 'YYYY-MM-DD, server time; at least one day in the past.']);
            $form->addElement('text', 'days', ['label' => 'Days', 'value' => '365', 'description' => sprintf('1 to %d.', Cleanup::MAX_DAYS)]);
            $form->addElement('select', 'mailbox', [
                'label' => 'Mailbox',
                'multiOptions' => ['' => 'Every mailbox of ' . $domain] + Cleanup::mailboxOptions($status, $domain),
            ]);
            $form->addControlButtons(['sendTitle' => 'Show what would be removed', 'cancelLink' => $this->subscriptionUrl($id)]);
        } else {
            $form->addElement('text', 'confirm', [
                'label' => 'Type the domain name to confirm',
                'required' => true,
                'description' => sprintf('Type %s. The mail the dry run named is removed from the mailboxes; it stays in the archive.', $domain),
            ]);
            $form->addControlButtons(['sendTitle' => Cleanup::JOB_LABELS['cleanup'], 'cancelLink' => $this->subscriptionUrl($id)]);
        }

        if ($request->isPost() && $form->isValid($request->getPost())) {
            try {
                $flags = $after === ''
                    ? Cleanup::dryRunFlags($row, $status, $form->getValues(), time())
                    : Cleanup::runFlags($row, $dryRun, (string) $form->getValue('confirm'), time());
            } catch (InvalidArgumentException $e) {
                $flags = null;
                $form->getElement($after === '' ? 'when' : 'confirm')->addError($e->getMessage());
            }
            if ($flags !== null) {
                $this->startArchiveJobPost($after === '' ? 'cleanup-dry-run' : 'cleanup', $page['facts']['name'], $flags, $this->cleanupUrlOf($id, $domain), $domain);
                return;
            }
        }

        $this->view->pageTitle = 'Relical for Plesk: clean-up of ' . $domain;
        $this->view->domain = $domain;
        $this->view->confirming = $after !== '';
        $this->view->dryRun = $after !== '' && $dryRun !== null ? Cleanup::summary('cleanup-dry-run', is_array($dryRun['result'] ?? null) ? $dryRun['result'] : null) : null;
        $this->view->form = $form;
        $this->view->restartUrl = $this->cleanupUrlOf($id, $domain);
        $this->view->backUrl = $this->subscriptionUrl($id);
    }

    private function cleanupUrlOf(string $id, string $domain): string
    {
        return pm_Context::getActionUrl('index', 'cleanup') . '?' . http_build_query(['id' => $id, 'domain' => $domain], '', '&', PHP_QUERY_RFC3986);
    }

    /**
     * The archives page (design 8.2, 6.3, 6.4; ArchivesView):
     * `index/archives` lists the held archives and duplicate bindings
     * (`archive-list --held`). With `?archive=<id>&do=<action>` it shows one
     * action's form: `adopt` and `restore` (with `other=1` for the
     * "different account" switch, and for a restore `subscription=<name>`
     * once a subscription is chosen), `purge-dry-run`, and `purge` (with
     * `after=<dry run job id>`). GET reads only; POST starts the action as
     * a long job (ArchiveJob), after `--check`. What may be sent is what
     * ArchivesView offers for that archive now.
     */
    public function archivesAction()
    {
        $request = $this->getRequest();
        $list = RootScripts::run('archive-read.php', ['list'], self::SCRIPT_TIMEOUT);
        $page = ArchivesView::build($list['code'] === 0 && is_array($list['data']) ? $list['data'] : ['error' => RootScripts::error($list)], time());
        $this->view->pageTitle = 'Relical for Plesk: email archives';
        $this->view->page = $page;
        $this->view->url = pm_Context::getActionUrl('index', 'archives');
        $this->view->backUrl = self::settingsUrl();
        $this->view->mode = 'list';
        $this->view->readError = '';
        $this->view->targets = [];
        $this->view->target = null;
        $this->view->guards = null;
        $this->view->dryRunFound = false;

        $do = (string) $request->getParam('do');
        if ($do === '') {
            return;
        }
        $archive = (string) $request->getParam('archive');
        $row = null;
        foreach ($page['rows'] as $candidate) {
            if ($candidate['archive'] === $archive) {
                $row = $candidate;
            }
        }
        $action = ['adopt' => 'adopt', 'restore' => 'restore-into', 'purge-dry-run' => 'purge-dry-run', 'purge' => 'purge-dry-run'][$do] ?? null;
        if ($row === null || $action === null || !isset($row['actions'][$action])) {
            $this->_status->addMessage('error', $row === null ? 'Archives: there is no held archive with this id.' : sprintf('Archives: that is not offered for the archive %s now.', $row['archive']) . ($action === 'purge-dry-run' ? ' ' . $row['purge']['why'] : ''));
            $this->redirectTo($this->view->url);
            return;
        }
        $this->view->row = $row;
        $this->view->mode = $do;
        $other = (string) $request->getParam('other') === '1';
        $this->view->other = $other;
        $self = $this->view->url . '?' . http_build_query(['archive' => $archive, 'do' => $do], '', '&', PHP_QUERY_RFC3986);
        $this->view->switchUrl = $self . ($other ? '' : '&other=1');

        $form = new pm_Form_Simple();
        $form->setAction($this->view->url);
        foreach (['archive' => $archive, 'do' => $do, 'other' => $other ? '1' : ''] as $name => $value) {
            $form->addElement('hidden', $name, ['value' => $value]);
        }
        $this->view->form = $form;
        match ($do) {
            'adopt' => $this->adoptHeld($page, $row, $form, $other, $self),
            'restore' => $this->restoreHeld($row, $form, $other, $self),
            'purge-dry-run' => $this->purgeDryRunHeld($row, $form, $self),
            default => $this->purgeHeld($row, $form, $self),
        };
    }

    /** The adoption form of a held archive or a duplicate binding (archivesAction). */
    private function adoptHeld(array $page, array $row, pm_Form_Simple $form, bool $other, string $self): void
    {
        $usage = $this->usageDocument();
        $targets = ArchivesView::adoptTargets($page, $row, $usage, $this->ownDomain($row), $other, fn (string $name): ?string => $this->liveGuid($name));
        $this->view->targets = $targets;
        if ($targets === []) {
            return;
        }
        $options = [];
        foreach ($targets as $target) {
            $options[$target['domain']] = $target['label'];
        }
        $form->addElement('select', 'domain', ['label' => 'Adopt into', 'multiOptions' => $options, 'required' => true]);
        $this->accountFields($form, $row, $other || in_array(false, array_column($targets, 'same_account'), true));
        $form->addElement('text', 'confirm', ['label' => 'Type the domain name to confirm', 'required' => true, 'description' => 'The name of the domain chosen above, exactly.']);
        $form->addControlButtons(['sendTitle' => ArchivesView::JOB_LABELS['adopt'], 'cancelLink' => $this->view->url]);
        if (!$this->getRequest()->isPost() || !$form->isValid($this->getRequest()->getPost())) {
            return;
        }
        try {
            $adopt = ArchivesView::adoptFlags($row, $targets, $form->getValues() + ['other_account' => $other ? '1' : '']);
        } catch (InvalidArgumentException $e) {
            $form->getElement('domain')->addError($e->getMessage());
            return;
        }
        $this->startArchiveJobPost('adopt', $adopt['subscription'], $adopt['flags'], $self, (string) $form->getValue('domain'));
    }

    /** The restore of an archive's mail into a mailbox (archivesAction): first the subscription, then the mailboxes. */
    private function restoreHeld(array $row, pm_Form_Simple $form, bool $other, string $self): void
    {
        $targets = ArchivesView::restoreTargets($row, $this->usageDocument(), $other);
        $this->view->targets = $targets;
        $name = (string) $this->getRequest()->getParam('subscription');
        $target = null;
        foreach ($targets as $candidate) {
            if ($candidate['subscription'] === $name) {
                $target = $candidate;
            }
        }
        $this->view->target = $target;
        $this->view->chooseUrl = $self . ($other ? '&other=1' : '') . '&subscription=';
        if ($target === null) {
            return;
        }
        $status = RootScripts::run('archive-read.php', ['held-status', $row['archive']], self::SCRIPT_TIMEOUT);
        $status = $status['code'] === 0 && is_array($status['data']) ? $status['data'] : null;
        try {
            $mailboxes = RestoreRequest::mailboxes(RootScripts::run('restore-read.php', ['mailboxes', Command::domain($target['subscription'])], self::SCRIPT_TIMEOUT)['data']);
        } catch (RuntimeException | InvalidArgumentException $e) {
            $mailboxes = [];
            $this->view->readError = 'The mailboxes of ' . $target['subscription'] . ' could not be read: ' . $e->getMessage();
        }
        $sources = $status === null ? [] : ArchiveRequest::mailboxOptions($status);
        if ($status === null || $sources === [] || $mailboxes === []) {
            if ($this->view->readError === '') {
                $this->view->readError = $status === null ? 'The mailboxes of this archive could not be read.' : ($sources === [] ? 'This archive holds no mailbox.' : 'The subscription has no mailbox to restore into.');
            }
            return;
        }
        $form->addElement('hidden', 'subscription', ['value' => $target['subscription']]);
        $form->addElement('select', 'mbx', ['label' => 'Archived mailbox', 'multiOptions' => $sources, 'required' => true]);
        $form->addElement('select', 'into', ['label' => 'Restore into', 'multiOptions' => array_combine(array_keys($mailboxes), array_keys($mailboxes)), 'required' => true]);
        $form->addElement('checkbox', 'ignore_quota', ['label' => 'Restore even if the mailbox goes over its quota', 'value' => '0']);
        $this->accountFields($form, $row, !$target['same_account']);
        $form->addControlButtons(['sendTitle' => ArchivesView::JOB_LABELS['restore-into'], 'cancelLink' => $this->view->url]);
        if (!$this->getRequest()->isPost() || !$form->isValid($this->getRequest()->getPost())) {
            return;
        }
        try {
            $restore = ArchivesView::restoreFlags($row, $status, $targets, $mailboxes, $form->getValues() + ['other_account' => $other ? '1' : '']);
        } catch (InvalidArgumentException $e) {
            $form->getElement('mbx')->addError($e->getMessage());
            return;
        }
        $this->startArchiveJobPost('restore-into', $restore['subscription'], $restore['flags'], $self, '');
    }

    /** The confirmation of a purge's dry run (archivesAction). */
    private function purgeDryRunHeld(array $row, pm_Form_Simple $form, string $self): void
    {
        $form->addControlButtons(['sendTitle' => ArchivesView::JOB_LABELS['purge-dry-run'], 'cancelLink' => $this->view->url]);
        if ($this->getRequest()->isPost() && $form->isValid($this->getRequest()->getPost())) {
            $this->startArchiveJobPost('purge-dry-run', $row['subscription']['name'], ['--archive', $row['archive']], $self, '');
        }
    }

    /** The purge of a held archive after its dry run (archivesAction): every guard, the typed name, the second tick. */
    private function purgeHeld(array $row, pm_Form_Simple $form, string $self): void
    {
        $after = (string) $this->getRequest()->getParam('after');
        $dryRun = null;
        try {
            $result = RootScripts::run('archive-job.php', [ArchiveJob::RESULT_FLAG, Command::taskId($after)], self::SCRIPT_TIMEOUT);
            $dryRun = ($result['data']['found'] ?? false) === true && is_array($result['data']['record'] ?? null) ? $result['data']['record'] : null;
        } catch (InvalidArgumentException $e) {
            $dryRun = null;
        }
        $result = is_array($dryRun['result'] ?? null) ? $dryRun['result'] : [];
        $guards = ArchivesView::purgeGuards($result);
        $this->view->guards = $guards;
        $this->view->dryRunUrl = $this->view->url . '?' . http_build_query(['archive' => $row['archive'], 'do' => 'purge-dry-run'], '', '&', PHP_QUERY_RFC3986);
        $this->view->dryRunFound = $dryRun !== null && ($dryRun['archive'] ?? null) === $row['archive'] && ($dryRun['kind'] ?? null) === 'purge-dry-run' && ($dryRun['state'] ?? null) === 'done'
            && ArchivesView::dryRunRecent($dryRun, time());
        if (!$this->view->dryRunFound || $guards['blocked']) {
            return;
        }
        $form->addElement('hidden', 'after', ['value' => $after]);
        $form->addElement('text', 'confirm', [
            'label' => 'Type the old domain name to confirm',
            'required' => true,
            'description' => sprintf('Type %s. The archive and all the mail in it are deleted for good.', $row['domain']['name']),
        ]);
        if ($guards['live_match']) {
            $form->addElement('checkbox', 'live_name_ok', [
                'label' => 'Purge although a live domain or account matches it (see the guard above)',
                'value' => '0',
            ]);
        }
        $form->addControlButtons(['sendTitle' => ArchivesView::JOB_LABELS['purge'], 'cancelLink' => $this->view->url]);
        if (!$this->getRequest()->isPost() || !$form->isValid($this->getRequest()->getPost())) {
            return;
        }
        try {
            $flags = ArchivesView::purgeFlags($row, $dryRun, $form->getValues(), time());
        } catch (InvalidArgumentException $e) {
            $form->getElement('confirm')->addError($e->getMessage());
            return;
        }
        $this->startArchiveJobPost('purge', $row['subscription']['name'], $flags, $self, '');
    }

    /**
     * The "different account" fields: when they are needed, the previous
     * account's login, typed again.
     */
    private function accountFields(pm_Form_Simple $form, array $row, bool $needed): void
    {
        if (!$needed) {
            return;
        }
        $form->addElement('text', 'confirm_account', [
            'label' => 'Login of the previous account',
            'description' => sprintf('This archive belonged to the account %s. A target under another account needs that login typed here, and needs the "different account" switch.', $row['account']['login']),
        ]);
    }

    /**
     * The live domain named like a held archive's last domain, for an
     * archive held because its owner changed (its own domain under the new
     * account): its GUID, subscription and owner account as Plesk has them
     * now. Null for any other archive, or when Plesk does not know it.
     *
     * @return ?array{name: string, guid: string, subscription: ?string, account: array{id: string, login: string}}
     */
    private function ownDomain(array $row): ?array
    {
        if ($row['reason'] !== 'owner-changed') {
            return null;
        }
        try {
            $domain = pm_Domain::getByName($row['domain']['name']);
            if ((string) $domain->getName() !== $row['domain']['name']) {
                return null;
            }
            $client = $domain->getClient();

            return [
                'name' => (string) $domain->getName(),
                'guid' => strtolower((string) $domain->getGuid()),
                'subscription' => PleskDomains::subscriptionOfName($row['domain']['name']),
                'account' => ['id' => (string) $client->getId(), 'login' => (string) $client->getLogin()],
            ];
        } catch (Throwable $e) {
            return null;
        }
    }

    /**
     * The GUID Plesk has now for a live domain name (adoption targets,
     * ArchivesView::adoptTargets), or null when Plesk cannot say.
     */
    private function liveGuid(string $name): ?string
    {
        try {
            $domain = pm_Domain::getByName($name);

            return (string) $domain->getName() === $name ? strtolower((string) $domain->getGuid()) : null;
        } catch (Throwable $e) {
            return null;
        }
    }

    /** The core's usage document (archive-read.php usage, cached), or null with the reason shown. @return ?array<mixed> */
    private function usageDocument(): ?array
    {
        $result = RootScripts::run('archive-read.php', ['usage'], self::SCRIPT_TIMEOUT);
        if ($result['code'] === 0 && is_array($result['data'])) {
            return $result['data'];
        }
        $this->view->readError = 'The list of domains and subscriptions could not be read: ' . RootScripts::error($result);

        return null;
    }

    /**
     * Cancels a pending removal grace of a subscription (design 8.2): GET
     * `?id=<subscription id>` asks to confirm, POST sets the mode back to
     * copy as the administrator's override (and locks `mode` when it was
     * the client's choice), through subscription-settings.php.
     */
    public function graceAction()
    {
        $id = $this->subscriptionId();
        if ($id === null) {
            return;
        }
        $page = $this->subscriptionPage($id, true);
        if ($page === null) {
            return;
        }
        $graces = [];
        foreach ($page['view']['domains'] as $row) {
            if (($row['archive']['grace'] ?? null) !== null) {
                $graces[$row['name']] = $row['archive']['grace'];
            }
        }
        $form = new pm_Form_Simple();
        $form->setAction(pm_Context::getActionUrl('index', 'grace'));
        $form->addElement('hidden', 'id', ['value' => $id]);
        $form->addElement('hidden', 'rev', ['value' => (string) $page['view']['rev']]);
        $form->addControlButtons(['sendTitle' => 'Set the mode back to copy', 'cancelLink' => $this->subscriptionUrl($id)]);

        if ($this->getRequest()->isPost()) {
            if ($form->isValid($this->getRequest()->getPost())) {
                $this->cancelGracePost($page, (string) $form->getValue('rev'));
            }
            $this->_helper->json(['redirect' => $this->subscriptionUrl($id)]);
            return;
        }

        $this->view->pageTitle = 'Relical for Plesk: cancel the removal';
        $this->view->subscription = $page['facts']['name'];
        $this->view->graces = $graces;
        $this->view->form = $form;
        $this->view->backUrl = $this->subscriptionUrl($id);
    }

    /** GET: the last 200 lines of the core's log. */
    public function logAction()
    {
        $this->view->pageTitle = 'Relical for Plesk: log';
        $this->view->backUrl = self::settingsUrl();
        $this->view->logPath = Paths::LOG;
        $this->view->lines = [];
        $this->view->logError = '';
        $this->view->logExists = false;

        $result = RootScripts::run('log-tail.php', [], self::SCRIPT_TIMEOUT);
        $data = $result['data'];
        if ($result['code'] !== 0 || !is_array($data) || !is_array($data['lines'] ?? null)) {
            $this->view->logError = RootScripts::error($result);
            return;
        }
        $this->view->logExists = ($data['exists'] ?? false) === true;
        $this->view->lines = array_values(array_filter($data['lines'], 'is_string'));
    }

    // ----- settings -----

    private function settingsForm(): pm_Form_Simple
    {
        $settings = Settings::fromPlesk();
        $retention = $settings->retention();

        $form = new pm_Form_Simple();
        $form->addElement('radio', Settings::SCOPE, [
            'label' => 'Back up',
            'multiOptions' => [
                Coverage::SCOPE_ALL => 'Every subscription',
                Coverage::SCOPE_PLAN_ITEMS => 'Subscriptions whose plan includes a Relical item',
            ],
            'value' => $settings->scope(),
            'required' => true,
        ]);
        $form->addElement('text', Settings::SFTP_HOST, [
            'label' => 'Storage Box host',
            'value' => $settings->sftpHost(),
            'required' => true,
            'description' => 'For example u000000-sub1.your-storagebox.de.',
        ]);
        $form->addElement('text', Settings::SFTP_PORT, [
            'label' => 'SFTP port',
            'value' => (string) $settings->sftpPort(),
            'description' => 'A Storage Box takes SFTP with keys on port 23.',
        ]);
        $form->addElement('text', Settings::SFTP_USER, [
            'label' => 'Storage Box user',
            'value' => $settings->sftpUser(),
            'required' => true,
        ]);
        $form->addElement('text', Settings::SFTP_PATH, [
            'label' => 'Path on the Storage Box',
            'value' => $settings->sftpPath(),
            'description' => 'Each subscription gets its own encrypted repository under this directory.',
        ]);
        $form->addElement('text', Settings::RETENTION_DAILY, ['label' => 'Daily backups kept', 'value' => (string) $retention['daily']]);
        $form->addElement('text', Settings::RETENTION_WEEKLY, ['label' => 'Weekly backups kept', 'value' => (string) $retention['weekly']]);
        $form->addElement('text', Settings::RETENTION_MONTHLY, ['label' => 'Monthly backups kept', 'value' => (string) $retention['monthly']]);
        $form->addElement('text', Settings::BACKUP_TIME, [
            'label' => 'Backup time',
            'value' => $settings->backupTime(),
            'description' => 'HH:MM, server time. The weekly check runs on Sundays twelve hours later.',
        ]);
        $form->addElement('text', Settings::LIMIT_UPLOAD_KIB, [
            'label' => 'Upload limit (KiB/s)',
            'value' => (string) $settings->limitUploadKib(),
            'description' => sprintf('0 for no limit; blank for the default, %d (20 MiB/s).', Settings::DEFAULT_LIMIT_UPLOAD_KIB),
        ]);
        $form->addControlButtons([
            'sendTitle' => 'Save',
            'cancelLink' => pm_Context::getModulesListUrl(),
        ]);

        return $form;
    }

    /**
     * Stores the settings, then has root write the configuration and
     * re-install the timers.
     *
     * @return bool false when a value was refused (the form then carries the errors)
     */
    private function saveSettings(pm_Form_Simple $form): bool
    {
        $values = [];
        foreach (Settings::KEYS as $key) {
            $values[$key] = $form->getValue($key);
        }
        $errors = Settings::errors($values);
        if ($errors !== []) {
            foreach ($errors as $key => $message) {
                $form->getElement($key)->addError(ucfirst($message) . '.');
            }
            return false;
        }

        $previousTime = Settings::fromPlesk()->backupTime();
        $previousHost = Settings::fromPlesk()->sftpHost() . ':' . Settings::fromPlesk()->sftpPort();
        $store = Settings::validated($values);
        foreach ($store as $key => $value) {
            pm_Settings::set($key, $value);
        }
        $this->_status->addMessage('info', 'Settings saved.');

        if ($this->applySettings() && $store[Settings::BACKUP_TIME] !== $previousTime) {
            $this->_status->addMessage('info', sprintf('The nightly backup now starts at %s.', $store[Settings::BACKUP_TIME]));
        }

        if ($store[Settings::SFTP_HOST] . ':' . $store[Settings::SFTP_PORT] !== $previousHost) {
            $this->_status->addMessage('warning', 'The Storage Box changed: check the connection and trust its host key before the next backup.');
        }

        return true;
    }

    /**
     * The email archiving section (design 4.6, level 1; 8.2): the global
     * defaults, what clients may change and within which limits, the hold
     * period, automatic purge and the escrow recipients.
     */
    private function archiveForm(): pm_Form_Simple
    {
        $settings = Settings::fromPlesk();
        $defaults = $settings->archiveDefaults();
        $limits = $settings->clientLimits();

        $form = new pm_Form_Simple();
        $form->addElement('hidden', self::FORM_FIELD, ['value' => self::ARCHIVE_FORM]);
        $form->addElement('select', Settings::ARCHIVE_INTERVAL_HOURS, [
            'label' => 'Archive mail every',
            'multiOptions' => ['24' => '24 hours', '12' => '12 hours', '6' => '6 hours'],
            'value' => (string) $defaults['interval_hours'],
        ]);
        $form->addElement('radio', Settings::ARCHIVE_MODE, [
            'label' => 'Default mode',
            'multiOptions' => [
                'copy' => 'Keep a copy and leave the mail in the mailboxes',
                'copy-delete' => 'Keep a copy and remove mail older than the age below from the mailboxes',
            ],
            'value' => $defaults['mode'],
            'description' => 'Copy and delete needs at least one escrow recipient below.',
        ]);
        $form->addElement('text', Settings::ARCHIVE_AGE_DAYS, [
            'label' => 'Age in days',
            'value' => (string) $defaults['age_days'],
            'description' => 'With copy and delete, mail older than this is removed from the mailboxes once it is archived (30 to 36,500).',
        ]);
        $form->addElement('checkbox', Settings::ARCHIVE_KEEP_FLAGGED, [
            'label' => 'Keep flagged messages in the mailboxes',
            'value' => $defaults['keep_flagged'] ? '1' : '0',
        ]);
        $form->addElement('multiCheckbox', Settings::CLIENT_MAY, [
            'label' => 'Clients may change',
            'multiOptions' => [
                'interval' => 'How often their mail is archived',
                'mode' => 'Copy and delete, with the age',
                'copies' => 'How many backup copies are kept',
                'domain_off' => 'Switching archiving off for a domain',
            ],
            'value' => $limits['client_may'],
        ]);
        $form->addElement('multiCheckbox', Settings::CLIENT_INTERVALS, [
            'label' => 'Intervals clients may choose',
            'multiOptions' => ['24' => '24 hours', '12' => '12 hours', '6' => '6 hours'],
            'value' => array_map('strval', $limits['client_intervals']),
        ]);
        $form->addElement('text', Settings::CLIENT_MIN_AGE_DAYS, [
            'label' => 'Youngest age a client may choose (days)',
            'value' => (string) $limits['client_min_age_days'],
        ]);
        $form->addElement('text', Settings::BACKUP_LAST_MAX, [
            'label' => 'Most backup copies a client may keep',
            'value' => (string) $limits['backup_last_max'],
        ]);
        $form->addElement('text', Settings::ARCHIVE_HOLD_DAYS, [
            'label' => 'Hold period after archiving ends (days)',
            'value' => (string) max($settings->archiveHoldDays(), 0),
            'description' => 'When a domain is no longer archived, its archive is kept this long before it can be purged (30 to 3,650).',
        ]);
        $form->addElement('checkbox', Settings::ARCHIVE_AUTO_PURGE, [
            'label' => 'Purge held archives automatically',
            'value' => $settings->archiveAutoPurge() ? '1' : '0',
            'description' => 'Warning: this permanently deletes every archive whose hold period has ended, with all the mail in it.',
        ]);
        $form->addElement('textarea', Settings::ESCROW_RECIPIENTS, [
            'label' => 'Escrow recipients',
            'value' => implode("\n", $settings->escrowRecipients()),
            'rows' => 3,
            'description' => 'One age1... public key per line. Generate a key pair on your own computer with "relical escrow-keygen" or "age-keygen" and paste only the public key here.',
        ]);
        $form->addControlButtons([
            'sendTitle' => 'Save',
            'cancelLink' => pm_Context::getModulesListUrl(),
        ]);

        return $form;
    }

    /**
     * Stores the email archiving settings, then has root write the
     * configuration (and its mirror) and re-install the timers.
     *
     * @return bool false when a value was refused (the form then carries the errors)
     */
    private function saveArchiveSettings(pm_Form_Simple $form): bool
    {
        $values = [];
        foreach (Settings::ARCHIVE_KEYS as $key) {
            $values[$key] = $form->getValue($key);
        }
        if (Settings::refuseArchiveForm($values, [$form, 'getElement'])) {
            return false;
        }
        foreach (Settings::archiveValidated($values) as $key => $value) {
            pm_Settings::set($key, $value);
        }
        $this->_status->addMessage('info', 'Email archiving settings saved.');
        $this->applySettings();

        return true;
    }

    /**
     * Has root write the configuration and its mirror (write-config.php)
     * and install the timers, after every save.
     *
     * @return bool whether the timers were installed
     */
    private function applySettings(): bool
    {
        $result = RootScripts::run('write-config.php', [], self::SCRIPT_TIMEOUT);
        if ($result['code'] !== 0) {
            $this->_status->addMessage('error', 'The configuration could not be written: ' . RootScripts::error($result));
        }

        // Every save, not only a changed time: installing is idempotent
        // (only a changed unit is restarted), and a failed install is
        // retried by the next save instead of waiting for an upgrade.
        $result = RootScripts::run('install-timers.php', [], self::SCRIPT_TIMEOUT);
        if ($result['code'] !== 0) {
            $this->_status->addMessage('error', 'The timers could not be updated: ' . RootScripts::error($result));

            return false;
        }

        return true;
    }

    // ----- connection -----

    /**
     * @param array{key: string, error: string} $part from overview.php
     * @return array{key: string, error: string}
     */
    private function publicKey(array $part): array
    {
        if ($part['key'] === '') {
            return ['key' => '', 'error' => $part['error'] !== '' ? $part['error'] : 'the public key could not be read'];
        }
        try {
            return ['key' => HostKey::publicKeyLine($part['key']), 'error' => ''];
        } catch (InvalidArgumentException $e) {
            return ['key' => '', 'error' => $e->getMessage()];
        }
    }

    private function trustHostKey(string $fingerprint): void
    {
        try {
            HostKey::fingerprintArg($fingerprint);
        } catch (InvalidArgumentException $e) {
            $this->_status->addMessage('error', $e->getMessage());
            return;
        }
        $result = RootScripts::run('hostkey.php', ['trust', $fingerprint], self::SCRIPT_TIMEOUT);
        if ($result['code'] !== 0) {
            $this->_status->addMessage('error', 'The host key was not pinned: ' . RootScripts::error($result));
            return;
        }
        $this->_status->addMessage('info', sprintf('The host key %s is pinned.', $fingerprint));
        $this->reportProbe();
    }

    private function reportProbe(): void
    {
        $result = RootScripts::run('probe.php', [], self::SCRIPT_TIMEOUT);
        $data = $result['data'];
        if ($result['code'] !== 0 || !is_array($data) || !is_string($data['message'] ?? null)) {
            $this->_status->addMessage('error', 'The connection test could not run: ' . RootScripts::error($result));
            return;
        }
        $ok = ($data['ok'] ?? false) === true;
        $this->_status->addMessage($ok ? 'info' : 'error', $data['message'] . ($ok ? '' : ' Is the public key in the Storage Box\'s authorized_keys?'));
    }

    // ----- status -----

    /**
     * @param array{code: int, stdout: string, stderr: string, timed_out: bool} $call `relical status`, from overview.php
     * @param list<array<string, mixed>> $archives the report's `archives` (Report::fromCli())
     * @return array{rows: list<array<string, mixed>>, error: string}
     */
    private function statusRows(array $call, array $archives): array
    {
        try {
            $rows = Status::rows(Status::parse($call['stdout']), null, $archives);
        } catch (RuntimeException $e) {
            // The core's own error when it printed one, else why the call failed.
            $printed = is_array(json_decode($call['stdout'], true));
            return ['rows' => [], 'error' => $printed ? $e->getMessage() : RootScripts::error($call + ['data' => null])];
        }
        foreach ($rows as &$row) {
            $row['stored'] = Status::bytes($row['stored_bytes']);
            // Not for `_server`, nor for a row the report's archives alone made.
            $row['backup_url'] = $row['can_back_up']
                ? pm_Context::getActionUrl('index', 'backup') . '?subscription=' . rawurlencode($row['subscription'])
                : '';
            $row['adopt_url'] = $row['needs_adopt']
                ? pm_Context::getActionUrl('index', 'adopt') . '?subscription=' . rawurlencode($row['subscription'])
                : '';
            // Every subscription has its archiving page; the Plesk configuration has none.
            $row['manage_url'] = $row['subscription'] !== Paths::SERVER_REPO
                ? pm_Context::getActionUrl('index', 'subscription') . '?name=' . rawurlencode($row['subscription'])
                : '';
        }
        unset($row);

        return ['rows' => $rows, 'error' => ''];
    }

    /** @param array{code: int, data: ?array<mixed>, stdout: string, stderr: string, timed_out: bool} $result */
    private function reportAdopt(string $subscription, array $result): void
    {
        $results = is_array($result['data']) && array_is_list($result['data']) ? $result['data'] : [];
        $ok = $result['code'] === 0 && $results !== [] && ($results[0]['ok'] ?? false) === true;
        if ($ok) {
            $this->_status->addMessage('info', sprintf('The repository of %s is adopted. The next backup uses it.', $subscription));
            return;
        }
        $error = is_string($results[0]['error'] ?? null) && $results[0]['error'] !== '' ? $results[0]['error'] : RootScripts::error($result);
        $this->_status->addMessage('error', sprintf('The repository of %s was not adopted: %s', $subscription, $error));
    }

    /**
     * The key escrow part of the settings page (Status::escrow()), from the
     * state overview.php read; nothing when the state cannot be read.
     *
     * @param array{code: int, stdout: string, stderr: string, timed_out: bool} $call `relical status`, from overview.php
     * @param ?array{name: string, time: string} $record escrow.json, from overview.php
     * @return array{last_verified: ?array{time: string, name: string}, last: ?array{ok: bool, time: string, error: string, note: string}}
     */
    private function escrowSummary(array $call, ?array $record): array
    {
        try {
            $state = Status::parse($call['stdout']);
        } catch (RuntimeException $e) {
            $state = [];
        }

        return Status::escrow($state, $record);
    }

    private function runInProgress(): bool
    {
        $result = RootScripts::run('running.php', [], self::SCRIPT_TIMEOUT);

        return ($result['data']['running'] ?? false) === true;
    }

    // ----- the subscription page -----

    /**
     * The subscription the request names: `id`, or `name` (resolved by
     * Plesk). Null after an error message and a redirect to the settings page.
     */
    private function subscriptionId(): ?string
    {
        $request = $this->getRequest();
        $id = (string) $request->getParam('id');
        $name = (string) $request->getParam('name');
        if ($id === '' && $name !== '' && CoreRules::validDomain($name)) {
            try {
                $id = (string) pm_Domain::getByName($name)->getId();
            } catch (Throwable $e) {
                $id = '';
            }
        }
        try {
            return SubscriptionSettings::id($id);
        } catch (InvalidArgumentException $e) {
            $this->_status->addMessage('error', 'Subscription: there is no subscription ' . ($name !== '' ? $name : 'with this id') . '.');
            $this->redirectTo(self::settingsUrl());

            return null;
        }
    }

    private function subscriptionUrl(string $id): string
    {
        return pm_Context::getActionUrl('index', 'subscription') . '?id=' . rawurlencode($id);
    }

    /**
     * Everything the page shows, read now: Plesk's facts, the settings
     * file, each mail domain's record, and (when $archives) each mail
     * domain's archive status, or only $onlyDomain's, with the last
     * report for the whole page. Null after an error message and a
     * redirect to the settings page.
     *
     * @return ?array{facts: array<string, mixed>, doc: array<string, mixed>, view: array<string, mixed>, settings: Settings, statuses: array<string, array{data: ?array<mixed>, error: string}>}
     */
    private function subscriptionPage(string $id, bool $archives, ?string $onlyDomain = null): ?array
    {
        try {
            $facts = AdminSubscriptionPanel::fromPlesk()->read($id);
            if ($facts === null) {
                throw new RuntimeException(sprintf('there is no subscription with id %s', $id));
            }
            $doc = $this->settingsDoc($id);
        } catch (RuntimeException $e) {
            $this->_status->addMessage('error', 'Subscription: ' . $e->getMessage());
            $this->redirectTo(self::settingsUrl());

            return null;
        }
        $records = [];
        $statuses = [];
        foreach ($facts['domains'] as $domain) {
            if (!$domain['mail']) {
                continue;
            }
            $records[$domain['guid']] = $this->domainRecord($domain['guid']);
            if ($archives && ($onlyDomain === null || $onlyDomain === $domain['name'])) {
                $result = RootScripts::run('archive-read.php', ['status', $facts['name'], $domain['name']], self::SCRIPT_TIMEOUT);
                $statuses[$domain['name']] = $result['code'] === 0 && is_array($result['data'])
                    ? ['data' => $result['data'], 'error' => '']
                    : ['data' => null, 'error' => RootScripts::error($result)];
            }
        }
        // The removal of the last 24 hours is in the last report only
        // (contract 4.4); only the whole page shows it.
        $report = ['available' => false, 'message' => '', 'archives' => []];
        if ($archives && $onlyDomain === null) {
            $call = RootScripts::run('cli.php', ['report'], self::SCRIPT_TIMEOUT);
            $report = Report::fromCli($call['code'], $call['stdout'], $call['stderr']);
        }
        $settings = Settings::fromPlesk();
        $view = AdminSubscriptionView::build($facts, $doc, $records, EffectiveSettings::fromSettings($settings), $settings->clientLimits(), $statuses, $report);

        return ['facts' => $facts, 'doc' => $doc, 'view' => $view, 'settings' => $settings, 'statuses' => $statuses];
    }

    /**
     * The subscription's settings file as root reads it, decoded again as
     * strictly here.
     *
     * @return array<string, mixed>
     * @throws RuntimeException when it cannot be read
     */
    private function settingsDoc(string $id): array
    {
        $result = RootScripts::run('subscription-settings.php', ['get', $id], self::SCRIPT_TIMEOUT);
        $data = $result['data'];
        if ($result['code'] !== 0 || !is_array($data) || !is_bool($data['exists'] ?? null) || !is_array($data['settings'] ?? null)) {
            throw new RuntimeException('the settings of this subscription could not be read: ' . RootScripts::error($result));
        }
        try {
            return $data['exists']
                ? SubscriptionSettings::decode((string) json_encode($data['settings'], JSON_UNESCAPED_SLASHES), $id)
                : SubscriptionSettings::blank($id);
        } catch (InvalidArgumentException $e) {
            throw new RuntimeException('the settings of this subscription could not be read: ' . $e->getMessage());
        }
    }

    /** @return array{record: ?array<string, mixed>, error: string} */
    private function domainRecord(string $guid): array
    {
        $result = RootScripts::run('subscription-settings.php', ['get-domain', $guid], self::SCRIPT_TIMEOUT);
        $data = $result['data'];
        if ($result['code'] !== 0 || !is_array($data) || !is_bool($data['exists'] ?? null) || !is_array($data['record'] ?? null)) {
            return ['record' => null, 'error' => RootScripts::error($result)];
        }
        try {
            return ['record' => $data['exists'] ? DomainSettings::decode((string) json_encode($data['record'], JSON_UNESCAPED_SLASHES), $guid) : DomainSettings::blank($guid), 'error' => ''];
        } catch (InvalidArgumentException $e) {
            return ['record' => null, 'error' => $e->getMessage()];
        }
    }

    /** The domains table's form: one switch per domain whose record can be read. */
    private function switchesForm(array $page): ?pm_Form_Simple
    {
        $form = new pm_Form_Simple();
        $form->setAction($this->subscriptionUrl($page['facts']['id']));
        $form->addElement('hidden', self::FORM_FIELD, ['value' => self::SWITCHES_FORM]);
        $any = false;
        foreach ($page['view']['domains'] as $row) {
            if ($row['switch'] === null) {
                continue;
            }
            $any = true;
            $n = $row['index'];
            $form->addElement('hidden', 'guid_' . $n, ['value' => $row['guid']]);
            $form->addElement('hidden', 'rev_' . $n, ['value' => (string) $row['rev']]);
            $form->addElement('select', 'switch_' . $n, [
                'label' => $row['name'],
                'multiOptions' => AdminSubscriptionView::SWITCHES,
                'value' => $row['switch'],
                'description' => $row['result'],
            ]);
        }
        if (!$any) {
            return null;
        }
        $form->addControlButtons(['sendTitle' => 'Save switches', 'cancelLink' => self::settingsUrl()]);

        return $form;
    }

    /** The settings table's form: overrides, locks and the freeze (the administrator's section of the file). */
    private function subscriptionSettingsForm(array $page): pm_Form_Simple
    {
        $admin = $page['doc']['admin'];
        $retention = $admin['backup_retention'];
        $form = new pm_Form_Simple();
        $form->setAction($this->subscriptionUrl($page['facts']['id']));
        $form->addElement('hidden', self::FORM_FIELD, ['value' => self::SETTINGS_FORM]);
        $form->addElement('hidden', 'rev', ['value' => (string) $page['doc']['rev']]);
        $form->addElement('select', 'override_mode', [
            'label' => 'Mode',
            'multiOptions' => ['' => 'No override', 'copy' => 'Copy: leave the mail in the mailboxes', 'copy-delete' => 'Copy and delete: remove mail older than the age once it is archived'],
            'value' => (string) $admin['mode'],
        ]);
        $form->addElement('text', 'override_age_days', [
            'label' => 'Age in days',
            'value' => $admin['age_days'] === null ? '' : (string) $admin['age_days'],
            'description' => sprintf('Blank for no override; %d to %d.', SubscriptionSettings::AGE_MIN, SubscriptionSettings::AGE_MAX),
        ]);
        $form->addElement('select', 'override_interval_hours', [
            'label' => 'Archive mail every',
            'multiOptions' => ['' => 'No override', '24' => '24 hours', '12' => '12 hours', '6' => '6 hours'],
            'value' => $admin['interval_hours'] === null ? '' : (string) $admin['interval_hours'],
        ]);
        $form->addElement('select', 'override_keep_flagged', [
            'label' => 'Flagged messages',
            'multiOptions' => ['' => 'No override', '1' => 'Kept in the mailboxes', '0' => 'Removed with the rest'],
            'value' => $admin['keep_flagged'] === null ? '' : ($admin['keep_flagged'] ? '1' : '0'),
        ]);
        foreach (['daily' => 'Daily backups kept', 'weekly' => 'Weekly backups kept', 'monthly' => 'Monthly backups kept', 'last' => 'Latest backups kept'] as $key => $label) {
            $form->addElement('text', 'retention_' . $key, [
                'label' => $label,
                'value' => $retention === null ? '' : (string) $retention[$key],
                'description' => $key === 'daily' ? 'All four blank: the server\'s retention, or the client\'s choice where allowed.' : '',
            ]);
        }
        $form->addElement('multiCheckbox', 'locks', [
            'label' => 'The client may not change',
            'multiOptions' => AdminSubscriptionView::LOCK_LABELS,
            'value' => $admin['locks'],
        ]);
        $form->addElement('checkbox', 'frozen', [
            'label' => 'Freeze archiving of every domain of this subscription',
            'value' => $admin['frozen'] ? '1' : '0',
            'description' => 'A frozen archive copies and removes nothing; archiving resumes where it stopped when the freeze is lifted.',
        ]);
        $form->addControlButtons(['sendTitle' => 'Save settings', 'cancelLink' => self::settingsUrl()]);

        return $form;
    }

    /** The panel login acting, as the root scripts take it. */
    private function actor(): string
    {
        return Command::actor((string) pm_Session::getClient()->getLogin());
    }

    /** Writes each changed switch (POST only). */
    private function saveSwitchesPost(array $page, array $post): void
    {
        try {
            $actor = $this->actor();
            $changes = AdminSubscriptionView::switchChanges($page['view']['domains'], $post);
        } catch (InvalidArgumentException $e) {
            $this->_status->addMessage('error', 'Switches: ' . $e->getMessage());
            return;
        }
        if ($changes === []) {
            $this->_status->addMessage('info', 'No switch was changed.');
            return;
        }
        foreach ($changes as $change) {
            $result = RootScripts::run('subscription-settings.php', ['set-admin-domain', $change['guid'], $actor, $change['payload']], self::SCRIPT_TIMEOUT);
            if ($result['code'] === 0) {
                $this->_status->addMessage('info', sprintf('The archiving switch of %s is saved. It takes effect at the next archive run, within the hour.', $change['name']));
            } else {
                $this->_status->addMessage('error', sprintf('The archiving switch of %s was not saved: %s', $change['name'], RootScripts::error($result)));
            }
        }
    }

    /**
     * Writes the administrator's section (POST only).
     *
     * @return bool false when a value was refused (the form then carries the errors)
     */
    private function saveSubscriptionSettingsPost(array $page, pm_Form_Simple $form): bool
    {
        $values = $form->getValues();
        $values['locks'] = is_array($values['locks'] ?? null) ? $values['locks'] : [];
        $out = AdminSubscriptionView::adminPayload($page['doc'], $values, $page['settings']->escrowRecipients() !== []);
        if ($out['errors'] !== []) {
            foreach ($out['errors'] as $field => $message) {
                $form->getElement($field)->addError(ucfirst($message) . '.');
            }
            return false;
        }
        try {
            $actor = $this->actor();
        } catch (InvalidArgumentException $e) {
            $this->_status->addMessage('error', 'Settings: ' . $e->getMessage());
            return true;
        }
        $result = RootScripts::run('subscription-settings.php', ['set-admin', $page['facts']['id'], $actor, (string) json_encode($out['payload'], JSON_UNESCAPED_SLASHES)], self::SCRIPT_TIMEOUT);
        if ($result['code'] === 0) {
            $this->_status->addMessage('info', 'The settings of this subscription are saved. They take effect at the next archive run, within the hour.');
        } else {
            $this->_status->addMessage('error', 'The settings were not saved: ' . RootScripts::error($result));
        }

        return true;
    }

    /**
     * Starts a job (POST only): `--check` first, as the detached start's
     * own refusal would only reach its start log, then the detached start,
     * then its status page. A refused reason is a field error of $form.
     */
    private function startJobPost(array $page, array $row, string $kind, string $alarm, string $reason, ?array $dryRun, pm_Form_Simple $form): void
    {
        try {
            $actor = $this->actor();
            $flags = AdminSubscriptionView::jobFlags($row, $kind, ['alarm' => $alarm, 'reason' => $reason], $dryRun);
        } catch (InvalidArgumentException $e) {
            if ($kind === 'ack' && $form->getElement('reason') !== null) {
                $form->getElement('reason')->addError(ucfirst($e->getMessage()) . '.');
                return;
            }
            $this->_status->addMessage('error', $e->getMessage());
            $this->_helper->json(['redirect' => $this->subscriptionUrl($page['facts']['id'])]);
            return;
        }
        $job = ArchiveJob::newId(time(), random_bytes(3));
        $args = array_merge([$job, $kind, $page['facts']['name'], $actor], $flags);
        $check = RootScripts::run('archive-job.php', array_merge([ArchiveJob::CHECK_FLAG], $args), self::SCRIPT_TIMEOUT);
        $error = ArchiveJob::startError($check, true);
        if ($error === null && !RootScripts::startJobInBackground($args, JobStartLog::fromPlesk())) {
            $error = ArchiveJob::CANNOT_START;
        }
        if ($error !== null) {
            $this->_status->addMessage('error', $error);
            $this->_helper->json(['redirect' => $this->subscriptionUrl($page['facts']['id'])]);
            return;
        }
        // The domain goes along for the link to the run after a dry run (a
        // repair's record names its archive, not its domain); the job page
        // checks it again like any other request.
        $this->_helper->json(['redirect' => pm_Context::getActionUrl('index', 'job-status') . '?' . http_build_query(['job' => $job, 'domain' => $row['name']], '', '&', PHP_QUERY_RFC3986)]);
    }

    /**
     * Starts a job of the clean-up or the archives page (POST only), whose
     * flags Cleanup or ArchivesView built from what the page offers now:
     * `--check` first, then the detached start, then its status page; back
     * to $back with the error when it was not started.
     *
     * @param list<string> $flags
     */
    private function startArchiveJobPost(string $kind, string $subscription, array $flags, string $back, string $domain): void
    {
        try {
            $actor = $this->actor();
            Command::domain($subscription);
        } catch (InvalidArgumentException $e) {
            $this->_status->addMessage('error', $e->getMessage());
            $this->_helper->json(['redirect' => $back]);
            return;
        }
        $job = ArchiveJob::newId(time(), random_bytes(3));
        $args = array_merge([$job, $kind, $subscription, $actor], $flags);
        $check = RootScripts::run('archive-job.php', array_merge([ArchiveJob::CHECK_FLAG], $args), self::SCRIPT_TIMEOUT);
        $error = ArchiveJob::startError($check, true);
        if ($error === null && !RootScripts::startJobInBackground($args, JobStartLog::fromPlesk())) {
            $error = ArchiveJob::CANNOT_START;
        }
        if ($error !== null) {
            $this->_status->addMessage('error', $error);
            $this->_helper->json(['redirect' => $back]);
            return;
        }
        $this->_helper->json(['redirect' => pm_Context::getActionUrl('index', 'job-status') . '?' . http_build_query(['job' => $job, 'domain' => $domain], '', '&', PHP_QUERY_RFC3986)]);
    }

    /** Sets the mode back to copy (POST only). */
    private function cancelGracePost(array $page, string $rev): void
    {
        try {
            $actor = $this->actor();
        } catch (InvalidArgumentException $e) {
            $this->_status->addMessage('error', 'Cancel: ' . $e->getMessage());
            return;
        }
        $payload = AdminSubscriptionView::graceCancelPayload($page['doc'], EffectiveSettings::fromSettings($page['settings']));
        $payload['rev'] = ctype_digit($rev) ? (int) $rev : -1;
        $result = RootScripts::run('subscription-settings.php', ['set-admin', $page['facts']['id'], $actor, (string) json_encode($payload, JSON_UNESCAPED_SLASHES)], self::SCRIPT_TIMEOUT);
        if ($result['code'] === 0) {
            $this->_status->addMessage('info', 'The mode of this subscription is back to copy. The next archive run removes nothing from the mailboxes.');
        } else {
            $this->_status->addMessage('error', 'The mode was not changed: ' . RootScripts::error($result));
        }
    }

    /** Leaves the page for $url: Plesk's JSON answer to a form's POST, a redirect for a GET. */
    private function redirectTo(string $url): void
    {
        if ($this->getRequest()->isPost()) {
            $this->_helper->json(['redirect' => $url]);
            return;
        }
        $this->_helper->viewRenderer->setNoRender(true);
        $this->_redirect($url, ['prependBase' => false]);
    }

    /**
     * How long Overview waits for the report: it loads the inventory (Overview::REPORT_TIMEOUT) and starts PHP first.
     * A method, not a constant: a controller's constants are evaluated
     * when Plesk creates it, before init() loads the autoloader.
     */
    private static function reportTimeout(): float
    {
        return Overview::REPORT_TIMEOUT + 8.0;
    }
}
