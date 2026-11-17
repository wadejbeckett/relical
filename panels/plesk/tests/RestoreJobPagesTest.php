<?php

declare(strict_types=1);

namespace Noiz\Relical\Tests;

use Noiz\Relical\BackupJobRules;
use Noiz\Relical\Inventory;
use Noiz\Relical\RestoreRequest;
use PHPUnit\Framework\TestCase;

/**
 * Restore from a chosen job (contract 0.4.0, "Reading a job") as far as it
 * can be read without Plesk: the controller and the two root scripts are
 * read as source; RestoreRequestTest, RestoreStoreTest, CommandTest and
 * RestoreViewTest cover the functions they call.
 */
final class RestoreJobPagesTest extends TestCase
{
    private const CONTROLLER = __DIR__ . '/../plib/controllers/RestoreController.php';
    private const SCRIPTS = __DIR__ . '/../plib/scripts/';

    private static function source(string $file): string
    {
        return (string) file_get_contents($file);
    }

    /** The body of one method of the controller. */
    private static function method(string $signature): string
    {
        $source = self::source(self::CONTROLLER);
        $at = strpos($source, $signature);
        self::assertIsInt($at, $signature);
        $end = strpos($source, "\n    }\n", $at);

        return substr($source, $at, (int) $end - $at);
    }

    public function testTheJobIsTakenOnlyFromTheListTheRootScriptReturns(): void
    {
        $source = self::source(self::CONTROLLER);
        // The request's job is read in two places: handed to the choice from
        // the list, and on the status page only to the check of its form,
        // which carries it on to the page's links and reads nothing with it
        // (testAStatusPageKeepsTheJobItWasStartedFrom).
        self::assertSame(2, substr_count($source, "getParam('job')"));
        self::assertSame(1, substr_count(self::method('public function statusAction()'), "getParam('job')"));
        self::assertStringContainsString("\$job = RestoreRequest::job(\$list['jobs'], \$this->getRequest()->getParam('job'), \$this->access->isAdmin(), \$nightly);", $source);
        $choose = self::method('private function chooseJob(string $unit): bool');
        self::assertStringContainsString('$list = $this->jobList();', $choose);
        // The nightly backup is offered only with jobs and the 0.3.0 settings, read
        // from pm_Settings without a root process; the page offers what job() accepts.
        self::assertStringContainsString("\$nightly = \$list['jobs'] !== [] && self::nightlyBackup();", $choose);
        self::assertStringContainsString('$this->view->jobChoices = RestoreRequest::jobChoices($this->jobs, $nightly, $this->subscription());', $choose);
        self::assertMatchesRegularExpression('/private static function nightlyBackup\(\): bool\s*\{\s*return ConfigWriter::hasSettings\(Settings::fromPlesk\(\)->configInput\(\)\);\s*\}/', $source);
        self::assertLessThan(strpos($choose, '$this->job = $job;'), strpos($choose, 'RestoreRequest::job('));
        self::assertStringContainsString("RestoreRequest::jobUnit(\$list['jobs'], \$job, \$unit);", $choose);
        // Refused: back to the restore points with the reason, nothing read.
        self::assertMatchesRegularExpression("/catch \\(InvalidArgumentException \\\$e\\) \\{\\s*\\\$this->_status->addMessage\\('error', \\\$e->getMessage\\(\\)\\);\\s*\\\$this->redirectTo\\(\\\$this->url\\('index'\\)\\);\\s*return false;/", $choose);

        // The list is the one RestoreFlow::backups() read right after the gate (a customer's is never used: RestoreFlowTest).
        $list = self::method('private function jobList(): array');
        self::assertStringContainsString("return ['jobs' => \$this->reads['jobs'], 'error' => \$this->reads['error']];", $list);
        $flow = self::source(__DIR__ . '/../plib/library/Relical/RestoreFlow.php');
        self::assertStringContainsString("\$run('restore-read.php', RestoreRequest::jobsRead((string) \$access->subscription()), \$timeout)", $flow);
        self::assertStringContainsString("RestoreRequest::jobs(\$result['data'])", $flow);
    }

