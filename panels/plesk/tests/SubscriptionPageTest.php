<?php

declare(strict_types=1);

namespace Noiz\Relical\Tests;

use Noiz\Relical\AdminSubscriptionView;
use Noiz\Relical\ArchiveJob;
use Noiz\Relical\DomainSettings;
use Noiz\Relical\EffectiveSettings;
use Noiz\Relical\Report;
use Noiz\Relical\Settings;
use Noiz\Relical\SubscriptionSettings;
use PHPUnit\Framework\TestCase;

/**
 * The administrator's subscription page as the controller serves it: the
 * views rendered with what IndexController hands them, and the
 * controller's source (it cannot be built without Plesk) for the rules of
 * design 8.2: every change is a POST, GETs only read, and a job starts
 * only from what the page offers.
 */
final class SubscriptionPageTest extends TestCase
{
    private const CONTROLLER = __DIR__ . '/../plib/controllers/IndexController.php';
    private const VIEWS = __DIR__ . '/../plib/views/scripts/';
    private const GUID = '6f1c2d3e-4b5a-4c6d-8e7f-9a0b1c2d3e4f';

    /** @param array<string, mixed> $vars */
    private static function render(string $script, array $vars): string
    {
        $view = new class ($vars) {
            /** @param array<string, mixed> $vars */
            public function __construct(array $vars)
            {
                foreach ($vars as $name => $value) {
                    $this->$name = $value;
                }
            }

            public function render(string $script): string
            {
                ob_start();
                include __DIR__ . '/../plib/views/scripts/' . $script;

                return (string) ob_get_clean();
            }
        };

        return $view->render($script);
    }

    private static function page(array $status, string $name = 'example.test'): array
    {
        $settings = new Settings(static fn (string $key, ?string $default): ?string => $default);
        $facts = [
            'id' => '17', 'name' => $name, 'account' => ['id' => '5', 'login' => 'cust1'], 'webspace_suspended' => false, 'plan_item' => true,
            'domains' => [['id' => '17', 'guid' => self::GUID, 'name' => $name, 'main' => true, 'mail' => true, 'suspended' => false]],
            'notes' => [],
        ];

        return AdminSubscriptionView::build(
            $facts,
            SubscriptionSettings::blank('17'),
            [self::GUID => ['record' => DomainSettings::blank(self::GUID), 'error' => '']],
            EffectiveSettings::fromSettings($settings),
            $settings->clientLimits(),
            [$name => ['data' => $status, 'error' => '']],
            Report::fromCli(0, (string) file_get_contents(__DIR__ . '/fixtures/contract/report.json'), '')
        );
    }

    private static function status(array $over = []): array
    {
        return array_replace(json_decode((string) file_get_contents(__DIR__ . '/fixtures/contract/cli/archive-status.json'), true), $over);
    }

    private static function subscriptionHtml(array $page): string
    {
        return self::render('index/subscription.phtml', [
            'page' => $page,
            'switchesForm' => '<form id="switches"></form>',
            'settingsForm' => '<form id="settings"></form>',
            'jobUrl' => '/modules/relical/index.php/index/job',
            'graceUrl' => '/modules/relical/index.php/index/grace?id=17',
            'backUrl' => '/modules/relical/',
        ]);
    }

    public function testAnActiveArchiveLinksToTheRestoreOfArchivedMail(): void
    {
        $vars = [
            'page' => self::page(self::status()),
            'switchesForm' => '', 'settingsForm' => '', 'jobUrl' => '/j', 'graceUrl' => '/g', 'backUrl' => '/',
            'archiveRestoreUrl' => '/modules/relical/index.php/archive/restore?dom_id=17',
        ];
        self::assertStringContainsString('href="/modules/relical/index.php/archive/restore?dom_id=17&amp;domain=example.test">Restore archived mail</a>', self::render('index/subscription.phtml', $vars));

        $vars['page'] = self::page(self::status(['state' => 'frozen']));
        self::assertStringNotContainsString('Restore archived mail', self::render('index/subscription.phtml', $vars), 'a frozen archive offers no restore');
        self::assertStringNotContainsString('Restore archived mail', self::subscriptionHtml(self::page(self::status())), 'only with the link the controller gives');
        self::assertStringContainsString("\$this->view->archiveRestoreUrl = pm_Context::getActionUrl('archive', 'restore') . '?dom_id=' . rawurlencode(\$id);", (string) file_get_contents(self::CONTROLLER));
    }

