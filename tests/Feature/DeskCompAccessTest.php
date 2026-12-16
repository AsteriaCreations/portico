<?php

use App\Enums\AddOnKind;
use App\Enums\DeskApprovalPurpose;
use App\Enums\DeskCompAccess;
use App\Enums\DeskPermission;
use App\Enums\EntryCoverageSource;
use App\Enums\Role;
use App\Filament\Admin\Pages\CheckIn;
use App\Filament\Admin\Pages\MembershipSettings;
use App\Filament\Admin\Pages\MyAccount;
use App\Filament\Admin\Resources\Users\Pages\EditUser;
use App\Models\AddOn;
use App\Models\Attendance;
use App\Models\Category;
use App\Models\CompReason;
use App\Models\DeskPinFailure;
use App\Models\Event;
use App\Models\Member;
use App\Models\MembershipSetting;
use App\Models\Plan;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Livewire\Livewire;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->irregular = Category::factory()->create(['name' => 'Irregular', 'is_comped' => false]);
    $entry = AddOn::create(['name' => AddOn::ENTRY_NAME, 'kind' => AddOnKind::Entry, 'subscribable' => true]);
    Plan::create(['add_on_id' => $entry->id, 'price' => 60, 'credit' => 25, 'effective_from' => '2026-01-01']);

    $this->donation = CompReason::factory()->createQuietly(['name' => 'Brought donation items', 'door_allowed' => true]);
    $this->houseSub = CompReason::factory()->create(['name' => 'House Sub']);
    $this->member = Member::factory()->create([
        'category_id' => $this->irregular->id, 'dob' => '1990-01-01', 'is_banned' => false, 'on_watchlist' => false,
        'first_name' => 'Pat', 'last_name' => 'Doe', 'email' => 'pat@example.com',
    ]);
    $this->event = Event::factory()->create(['event_date' => now()->toDateString(), 'entry_fee' => 40, 'pool_fee' => 0]);
    $this->manager = User::factory()->create(['active' => true, 'role' => Role::Manager, 'name' => 'Morgan Manager']);
    $this->manager->forceFill(['desk_pin' => '4321'])->save();
});

/**
 * A Door login reaching $access: "Any reason" through its own "without a
 * PIN" switch, "with a Manager's PIN" through the club setting.
 */
function doorWithCompAccess(DeskCompAccess $access): User
{
    if ($access === DeskCompAccess::AnyReasonWithApproval) {
        MembershipSetting::current()->update(['desk_comp_access' => $access]);
    }

    return User::factory()->create(['active' => true, 'role' => Role::Door, 'desk_comp_without_pin' => $access === DeskCompAccess::AnyReason]);
}

/**
 * The desk with tonight's member and event picked and a comp set up.
 *
 * @param  array<string, mixed>  $pricing
 */
function deskWithComp(Event $event, Member $member, array $pricing): mixed
{
    return Livewire::test(CheckIn::class)
        ->fillForm(['event_id' => $event->id, 'member_id' => $member->id])
        ->fillForm(['comp_entry' => true, ...$pricing], 'pricingForm');
}

function tonightsVisit(Event $event, Member $member): ?Attendance
{
    return Attendance::where('member_id', $member->id)->where('event_id', $event->id)->first();
}

test('a club starts at door-allowed reasons only, and a new login has no switch on', function () {
    $door = User::factory()->create(['role' => Role::Door])->fresh();

    expect(MembershipSetting::current()->desk_comp_access)->toBe(DeskCompAccess::DoorAllowedOnly)
        ->and(MembershipSetting::current()->desk_undo_access)->toBe(DeskPermission::NotAllowed)
        ->and($door->desk_comp_without_pin)->toBeFalse()
        ->and($door->desk_undo_without_pin)->toBeFalse()
        ->and($door->deskCompAccess())->toBe(DeskCompAccess::DoorAllowedOnly);
});

test('the club setting applies to every Door login alike, and a login\'s own switch goes further', function () {
    $doors = User::factory()->count(2)->create(['active' => true, 'role' => Role::Door]);
    $trusted = User::factory()->create(['active' => true, 'role' => Role::Door, 'desk_comp_without_pin' => true, 'desk_undo_without_pin' => true]);

    MembershipSetting::current()->update(['desk_comp_access' => DeskCompAccess::AnyReasonWithApproval, 'desk_undo_access' => DeskPermission::WithApproval]);

    expect($doors->every(fn (User $door): bool => $door->needsApprovalToCompWith($this->houseSub) && $door->mayUndoWithApproval()))->toBeTrue()
        ->and($doors->first()->canCompWith($this->houseSub))->toBeFalse()
        ->and($trusted->canCompWith($this->houseSub))->toBeTrue()
        ->and($trusted->needsApprovalToCompWith($this->houseSub))->toBeFalse()
        ->and($trusted->hasManagerUndoReach())->toBeTrue();

    MembershipSetting::current()->update(['desk_comp_access' => DeskCompAccess::AnyReason]);

    expect($doors->first()->canCompWith($this->houseSub))->toBeTrue()
        ->and(User::factory()->create(['role' => Role::Volunteer])->canCompWith($this->houseSub))->toBeFalse();
});

