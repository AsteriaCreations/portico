<?php

use App\Enums\AddOnKind;
use App\Enums\DeskCompAccess;
use App\Enums\DeskPermission;
use App\Enums\DeskUndoKind;
use App\Enums\EntryCoverageSource;
use App\Enums\MemberStatusField;
use App\Enums\Role;
use App\Filament\Admin\Resources\DeskUndos\Pages\ListDeskUndos;
use App\Filament\Admin\Widgets\ConductTrendChartWidget;
use App\Filament\Admin\Widgets\ConductWidget;
use App\Filament\Admin\Widgets\DeskApprovalsWidget;
use App\Filament\Admin\Widgets\DeskExceptionsWidget;
use App\Filament\Admin\Widgets\DeskUndoWidget;
use App\Filament\Admin\Widgets\StaffActivityWidget;
use App\Filament\Admin\Widgets\VarianceByCloserWidget;
use App\Models\AddOn;
use App\Models\Attendance;
use App\Models\AttendanceBehaviorNote;
use App\Models\BehaviorNoteRetraction;
use App\Models\CashExchange;
use App\Models\DeskUndo;
use App\Models\Member;
use App\Models\MembershipSetting;
use App\Models\MemberStatusChange;
use App\Models\PaymentCorrection;
use App\Models\PaymentMethodCorrection;
use App\Models\RegisterShift;
use App\Models\RoleTask;
use App\Models\RoleTaskCompletion;
use App\Models\ShiftAssignment;
use App\Models\ShiftSlot;
use App\Models\User;
use App\Models\VisitRemoval;
use App\Services\Analytics\StaffAnalytics;
use App\Support\AnalyticsPeriod;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;

uses(RefreshDatabase::class);

beforeEach(function () {
    // A Wednesday; this week is Mon 16 - Sun 22 Nov.
    $this->travelTo('2026-11-18 12:00:00');

    AddOn::create(['name' => AddOn::ENTRY_NAME, 'kind' => AddOnKind::Entry, 'subscribable' => true]);
    $this->actingAs(User::factory()->create(['active' => true, 'role' => Role::Manager]));
});

/**
 * Moves an append-only record back to $when, past the models' own guards.
 */
function backdate(Model $record, string $when): Model
{
    DB::table($record->getTable())->where('id', $record->id)->update(['created_at' => $when]);

    return $record;
}

function staffStats(string $widget, array $filters = []): array
{
    $instance = Livewire::test($widget, ['pageFilters' => $filters])->assertSuccessful()->instance();

    return collect((fn () => $this->getStats())->call($instance))
        ->keyBy(fn ($stat) => $stat->getLabel())
        ->all();
}

test('desk exceptions count each kind of after-the-fact change in the period, with its money', function () {
    VisitRemoval::factory()->create(['amount_paid' => 20]);
    VisitRemoval::factory()->create(['amount_paid' => 15, 'after_shift_closed' => true]);
    PaymentCorrection::factory()->create(['subscription_amount' => 60]);
    // A desk refund: no subscription, a negative net.
    PaymentCorrection::factory()->create(['subscription_id' => null, 'old_amount_paid' => 25, 'new_amount_paid' => 0, 'subscription_amount' => 0, 'net_amount' => -25]);
    CashExchange::factory()->create(['amount' => 40]);
    // Last month: outside the period.
    backdate(VisitRemoval::factory()->create(['amount_paid' => 999]), '2026-10-10 20:00:00');

    expect(app(StaffAnalytics::class)->deskExceptions(AnalyticsPeriod::forPreset('this_week')))->toBe([
        'removals' => 2,
        'removals_cents' => 3500,
        'removals_after_close' => 1,
        'corrections' => 1,
        'corrections_cents' => 6000,
        'refunds' => 1,
        'refunds_cents' => 2500,
        'method_corrections' => 0,
        'method_corrections_cents' => 0,
        'exchanges' => 1,
        'exchanges_cents' => 4000,
    ]);

    $stats = staffStats(DeskExceptionsWidget::class);

    expect($stats['Visits removed']->getDescription())->toBe('$35.00 refunded · 1 after the shift closed')
        ->and($stats['Visits removed']->getUrl())->toContain('/admin/visit-removals')
        ->and($stats['Refunds at the desk']->getValue())->toBe(1);
});