    public function testThePageShowsTheDomainsSettingsAndArchive(): void
    {
        $html = self::subscriptionHtml(self::page(self::status()));

        self::assertStringContainsString('<strong>example.test</strong> (id 17)', $html);
        self::assertStringContainsString('cust1 (id 5)', $html);
        self::assertStringContainsString('Plan item: yes<br>', $html);
        self::assertStringContainsString('<form id="switches"></form>', $html);
        self::assertStringContainsString('<form id="settings"></form>', $html);
        self::assertStringContainsString('First archive in progress: 153.7 GiB of 246.1 GiB, continues each hour.', $html);
        self::assertStringContainsString('Integrity alarm <code>al3f9c2e17b4d5</code>', $html);
        self::assertStringContainsString('href="/modules/relical/index.php/index/job?id=17&amp;domain=example.test&amp;kind=ack&amp;alarm=al3f9c2e17b4d5">Acknowledge</a>', $html);
        foreach (['archive' => 'Archive now', 'removal-dry-run' => 'Show what would be removed now', 'rebuild-dry-run' => 'Rebuild index (dry run first)', 'repair-dry-run' => 'Repair (dry run first)'] as $kind => $label) {
            self::assertStringContainsString('href="/modules/relical/index.php/index/job?id=17&amp;domain=example.test&amp;kind=' . $kind . '">' . $label . '</a>', $html);
        }
        self::assertStringContainsString('<td>alice@example.test</td><td>yes</td><td>40211</td>', $html);
        self::assertStringContainsString('<tr><td>Removed from the mailboxes in the last 24 hours</td><td>0</td></tr>', $html);
        self::assertStringNotContainsString('Cancel (set the mode back to copy)', $html);
        self::assertStringNotContainsString('<form method', $html, 'the page has no form of its own: every change goes through pm_Form_Simple');
    }

    public function testAGraceOffersItsCancel(): void
    {
        $html = self::subscriptionHtml(self::page(self::status(['grace' => ['due' => '2026-11-07T14:05:00Z', 'messages' => 9046, 'bytes' => 812646400]])));

        self::assertStringContainsString('On 2026-11-07T14:05:00Z, 9046 messages (775.0 MiB) older than 365 days will be removed from the mailboxes. <a href="/modules/relical/index.php/index/grace?id=17">Cancel (set the mode back to copy)</a>', $html);
    }

    public function testThePageEscapesWhatTheCoreSays(): void
    {
        $html = self::subscriptionHtml(self::page(self::status([
            'alarms' => [['id' => 'al3f9c2e17b4d5', 'kind' => 'integrity', 'raised' => 'x', 'detail' => '<script>alert(1)</script>']],
            'mailboxes' => [['mbx' => 4, 'logins' => ['<b>alice</b>@example.test'], 'live' => true, 'messages' => 1, 'bytes' => 1]],
        ])));

        self::assertStringNotContainsString('<script>', $html);
        self::assertStringNotContainsString('<b>alice', $html);
        self::assertStringContainsString('&lt;script&gt;alert(1)&lt;/script&gt;', $html);
    }

    public function testTheJobStatusPageOffersTheRunAfterItsDryRun(): void
    {
        $base = [
            'job' => 'j20261106T091200Z-3fa8c2',
            'label' => 'Rebuild index (dry run first)',
            'summary' => AdminSubscriptionView::jobSummary('rebuild-dry-run', ['archive' => 'a3f9c2e17b4d5a608']),
            'readError' => '',
            'refreshUrl' => '/job-status?job=j20261106T091200Z-3fa8c2',
            'refreshSeconds' => 5,
            'backUrl' => '/subscription?name=example.test',
            'next' => '/job?name=example.test&domain=example.test&kind=rebuild&after=j20261106T091200Z-3fa8c2',
            'nextLabel' => 'Rebuild index',
        ];
        $done = self::render('index/job-status.phtml', $base + ['status' => ['state' => 'done', 'kind' => 'rebuild-dry-run', 'domain' => 'example.test', 'result' => [], 'error' => '', 'warning' => '', 'refresh' => false]]);
        self::assertStringContainsString('The job has finished.', $done);
        self::assertStringNotContainsString('<p class="relical-notice">', $done);
        self::assertStringContainsString('href="/job?name=example.test&amp;domain=example.test&amp;kind=rebuild&amp;after=j20261106T091200Z-3fa8c2">Rebuild index</a>', $done);
        self::assertStringNotContainsString('http-equiv="refresh"', $done);

        $running = self::render('index/job-status.phtml', array_replace($base, ['next' => '']) + ['status' => ['state' => 'waiting', 'kind' => 'archive', 'domain' => 'example.test', 'result' => null, 'error' => ArchiveJob::WAITING, 'warning' => '', 'refresh' => true]]);
        self::assertStringContainsString('<meta http-equiv="refresh" content="5;url=/job-status?job=j20261106T091200Z-3fa8c2">', $running);
        self::assertStringContainsString(ArchiveJob::WAITING, $running);

        $failed = self::render('index/job-status.phtml', array_replace($base, ['next' => '']) + ['status' => ['state' => 'failed', 'kind' => 'archive', 'domain' => '', 'result' => null, 'error' => 'the destination <did not> answer', 'warning' => '', 'refresh' => false]]);
        self::assertStringContainsString('The job did not complete.</strong> the destination &lt;did not&gt; answer', $failed);

        $warned = self::render('index/job-status.phtml', array_replace($base, ['next' => '', 'summary' => AdminSubscriptionView::jobSummary('purge', [])]) + ['status' => ['state' => 'done', 'kind' => 'purge', 'domain' => '', 'result' => [], 'error' => '',
            'warning' => 'The purge was made, but it could not be written to the panel audit: could not write to <x>', 'refresh' => false]]);
        self::assertStringContainsString('The job has finished.', $warned);
        self::assertStringContainsString('<p class="relical-notice"><strong>Warning:</strong> The purge was made, but it could not be written to the panel audit: could not write to &lt;x&gt;</p>', $warned);
    }