    /**
     * Every reading page chooses its job right after the gate and the
     * read of the job list: the restore points, mail (SCREENS-3 9),
     * files and database pages; the status page never.
     */
    public function testThePagesThatReadAJobChooseItRightAfterTheGate(): void
    {
        foreach (['index' => "''", 'mail' => "'mail'", 'files' => "'files'", 'database' => "'db'"] as $action => $unit) {
            self::assertMatchesRegularExpression(
                '/public function ' . $action . 'Action\(\)\s*\{\s*if \(!\$this->gate\(\'' . $action . '\'\)\) \{\s*return;\s*\}\s*if \(!\$this->backups\(\'' . $action . '\'\)\) \{\s*return;\s*\}\s*if \(!\$this->chooseJob\(' . preg_quote($unit, '/') . '\)\) \{\s*return;\s*\}/',
                self::source(self::CONTROLLER),
                $action
            );
        }
        $status = self::method('public function statusAction()');
        self::assertStringNotContainsString('chooseJob', $status);
        self::assertStringNotContainsString('$this->job', $status);
        self::assertStringNotContainsString('backups(', $status);
        self::assertStringNotContainsString('jobList(', $status);
        // The mail restore names the chosen job; the mailboxes are the live ones, read without a job.
        $mail = self::method('public function mailAction()');
        self::assertStringContainsString("RestoreRequest::mail(\$this->subscription(), \$form->getValues(), \$mailboxes['mailboxes'], \$points['points'], \$this->job)", $mail);
        self::assertLessThan(strpos($mail, '$points = $this->restorePoints();'), strpos($mail, "\$this->chooseJob('mail')"), 'the job is chosen before its points are read');
        self::assertStringContainsString("RootScripts::run('restore-read.php', ['mailboxes', \$this->subscription()], self::SCRIPT_TIMEOUT)", self::source(self::CONTROLLER));
    }

    public function testEveryReadAndRestoreOfTheChosenJobNamesIt(): void
    {
        $source = self::source(self::CONTROLLER);
        self::assertStringContainsString("RootScripts::run('restore-read.php', RestoreRequest::snapshotsRead(\$this->subscription(), \$this->job), self::SCRIPT_TIMEOUT)", $source);
        self::assertStringContainsString("RootScripts::run('restore-read.php', RestoreRequest::lsRead(\$this->subscription(), \$point['id'], \$path, \$this->job), self::SCRIPT_TIMEOUT)", $source);
        self::assertStringContainsString("RestoreRequest::files(\$this->subscription(), \$form->getValues(), \$points['points'], \$this->job)", $source);
        self::assertStringContainsString("RestoreRequest::database(\$this->subscription(), \$form->getValues(), \$points['points'], \$this->job)", $source);
        // No other read of the subscription's backups.
        self::assertSame(4, substr_count($source, "RootScripts::run('restore-read.php'"), 'snapshots, mailboxes, ls and the status page\'s Plesk configuration points; the jobs in RestoreFlow::backups()');
        self::assertStringContainsString("RestoreRequest::jobFeatures(\$this->jobs, \$this->job, \$this->access->features())", $source);
        // Every link and form keeps the job once a list is there, and only then.
        $url = self::method('private function url(string $action, array $query = []): string');
        self::assertMatchesRegularExpression("/if \\(\\\$this->jobs !== \\[\\]\\) \\{\\s*\\\$query\\['job'\\] = \\\$this->job;\\s*\\}/", $url);
    }