test('an Admin sets the club\'s desk access on Membership Settings; a Manager only reads it, even forged', function () {
    $this->actingAs(User::factory()->create(['active' => true, 'role' => Role::Admin]));

    Livewire::test(MembershipSettings::class)
        ->assertFormFieldEnabled('desk_comp_access')
        ->fillForm(['desk_comp_access' => DeskCompAccess::AnyReasonWithApproval->value, 'desk_undo_access' => DeskPermission::WithApproval->value])
        ->callAction('save');

    expect(MembershipSetting::current()->desk_comp_access)->toBe(DeskCompAccess::AnyReasonWithApproval)
        ->and(MembershipSetting::current()->desk_undo_access)->toBe(DeskPermission::WithApproval);

    $this->actingAs($this->manager);

    Livewire::test(MembershipSettings::class)
        ->assertFormFieldDisabled('desk_comp_access')
        ->assertFormFieldDisabled('desk_undo_access')
        ->set('data.desk_comp_access', DeskCompAccess::AnyReason->value)
        ->callAction('save');

    expect(MembershipSetting::current()->fresh()->desk_comp_access)->toBe(DeskCompAccess::AnyReasonWithApproval);
});

test('Any reason lets a Door login comp with every active reason, with no approver recorded', function () {
    $this->actingAs(doorWithCompAccess(DeskCompAccess::AnyReason));

    $desk = deskWithComp($this->event, $this->member, []);
    expect(array_values($desk->instance()->pricingForm->getComponent('comp_reason_id')->getOptions()))
        ->toEqualCanonicalizing(['Brought donation items', 'House Sub']);

    $desk->fillForm(['comp_reason_id' => $this->houseSub->id], 'pricingForm')
        ->assertFormFieldHidden('comp_approval_pin', 'pricingForm')
        ->callAction('checkIn', data: ['payment_method' => 'comp', 'checked_in_at' => now()])
        ->assertHasNoActionErrors();

    $visit = tonightsVisit($this->event, $this->member);
    expect($visit->entry_covered_by)->toBe(EntryCoverageSource::EventComp)
        ->and($visit->comp_reason_id)->toBe($this->houseSub->id)
        ->and($visit->comp_approved_by)->toBeNull()
        ->and($visit->amount_paid)->toEqual(0);
});

test('with a Manager\'s PIN, a door-allowed reason still needs no approval', function () {
    $this->actingAs(doorWithCompAccess(DeskCompAccess::AnyReasonWithApproval));

    deskWithComp($this->event, $this->member, ['comp_reason_id' => $this->donation->id])
        ->assertFormFieldHidden('comp_approver_id', 'pricingForm')
        ->assertFormFieldHidden('comp_approval_pin', 'pricingForm')
        ->callAction('checkIn', data: ['payment_method' => 'comp', 'checked_in_at' => now()])
        ->assertHasNoActionErrors();

    expect(tonightsVisit($this->event, $this->member)->comp_reason_id)->toBe($this->donation->id);
});

test('with a Manager\'s PIN, another reason asks for one and records who approved', function () {
    $this->actingAs(doorWithCompAccess(DeskCompAccess::AnyReasonWithApproval));

    $desk = deskWithComp($this->event, $this->member, ['comp_reason_id' => $this->houseSub->id])
        ->assertFormFieldVisible('comp_approver_id', 'pricingForm')
        ->assertFormFieldVisible('comp_approval_pin', 'pricingForm');

    expect($desk->instance()->pricingForm->getComponent('comp_approver_id')->getOptions())
        ->toBe([$this->manager->id => 'Morgan Manager']);

    $desk->fillForm(['comp_approver_id' => $this->manager->id, 'comp_approval_pin' => '4321'], 'pricingForm')
        ->callAction('checkIn', data: ['payment_method' => 'comp', 'checked_in_at' => now()])
        ->assertHasNoActionErrors();

    $visit = tonightsVisit($this->event, $this->member);
    expect($visit->entry_covered_by)->toBe(EntryCoverageSource::EventComp)
        ->and($visit->comp_reason_id)->toBe($this->houseSub->id)
        ->and($visit->comp_approved_by)->toBe($this->manager->id)
        ->and($visit->compApprovedBy->name)->toBe('Morgan Manager');
});

