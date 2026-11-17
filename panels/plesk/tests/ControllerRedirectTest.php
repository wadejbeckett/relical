<?php

declare(strict_types=1);

namespace Noiz\Relical\Tests;

use Noiz\Relical\Overview;
use PHPUnit\Framework\TestCase;

/**
 * The controllers redirect to absolute paths (pm_Context::getBaseUrl(),
 * getActionUrl()). Zend's _redirect() prepends the request's base URL
 * (/modules/relical/index.php) unless told not to, which on Plesk 18.0.81
 * sent every such redirect to /modules/relical/index.php/modules/relical/...
 * (seen in the Docker Plesk test).
 */
final class ControllerRedirectTest extends TestCase
{
    public function testEveryRedirectKeepsItsAbsolutePath(): void
    {
        $calls = 0;
        foreach (glob(__DIR__ . '/../plib/controllers/*.php') ?: [] as $file) {
            preg_match_all('/->_redirect\((.*)\);/', (string) file_get_contents($file), $m);
            foreach ($m[1] as $args) {
                $calls++;
                self::assertStringContainsString("['prependBase' => false]", $args, basename($file));
            }
        }
        self::assertGreaterThan(0, $calls);
    }

    /**
     * Overview (index/index) only reads; the 0.3.0 settings page lives at
     * index/settings with its two forms, and its saves, like every 0.3.0
     * screen's back link, Cancel and redirect, go back to it rather than
     * to Overview (pm_Context::getBaseUrl(), which opens index/index).
     */
    public function testTheSettingsPageKeepsItsFormsAndItsScreensReturnToIt(): void
    {
        $source = (string) file_get_contents(__DIR__ . '/../plib/controllers/IndexController.php');
        preg_match_all('/public function (\w+)Action\(\)\s*\{(.*?)\n    \}/s', $source, $m, PREG_SET_ORDER);
        $bodies = [];
        foreach ($m as [, $action, $body]) {
            $bodies[$action] = $body;
        }

        self::assertArrayHasKey('index', $bodies);
        self::assertArrayHasKey('settings', $bodies);
        self::assertStringNotContainsString('isPost()', $bodies['index'], 'Overview takes no POST');
        self::assertStringNotContainsString('settingsForm()', $bodies['index']);
        self::assertStringContainsString('$this->settingsForm()', $bodies['settings']);
        self::assertStringContainsString('$this->archiveForm()', $bodies['settings']);
        self::assertStringContainsString("\$this->_helper->json(['redirect' => self::settingsUrl()]);", $bodies['settings']);
        self::assertStringNotContainsString('getBaseUrl()', $source, 'every 0.3.0 screen returns to index/settings');
        self::assertSame(1, preg_match("/private static function settingsUrl\(\): string\s*\{\s*return pm_Context::getActionUrl\('index', 'settings'\);/", $source));
    }

    /**
     * Overview counts a running job by the job locks that are held, not
     * by its last result: indexAction reads running.php, turns it into
     * locks with BackupJobsView::locks and gives their 'jobs' list to the
     * Jobs tile (Overview::jobsTile, tested in OverviewPageTest). Without
     * that last argument the tile never says "n running".
     */
    public function testOverviewGivesTheHeldJobLocksToTheJobsTile(): void
    {
        $source = (string) file_get_contents(__DIR__ . '/../plib/controllers/IndexController.php');
        self::assertSame(1, preg_match('/public function indexAction\(\)\s*\{(.*?)\n    \}/s', $source, $m));
        $body = $m[1];

        self::assertSame(1, preg_match('/\$(\w+) = RootScripts::run\(\'running\.php\', \[\], self::SCRIPT_TIMEOUT\);/', $body, $run), 'Overview reads the held locks');
        self::assertSame(1, preg_match('/\$(\w+) = BackupJobsView::locks\(\$' . $run[1] . '\[\'code\'\] === 0 \? \$' . $run[1] . '\[\'data\'\] : null, RootScripts::error\(\$' . $run[1] . '\)\);/', $body, $locks), 'running.php goes through BackupJobsView::locks');
        self::assertSame(1, preg_match('/Overview::jobsTile\(\$records, \$results, self::zone\(\), new DateTimeImmutable\(\'now\'\), \$' . $locks[1] . '\[\'jobs\'\]\);/', $body), 'the Jobs tile gets the held job locks');
    }