    /**
     * A restore started from a job keeps it: the answer to the mail, files
     * and database forms sends the browser to the status page with the
     * job (url() adds it once the job list is there), and the status page
     * carries the job its URL names on to its reload, Reload now and Back
     * to the backups, so Back opens the restore points of that job. The
     * status page reads no job list for it (one root call on each reload,
     * restore-result.php, as built): the job passes only the check of its
     * form (RestoreRequest::statusJob, RestoreRequestTest), and the page
     * Back opens checks it against the list, as every restore page does.
     * A malformed job is refused as the other restore pages refuse a job
     * they do not offer; without a job in the URL, and for a customer,
     * every link is as built.
     */
    public function testAStatusPageKeepsTheJobItWasStartedFrom(): void
    {
        $source = self::source(self::CONTROLLER);
        // (1) Every restore starts through start(), after its page chose the job.
        self::assertStringContainsString('$this->start($args);', self::method('public function mailAction()'));
        self::assertStringContainsString('$this->start(RestoreRequest::files(', self::method('public function filesAction()'));
        self::assertStringContainsString('$this->start(RestoreRequest::database(', self::method('public function databaseAction()'));
        self::assertStringContainsString("\$args = RestoreRequest::config(", self::method('public function configAction()'));
        self::assertStringContainsString('$this->start($args);', self::method('public function configAction()'));
        self::assertSame(4, substr_count($source, '$this->start('));
        $start = self::method('private function start(array $args): void');
        self::assertStringEndsWith("\$this->answer(\$this->url('status', ['id' => \$id]));", rtrim($start));
        $url = self::method('private function url(string $action, array $query = []): string');
        self::assertMatchesRegularExpression("/\\\$query = \\['dom_id' => \\\$this->domainId\\] \\+ \\\$query;\\s*if \\(\\\$this->jobs !== \\[\\]\\) \\{\\s*\\\$query\\['job'\\] = \\\$this->job;\\s*\\} elseif \\(\\\$this->statusJob !== null\\) \\{\\s*\\\$query\\['job'\\] = \\\$this->statusJob;\\s*\\}/", $url);

        // (2) The status page takes the job right after the gate, before any
        // read, and builds its reload, Reload now and Back with it.
        $status = self::method('public function statusAction()');
        self::assertMatchesRegularExpression(
            "/public function statusAction\\(\\)\\s*\\{\\s*if \\(!\\\$this->gate\\('status'\\)\\) \\{\\s*return;\\s*\\}\\s*try \\{\\s*\\\$this->statusJob = RestoreRequest::statusJob\\(\\\$this->getRequest\\(\\)->getParam\\('job'\\), \\\$this->access->isAdmin\\(\\)\\);\\s*\\} catch \\(InvalidArgumentException \\\$e\\) \\{\\s*\\\$this->_status->addMessage\\('error', \\\$e->getMessage\\(\\)\\);\\s*\\\$this->redirectTo\\(\\\$this->url\\('index'\\)\\);\\s*return;\\s*\\}\\s*\\\$this->view->backUrl = \\\$this->url\\('index'\\);/",
            $source
        );
        self::assertStringContainsString("\$this->view->refreshUrl = \$id !== '' ? \$this->url('status', ['id' => \$id]) : '';", $status);
        // The job is set nowhere else, and only a status page has one.
        self::assertSame(1, substr_count($source, '$this->statusJob = '));
        self::assertStringContainsString('private ?string $statusJob = null;', $source);
        // (3) No job in the URL, or a customer: statusJob() gives null and url()
        // adds nothing; the job list stays empty on the status page.
        self::assertStringNotContainsString('$this->jobs = ', $status);

        // (5) One root call on each reload, as built: the restore's record;
        // a done Plesk configuration file reads its job's restore points once
        // more for the time (configFile()), with the record's own job.
        self::assertSame(1, substr_count($status, 'RootScripts::run('));
        self::assertStringContainsString("RootScripts::run('restore-result.php', [\$id], self::SCRIPT_TIMEOUT)", $status);
        self::assertStringContainsString('$this->view->configFile = $this->configFile($view);', $status);
        $file = self::method('private function configFile(array $view): ?array');
        self::assertMatchesRegularExpression("/if \\(!\\\$this->access->isAdmin\\(\\) \\|\\| \\\$view\\['state'\\] !== 'done' \\|\\| \\\$view\\['unit'\\] !== 'panel-config'\\) \\{\\s*return null;/", $file);
        self::assertStringContainsString("RootScripts::run('restore-read.php', RestoreRequest::snapshotsRead(\$this->subscription(), \$view['request']['job'] ?? ''), self::SCRIPT_TIMEOUT)", $file);
    }

