<?php

declare(strict_types=1);

use Noiz\Relical\Command;
use Noiz\Relical\ConfigWriter;
use Noiz\Relical\PleskDomains;
use Noiz\Relical\RestoreAccess;
use Noiz\Relical\RestoreFlow;
use Noiz\Relical\RestoreRecord;
use Noiz\Relical\RestoreRequest;
use Noiz\Relical\RootScripts;
use Noiz\Relical\Settings;
use Noiz\Relical\Status;

/**
 * The customer's restore screens, opened from the "Backups" button on a
 * subscription: the restore points, then a restore of mail into a new IMAP
 * folder, of website files into `restored-<date>-<id>/` in the
 * subscription's home directory, or of a database as an `.sql` file in the
 * same kind of folder. Nothing live is ever changed.
 *
 * Every request is bound to the viewer's own subscription before anything
 * else happens (RestoreAccess, from the `dom_id` or `site_id` the button
 * passes): a domain the viewer cannot access is refused with "Permission
 * denied"; a subscription whose plan does not include Relical gets a plain
 * page that says so. The subscription comes from the domain, never from
 * the form, and `_server` (the Plesk configuration) is never reachable.
 *
 * Like the administrator screens, the controller never runs relical or
 * restic itself: it reads through `restore-read.php` (cached, one read per
 * subscription at a time) and starts a restore detached through
 * `restore-run.php` (one per subscription, two on the server), which
 * records the outcome; the status page
 * reads that record (`restore-result.php`) and reloads itself with a meta
 * refresh until the restore has finished. No JavaScript of its own.
 *
 * An administrator also restores mail, website files and databases from
 * a backup job (contract 0.4.0, "Reading a job"; SCREENS-3 9): the
 * restore points page offers the jobs that cover the subscription, read as root
 * (`restore-read.php jobs`), and the job is taken only from that list
 * (RestoreRequest::job), never as the request names it; every read and
 * restore of the page then names it, and restore-run.php checks it again
 * as root. A customer gets the 0.3.0 pages: no job is read, offered or
 * passed on. An administrator's pages always read the job list; with no
 * job covering the subscription they are the 0.3.0 pages, unless that
 * read fails and the restore points page says so.
 *
 * With a job chosen that backs up Plesk configuration, an administrator
 * also saves the subscription's Plesk configuration from one of its
 * restore points as a file on the server (configAction, SCREENS-4 7): it
 * is never applied, and a customer never reaches it (rule 26). The jobs
 * a subscription left stay on the job choice (SCREENS-4 8b).
 *
 * Without the nightly backup (no 0.3.0 settings, and no 0.3.0 destination
 * in the config.json in force, which `restore-read.php jobs` reports: a
 * reinstall without settings keeps the old one in force) there are no
 * 0.3.0 copies to show: a subscription no job covers, and every
 * subscription for a customer, get the plain page "Backups"
 * (RestoreFlow::backups(), decided right after the gate, before anything
 * reads restore points or mailboxes) instead of the core's error.
 */
class RestoreController extends pm_Controller_Action
{
    /** How long the screens wait for a root script (snapshots and ls read the Storage Box). */
    private const SCRIPT_TIMEOUT = 60.0;

    /** Seconds between reloads of the status page while a restore runs. */
    private const REFRESH_SECONDS = 5;

    private RestoreAccess $access;
    private int $domainId = 0;

    /** The jobs that cover the subscription, as restore-read.php listed them (an administrator's only). @var array<string, array{name: string, sources: list<string>}> */
    private array $jobs = [];

    /** The job whose copies the page reads, from $jobs; '' for the copies without a job. */
    private string $job = '';

    /**
     * The job a status page carries on to its links, as its URL named it
     * (RestoreRequest::statusJob(): an administrator's, of a job's form;
     * '' for the copies without a job); null when there is none. It
     * reads nothing: the restore points page that Back opens checks it.
     */
    private ?string $statusJob = null;

