<?php

declare(strict_types=1);

namespace Noiz\Relical\Tests;

use Noiz\Relical\ArchiveFlow;
use Noiz\Relical\RestoreAccess;
use Noiz\Relical\RestoreFlow;
use PHPUnit\Framework\TestCase;

final class RestoreFlowTest extends TestCase
{
    private const CONTROLLER = __DIR__ . '/../plib/controllers/RestoreController.php';

    /** @param list<string> $planItems */
    private static function access(bool $admin, bool $hasAccess, array $planItems = ['relical-web'], bool $hosting = true): RestoreAccess
    {
        return RestoreAccess::decide(
            $admin,
            static fn (int $id): bool => $hasAccess,
            static fn (int $id): bool => true,
            10,
            static fn (int $id): array => ['id' => 10, 'name' => 'example.test', 'plan_items' => $planItems, 'hosting' => $hosting],
            'plan-items'
        );
    }

    public function testNoActionProceedsForAForeignDomain(): void
    {
        foreach (array_keys(RestoreFlow::ACTIONS) as $action) {
            self::assertSame(RestoreFlow::DENY, RestoreFlow::gate(self::access(false, false), $action), $action);
        }
    }

    public function testEveryActionShowsTheNotCoveredPageWithoutCoverage(): void
    {
        foreach (array_keys(RestoreFlow::ACTIONS) as $action) {
            $expected = $action === 'config' ? RestoreFlow::DENY : RestoreFlow::NOT_COVERED;
            self::assertSame($expected, RestoreFlow::gate(self::access(false, true, []), $action), $action);
        }
    }

    /**
     * Rule 26: a subscription's Plesk configuration is the administrator's
     * only (SCREENS-4 7). restore/config is "Permission denied" for a
     * customer with any plan, or none, and for a foreign domain; an
     * administrator proceeds, whatever the plan.
     */
    public function testThePleskConfigurationIsTheAdministratorsOnly(): void
    {
        self::assertSame('panel-config', RestoreFlow::ACTIONS['config']);
        foreach ([[], ['relical-web'], ['relical-mail'], ['relical-mail', 'relical-web']] as $plan) {
            foreach ([true, false] as $hosting) {
                $label = implode(',', $plan) . ($hosting ? '' : ' without hosting');
                self::assertSame(RestoreFlow::DENY, RestoreFlow::gate(self::access(false, true, $plan, $hosting), 'config'), 'customer ' . $label);
                self::assertSame(RestoreFlow::PROCEED, RestoreFlow::gate(self::access(true, false, $plan, $hosting), 'config'), 'administrator ' . $label);
            }
        }
        self::assertSame(RestoreFlow::DENY, RestoreFlow::gate(self::access(false, false), 'config'), 'a foreign domain');
    }

    /**
     * restore/config reads the job list as the other reading pages do;
     * a subscription that left a job and is in no other still finds that
     * job (rule 5; SCREENS-4 8b), so it does not get the plain page.
     */
    public function testAJobASubscriptionLeftIsFoundAndTheConfigActionReadsTheList(): void
    {
        $left = [['id' => 'j2', 'name' => 'Switched on backup', 'sources' => ['panel-config', 'mail', 'files', 'db'], 'left' => true]];
        foreach (['index', 'config'] as $action) {
            $calls = [];
            $out = RestoreFlow::backups(self::access(true, false, []), $action, false, self::recorder($calls, $left), 60.0);
            self::assertSame(['decision' => RestoreFlow::PROCEED, 'jobs' => ['j2' => ['name' => 'Switched on backup', 'sources' => ['panel-config', 'mail', 'files', 'db'], 'left' => true]], 'error' => ''], $out, $action);
            self::assertSame([['restore-read.php', ['jobs', 'example.test']]], $calls, $action);
        }
    }