    /**
     * SCREENS-4 7, Save as a file: the gate (an administrator only), the
     * job list, the job chosen from it that backs up Plesk configuration
     * (the copies without a job refused), the job's restore points read
     * once, the posted restore point checked against the Plesk
     * configuration points, then start() as for every restore; a refusal
     * goes back to the restore points with its reason. A GET or a post
     * without Plesk's valid token starts nothing.
     */
    public function testSaveAsAFileStartsOnlyAChosenPointOfAChosenJob(): void
    {
        $config = self::method('public function configAction()');
        self::assertMatchesRegularExpression(
            "/public function configAction\\(\\)\\s*\\{\\s*if \\(!\\\$this->gate\\('config'\\)\\) \\{\\s*return;\\s*\\}\\s*if \\(!\\\$this->backups\\('config'\\)\\) \\{\\s*return;\\s*\\}\\s*if \\(!\\\$this->chooseJob\\('panel-config'\\)\\) \\{\\s*return;\\s*\\}/",
            self::source(self::CONTROLLER)
        );
        $order = [
            "if (!\$request->isPost() || !\$form->isValid(\$request->getPost())) {",
            "if (\$this->job === '') {",
            'throw new InvalidArgumentException(RestoreRequest::CHOOSE_JOB);',
            '$points = $this->restorePoints();',
            "\$args = RestoreRequest::config(\$this->subscription(), ['snapshot' => \$form->getValue('snapshot')], \$points['points'], \$this->job);",
            '$this->start($args);',
        ];
        $at = -1;
        foreach ($order as $line) {
            $next = strpos($config, $line);
            self::assertIsInt($next, $line);
            self::assertGreaterThan($at, $next, $line);
            $at = $next;
        }
        self::assertMatchesRegularExpression("/catch \\(InvalidArgumentException \\\$e\\) \\{\\s*\\\$this->_status->addMessage\\('error', \\\$e->getMessage\\(\\)\\);\\s*\\\$this->redirectTo\\(\\\$this->url\\('index'\\)\\);\\s*return;/", $config);
        self::assertSame(1, substr_count(self::source(self::CONTROLLER), "RestoreRequest::jobUnit(\$list['jobs'], \$job, \$unit);"), 'chooseJob refuses a job without Plesk configuration');

        // The restore points page: the section only for a job that backs up Plesk configuration, an administrator's.
        $index = self::method('public function indexAction()');
        self::assertStringContainsString("\$this->view->config = RestoreRequest::showsConfig(\$this->jobs, \$this->job, \$this->access->isAdmin())", $index);
        self::assertStringContainsString("'points' => \$points['points']['panel-config'] ?? []", $index);
        self::assertStringContainsString("'action' => \$this->url('config')", $index);
        self::assertStringContainsString("'form' => \$this->configForm()", $index);
        $form = self::method('private function configForm(): pm_Form_Simple');
        self::assertStringContainsString("\$form->setAction(\$this->url('config'));", $form);
        self::assertStringContainsString("\$form->addElement('hidden', 'snapshot'", $form);
    }

