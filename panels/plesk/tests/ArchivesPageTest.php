<?php

declare(strict_types=1);

namespace Noiz\Relical\Tests;

use Noiz\Relical\AdminSubscriptionView;
use Noiz\Relical\ArchivesView;
use Noiz\Relical\Cleanup;
use Noiz\Relical\DomainSettings;
use Noiz\Relical\EffectiveSettings;
use Noiz\Relical\Report;
use Noiz\Relical\Settings;
use Noiz\Relical\SubscriptionSettings;
use PHPUnit\Framework\TestCase;

/**
 * The archives page and the clean-up page as IndexController serves them:
 * the views rendered with what the controller hands them, and the
 * controller's source for the rules that cannot run without Plesk.
 */
final class ArchivesPageTest extends TestCase
{
    private const CONTROLLER = __DIR__ . '/../plib/controllers/IndexController.php';
    private const NOW = 1793956320; // 2026-11-06T09:12:00Z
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

    /** @return array<string, mixed> */
    private static function page(int $now = self::NOW): array
    {
        return ArchivesView::build(json_decode((string) file_get_contents(__DIR__ . '/fixtures/contract/cli/archive-list-held.json'), true), $now);
    }

    /** @param array<string, mixed> $over @return array<string, mixed> */
    private static function vars(array $page, array $over = []): array
    {
        return array_replace([
            'page' => $page, 'url' => '/modules/relical/index.php/index/archives', 'backUrl' => '/modules/relical/', 'mode' => 'list',
            'readError' => '', 'targets' => [], 'target' => null, 'guards' => null, 'dryRunFound' => false, 'other' => false,
            'switchUrl' => '/s', 'chooseUrl' => '/c?subscription=', 'dryRunUrl' => '/d', 'form' => '<form id="action"></form>',
        ], $over);
    }

    public function testTheListShowsEveryArchiveAndOnlyItsActions(): void
    {
        $html = self::render('index/archives.phtml', self::vars(self::page()));

        self::assertStringContainsString('<code>a1b2c3d4e5f607189</code>', $html);
        self::assertStringContainsString('Held since 2025-10-20T02:00:00Z (archiving ended)', $html);
        self::assertStringContainsString('<td>cust0</td>', $html);
        self::assertStringContainsString('<td>1.0 GiB</td>', $html);
        self::assertStringContainsString('href="/modules/relical/index.php/index/archives?archive=a1b2c3d4e5f607189&amp;do=purge-dry-run">Purge (dry run first)</a>', $html);
        self::assertStringContainsString('href="/modules/relical/index.php/index/archives?archive=a1b2c3d4e5f607189&amp;do=adopt">Adopt into a domain</a>', $html);
        self::assertStringContainsString('href="/modules/relical/index.php/index/archives?archive=a1b2c3d4e5f607189&amp;do=restore">Restore into a mailbox</a>', $html);
        self::assertStringContainsString('<td>a0c2d3e4f5a6b7c8e</td>', $html, 'the archives sharing a binding');
        self::assertStringNotContainsString('archive=a0c2d3e4f5a6b7c8e&amp;do=restore', $html, 'an empty archive has nothing to restore');
        self::assertStringNotContainsString('archive=a0c1d2e3f4a5b6c7d&amp;do=purge-dry-run', $html, 'a duplicate binding is not purged');

        $early = self::render('index/archives.phtml', self::vars(self::page(strtotime('2026-10-01T00:00:00Z'))));
        self::assertStringNotContainsString('do=purge-dry-run', $early, 'no purge before it is due');
        self::assertStringContainsString('It can be purged from 2026-10-20T02:00:00Z, when its hold period ends.', $early);

        self::assertStringContainsString('The archives could not be listed: no list', self::render('index/archives.phtml', self::vars(ArchivesView::build(['error' => 'no list'], self::NOW))));
    }

