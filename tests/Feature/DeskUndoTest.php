<?php

use App\Enums\AddOnCoverageSource;
use App\Enums\AddOnKind;
use App\Enums\DeskUndoKind;
use App\Enums\EntryCoverageSource;
use App\Enums\Role;
use App\Filament\Admin\Pages\CheckIn;
use App\Filament\Admin\Pages\UndoAtDesk;
use App\Models\AddOn;
use App\Models\AddOnDayPass;
use App\Models\Attendance;
use App\Models\AttendanceAddOn;
use App\Models\Category;
use App\Models\DeskUndo;
use App\Models\Event;
use App\Models\Member;
use App\Models\MembershipSetting;
use App\Models\PaymentCorrection;
use App\Models\PaymentMethod;
use App\Models\Plan;
use App\Models\RegisterShift;
use App\Models\Subscription;
use App\Models\User;
use App\Services\Analytics\StaffAnalytics;
use App\Services\CapacityService;
use App\Services\DeskRefundService;
use App\Services\DeskUndoService;
use App\Services\RegisterShiftService;
use App\Services\SubscriptionBundleService;
use App\Support\AnalyticsPeriod;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;
use Livewire\Livewire;
use Symfony\Component\HttpKernel\Exception\HttpException;

uses(RefreshDatabase::class);

beforeEach(function () {
    AddOn::create(['name' => AddOn::ENTRY_NAME, 'kind' => AddOnKind::Entry, 'subscribable' => true]);
    PaymentMethod::query()->updateOrCreate(['code' => 'cash'], ['label' => 'Cash', 'requires_register_shift' => true, 'active' => true]);
    MembershipSetting::current()->update(['desk_refunds_enabled' => true, 'desk_undo_enabled' => true]);

    $this->door = User::factory()->create(['role' => Role::Door, 'active' => true]);
    $this->manager = User::factory()->create(['role' => Role::Manager, 'active' => true]);
    $this->owner = User::factory()->create(['role' => Role::Owner, 'active' => true]);
    $this->actingAs($this->door);

    $this->shift = RegisterShift::factory()->create();
    $this->event = Event::factory()->create([
        'event_date' => today()->toDateString(),
        'starts_at' => today()->setTime(0, 0),
        'ends_at' => today()->setTime(23, 59),
        'entry_fee' => 40,
    ]);
    $this->category = Category::factory()->create(['name' => 'Irregular', 'is_comped' => false]);
    $this->member = Member::factory()->create(['category_id' => $this->category->id]);
});

/**
 * A $40 cash entry on tonight's event, checked in by Door a few minutes ago.
 */
function undoVisit(object $test, ?Member $member = null, array $overrides = []): Attendance
{
    return Attendance::create([
        'member_id' => ($member ?? $test->member)->id,
        'event_id' => $test->event->id,
        'checked_in_by' => $test->door->id,
        'checked_in_at' => now()->subMinutes(10),
        'entry_fee' => 40,
        'entry_coverage' => 0,
        'entry_covered_by' => EntryCoverageSource::None,
        'voucher_coverage' => 0,
        'amount_paid' => 40,
        'payment_method' => 'cash',
        'register_shift_id' => $test->shift->id,
        ...$overrides,
    ]);
}

function refundedVisit(object $test): Attendance
{
    $visit = undoVisit($test);
    app(DeskRefundService::class)->refund($visit, $test->door, 'Changed their mind');

    return $visit->fresh();
}