    /**
     * Every start answers a plain form post (Save as a file, our own form)
     * with an HTTP redirect, as JobsController::runAction does; Plesk's own
     * forms (XMLHttpRequest) keep the JSON redirect.
     */
    public function testAPlainFormPostGetsAnHttpRedirect(): void
    {
        $answer = self::method('private function answer(string $url): void');
        self::assertMatchesRegularExpression("/if \\(!\\\$this->getRequest\\(\\)->isXmlHttpRequest\\(\\)\\) \\{\\s*\\\$this->redirectTo\\(\\\$url\\);\\s*return;\\s*\\}\\s*\\\$this->_helper->json\\(\\['redirect' => \\\$url\\]\\);/", $answer);
        $start = self::method('private function start(array $args): void');
        self::assertStringNotContainsString('_helper->json', $start);
        self::assertSame(4, substr_count($start, '$this->answer('));
    }

    /**
     * restore-run.php checks as root, for `--check` too and before anything
     * is recorded or run, that a restore naming a job is an administrator's
     * and that the job covers the subscription (a crafted POST is refused;
     * RestoreRequestTest::testAsRootTheJobMustCoverTheSubscription).
     */
    public function testRestoreRunChecksTheJobAsRootBeforeAnythingRuns(): void
    {
        $run = self::source(self::SCRIPTS . 'restore-run.php');
        $root = strpos($run, "ScriptIO::requireRoot('restore-run.php');");
        $check = strpos($run, 'RestoreRequest::rootJobCheck(');
        $answer = strpos($run, "if (\$check) {\n    ScriptIO::ok(['ok' => true]);");
        $record = strpos($run, '$store = RestoreStore::fromPlesk();');
        self::assertTrue(is_int($root) && is_int($check) && is_int($answer) && is_int($record));
        self::assertTrue($root < $check && $check < $answer && $answer < $record, 'as root, before the check answer and before the record');
        self::assertStringContainsString("static fn (string \$name): array => array_column(Inventory::jobsOf(BackupJobStore::fromPlesk()->all(), \$name, InventoryJobs::readMembersForReads(Paths::JOB_MEMBERS), InventoryJobs::readCopiesForReads(Paths::JOB_COPIES)), 'id')", $run);
        self::assertMatchesRegularExpression("/RestoreRequest::rootJobCheck\\(\\s*\\\$cliArgs,\\s*\\\$admin,/", $run);
        self::assertMatchesRegularExpression("/catch \\(InvalidArgumentException \\\$e\\) \\{\\s*ScriptIO::fail\\('refused: ' \\. \\\$e->getMessage\\(\\), 2\\);\\s*\\} catch \\(Throwable \\\$e\\) \\{\\s*ScriptIO::fail\\('restore-run: the job records cannot be read: '/", $run);
    }

    /** @return array<string, mixed> a saved job covering the whole server */
    private static function job(string $id, string $name, array $sources = ['files', 'db'], ?array $keep = null): array
    {
        return BackupJobRules::create($id, BackupJobRules::values([
            'name' => $name, 'sources' => $sources, 'leave_out_logs' => true, 'destination' => 'd1',
            'runs' => BackupJobRules::DEFAULT_RUNS, 'keep' => $keep ?? BackupJobRules::DEFAULT_KEEP + ['everything' => false],
        ], ['d1']), 'admin', '2026-11-11T12:00:00Z');
    }