    public function testAUnitOutsideThePlanIsDenied(): void
    {
        $web = self::access(false, true, ['relical-web']);

        self::assertSame(RestoreFlow::DENY, RestoreFlow::gate($web, 'mail'));
        self::assertSame(RestoreFlow::PROCEED, RestoreFlow::gate($web, 'files'));
        self::assertSame(RestoreFlow::PROCEED, RestoreFlow::gate($web, 'database'));
        self::assertSame(RestoreFlow::PROCEED, RestoreFlow::gate($web, 'index'));
        self::assertSame(RestoreFlow::PROCEED, RestoreFlow::gate($web, 'status'));
        self::assertSame(RestoreFlow::DENY, RestoreFlow::gate($web, 'adopt'), 'an unknown action');
    }

    public function testAnAdministratorProceedsEverywhere(): void
    {
        foreach (array_keys(RestoreFlow::ACTIONS) as $action) {
            self::assertSame(RestoreFlow::PROCEED, RestoreFlow::gate(self::access(true, false, []), $action), $action);
        }
    }

    /** The administrator's controllers: init() refuses everybody else. */
    private const ADMIN_CONTROLLERS = ['IndexController.php', 'JobsController.php', 'LogController.php', 'RecoveryController.php', 'SettingsController.php'];

    /**
     * The customer controllers and the flow class whose ACTIONS list their
     * actions. A controller in plib/controllers/ that is neither here nor
     * one of ADMIN_CONTROLLERS fails the gate test below.
     */
    private const CUSTOMER_CONTROLLERS = [
        'RestoreController.php' => [RestoreFlow::class, 'PleskDomains::access'],
        'ArchiveController.php' => [ArchiveFlow::class, 'PleskDomains::archiveAccess'],
    ];

    /**
     * The whole body of each customer controller's gate(): it asks its
     * flow for this viewer and action, throws "Permission denied" where
     * the flow denies, and goes on (true) only where the flow says so.
     */
    private const GATES = [
        'RestoreController.php' => <<<'PHP'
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
            PHP,
        'ArchiveController.php' => <<<'PHP'
                    if (ArchiveFlow::gate($this->access, $action) !== ArchiveFlow::PROCEED) {
                        throw new pm_Exception('Permission denied');
                    }

                    return true;
            PHP,
    ];

    /** @return iterable<string, array{string}> */
    public static function controllers(): iterable
    {
        foreach (glob(__DIR__ . '/../plib/controllers/*.php') ?: [] as $file) {
            yield basename($file) => [$file];
        }
    }

    /**
     * The controllers cannot be built without Plesk, so their source is
     * read. Every customer controller: each action's first statement is the
     * gate for that action, init() runs no root script and builds the
     * access from the request, and the actions are exactly its flow's.
     * IndexController and JobsController: init() refuses every viewer who
     * is not an administrator before anything else.
     *
     * @dataProvider controllers
     */
    public function testEveryControllerGatesEveryActionBeforeAnythingElse(string $file): void
    {
        $name = basename($file);
        $source = (string) file_get_contents($file);
        self::assertSame(1, preg_match('/public function init\(\)\s*\{(.*?)\n    \}/s', $source, $init), $name . ' has an init()');
        self::assertStringNotContainsString('RootScripts', $init[1], $name . ': init() runs no root script');

        if (in_array($name, self::ADMIN_CONTROLLERS, true)) {
            self::assertMatchesRegularExpression('/^\s*parent::init\(\);\s*if \(!pm_Session::getClient\(\)->isAdmin\(\)\) \{\s*throw new pm_Exception\(\'Permission denied\'\);/', $init[1]);
            return;
        }
        self::assertArrayHasKey($name, self::CUSTOMER_CONTROLLERS, $name . ' is a customer controller without a flow');
        [$flow, $access] = self::CUSTOMER_CONTROLLERS[$name];

        preg_match_all('/public function (\w+)Action\(\)\s*\{\s*(.*?);/s', $source, $m, PREG_SET_ORDER);
        $actions = [];
        foreach ($m as [, $action, $first]) {
            $actions[] = $action;
            self::assertMatchesRegularExpression(
                '/^if \(!\$this->gate\(\'' . preg_quote($action, '/') . '\'\)\) \{\s*return$/',
                trim($first),
                $name . ': ' . $action . 'Action must start with its gate'
            );
        }
        self::assertSame(array_keys($flow::ACTIONS), $actions, $name);
        self::assertStringContainsString($access, $init[1]);
        self::assertSame(1, substr_count($source, 'private function gate(string $action): bool'), $name . ' has one gate');
        self::assertSame(1, preg_match('/    private function gate\(string \$action\): bool\n    \{\n(.*?)\n    \}\n/s', $source, $gate), $name . ': gate() is found');
        self::assertSame(self::GATES[$name], $gate[1], $name . ': gate() asks its flow and stops every viewer the flow does not let through');
    }