    /**
     * RestoreFlow::backups() of this action: its decision, and the job list
     * read for it (an administrator's), which the page then uses. init()
     * sets its starting value: a default here would read RestoreFlow
     * before the autoloader is loaded (ControllerConstantsTest).
     *
     * @var array{decision: string, jobs: array<string, array{name: string, sources: list<string>}>, error: string}
     */
    private array $reads;

    public function init()
    {
        parent::init();

        require_once __DIR__ . '/../library/autoload.php';

        $this->reads = ['decision' => RestoreFlow::PROCEED, 'jobs' => [], 'error' => ''];
        $params = $this->getRequest()->getParams();
        $this->domainId = PleskDomains::domainId($params);
        $this->access = PleskDomains::access($params);
        if (!$this->access->allowed() && $this->access->refusal() !== RestoreAccess::NOT_COVERED) {
            throw new pm_Exception('Permission denied');
        }

        $this->view->pageTitle = 'Backups of ' . $this->access->subscription();
        $this->view->subscription = $this->access->subscription();
        $this->view->backUrl = $this->url('index');
    }

    /** The restore points and what can be restored. */
    public function indexAction()
    {
        if (!$this->gate('index')) {
            return;
        }
        if (!$this->backups('index')) {
            return;
        }
        if (!$this->chooseJob('')) {
            return;
        }
        $points = $this->restorePoints();
        $this->view->error = $points['error'];
        $this->view->points = $points['points'];
        $this->view->features = RestoreRequest::jobFeatures($this->jobs, $this->job, $this->access->features());
        $this->view->withoutHosting = RestoreRequest::jobFeatures($this->jobs, $this->job, $this->access->withoutHosting());
        $this->view->running = $this->restoreRunning();
        $this->view->mailUrl = $this->url('mail');
        $this->view->databaseUrl = $this->url('database');
        $this->view->browseUrls = [];
        foreach ($points['points']['files'] ?? [] as $point) {
            $this->view->browseUrls[$point['id']] = $this->url('files', ['snapshot' => $point['id']]);
        }
        // SCREENS-4 7: the section "Plesk configuration", first; an
        // administrator's, for a job that backs it up; null keeps the page as built.
        $this->view->config = RestoreRequest::showsConfig($this->jobs, $this->job, $this->access->isAdmin()) ? [
            'points' => $points['points']['panel-config'] ?? [],
            'action' => $this->url('config'),
            'form' => $this->configForm(),
        ] : null;
    }

    /**
     * GET: the mail restore form. POST: starts the restore. An
     * administrator's page reads the chosen job's mail restore points and
     * restores with its `--job` (a job without Mail goes back to the
     * restore points with the reason); the mailboxes are the live ones.
     */
    public function mailAction()
    {
        if (!$this->gate('mail')) {
            return;
        }
        if (!$this->backups('mail')) {
            return;
        }
        if (!$this->chooseJob('mail')) {
            return;
        }
        $this->view->pageTitle = 'Restore mail: ' . $this->access->subscription();

        $points = $this->restorePoints();
        $mailboxes = $this->mailboxes();
        $this->view->error = $points['error'] !== '' ? $points['error'] : $mailboxes['error'];
        $this->view->form = null;
        if ($this->view->error !== '' || ($points['points']['mail'] ?? []) === [] || $mailboxes['mailboxes'] === []) {
            $this->view->empty = $this->view->error === '';
            return;
        }

        $form = new pm_Form_Simple();
        $form->setAction($this->url('mail'));
        $form->addElement('select', 'mailbox', [
            'label' => 'Mailbox',
            'multiOptions' => array_combine(array_keys($mailboxes['mailboxes']), array_keys($mailboxes['mailboxes'])),
            'required' => true,
        ]);
        $form->addElement('select', 'snapshot', [
            'label' => 'Restore point',
            'multiOptions' => self::pointOptions($points['points']['mail']),
            'required' => true,
        ]);
        $form->addElement('text', 'folder', [
            'label' => 'Only this folder',
            'description' => 'For example INBOX or Sent. Leave it empty to restore the whole mailbox.',
        ]);
        $form->addControlButtons(['sendTitle' => 'Restore', 'cancelLink' => $this->url('index')]);

        if ($this->getRequest()->isPost() && $form->isValid($this->getRequest()->getPost())) {
            try {
                $args = RestoreRequest::mail($this->subscription(), $form->getValues(), $mailboxes['mailboxes'], $points['points'], $this->job);
            } catch (InvalidArgumentException $e) {
                $form->getElement(str_contains($e->getMessage(), 'folder') ? 'folder' : 'snapshot')->addError($e->getMessage());
                $args = null;
            }
            if ($args !== null) {
                $this->start($args);
                return;
            }
        }
        $this->view->form = $form;
    }