    /**
     * Several jobs: every job that covers the subscription is offered, a
     * Keep-everything job and a job that is off among them (an off job
     * makes no new copies, and what it stored stays restorable); each is
     * chosen only from that list and every read of its page names it, so
     * it shows its own copies only; a job not in the list is refused.
     */
    public function testEveryJobThatCoversTheSubscriptionIsOfferedAndReadsOnlyItsOwnCopies(): void
    {
        $everything = ['hourly' => 0, 'daily' => 0, 'weekly' => 0, 'monthly' => 0, 'last' => 0, 'everything' => true];
        $records = [
            self::job('j1', 'Hourly sites'),
            self::job('j2', 'Site archive', ['files', 'db'], $everything),
            BackupJobRules::switched(self::job('j3', 'Weekly databases', ['db']), false, 'admin', '2026-11-11T13:00:00Z'),
        ];
        self::assertTrue(BackupJobRules::configEntry($records[1])['keep']['everything']);
        self::assertFalse(BackupJobRules::configEntry($records[2])['enabled']);

        // As restore-read.php jobs lists them, and restore-run.php checks them, as root.
        $listed = Inventory::jobsOf($records, 'example.test', \Noiz\Relical\JobMembers::none(), []);
        self::assertSame(['j1', 'j2', 'j3'], array_column($listed, 'id'));
        $jobs = RestoreRequest::jobs(['jobs' => $listed]);
        self::assertSame(['j1' => 'Hourly sites', 'j2' => 'Site archive', 'j3' => 'Weekly databases'], RestoreRequest::jobChoices($jobs, false));
        $covering = static fn (string $name): array => array_column(Inventory::jobsOf($records, $name, \Noiz\Relical\JobMembers::none(), []), 'id');
        foreach (['j1', 'j2', 'j3'] as $id) {
            RestoreRequest::readJobCheck('example.test', $id, $covering);
            RestoreRequest::rootJobCheck(['restore', '--subscription', 'example.test', '--unit', 'db', '--database', 'example_wp', '--snapshot', 'abcdef12', '--job', $id], true, $covering);
        }

        // Each job is chosen from the list, and its page reads its own copies.
        self::assertSame('j1', RestoreRequest::job($jobs, null, true, false), 'the first when none is named');
        foreach (['j1', 'j2', 'j3'] as $id) {
            self::assertSame($id, RestoreRequest::job($jobs, $id, true, false));
            self::assertSame(['snapshots', 'example.test', '--job', $id], RestoreRequest::snapshotsRead('example.test', $id));
            self::assertSame(['ls', 'example.test', 'abcdef12', 'httpdocs', '--job', $id], RestoreRequest::lsRead('example.test', 'abcdef12', 'httpdocs', $id));
        }
        // The off job backs up databases only: its files page is refused with the reason.
        RestoreRequest::jobUnit($jobs, 'j3', 'db');
        try {
            RestoreRequest::jobUnit($jobs, 'j3', 'files');
            self::fail('j3 does not back up website files');
        } catch (\InvalidArgumentException $e) {
            self::assertSame('The job Weekly databases does not back up website files.', $e->getMessage());
        }

        // A crafted request for a job not in the list is refused, on the page and as root.
        foreach (['j9', '', '--all', ['j1']] as $crafted) {
            try {
                RestoreRequest::job($jobs, $crafted, true, false);
                self::fail(json_encode($crafted) . ' was accepted');
            } catch (\InvalidArgumentException $e) {
                self::assertSame(RestoreRequest::CHOOSE_JOB, $e->getMessage());
            }
        }
        try {
            RestoreRequest::readJobCheck('example.test', 'j9', $covering);
            self::fail('j9 was read');
        } catch (\InvalidArgumentException $e) {
            self::assertSame('job j9 does not back up example.test', $e->getMessage());
        }
        // A customer reads no job, whatever the request names.
        self::assertSame('', RestoreRequest::job($jobs, 'j2', false, false));

        // The inventory's own lists name the off job too, as jobsOf does: Run now runs it once.
        self::assertSame(['j1', 'j2', 'j3'], array_column(Inventory::build([[
            'id' => 17, 'name' => 'example.test', 'sys_user' => 'exampleuser', 'uid' => 10001, 'gid' => 1004, 'home' => '/var/www/vhosts/example.test',
            'mail_domains' => ['example.test'], 'databases' => [], 'plan_items' => [],
        ]], 'all', [\Noiz\Relical\Paths::FILES_ROOT], null, $records, false)['subscriptions'][0]['jobs'], 'id'));
    }

