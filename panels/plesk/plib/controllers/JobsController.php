<?php

declare(strict_types=1);

use Noiz\Relical\BackupJobRules;
use Noiz\Relical\BackupJobsView;
use Noiz\Relical\Command;
use Noiz\Relical\CoverageWords;
use Noiz\Relical\DestinationsView;
use Noiz\Relical\JobMembersView;
use Noiz\Relical\Overview;
use Noiz\Relical\RootScripts;
use Noiz\Relical\RunAllJobs;
use Noiz\Relical\Tabs;

/**
 * The Jobs tab (CONTENT s-jobs), Add job (s-job-add, also filled by
 * Duplicate), the page of one job with Run now, Turn off and Turn on
 * (CONTENT "The page of one job"), and Run all jobs now from Overview's
 * toolbar (CONTENT s-overview item 3) and from the Jobs list's (SCREENS-3 8a).
 *
 * Administrators only. Like IndexController, it never runs relical,
 * restic or ssh itself: the job records are read and written by root
 * through jobs.php, the destinations through destinations.php, the
 * results through the core's report (cli.php) and the run locks through
 * running.php; Run now has job-run.php start the core's `backup --job` as
 * root in its own transient systemd unit (RootScripts::startBackupJob),
 * and Turn off and Turn on have jobs.php change the job's record. What
 * each form sends is decided in BackupJobsView, so it is tested with a
 * recording jobs.php. Every change is a POST through a
 * pm_Form (with Plesk's forgery token), answered with a JSON redirect;
 * GET pages only read.
 */
class JobsController extends pm_Controller_Action
{
    /** How long the screens wait for a root script. */
    private const SCRIPT_TIMEOUT = 60.0;

    /** How long the Next runs line waits for the core's next-runs (BackupJobsView::NEXT_RUNS_TIMEOUT). */
    private const NEXT_RUNS_TIMEOUT = 10.0;

    /** After Run now, how often and how long the page waits to see the run hold its lock. */
    private const START_POLLS = 6;
    private const START_POLL_MICROSECONDS = 500000;

    /** The count of subscriptions this request read (false: not read yet; null: Plesk could not say). */
    private static int|null|false $subscriptionCount = false;

    /** @var array<string, int>|false|null the subscriptions' ids by name this request read (false: not read yet; null: Plesk could not say) */
    private static array|false|null $subscriptionIds = false;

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
     * The Jobs tab (SCREENS-3 section 8): the toolbar, and the list of jobs
     * or the empty list. The destinations are read first: with none, Add a
     * job is disabled with its reason and the empty list says to add one;
     * when they cannot be read, the error line says why and Add a job stays.
     * Run all jobs now posts to jobs/run-all with Plesk's forgery token,
     * read from a form rendered only for it (runAllForm()), and
     * `return` = jobs, so runAllAction comes back here. While any listed
     * job's own run holds its lock the page reloads itself
     * (BackupJobsView::listRefreshSeconds(), from the rows and their one
     * read of the locks). The Subscriptions cell names each job's choice
     * with the number of subscriptions in it now, from jobs.php list's
     * members (no other root call), and the words of the items the jobs
     * name, read from Plesk here (CoverageWords; SCREENS-4 6a).
     */
    public function indexAction()
    {
        $this->view->tabs = Tabs::admin('jobs', static fn (string $controller, string $action): string => pm_Context::getActionUrl($controller, $action));
        $this->view->zone = self::zoneLine();
        $this->view->addUrl = pm_Context::getActionUrl('jobs', 'add');
        $this->view->destinationAddUrl = pm_Context::getActionUrl('index', 'destination-add');
        $this->view->runAllUrl = pm_Context::getActionUrl('jobs', 'run-all');
        $this->view->tokenForm = '';
        $this->view->rows = [];
        $this->view->error = '';
        $this->view->resultsMessage = '';
        // While a listed job's own run holds its lock, the list reloads
        // itself as a saved job's page does (SCREENS-3 section 8).
        $this->view->refreshSeconds = 0;
        $this->view->refreshUrl = pm_Context::getActionUrl('jobs', 'index');

        // Only a read that succeeded with no destination disables Add a
        // job; a failed read says why and keeps it.
        $read = BackupJobsView::destinationRead(RootScripts::run('destinations.php', ['list'], self::SCRIPT_TIMEOUT));
        $destinations = $read['names'];
        $this->view->destinationsError = $read['error'];
        $this->view->hasDestination = $read['error'] !== '' || $read['names'] !== [];
        $listed = $this->listed();
        if (is_string($listed)) {
            $this->view->error = $listed;
            return;
        }
        $jobs = $listed['jobs'];
        if ($jobs === []) {
            return;
        }
        $this->view->tokenForm = $this->runAllForm();
        $results = $this->results();
        $this->view->resultsMessage = $results['message'];
        $locks = $this->locks();
        // While a listed job runs the list reloads every few seconds: no reseller is asked again then (CoverageWords).
        $running = array_filter($jobs, static fn (array $job): bool => BackupJobsView::busy((string) ($job['id'] ?? ''), $locks) !== null) !== [];
        $this->view->rows = BackupJobsView::rows($jobs, $destinations, $results, $locks, [$this, 'jobUrl'], self::zone(), $listed['members'], new DateTimeImmutable('now'), self::words($jobs, !$running));
        $this->view->refreshSeconds = BackupJobsView::listRefreshSeconds($this->view->rows);
    }