    /**
     * Every POST of the Jobs pages that changes something (Add job, a
     * job's Save, Run now, Run all jobs now) is answered with Plesk's JSON
     * redirect, to an absolute action URL, and Run now's GET only
     * redirects to the job's page. jobs/next-runs changes nothing and
     * answers its lines as JSON (its own test below).
     */
    public function testEveryPostOfTheJobsPagesAnswersWithAJsonRedirect(): void
    {
        $source = (string) file_get_contents(__DIR__ . '/../plib/controllers/JobsController.php');
        preg_match_all('/public function (\w+)Action\(\)\s*\{(.*?)\n    \}/s', $source, $m, PREG_SET_ORDER);
        $posts = [];
        foreach ($m as [, $action, $body]) {
            if (!str_contains($body, 'isPost()')) {
                self::assertStringNotContainsString('RootScripts::start', $body, $action . ' starts nothing on a GET');
                continue;
            }
            if ($action === 'nextRuns' || $action === 'coverage') {
                continue;
            }
            $posts[] = $action;
            self::assertMatchesRegularExpression("/\\\$this->_helper->json\(\['redirect' => (pm_Context::getActionUrl\('(jobs', '\w+|index', 'index)'\)|\\\$this->jobUrl\(\\\$id\)|\\\$back)\]\);/", $body, $action);
        }
        self::assertSame(['add', 'edit', 'run', 'runAll'], $posts);
        self::assertSame(1, preg_match('/public function runAction\(\)\s*\{(.*?)\n    \}/s', $source, $run));
        self::assertMatchesRegularExpression("/if \(!\\\$request->isPost\(\)\) \{\s*\\\$this->_helper->viewRenderer->setNoRender\(true\);\s*\\\$this->_redirect\(\\\$this->jobUrl\(\\\$id\), \['prependBase' => false\]\);\s*return;/", $run[1]);
        // Run now, and Save and run now once the job is stored (SCREENS-3 6j): no other start.
        self::assertSame(2, substr_count($source, 'RootScripts::startBackupJob('), 'Run now and Save and run now');
        // The job page's Run now is a plain form of its own (one Plesk form
        // on a page): after the decision it is sent back to the job's page
        // with an HTTP redirect; Plesk's way of posting gets the JSON one.
        self::assertMatchesRegularExpression(
            "/BackupJobsView::runNow\(.*?if \(!\\\$request->isXmlHttpRequest\(\)\) \{\s*\\\$this->_helper->viewRenderer->setNoRender\(true\);\s*\\\$this->_redirect\(\\\$this->jobUrl\(\\\$id\), \['prependBase' => false\]\);\s*return;\s*\}\s*\\\$this->_helper->json\(\['redirect' => \\\$this->jobUrl\(\\\$id\)\]\);\s*$/s",
            $run[1]
        );

        // The start is only ever BackupJobsView::runNow()'s, which starts
        // nothing unless Plesk's form (with its forgery token) is valid
        // and no run holds a lock (BackupJobsViewTest); the controller
        // hands it the form's own answer, the locks and the start.
        self::assertMatchesRegularExpression(
            '/BackupJobsView::runNow\(\s*\$form->isValid\(\$request->getPost\(\)\),\s*\$id,\s*\$name,\s*fn \(\): array => \$this->locks\(\),\s*static fn \(\): \?string => RootScripts::startBackupJob\(\$id\)\s*\)/',
            $run[1]
        );
        self::assertStringNotContainsString('isValid', preg_replace('/BackupJobsView::runNow\(.*?\);/s', '', $run[1]) ?? '', 'no second check of the form decides the start');
        self::assertStringNotContainsString('BackupJobsView::busy(', $run[1], 'the decision is runNow()\'s alone');
    }