    /** Design 8.2: "dry run, then confirm": the page that confirms a real rebuild or repair shows its dry run. */
    public function testTheConfirmationOfARebuildOrRepairShowsItsDryRun(): void
    {
        $cli = __DIR__ . '/fixtures/contract/cli/';
        $row = ['name' => 'example.test'];
        foreach (['rebuild' => ['archive-rebuild-dry-run.json', 'The rebuilt index agrees with the current one'], 'repair' => ['archive-repair-dry-run.json', 'INBOX.Work, received 2019-05-14T09:30:00Z']] as $kind => [$fixture, $line]) {
            $html = self::render('index/job.phtml', [
                'kind' => $kind, 'row' => $row, 'alarm' => '', 'form' => '<form id="confirm"></form>',
                'dryRunSummary' => AdminSubscriptionView::jobSummary(AdminSubscriptionView::AFTER_DRY_RUN[$kind], json_decode((string) file_get_contents($cli . $fixture), true)),
            ]);
            self::assertStringContainsString($line, $html, $kind);
            self::assertStringContainsString('<td>alice@example.test</td>', $html, $kind);
            self::assertLessThan(strpos($html, '<form id="confirm">'), strpos($html, $line), $kind . ': the dry run is shown above the button');
        }

        $archive = self::render('index/job.phtml', ['kind' => 'archive', 'row' => $row, 'alarm' => '', 'form' => '<form id="confirm"></form>', 'dryRunSummary' => null]);
        self::assertStringContainsString('<form id="confirm"></form>', $archive);
        self::assertStringNotContainsString('relical-table', $archive);

        $job = self::methods()['jobAction'];
        self::assertStringContainsString("\$this->view->dryRunSummary = isset(AdminSubscriptionView::AFTER_DRY_RUN[\$kind]) && \$dryRun !== null", $job);
        self::assertStringContainsString("AdminSubscriptionView::jobSummary(AdminSubscriptionView::AFTER_DRY_RUN[\$kind], is_array(\$dryRun['result'] ?? null) ? \$dryRun['result'] : null)", $job);
    }

    /** A switches form that fails pm_Form_Simple's validation is answered with a message, never silently. */
    public function testAnInvalidSwitchesFormIsReported(): void
    {
        $body = self::methods()['subscriptionAction'];
        self::assertMatchesRegularExpression('/if \(\$switches !== null && \$switches->isValid\(\$post\)\) \{\s*\$this->saveSwitchesPost\(\$page, \$post\);\s*\} else \{\s*\$this->_status->addMessage\(\'error\', AdminSubscriptionView::invalidSwitches\(\$page\[\'view\'\]\[\'domains\'\], \$switches\?->getMessages\(\) \?\? \[\]\)\);/', $body);
    }

    /** The removal of the last 24 hours comes from the last report, read for the page. */
    public function testThePageReadsTheLastReport(): void
    {
        $body = self::methods()['subscriptionPage'];
        self::assertStringContainsString("RootScripts::run('cli.php', ['report'], self::SCRIPT_TIMEOUT)", $body);
        self::assertStringContainsString("Report::fromCli(\$call['code'], \$call['stdout'], \$call['stderr'])", $body);
    }

