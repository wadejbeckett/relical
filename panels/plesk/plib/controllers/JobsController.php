<?php

declare(strict_types=1);

use Noiz\Relical\BackupJobRules;
use Noiz\Relical\BackupJobsView;
use Noiz\Relical\Command;
use Noiz\Relical\DestinationsView;
use Noiz\Relical\Overview;
use Noiz\Relical\RootScripts;
use Noiz\Relical\Tabs;

/**
 * The Jobs tab (CONTENT s-jobs), Add job (s-job-add) and the page of one
 * job with Run now (CONTENT "The page of one job").
 *
 * Administrators only. Like IndexController, it never runs relical,
 * restic or ssh itself: the job records are read and written by root
 * through jobs.php, the destinations through destinations.php, the
 * results through the core's report (cli.php) and the run locks through
 * running.php; Run now has job-run.php start the core's `backup --job` as
 * root in its own transient systemd unit (RootScripts::startBackupJob). Every change is a POST through a
 * pm_Form (with Plesk's forgery token), answered with a JSON redirect;
 * GET pages only read.
 */
class JobsController extends pm_Controller_Action
{
    /** How long the screens wait for a root script. */
    private const SCRIPT_TIMEOUT = 60.0;

    /** After Run now, how often and how long the page waits to see the run hold its lock. */
    private const START_POLLS = 6;
    private const START_POLL_MICROSECONDS = 500000;

    public function init()
    {
        parent::init();

        if (!pm_Session::getClient()->isAdmin()) {
            throw new pm_Exception('Permission denied');
        }

        require_once __DIR__ . '/../library/autoload.php';

        $this->view->pageTitle = 'Relical for Plesk';
    }

    /** The Jobs tab: Add job and the list of jobs, or the line of a server with none. */
    public function indexAction()
    {
        $this->view->tabs = Tabs::admin('jobs', static fn (string $controller, string $action): string => pm_Context::getActionUrl($controller, $action));
        $this->view->zone = self::zoneLine();
        $this->view->addUrl = pm_Context::getActionUrl('jobs', 'add');
        $this->view->destinationAddUrl = pm_Context::getActionUrl('index', 'destination-add');
        $this->view->rows = [];
        $this->view->error = '';
        $this->view->resultsMessage = '';

        $jobs = $this->records();
        if (is_string($jobs)) {
            $this->view->error = $jobs;
            return;
        }
        if ($jobs === []) {
            return;
        }
        $results = $this->results();
        $this->view->resultsMessage = $results['message'];
        $this->view->rows = BackupJobsView::rows($jobs, $this->destinationNames(), $results, $this->locks(), [$this, 'jobUrl'], self::zone());
    }

    /**
     * Add job. GET: the blank job's form, or "This version runs one job."
     * when the one job exists. POST: jobs.php stores the job and writes the
     * configuration; a refused field keeps the form as typed with its
     * message under the field, and nothing is stored.
     */
    public function addAction()
    {
        $destinations = $this->destinationNames();
        $form = $this->addForm($destinations);
        if ($this->getRequest()->isPost()) {
            if ($form->isValid($this->getRequest()->getPost()) && $this->saveNewJob($form, $destinations)) {
                $this->_helper->json(['redirect' => pm_Context::getActionUrl('jobs', 'index')]);
                return;
            }
        }
        $jobs = $this->records();
        $this->view->pageTitle = BackupJobsView::ADD_JOB;
        $this->view->zone = self::zoneLine();
        $this->view->oneJob = is_array($jobs) && count($jobs) >= BackupJobRules::MAX_JOBS ? BackupJobRules::ONE_JOB : '';
        $this->view->error = is_string($jobs) ? $jobs : '';
        $this->view->plainRows = BackupJobsView::plainRows(self::subscriptionCount());
        $this->view->g13 = BackupJobsView::g13Line(BackupJobRules::DEFAULT_KEEP);
        $this->view->form = $form;
        $this->view->backUrl = pm_Context::getActionUrl('jobs', 'index');
    }

