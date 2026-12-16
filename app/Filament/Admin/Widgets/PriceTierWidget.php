<?php

namespace App\Filament\Admin\Widgets;

use App\Enums\Role;
use App\Filament\Concerns\ReadsAnalyticsPeriod;
use App\Models\EventPriceBand;
use App\Models\MembershipSetting;
use App\Services\Analytics\AttendanceAnalytics;
use App\Support\Cents;
use Filament\Widgets\StatsOverviewWidget;
use Filament\Widgets\StatsOverviewWidget\Stat;

/**
 * Visits sold at each named price tier in the Analytics page's period
 * (AttendanceAnalytics::priceTiers()), with the tier's average price.
 * Shown once any event has tiers.
 */
class PriceTierWidget extends StatsOverviewWidget
{
    use ReadsAnalyticsPeriod;

    // See TonightOverviewWidget's own comment on why this is set — same
    // Analytics-page visibility and testability reasoning.
    protected static bool $isLazy = false;

    protected function getHeading(): ?string
    {
        return __('Price tiers — :period', ['period' => $this->period()->label()]);
    }

    public static function canView(): bool
    {
        return (auth()->user()?->role->atLeast(Role::Manager) ?? false)
            && EventPriceBand::query()->exists();
    }

    protected function getStats(): array
    {
        $tiers = app(AttendanceAnalytics::class)->priceTiers($this->period());

        if ($tiers->isEmpty()) {
            return [Stat::make(__('Visits at a price tier'), 0)];
        }

        return $tiers
            ->map(fn (array $row) => Stat::make($row['name'], trans_choice(':count visit|:count visits', $row['visits']))
                ->description(__(':amount on average', ['amount' => MembershipSetting::formatMoney(Cents::toFloat($row['average_price_cents']))])))
            ->all();
    }
}