    /**
     * GET `?snapshot=ID&path=P`: one folder of a files restore point, with a
     * breadcrumb and the restore form. POST: starts the restore of that
     * folder or of the whole webspace.
     */
    public function filesAction()
    {
        if (!$this->gate('files')) {
            return;
        }
        if (!$this->backups('files')) {
            return;
        }
        if (!$this->chooseJob('files')) {
            return;
        }
        $request = $this->getRequest();
        $this->view->pageTitle = 'Restore website files: ' . $this->access->subscription();
        $this->view->form = null;
        $this->view->entries = [];
        $this->view->truncated = false;
        $this->view->crumbs = [];

        $points = $this->restorePoints();
        $this->view->error = $points['error'];
        if ($points['error'] !== '') {
            return;
        }
        $snapshot = (string) $request->getParam('snapshot');
        $point = null;
        foreach ($points['points']['files'] ?? [] as $candidate) {
            if ($candidate['id'] === $snapshot) {
                $point = $candidate;
            }
        }
        try {
            if ($point === null) {
                throw new InvalidArgumentException('Choose one of the restore points in the list.');
            }
            $path = RestoreRequest::path((string) $request->getParam('path'));
        } catch (InvalidArgumentException $e) {
            $this->_status->addMessage('error', $e->getMessage());
            $this->redirectTo($this->url('index'));
            return;
        }

        $form = new pm_Form_Simple();
        $form->setAction($this->url('files', ['snapshot' => $point['id'], 'path' => $path]));
        $form->addElement('hidden', 'snapshot', ['value' => $point['id']]);
        $form->addElement('hidden', 'path', ['value' => $path]);
        if ($path !== '') {
            $form->addElement('radio', 'what', [
                'label' => 'Restore',
                'multiOptions' => ['folder' => 'This folder (' . $path . ')', 'all' => 'Everything in the subscription\'s home directory'],
                'value' => 'folder',
                'required' => true,
            ]);
        } else {
            $form->addElement('hidden', 'what', ['value' => 'all']);
        }
        $form->addControlButtons(['sendTitle' => 'Restore', 'cancelLink' => $this->url('index')]);

        if ($request->isPost() && $form->isValid($request->getPost())) {
            try {
                $this->start(RestoreRequest::files($this->subscription(), $form->getValues(), $points['points'], $this->job));
                return;
            } catch (InvalidArgumentException $e) {
                $this->_status->addMessage('error', $e->getMessage());
            }
        }

        // Validated here, as restore-read.php does again.
        $result = RootScripts::run('restore-read.php', RestoreRequest::lsRead($this->subscription(), $point['id'], $path, $this->job), self::SCRIPT_TIMEOUT);
        try {
            $listing = RestoreRequest::listing($result['data'], $path);
        } catch (RuntimeException $e) {
            $this->view->error = $result['data'] !== null ? $this->safeError($e->getMessage()) : $this->safeError(RootScripts::error($result));
            return;
        }
        $this->view->point = $point;
        $this->view->path = $path;
        $this->view->crumbs = array_map(fn (array $c): array => $c + ['url' => $this->url('files', ['snapshot' => $point['id'], 'path' => $c['path']])], RestoreRequest::breadcrumb($path));
        $this->view->entries = array_map(fn (array $entry): array => $entry + [
            'url' => $entry['browse'] !== '' ? $this->url('files', ['snapshot' => $point['id'], 'path' => $entry['browse']]) : '',
            'size_label' => $entry['type'] === 'file' ? Status::bytes($entry['size']) : '',
        ], $listing['entries']);
        $this->view->truncated = $listing['truncated'];
        $this->view->form = $form;
    }