    public function testEveryControllerIsKnown(): void
    {
        $names = array_map('basename', glob(__DIR__ . '/../plib/controllers/*.php') ?: []);
        sort($names);
        $known = array_merge(array_keys(self::CUSTOMER_CONTROLLERS), self::ADMIN_CONTROLLERS);
        sort($known);
        self::assertSame($known, $names);
    }

    /**
     * A mail-only subscription (no web hosting) opens its restore page and
     * restores mail; its files and database screens show a plain page
     * instead of running anything, for customers and administrators.
     */
    public function testWithoutWebHostingFilesAndDatabasesGetThePlainPage(): void
    {
        foreach ([[false, ['relical-mail', 'relical-web']], [true, []]] as [$admin, $planItems]) {
            $access = self::access($admin, true, $planItems, false);
            $label = $admin ? 'administrator' : 'customer';

            self::assertSame(RestoreFlow::PROCEED, RestoreFlow::gate($access, 'index'), $label);
            self::assertSame(RestoreFlow::PROCEED, RestoreFlow::gate($access, 'mail'), $label);
            self::assertSame(RestoreFlow::PROCEED, RestoreFlow::gate($access, 'status'), $label);
            self::assertSame(RestoreFlow::NO_HOSTING, RestoreFlow::gate($access, 'files'), $label);
            self::assertSame(RestoreFlow::NO_HOSTING, RestoreFlow::gate($access, 'database'), $label);
        }
    }

    public function testWithoutWebHostingAUnitOutsideThePlanIsStillDenied(): void
    {
        $mail = self::access(false, true, ['relical-mail'], false);

        self::assertSame(RestoreFlow::PROCEED, RestoreFlow::gate($mail, 'mail'));
        self::assertSame(RestoreFlow::DENY, RestoreFlow::gate($mail, 'files'));
        self::assertSame(RestoreFlow::DENY, RestoreFlow::gate($mail, 'database'));
    }

    /**
     * A recording RootScripts::run: every call is kept, and restore-read.php
     * jobs answers $jobs (a list of jobs, or null for a read that fails)
     * with $nightly as its "nightly" (whether the configuration in force
     * has the 0.3.0 destination; null leaves the key out).
     *
     * @param list<array{string, list<string>}> $calls
     * @param ?list<array<string, mixed>> $jobs
     */
    private static function recorder(array &$calls, ?array $jobs, ?bool $nightly = false): callable
    {
        return static function (string $script, array $args, float $timeout) use (&$calls, $jobs, $nightly): array {
            $calls[] = [$script, $args];
            if ($script === 'restore-read.php' && ($args[0] ?? '') === 'jobs' && $jobs !== null) {
                $data = ['jobs' => $jobs];
                if ($nightly !== null) {
                    $data['nightly'] = $nightly;
                }

                return ['code' => 0, 'data' => $data, 'stdout' => '', 'stderr' => '', 'timed_out' => false];
            }

            return ['code' => 1, 'data' => null, 'stdout' => '', 'stderr' => 'the job records cannot be read: busy', 'timed_out' => false];
        };
    }

    /** @param list<array{string, list<string>}> $calls */
    private static function readsOfBackups(array $calls): array
    {
        return array_values(array_filter($calls, static fn (array $call): bool => $call[0] === 'restore-read.php' && in_array($call[1][0] ?? '', ['snapshots', 'mailboxes', 'ls'], true)));
    }