    /**
     * jobs/next-runs (SCREENS-3 6e): a GET goes to the Jobs list before
     * anything is read or run; a POST is decided by
     * BackupJobsView::nextRuns(), handed Plesk's form's own answer (its
     * forgery token), which asks the core through cli.php with the short
     * timeout and reads a saved job through jobs.php get; it starts
     * nothing and stores nothing, and answers JSON.
     */
    public function testNextRunsIsPostOnlyAndAsksTheCoreOnlyThroughTheView(): void
    {
        $source = (string) file_get_contents(__DIR__ . '/../plib/controllers/JobsController.php');
        self::assertSame(1, preg_match('/public function nextRunsAction\(\)\s*\{(.*?)\n    \}/s', $source, $m));
        $body = $m[1];

        self::assertMatchesRegularExpression("/^\s*\\\$request = \\\$this->getRequest\(\);\s*if \(!\\\$request->isPost\(\)\) \{\s*\\\$this->_helper->viewRenderer->setNoRender\(true\);\s*\\\$this->_redirect\(pm_Context::getActionUrl\('jobs', 'index'\), \['prependBase' => false\]\);\s*return;\s*\}/", $body);
        $get = (int) strpos($body, 'return;');
        foreach (['BackupJobsView::nextRuns(', 'nextRunsForm()', 'nextRunsCli()', 'savedRecord('] as $call) {
            $at = strpos($body, $call);
            self::assertTrue($at !== false && $at > $get, $call . ' comes after the GET has gone');
        }
        self::assertMatchesRegularExpression(
            '/\$answer = BackupJobsView::nextRuns\(\s*\$this->nextRunsForm\(\)->isValid\(\$post\),\s*static fn \(string \$element\): mixed => \$post\[\$element\] \?\? null,\s*fn \(string \$id\): \?array => \$this->savedRecord\(\$id\),\s*self::nextRunsCli\(\),\s*new DateTimeImmutable\(\'now\'\)\s*\);\s*\$this->_helper->json\(\$answer\);\s*$/s',
            $body
        );
        self::assertSame(1, substr_count($body, 'isValid'), 'no second check of the form');
        foreach (['RootScripts', 'jobsPhp', 'startBackupJob', '_status'] as $absent) {
            self::assertStringNotContainsString($absent, $body, $absent);
        }
        self::assertMatchesRegularExpression("/private static function nextRunsCli\(\): callable\s*\{\s*return static fn \(array \\\$args\): array => RootScripts::run\('cli\.php', \\\$args, self::NEXT_RUNS_TIMEOUT\);/", $source);
        self::assertStringContainsString('private const NEXT_RUNS_TIMEOUT = 10.0;', $source);
        self::assertMatchesRegularExpression("/private function savedRecord\(string \\\$id\): \?array\s*\{\s*\\\$result = RootScripts::run\('jobs\.php', \['get', \\\$id\], self::SCRIPT_TIMEOUT\);/", $source);
        self::assertMatchesRegularExpression("/private function nextRunsForm\(\): pm_Form_Simple\s*\{\s*\\\$form = new pm_Form_Simple\(\);\s*\\\$form->setAction\(pm_Context::getActionUrl\('jobs', 'next-runs'\)\);\s*\\\$form->addControlButtons/", $source, 'only the forgery token is checked');

        // Add a job and a saved job's page render both lines for the values they open with.
        foreach (['add', 'edit'] as $action) {
            self::assertSame(1, preg_match('/public function ' . $action . 'Action\(\)\s*\{(.*?)\n    \}/s', $source, $a));
            self::assertSame(1, substr_count($a[1], 'BackupJobsView::forecast('), $action . ': one call of next-runs per page');
            self::assertStringContainsString('BackupJobsView::withPostedMinutes(', $a[1], $action);
        }
    }

