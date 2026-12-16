<?php

namespace App\Filament\Admin\Widgets;

use App\Enums\DeskUndoKind;
use App\Enums\Role;
use App\Filament\Admin\Resources\DeskUndos\DeskUndoResource;
use App\Filament\Concerns\ReadsAnalyticsPeriod;
use App\Models\DeskUndo;
use App\Models\MembershipSetting;
use App\Services\Analytics\StaffAnalytics;
use App\Support\Cents;
use Filament\Widgets\StatsOverviewWidget;
use Filament\Widgets\StatsOverviewWidget\Stat;

/**
 * What the Desk Undo screen undid in the Analytics page's period
 * (StaffAnalytics::deskUndos()): a total with how many needed a Manager's
 * desk PIN, then one tile per kind. Shown once the club uses Desk Undo, or
 * has records of it.
 */
class DeskUndoWidget extends StatsOverviewWidget
{
    use ReadsAnalyticsPeriod;

    // See TonightOverviewWidget's own comment on why this is set — same
    // Analytics-page visibility and testability reasoning.
    protected static bool $isLazy = false;

    protected function getHeading(): ?string
    {
        return __('Undone at the desk — :period', ['period' => $this->period()->label()]);
    }

    public static function canView(): bool
    {
        return (auth()->user()?->role->atLeast(Role::Manager) ?? false)
            && (MembershipSetting::current()->desk_undo_enabled || DeskUndo::query()->exists());
    }

    protected function getStats(): array
    {
        $undos = app(StaffAnalytics::class)->deskUndos($this->period());
        $money = fn (int $cents): string => MembershipSetting::formatMoney(Cents::toFloat($cents));

        $stats = [
            Stat::make(__('Undos'), $undos['total'])
                ->description(__(':count approved with a Manager’s PIN', ['count' => $undos['approved']]))
                ->url(DeskUndoResource::getUrl('index')),
        ];

        foreach (DeskUndoKind::cases() as $kind) {
            ['count' => $count, 'cents' => $cents] = $undos['kinds'][$kind->value];

            $stats[] = Stat::make($kind->getLabel(), $count)
                ->description(match ($kind) {
                    DeskUndoKind::Refund => __(':amount of refunds taken back', ['amount' => $money($cents)]),
                    DeskUndoKind::Departure => __('Back on site'),
                    default => __(':amount handed back', ['amount' => $money($cents)]),
                });
        }

        return $stats;
    }
}