test('the refund and cash-exchange tiles stay away for a club that has never used them', function () {
    MembershipSetting::current()->update(['desk_refunds_enabled' => false, 'cash_exchanges_enabled' => false]);

    $stats = staffStats(DeskExceptionsWidget::class);

    expect($stats)->toHaveKeys(['Visits removed', 'Entries turned into subscriptions'])
        ->not->toHaveKey('Refunds at the desk')
        ->not->toHaveKey('Cash given for electronic payments');
});

test('register variance is grouped by who closed the shift, largest first', function () {
    $alex = User::factory()->create(['name' => 'Alex']);
    $sam = User::factory()->create(['name' => 'Sam']);

    // Alex: one $10 over, one exact.
    RegisterShift::factory()->create(['opening_count' => 100, 'closing_count' => 110, 'closed_at' => now(), 'closed_by' => $alex->id]);
    RegisterShift::factory()->create(['opening_count' => 50, 'closing_count' => 50, 'closed_at' => now(), 'closed_by' => $alex->id]);
    // Sam: $30 short.
    RegisterShift::factory()->create(['opening_count' => 100, 'closing_count' => 70, 'closed_at' => now(), 'closed_by' => $sam->id]);
    // Closed last month.
    RegisterShift::factory()->create(['opening_count' => 100, 'closing_count' => 0, 'closed_at' => '2026-10-10 23:00:00', 'closed_by' => $alex->id]);

    expect(app(StaffAnalytics::class)->varianceByCloser(AnalyticsPeriod::forPreset('this_week'))->all())->toBe([
        ['name' => 'Sam', 'shifts' => 1, 'off' => 1, 'variance_cents' => -3000],
        ['name' => 'Alex', 'shifts' => 2, 'off' => 1, 'variance_cents' => 1000],
    ]);

    $stats = staffStats(VarianceByCloserWidget::class);

    expect($stats['Sam']->getValue())->toBe('-$30.00')
        ->and($stats['Sam']->getColor())->toBe('danger')
        ->and($stats['Alex']->getDescription())->toBe('1 of 2 shifts off balance');

    MembershipSetting::current()->update(['register_shifts_enabled' => false]);
    expect(VarianceByCloserWidget::canView())->toBeFalse();
});

test('staff activity counts shifts that started in the period and ticks made in it', function () {
    MembershipSetting::current()->update(['staff_scheduling_enabled' => true]);

    $thisWeek = ShiftSlot::factory()->create(['starts_at' => '2026-11-17 20:00:00', 'ends_at' => '2026-11-18 00:00:00']);
    $lastMonth = ShiftSlot::factory()->create(['starts_at' => '2026-10-10 20:00:00', 'ends_at' => '2026-10-11 00:00:00']);
    [$ana, $ben] = User::factory()->count(2)->create();

    ShiftAssignment::create(['shift_slot_id' => $thisWeek->id, 'user_id' => $ana->id, 'assigned_by' => $ana->id, 'worked_at' => '2026-11-17 20:05:00']);
    ShiftAssignment::create(['shift_slot_id' => $thisWeek->id, 'user_id' => $ben->id, 'assigned_by' => $ana->id]);
    ShiftAssignment::create(['shift_slot_id' => $lastMonth->id, 'user_id' => $ben->id, 'assigned_by' => $ana->id, 'worked_at' => '2026-10-10 20:05:00']);

    $task = RoleTask::factory()->create();
    RoleTaskCompletion::create(['role_task_id' => $task->id, 'user_id' => $ana->id, 'shift_slot_id' => $thisWeek->id, 'on_shift' => true, 'completed_at' => '2026-11-17 21:00:00']);
    RoleTaskCompletion::create(['role_task_id' => $task->id, 'user_id' => $ben->id, 'week_start' => '2026-11-16', 'on_shift' => false, 'completed_at' => '2026-11-17 22:00:00']);

    expect(app(StaffAnalytics::class)->staffActivity(AnalyticsPeriod::forPreset('this_week')))->toBe([
        'scheduled' => 2,
        'worked' => 1,
        'people' => 1,
        'ticks' => 2,
        'off_shift_ticks' => 1,
    ]);

    $stats = staffStats(StaffActivityWidget::class);

    expect($stats['Shifts worked']->getValue())->toBe('1 of 2')
        ->and($stats['Shifts worked']->getDescription())->toBe('1 person worked a shift')
        ->and($stats['Tasks ticked']->getDescription())->toBe('1 ticked off shift');

    MembershipSetting::current()->update(['staff_scheduling_enabled' => false]);
    expect(StaffActivityWidget::canView())->toBeFalse();
});