    /**
     * jobs/coverage (SCREENS-4 3b, 3c; task S4-E4a): a GET goes to the
     * Jobs list before anything runs; a POST is decided by
     * BackupJobsView::coverage(), handed Plesk's form's own answer (its
     * forgery token, a form that holds nothing else), which runs
     * coverage.php as root with the page limit Overview::TIMEOUT (21 s);
     * it starts nothing and stores nothing, and answers JSON.
     */
    public function testCoverageIsPostOnlyAndRunsTheScriptOnlyThroughTheView(): void
    {
        $source = (string) file_get_contents(__DIR__ . '/../plib/controllers/JobsController.php');
        self::assertSame(1, preg_match('/public function coverageAction\(\)\s*\{(.*?)\n    \}/s', $source, $m));
        $body = $m[1];

        self::assertMatchesRegularExpression("/^\s*\\\$request = \\\$this->getRequest\(\);\s*if \(!\\\$request->isPost\(\)\) \{\s*\\\$this->_helper->viewRenderer->setNoRender\(true\);\s*\\\$this->_redirect\(pm_Context::getActionUrl\('jobs', 'index'\), \['prependBase' => false\]\);\s*return;\s*\}/", $body);
        $get = (int) strpos($body, 'return;');
        foreach (['BackupJobsView::coverage(', 'coverageForm()', 'RootScripts::run('] as $call) {
            $at = strpos($body, $call);
            self::assertTrue($at !== false && $at > $get, $call . ' comes after the GET has gone');
        }
        self::assertMatchesRegularExpression(
            '/\$post = \$request->getPost\(\);\s*\$answer = BackupJobsView::coverage\(\s*\$this->coverageForm\(\)->isValid\(\$post\),\s*static fn \(string \$element\): mixed => \$post\[\$element\] \?\? null,\s*static fn \(array \$args\): array => RootScripts::run\(\'coverage\.php\', \$args, Overview::TIMEOUT\)\s*\);\s*\$this->_helper->json\(\$answer\);\s*$/s',
            $body
        );
        self::assertSame(1, substr_count($body, 'isValid'), 'no second check of the form');
        foreach (['jobsPhp', 'startBackupJob', 'savedRecord', '_status'] as $absent) {
            self::assertStringNotContainsString($absent, $body, $absent);
        }
        self::assertSame(21.0, Overview::TIMEOUT);
        self::assertMatchesRegularExpression("/private function coverageForm\(\): pm_Form_Simple\s*\{\s*\\\$form = new pm_Form_Simple\(\);\s*\\\$form->setAction\(pm_Context::getActionUrl\('jobs', 'coverage'\)\);\s*\\\$form->addControlButtons\(\[[^\]]*\]\);\s*return \\\$form;\s*\}/", $source, 'only the forgery token is checked');
        // The action stands after jobs/next-runs.
        self::assertLessThan(strpos($source, 'public function coverageAction()'), strpos($source, 'public function nextRunsAction()'));
    }

