<?php

declare(strict_types=1);

namespace Noiz\Relical\Tests;

use Noiz\Relical\NotAvailable;
use Noiz\Relical\Tabs;
use PHPUnit\Framework\TestCase;

/**
 * The six tabs (SCREENS-3.md 1a) and the three tab pages that are not
 * built yet (section 2): Recovery, Settings and Log each show the tab row
 * with their own tab marked, the zone line and the one line of the shared
 * "Not available yet" pattern, and nothing else. Their controllers refuse
 * everybody who is not an administrator, as IndexController does.
 */
final class TabPagesTest extends TestCase
{
    private const CONTROLLERS = __DIR__ . '/../plib/controllers/';
    private const VIEWS = __DIR__ . '/../plib/views/scripts/';

    /** Each new page: its tab id, its controller file and its view. */
    private const PAGES = [
        'recovery' => ['RecoveryController.php', 'recovery/index.phtml'],
        'settings' => ['SettingsController.php', 'settings/index.phtml'],
        'log' => ['LogController.php', 'log/index.phtml'],
    ];

    public static function url(string $controller, string $action): string
    {
        return '/modules/relical/index.php/' . $controller . '/' . $action;
    }

    public function testTheSixTabsInOrderWithTheirIdsAndPages(): void
    {
        $tabs = Tabs::admin('overview', [self::class, 'url']);

        self::assertSame(['Overview', 'Destinations', 'Jobs', 'Recovery', 'Settings', 'Log'], array_column($tabs, 'title'));
        self::assertSame(['relical-tab-overview', 'relical-tab-destinations', 'relical-tab-jobs', 'relical-tab-recovery', 'relical-tab-settings', 'relical-tab-log'], array_column($tabs, 'id'));
        self::assertSame([
            '/modules/relical/index.php/index/index',
            '/modules/relical/index.php/index/destinations',
            '/modules/relical/index.php/jobs/index',
            '/modules/relical/index.php/recovery/index',
            '/modules/relical/index.php/settings/index',
            '/modules/relical/index.php/log/index',
        ], array_column($tabs, 'link'));
        self::assertSame(['index', 'index', 'jobs', 'recovery', 'settings', 'log'], array_column($tabs, 'controller'));
        self::assertSame(['index', 'destinations', 'index', 'index', 'index', 'index'], array_column($tabs, 'action'));
    }

    public function testEachOfTheSixMarksOnlyItself(): void
    {
        $ids = ['overview', 'destinations', 'jobs', 'recovery', 'settings', 'log'];
        foreach ($ids as $i => $current) {
            $expected = array_fill(0, 6, false);
            $expected[$i] = true;
            self::assertSame($expected, array_column(Tabs::admin($current, [self::class, 'url']), 'active'), $current);
        }
    }

    /** No tab points at the 0.3.0 pages index/settings and index/log, which stay as built. */
    public function testNoTabPointsAtThe030Pages(): void
    {
        $links = array_column(Tabs::admin('overview', [self::class, 'url']), 'link');

        self::assertNotContains('/modules/relical/index.php/index/settings', $links);
        self::assertNotContains('/modules/relical/index.php/index/log', $links);
    }

    public function testAnUnknownTabStillThrows(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        Tabs::admin('archive', [self::class, 'url']);
    }

    /** @param array<string, mixed> $vars */
    private static function render(string $file, array $vars): string
    {
        $view = new class ($vars) {
            /** @param array<string, mixed> $vars */
            public function __construct(private array $vars)
            {
            }

            public function __get(string $name): mixed
            {
                return $this->vars[$name];
            }

            public function __isset(string $name): bool
            {
                return isset($this->vars[$name]);
            }

            /** pm_View_Helper_RenderTabs: the tab titles, the active one starred. */
            public function renderTabs(array $tabs): string
            {
                return '<div class="tabs">' . implode(' ', array_map(static fn (array $tab): string => $tab['title'] . ($tab['active'] ? '*' : ''), $tabs)) . '</div>';
            }
        };
        $render = function () use ($file): void {
            include $file;
        };
        ob_start();
        try {
            \Closure::bind($render, $view, null)();
        } finally {
            $html = (string) ob_get_clean();
        }

        return $html;
    }

