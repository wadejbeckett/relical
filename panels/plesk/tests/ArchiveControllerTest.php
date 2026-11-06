<?php

declare(strict_types=1);

namespace Noiz\Relical\Tests;

use Noiz\Relical\ArchiveAccess;
use DateTimeZone;
use Noiz\Relical\ArchiveFlow;
use Noiz\Relical\ArchiveRead;
use Noiz\Relical\CustomerArchiveView;
use Noiz\Relical\RestoreRecord;
use Noiz\Relical\SubscriptionSettings;
use PHPUnit\Framework\TestCase;

/**
 * The customer email archive screens as far as they can be read without
 * Plesk: the controller's source, its views and the hooks that declare
 * the permissions and the button (design 8.3).
 */
final class ArchiveControllerTest extends TestCase
{
    private const CONTROLLER = __DIR__ . '/../plib/controllers/ArchiveController.php';
    private const HOOKS = __DIR__ . '/../plib/hooks/';

    private static function source(): string
    {
        return (string) file_get_contents(self::CONTROLLER);
    }

    /** The body of one method of the controller. */
    private static function method(string $signature): string
    {
        $source = self::source();
        $at = strpos($source, $signature);
        self::assertIsInt($at, $signature);
        $end = strpos($source, "\n    }\n", $at);

        return substr($source, $at, (int) $end - $at);
    }

    public function testEveryActionHasItsView(): void
    {
        foreach (array_keys(ArchiveFlow::ACTIONS) as $action) {
            self::assertFileExists(__DIR__ . '/../plib/views/scripts/archive/' . $action . '.phtml');
        }
    }

    public function testThePermissionsAreDeclaredOnByDefault(): void
    {
        $source = (string) file_get_contents(self::HOOKS . 'Permissions.php');
        foreach (['ArchiveAccess::PERMISSION', 'ArchiveAccess::SETTINGS_PERMISSION', 'RestoreAccess::PERMISSION'] as $name) {
            self::assertMatchesRegularExpression('/' . preg_quote($name, '/') . ' => \[\s*\'default\' => true,/', $source, $name);
        }
        self::assertSame('relical_archive', ArchiveAccess::PERMISSION);
        self::assertSame('relical_archive_settings', ArchiveAccess::SETTINGS_PERMISSION);
        self::assertSame(SubscriptionSettings::PERMISSION, ArchiveAccess::SETTINGS_PERMISSION, 'the one subscription-settings.php checks as root');
    }

    public function testTheButtonOpensTheArchiveScreensOnlyForAnArchivedSubscription(): void
    {
        $source = (string) file_get_contents(self::HOOKS . 'CustomButtons.php');
        self::assertStringContainsString("'link' => pm_Context::getActionUrl('archive', 'index'),", $source);
        self::assertStringContainsString("'visibility' => [\$this, 'isArchiveVisible'],", $source);
        self::assertSame(1, preg_match('/public function isArchiveVisible\(\$params\): bool\n    \{(.*?)\n    \}\n/s', $source, $m));
        $access = strpos($m[1], 'PleskDomains::archiveAccess($params)');
        $allowed = strpos($m[1], 'if (!$access->allowed()) {');
        $read = strpos($m[1], "RootScripts::run('archive-read.php', ['domains'");
        self::assertTrue(is_int($access) && is_int($allowed) && is_int($read) && $access < $allowed && $allowed < $read, 'no root script for a viewer who is refused');
        self::assertStringContainsString('ArchiveFlow::buttonVisible($access, ArchiveFlow::domains(', $m[1]);
        self::assertStringContainsString('catch (Throwable $e)', $m[1]);
    }

    public function testTheSubscriptionNeverComesFromTheRequest(): void
    {
        $source = self::source();
        self::assertStringNotContainsString("getParam('subscription')", $source);
        self::assertStringNotContainsString("getParam('dom_id')", $source, 'the domain id is read once, through PleskDomains');
        self::assertStringContainsString('ArchiveRequest::restore($this->subscription(), $form->getValues(), $domains[\'domains\'], $status, $points, $mailboxes, $this->access->isAdmin(), $id)', $source);
        self::assertStringContainsString("['domains', (string) \$this->access->subscriptionId(), \$this->subscription()]", $source);
        self::assertStringContainsString("['set-client', (string) \$this->access->subscriptionId(), \$actor,", $source);
    }