    /**
     * Add a job (SCREENS-3 6a, 6b, 6j): the job names are read before the
     * form is built, so a blank form opens on the first free "Daily
     * backup"; a stored job is started only through
     * BackupJobsView::runNow(), and only when the hidden field of Save and
     * run now was posted; then the answer leads to the job's own page,
     * else to the Jobs list.
     */
    public function testAddAJobReadsTheNamesFirstAndStartsOnlyThroughRunNow(): void
    {
        $source = (string) file_get_contents(__DIR__ . '/../plib/controllers/JobsController.php');
        self::assertSame(1, preg_match('/public function addAction\(\)\s*\{(.*?)\n    \}/s', $source, $m));
        $body = $m[1];

        self::assertLessThan(
            strpos($body, 'BackupJobsView::addFields('),
            strpos($body, '$jobs = $this->records();'),
            'the names are read before the form is built'
        );
        // The names come from the one list read above, not from a second call to jobs.php.
        self::assertStringContainsString("BackupJobsView::addFields(\$destinations, \$from, BackupJobsView::namesOf(\$jobs))", $body);
        self::assertStringNotContainsString('jobNames()', $body);
        // The count of subscriptions is read once, so the line and its
        // helper cannot disagree and Plesk lists the domains once.
        self::assertSame(1, substr_count($body, 'self::subscriptionCount()'), 'one count per page');
        self::assertStringContainsString('BackupJobsView::subscriptionCount($count)', $body);
        self::assertStringContainsString('BackupJobsView::subscriptionsHelp($count)', $body);
        self::assertStringContainsString("\$runNow = \$form->getValue(BackupJobsView::ELEMENTS['run_now']) === '1';", $body);
        self::assertStringContainsString("\$this->stored(\$form, \$outcome, \$runNow)", $body);
        // Plain Save goes to the Jobs list (J1); only Save and run now goes
        // to the job's page (J2, J3): the choice is BackupJobsView::addedGoesToJob().
        self::assertMatchesRegularExpression(
            "/if \(BackupJobsView::addedGoesToJob\(\\\$runNow, \\\$outcome\)\) \{\s*\\\$this->_helper->json\(\['redirect' => \\\$this->jobUrl\(\\\$outcome\['id'\]\)\]\);\s*return;\s*\}\s*\\\$this->_helper->json\(\['redirect' => pm_Context::getActionUrl\('jobs', 'index'\)\]\);/",
            $body,
            'to the job\'s page after Save and run now, else to the Jobs list'
        );
        self::assertStringNotContainsString('startBackupJob', $body, 'the start is not the action\'s own');

        // The start is BackupJobsView::afterAdd()'s (runNow() inside), with the job just stored.
        self::assertSame(1, preg_match('/private function stored\(pm_Form_Simple \$form, array \$outcome, bool \$runNow\): bool\s*\{(.*?)\n    \}/s', $source, $s));
        self::assertMatchesRegularExpression(
            '/\$after = BackupJobsView::afterAdd\(\s*\$outcome,\s*\$runNow,\s*fn \(\): array => \$this->locks\(\),\s*static fn \(\): \?string => RootScripts::startBackupJob\(\$id\)\s*\);/',
            $s[1]
        );
        self::assertMatchesRegularExpression('/if \(\$after\[\'started\'\]\) \{\s*\$this->waitForStart\(\$id\);/', $s[1], 'the job\'s page shows Running');
        self::assertStringContainsString("\$this->_status->addMessage(\$after['level'], \$after['message']);", $s[1], 'J1, J2 or J3');
        self::assertLessThan(strpos($s[1], 'BackupJobsView::afterAdd('), strpos($s[1], "if (!\$outcome['stored'])"), 'nothing starts unless stored');
        self::assertStringNotContainsString('addMessage(\'info\'', $s[1], 'the message and its level are the view\'s');
    }