    /** GET: the database restore form. POST: starts the restore. */
    public function databaseAction()
    {
        if (!$this->gate('database')) {
            return;
        }
        if (!$this->backups('database')) {
            return;
        }
        if (!$this->chooseJob('db')) {
            return;
        }
        $this->view->pageTitle = 'Restore a database: ' . $this->access->subscription();
        $this->view->form = null;

        $points = $this->restorePoints();
        $this->view->error = $points['error'];
        $this->view->empty = $points['error'] === '' && ($points['points']['db'] ?? []) === [];
        if ($points['error'] !== '' || $this->view->empty) {
            return;
        }

        $options = [];
        foreach ($points['points']['db'] as $point) {
            $options[$point['id']] = sprintf('%s, %s (%s)', $point['database'], $point['label'], $point['short']);
        }
        $form = new pm_Form_Simple();
        $form->setAction($this->url('database'));
        $form->addElement('select', 'snapshot', [
            'label' => 'Database and restore point',
            'multiOptions' => $options,
            'required' => true,
        ]);
        $form->addControlButtons(['sendTitle' => 'Restore', 'cancelLink' => $this->url('index')]);

        if ($this->getRequest()->isPost() && $form->isValid($this->getRequest()->getPost())) {
            try {
                $this->start(RestoreRequest::database($this->subscription(), $form->getValues(), $points['points'], $this->job));
                return;
            } catch (InvalidArgumentException $e) {
                $form->getElement('snapshot')->addError($e->getMessage());
            }
        }
        $this->view->form = $form;
    }

    /**
     * POST: Save as a file (SCREENS-4 7), an administrator's only (rule
     * 26): the subscription's Plesk configuration from the chosen restore
     * point of the chosen job is written to a file on the server
     * (`restore --unit panel-config --job J`); nothing is applied, no
     * safety dump is taken, nothing is replaced. The job comes from the
     * list as on every page and must back up Plesk configuration; the
     * restore point must be one of that job's, read once. Our own form
     * posts it with Plesk's forgery token, checked here; a GET or a post
     * without a valid token goes back to the restore points and starts
     * nothing.
     */
    public function configAction()
    {
        if (!$this->gate('config')) {
            return;
        }
        if (!$this->backups('config')) {
            return;
        }
        if (!$this->chooseJob('panel-config')) {
            return;
        }
        $request = $this->getRequest();
        $form = $this->configForm();
        if (!$request->isPost() || !$form->isValid($request->getPost())) {
            $this->redirectTo($this->url('index'));
            return;
        }
        try {
            if ($this->job === '') {
                throw new InvalidArgumentException(RestoreRequest::CHOOSE_JOB);
            }
            $points = $this->restorePoints();
            if ($points['error'] !== '') {
                throw new InvalidArgumentException($points['error']);
            }
            $args = RestoreRequest::config($this->subscription(), ['snapshot' => $form->getValue('snapshot')], $points['points'], $this->job);
        } catch (InvalidArgumentException $e) {
            $this->_status->addMessage('error', $e->getMessage());
            $this->redirectTo($this->url('index'));
            return;
        }
        $this->start($args);
    }

