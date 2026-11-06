<?php

declare(strict_types=1);

/**
 * The buttons on a subscription's domain card:
 *
 * - "Backups" links to the customer restore screens (RestoreController)
 *   and is shown only when the subscription is covered by Relical and the
 *   viewer may manage it (RestoreAccess);
 * - "Email archive" links to the customer email archive screens
 *   (ArchiveController) and is shown only when the viewer holds the
 *   archive permission for the subscription (ArchiveAccess) and a domain
 *   of the subscription has an archive that is active or frozen
 *   (ArchiveFlow::buttonVisible, from archive-read.php `domains`: the
 *   core's usage document, cached, no inventory).
 *
 * The controllers repeat the access checks; hiding a button is not the
 * security boundary.
 */

use Noiz\Relical\ArchiveFlow;
use Noiz\Relical\PleskDomains;
use Noiz\Relical\RootScripts;

require_once __DIR__ . '/../library/autoload.php';

class Modules_Relical_CustomButtons extends pm_Hook_CustomButtons
{
    /** How long the button waits for the archived domains before it stays hidden. */
    private const ARCHIVE_TIMEOUT = 20.0;

    public function getButtons()
    {
        return [
            [
                'place' => self::PLACE_DOMAIN,
                'title' => 'Backups',
                'description' => 'Restore mail, website files or databases from Relical backups.',
                'icon' => pm_Context::getBaseUrl() . 'images/backups.png',
                'link' => pm_Context::getActionUrl('restore', 'index'),
                'contextParams' => true,
                'visibility' => [$this, 'isVisible'],
            ],
            [
                'place' => self::PLACE_DOMAIN,
                'title' => 'Email archive',
                'description' => 'See the email archive and restore archived mail.',
                'icon' => pm_Context::getBaseUrl() . 'images/backups.png',
                'link' => pm_Context::getActionUrl('archive', 'index'),
                'contextParams' => true,
                'visibility' => [$this, 'isArchiveVisible'],
            ],
        ];
    }

    /**
     * @param array<string, mixed> $params the context Plesk passes: dom_id
     *        (the subscription), site_id (the site) and alias_id (an alias)
     */
    public function isVisible($params): bool
    {
        try {
            if (!is_array($params)) {
                return false;
            }
            $access = PleskDomains::access($params);

            return $access->allowed() && $access->covered();
        } catch (Throwable $e) {
            // An unknown scope or a missing domain hides the button.
            return false;
        }
    }

    /** @param array<string, mixed> $params as isVisible() */
    public function isArchiveVisible($params): bool
    {
        try {
            if (!is_array($params)) {
                return false;
            }
            $access = PleskDomains::archiveAccess($params);
            if (!$access->allowed()) {
                return false;
            }
            $result = RootScripts::run('archive-read.php', ['domains', (string) $access->subscriptionId(), (string) $access->subscription()], self::ARCHIVE_TIMEOUT);
            if ($result['code'] !== 0) {
                return false;
            }

            return ArchiveFlow::buttonVisible($access, ArchiveFlow::domains($result['data'], (string) $access->subscriptionId(), (string) $access->subscription()));
        } catch (Throwable $e) {
            // A missing domain or an answer that cannot be read hides the button.
            return false;
        }
    }
}
