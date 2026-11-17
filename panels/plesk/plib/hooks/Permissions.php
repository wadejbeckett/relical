<?php

declare(strict_types=1);

/**
 * The permissions of the extension. They appear on the Permissions tab of
 * service plans, add-on plans and subscriptions.
 *
 * The three permissions of the customer screens are on by default, so a
 * covered subscription can restore and an archived one can use its email
 * archive unless an administrator switches them off; Plesk's roles for
 * additional users may then grant or withhold them (RestoreAccess and
 * ArchiveAccess check them for every viewer who is not an administrator,
 * and subscription-settings.php checks the settings permission again as
 * root).
 *
 * The switch Backup with Relical (BackupSwitch) is off by default on every
 * plan and add-on plan: a subscription that has it is taken by the jobs
 * set for subscriptions that have Relical switched on. It grants no screen.
 *
 * Plesk draws the ticks in the order of the returned array, so the switch
 * stands first; nothing reads the array by position.
 */

use Noiz\Relical\ArchiveAccess;
use Noiz\Relical\BackupSwitch;
use Noiz\Relical\RestoreAccess;

require_once __DIR__ . '/../library/autoload.php';

class Modules_Relical_Permissions extends pm_Hook_Permissions
{
    public function getPermissions()
    {
        return [
            BackupSwitch::PERMISSION => [
                'default' => false,
                'place' => self::PLACE_MAIN,
                'name' => 'Backup with Relical',
                'description' => 'This subscription is backed up by the Relical jobs set for subscriptions that have Relical switched on.',
            ],
            RestoreAccess::PERMISSION => [
                'default' => true,
                'place' => self::PLACE_MAIN,
                'name' => 'Restore from Relical backups',
                'description' => 'Restore mail, website files and databases from Relical backups, into new folders beside the live data.',
            ],
            ArchiveAccess::PERMISSION => [
                'default' => true,
                'place' => self::PLACE_MAIN,
                'name' => 'Email archive',
                'description' => 'See the email archive of the subscription\'s domains and restore archived mail into a new folder of a mailbox.',
            ],
            ArchiveAccess::SETTINGS_PERMISSION => [
                'default' => true,
                'place' => self::PLACE_MAIN,
                'name' => 'Email archive settings',
                'description' => 'Change the email archive settings your provider allows: how often mail is archived, whether old mail is removed from the mailboxes, and switching archiving off for a domain.',
            ],
        ];
    }
}