    /**
     * GET `?id=ID`: how a restore is getting on; reloads itself until it
     * has finished. A restore started from a job keeps it (`&job=`, as
     * start() sends it here) in the reload, Reload now and Back to the
     * backups, so Back opens that job's restore points.
     */
    public function statusAction()
    {
        if (!$this->gate('status')) {
            return;
        }
        try {
            $this->statusJob = RestoreRequest::statusJob($this->getRequest()->getParam('job'), $this->access->isAdmin());
        } catch (InvalidArgumentException $e) {
            $this->_status->addMessage('error', $e->getMessage());
            $this->redirectTo($this->url('index'));
            return;
        }
        $this->view->backUrl = $this->url('index');
        $this->view->pageTitle = 'Restore: ' . $this->access->subscription();
        $id = (string) $this->getRequest()->getParam('id');
        $record = null;
        $this->view->readError = '';
        try {
            Command::restoreId($id);
            $result = RootScripts::run('restore-result.php', [$id], self::SCRIPT_TIMEOUT);
            if ($result['code'] === 0 && ($result['data']['found'] ?? false) === true && is_array($result['data']['record'] ?? null)) {
                $record = $result['data']['record'];
            } elseif ($result['code'] !== 0) {
                $this->view->readError = $this->safeError(RootScripts::error($result));
            }
        } catch (InvalidArgumentException $e) {
            $id = '';
        }

        $view = RestoreRecord::view($record, $this->subscription(), RestoreRequest::startedAt($id), time(), $this->access->isAdmin());
        if ($this->view->readError !== '') {
            $view['refresh'] = true; // try again: the record may just be being written
        }
        $this->view->configFile = $this->configFile($view);
        $this->view->id = $id;
        $this->view->restore = $view;
        $this->view->refreshUrl = $id !== '' ? $this->url('status', ['id' => $id]) : '';
        $this->view->refreshSeconds = self::REFRESH_SECONDS;
    }

    // ----- helpers -----

    /**
     * The form of Save as a file as Plesk checks it: its forgery token and
     * the restore point. The restore points page draws a form of its own
     * markup and takes only the token from this one, rendered for it and
     * never drawn (SCREENS-4 0: one Plesk form at most on a page).
     */
    private function configForm(): pm_Form_Simple
    {
        $form = new pm_Form_Simple();
        $form->setAction($this->url('config'));
        $form->addElement('hidden', 'snapshot', ['value' => '']);
        $form->addControlButtons([
            'sendTitle' => 'Save as a file',
            'cancelLink' => $this->url('index'),
            'cancelHidden' => true,
            'hideLegend' => true,
        ]);

        return $form;
    }

    /**
     * The status page's paragraphs of a done Plesk configuration file
     * (RestoreRecord::configFile()), an administrator's; null for any
     * other restore. The time of its restore point is read from the job's
     * restore points, with the job its record names (restore-read.php
     * checks it as root and keeps the answer cached); when they cannot be
     * read, configFile() takes the date from the file's name.
     *
     * @param array<string, mixed> $view from RestoreRecord::view()
     * @return ?array{subscription: string, time: string, path: string, key: string}
     */
    private function configFile(array $view): ?array
    {
        if (!$this->access->isAdmin() || $view['state'] !== 'done' || $view['unit'] !== 'panel-config') {
            return null;
        }
        $points = null;
        try {
            $result = RootScripts::run('restore-read.php', RestoreRequest::snapshotsRead($this->subscription(), $view['request']['job'] ?? ''), self::SCRIPT_TIMEOUT);
            $points = RestoreRequest::restorePoints($result['data'])['panel-config'];
        } catch (InvalidArgumentException | RuntimeException $e) {
            $points = null;
        }

        return RestoreRecord::configFile($view, $this->subscription(), $points);
    }

    /**
     * RestoreFlow's decision for this action, before anything else runs:
     * "Permission denied", the "not included in your plan" or "no web
     * hosting" page (false), or go on (true).
     */
    private function gate(string $action): bool
    {
        $decision = RestoreFlow::gate($this->access, $action);
        if ($decision === RestoreFlow::DENY) {
            throw new pm_Exception('Permission denied');
        }
        if ($decision === RestoreFlow::NOT_COVERED) {
            $this->view->pageTitle = 'Backups';
            $this->_helper->viewRenderer->setRender('not-covered');
            return false;
        }
        if ($decision === RestoreFlow::NO_HOSTING) {
            $this->_helper->viewRenderer->setRender('no-hosting');
            return false;
        }

        return true;
    }