    private const COVERING = [['id' => 'j1', 'name' => 'Website backup', 'sources' => ['files', 'db']]];

    /**
     * A fresh install before any job (12 November 2026): the subscription's
     * Backups button opened the 0.3.0 page, which asked the core for the
     * 0.3.0 restore points and showed its error ("open
     * /etc/relical/config.json: ..."). Without the nightly backup (no
     * 0.3.0 settings, and restore-read.php jobs says the configuration in
     * force has no 0.3.0 destination), a subscription no job covers, and
     * every subscription for a customer (who restores no job copies in
     * this version), get the plain Backups page: decided before anything
     * reads restore points or mailboxes.
     */
    public function testWithoutTheNightlyBackupASubscriptionNothingBacksUpGetsThePlainPageAndNothingIsRead(): void
    {
        foreach (['index', 'mail', 'files', 'database'] as $action) {
            $calls = [];
            $customer = RestoreFlow::backups(self::access(false, true, ['relical-mail', 'relical-web']), $action, false, self::recorder($calls, self::COVERING), 60.0);
            self::assertSame(['decision' => RestoreFlow::NOTHING, 'jobs' => [], 'error' => ''], $customer, 'customer ' . $action);
            self::assertSame([['restore-read.php', ['jobs', 'example.test']]], $calls, 'customer ' . $action . ': the job list only, for its "nightly"');

            $calls = [];
            $admin = RestoreFlow::backups(self::access(true, false, []), $action, false, self::recorder($calls, []), 60.0);
            self::assertSame(['decision' => RestoreFlow::NOTHING, 'jobs' => [], 'error' => ''], $admin, 'administrator ' . $action);
            self::assertSame([['restore-read.php', ['jobs', 'example.test']]], $calls, 'administrator ' . $action . ': the job list only');
            self::assertSame([], self::readsOfBackups($calls));
        }
    }

    public function testWithAJobCoveringTheSubscriptionAnAdministratorGetsThePageAsBuilt(): void
    {
        foreach (['index', 'mail', 'files', 'database'] as $action) {
            $calls = [];
            $out = RestoreFlow::backups(self::access(true, false, []), $action, false, self::recorder($calls, self::COVERING), 60.0);
            self::assertSame(['decision' => RestoreFlow::PROCEED, 'jobs' => ['j1' => ['name' => 'Website backup', 'sources' => ['files', 'db']]], 'error' => ''], $out, $action);
            self::assertSame([['restore-read.php', ['jobs', 'example.test']]], $calls, $action);
        }
    }

    /**
     * The review of 12 November 2026: a 0.3.0 server whose extension was
     * removed and installed again has no 0.3.0 settings in Plesk, while its
     * 0.3.0 config.json stays in force (ConfigWriter::usesSettingsScope:
     * no destination or job record, so nothing rewrites it) and its nightly
     * run keeps backing up. Its copies stay restorable for both roles: the
     * pages go on as in 0.3.0.
     */
    public function testAReinstallWithoutSettingsWhoseOldConfigurationIsInForceKeepsThePages(): void
    {
        foreach (['index', 'mail', 'files', 'database'] as $action) {
            $calls = [];
            $customer = RestoreFlow::backups(self::access(false, true, ['relical-mail', 'relical-web']), $action, false, self::recorder($calls, [], true), 60.0);
            self::assertSame(['decision' => RestoreFlow::PROCEED, 'jobs' => [], 'error' => ''], $customer, 'customer ' . $action);
            self::assertSame([], self::readsOfBackups($calls));

            $calls = [];
            $admin = RestoreFlow::backups(self::access(true, false, []), $action, false, self::recorder($calls, [], true), 60.0);
            self::assertSame(['decision' => RestoreFlow::PROCEED, 'jobs' => [], 'error' => ''], $admin, 'administrator ' . $action);
            self::assertSame([['restore-read.php', ['jobs', 'example.test']]], $calls, 'administrator ' . $action);
        }
    }