    public function testThePageEscapesWhatTheCoreSays(): void
    {
        $page = self::page();
        $page['rows'][0]['status'] = '<script>x</script>';
        $html = self::render('index/archives.phtml', self::vars($page));
        self::assertStringNotContainsString('<script>x', $html);
        self::assertStringContainsString('&lt;script&gt;x&lt;/script&gt;', $html);
    }

    public function testThePurgeConfirmationShowsEveryGuardAndIsWithheldWhenOneFailed(): void
    {
        $page = self::page();
        $row = $page['rows'][0];
        $dry = json_decode((string) file_get_contents(__DIR__ . '/fixtures/contract/cli/archive-purge-dry-run.json'), true);
        $vars = self::vars($page, ['mode' => 'purge', 'row' => $row, 'dryRunFound' => true, 'guards' => ArchivesView::purgeGuards($dry)]);
        $html = self::render('index/archives.phtml', $vars);
        self::assertStringContainsString('live domain old.example.test (id 41) has archiving on', $html);
        self::assertStringContainsString('the purge needs the second tick below', $html);
        self::assertStringContainsString('<form id="action"></form>', $html);

        $dry['guards'][0]['ok'] = false;
        $blocked = self::render('index/archives.phtml', array_replace($vars, ['guards' => ArchivesView::purgeGuards($dry)]));
        self::assertStringContainsString('A guard failed, so the archive cannot be purged.', $blocked);
        self::assertStringNotContainsString('<form id="action">', $blocked);

        $none = self::render('index/archives.phtml', array_replace($vars, ['dryRunFound' => false]));
        self::assertStringContainsString('A purge runs only after its own finished dry run of the last hour.', $none);
        self::assertStringNotContainsString('<form id="action">', $none);
    }

    public function testTheSwitchIsShownForAdoptAndRestore(): void
    {
        $page = self::page();
        $row = $page['rows'][0];
        foreach (['adopt' => 'domains of other accounts', 'restore' => 'subscriptions of other accounts'] as $mode => $text) {
            $html = self::render('index/archives.phtml', self::vars($page, ['mode' => $mode, 'row' => $row, 'targets' => [['subscription' => 'new.example.test', 'label' => 'new.example.test (account cust0, the previous account)']], 'switchUrl' => '/archives?archive=a1b2c3d4e5f607189&do=' . $mode . '&other=1']));
            self::assertStringContainsString('<a href="/archives?archive=a1b2c3d4e5f607189&amp;do=' . $mode . '&amp;other=1">Different account</a>: list the ' . $text, $html, $mode);
            self::assertStringContainsString('<strong>cust0</strong>', $html, $mode . ': the previous account');
        }
    }

    /** @return array<string, mixed> */
    private static function subscriptionRow(string $state = 'active'): array
    {
        $settings = new Settings(static fn (string $key, ?string $default): ?string => $default);
        $facts = [
            'id' => '17', 'name' => 'example.test', 'account' => ['id' => '5', 'login' => 'cust1'], 'webspace_suspended' => false, 'plan_item' => true,
            'domains' => [['id' => '17', 'guid' => self::GUID, 'name' => 'example.test', 'main' => true, 'mail' => true, 'suspended' => false]],
            'notes' => [],
        ];
        $status = array_replace(json_decode((string) file_get_contents(__DIR__ . '/fixtures/contract/cli/archive-status.json'), true), ['state' => $state]);

        return AdminSubscriptionView::build($facts, SubscriptionSettings::blank('17'), [self::GUID => ['record' => DomainSettings::blank(self::GUID), 'error' => '']],
            EffectiveSettings::fromSettings($settings), $settings->clientLimits(), ['example.test' => ['data' => $status, 'error' => '']], Report::fromCli(1, '', ''));
    }