    /**
     * Add a job. GET: the blank job's form, or with `?from=j1` (Duplicate)
     * the form filled from that job. POST: jobs.php stores the job and
     * writes the configuration, after the check at Save of its
     * Subscriptions and Except (coverage.php, SCREENS-4 3f); a refused field keeps the form as typed
     * with its message under the field, and nothing is stored. The job
     * names are read before the form is built, because a blank form opens
     * on the first free "Daily backup" (SCREENS-3 6b). With Save and run
     * now the stored job is started as Run now starts one
     * (BackupJobsView::runNow) and the answer goes to its page (6j, J2 and
     * J3); plain Save goes to the Jobs list with J1. The page opens with
     * the Next runs line and the result line for the values it holds
     * (one call of the core's next-runs), so they show without its script.
     */
    public function addAction()
    {
        $fromId = (string) $this->getRequest()->getParam('from', '');
        $from = $fromId === '' ? null : $this->record($this->jobIdParam($fromId));
        $destinations = $this->destinationNames();
        $jobs = $this->records();
        $post = $this->getRequest()->isPost() ? $this->getRequest()->getPost() : [];
        $fields = BackupJobsView::withPostedMinutes(BackupJobsView::addFields($destinations, $from, BackupJobsView::namesOf($jobs)), $post);
        $form = $this->form($fields);
        if ($this->getRequest()->isPost()) {
            $outcome = $form->isValid($this->getRequest()->getPost())
                ? BackupJobsView::saveNew([$form, 'getValue'], array_keys($destinations), $this->actor(), $this->jobsPhp(), self::coverageAtSave())
                : null;
            $runNow = $form->getValue(BackupJobsView::ELEMENTS['run_now']) === '1';
            if ($outcome !== null && $this->stored($form, $outcome, $runNow)) {
                if (BackupJobsView::addedGoesToJob($runNow, $outcome)) {
                    $this->_helper->json(['redirect' => $this->jobUrl($outcome['id'])]);
                    return;
                }
                $this->_helper->json(['redirect' => pm_Context::getActionUrl('jobs', 'index')]);
                return;
            }
            // Refused: the Keep boxes Keep every backup left out come back
            // as the page opened them, not empty (after the save has read
            // the post, so nothing put back here is ever stored).
            foreach (BackupJobsView::unpostedKeep($fields, $post) as $element => $value) {
                $form->getElement($element)->setValue($value);
            }
        }
        $this->view->pageTitle = BackupJobsView::ADD_JOB;
        $this->view->zone = self::zoneLine();
        $this->view->error = is_string($jobs) ? $jobs : '';
        $this->view->filledFrom = $from === null ? '' : BackupJobsView::filledFrom((string) $from['name']);
        $this->view->plainRows = BackupJobsView::plainRows();
        // One count for the line and its helper: they never disagree.
        $count = self::subscriptionCount();
        $this->view->subscriptions = BackupJobsView::subscriptionCount($count);
        $this->view->subscriptionsHelp = BackupJobsView::subscriptionsHelp($count);
        // The Subscriptions row asks its counts, lists and picker items here (SCREENS-4 3b, 3c).
        $this->view->coverageUrl = pm_Context::getActionUrl('jobs', 'coverage');
        $forecast = BackupJobsView::forecast([$form, 'getValue'], null, self::nextRunsCli(), new DateTimeImmutable('now'));
        // After a refused save the line under Keep does not repeat a Keep field's refusal (SCREENS-4 V7).
        $forecast = BackupJobsView::keepSaidOnce($forecast, static fn (string $element): bool => $form->getElement($element) !== null && $form->getElement($element)->hasErrors());
        $this->runsLines($forecast, '');
        $this->view->form = $form;
        $this->view->destinationAddUrl = pm_Context::getActionUrl('index', 'destination-add');
        $this->view->hasDestination = $destinations !== [];
        $this->view->backUrl = pm_Context::getActionUrl('jobs', 'index');
    }

