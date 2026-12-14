<?php

namespace App\Filament\Admin\Clusters\ClubSetup;

use App\Filament\Concerns\TranslatesPageLabels;
use BackedEnum;
use Filament\Clusters\Cluster;
use Filament\Support\Icons\Heroicon;
use UnitEnum;

/**
 * One left-rail entry for the catalogs a club sets up once and rarely
 * touches (plans, payment methods, add-ons, categories, event types...),
 * which otherwise filled two navigation groups of their own. Each catalog
 * joins through App\Filament\Concerns\InClubSetup and keeps its own policy:
 * the entry shows only while the user can open at least one of them, and
 * opening it goes to the first one they can.
 */
class ClubSetupCluster extends Cluster
{
    use TranslatesPageLabels;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedSquares2x2;

    protected static ?string $navigationLabel = 'Club setup';

    protected static ?string $title = 'Club setup';

    protected static ?string $slug = 'club-setup';

    protected static string|UnitEnum|null $navigationGroup = 'System';

    protected static ?int $navigationSort = 0;

    public static function getClusterBreadcrumb(): ?string
    {
        return __('Club setup');
    }
}