test('undoing a desk refund puts them back in, paid, and leaves a trail', function () {
    $visit = refundedVisit($this);
    $cashRefunded = app(RegisterShiftService::class)->cashReceivedCents($this->shift);

    $undos = app(DeskUndoService::class)->undo($this->member, ['refund:'.$visit->id], $this->door, 'Came back in');

    $visit->refresh();
    $reversal = PaymentCorrection::whereNotNull('reverses_payment_correction_id')->sole();

    expect((float) $visit->amount_paid)->toBe(40.0)
        ->and($visit->departed_at)->toBeNull()
        ->and($visit->isDeskRefunded())->toBeFalse()
        ->and(Attendance::query()->notDeskRefunded()->whereKey($visit->id)->exists())->toBeTrue()
        ->and((float) $reversal->net_amount)->toBe(40.0)
        ->and($reversal->reverses->new_amount_paid)->toBe('0.00')
        ->and($visit->behaviorNotes()->sole()->isRetracted())->toBeTrue()
        ->and($visit->activeBehaviorNotes()->count())->toBe(0)
        ->and(app(RegisterShiftService::class)->cashReceivedCents($this->shift))->toBe($cashRefunded + 4000)
        ->and(app(CapacityService::class)->occupancy(today()))->toBe(1)
        ->and($undos->sole()->kind)->toBe(DeskUndoKind::Refund)
        ->and((float) $undos->sole()->amount)->toBe(40.0)
        ->and($undos->sole()->snapshot['id'])->toBe($reversal->reverses_payment_correction_id)
        // One for the refund, one for the undo.
        ->and($this->owner->notifications()->count())->toBe(2);
});

test('an undone refund is no longer counted as a refund in staff analytics', function () {
    $visit = refundedVisit($this);
    app(DeskUndoService::class)->undo($this->member, ['refund:'.$visit->id], $this->door, 'Came back in');

    $desk = app(StaffAnalytics::class)->deskExceptions(AnalyticsPeriod::forPreset('this_week'));

    expect($desk['refunds'])->toBe(0)
        ->and($desk['refunds_cents'])->toBe(0);
});

test('a departure recorded by mistake can be undone', function () {
    $visit = undoVisit($this, overrides: ['departed_at' => now()->subMinutes(2)]);

    $undos = app(DeskUndoService::class)->undo($this->member, ['departure:'.$visit->id], $this->door, 'Wrong person');

    expect($visit->fresh()->departed_at)->toBeNull()
        ->and($undos->sole()->kind)->toBe(DeskUndoKind::Departure)
        ->and($undos->sole()->snapshot['attendance_id'])->toBe($visit->id);
});

test('a refunded visit offers the refund, not its departure', function () {
    refundedVisit($this);

    $kinds = app(DeskUndoService::class)->activitiesFor($this->member, $this->door)->map(fn ($activity) => $activity->kind)->all();

    expect($kinds)->toBe([DeskUndoKind::Refund]);
});

test('the last member is the newest desk write by this staffer', function () {
    $other = Member::factory()->create(['category_id' => $this->category->id]);
    undoVisit($this, overrides: ['checked_in_at' => now()->subMinutes(20)]);
    undoVisit($this, $other, ['checked_in_at' => now()->subMinutes(5)]);

    expect(app(DeskUndoService::class)->lastMemberFor($this->door)->id)->toBe($other->id)
        ->and(app(DeskUndoService::class)->lastMemberFor($this->manager))->toBeNull();

    // Refunding the first member makes them the last one served.
    app(DeskRefundService::class)->refund(Attendance::where('member_id', $this->member->id)->sole(), $this->door, 'Left');

    expect(app(DeskUndoService::class)->lastMemberFor($this->door)->id)->toBe($this->member->id);
});

test('Door can only undo for the last member they served; a Manager for anyone', function () {
    $visit = refundedVisit($this);
    $other = Member::factory()->create(['category_id' => $this->category->id]);
    $this->travel(1)->minute();
    undoVisit($this, $other, ['checked_in_at' => now()]);

    expect(app(DeskUndoService::class)->memberRefusal($this->member, $this->door))->toContain('last member you served')
        ->and(fn () => app(DeskUndoService::class)->undo($this->member, ['refund:'.$visit->id], $this->door, 'x'))->toThrow(HttpException::class)
        ->and($visit->fresh()->isDeskRefunded())->toBeTrue()
        ->and(app(DeskUndoService::class)->memberRefusal($this->member, $this->manager))->toBeNull();

    app(DeskUndoService::class)->undo($this->member, ['refund:'.$visit->id], $this->manager, 'Manager fix');

    expect($visit->fresh()->isDeskRefunded())->toBeFalse();
});