test('conduct counts notes net of retractions, and bans and watchlist changes both ways', function () {
    MembershipSetting::current()->update(['behavior_notes_enabled' => true]);

    AttendanceBehaviorNote::factory()->count(3)->create();
    BehaviorNoteRetraction::factory()->create(['attendance_behavior_note_id' => AttendanceBehaviorNote::factory()->create()->id]);
    MemberStatusChange::factory()->count(2)->create(['status' => MemberStatusField::Banned, 'value' => true]);
    MemberStatusChange::factory()->create(['status' => MemberStatusField::Banned, 'value' => false]);
    MemberStatusChange::factory()->create(['status' => MemberStatusField::Watchlist, 'value' => true]);
    // A different flag: not conduct.
    MemberStatusChange::factory()->create(['status' => MemberStatusField::MissingPaperwork, 'value' => true]);
    // Last month.
    backdate(MemberStatusChange::factory()->create(['status' => MemberStatusField::Banned, 'value' => true]), '2026-10-10 20:00:00');

    expect(app(StaffAnalytics::class)->conduct(AnalyticsPeriod::forPreset('this_week')))->toBe([
        'notes' => 4,
        'retracted' => 1,
        'banned' => 2,
        'unbanned' => 1,
        'watchlisted' => 1,
        'unwatchlisted' => 0,
    ]);

    $stats = staffStats(ConductWidget::class);

    expect($stats['Behavior notes']->getValue())->toBe(3)
        ->and($stats['Behavior notes']->getDescription())->toBe('Not counting 1 retracted')
        ->and($stats['Banned']->getDescription())->toBe('1 ban lifted');

    $chart = (fn () => $this->getData())->call(Livewire::test(ConductTrendChartWidget::class)->instance());

    expect(array_column($chart['datasets'], 'label'))->toBe(['Behavior notes', 'Banned', 'Put on the watchlist'])
        ->and(end($chart['datasets'][0]['data']))->toBe(3)
        ->and(array_sum($chart['datasets'][1]['data']))->toBe(3);
});

test('the conduct widgets name nobody and quote nothing', function () {
    AttendanceBehaviorNote::factory()->create(['note' => 'Shouted at the door volunteer']);
    $ban = MemberStatusChange::factory()->create(['reason' => 'Repeated harassment']);

    Livewire::test(ConductWidget::class)
        ->assertDontSee('Shouted at the door volunteer')
        ->assertDontSee('Repeated harassment')
        ->assertDontSee($ban->member->username);
});

test('the Operations tab carries the staff and conduct widgets', function () {
    MembershipSetting::current()->update(['staff_scheduling_enabled' => true, 'register_shifts_enabled' => true]);

    $this->get('/admin/analytics?tab=operations')
        ->assertSuccessful()
        ->assertSee('Corrections at the desk — This week')
        ->assertSee('Register variance by who closed — This week')
        ->assertSee('Staff shifts and tasks — This week')
        ->assertSee('Conduct — This week')
        ->assertSee('Conduct trend');
});

/**
 * A Desk Undo row as DeskUndoService writes it.
 */
function deskUndo(DeskUndoKind $kind, float $amount, User $undoneBy, ?User $approvedBy = null): DeskUndo
{
    return DeskUndo::create([
        'member_id' => Member::factory()->create()->id,
        'kind' => $kind,
        'amount' => $amount,
        'snapshot' => [],
        'reason' => 'Rang up the wrong thing',
        'undone_by' => $undoneBy->id,
        'approved_by' => $approvedBy?->id,
    ]);
}