    /**
     * The page of one job (`?id=j1`): its facts, the toolbar (Run now, Turn
     * off or Turn on, Duplicate), and its form, in which the name and the
     * Runs can change (Save keeps it on this page). Its Next runs line and
     * result line are worked out for the Runs it holds and the saved Keep.
     * Its Subscriptions and Except are in words (the items' words read
     * from Plesk here, CoverageWords) with the number of subscriptions in
     * it now, and below the form stand "Subscriptions in this job" and "No
     * longer in this job" (SCREENS-4 5a, 5b), from jobs.php get's members.
     * Only a job that has no list yet, and is not running, makes one more
     * root call: coverage.php list for its choice, which reads Plesk and
     * writes nothing.
     */
    public function editAction()
    {
        $id = $this->jobIdParam((string) $this->getRequest()->getParam('id'));
        [$record, $members] = $this->recordAndMembers($id);
        $form = $this->form(BackupJobsView::withPostedMinutes(BackupJobsView::jobFields($record), $this->getRequest()->isPost() ? $this->getRequest()->getPost() : []));
        if ($this->getRequest()->isPost()) {
            $post = $this->getRequest()->getPost();
            // A field the post does not carry reads as not posted, not as
            // Plesk's unticked value: Leave out log files then keeps the
            // saved value (SCREENS-3 7b).
            if ($form->isValid($post) && $this->saved($form, BackupJobsView::saveJob(BackupJobsView::postedOnly([$form, 'getValue'], $post), $record, $this->actor(), $this->jobsPhp()))) {
                $this->_helper->json(['redirect' => $this->jobUrl($id)]);
                return;
            }
        }
        $destinations = $this->destinationNames();
        $results = $this->results();
        $locks = $this->locks();
        $inJob = $members['jobs'][$id] ?? null;
        $reason = $members['error'];
        if ($inJob === null && $reason === '' && BackupJobsView::busy($id, $locks) === null) {
            $read = BackupJobsView::coverageMembers(RootScripts::run('coverage.php', BackupJobsView::coverageListArgs($record), Overview::TIMEOUT));
            [$inJob, $reason] = [$read['members'], $read['reason']];
        }
        // Status says why a job has no result from the list the page holds (SCREENS-4 X1).
        $facts = BackupJobsView::facts($record, $results, $locks, self::zone(), $inJob);

        // The name holds no "<" or ">" (BackupJobRules), so it is safe whether Plesk escapes the title or not.
        $this->view->pageTitle = (string) $record['name'];
        $this->view->zone = self::zoneLine();
        $this->view->facts = $facts;
        $this->view->resultsMessage = $results['message'];
        $now = new DateTimeImmutable('now');
        // A subscription Plesk does not list has no link (null); when Plesk
        // cannot list them, no row gets a link and none is said to be gone ('').
        $restore = static function (string $name) use ($id): ?string {
            $ids = self::subscriptionIds();
            if ($ids === null) {
                return '';
            }
            $domain = $ids[$name] ?? null;

            return $domain === null ? null : pm_Context::getActionUrl('restore', 'index') . '?' . http_build_query(['dom_id' => $domain, 'job' => $id], '', '&', PHP_QUERY_RFC3986);
        };
        $this->view->fixedLine = BackupJobsView::fixedLine($record);
        $this->view->savedRows = BackupJobsView::savedRows($record, $destinations, $inJob, self::words([$record], $facts['refresh_seconds'] === 0), $reason);
        $this->view->members = BackupJobsView::members($record, $inJob, $results, self::zone(), $now, $restore, $reason);
        $this->view->leavers = BackupJobsView::leavers($inJob, self::zone(), $now, $restore);
        $this->view->savedKeep = BackupJobsView::savedKeep($record);
        $this->view->jobScript = BackupJobsView::jobScript($record);
        // A job that is off says its next runs are those once it is turned on (SCREENS-4 C17).
        $this->runsLines(BackupJobsView::forecast([$form, 'getValue'], (array) $record['keep'], self::nextRunsCli(), new DateTimeImmutable('now'), $record['enabled'] !== true), $id);
        // Leave out log files is a tick only where the job may change it (7b).
        $this->view->hasLogsTick = in_array('leave_out_logs', BackupJobRules::changeable($record), true);
        $this->view->form = $form;
        // Run now and Turn off (Turn on) are markup of the page (one Plesk form on a page): they post here.
        $this->view->runUrl = pm_Context::getActionUrl('jobs', 'run');
        $this->view->enabled = $record['enabled'] === true;
        $this->view->switchUrl = pm_Context::getActionUrl('jobs', $record['enabled'] === true ? 'turn-off' : 'turn-on');
        $this->view->duplicateUrl = pm_Context::getActionUrl('jobs', 'add') . '?' . http_build_query(['from' => $id], '', '&', PHP_QUERY_RFC3986);
        $this->view->jobId = $id;
        $this->view->rev = (int) $record['rev'];
        $this->view->logUrl = pm_Context::getActionUrl('index', 'log');
        $this->view->refreshSeconds = $facts['refresh_seconds'];
        $this->view->refreshUrl = $this->jobUrl($id);
    }

