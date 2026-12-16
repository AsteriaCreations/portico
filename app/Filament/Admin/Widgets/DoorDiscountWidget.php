<?php

namespace App\Filament\Admin\Widgets;

use App\Enums\Role;
use App\Filament\Concerns\ReadsAnalyticsPeriod;
use App\Models\AttendanceDiscount;
use App\Models\DoorDiscount;
use App\Models\MembershipSetting;
use App\Services\Analytics\AttendanceAnalytics;
use App\Support\Cents;
use Filament\Widgets\StatsOverviewWidget;
use Filament\Widgets\StatsOverviewWidget\Stat;

/**
 * Door discounts given in the Analytics page's period, one tile per
 * discount (AttendanceAnalytics::doorDiscounts()), so what a "Food
 * donation" costs at the door sits next to Comp cost. Door discounts have
 * no flag (an empty list hides the desk field), so this shows once the
 * club has set one up, or has given one.
 */
class DoorDiscountWidget extends StatsOverviewWidget
{
    use ReadsAnalyticsPeriod;

    // See TonightOverviewWidget's own comment on why this is set — same
    // Analytics-page visibility and testability reasoning.
    protected static bool $isLazy = false;

    protected function getHeading(): ?string
    {
        return __('Door discounts — :period', ['period' => $this->period()->label()]);
    }

    public static function canView(): bool
    {
        return (auth()->user()?->role->atLeast(Role::Manager) ?? false)
            && (DoorDiscount::query()->exists() || AttendanceDiscount::query()->exists());
    }

    protected function getStats(): array
    {
        $discounts = app(AttendanceAnalytics::class)->doorDiscounts($this->period());

        if ($discounts->isEmpty()) {
            return [Stat::make(__('Discounts given'), 0)];
        }

        return $discounts
            ->map(fn (array $row) => Stat::make($row['name'], __(':count given', ['count' => $row['given']]))
                ->description(__(':amount off entry', ['amount' => MembershipSetting::formatMoney(Cents::toFloat($row['off_cents']))])))
            ->all();
    }
}