    /** @return iterable<string, array{string}> */
    public static function pages(): iterable
    {
        foreach (array_keys(self::PAGES) as $id) {
            yield $id => [$id];
        }
    }

    /** @dataProvider pages */
    public function testThePageShowsTheTabsTheZoneAndOneLine(string $id): void
    {
        $html = self::render(self::VIEWS . self::PAGES[$id][1], [
            'tabs' => Tabs::admin($id, [self::class, 'url']),
            'zone' => 'Server time: UTC',
        ]);

        $titles = ['overview' => 'Overview', 'destinations' => 'Destinations', 'jobs' => 'Jobs', 'recovery' => 'Recovery', 'settings' => 'Settings', 'log' => 'Log'];
        $marked = implode(' ', array_map(static fn (string $tab, string $title): string => $title . ($tab === $id ? '*' : ''), array_keys($titles), $titles));
        self::assertStringContainsString('<div class="tabs">' . $marked . '</div>', $html);
        self::assertStringContainsString('<div class="relical-zone"><span>Server time: UTC</span></div>', $html);
        self::assertSame('Not available yet in this version.', NotAvailable::TAB_LINE);
        self::assertSame(1, substr_count($html, '<p id="relical-not-available">Not available yet in this version.</p>'));
        self::assertSame(1, substr_count($html, 'Not available yet'), 'one line and nothing else that is not built');
        self::assertLessThan(strpos($html, 'id="relical-not-available"'), strpos($html, 'class="relical-zone"'));
        $markup = (string) preg_replace('#<style[^>]*>.*?</style>#s', '', $html);
        foreach (['<a ', '<a>', '<form', '<button', '<input', '<select', 'relical-button', '<script'] as $control) {
            self::assertStringNotContainsString($control, $markup, $id . ': no link, form or button');
        }
        self::assertSame([], PageMarkup::duplicateIds($html));
        self::assertStringContainsString('.relical-not-available', $html, 'the shared style is included');
    }

    /** @dataProvider pages */
    public function testTheControllerRefusesANonAdministratorAndMarksItsTab(string $id): void
    {
        $file = self::CONTROLLERS . self::PAGES[$id][0];
        self::assertFileExists($file);
        $source = (string) file_get_contents($file);
        $class = basename($file, '.php');

        self::assertSame(1, preg_match('/^class ' . $class . ' extends pm_Controller_Action$/m', $source), $class);
        self::assertSame(1, preg_match('/public function init\(\)\s*\{(.*?)\n    \}/s', $source, $init), $class . ' has an init()');
        self::assertMatchesRegularExpression(
            '/^\s*parent::init\(\);\s*if \(!pm_Session::getClient\(\)->isAdmin\(\)\) \{\s*throw new pm_Exception\(\'Permission denied\'\);\s*\}\s*require_once __DIR__ \. \'\/..\/library\/autoload.php\';\s*\$this->view->pageTitle = \'Relical for Plesk\';\s*$/',
            $init[1]
        );

        preg_match_all('/public function (\w+)Action\(\)/', $source, $actions);
        self::assertSame(['index'], $actions[1], $class . ' has one page');
        self::assertSame(1, preg_match('/public function indexAction\(\)\s*\{(.*?)\n    \}/s', $source, $body));
        self::assertStringContainsString("Tabs::admin('" . $id . "', ", $body[1]);
        self::assertStringContainsString('DestinationsView::zoneLine(new DateTimeZone(date_default_timezone_get()), new DateTimeImmutable(\'now\'))', $body[1]);
        self::assertStringNotContainsString('RootScripts', $source, $class . ' runs no root script');
        self::assertStringNotContainsString('isPost', $source, $class . ' takes no post');
    }
}