    /**
     * The Next runs line and the result line for the values a job form
     * holds (POST only, SCREENS-3 6e and 6g): BackupJobsView::nextRuns()
     * decides. With Plesk's form token valid it asks the core's next-runs
     * through cli.php, as root, with the posted Runs and Keep (on a saved
     * job's page, `job_id`, the saved Keep read through jobs.php get), and
     * answers with the words of both lines as JSON. The core works out
     * every time and count; nothing is stored. A GET only goes to the
     * Jobs list and runs nothing.
     */
    public function nextRunsAction()
    {
        $request = $this->getRequest();
        if (!$request->isPost()) {
            $this->_helper->viewRenderer->setNoRender(true);
            $this->_redirect(pm_Context::getActionUrl('jobs', 'index'), ['prependBase' => false]);
            return;
        }
        $post = $request->getPost();
        $answer = BackupJobsView::nextRuns(
            $this->nextRunsForm()->isValid($post),
            static fn (string $element): mixed => $post[$element] ?? null,
            fn (string $id): ?array => $this->savedRecord($id),
            self::nextRunsCli(),
            new DateTimeImmutable('now')
        );
        $this->_helper->json($answer);
    }

    /**
     * jobs/coverage (POST only; SCREENS-4 3b, 3c): the live count of Add a
     * job, the list of "Show them" and the items of the pickers.
     * BackupJobsView::coverage() decides from the posted fields, with
     * Plesk's form's own answer about its forgery token, and runs
     * coverage.php as root within the page limit Overview::TIMEOUT. It
     * reads Plesk, and starts, writes and stores nothing. A GET only goes
     * to the Jobs list and runs nothing.
     */
    public function coverageAction()
    {
        $request = $this->getRequest();
        if (!$request->isPost()) {
            $this->_helper->viewRenderer->setNoRender(true);
            $this->_redirect(pm_Context::getActionUrl('jobs', 'index'), ['prependBase' => false]);
            return;
        }
        $post = $request->getPost();
        $answer = BackupJobsView::coverage(
            $this->coverageForm()->isValid($post),
            static fn (string $element): mixed => $post[$element] ?? null,
            static fn (array $args): array => RootScripts::run('coverage.php', $args, Overview::TIMEOUT)
        );
        $this->_helper->json($answer);
    }