    /**
     * Run all jobs now (jobs/run-all) runs only on a POST that Plesk's form
     * (with its forgery token) finds valid, as RunAllJobs::decide()
     * decides; a GET only goes back and starts nothing; a customer never
     * reaches it (init() refuses every viewer who is not the
     * administrator). The jobs are job-run.php all's, read as root: the
     * action reads no job from the request. Back is the Jobs list for
     * `return` = jobs and Overview for anything else (SCREENS-3 8a): the
     * request's `return` is read once, only compared by
     * RunAllJobs::returnTo(), and never becomes an address.
     */
    public function testRunAllJobsNowIsPostOnlyAdministratorOnlyAndNamesNoJobFromTheRequest(): void
    {
        $source = (string) file_get_contents(__DIR__ . '/../plib/controllers/JobsController.php');
        self::assertSame(1, preg_match('/public function init\(\)\s*\{\s*parent::init\(\);\s*if \(!pm_Session::getClient\(\)->isAdmin\(\)\) \{\s*throw new pm_Exception\(\'Permission denied\'\);\s*\}/', $source));
        self::assertSame(1, preg_match('/public function runAllAction\(\)\s*\{(.*?)\n    \}/s', $source, $m));
        $body = $m[1];

        // Where it goes back: two fixed action URLs, chosen by returnTo() alone.
        self::assertMatchesRegularExpression(
            "/^\s*\\\$request = \\\$this->getRequest\(\);\s*\\\$back = RunAllJobs::returnTo\(\\\$request->getParam\(RunAllJobs::RETURN_FIELD\)\) === RunAllJobs::RETURN_JOBS\s*\? pm_Context::getActionUrl\('jobs', 'index'\)\s*: pm_Context::getActionUrl\('index', 'index'\);/",
            $body
        );
        self::assertSame(1, substr_count($body, 'getParam('), 'the request is read once, for return');
        self::assertStringNotContainsString('getPost(\'', $body);
        // A GET goes back before anything is read or run.
        self::assertMatchesRegularExpression("/;\s*if \(!\\\$request->isPost\(\)\) \{\s*\\\$this->_helper->viewRenderer->setNoRender\(true\);\s*\\\$this->_redirect\(\\\$back, \['prependBase' => false\]\);\s*return;\s*\}/", $body);
        $get = (int) strpos($body, 'return;');
        foreach (['RunAllJobs::decide(', 'RootScripts', 'jobNames('] as $call) {
            $at = strpos($body, $call);
            self::assertTrue($at !== false && $at > $get, $call . ' comes after the GET has gone');
        }
        // The decision is RunAllJobs::decide()'s, handed Plesk's form's own answer and job-run.php all.
        self::assertMatchesRegularExpression(
            '/RunAllJobs::decide\(\s*\$this->runAllForm\(\)->isValid\(\$request->getPost\(\)\),\s*static fn \(\): array => RootScripts::run\(\'job-run.php\', \[RunAllJobs::ARGUMENT\], RunAllJobs::TIMEOUT\),\s*fn \(\): array => \$this->jobNames\(\)\s*\)/',
            $body
        );
        self::assertSame(1, substr_count($body, 'isValid'), 'no second check of the form');
        self::assertStringNotContainsString('startBackupJob', $body);
        // The plain form's redirect and the JSON redirect go to the same place.
        self::assertMatchesRegularExpression(
            "/if \(!\\\$request->isXmlHttpRequest\(\)\) \{\s*\\\$this->_helper->viewRenderer->setNoRender\(true\);\s*\\\$this->_redirect\(\\\$back, \['prependBase' => false\]\);\s*return;\s*\}\s*\\\$this->_helper->json\(\['redirect' => \\\$back\]\);\s*$/s",
            $body
        );
        self::assertSame(2, substr_count($body, '$back, [\'prependBase\' => false]'), 'the GET and the plain post');

        // Overview and the Jobs list render the same form only for its token and never echo a Plesk form.
        $index = (string) file_get_contents(__DIR__ . '/../plib/controllers/IndexController.php');
        $form = '/private function runAllForm\(\): pm_Form_Simple\s*\{\s*\$form = new pm_Form_Simple\(\);\s*\$form->setAction\(pm_Context::getActionUrl\(\'jobs\', \'run-all\'\)\);/';
        self::assertMatchesRegularExpression($form, $source);
        self::assertMatchesRegularExpression($form, $index);
        self::assertStringContainsString("\$this->view->runAllUrl = pm_Context::getActionUrl('jobs', 'run-all');", $index);
        self::assertSame(1, preg_match('/public function indexAction\(\)\s*\{(.*?)\n    \}/s', $source, $jobsIndex));
        self::assertStringContainsString("\$this->view->runAllUrl = pm_Context::getActionUrl('jobs', 'run-all');", $jobsIndex[1]);
        self::assertStringContainsString('$this->view->tokenForm = $this->runAllForm();', $jobsIndex[1]);
        self::assertStringNotContainsString('isPost', $jobsIndex[1], 'the Jobs list only reads');
        foreach (['index/index.phtml', 'jobs/index.phtml'] as $file) {
            $view = (string) file_get_contents(__DIR__ . '/../plib/views/scripts/' . $file);
            self::assertStringNotContainsString('echo $this->tokenForm', $view, $file);
            self::assertStringContainsString('BackupJobsView::formToken((string) $this->tokenForm)', $view, $file);
        }
    }