    public function testARestoreIsCheckedBeforeItIsDetached(): void
    {
        $start = self::method('private function start(string $id, array $args): void');
        $refusal = strpos($start, 'RestoreRecord::startRefusal(');
        $check = strpos($start, "RootScripts::run('restore-run.php', array_merge([Command::CHECK_FLAG, \$id], \$marker, \$args)");
        $error = strpos($start, 'RestoreRecord::startError(');
        $detach = strpos($start, "RootScripts::startScriptInBackground('restore-run.php', array_merge([\$id], \$marker, \$args))");
        self::assertTrue(is_int($refusal) && is_int($check) && is_int($error) && is_int($detach));
        self::assertTrue($refusal < $check && $check < $error && $error < $detach);
        self::assertStringContainsString('RestoreRecord::ARCHIVE_UNIT', $start, 'the archive\'s own counter');
    }

    public function testACustomerStartsOnlyTheRemovalDryRun(): void
    {
        $removal = self::method('public function removalAction()');
        self::assertSame(1, preg_match_all("/\\\$args = \\[\\\$id, '([a-z-]+)', \\\$this->subscription\\(\\), \\\$actor, '--domain', \\\$domain\\];/", $removal, $m));
        self::assertSame(['removal-dry-run'], $m[1]);
        self::assertStringContainsString('ArchiveRequest::restorableDomain($domains[\'domains\'], $domain)', $removal, 'only an active archive of the subscription');
        self::assertStringContainsString("\$view['kind'] !== 'removal-dry-run'", self::method('private function removalStatus(string $job): void'), 'no other job of the subscription is shown');
    }

    /**
     * Frozen means frozen (plan 5.9 item 8): GET and POST of the settings
     * page read the archived domains and the settings first, and while an
     * archive of the subscription is frozen build no form, save nothing and
     * show one sentence. subscription-settings.php refuses the writes as
     * root too (SettingsFreezeTest).
     */
    public function testAFrozenSubscriptionGetsNoSettingsForm(): void
    {
        $action = self::method('public function settingsAction()');
        $domains = strpos($action, '$domains = $this->archivedDomains();');
        $unread = strpos($action, "if (\$domains['error'] !== '') {\n            \$this->view->error = \$domains['error'];\n            return;\n        }");
        $page = strpos($action, '$page = $this->settingsPage();');
        $frozen = strpos($action, "if (ArchiveFlow::settingsFrozen(\$page['doc'], \$domains['domains'])) {\n            \$this->view->frozen = true;\n            return;\n        }");
        $form = strpos($action, '$form = $this->settingsForm($page);');
        foreach (['domains' => $domains, 'unread' => $unread, 'page' => $page, 'frozen' => $frozen, 'form' => $form] as $what => $at) {
            self::assertIsInt($at, $what);
        }
        self::assertTrue($domains < $unread && $unread < $page && $page < $frozen && $frozen < $form, 'no form, and nothing saved, while frozen');
        self::assertSame(1, substr_count($action, 'isPost()'), 'the POST is handled after the frozen check only');
        self::assertTrue(strpos($action, 'isPost()') > $frozen);

        $html = self::render('archive/settings.phtml', ['page' => null, 'frozen' => true, 'error' => '', 'form' => null, 'removalUrl' => '', 'indexUrl' => '/i']);
        self::assertStringContainsString('<p>' . CustomerArchiveView::NOT_AVAILABLE . '</p>', $html);
        self::assertStringNotContainsString('class="relical-error"', $html);
        self::assertStringNotContainsString('<form', $html);
    }

    public function testACustomerReadsTheFrozenRefusalOfTheRootScript(): void
    {
        $settingsError = self::method('private function settingsError(string $message): string');
        self::assertSame(1, preg_match("/preg_match\('(\/\^\(\?:.*?\)\/)', \\\$why\)/", $settingsError, $m), 'the plain refusals are listed');
        self::assertSame(1, preg_match($m[1], \Noiz\Relical\SettingsStore::FROZEN), 'the frozen refusal is one of them');
    }

    public function testErrorsOfTheDecodersAreMadeSafeForCustomers(): void
    {
        $source = self::source();
        // Every RuntimeException's message reaches the view through safeError().
        preg_match_all('/catch \((?:\w+ \| )*RuntimeException(?: \| \w+)* \$e\) \{(.*?)\n        \}/s', $source, $m);
        self::assertNotEmpty($m[1]);
        foreach ($m[1] as $block) {
            $raw = preg_replace('/\$this->safeError\(\$e->getMessage\(\)\)/', '', $block);
            self::assertStringNotContainsString('$e->getMessage()', (string) $raw, 'a raw message in: ' . trim($block));
        }
        self::assertStringContainsString("return ['domains' => [], 'error' => \$this->safeError(\$e->getMessage())];", self::method('private function archivedDomains(): array'));
    }

