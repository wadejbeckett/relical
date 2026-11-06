<?php

declare(strict_types=1);

/**
 * One plan item whose label names the package version. plesk-facts.sh
 * builds a second package from this one with every "1.0.0" replaced by
 * "1.0.1", installs it over the first and reads the label Plesk then
 * shows, so the label change on upgrade is observed, not assumed.
 */
class Modules_Relicalfacts_PlanItems extends pm_Hook_PlanItems
{
    public function getPlanItems()
    {
        return [
            'facts-item' => 'Relical facts item, package 1.0.0',
        ];
    }

    public function isExclusive()
    {
        return false;
    }
}
