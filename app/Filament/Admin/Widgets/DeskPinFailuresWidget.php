<?php

namespace App\Filament\Admin\Widgets;

use App\Enums\Role;
use App\Filament\Concerns\ReadsAnalyticsPeriod;
use App\Models\DeskPinFailure;
use App\Services\Analytics\StaffAnalytics;
use Filament\Widgets\StatsOverviewWidget;
use Filament\Widgets\StatsOverviewWidget\Stat;

/**
 * Wrong desk PINs in the Analytics page's period, one tile per approver
 * whose PIN was tried (StaffAnalytics::deskPinFailures()), so someone
 * guessing at a Manager's PIN shows up. Shown wherever the approvals
 * widget is, or once a wrong PIN has been recorded.
 */
class DeskPinFailuresWidget extends StatsOverviewWidget
{
    use ReadsAnalyticsPeriod;

    // See TonightOverviewWidget's own comment on why this is set — same
    // Analytics-page visibility and testability reasoning.
    protected static bool $isLazy = false;

    protected function getHeading(): ?string
    {
        return __('Wrong desk PINs — :period', ['period' => $this->period()->label()]);
    }

    public static function canView(): bool
    {
        return DeskApprovalsWidget::canView()
            || ((auth()->user()?->role->atLeast(Role::Manager) ?? false) && DeskPinFailure::query()->exists());
    }

    protected function getStats(): array
    {
        $approvers = app(StaffAnalytics::class)->deskPinFailures($this->period());

        if ($approvers->isEmpty()) {
            return [Stat::make(__('Wrong PINs'), 0)];
        }

        return $approvers
            ->map(fn (array $approver) => Stat::make($approver['name'], $approver['wrong'])
                // Said in words too, not by color alone.
                ->description(implode(' · ', array_filter([
                    trans_choice(':count wrong PIN|:count wrong PINs', $approver['wrong']),
                    $approver['lockouts'] > 0 ? trans_choice('locked out :count time|locked out :count times', $approver['lockouts']) : null,
                    $approver['while_locked'] > 0 ? trans_choice(':count try while locked|:count tries while locked', $approver['while_locked']) : null,
                    trans_choice('from :count desk login|from :count desk logins', $approver['logins']),
                ])))
                ->color($approver['lockouts'] > 0 ? 'danger' : 'warning'))
            ->all();
    }
}