    /**
     * The page of one job (`?id=j1`): its facts, Run now, and its form, in
     * which only the name can change (Save keeps it on this page).
     */
    public function editAction()
    {
        $id = $this->jobIdParam((string) $this->getRequest()->getParam('id'));
        $record = $this->record($id);
        $form = $this->nameForm($record);
        if ($this->getRequest()->isPost()) {
            if ($form->isValid($this->getRequest()->getPost()) && $this->saveName($form, $record)) {
                $this->_helper->json(['redirect' => $this->jobUrl($id)]);
                return;
            }
        }
        $destinations = $this->destinationNames();
        $results = $this->results();
        $facts = BackupJobsView::facts($record, $results, $this->locks(), self::zone());

        // The name holds no "<" or ">" (BackupJobRules), so it is safe whether Plesk escapes the title or not.
        $this->view->pageTitle = (string) $record['name'];
        $this->view->zone = self::zoneLine();
        $this->view->facts = $facts;
        $this->view->resultsMessage = $results['message'];
        $this->view->savedRows = BackupJobsView::savedRows($record, $destinations, self::subscriptionCount());
        $this->view->form = $form;
        // Run now is markup of the page (one Plesk form on a page): it posts here.
        $this->view->runUrl = pm_Context::getActionUrl('jobs', 'run');
        $this->view->jobId = $id;
        $this->view->logUrl = pm_Context::getActionUrl('index', 'log');
        $this->view->refreshSeconds = $facts['refresh_seconds'];
        $this->view->refreshUrl = $this->jobUrl($id);
    }

    /**
     * Run now (POST only): BackupJobsView::runNow() decides. With Plesk's
     * form token valid and no run holding the job's lock or relical.lock,
     * job-run.php starts the job's backup as root in its own transient
     * unit (RootScripts::startBackupJob); then back to the job's page,
     * which shows Running once the run holds its lock. The job page's
     * Run now posts as a plain form and is sent back with an HTTP
     * redirect; a post made as Plesk's forms make it (XMLHttpRequest) is
     * answered with the JSON redirect. A GET only goes to the job's page.
     */
    public function runAction()
    {
        $request = $this->getRequest();
        $id = $this->jobIdParam((string) $request->getParam(BackupJobsView::RUN_ELEMENT, $request->getParam('id')));
        if (!$request->isPost()) {
            $this->_helper->viewRenderer->setNoRender(true);
            $this->_redirect($this->jobUrl($id), ['prependBase' => false]);
            return;
        }
        $form = $this->runForm($id);
        $name = (string) $this->record($id)['name'];
        $decision = BackupJobsView::runNow(
            $form->isValid($request->getPost()),
            $id,
            $name,
            fn (): array => $this->locks(),
            static fn (): ?string => RootScripts::startBackupJob($id)
        );
        if ($decision['level'] !== '') {
            $this->_status->addMessage($decision['level'], $decision['message']);
        }
        if ($decision['started']) {
            $this->waitForStart($id);
        }
        if (!$request->isXmlHttpRequest()) {
            $this->_helper->viewRenderer->setNoRender(true);
            $this->_redirect($this->jobUrl($id), ['prependBase' => false]);
            return;
        }
        $this->_helper->json(['redirect' => $this->jobUrl($id)]);
    }

    /** A job's page. Public for BackupJobsView::rows(). */
    public function jobUrl(string $id): string
    {
        return pm_Context::getActionUrl('jobs', 'edit') . '?' . http_build_query(['id' => $id], '', '&', PHP_QUERY_RFC3986);
    }

    // ----- forms -----

    /** @param array<string, string> $destinations */
    private function addForm(array $destinations): pm_Form_Simple
    {
        $form = new pm_Form_Simple();
        foreach (BackupJobsView::addFields($destinations) as $field) {
            $options = ['label' => $field['label'], 'value' => $field['value'], 'required' => $field['required']] + $field['attributes'];
            if ($field['required']) {
                // The refusal under the field is GENERIC-JOB 2.6's (BackupJobRules), not Zend's.
                $options['autoInsertNotEmptyValidator'] = false;
            }
            if ($field['type'] === 'multiCheckbox') {
                // Nothing ticked posts no value, which Zend's InArray would
                // refuse in its own words; BackupJobsView::posted() keeps only
                // the offered ticks and BackupJobRules refuses an empty Back up.
                $options['registerInArrayValidator'] = false;
            }
            if ($field['options'] !== []) {
                $options['multiOptions'] = $field['options'];
            }
            if ($field['description'] !== '') {
                $options['description'] = $field['description'];
            }
            $form->addElement($field['type'], $field['name'], $options);
        }
        $form->addControlButtons([
            'sendTitle' => 'Save',
            'cancelLink' => pm_Context::getActionUrl('jobs', 'index'),
        ]);

        return $form;
    }

