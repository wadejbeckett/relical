<?php

declare(strict_types=1);

namespace Noiz\Relical\Tests;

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
     * Every POST of the Jobs pages (Add job, a job's Save, Run now) is
     * answered with Plesk's JSON redirect, to an absolute action URL, and
     * Run now's GET only redirects to the job's page.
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
            $posts[] = $action;
            self::assertMatchesRegularExpression("/\\\$this->_helper->json\(\['redirect' => (pm_Context::getActionUrl\('jobs', '\w+'\)|\\\$this->jobUrl\(\\\$id\))\]\);/", $body, $action);
        }
        self::assertSame(['add', 'edit', 'run'], $posts);
        self::assertSame(1, preg_match('/public function runAction\(\)\s*\{(.*?)\n    \}/s', $source, $run));
        self::assertMatchesRegularExpression("/if \(!\\\$request->isPost\(\)\) \{\s*\\\$this->_helper->viewRenderer->setNoRender\(true\);\s*\\\$this->_redirect\(\\\$this->jobUrl\(\\\$id\), \['prependBase' => false\]\);\s*return;/", $run[1]);
        self::assertSame(1, substr_count($source, 'RootScripts::startBackupJob('), 'Run now is the only start');
    }
}
