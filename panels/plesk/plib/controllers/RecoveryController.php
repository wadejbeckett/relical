<?php

declare(strict_types=1);

use Noiz\Relical\DestinationsView;
use Noiz\Relical\Tabs;

/**
 * The Recovery tab (SCREENS-3.md section 2): recovery is set up in a later
 * slice, so the page shows the tab row, the zone line and the one line
 * "Not available yet in this version." (NotAvailable::TAB_LINE).
 *
 * Administrators only, as IndexController: init() refuses everybody else
 * before anything else. The page only reads the server's time zone; it
 * runs no root script and takes no post.
 */
class RecoveryController extends pm_Controller_Action
{
    public function init()
    {
        parent::init();

        if (!pm_Session::getClient()->isAdmin()) {
            throw new pm_Exception('Permission denied');
        }

        require_once __DIR__ . '/../library/autoload.php';

        $this->view->pageTitle = 'Relical for Plesk';
    }

    /** The tab row with Recovery marked, the zone line and the one line. */
    public function indexAction()
    {
        $this->view->tabs = Tabs::admin('recovery', static fn (string $controller, string $action): string => pm_Context::getActionUrl($controller, $action));
        $this->view->zone = DestinationsView::zoneLine(new DateTimeZone(date_default_timezone_get()), new DateTimeImmutable('now'));
    }
}