    public function testTheSubscriptionPageLinksTheCleanUpOfAnActiveArchive(): void
    {
        $vars = ['switchesForm' => '', 'settingsForm' => '', 'jobUrl' => '/j', 'graceUrl' => '/g', 'backUrl' => '/',
            'cleanupUrl' => '/modules/relical/index.php/index/cleanup?id=17', 'archivesUrl' => '/modules/relical/index.php/index/archives'];
        $html = self::render('index/subscription.phtml', $vars + ['page' => self::subscriptionRow()]);
        self::assertStringContainsString('href="/modules/relical/index.php/index/cleanup?id=17&amp;domain=example.test">Clean-up</a>', $html);
        self::assertStringContainsString('href="/modules/relical/index.php/index/archives">archives page</a>', $html);
        self::assertStringNotContainsString('>Clean-up</a>', self::render('index/subscription.phtml', $vars + ['page' => self::subscriptionRow('frozen')]), 'a frozen archive removes nothing');

        $controller = (string) file_get_contents(self::CONTROLLER);
        self::assertStringContainsString("\$this->view->cleanupUrl = pm_Context::getActionUrl('index', 'cleanup') . '?id=' . rawurlencode(\$id);", $controller);
        self::assertStringContainsString("\$this->view->archivesUrl = pm_Context::getActionUrl('index', 'archives');", $controller);
    }