    /** @param array<string, mixed> $record */
    private function nameForm(array $record): pm_Form_Simple
    {
        $form = new pm_Form_Simple();
        $form->addElement('text', BackupJobsView::ELEMENTS['name'], [
            'label' => 'Name',
            'value' => (string) $record['name'],
            'required' => true,
            'autoInsertNotEmptyValidator' => false,
        ]);
        $form->addElement('hidden', BackupJobsView::REV_ELEMENT, ['value' => (string) $record['rev']]);
        $form->addControlButtons([
            'sendTitle' => 'Save',
            'cancelLink' => pm_Context::getActionUrl('jobs', 'index'),
        ]);

        return $form;
    }

    /**
     * Run now's fields as Plesk's form checks them (its forgery token among
     * them). The page draws its own markup for them (jobs/edit.phtml), so
     * this form is only validated, never drawn.
     */
    private function runForm(string $id): pm_Form_Simple
    {
        $form = new pm_Form_Simple();
        $form->setAction(pm_Context::getActionUrl('jobs', 'run'));
        $form->addElement('hidden', BackupJobsView::RUN_ELEMENT, ['value' => $id]);
        $form->addControlButtons([
            'sendTitle' => BackupJobsView::RUN_NOW,
            'cancelLink' => pm_Context::getActionUrl('jobs', 'index'),
            'cancelHidden' => true,
            'hideLegend' => true,
        ]);

        return $form;
    }

    /**
     * Has root store the new job (jobs.php add). A refused field gets its
     * message under it; nothing is stored.
     *
     * @param array<string, string> $destinations
     * @return bool whether it was stored
     */
    private function saveNewJob(pm_Form_Simple $form, array $destinations): bool
    {
        $posted = BackupJobsView::posted([$form, 'getValue']);
        try {
            $errors = BackupJobRules::errors($posted, array_keys($destinations));
            $payload = BackupJobsView::addPayload($posted);
        } catch (Throwable $e) {
            $this->refuse($form, BackupJobsView::ELEMENTS['name'], ucfirst($e->getMessage()) . '.');
            return false;
        }
        if ($errors !== []) {
            $this->addErrors($form, BackupJobsView::errorElements($errors, $posted['keep']));
            return false;
        }
        $result = RootScripts::run('jobs.php', ['add', $this->actor(), $payload], self::SCRIPT_TIMEOUT);

        return $this->stored($form, $result, $posted['keep']);
    }

    /**
     * Has root rename the job (jobs.php set), from the revision the page
     * was built from.
     *
     * @param array<string, mixed> $record
     */
    private function saveName(pm_Form_Simple $form, array $record): bool
    {
        $name = (string) $form->getValue(BackupJobsView::ELEMENTS['name']);
        $rev = (int) $form->getValue(BackupJobsView::REV_ELEMENT);
        try {
            $payload = BackupJobsView::setPayload($rev, $name);
        } catch (Throwable $e) {
            $this->refuse($form, BackupJobsView::ELEMENTS['name'], ucfirst($e->getMessage()) . '.');
            return false;
        }
        $result = RootScripts::run('jobs.php', ['set', (string) $record['id'], $this->actor(), $payload], self::SCRIPT_TIMEOUT);

        return $this->stored($form, $result, []);
    }

    /**
     * jobs.php's answer to add or set: stored ("Job (name) saved"), refused
     * under its fields, or refused or failed as a whole (under Name, and as
     * a message).
     *
     * @param array{code: int, data: ?array<mixed>, stdout: string, stderr: string, timed_out: bool} $result
     * @param array<string, string> $keep the posted Keep counts
     */
    private function stored(pm_Form_Simple $form, array $result, array $keep): bool
    {
        $data = $result['data'];
        if ($result['code'] !== 0 || !is_array($data)) {
            $this->refuse($form, BackupJobsView::ELEMENTS['name'], DestinationsView::refusal(RootScripts::error($result)) . (str_ends_with(RootScripts::error($result), '.') ? '' : '.'));
            return false;
        }
        if (($data['ok'] ?? false) !== true) {
            $errors = is_array($data['errors'] ?? null) ? array_filter($data['errors'], 'is_string') : [];
            $this->addErrors($form, $errors !== [] ? BackupJobsView::errorElements($errors, $keep) : [BackupJobsView::ELEMENTS['name'] => (string) ($data['message'] ?? 'Not saved.')]);
            return false;
        }
        $this->_status->addMessage('info', BackupJobsView::saved((string) ($data['record']['name'] ?? '')));

        return true;
    }