    /**
     * Turn off and Turn on (jobs/turn-off, jobs/turn-on) change a job only
     * on a POST that Plesk's form (with its forgery token) finds valid, as
     * BackupJobsView::switchJob() decides; a GET only goes to the job's
     * page and changes nothing; a customer never reaches them, because the
     * controller refuses every viewer who is not the administrator before
     * any action runs. After the change, back to the job's page: an HTTP
     * redirect for the page's plain form, the JSON redirect for Plesk's way
     * of posting.
     */
    public function testTurnOffAndTurnOnArePostOnlyAndAdministratorOnly(): void
    {
        $source = (string) file_get_contents(__DIR__ . '/../plib/controllers/JobsController.php');

        // Every action, these two among them, runs after init(), which refuses all but the administrator.
        self::assertSame(1, preg_match('/public function init\(\)\s*\{\s*parent::init\(\);\s*if \(!pm_Session::getClient\(\)->isAdmin\(\)\) \{\s*throw new pm_Exception\(\'Permission denied\'\);\s*\}/', $source));
        self::assertSame(1, preg_match('/public function turnOffAction\(\)\s*\{\s*\$this->switchJob\(false\);\s*\}/', $source), 'jobs/turn-off');
        self::assertSame(1, preg_match('/public function turnOnAction\(\)\s*\{\s*\$this->switchJob\(true\);\s*\}/', $source), 'jobs/turn-on');
        self::assertSame(1, preg_match('/private function switchJob\(bool \$on\): void\s*\{(.*?)\n    \}/s', $source, $m));
        $body = $m[1];

        // A GET redirects to the job's page before anything is read or changed.
        self::assertMatchesRegularExpression("/^\s*\\\$request = \\\$this->getRequest\(\);\s*\\\$id = \\\$this->jobIdParam\([^;]*\);\s*if \(!\\\$request->isPost\(\)\) \{\s*\\\$this->_helper->viewRenderer->setNoRender\(true\);\s*\\\$this->_redirect\(\\\$this->jobUrl\(\\\$id\), \['prependBase' => false\]\);\s*return;\s*\}/", $body);
        $get = (int) strpos($body, 'return;');
        foreach (['switchJob(', 'record(', 'jobsPhp(', 'RootScripts'] as $call) {
            $at = strpos($body, $call);
            self::assertTrue($at === false || $at > $get, $call . ' comes after the GET has gone');
        }
        // The decision is BackupJobsView::switchJob()'s, handed Plesk's form's own answer.
        self::assertMatchesRegularExpression(
            '/BackupJobsView::switchJob\(\s*\$form->isValid\(\$request->getPost\(\)\),\s*\$on,\s*\$this->record\(\$id\),\s*\$form->getValue\(BackupJobsView::REV_ELEMENT\),\s*\$this->actor\(\),\s*\$this->jobsPhp\(\)\s*\)/',
            $body
        );
        self::assertSame(1, substr_count($body, 'isValid'), 'no second check of the form');
        self::assertStringContainsString("\$this->runForm(\$id, \$on ? 'turn-on' : 'turn-off')", $body);
        self::assertMatchesRegularExpression(
            "/if \(!\\\$request->isXmlHttpRequest\(\)\) \{\s*\\\$this->_helper->viewRenderer->setNoRender\(true\);\s*\\\$this->_redirect\(\\\$this->jobUrl\(\\\$id\), \['prependBase' => false\]\);\s*return;\s*\}\s*\\\$this->_helper->json\(\['redirect' => \\\$this->jobUrl\(\\\$id\)\]\);\s*$/s",
            $body
        );
        // Turn off and Turn on check the revision the page was built from.
        self::assertMatchesRegularExpression("/if \(\\\$action !== 'run'\) \{\s*\\\$form->addElement\('hidden', BackupJobsView::REV_ELEMENT/", $source);
    }