    public function testTheCleanUpPages(): void
    {
        $ask = self::render('index/cleanup.phtml', ['domain' => 'example.test', 'confirming' => false, 'dryRun' => null, 'form' => '<form id="dry"></form>', 'restartUrl' => '/r', 'backUrl' => '/b']);
        self::assertStringContainsString('<form id="dry"></form>', $ask);
        self::assertStringContainsString('<strong>example.test</strong>', $ask);

        $fixture = json_decode((string) file_get_contents(__DIR__ . '/fixtures/contract/cli/archive-cleanup-dry-run.json'), true);
        $confirm = self::render('index/cleanup.phtml', ['domain' => 'example.test', 'confirming' => true, 'dryRun' => Cleanup::summary('cleanup-dry-run', $fixture), 'form' => '<form id="run"></form>', 'restartUrl' => '/r', 'backUrl' => '/b']);
        self::assertStringContainsString('<td>alice@example.test</td><td>30211</td>', $confirm);
        self::assertLessThan(strpos($confirm, '<form id="run">'), strpos($confirm, 'p7c2e91a0b3d4f5e6'), 'the plan is shown above the button');

        $lost = self::render('index/cleanup.phtml', ['domain' => 'example.test', 'confirming' => true, 'dryRun' => null, 'form' => '<form id="run"></form>', 'restartUrl' => '/r', 'backUrl' => '/b']);
        self::assertStringNotContainsString('<form id="run">', $lost, 'no run without its dry run');
        self::assertStringContainsString('href="/r">Start the dry run again</a>', $lost);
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

    /** Each form sends only what ArchivesView or Cleanup built from what the page offers now. */
    public function testEveryStartComesFromTheViewModel(): void
    {
        $m = self::methods();
        self::assertStringContainsString('$adopt = ArchivesView::adoptFlags($row, $targets, $form->getValues() + [\'other_account\' => $other ? \'1\' : \'\']);', $m['adoptHeld']);
        self::assertStringContainsString("\$this->startArchiveJobPost('adopt', \$adopt['subscription'], \$adopt['flags']", $m['adoptHeld']);
        self::assertStringContainsString('$restore = ArchivesView::restoreFlags($row, $status, $targets, $mailboxes, $form->getValues() + [\'other_account\' => $other ? \'1\' : \'\']);', $m['restoreHeld']);
        self::assertStringContainsString("\$this->startArchiveJobPost('restore-into', \$restore['subscription'], \$restore['flags']", $m['restoreHeld']);
        self::assertStringContainsString('$flags = ArchivesView::purgeFlags($row, $dryRun, $form->getValues(), time());', $m['purgeHeld']);
        self::assertStringContainsString('&& ArchivesView::dryRunRecent($dryRun, time());', $m['purgeHeld'], 'an old dry run shows no purge form');
        self::assertStringContainsString("\$this->startArchiveJobPost('purge-dry-run', \$row['subscription']['name'], ['--archive', \$row['archive']]", $m['purgeDryRunHeld']);
        self::assertStringContainsString('Cleanup::dryRunFlags($row, $status, $form->getValues(), time())', $m['cleanupAction']);
        self::assertStringContainsString("Cleanup::runFlags(\$row, \$dryRun, (string) \$form->getValue('confirm'), time())", $m['cleanupAction']);

        // The archive acted on is one the core listed now, with that action offered.
        self::assertStringContainsString("if (\$row === null || \$action === null || !isset(\$row['actions'][\$action])) {", $m['archivesAction']);
        // The switch is the request's, sent along as a hidden field; the targets are built with it.
        self::assertStringContainsString("\$other = (string) \$request->getParam('other') === '1';", $m['archivesAction']);
        self::assertStringContainsString('ArchivesView::adoptTargets($page, $row, $usage, $this->ownDomain($row), $other, fn (string $name): ?string => $this->liveGuid($name))', $m['adoptHeld']);
        self::assertStringContainsString('pm_Domain::getByName($name)', $m['liveGuid'], 'the GUID of a live target is Plesk\'s');
        self::assertStringContainsString('strtolower((string) $domain->getGuid())', $m['liveGuid']);
        self::assertStringContainsString('ArchivesView::restoreTargets($row, $this->usageDocument(), $other)', $m['restoreHeld']);

        $start = $m['startArchiveJobPost'];
        self::assertLessThan(strpos($start, 'startJobInBackground($args'), strpos($start, "RootScripts::run('archive-job.php', array_merge([ArchiveJob::CHECK_FLAG], \$args)"));
        self::assertStringContainsString('ArchiveJob::startError($check, true)', $start);
    }

    public function testTheJobStatusPageLeadsFromEachDryRunToItsRun(): void
    {
        $body = self::methods()['jobStatusAction'];
        self::assertStringContainsString("\$view['kind'] === 'cleanup-dry-run'", $body);
        self::assertStringContainsString("pm_Context::getActionUrl('index', 'cleanup') . '?' . \$query(['name' => \$subscription, 'domain' => \$view['domain'], 'after' => \$job])", $body);
        self::assertStringContainsString("\$view['kind'] === 'purge-dry-run' && \$archive !== '' && !ArchivesView::purgeGuards(", $body, 'a dry run whose guard failed leads to no purge');
        self::assertStringContainsString("['archive' => \$archive, 'do' => 'purge', 'after' => \$job]", $body);
        self::assertStringContainsString('AdminSubscriptionView::allJobLabels()', $body);
        foreach (array_keys(Cleanup::JOB_LABELS + ArchivesView::JOB_LABELS) as $kind) {
            self::assertArrayHasKey($kind, AdminSubscriptionView::allJobLabels());
            self::assertNotNull(Cleanup::summary($kind, []) ?? ArchivesView::jobSummary($kind, []), $kind . ' has a summary');
        }
        self::assertArrayNotHasKey('cleanup', AdminSubscriptionView::JOB_LABELS, 'the generic job page never starts a clean-up');
        self::assertArrayNotHasKey('purge', AdminSubscriptionView::JOB_LABELS, 'nor a purge');
    }

    public function testTheSettingsPageLinksTheArchivesPage(): void
    {
        self::assertStringContainsString('Held email archives</a>', (string) file_get_contents(__DIR__ . '/../plib/views/scripts/index/settings.phtml'));
        self::assertStringContainsString("\$this->view->archivesUrl = pm_Context::getActionUrl('index', 'archives');", self::methods()['settingsAction']);
        foreach (['archives', 'cleanup'] as $view) {
            self::assertFileExists(__DIR__ . '/../plib/views/scripts/index/' . $view . '.phtml');
        }
    }
}