    /**
     * Only an answer that says the nightly backup is not in force hides the
     * pages: an answer without "nightly", or a read that fails, goes on as
     * in 0.3.0 (a customer's page shows no job error; it never offers jobs).
     */
    public function testOnlyAnAnswerWithoutTheNightlyBackupHidesThePages(): void
    {
        foreach (['index', 'mail', 'files', 'database'] as $action) {
            foreach ([false, true] as $admin) {
                $calls = [];
                $out = RestoreFlow::backups(self::access($admin, true, ['relical-mail', 'relical-web']), $action, false, self::recorder($calls, [], null), 60.0);
                self::assertSame(RestoreFlow::PROCEED, $out['decision'], $action . ' without "nightly"');
            }
            $calls = [];
            $customer = RestoreFlow::backups(self::access(false, true, ['relical-mail', 'relical-web']), $action, false, self::recorder($calls, null), 60.0);
            self::assertSame(['decision' => RestoreFlow::PROCEED, 'jobs' => [], 'error' => ''], $customer, 'customer ' . $action . ' with a read that fails');
        }
    }

    /**
     * A job list that cannot be read goes on as built: the page says "The
     * backup jobs could not be read: ...". The mail page does as the files
     * page does (SCREENS-3 9), with the 0.3.0 settings saved and without;
     * the nightly backup's copies are never hidden.
     */
    public function testAnUnreadableJobListGoesOnAsBuilt(): void
    {
        foreach ([false, true] as $settings) {
            foreach (['index', 'mail', 'files', 'database'] as $action) {
                $calls = [];
                $out = RestoreFlow::backups(self::access(true, false, []), $action, $settings, self::recorder($calls, null), 60.0);
                self::assertSame(['decision' => RestoreFlow::PROCEED, 'jobs' => [], 'error' => 'the job records cannot be read: busy'], $out, $action);
                self::assertSame([['restore-read.php', ['jobs', 'example.test']]], $calls, $action);
            }
            // A customer's mail page shows no job error and, with the settings, reads nothing.
            $calls = [];
            $customer = RestoreFlow::backups(self::access(false, true, ['relical-mail', 'relical-web']), 'mail', $settings, self::recorder($calls, null), 60.0);
            self::assertSame(['decision' => RestoreFlow::PROCEED, 'jobs' => [], 'error' => ''], $customer);
            self::assertSame($settings ? [] : [['restore-read.php', ['jobs', 'example.test']]], $calls);
        }
    }

    /**
     * An administrator's mail page reads the job list as the other reading
     * pages do (SCREENS-3 9: mail from a job), with the 0.3.0 settings
     * saved and without; a customer's reads stay as built.
     */
    public function testAnAdministratorsMailPageReadsTheJobList(): void
    {
        $mail = [['id' => 'j1', 'name' => 'Daily backup', 'sources' => ['files', 'db', 'mail']]];
        foreach ([true, false] as $settings) {
            $calls = [];
            $out = RestoreFlow::backups(self::access(true, false, []), 'mail', $settings, self::recorder($calls, $mail), 60.0);
            self::assertSame(['decision' => RestoreFlow::PROCEED, 'jobs' => ['j1' => ['name' => 'Daily backup', 'sources' => ['files', 'db', 'mail']]], 'error' => ''], $out, $settings ? 'settings' : 'no settings');
            self::assertSame([['restore-read.php', ['jobs', 'example.test']]], $calls);
            self::assertSame([], self::readsOfBackups($calls));
        }
        $calls = [];
        $customer = RestoreFlow::backups(self::access(false, true, ['relical-mail', 'relical-web']), 'mail', true, self::recorder($calls, $mail), 60.0);
        self::assertSame(['decision' => RestoreFlow::PROCEED, 'jobs' => [], 'error' => ''], $customer);
        self::assertSame([], $calls, 'a customer with the 0.3.0 settings reads no job list');
    }