    /**
     * Run now (POST only): BackupJobsView::runNow() decides. With Plesk's
     * form token valid and no run holding the job's own lock,
     * job-run.php starts the job's backup as root in its own transient
     * unit (RootScripts::startBackupJob); then back to the job's page,
     * which shows Running once the run holds its lock. The job page's
     * Run now posts as a plain form and is sent back with an HTTP
     * redirect; a post made as Plesk's forms make it (XMLHttpRequest) is
     * answered with the JSON redirect. A GET only goes to the job's page.
     * Run now runs a job that is off as well: it runs the job once.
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
        $form = $this->runForm($id, 'run');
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

    /**
     * Run all jobs now, from Overview's toolbar (POST only):
     * RunAllJobs::decide() decides. With Plesk's form token valid,
     * job-run.php all, as root, reads the job records and their locks
     * itself and starts every job that is on and not running, each as Run
     * now starts one; nothing of the request names a job. Then back with
     * the message naming the jobs: an HTTP redirect for the toolbar's
     * plain form, the JSON redirect for a post made as Plesk's forms make
     * it. Back is the Jobs list for `return` = jobs (its toolbar) and
     * Overview for any other value or none (RunAllJobs::returnTo()); the
     * request's `return` is only compared, never used as an address. A
     * GET only goes back and runs nothing.
     */
    public function runAllAction()
    {
        $request = $this->getRequest();
        $back = RunAllJobs::returnTo($request->getParam(RunAllJobs::RETURN_FIELD)) === RunAllJobs::RETURN_JOBS
            ? pm_Context::getActionUrl('jobs', 'index')
            : pm_Context::getActionUrl('index', 'index');
        if (!$request->isPost()) {
            $this->_helper->viewRenderer->setNoRender(true);
            $this->_redirect($back, ['prependBase' => false]);
            return;
        }
        $decision = RunAllJobs::decide(
            $this->runAllForm()->isValid($request->getPost()),
            static fn (): array => RootScripts::run('job-run.php', [RunAllJobs::ARGUMENT], RunAllJobs::TIMEOUT),
            fn (): array => $this->jobNames()
        );
        if ($decision['level'] !== '') {
            $this->_status->addMessage($decision['level'], $decision['message']);
        }
        if (!$request->isXmlHttpRequest()) {
            $this->_helper->viewRenderer->setNoRender(true);
            $this->_redirect($back, ['prependBase' => false]);
            return;
        }
        $this->_helper->json(['redirect' => $back]);
    }

    /** Turn off (POST only): see switchJob(). */
    public function turnOffAction()
    {
        $this->switchJob(false);
    }

    /** Turn on (POST only): see switchJob(). */
    public function turnOnAction()
    {
        $this->switchJob(true);
    }

    /** A job's page. Public for BackupJobsView::rows(). */
    public function jobUrl(string $id): string
    {
        return pm_Context::getActionUrl('jobs', 'edit') . '?' . http_build_query(['id' => $id], '', '&', PHP_QUERY_RFC3986);
    }

    /**
     * Turn off or Turn on (POST only): BackupJobsView::switchJob() decides.
     * With Plesk's form token valid, jobs.php turn-off or turn-on changes
     * the job from the revision the page was built from and writes the
     * configuration again; nothing the job stored is touched. Then back to
     * the job's page with the message: an HTTP redirect for the page's
     * plain form, the JSON redirect for a post made as Plesk's forms make
     * it. A GET only goes to the job's page and changes nothing.
     */
    private function switchJob(bool $on): void
    {
        $request = $this->getRequest();
        $id = $this->jobIdParam((string) $request->getParam(BackupJobsView::RUN_ELEMENT, $request->getParam('id')));
        if (!$request->isPost()) {
            $this->_helper->viewRenderer->setNoRender(true);
            $this->_redirect($this->jobUrl($id), ['prependBase' => false]);
            return;
        }
        $form = $this->runForm($id, $on ? 'turn-on' : 'turn-off');
        $decision = BackupJobsView::switchJob(
            $form->isValid($request->getPost()),
            $on,
            $this->record($id),
            $form->getValue(BackupJobsView::REV_ELEMENT),
            $this->actor(),
            $this->jobsPhp()
        );
        if ($decision['level'] !== '') {
            $this->_status->addMessage($decision['level'], $decision['message']);
        }
        if (!$request->isXmlHttpRequest()) {
            $this->_helper->viewRenderer->setNoRender(true);
            $this->_redirect($this->jobUrl($id), ['prependBase' => false]);
            return;
        }
        $this->_helper->json(['redirect' => $this->jobUrl($id)]);
    }

    // ----- forms -----