    /**
     * Check (5) of S4-E3b: a job a subscription left stays restorable for
     * an administrator while jobs-copied.json names its copies (rule 5),
     * marked left; a job of another choice whose list does not hold the
     * subscription and holds none of its copies is refused, as root too;
     * a customer still restores without any job.
     */
    public function testAJobTheSubscriptionLeftStaysRestorableForAnAdministrator(): void
    {
        $left = array_replace(self::job('j2', 'Switched on'), ['covers' => ['kind' => 'switched_on', 'items' => []]]);
        $never = array_replace(self::job('j3', 'Plan sites'), ['covers' => ['kind' => 'plans', 'items' => ['7d1e0000-0000-4000-8000-000000000001']]]);
        $records = [$never, $left];
        $members = ['version' => 1, 'jobs' => ['j2' => ['members' => []], 'j3' => ['members' => []]]];
        $copies = ['j2' => ['example.test' => '2026-11-16T09:00:00Z']];

        $listed = Inventory::jobsOf($records, 'example.test', $members, $copies);
        self::assertSame([['id' => 'j2', 'name' => 'Switched on', 'sources' => ['files', 'db'], 'left' => true]], $listed);
        $jobs = RestoreRequest::jobs(['jobs' => $listed]);
        self::assertSame('j2', RestoreRequest::job($jobs, 'j2', true, false));
        $covering = static fn (string $name): array => array_column(Inventory::jobsOf($records, $name, $members, $copies), 'id');
        RestoreRequest::readJobCheck('example.test', 'j2', $covering);
        RestoreRequest::rootJobCheck(['restore', '--subscription', 'example.test', '--unit', 'db', '--database', 'example_wp', '--snapshot', 'abcdef12', '--job', 'j2'], true, $covering);
        foreach ([['j3', true], ['j2', false]] as [$id, $admin]) {
            try {
                RestoreRequest::rootJobCheck(['restore', '--subscription', 'example.test', '--unit', 'db', '--database', 'example_wp', '--snapshot', 'abcdef12', '--job', $id], $admin, $covering);
                self::fail($id . ' was allowed');
            } catch (\InvalidArgumentException $e) {
                self::assertSame($admin ? 'job j3 does not back up example.test' : RestoreRequest::CUSTOMER_JOB, $e->getMessage());
            }
        }
        self::assertSame('', RestoreRequest::job($jobs, 'j2', false, false), 'a customer reads no job');
    }

    public function testRestoreReadListsTheJobsFromTheRecordsAndChecksAJobsRead(): void
    {
        $read = self::source(self::SCRIPTS . 'restore-read.php');
        $root = strpos($read, "ScriptIO::requireRoot('restore-read.php');");
        $jobs = strpos($read, "if (\$kind === 'jobs') {");
        $check = strpos($read, 'RestoreRequest::readJobCheck($subscription, $job,');
        $cache = strpos($read, '$cached = $store->cached(');
        self::assertTrue(is_int($root) && is_int($jobs) && is_int($check) && is_int($cache));
        self::assertTrue($root < $jobs && $jobs < $check && $check < $cache, 'the job is checked before a cached answer is given');
        self::assertStringContainsString('Inventory::jobsOf(BackupJobStore::fromPlesk()->all(), $name, InventoryJobs::readMembersForReads(Paths::JOB_MEMBERS), InventoryJobs::readCopiesForReads(Paths::JOB_COPIES))', $read);
        // With whether the configuration in force has the 0.3.0 destination
        // (a reinstall without settings keeps the old one): RestoreFlow::backups().
        self::assertStringContainsString("ScriptIO::ok(['jobs' => \$jobs, 'nightly' => Overview::configuredDestination(Paths::CONFIG) !== '']);", $read);
        // The restore points of a job are cached under the job.
        self::assertStringContainsString("'snapshots' => \$job,", $read);
        self::assertStringContainsString("'ls' => (\$job === '' ? '' : \$job . \"\\0\") . implode(\"\\0\", array_slice(\$read, 2)),", $read);
    }
}