    /** With the nightly backup everything is as built: a customer reads no job; an administrator's reading pages read the job list. */
    public function testWithTheNightlyBackupEverythingIsAsBuilt(): void
    {
        foreach (['index', 'mail', 'files', 'database', 'status'] as $action) {
            $calls = [];
            $customer = RestoreFlow::backups(self::access(false, true, ['relical-mail', 'relical-web']), $action, true, self::recorder($calls, self::COVERING), 60.0);
            self::assertSame(['decision' => RestoreFlow::PROCEED, 'jobs' => [], 'error' => ''], $customer, 'customer ' . $action);
            self::assertSame([], $calls, 'customer ' . $action);
        }
        foreach (['index' => true, 'files' => true, 'database' => true, 'mail' => true, 'status' => false] as $action => $reads) {
            $calls = [];
            $admin = RestoreFlow::backups(self::access(true, false, []), $action, true, self::recorder($calls, []), 60.0);
            self::assertSame(RestoreFlow::PROCEED, $admin['decision'], $action);
            self::assertSame($reads ? [['restore-read.php', ['jobs', 'example.test']]] : [], $calls, $action);
        }
    }

    /** The status page of a restore is unchanged: it reads no job and is never the plain page. */
    public function testTheStatusPageIsUnchanged(): void
    {
        foreach ([true, false] as $admin) {
            $calls = [];
            $out = RestoreFlow::backups(self::access($admin, true, ['relical-web']), 'status', false, self::recorder($calls, []), 60.0);
            self::assertSame(['decision' => RestoreFlow::PROCEED, 'jobs' => [], 'error' => ''], $out);
            self::assertSame([], $calls);
        }
    }

    /**
     * The controller asks right after the gate, before anything else of the
     * page runs, and shows the plain page titled "Backups".
     */
    public function testTheControllerDecidesRightAfterTheGate(): void
    {
        $source = (string) file_get_contents(self::CONTROLLER);
        foreach (['index', 'mail', 'files', 'database'] as $action) {
            self::assertMatchesRegularExpression(
                '/public function ' . $action . 'Action\(\)\s*\{\s*if \(!\$this->gate\(\'' . $action . '\'\)\) \{\s*return;\s*\}\s*if \(!\$this->backups\(\'' . $action . '\'\)\) \{\s*return;\s*\}/',
                $source,
                $action
            );
        }
        self::assertSame(1, preg_match('/public function statusAction\(\)\s*\{(.*?)\n    \}/s', $source, $status));
        self::assertStringNotContainsString('backups(', $status[1]);
        self::assertSame(1, preg_match('/    private function backups\(string \$action\): bool\n    \{\n(.*?)\n    \}\n/s', $source, $body));
        self::assertStringContainsString('RestoreFlow::backups($this->access, $action, self::nightlyBackup(), [RootScripts::class, \'run\'], self::SCRIPT_TIMEOUT)', $body[1]);
        self::assertMatchesRegularExpression("/\\\$this->view->pageTitle = 'Backups';.*\\\$this->_helper->viewRenderer->setRender\('nothing'\);\s*return false;/s", $body[1]);
        // The job list the page uses is the one read for the decision: no second read.
        self::assertSame(1, preg_match('/    private function jobList\(\): array\n    \{\n(.*?)\n    \}\n/s', $source, $list));
        self::assertStringNotContainsString('RootScripts', $list[1]);
        self::assertFileExists(__DIR__ . '/../plib/views/scripts/restore/nothing.phtml');
    }

    public function testTheControllerShowsTheNoHostingPage(): void
    {
        $source = (string) file_get_contents(self::CONTROLLER);

        self::assertMatchesRegularExpression("/RestoreFlow::NO_HOSTING\\) \\{\\s*\\\$this->_helper->viewRenderer->setRender\\('no-hosting'\\);\\s*return false;/", $source);
        self::assertFileExists(__DIR__ . '/../plib/views/scripts/restore/no-hosting.phtml');
    }
}
