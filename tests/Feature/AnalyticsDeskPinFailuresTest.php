<?php

use App\Enums\DeskApprovalPurpose;
use App\Enums\DeskPermission;
use App\Enums\DeskPinFailureOutcome;
use App\Enums\Role;
use App\Exceptions\CheckInRefused;
use App\Filament\Admin\Widgets\DeskPinFailuresWidget;
use App\Models\DeskPinFailure;
use App\Models\MembershipSetting;
use App\Models\User;
use App\Services\Analytics\StaffAnalytics;
use App\Services\DeskApprovalService;
use App\Support\AnalyticsPeriod;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Livewire\Livewire;

uses(RefreshDatabase::class);

beforeEach(function () {
    // A Wednesday; this week is Mon 16 - Sun 22 Nov.
    $this->travelTo('2026-11-18 12:00:00');
    $this->manager = User::factory()->create(['active' => true, 'role' => Role::Manager, 'name' => 'Morgan']);
    $this->manager->forceFill(['desk_pin' => '4321'])->save();
    $this->door = User::factory()->create(['active' => true, 'role' => Role::Door]);
    $this->actingAs(User::factory()->create(['active' => true, 'role' => Role::Manager]));
});

afterEach(fn () => RateLimiter::clear('desk-pin:'.$this->manager->id));

function pinFailure(User $approver, DeskPinFailureOutcome $outcome, ?User $by = null): DeskPinFailure
{
    return DeskPinFailure::create([
        'approver_id' => $approver->id,
        'attempted_by' => $by?->id,
        'purpose' => DeskApprovalPurpose::Comp,
        'outcome' => $outcome,
    ]);
}

function pinFailureStats(): array
{
    $instance = Livewire::test(DeskPinFailuresWidget::class, ['pageFilters' => []])->assertSuccessful()->instance();

    return collect((fn () => $this->getStats())->call($instance))
        ->keyBy(fn ($stat) => $stat->getLabel())
        ->all();
}

test('a wrong PIN for a Desk Undo is recorded with who tried it; a right one records nothing', function () {
    expect(fn () => app(DeskApprovalService::class)->approve($this->manager->id, '0000', attemptedBy: $this->door))
        ->toThrow(CheckInRefused::class);

    app(DeskApprovalService::class)->approve($this->manager->id, '4321', attemptedBy: $this->door);

    $failure = DeskPinFailure::sole();

    expect($failure->purpose)->toBe(DeskApprovalPurpose::DeskUndo)
        ->and($failure->outcome)->toBe(DeskPinFailureOutcome::WrongPin)
        ->and($failure->approver->is($this->manager))->toBeTrue()
        ->and($failure->attemptedBy->is($this->door))->toBeTrue()
        ->and($failure->event_id)->toBeNull();
});

test('picking no approver, or one who can\'t approve, records nothing', function () {
    expect(fn () => app(DeskApprovalService::class)->approve(null, '0000'))->toThrow(CheckInRefused::class)
        ->and(fn () => app(DeskApprovalService::class)->approve($this->door->id, '0000'))->toThrow(CheckInRefused::class);

    expect(DeskPinFailure::count())->toBe(0);
});

test('wrong PINs are counted by approver, with lockouts and how many desk logins tried', function () {
    $sam = User::factory()->create(['name' => 'Sam', 'role' => Role::Manager]);
    $otherDoor = User::factory()->create(['role' => Role::Door]);

    foreach (range(1, 4) as $try) {
        pinFailure($this->manager, DeskPinFailureOutcome::WrongPin, $this->door);
    }
    pinFailure($this->manager, DeskPinFailureOutcome::Lockout, $this->door);
    pinFailure($this->manager, DeskPinFailureOutcome::WhileLocked, $otherDoor);
    pinFailure($sam, DeskPinFailureOutcome::WrongPin, $otherDoor);
    // Last month: outside the period.
    $old = pinFailure($sam, DeskPinFailureOutcome::WrongPin);
    DB::table('desk_pin_failures')->where('id', $old->id)->update(['created_at' => '2026-10-10 20:00:00']);

    expect(app(StaffAnalytics::class)->deskPinFailures(AnalyticsPeriod::forPreset('this_week'))->all())->toBe([
        ['name' => 'Morgan', 'wrong' => 5, 'lockouts' => 1, 'while_locked' => 1, 'logins' => 2],
        ['name' => 'Sam', 'wrong' => 1, 'lockouts' => 0, 'while_locked' => 0, 'logins' => 1],
    ]);

    $stats = pinFailureStats();

    expect($stats['Morgan']->getValue())->toBe(5)
        ->and($stats['Morgan']->getDescription())->toBe('5 wrong PINs · locked out 1 time · 1 try while locked · from 2 desk logins')
        ->and($stats['Morgan']->getColor())->toBe('danger')
        ->and($stats['Sam']->getColor())->toBe('warning');
});

test('the wrong-PIN widget shows wherever PIN approval is in use, or once one is recorded', function () {
    expect(DeskPinFailuresWidget::canView())->toBeFalse();

    MembershipSetting::current()->update(['desk_undo_access' => DeskPermission::WithApproval]);
    expect(DeskPinFailuresWidget::canView())->toBeTrue()
        ->and(array_keys(pinFailureStats()))->toBe(['Wrong PINs']);

    MembershipSetting::current()->update(['desk_undo_access' => DeskPermission::NotAllowed]);
    pinFailure($this->manager, DeskPinFailureOutcome::WrongPin);
    expect(DeskPinFailuresWidget::canView())->toBeTrue();

    $this->actingAs($this->door);
    expect(DeskPinFailuresWidget::canView())->toBeFalse();
});

test('the Operations tab carries the wrong-PIN widget once in use', function () {
    pinFailure($this->manager, DeskPinFailureOutcome::WrongPin);

    $this->get('/admin/analytics?tab=operations')
        ->assertSuccessful()
        ->assertSee('Wrong desk PINs — This week');
});