    /**
     * A pm_Form_Simple of BackupJobsView's fields, with Save and Cancel.
     * Every refusal under a field is BackupJobsView's and BackupJobRules'
     * (GENERIC-JOB 2.6), not Zend's: a required field gets no NotEmpty
     * validator, and a choice no InArray validator (BackupJobsView keeps
     * only the values the form offers and refuses the rest).
     *
     * @param list<array{name: string, type: string, label: string, value: mixed, required: bool, options: array<string, string>, description: string, attributes: array<string, mixed>}> $fields
     */
    private function form(array $fields): pm_Form_Simple
    {
        $form = new pm_Form_Simple();
        foreach ($fields as $field) {
            if ($field['type'] === 'hidden') {
                $form->addElement('hidden', $field['name'], ['value' => $field['value']]);
                continue;
            }
            $options = ['label' => $field['label'], 'value' => $field['value'], 'required' => $field['required']] + $field['attributes'];
            if ($field['required']) {
                $options['autoInsertNotEmptyValidator'] = false;
            }
            if ($field['options'] !== []) {
                $options['multiOptions'] = $field['options'];
                // A choice this version does not build is shown, disabled
                // (Zend's `disable` takes the values): never left out, and
                // never posted (SCREENS-3, "Not available yet").
                // Nothing ticked posts no value, and a post may name a
                // choice the form does not offer: Zend's InArray would
                // refuse either in its own words.
                $options['registerInArrayValidator'] = false;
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

    /**
     * The fields of Run now, Turn off and Turn on as Plesk's form checks
     * them (its forgery token among them): the job and, for Turn off and
     * Turn on, the revision the page was built from. The page draws its
     * own markup for them (jobs/edit.phtml), so this form is only
     * validated, never drawn.
     */
    private function runForm(string $id, string $action): pm_Form_Simple
    {
        $form = new pm_Form_Simple();
        $form->setAction(pm_Context::getActionUrl('jobs', $action));
        $form->addElement('hidden', BackupJobsView::RUN_ELEMENT, ['value' => $id]);
        if ($action !== 'run') {
            $form->addElement('hidden', BackupJobsView::REV_ELEMENT, ['value' => '']);
        }
        $form->addControlButtons([
            'sendTitle' => BackupJobsView::RUN_NOW,
            'cancelLink' => pm_Context::getActionUrl('jobs', 'index'),
            'cancelHidden' => true,
            'hideLegend' => true,
        ]);

        return $form;
    }

    /**
     * The form of jobs/next-runs as Plesk checks it: only its forgery
     * token. The page's script posts it; this form is only validated,
     * never drawn.
     */
    private function nextRunsForm(): pm_Form_Simple
    {
        $form = new pm_Form_Simple();
        $form->setAction(pm_Context::getActionUrl('jobs', 'next-runs'));
        $form->addControlButtons([
            'sendTitle' => 'Save',
            'cancelLink' => pm_Context::getActionUrl('jobs', 'index'),
            'cancelHidden' => true,
            'hideLegend' => true,
        ]);

        return $form;
    }

    /**
     * The form of jobs/coverage as Plesk checks it: only its forgery
     * token. The page's script posts it; this form is only validated,
     * never drawn.
     */
    private function coverageForm(): pm_Form_Simple
    {
        $form = new pm_Form_Simple();
        $form->setAction(pm_Context::getActionUrl('jobs', 'coverage'));
        $form->addControlButtons([
            'sendTitle' => 'Save',
            'cancelLink' => pm_Context::getActionUrl('jobs', 'index'),
            'cancelHidden' => true,
            'hideLegend' => true,
        ]);

        return $form;
    }

    /**
     * The view's Run this job lines and Keep result line (BackupJobsView::forecast())
     * and what the page's script needs to ask again: the action and, on a
     * saved job's page, the job.
     *
     * @param array{ok: bool, slots: list<string>, kept: ?int, oldest_hours: ?int, next_runs: string, never: bool, result: string, message: string} $forecast
     */
    private function runsLines(array $forecast, string $jobId): void
    {
        $this->view->forecast = $forecast;
        $this->view->runsZone = BackupJobsView::runsZone(self::zoneLine());
        $this->view->nextRunsUrl = pm_Context::getActionUrl('jobs', 'next-runs');
        $this->view->jobId = $jobId;
    }

    /**
     * cli.php as root for the core's next-runs, with its short timeout.
     *
     * @return callable(list<string>): array{code: int, data: ?array<mixed>, stdout: string, stderr: string, timed_out: bool}
     */
    private static function nextRunsCli(): callable
    {
        return static fn (array $args): array => RootScripts::run('cli.php', $args, self::NEXT_RUNS_TIMEOUT);
    }

    /**
     * The form of Run all jobs now as Plesk checks it (its forgery token).
     * Overview and the Jobs list draw their own markup for it
     * (IndexController::runAllForm() renders the same form, and the Jobs
     * list this one, only for the token), so this form is validated and
     * never echoed.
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
     * Shows Add a job's answer (BackupJobsView::saveNew()): a refusal
     * under its fields (refusal()), and nothing queued; once the job is
     * stored, J1 after Save, or the job started as Run now starts it with
     * J2 or J3 after Save and run now (SCREENS-3 6j), queued for the page
     * addAction() redirects to.
     *
     * @param array{stored: bool, errors: array<string, string>, level: string, message: string, id: string, name: string} $outcome
     * @return bool whether it was stored
     */
    private function stored(pm_Form_Simple $form, array $outcome, bool $runNow): bool
    {
        if (!$outcome['stored']) {
            $this->refusal($form, $outcome);
            return false;
        }
        $id = $outcome['id'];
        $after = BackupJobsView::afterAdd(
            $outcome,
            $runNow,
            fn (): array => $this->locks(),
            static fn (): ?string => RootScripts::startBackupJob($id)
        );
        if ($after['started']) {
            $this->waitForStart($id);
        }
        $this->_status->addMessage($after['level'], $after['message']);
        return true;
    }

    /**
     * Shows a saved job's save (BackupJobsView::saveJob()): a refusal
     * under its fields (refusal()), and nothing queued; once stored, the
     * message, queued for the page editAction() redirects to.
     *
     * @param array{stored: bool, errors: array<string, string>, level: string, message: string} $outcome
     * @return bool whether it was stored
     */
    private function saved(pm_Form_Simple $form, array $outcome): bool
    {
        if (!$outcome['stored']) {
            $this->refusal($form, $outcome);
            return false;
        }
        if ($outcome['level'] !== '') {
            $this->_status->addMessage($outcome['level'], $outcome['message']);
        }
        return true;
    }

    /**
     * A refused save, said under the form's fields only. Plesk answers its
     * form's post with JSON that carries the field errors and not the
     * status messages, so a message queued here would wait for whatever
     * page is opened next (browser-check.md, slice 3, finding 2). A
     * refusal for a field the form lacks, and a whole refused save whose
     * message no field carries (jobs.php refused or failed, J13 and J14
     * among them), stand under Name.
     *
     * @param array{errors: array<string, string>, message: string} $outcome
     */
    private function refusal(pm_Form_Simple $form, array $outcome): void
    {
        $name = $form->getElement(BackupJobsView::ELEMENTS['name']);
        foreach ($outcome['errors'] as $element => $message) {
            $field = $form->getElement($element) ?? $name;
            $field->addError($message);
        }
        if ($outcome['message'] !== '' && !in_array($outcome['message'], $outcome['errors'], true)) {
            $name->addError($outcome['message']);
        }
    }

    /**
     * jobs.php as root, for BackupJobsView's saves and switches.
     *
     * @return callable(list<string>): array{code: int, data: ?array<mixed>, stdout: string, stderr: string, timed_out: bool}
     */
    private function jobsPhp(): callable
    {
        return static fn (array $args): array => RootScripts::run('jobs.php', $args, self::SCRIPT_TIMEOUT);
    }

    /**
     * coverage.php as root within the page limit Overview::TIMEOUT, for
     * the check at Save of Add a job (BackupJobsView::checkAtSave();
     * SCREENS-4 3f and J15). It reads Plesk and writes nothing.
     *
     * @return callable(list<string>): array{code: int, data: ?array<mixed>, stdout: string, stderr: string, timed_out: bool}
     */
    private static function coverageAtSave(): callable
    {
        return static fn (array $args): array => RootScripts::run('coverage.php', $args, Overview::TIMEOUT);
    }

    // ----- what the pages read -----

    /**
     * Every job record, or the message why they could not be read.
     *
     * @return list<array<string, mixed>>|string
     */
    private function records(): array|string
    {
        $listed = $this->listed();

        return is_string($listed) ? $listed : $listed['jobs'];
    }

    /**
     * jobs.php list: every job record with the subscriptions in each job
     * now (JobMembersView::fromAnswer()), or the message why the records
     * could not be read.
     *
     * @return array{jobs: list<array<string, mixed>>, members: array{error: string, jobs: array<string, ?array<string, mixed>>}}|string
     */
    private function listed(): array|string
    {
        $result = RootScripts::run('jobs.php', ['list'], self::SCRIPT_TIMEOUT);
        if ($result['code'] !== 0 || !is_array($result['data']['jobs'] ?? null)) {
            return 'The jobs could not be read: ' . RootScripts::error($result);
        }
        $jobs = array_values(array_filter($result['data']['jobs'], 'is_array'));

        return ['jobs' => $jobs, 'members' => JobMembersView::fromAnswer($result['data'], array_map(static fn (array $job): string => (string) $job['id'], $jobs))];
    }

    /** @return array<string, mixed> one job's record; a page error when there is none */
    private function record(string $id): array
    {
        return $this->recordAndMembers($id)[0];
    }

    /**
     * jobs.php get: one job's record, a page error when there is none, and
     * the subscriptions in it now (JobMembersView::fromAnswer()).
     *
     * @return array{0: array<string, mixed>, 1: array{error: string, jobs: array<string, ?array<string, mixed>>}}
     */
    private function recordAndMembers(string $id): array
    {
        $result = RootScripts::run('jobs.php', ['get', $id], self::SCRIPT_TIMEOUT);
        if ($result['code'] !== 0 || !is_array($result['data']['record'] ?? null)) {
            throw new pm_Exception('The job could not be read: ' . RootScripts::error($result));
        }

        return [$result['data']['record'], JobMembersView::fromAnswer($result['data'], [(string) $result['data']['record']['id']])];
    }

    /** One job's record, or null when it cannot be read (jobs/next-runs answers that). */
    private function savedRecord(string $id): ?array
    {
        $result = RootScripts::run('jobs.php', ['get', $id], self::SCRIPT_TIMEOUT);

        return $result['code'] === 0 && is_array($result['data']['record'] ?? null) ? $result['data']['record'] : null;
    }

    /**
     * Every job's name by id, for Run all jobs now's message; none when the
     * records cannot be read (the message then names the ids).
     *
     * @return array<string, string>
     */
    private function jobNames(): array
    {
        $records = $this->records();
        $names = [];
        foreach (is_array($records) ? $records : [] as $record) {
            $names[(string) $record['id']] = (string) $record['name'];
        }

        return $names;
    }

    /**
     * The destination records' names by id; none when they cannot be read
     * (Add job then offers no destination, and a list shows the id).
     *
     * @return array<string, string>
     */
    private function destinationNames(): array
    {
        return BackupJobsView::destinationRead(RootScripts::run('destinations.php', ['list'], self::SCRIPT_TIMEOUT))['names'];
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
     * Plesk is asked once per request: listing the domains builds an
     * object for each subscription.
     */
    private static function subscriptionCount(): ?int
    {
        if (self::$subscriptionCount === false) {
            try {
                self::$subscriptionCount = count(pm_Domain::getAllDomains(true));
            } catch (Throwable $e) {
                self::$subscriptionCount = null;
            }
        }

        return self::$subscriptionCount;
    }

    /**
     * The subscriptions' ids by name, for the Restore links of a job's
     * lists (the restore pages open by subscription id); null when Plesk
     * cannot list them. Read once per request.
     *
     * @return ?array<string, int>
     */
    private static function subscriptionIds(): ?array
    {
        if (self::$subscriptionIds === false) {
            try {
                $ids = [];
                foreach (pm_Domain::getAllDomains(true) as $domain) {
                    $ids[(string) $domain->getName()] = (int) $domain->getId();
                }
                self::$subscriptionIds = $ids;
            } catch (Throwable $e) {
                self::$subscriptionIds = null;
            }
        }

        return self::$subscriptionIds;
    }

    /**
     * The words of the items the shown jobs name, read from Plesk in this
     * request (CoverageWords); none when Plesk cannot be asked, and every
     * item then reads as could not be read now, never as gone. Without
     * $resellerRetry (the page reloads while a job runs) no reseller is
     * asked about a plan the administrator's read does not name.
     *
     * @param list<array<string, mixed>> $records
     * @return array<string, mixed>
     */
    private static function words(array $records, bool $resellerRetry): array
    {
        try {
            return (new CoverageWords())->read($records, $resellerRetry);
        } catch (Throwable $e) {
            return CoverageWords::nothingRead($records);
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