    // ----- the controller -----

    /** @return array<string, string> method name => body */
    private static function methods(): array
    {
        $source = (string) file_get_contents(self::CONTROLLER);
        preg_match_all('/\n    (?:public|private) function (\w+)\([^)]*\)[^{]*\{(.*?)\n    \}/s', $source, $m, PREG_SET_ORDER);
        $out = [];
        foreach ($m as [, $name, $body]) {
            $out[$name] = $body;
        }

        return $out;
    }

    /**
     * Every write the subscription page makes (a settings or switch write,
     * a job start) is in a method named ...Post, and each such method is
     * called only inside an `isPost()` branch: a GET (a link from
     * elsewhere, a page reload) changes nothing.
     */
    public function testTheSubscriptionPageChangesNothingOnAGet(): void
    {
        $methods = self::methods();
        $writes = ["'set-admin'", "'set-admin-domain'", "'set-client'", "'set-client-domain'", 'startJobInBackground'];
        $posts = [];
        foreach ($methods as $name => $body) {
            foreach ($writes as $write) {
                if (str_contains($body, $write)) {
                    self::assertStringEndsWith('Post', $name, $name . ' writes (' . $write . ') and must be POST only');
                    $posts[$name] = true;
                }
            }
        }
        self::assertSame(['saveSwitchesPost', 'saveSubscriptionSettingsPost', 'startJobPost', 'startArchiveJobPost', 'cancelGracePost'], array_keys($posts));

        $actions = ['subscriptionAction', 'jobAction', 'graceAction', 'cleanupAction', 'adoptHeld', 'restoreHeld', 'purgeDryRunHeld', 'purgeHeld'];
        foreach ($actions as $action) {
            $body = $methods[$action];
            $first = strpos($body, '->isPost()');
            self::assertNotFalse($first, $action);
            foreach (array_keys($posts) as $post) {
                $at = strpos($body, '$this->' . $post . '(');
                if ($at !== false) {
                    self::assertGreaterThan($first, $at, $action . ' calls ' . $post . ' only after asking isPost()');
                    self::assertSame(1, substr_count($body, '$this->' . $post . '('), $action);
                }
            }
        }
        foreach (array_keys($posts) as $post) {
            $callers = array_keys(array_filter($methods, static fn (string $body): bool => str_contains($body, '$this->' . $post . '(')));
            self::assertNotSame([], $callers, $post);
            self::assertSame([], array_diff($callers, $actions), $post . ' is called only from the actions\' POST branches');
        }
        self::assertStringNotContainsString('isPost', $methods['jobStatusAction'], 'the status page only reads');
        self::assertStringNotContainsString('startJob', $methods['jobStatusAction']);
    }

    /** A job starts only from AdminSubscriptionView::jobFlags, after the --check of the same arguments. */
    public function testAJobStartsFromWhatThePageOffersAfterItsCheck(): void
    {
        $body = self::methods()['startJobPost'];

        self::assertMatchesRegularExpression('/\$flags = AdminSubscriptionView::jobFlags\(\$row, \$kind, /', $body);
        self::assertStringContainsString('$args = array_merge([$job, $kind, $page[\'facts\'][\'name\'], $actor], $flags);', $body);
        self::assertLessThan(strpos($body, 'startJobInBackground($args'), strpos($body, "RootScripts::run('archive-job.php', array_merge([ArchiveJob::CHECK_FLAG], \$args)"));
        self::assertStringContainsString('ArchiveJob::startError($check, true)', $body);

        $job = self::methods()['jobAction'];
        self::assertStringContainsString('$this->subscriptionPage($id, true, $domain)', $job, 'the domain row is read again for the request');
        self::assertStringContainsString("\$candidate['name'] === \$domain", $job, 'the domain must be one of the subscription\'s mail domains now');
    }

    public function testTheStatusTableLinksEverySubscriptionToItsPage(): void
    {
        $body = self::methods()['statusRows'];
        self::assertStringContainsString("pm_Context::getActionUrl('index', 'subscription') . '?name=' . rawurlencode(\$row['subscription'])", $body);
        self::assertStringContainsString('Paths::SERVER_REPO', $body);
        self::assertStringContainsString('>Manage</a>', (string) file_get_contents(self::VIEWS . 'index/settings.phtml'));
    }

    public function testEveryViewOfThePageExists(): void
    {
        foreach (['subscription', 'job', 'job-status', 'grace'] as $view) {
            self::assertFileExists(self::VIEWS . 'index/' . $view . '.phtml');
        }
    }
}
