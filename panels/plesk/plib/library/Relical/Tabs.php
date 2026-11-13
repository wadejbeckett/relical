<?php

declare(strict_types=1);

namespace Noiz\Relical;

use InvalidArgumentException;

/**
 * The administrator's tab bar (CONTENT section 0, A38): shown only on the
 * tab pages, with the current one marked; inner pages (a destination, Add
 * destination) show none. The SDK draws it: the controller hands these to
 * the view, which echoes `$this->renderTabs($this->tabs)`
 * (pm_View_Helper_RenderTabs: `id`, `title`, `active`, `controller`,
 * `action`, `link`).
 *
 * Six tabs from the start (SCREENS-3.md 1a; MODEL 7): Overview,
 * Destinations, Jobs, Recovery, Settings and Log, in that order, because a
 * destination comes before the job that uses it (the owner, 12 November
 * 2026). Recovery, Settings and Log open pages of their own
 * (recovery/index, settings/index, log/index) that say "Not available yet
 * in this version." until their slices build them; the 0.3.0 pages
 * index/settings and index/log stay as built and no tab points at them.
 */
final class Tabs
{
    /** Each tab: its id, its title, and the controller and action of its page. */
    public const ADMIN = [
        'overview' => ['title' => 'Overview', 'controller' => 'index', 'action' => 'index'],
        'destinations' => ['title' => 'Destinations', 'controller' => 'index', 'action' => 'destinations'],
        'jobs' => ['title' => 'Jobs', 'controller' => 'jobs', 'action' => 'index'],
        'recovery' => ['title' => 'Recovery', 'controller' => 'recovery', 'action' => 'index'],
        'settings' => ['title' => 'Settings', 'controller' => 'settings', 'action' => 'index'],
        'log' => ['title' => 'Log', 'controller' => 'log', 'action' => 'index'],
    ];

    /**
     * The tabs with $current marked active.
     *
     * @param callable(string, string): string $url the page of a controller and action (pm_Context::getActionUrl)
     * @return list<array{id: string, title: string, active: bool, controller: string, action: string, link: string}>
     */
    public static function admin(string $current, callable $url): array
    {
        if (!array_key_exists($current, self::ADMIN)) {
            throw new InvalidArgumentException(sprintf('"%s" is not a tab', $current));
        }
        $tabs = [];
        foreach (self::ADMIN as $id => $tab) {
            $tabs[] = [
                'id' => 'relical-tab-' . $id,
                'title' => $tab['title'],
                'active' => $id === $current,
                'controller' => $tab['controller'],
                'action' => $tab['action'],
                'link' => $url($tab['controller'], $tab['action']),
            ];
        }

        return $tabs;
    }
}