    /**
     * safeError() is the one place that keeps the server's words from a
     * customer: it is CustomerArchiveView::safeError() (tested there) for
     * the viewer, and every read of a root script, on every page, fails
     * through it.
     */
    public function testTheServersWordsReachACustomerOnlyThroughTheViewsDecision(): void
    {
        $body = self::method('private function safeError(string $message): string');
        self::assertSame(
            "private function safeError(string \$message): string\n    {\n        return CustomerArchiveView::safeError(\$message, \$this->access->isAdmin());",
            $body
        );
        $read = self::method('private function read(string $script, array $args): array');
        self::assertStringContainsString("if (\$result['code'] !== 0 || !is_array(\$result['data'])) {\n            throw new RuntimeException(\$this->safeError(RootScripts::error(\$result)));\n        }", $read);
        self::assertSame(1, substr_count($read, 'RootScripts::run('));
        // The overview, the restore page and the settings page read only
        // through read() and show its failures through safeError().
        foreach (['public function indexAction()', 'public function restoreAction()', 'public function settingsAction()'] as $action) {
            self::assertStringNotContainsString('RootScripts::run(', self::method($action), $action);
        }
        self::assertStringContainsString('$this->view->error = $this->safeError($e->getMessage());', self::method('public function restoreAction()'));
        self::assertStringContainsString('$this->view->error = $this->safeError($e->getMessage());', self::method('private function settingsPage(): ?array'));
        self::assertStringContainsString("\$out[\$domain['name']] = ['data' => null, 'error' => \$this->safeError(\$e->getMessage())];", self::method('private function statuses(array $domains): array'));
    }

    /**
     * The restore form, its archive-points read and its mailbox list are
     * built only once the core's own archive-status says the archive is
     * active (ArchiveRequest::restoreStatus(), tested there): the usage
     * document can lag behind a freeze. A refusal redirects with its
     * sentence and builds nothing.
     */
    public function testTheRestoreFormIsBuiltOnlyForAnArchiveTheCoreListsActive(): void
    {
        $action = self::method('public function restoreAction()');
        $status = strpos($action, "\$status = ArchiveRequest::restoreStatus(\$domains['domains'], \$domain, \$mbx, fn (string \$name): array => \$this->status(\$name));");
        $points = strpos($action, "\$points = \$this->read('archive-read.php', ['points',");
        $mailboxes = strpos($action, "\$mailboxes = RestoreRequest::mailboxes(\$this->read('restore-read.php', ['mailboxes',");
        $refused = strpos($action, "} catch (InvalidArgumentException \$e) {\n            \$this->_status->addMessage('error', \$e->getMessage());\n            \$this->redirectTo(\$this->url('restore'));\n            return;\n        }");
        $form = strpos($action, '$form = $this->restoreForm(');
        foreach (['status' => $status, 'points' => $points, 'mailboxes' => $mailboxes, 'refused' => $refused, 'form' => $form] as $what => $at) {
            self::assertIsInt($at, $what);
        }
        self::assertTrue($status < $points && $points < $mailboxes && $mailboxes < $refused && $refused < $form);
        self::assertSame(1, substr_count($action, '$this->status('), 'archive-status is read once, inside restoreStatus()');
        self::assertStringNotContainsString('mailboxOptions($status))', substr($action, 0, (int) $form), 'the mailbox is checked by restoreStatus()');
    }