test('undoing a refund is refused when :dataset', function (Closure $setUp, User|string $who, string $message) {
    $visit = refundedVisit($this);
    $setUp($this, $visit);
    $user = is_string($who) ? $this->{$who} : $who;

    $activity = app(DeskUndoService::class)->activitiesFor($this->member, $user)->sole();

    expect($activity->refusal)->toContain($message)
        ->and(fn () => app(DeskUndoService::class)->undo($this->member, [$activity->key], $user, 'x'))->toThrow(HttpException::class)
        ->and(DeskUndo::count())->toBe(0)
        ->and($visit->fresh()->isDeskRefunded())->toBeTrue();
})->with([
    'Door is past the window' => [fn ($test, $visit) => PaymentCorrection::query()->update(['created_at' => now()->subMinutes(31)]), 'door', 'more than 30 minutes'],
    'the shift has closed, even for a Manager' => [fn ($test) => $test->shift->update(['closed_at' => now()]), 'manager', 'has closed'],
    'the venue is full' => [function ($test) {
        MembershipSetting::current()->update(['venue_capacity' => 1]);
        undoVisit($test, Member::factory()->create(['category_id' => $test->category->id]), ['checked_in_by' => $test->manager->id]);
    }, 'door', 'capacity'],
]);

test('a Manager can undo past the door window', function () {
    $visit = refundedVisit($this);
    PaymentCorrection::query()->update(['created_at' => now()->subHours(2)]);

    expect(app(DeskUndoService::class)->activitiesFor($this->member, $this->manager)->sole()->refusal)->toBeNull();
});

test('an undo needs a reason and the flag', function () {
    $visit = refundedVisit($this);

    expect(fn () => app(DeskUndoService::class)->undo($this->member, ['refund:'.$visit->id], $this->door, ' '))->toThrow(HttpException::class);

    MembershipSetting::current()->update(['desk_undo_enabled' => false]);

    expect(fn () => app(DeskUndoService::class)->undo($this->member, ['refund:'.$visit->id], $this->door, 'x'))->toThrow(HttpException::class)
        ->and(DeskUndo::count())->toBe(0);
});

test('the gates are Door+ and Manager+, only with the flag on', function (Role $role, bool $door, bool $any) {
    $user = User::factory()->create(['role' => $role]);

    expect(Gate::forUser($user)->allows('undo-desk-activity'))->toBe($door)
        ->and(Gate::forUser($user)->allows('undo-desk-activity-any-member'))->toBe($any);

    MembershipSetting::current()->update(['desk_undo_enabled' => false]);

    expect(Gate::forUser($user)->allows('undo-desk-activity'))->toBeFalse();
})->with([
    [Role::Volunteer, false, false],
    [Role::Door, true, false],
    [Role::Manager, true, true],
    [Role::Owner, true, true],
]);

test('Door undoes a refund from the screen, and a forged member is ignored', function () {
    $visit = refundedVisit($this);
    $other = Member::factory()->create(['category_id' => $this->category->id]);

    Livewire::test(UndoAtDesk::class)
        ->assertSee($this->member->displayName())
        ->set('data.member_id', $other->id)
        ->set('data.activities', ['refund:'.$visit->id])
        ->set('data.reason', 'Came back in')
        ->callAction('undo')
        ->assertHasNoActionErrors();

    expect($visit->fresh()->isDeskRefunded())->toBeFalse();
});

test('a Manager picks a member on the screen', function () {
    $visit = refundedVisit($this);
    $this->actingAs($this->manager);

    Livewire::test(UndoAtDesk::class)
        ->fillForm(['member_id' => $this->member->id])
        ->set('data.activities', ['refund:'.$visit->id])
        ->set('data.reason', 'Came back in')
        ->callAction('undo')
        ->assertHasNoActionErrors();

    expect(DeskUndo::sole()->undone_by)->toBe($this->manager->id);
});