test('a desk refund undone on the Desk Undo screen no longer counts as a refund', function () {
    $refund = PaymentCorrection::factory()->create(['subscription_id' => null, 'old_amount_paid' => 25, 'new_amount_paid' => 0, 'subscription_amount' => 0, 'net_amount' => -25]);
    PaymentCorrection::factory()->create(['subscription_id' => null, 'old_amount_paid' => 0, 'new_amount_paid' => 25, 'subscription_amount' => 0, 'net_amount' => 25, 'reverses_payment_correction_id' => $refund->id]);

    $desk = app(StaffAnalytics::class)->deskExceptions(AnalyticsPeriod::forPreset('this_week'));

    expect($desk['refunds'])->toBe(0)->and($desk['refunds_cents'])->toBe(0);
});

test('desk undos are counted by kind with their money and how many needed a PIN', function () {
    $door = User::factory()->create(['role' => Role::Door]);
    $manager = User::factory()->create(['role' => Role::Manager]);

    deskUndo(DeskUndoKind::CheckIn, 20, $door, $manager);
    deskUndo(DeskUndoKind::CheckIn, 15, $manager);
    deskUndo(DeskUndoKind::Refund, 25, $door, $manager);
    deskUndo(DeskUndoKind::Departure, 0, $door);
    backdate(deskUndo(DeskUndoKind::Subscription, 60, $manager), '2026-10-10 20:00:00');

    $undos = app(StaffAnalytics::class)->deskUndos(AnalyticsPeriod::forPreset('this_week'));

    expect($undos['total'])->toBe(4)
        ->and($undos['approved'])->toBe(2)
        ->and($undos['kinds'])->toBe([
            'refund' => ['count' => 1, 'cents' => 2500],
            'check_in' => ['count' => 2, 'cents' => 3500],
            'subscription' => ['count' => 0, 'cents' => 0],
            'day_pass' => ['count' => 0, 'cents' => 0],
            'departure' => ['count' => 1, 'cents' => 0],
        ]);

    $stats = staffStats(DeskUndoWidget::class);

    expect($stats['Undos']->getValue())->toBe(4)
        ->and($stats['Undos']->getDescription())->toBe('2 approved with a Manager’s PIN')
        ->and($stats['Undos']->getUrl())->toContain('/admin/desk-undos')
        ->and($stats['Check-in']->getDescription())->toBe('$35.00 handed back')
        ->and($stats['Refund']->getDescription())->toBe('$25.00 of refunds taken back')
        ->and($stats['Departure']->getDescription())->toBe('Back on site');
});

test('desk PIN approvals are grouped by approver, with comps waived and showrunners marked', function () {
    $door = User::factory()->create(['role' => Role::Door]);
    $manager = User::factory()->create(['name' => 'Morgan', 'role' => Role::Manager]);
    $showrunner = User::factory()->create(['name' => 'Riley', 'role' => Role::Showrunner]);

    // Morgan: two comps (one waived $20, one already covered by a
    // subscription, so nothing waived) and one undo.
    Attendance::factory()->create(['comp_approved_by' => $manager->id, 'entry_covered_by' => EntryCoverageSource::EventComp, 'entry_coverage' => 20]);
    Attendance::factory()->create(['comp_approved_by' => $manager->id, 'entry_covered_by' => EntryCoverageSource::RegularSubscription, 'entry_coverage' => 20]);
    deskUndo(DeskUndoKind::CheckIn, 20, $door, $manager);
    // Riley: one comp at their own event.
    Attendance::factory()->create(['comp_approved_by' => $showrunner->id, 'entry_covered_by' => EntryCoverageSource::EventComp, 'entry_coverage' => 15]);
    // Not counted: a training example, and a comp from last month.
    Attendance::factory()->create(['comp_approved_by' => $manager->id, 'is_training_example' => true, 'entry_covered_by' => EntryCoverageSource::EventComp, 'entry_coverage' => 99]);
    backdate(Attendance::factory()->create(['comp_approved_by' => $showrunner->id, 'entry_covered_by' => EntryCoverageSource::EventComp, 'entry_coverage' => 99]), '2026-10-10 20:00:00');

    expect(app(StaffAnalytics::class)->deskApprovals(AnalyticsPeriod::forPreset('this_week'))->all())->toBe([
        ['name' => 'Morgan', 'as_showrunner' => false, 'comps' => 2, 'comp_cents' => 2000, 'undos' => 1],
        ['name' => 'Riley', 'as_showrunner' => true, 'comps' => 1, 'comp_cents' => 1500, 'undos' => 0],
    ]);

    $stats = staffStats(DeskApprovalsWidget::class);

    expect($stats['Morgan']->getValue())->toBe(3)
        ->and($stats['Morgan']->getDescription())->toBe('2 comps, $20.00 waived · 1 undo')
        ->and($stats['Riley (showrunner)']->getDescription())->toBe('1 comp, $15.00 waived');
});

