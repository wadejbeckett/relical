<?php

declare(strict_types=1);

namespace Noiz\Relical\Tests;

use PHPUnit\Framework\TestCase;

/**
 * How IndexController::indexAction joins the Overview set-up steps
 * (SCREENS-3.md 1b) to the root scripts. The steps themselves are tested
 * in OverviewTest and the view in IndexViewTest; this pins the controller
 * between them: the destinations are read with destinations.php list after
 * the jobs, a failed read shows its own error line, and the steps are built
 * by Overview::setupSteps from the destination records and the job records
 * in the server's zone. Pluggable controllers cannot run outside Plesk, so
 * the action is read as source, as ControllerRedirectTest does.
 */
final class OverviewControllerTest extends TestCase
{
    private const CONTROLLER = __DIR__ . '/../plib/controllers/IndexController.php';

    private static function indexAction(): string
    {
        $source = (string) file_get_contents(self::CONTROLLER);
        self::assertSame(1, preg_match('/public function indexAction\(\)\s*\{(.*?)\n    \}/s', $source, $body), 'IndexController has an indexAction()');

        return $body[1];
    }

    public function testTheDestinationsAreReadOnceWithTheListCommandAfterTheJobs(): void
    {
        $body = self::indexAction();
        $jobs = "\$jobs = RootScripts::run('jobs.php', ['list'], self::SCRIPT_TIMEOUT);";
        $destinations = "\$destinations = RootScripts::run('destinations.php', ['list'], self::SCRIPT_TIMEOUT);";

        self::assertSame(1, substr_count($body, $jobs));
        self::assertSame(1, substr_count($body, $destinations));
        self::assertSame(1, substr_count($body, "RootScripts::run('destinations.php'"), 'destinations.php is run once');
        self::assertLessThan(strpos($body, $destinations), strpos($body, $jobs), 'the jobs are read first');
    }

    public function testAFailedReadShowsItsOwnErrorLineAndNoSteps(): void
    {
        $body = self::indexAction();

        self::assertStringContainsString("\$this->view->steps = [];", $body);
        self::assertStringContainsString("\$this->view->destinationsError = '';", $body);
        self::assertSame(1, preg_match(
            "/if \(\\\$destinations\['code'\] !== 0 \|\| !is_array\(\\\$destinations\['data'\]\['destinations'\] \?\? null\)\) \{\s*"
            . "\\\$this->view->destinationsError = 'The destinations could not be read: ' \. RootScripts::error\(\\\$destinations\);\s*"
            . "\} else \{/",
            $body
        ), 'a failed destinations read sets destinationsError from RootScripts::error and builds no steps');
    }

    public function testTheStepsComeFromTheDestinationAndJobRecordsInTheServersZone(): void
    {
        $body = self::indexAction();

        self::assertStringContainsString(
            "\$records = array_values(array_filter(\$jobs['data']['jobs'], 'is_array'));",
            $body
        );
        self::assertStringContainsString(
            "\$this->view->steps = Overview::setupSteps(array_values(array_filter(\$destinations['data']['destinations'], 'is_array')), \$records, self::zone());",
            $body
        );
        self::assertLessThan(
            strpos($body, 'if ($records === [])'),
            strpos($body, 'Overview::setupSteps('),
            'the steps are built before an empty job list returns, so a server without jobs shows them'
        );
    }
}
