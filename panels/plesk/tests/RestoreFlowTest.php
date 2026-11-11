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
            self::assertSame(RestoreFlow::NOT_COVERED, RestoreFlow::gate(self::access(false, true, []), $action), $action);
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
    private const ADMIN_CONTROLLERS = ['IndexController.php', 'JobsController.php'];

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

    public function testTheControllerShowsTheNoHostingPage(): void
    {
        $source = (string) file_get_contents(self::CONTROLLER);

        self::assertMatchesRegularExpression("/RestoreFlow::NO_HOSTING\\) \\{\\s*\\\$this->_helper->viewRenderer->setRender\\('no-hosting'\\);\\s*return false;/", $source);
        self::assertFileExists(__DIR__ . '/../plib/views/scripts/restore/no-hosting.phtml');
    }
}