test('training mode saves nothing', function () {
    $visit = refundedVisit($this);
    session(['checkin.training_mode' => true]);

    Livewire::test(UndoAtDesk::class)
        ->set('data.activities', ['refund:'.$visit->id])
        ->set('data.reason', 'Practice')
        ->callAction('undo');

    expect(DeskUndo::count())->toBe(0)
        ->and($visit->fresh()->isDeskRefunded())->toBeTrue();
});

test('the screen and the desk link follow the flag', function () {
    $this->get(UndoAtDesk::getUrl())->assertSuccessful();
    Livewire::test(CheckIn::class)->assertActionVisible('openDeskUndo');

    MembershipSetting::current()->update(['desk_undo_enabled' => false]);

    $this->get(UndoAtDesk::getUrl())->assertForbidden();
    Livewire::test(CheckIn::class)->assertActionHidden('openDeskUndo');
});

test('desk undos are append-only', function () {
    $visit = refundedVisit($this);
    $undo = app(DeskUndoService::class)->undo($this->member, ['refund:'.$visit->id], $this->door, 'x')->sole();

    expect(Gate::forUser($this->owner)->allows('update', $undo))->toBeFalse()
        ->and(Gate::forUser($this->owner)->allows('delete', $undo))->toBeFalse()
        ->and(Gate::forUser($this->owner)->allows('create', DeskUndo::class))->toBeFalse()
        ->and(Gate::forUser($this->manager)->allows('viewAny', DeskUndo::class))->toBeTrue()
        ->and(Gate::forUser($this->door)->allows('viewAny', DeskUndo::class))->toBeFalse();
});

