<?php

declare(strict_types=1);

namespace Noiz\Relical;

/**
 * The switch Backup with Relical: a Plesk permission, off by default, on
 * the Permissions tab of every service plan, add-on plan and subscription
 * (declared by Modules_Relical_Permissions, plib/hooks/Permissions.php).
 *
 * A subscription has the switch on when its service plan or any of its
 * add-on plans grants it; a subscription whose permissions were customised
 * keeps its own value until it is unlocked and synced. A billing system
 * switches it on by attaching an add-on plan that grants it. The switch
 * alone backs up nothing: the jobs that take subscriptions with Relical
 * switched on read it.
 *
 * Both names are final. Billing systems and Plesk's own plans store them,
 * so neither ever changes after the first release a real server gets
 * (working model, rule 12).
 */
final class BackupSwitch
{
    /** The permission's key, as the extension registers it. */
    public const PERMISSION = 'relical_backup';

    /** Plesk's name for it on its command line and in its plans: ext_permission_<extension id>_<key>. */
    public const PLESK_NAME = 'ext_permission_relical_relical_backup';

    private function __construct()
    {
    }
}