    /**
     * A message queued with _status->addMessage shows on the next page
     * the browser opens. Plesk answers its own form posts with JSON that
     * carries the field errors only, so a message queued on a refused
     * save waited for whichever page came next (browser-check.md, slice
     * 3, finding 2: "Error: ..." above the next page's "saved"). Jobs
     * queues a message only on a path that ends in a redirect: Run now,
     * Run all jobs now, Turn off and Turn on, a job stored by Add a job
     * (J1, J2, J3) and a saved job's "saved". Every refusal stands under
     * a field, one for a field the form lacks and a whole refused save
     * under Name.
     */
    public function testJobsQueuesAMessageOnlyOnAPathThatEndsInARedirect(): void
    {
        $source = (string) file_get_contents(__DIR__ . '/../plib/controllers/JobsController.php');
        preg_match_all('/(?:public|private|protected) (?:static )?function (\w+)\([^)]*\)(?::\s*[\w?|]+)?\s*\{(.*?)\n    \}/s', $source, $m, PREG_SET_ORDER);
        $bodies = [];
        foreach ($m as [, $name, $body]) {
            $bodies[$name] = $body;
        }
        $queuing = array_keys(array_filter($bodies, static fn (string $body): bool => str_contains($body, '_status->addMessage')));
        self::assertSame(['runAction', 'runAllAction', 'switchJob', 'stored', 'saved'], $queuing, 'a new place that queues a message is checked here first');
        self::assertSame(5, substr_count($source, '_status->addMessage'), 'one in each');

        // Run now, Run all jobs now, Turn off and Turn on: from the message
        // on, every way out of the action is a redirect.
        foreach (['runAction', 'runAllAction', 'switchJob'] as $name) {
            $after = substr($bodies[$name], (int) strpos($bodies[$name], '_status->addMessage'));
            $ways = explode('return;', $after);
            $last = array_pop($ways);
            foreach ($ways as $way) {
                self::assertMatchesRegularExpression('/->_redirect\(|json\(\[\'redirect\' => /', $way, $name . ': a return without a redirect after the message');
            }
            self::assertMatchesRegularExpression("/\\\$this->_helper->json\(\['redirect' => [^;]+\]\);\s*$/", $last, $name . ': it ends in the JSON redirect');
        }

        // Add a job: refusals under their fields, a message only once the
        // job is stored, and a stored job is answered with a redirect.
        $stored = $bodies['stored'];
        self::assertSame(1, preg_match("/if \(!\\\$outcome\['stored'\]\) \{\s*\\\$this->refusal\(\\\$form, \\\$outcome\);\s*return false;\s*\}/", $stored), 'refused: under the fields, nothing queued');
        self::assertLessThan(strpos($stored, '_status->addMessage'), strpos($stored, 'return false;'));
        self::assertMatchesRegularExpression("/\\\$this->_status->addMessage\(\\\$after\['level'\], \\\$after\['message'\]\);\s*return true;\s*$/", $stored);
        self::assertMatchesRegularExpression(
            "/if \(\\\$outcome !== null && \\\$this->stored\(\\\$form, \\\$outcome, \\\$runNow\)\) \{\s*if \(BackupJobsView::addedGoesToJob\(\\\$runNow, \\\$outcome\)\) \{\s*\\\$this->_helper->json\(\['redirect' => \\\$this->jobUrl\(\\\$outcome\['id'\]\)\]\);\s*return;\s*\}\s*\\\$this->_helper->json\(\['redirect' => pm_Context::getActionUrl\('jobs', 'index'\)\]\);\s*return;\s*\}/",
            $bodies['addAction']
        );

        // A saved job's page: its message only when the job was stored, which the action answers with a redirect.
        $saved = $bodies['saved'];
        self::assertMatchesRegularExpression("/if \(!\\\$outcome\['stored'\]\) \{\s*\\\$this->refusal\(\\\$form, \\\$outcome\);\s*return false;\s*\}/", $saved);
        self::assertLessThan(strpos($saved, '_status->addMessage'), strpos($saved, 'return false;'));
        self::assertMatchesRegularExpression("/\\\$this->saved\(\\\$form, BackupJobsView::saveJob\([^;]*\)\)\) \{\s*\\\$this->_helper->json\(\['redirect' => \\\$this->jobUrl\(\\\$id\)\]\);\s*return;\s*\}/", $bodies['editAction']);

        // Every refusal under a field: one for a field the form lacks, and
        // a whole refused save whose message no field carries, under Name.
        $refusal = $bodies['refusal'] ?? '';
        self::assertStringContainsString("\$name = \$form->getElement(BackupJobsView::ELEMENTS['name']);", $refusal);
        self::assertStringContainsString('$field = $form->getElement($element) ?? $name;', $refusal);
        self::assertMatchesRegularExpression("/if \(\\\$outcome\['message'\] !== '' && !in_array\(\\\$outcome\['message'\], \\\$outcome\['errors'\], true\)\) \{\s*\\\$name->addError\(\\\$outcome\['message'\]\);\s*\}/", $refusal);
        self::assertStringNotContainsString('addMessage', $refusal);
    }
}