describe('sales', function () {
    beforeEach(function () {
        $this->pool = AddOn::create(['name' => AddOn::POOL_NAME, 'subscribable' => true, 'priced_per_event' => true]);
        Plan::create(['add_on_id' => AddOn::entry()->id, 'duration_months' => 1, 'price' => 60, 'credit' => 25, 'effective_from' => '2026-01-01']);
        Plan::create(['add_on_id' => AddOn::entry()->id, 'duration_months' => 3, 'price' => 150, 'credit' => 25, 'effective_from' => '2026-01-01']);
        $this->member->update(['subscription_eligible' => true]);
    });

    function sellBundle(object $test, int $months = 3): Collection
    {
        return app(SubscriptionBundleService::class)
            ->sell($test->member, AddOn::entry(), $months, today(), $test->door, 'cash', $test->shift)
            ->rows;
    }

    function sellDayPass(object $test): AddOnDayPass
    {
        return AddOnDayPass::create([
            'member_id' => $test->member->id,
            'event_id' => $test->event->id,
            'add_on_id' => $test->pool->id,
            'amount_paid' => 15,
            'payment_method' => 'cash',
            'register_shift_id' => $test->shift->id,
            'recorded_by' => $test->door->id,
        ]);
    }

    test('a bundle sold at the desk is one undo that hands back every month', function () {
        $rows = sellBundle($this);
        $cashSold = app(RegisterShiftService::class)->cashReceivedCents($this->shift);

        $activity = app(DeskUndoService::class)->activitiesFor($this->member, $this->door)->sole();
        $undos = app(DeskUndoService::class)->undo($this->member, [$activity->key], $this->door, 'Wrong member');

        expect($activity->kind)->toBe(DeskUndoKind::Subscription)
            ->and($activity->subscriptions)->toHaveCount(3)
            ->and($activity->refusal)->toBeNull()
            ->and(Subscription::count())->toBe(0)
            ->and((float) $undos->sole()->amount)->toBe(150.0)
            ->and($undos->sole()->snapshot)->toHaveCount(3)
            ->and(app(RegisterShiftService::class)->cashReceivedCents($this->shift))->toBe($cashSold - 15000)
            ->and(app(DeskUndoService::class)->moneyInstruction($undos))->toBe('Hand back $150.00 (Cash).');
    });

    test('two separate sales are two undos', function () {
        sellBundle($this, 1);
        // Slides past the month just bought.
        sellBundle($this, 3);

        expect(app(DeskUndoService::class)->activitiesFor($this->member, $this->manager)
            ->map(fn ($activity) => $activity->subscriptions->count())->all())->toBe([1, 3]);
    });

    test('a subscription is refused on its own while :dataset', function (Closure $setUp, string $message) {
        $rows = sellBundle($this, 1);
        $setUp($this, $rows->sole());

        $activity = app(DeskUndoService::class)->activitiesFor($this->member, $this->door)
            ->firstWhere('kind', DeskUndoKind::Subscription);

        expect($activity->refusal)->toContain($message)
            ->and(fn () => app(DeskUndoService::class)->undo($this->member, [$activity->key], $this->door, 'x'))->toThrow(HttpException::class)
            ->and(Subscription::count())->toBe(1);
    })->with([
        'tonight\'s visit used it' => [fn ($test) => undoVisit($test, overrides: [
            'entry_coverage' => 40, 'entry_covered_by' => EntryCoverageSource::RegularSubscription, 'amount_paid' => 0, 'payment_method' => null,
        ]), 'used this subscription'],
        'voucher credit paid for it' => [fn ($test, $row) => $row->update(['voucher_coverage' => 10]), 'voucher credit'],
        'its shift has closed' => [fn ($test) => $test->shift->update(['closed_at' => now()]), 'has closed'],
        'Door is past the window' => [fn ($test, $row) => Subscription::query()->update(['created_at' => now()->subMinutes(31)]), 'more than 30 minutes'],
    ]);

    test('a granted (perk) subscription is never offered', function () {
        Subscription::factory()->create([
            'member_id' => $this->member->id,
            'add_on_id' => AddOn::entry()->id,
            'recorded_by' => $this->manager->id,
            'comp_source' => 'manager_perk',
        ]);

        expect(app(DeskUndoService::class)->activitiesFor($this->member, $this->manager))->toBeEmpty();
    });

    test('a day pass sold by mistake is undone with a snapshot', function () {
        $pass = sellDayPass($this);
        $cashSold = app(RegisterShiftService::class)->cashReceivedCents($this->shift);

        $undos = app(DeskUndoService::class)->undo($this->member, ['day_pass:'.$pass->id], $this->door, 'Not swimming');

        expect(AddOnDayPass::count())->toBe(0)
            ->and($undos->sole()->kind)->toBe(DeskUndoKind::DayPass)
            ->and($undos->sole()->event_id)->toBe($this->event->id)
            ->and($undos->sole()->snapshot['id'])->toBe($pass->id)
            ->and(app(RegisterShiftService::class)->cashReceivedCents($this->shift))->toBe($cashSold - 1500);
    });

    test('a day pass is refused on its own once a visit used it', function () {
        $pass = sellDayPass($this);
        $visit = undoVisit($this);
        AttendanceAddOn::create([
            'attendance_id' => $visit->id, 'add_on_id' => $this->pool->id, 'name' => 'Pool',
            'price' => 15, 'fee' => 15, 'coverage' => 15, 'covered_by' => AddOnCoverageSource::DayPass, 'is_overnight' => false,
        ]);

        $activity = app(DeskUndoService::class)->activitiesFor($this->member, $this->door)->firstWhere('kind', DeskUndoKind::DayPass);

        expect($activity->refusal)->toContain('used this day pass');
    });

    test('a sale and a refund undo together in one go', function () {
        $visit = refundedVisit($this);
        $pass = sellDayPass($this);

        $undos = app(DeskUndoService::class)->undo($this->member, ['refund:'.$visit->id, 'day_pass:'.$pass->id], $this->door, 'Mixed up');

        expect($undos)->toHaveCount(2)
            ->and(app(DeskUndoService::class)->moneyInstruction($undos))->toBe('Collect $40.00 (Cash) again. Hand back $15.00 (Cash).');
    });
});