    /** @param array<string, string> $errors element name => message */
    private function addErrors(pm_Form_Simple $form, array $errors): void
    {
        foreach ($errors as $element => $message) {
            $form->getElement($element)->addError($message);
        }
    }

    private function refuse(pm_Form_Simple $form, string $element, string $message): void
    {
        $form->getElement($element)->addError($message);
        $this->_status->addMessage('error', $message);
    }

    // ----- what the pages read -----

    /**
     * Every job record, or the message why they could not be read.
     *
     * @return list<array<string, mixed>>|string
     */
    private function records(): array|string
    {
        $result = RootScripts::run('jobs.php', ['list'], self::SCRIPT_TIMEOUT);
        if ($result['code'] !== 0 || !is_array($result['data']['jobs'] ?? null)) {
            return 'The jobs could not be read: ' . RootScripts::error($result);
        }

        return array_values(array_filter($result['data']['jobs'], 'is_array'));
    }

    /** @return array<string, mixed> one job's record; a page error when there is none */
    private function record(string $id): array
    {
        $result = RootScripts::run('jobs.php', ['get', $id], self::SCRIPT_TIMEOUT);
        if ($result['code'] !== 0 || !is_array($result['data']['record'] ?? null)) {
            throw new pm_Exception('The job could not be read: ' . RootScripts::error($result));
        }

        return $result['data']['record'];
    }

    /**
     * The destination records' names by id; none when they cannot be read
     * (Add job then offers no destination, and a list shows the id).
     *
     * @return array<string, string>
     */
    private function destinationNames(): array
    {
        $result = RootScripts::run('destinations.php', ['list'], self::SCRIPT_TIMEOUT);
        $names = [];
        foreach (is_array($result['data']['destinations'] ?? null) ? $result['data']['destinations'] : [] as $record) {
            if (is_array($record) && is_string($record['id'] ?? null) && is_string($record['name'] ?? null)) {
                $names[$record['id']] = $record['name'];
            }
        }
        uasort($names, 'strnatcasecmp');

        return $names;
    }

    /** @return array{available: bool, message: string, jobs: array<string, array<string, mixed>>} */
    private function results(): array
    {
        $result = RootScripts::run('cli.php', ['report'], self::reportTimeout());

        return BackupJobsView::results($result['code'], $result['stdout'], $result['timed_out']);
    }

    /** @return array{known: bool, running: bool, jobs: list<string>, message: string} */
    private function locks(): array
    {
        $result = RootScripts::run('running.php', [], self::SCRIPT_TIMEOUT);

        return BackupJobsView::locks($result['code'] === 0 ? $result['data'] : null, RootScripts::error($result));
    }

    /** Waits a little for the run just started to hold its lock, so the page it goes to says Running. */
    private function waitForStart(string $id): void
    {
        for ($i = 0; $i < self::START_POLLS; $i++) {
            usleep(self::START_POLL_MICROSECONDS);
            $locks = $this->locks();
            if (!$locks['known'] || BackupJobsView::busy($id, $locks) !== null) {
                return;
            }
        }
    }

    /**
     * The subscriptions on this server (The whole server's count): the
     * main domains of every subscription, or null when Plesk cannot say.
     */
    private static function subscriptionCount(): ?int
    {
        try {
            return count(pm_Domain::getAllDomains(true));
        } catch (Throwable $e) {
            return null;
        }
    }

    private function jobIdParam(string $id): string
    {
        try {
            return BackupJobRules::id($id);
        } catch (InvalidArgumentException $e) {
            throw new pm_Exception('There is no such job.');
        }
    }

    private function actor(): string
    {
        return Command::actor((string) pm_Session::getClient()->getLogin());
    }

    private static function zone(): DateTimeZone
    {
        return new DateTimeZone(date_default_timezone_get());
    }

    private static function zoneLine(): string
    {
        return DestinationsView::zoneLine(self::zone(), new DateTimeImmutable('now'));
    }

    /**
     * How long the report may take: it loads the inventory (Overview::REPORT_TIMEOUT) and starts PHP first.
     * A method, not a constant: a controller's constants are evaluated
     * when Plesk creates it, before init() loads the autoloader.
     */
    private static function reportTimeout(): float
    {
        return Overview::REPORT_TIMEOUT + 8.0;
    }
}