test('a wrong PIN refuses the whole check-in, saving nothing and clearing the PIN', function () {
    $this->actingAs(doorWithCompAccess(DeskCompAccess::AnyReasonWithApproval));

    $desk = deskWithComp($this->event, $this->member, [
        'comp_reason_id' => $this->houseSub->id,
        'comp_approver_id' => $this->manager->id,
        'comp_approval_pin' => '0000',
    ])->callAction('checkIn', data: ['payment_method' => 'comp', 'checked_in_at' => now()]);

    expect(tonightsVisit($this->event, $this->member))->toBeNull()
        ->and($desk->get('pricingData.comp_approval_pin'))->toBeNull()
        ->and(sentNotifications()->map->getTitle()->values()->all())->toContain('That PIN doesn’t match Morgan Manager’s — check-in not saved.');
});

test('the approval is re-checked on the server: no PIN, or an approver who is not a Manager with a PIN, saves nothing', function () {
    $this->actingAs(doorWithCompAccess(DeskCompAccess::AnyReasonWithApproval));
    $doorWithPin = User::factory()->create(['active' => true, 'role' => Role::Door]);
    $doorWithPin->forceFill(['desk_pin' => '1111'])->save();
    $managerWithoutPin = User::factory()->create(['active' => true, 'role' => Role::Manager]);

    foreach ([[$this->manager->id, ''], [$doorWithPin->id, '1111'], [$managerWithoutPin->id, '1234']] as [$approverId, $pin]) {
        $desk = Livewire::test(CheckIn::class)
            ->fillForm(['event_id' => $this->event->id, 'member_id' => $this->member->id])
            ->set('pricingData.comp_entry', true)
            ->set('pricingData.comp_reason_id', $this->houseSub->id)
            ->set('pricingData.comp_approver_id', $approverId)
            ->set('pricingData.comp_approval_pin', $pin);

        try {
            $desk->callAction('checkIn', data: ['payment_method' => 'comp', 'checked_in_at' => now()]);
        } catch (Throwable) {
            // A required-field validation error is as good as a refusal here.
        }

        expect(tonightsVisit($this->event, $this->member))->toBeNull();
    }
});

test('five wrong PINs lock that Manager\'s approvals, even for the right PIN', function () {
    // The database cache store, as installed: a wrong try has to survive the
    // refused check-in's rollback.
    config(['cache.default' => 'database']);
    app()->forgetInstance(Illuminate\Cache\RateLimiter::class);
    RateLimiter::clearResolvedInstances();
    $this->actingAs(doorWithCompAccess(DeskCompAccess::AnyReasonWithApproval));

    foreach (range(1, 5) as $attempt) {
        deskWithComp($this->event, $this->member, [
            'comp_reason_id' => $this->houseSub->id, 'comp_approver_id' => $this->manager->id, 'comp_approval_pin' => '9999',
        ])->callAction('checkIn', data: ['payment_method' => 'comp', 'checked_in_at' => now()]);
    }

    deskWithComp($this->event, $this->member, [
        'comp_reason_id' => $this->houseSub->id, 'comp_approver_id' => $this->manager->id, 'comp_approval_pin' => '4321',
    ])->callAction('checkIn', data: ['payment_method' => 'comp', 'checked_in_at' => now()]);

    expect(tonightsVisit($this->event, $this->member))->toBeNull()
        ->and(sentNotifications()->map->getTitle()->values()->all())->toContain('Too many wrong PINs for Morgan Manager — check-in not saved.');

    // Each refusal is kept for Analytics, past the refused check-in's
    // rollback: four wrong, the fifth that locked, and the right PIN tried
    // while locked.
    expect(DeskPinFailure::query()->orderBy('id')->pluck('outcome')->map->value->all())
        ->toBe(['wrong_pin', 'wrong_pin', 'wrong_pin', 'wrong_pin', 'lockout', 'while_locked'])
        ->and(DeskPinFailure::query()->first()->only(['approver_id', 'attempted_by', 'event_id']))
        ->toBe(['approver_id' => $this->manager->id, 'attempted_by' => auth()->id(), 'event_id' => $this->event->id])
        ->and(DeskPinFailure::query()->first()->purpose)->toBe(DeskApprovalPurpose::Comp);

    RateLimiter::clear('desk-pin:'.$this->manager->id);
});

