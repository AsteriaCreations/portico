<?php

namespace App\Filament\Admin\Widgets;

use App\Enums\DeskCompAccess;
use App\Enums\DeskPermission;
use App\Enums\Role;
use App\Filament\Concerns\ReadsAnalyticsPeriod;
use App\Models\Attendance;
use App\Models\DeskUndo;
use App\Models\MembershipSetting;
use App\Services\Analytics\StaffAnalytics;
use App\Support\Cents;
use Filament\Widgets\StatsOverviewWidget;
use Filament\Widgets\StatsOverviewWidget\Stat;

/**
 * Who typed in their desk PIN to approve a comp or a Desk Undo in the
 * Analytics page's period, one tile each (StaffAnalytics::deskApprovals()).
 * Shown once the club needs a PIN for either, lets showrunners approve
 * comps, or has records of an approval.
 */
class DeskApprovalsWidget extends StatsOverviewWidget
{
    use ReadsAnalyticsPeriod;

    // See TonightOverviewWidget's own comment on why this is set — same
    // Analytics-page visibility and testability reasoning.
    protected static bool $isLazy = false;

    protected function getHeading(): ?string
    {
        return __('Approved with a desk PIN — :period', ['period' => $this->period()->label()]);
    }

    public static function canView(): bool
    {
        if (! (auth()->user()?->role->atLeast(Role::Manager) ?? false)) {
            return false;
        }

        $settings = MembershipSetting::current();

        return $settings->desk_comp_access === DeskCompAccess::AnyReasonWithApproval
            || $settings->desk_undo_access === DeskPermission::WithApproval
            || $settings->showrunner_comp_approval_enabled
            || Attendance::query()->whereNotNull('comp_approved_by')->exists()
            || DeskUndo::query()->whereNotNull('approved_by')->exists();
    }

    protected function getStats(): array
    {
        $approvers = app(StaffAnalytics::class)->deskApprovals($this->period());

        if ($approvers->isEmpty()) {
            return [Stat::make(__('Approvals'), 0)];
        }

        return $approvers
            ->map(fn (array $approver) => Stat::make(
                $approver['as_showrunner'] ? __(':name (showrunner)', ['name' => $approver['name']]) : $approver['name'],
                $approver['comps'] + $approver['undos'],
            )
                ->description(implode(' · ', array_filter([
                    $approver['comps'] > 0 ? trans_choice(':count comp, :amount waived|:count comps, :amount waived', $approver['comps'], [
                        'amount' => MembershipSetting::formatMoney(Cents::toFloat($approver['comp_cents'])),
                    ]) : null,
                    $approver['undos'] > 0 ? trans_choice(':count undo|:count undos', $approver['undos']) : null,
                ]))))
            ->all();
    }
}