    /**
     * RestoreFlow::backups() for this action, right after the gate: the
     * plain page "Backups" of a subscription nothing backs up (false), or
     * go on (true) with the job list it read.
     */
    private function backups(string $action): bool
    {
        $this->reads = RestoreFlow::backups($this->access, $action, self::nightlyBackup(), [RootScripts::class, 'run'], self::SCRIPT_TIMEOUT);
        if ($this->reads['decision'] !== RestoreFlow::NOTHING) {
            return true;
        }
        $this->view->pageTitle = 'Backups';
        $this->view->isAdmin = $this->access->isAdmin();
        $this->view->jobsUrl = pm_Context::getActionUrl('jobs', 'index');
        $this->_helper->viewRenderer->setRender('nothing');

        return false;
    }

    private function subscription(): string
    {
        return (string) $this->access->subscription();
    }

    /**
     * Chooses the job whose copies the page reads (index, mail, files and
     * database): only from the list restore-read.php returns, and only
     * for an administrator; a customer, and a subscription no job covers,
     * get '' and the 0.3.0 page. The copies without a job ('') are a
     * choice only where the nightly backup exists (nightlyBackup()). A
     * choice that is not offered, or a job that does not back up $unit,
     * goes back to the restore points with the reason.
     *
     * @param string $unit the unit the page restores ('' for the restore points)
     */
    private function chooseJob(string $unit): bool
    {
        $list = $this->jobList();
        $nightly = $list['jobs'] !== [] && self::nightlyBackup();
        try {
            $job = RestoreRequest::job($list['jobs'], $this->getRequest()->getParam('job'), $this->access->isAdmin(), $nightly);
            if ($unit !== '') {
                RestoreRequest::jobUnit($list['jobs'], $job, $unit);
            }
        } catch (InvalidArgumentException $e) {
            $this->_status->addMessage('error', $e->getMessage());
            $this->redirectTo($this->url('index'));
            return false;
        }
        $this->jobs = $list['jobs'];
        $this->job = $job;
        $this->view->jobs = $this->jobs;
        $this->view->jobChoices = RestoreRequest::jobChoices($this->jobs, $nightly, $this->subscription());
        $this->view->job = $this->job;
        $this->view->jobName = $this->job === '' ? '' : $this->jobs[$this->job]['name'];
        $this->view->jobsError = $list['error'];
        $this->view->jobFormUrl = pm_Context::getActionUrl('restore', 'index');
        $this->view->domainId = $this->domainId;
        $this->view->backUrl = $this->url('index');

        return true;
    }

    /**
     * Whether the nightly backup exists, so its copies are offered beside
     * the jobs': the 0.3.0 settings are saved (read from pm_Settings, no
     * root process). Without them and with jobs, config.json has no 0.3.0
     * destination (ConfigWriter renders none), and no nightly run backs up.
     */
    private static function nightlyBackup(): bool
    {
        return ConfigWriter::hasSettings(Settings::fromPlesk()->configInput());
    }

    /**
     * The jobs that cover the subscription, as backups() read them as
     * root; none for a customer, who restores without job copies in this
     * version.
     *
     * @return array{jobs: array<string, array{name: string, sources: list<string>}>, error: string}
     */
    private function jobList(): array
    {
        return ['jobs' => $this->reads['jobs'], 'error' => $this->reads['error']];
    }

    /**
     * Starts a restore detached and goes to its status page; refuses while
     * another restore of the subscription runs.
     *
     * @param list<string> $args a restore from RestoreRequest (a customer's, or an administrator's)
     */
    private function start(array $args): void
    {
        $unit = $args[array_search('--unit', $args, true) + 1] ?? '';
        $state = RootScripts::run('restore-running.php', [$this->subscription()], self::SCRIPT_TIMEOUT);
        $refusal = RestoreRecord::startRefusal($state['code'] === 0 ? $state['data'] : null, $unit, $this->access->isAdmin());
        if ($refusal !== null) {
            $this->_status->addMessage('warning', $refusal);
            $this->answer($this->url('index'));
            return;
        }
        $id = RestoreRequest::newId(time(), random_bytes(12));
        $marker = $this->access->isAdmin() ? [Command::ADMIN_FLAG] : [];
        // The detached start's own refusal goes nowhere: ask first, the same
        // way, so a refused start is shown now and not as "running".
        $check = RootScripts::run('restore-run.php', array_merge([Command::CHECK_FLAG, $id], $marker, $args), self::SCRIPT_TIMEOUT);
        $error = RestoreRecord::startError($check, $this->access->isAdmin());
        if ($error !== null) {
            $this->_status->addMessage('error', $error);
            $this->answer($this->url('index'));
            return;
        }
        if (!RootScripts::startScriptInBackground('restore-run.php', array_merge([$id], $marker, $args))) {
            $this->_status->addMessage('error', RestoreRecord::CANNOT_START);
            $this->answer($this->url('index'));
            return;
        }
        $this->answer($this->url('status', ['id' => $id]));
    }