test('door-allowed reasons only is unchanged: other reasons are not offered and a forged one is ignored', function () {
    $this->actingAs(doorWithCompAccess(DeskCompAccess::DoorAllowedOnly));

    $desk = deskWithComp($this->event, $this->member, []);
    expect(array_values($desk->instance()->pricingForm->getComponent('comp_reason_id')->getOptions()))->toBe(['Brought donation items']);

    $desk->set('pricingData.comp_reason_id', $this->houseSub->id)
        ->callAction('checkIn', data: ['payment_method' => 'comp', 'checked_in_at' => now()]);

    expect(tonightsVisit($this->event, $this->member)?->comp_reason_id)->toBeNull();
});

test('a Manager sets a hashed desk PIN on My account with their current password; Door never sees the field', function () {
    $manager = User::factory()->create(['active' => true, 'role' => Role::Manager, 'password' => 'Current-password-1!']);
    $this->actingAs($manager);

    Livewire::test(MyAccount::class)
        ->assertFormFieldVisible('desk_pin')
        ->assertSee('approve something someone else', escape: false)
        ->fillForm(['desk_pin' => '12a'])
        ->callAction('save')
        ->assertHasFormErrors(['desk_pin']);

    Livewire::test(MyAccount::class)
        ->fillForm(['desk_pin' => '2468', 'desk_pin_confirmation' => '2468', 'current_password' => 'Current-password-1!'])
        ->callAction('save')
        ->assertHasNoFormErrors();

    expect(Hash::check('2468', $manager->fresh()->desk_pin))->toBeTrue()
        ->and($manager->fresh()->canApproveAtDesk())->toBeTrue();

    $this->actingAs(User::factory()->create(['active' => true, 'role' => Role::Door]));
    Livewire::test(MyAccount::class)->assertFormFieldHidden('desk_pin');
});

test('an Admin trusts one Door login to comp and undo without a PIN on the Users page; the switches show only for Door', function () {
    $this->actingAs(User::factory()->create(['active' => true, 'role' => Role::Admin]));
    $door = User::factory()->create(['active' => true, 'role' => Role::Door]);

    Livewire::test(EditUser::class, ['record' => $door->getRouteKey()])
        ->assertFormFieldVisible('desk_comp_without_pin')
        ->assertFormFieldVisible('desk_undo_without_pin')
        ->fillForm(['desk_comp_without_pin' => true, 'desk_undo_without_pin' => true])
        ->call('save')
        ->assertHasNoFormErrors()
        ->fillForm(['role' => Role::Manager->value])
        ->assertFormFieldHidden('desk_comp_without_pin')
        ->assertFormFieldHidden('desk_undo_without_pin');

    expect($door->fresh()->deskCompAccess())->toBe(DeskCompAccess::AnyReason)
        ->and($door->fresh()->deskUndoAccess())->toBe(DeskPermission::Allowed)
        ->and(User::factory()->create(['role' => Role::Door])->fresh()->deskUndoAccess())->toBe(DeskPermission::NotAllowed);
});

test('the upgrade moves each login\'s old setting: its own switch for Any reason / Allowed, the club setting for a PIN', function () {
    $migration = require database_path('migrations/2026_12_16_200000_move_desk_comp_and_undo_access_to_club_settings.php');
    $migration->down();

    // Raw rows: the model already writes the new columns, gone after down().
    $oldLogin = fn (array $access): int => DB::table('users')->insertGetId([
        'name' => 'Door', 'email' => fake()->unique()->safeEmail(), 'password' => 'x', 'role' => 'door', 'active' => true,
        'created_at' => now(), 'updated_at' => now(), ...$access,
    ]);
    $anyReason = $oldLogin(['desk_comp_access' => 'any_reason', 'desk_undo_access' => 'allowed']);
    $withPin = $oldLogin(['desk_comp_access' => 'with_approval']);
    $plain = $oldLogin([]);

    $migration->up();

    [$anyReason, $withPin, $plain] = [User::find($anyReason), User::find($withPin), User::find($plain)];

    expect($anyReason->fresh()->desk_comp_without_pin)->toBeTrue()
        ->and($anyReason->fresh()->desk_undo_without_pin)->toBeTrue()
        ->and($withPin->fresh()->desk_comp_without_pin)->toBeFalse()
        ->and($plain->fresh()->desk_comp_without_pin)->toBeFalse()
        ->and(MembershipSetting::current()->desk_comp_access)->toBe(DeskCompAccess::AnyReasonWithApproval)
        ->and(MembershipSetting::current()->desk_undo_access)->toBe(DeskPermission::NotAllowed)
        ->and($plain->fresh()->needsApprovalToCompWith($this->houseSub))->toBeTrue();
});
