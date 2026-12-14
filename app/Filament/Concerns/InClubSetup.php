<?php

namespace App\Filament\Concerns;

use App\Filament\Admin\Clusters\ClubSetup\ClubSetupCluster;
use UnitEnum;

/**
 * Puts a setup catalog Resource inside the Club setup cluster
 * (ClubSetupCluster) instead of the left rail. Its `$navigationGroup`
 * ("Desk & Money" or "Members & Events") then only groups the cluster's own
 * side menu, which, unlike the rail's groups (AdminPanelProvider), takes the
 * group's name as its label as-is, so it is translated here.
 */
trait InClubSetup
{
    public static function getCluster(): ?string
    {
        return ClubSetupCluster::class;
    }

    public static function getNavigationGroup(): string|UnitEnum|null
    {
        $group = parent::getNavigationGroup();

        return is_string($group) ? __($group) : $group;
    }
}