    /**
     * Sends the browser on after a start: Plesk's own forms post as an
     * XMLHttpRequest and get the JSON redirect, as built; a plain form
     * post (Save as a file, our own form) gets an HTTP redirect, as
     * JobsController::runAction answers its Run now.
     */
    private function answer(string $url): void
    {
        if (!$this->getRequest()->isXmlHttpRequest()) {
            $this->redirectTo($url);
            return;
        }
        $this->_helper->json(['redirect' => $url]);
    }

    private function restoreRunning(): bool
    {
        $result = RootScripts::run('restore-running.php', [$this->subscription()], self::SCRIPT_TIMEOUT);

        return ($result['data']['running'] ?? false) === true;
    }

    /** @return array{points: array<string, list<array<string, string>>>, error: string} */
    private function restorePoints(): array
    {
        $result = RootScripts::run('restore-read.php', RestoreRequest::snapshotsRead($this->subscription(), $this->job), self::SCRIPT_TIMEOUT);
        try {
            return ['points' => RestoreRequest::restorePoints($result['data']), 'error' => ''];
        } catch (RuntimeException $e) {
            $message = $result['data'] !== null ? $e->getMessage() : RootScripts::error($result);

            return ['points' => ['mail' => [], 'files' => [], 'db' => [], 'panel-config' => []], 'error' => $this->safeError($message)];
        }
    }

    /** @return array{mailboxes: array<string, array{domain: string, mailbox: string}>, error: string} */
    private function mailboxes(): array
    {
        $result = RootScripts::run('restore-read.php', ['mailboxes', $this->subscription()], self::SCRIPT_TIMEOUT);
        try {
            return ['mailboxes' => RestoreRequest::mailboxes($result['data']), 'error' => ''];
        } catch (RuntimeException $e) {
            $message = $result['data'] !== null ? $e->getMessage() : RootScripts::error($result);

            return ['mailboxes' => [], 'error' => $this->safeError($message)];
        }
    }

    /** The core's own words for an administrator; a plain sentence for a customer. */
    private function safeError(string $message): string
    {
        return $this->access->isAdmin() ? $message : RestoreRecord::customerReadError($message);
    }

    /**
     * @param list<array<string, string>> $points
     * @return array<string, string> id => label
     */
    private static function pointOptions(array $points): array
    {
        $options = [];
        foreach ($points as $point) {
            $options[$point['id']] = sprintf('%s (%s)', $point['label'], $point['short']);
        }

        return $options;
    }

    /**
     * A URL of this controller for the viewer's domain; once a job list is
     * there, with the chosen job ('' for the copies without a job), so
     * every link and form of the page keeps reading the same copies; on a
     * status page, with the job its URL named.
     *
     * @param array<string, string> $query
     */
    private function url(string $action, array $query = []): string
    {
        $query = ['dom_id' => $this->domainId] + $query;
        if ($this->jobs !== []) {
            $query['job'] = $this->job;
        } elseif ($this->statusJob !== null) {
            $query['job'] = $this->statusJob;
        }

        return pm_Context::getActionUrl('restore', $action) . '?' . http_build_query($query, '', '&', PHP_QUERY_RFC3986);
    }

    private function redirectTo(string $url): void
    {
        $this->_helper->viewRenderer->setNoRender(true);
        $this->_redirect($url, ['prependBase' => false]);
    }
}