    /**
     * Frozen means frozen (plan 5.9 item 8): the administrator's freeze
     * closes the overview and the restore page at once
     * (ArchiveFlow::withAdminFreeze()), and restore-run.php refuses every
     * freeze as root (ArchiveRequest::frozenCheck()).
     */
    public function testTheAdministratorsFreezeClosesTheOverviewAndTheRestorePage(): void
    {
        foreach (['public function indexAction()', 'public function restoreAction()'] as $action) {
            $body = self::method($action);
            self::assertStringContainsString('$domains = $this->archivedDomainsNow();', $body, $action);
            self::assertStringNotContainsString('$this->archivedDomains()', $body, $action);
        }
        $now = self::method('private function archivedDomainsNow(): array');
        $read = strpos($now, '$doc = $this->settingsDoc();');
        $unread = strpos($now, "} catch (RuntimeException \$e) {\n            return ['domains' => [], 'error' => \$this->safeError(\$e->getMessage())];\n        }");
        $freeze = strpos($now, "return ['domains' => ArchiveFlow::withAdminFreeze(\$domains['domains'], \$doc), 'error' => ''];");
        self::assertTrue(is_int($read) && is_int($unread) && is_int($freeze) && $read < $unread && $unread < $freeze);

        $domains = ArchiveFlow::withAdminFreeze(
            ArchiveRead::subscriptionDomains(json_decode((string) file_get_contents(__DIR__ . '/fixtures/contract/usage.json'), true), '17', 'example.test'),
            ['admin' => ['frozen' => true]]
        );
        $status = json_decode((string) file_get_contents(__DIR__ . '/fixtures/contract/cli/archive-status.json'), true);
        $html = self::render('archive/index.phtml', [
            'error' => '', 'subscription' => 'example.test', 'restoreUrl' => '/r', 'settingsUrl' => '/s',
            'overview' => CustomerArchiveView::overview($domains, ['example.test' => ['data' => $status, 'error' => '']], 365, new DateTimeZone('UTC')),
        ]);
        self::assertStringContainsString('<h3>example.test</h3>' . "\n" . '<p>' . CustomerArchiveView::NOT_AVAILABLE . '</p>', $html);
        self::assertStringNotContainsString('alice@example.test', $html);
    }

    public function testTheStatusPageShowsOnlyRestoresFromTheArchive(): void
    {
        self::assertStringContainsString("(\$result['data']['record']['unit'] ?? null) === RestoreRecord::ARCHIVE_UNIT", self::method('public function statusAction()'));
    }

    public function testTheAdministratorAloneIsOfferedToIgnoreTheQuota(): void
    {
        self::assertMatchesRegularExpression("/if \\(\\\$this->access->isAdmin\\(\\)\\) \\{\\s*\\\$form->addElement\\('checkbox', 'ignore_quota'/", self::method('private function restoreForm('));
    }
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

    public function testTheOverviewPageShowsAFrozenArchiveAsOneSentence(): void
    {
        $domains = ArchiveRead::subscriptionDomains(json_decode((string) file_get_contents(__DIR__ . '/fixtures/contract/usage.json'), true), '17', 'example.test');
        $status = json_decode((string) file_get_contents(__DIR__ . '/fixtures/contract/cli/archive-status.json'), true);
        $html = self::render('archive/index.phtml', [
            'error' => '', 'subscription' => 'example.test', 'restoreUrl' => '/r', 'settingsUrl' => '/s',
            'overview' => CustomerArchiveView::overview($domains, ['example.test' => ['data' => $status, 'error' => '']], 365, new DateTimeZone('UTC')),
        ]);

        self::assertStringContainsString('<h3>shop.example.test</h3>' . "\n" . '<p>' . CustomerArchiveView::NOT_AVAILABLE . '</p>', $html);
        self::assertStringContainsString('<tr><td>alice@example.test</td><td>40211</td><td>3.0 GiB</td><td>yes</td></tr>', $html);
        self::assertStringContainsString('href="/r">Restore archived mail</a>', $html);
        self::assertStringContainsString('href="/s">Settings</a>', $html);
        self::assertStringNotContainsString('href="/s"', self::render('archive/index.phtml', [
            'error' => '', 'subscription' => 'example.test', 'restoreUrl' => '/r', 'settingsUrl' => '',
            'overview' => CustomerArchiveView::overview($domains, [], 365),
        ]), 'no settings link without the permission');
    }

    public function testTheStatusPageSaysWhereTheRestoredMessagesAre(): void
    {
        $record = RestoreRecord::finished(
            RestoreRecord::running('20261106091200-4f2a9c1e0b3d5a7c9e1f2a4b', ['archive-restore', '--subscription', 'example.test', '--domain', 'example.test', '--from', '4', '--into', 'bob@example.test', '--request', '20261106091200-4f2a9c1e0b3d5a7c9e1f2a4b'], 1),
            0,
            (string) file_get_contents(__DIR__ . '/fixtures/contract/cli/archive-restore.json'),
            '',
            false,
            2
        );
        $html = self::render('archive/status.phtml', [
            'restore' => RestoreRecord::view($record, 'example.test', null, 3, false),
            'refreshUrl' => '', 'refreshSeconds' => 5, 'readError' => '', 'id' => '20261106091200-4f2a9c1e0b3d5a7c9e1f2a4b', 'indexUrl' => '/i',
        ]);

        self::assertStringContainsString('The messages are in the new folder <code>Restored archive of alice 2026-11-06 4f2a9c1e</code>' . "\n" . '    of <code>bob@example.test</code> (912 messages).', $html);
    }
}