test('the undo and approval widgets stay away for a club that has never used them', function () {
    expect(DeskUndoWidget::canView())->toBeFalse()
        ->and(DeskApprovalsWidget::canView())->toBeFalse();

    MembershipSetting::current()->update(['desk_undo_enabled' => true, 'desk_undo_access' => DeskPermission::WithApproval]);

    expect(DeskUndoWidget::canView())->toBeTrue()
        ->and(DeskApprovalsWidget::canView())->toBeTrue();
});

test('the undo and approval widgets still show past records once the features are off', function () {
    deskUndo(DeskUndoKind::Departure, 0, auth()->user(), auth()->user());

    expect(DeskUndoWidget::canView())->toBeTrue()
        ->and(DeskApprovalsWidget::canView())->toBeTrue();
});

test('the Desk undos list shows every member\'s undos to a Manager, filterable by PIN approval', function () {
    $door = User::factory()->create(['role' => Role::Door]);
    $approved = deskUndo(DeskUndoKind::CheckIn, 20, $door, auth()->user());
    $own = deskUndo(DeskUndoKind::Departure, 0, auth()->user());

    $this->get('/admin/desk-undos')->assertSuccessful();

    Livewire::test(ListDeskUndos::class)
        ->assertCanSeeTableRecords([$approved, $own])
        ->filterTable('approved', true)
        ->assertCanSeeTableRecords([$approved])
        ->assertCanNotSeeTableRecords([$own]);
});

test('the Desk undos list hides payment method and what was kept until asked for, so it fits', function () {
    deskUndo(DeskUndoKind::CheckIn, 20, auth()->user());

    Livewire::test(ListDeskUndos::class)
        ->assertCanRenderTableColumn('reason')
        ->assertCanRenderTableColumn('approvedBy.name')
        ->assertCanNotRenderTableColumn('payment_method')
        ->assertCanNotRenderTableColumn('kept');
});

test('the Desk undos list is Manager+ only', function () {
    $this->actingAs(User::factory()->create(['active' => true, 'role' => Role::Door]))
        ->get('/admin/desk-undos')
        ->assertForbidden();
});

test('the Operations tab carries the undo and approval widgets once in use', function () {
    MembershipSetting::current()->update(['desk_undo_enabled' => true, 'desk_comp_access' => DeskCompAccess::AnyReasonWithApproval]);

    $this->get('/admin/analytics?tab=operations')
        ->assertSuccessful()
        ->assertSee('Undone at the desk — This week')
        ->assertSee('Approved with a desk PIN — This week');
});

test('a payment method fixed at the desk counts once one has been, with the money moved', function () {
    expect(staffStats(DeskExceptionsWidget::class))->not->toHaveKey('Payment methods corrected');

    PaymentMethodCorrection::factory()->create(['amount' => 20]);
    backdate(PaymentMethodCorrection::factory()->create(['amount' => 99]), '2026-10-10 20:00:00');

    $desk = app(StaffAnalytics::class)->deskExceptions(AnalyticsPeriod::forPreset('this_week'));

    expect($desk['method_corrections'])->toBe(1)
        ->and($desk['method_corrections_cents'])->toBe(2000)
        ->and(staffStats(DeskExceptionsWidget::class)['Payment methods corrected']->getDescription())->toBe('$20.00 moved between methods');
});
