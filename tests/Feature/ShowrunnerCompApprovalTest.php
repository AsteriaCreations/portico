<?php

use App\Enums\AddOnKind;
use App\Enums\DeskCompAccess;
use App\Enums\EntryCoverageSource;
use App\Enums\Role;
use App\Exceptions\CheckInRefused;
use App\Filament\Admin\Pages\CheckIn;
use App\Filament\Admin\Pages\MyAccount;
use App\Models\AddOn;
use App\Models\Attendance;
use App\Models\Category;
use App\Models\CompReason;
use App\Models\Event;
use App\Models\Member;
use App\Models\MembershipSetting;
use App\Models\Plan;
use App\Models\User;
use App\Services\DeskApprovalService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Livewire\Livewire;

uses(RefreshDatabase::class);

beforeEach(function () {
    $irregular = Category::factory()->create(['name' => 'Irregular', 'is_comped' => false]);
    $entry = AddOn::create(['name' => AddOn::ENTRY_NAME, 'kind' => AddOnKind::Entry, 'subscribable' => true]);
    Plan::create(['add_on_id' => $entry->id, 'price' => 60, 'credit' => 25, 'effective_from' => '2026-01-01']);

    $this->houseSub = CompReason::factory()->create(['name' => 'House Sub']);
    $this->member = Member::factory()->create([
        'category_id' => $irregular->id, 'dob' => '1990-01-01', 'is_banned' => false, 'on_watchlist' => false,
        'first_name' => 'Pat', 'last_name' => 'Doe', 'email' => 'pat@example.com',
    ]);

    $showrunnerMember = Member::factory()->create(['category_id' => $irregular->id, 'dob' => '1985-01-01']);
    $this->event = Event::factory()->create([
        'event_date' => now()->toDateString(), 'entry_fee' => 40, 'pool_fee' => 0, 'showrunner_id' => $showrunnerMember->id,
    ]);
    $this->otherEvent = Event::factory()->create(['event_date' => now()->toDateString(), 'entry_fee' => 40, 'pool_fee' => 0]);

    $this->showrunner = User::factory()->create([
        'active' => true, 'role' => Role::Showrunner, 'name' => 'Sam Showrunner', 'member_id' => $showrunnerMember->id,
    ]);
    $this->showrunner->forceFill(['desk_pin' => '2580'])->save();

    MembershipSetting::current()->update(['showrunner_comp_approval_enabled' => true, 'desk_comp_access' => DeskCompAccess::AnyReasonWithApproval]);

    $this->door = User::factory()->create(['active' => true, 'role' => Role::Door]);
});

/**
 * The desk with $event and the member picked and a House Sub comp set up.
 *
 * @param  array<string, mixed>  $approval
 */
function showrunnerApprovalDesk(Event $event, Member $member, CompReason $reason, array $approval = []): mixed
{
    return Livewire::test(CheckIn::class)
        ->fillForm(['event_id' => $event->id, 'member_id' => $member->id])
        ->fillForm(['comp_entry' => true, 'comp_reason_id' => $reason->id, ...$approval], 'pricingForm');
}

test('the event\'s own showrunner is offered as approver and their PIN comps the entry, recorded as theirs', function () {
    $this->actingAs($this->door);

    $desk = showrunnerApprovalDesk($this->event, $this->member, $this->houseSub);

    expect($desk->instance()->pricingForm->getComponent('comp_approver_id')->getOptions())
        ->toBe([$this->showrunner->id => 'Sam Showrunner (showrunner)']);

    $desk->fillForm(['comp_approver_id' => $this->showrunner->id, 'comp_approval_pin' => '2580'], 'pricingForm')
        ->callAction('checkIn', data: ['payment_method' => 'comp', 'checked_in_at' => now()])
        ->assertHasNoActionErrors();

    $visit = Attendance::where('member_id', $this->member->id)->where('event_id', $this->event->id)->first();
    expect($visit->entry_covered_by)->toBe(EntryCoverageSource::EventComp)
        ->and($visit->comp_reason_id)->toBe($this->houseSub->id)
        ->and($visit->comp_approved_by)->toBe($this->showrunner->id);
});

test('a showrunner cannot approve a comp at another event, even with a forged payload', function () {
    $this->actingAs($this->door);

    $desk = showrunnerApprovalDesk($this->otherEvent, $this->member, $this->houseSub);
    expect($desk->instance()->pricingForm->getComponent('comp_approver_id')->getOptions())->toBe([]);

    $desk->set('pricingData.comp_approver_id', $this->showrunner->id)
        ->set('pricingData.comp_approval_pin', '2580')
        ->callAction('checkIn', data: ['payment_method' => 'comp', 'checked_in_at' => now()]);

    expect(Attendance::where('member_id', $this->member->id)->exists())->toBeFalse();
});

test('with the flag off, the showrunner is neither offered nor accepted', function () {
    MembershipSetting::current()->update(['showrunner_comp_approval_enabled' => false]);
    $this->actingAs($this->door);

    $desk = showrunnerApprovalDesk($this->event, $this->member, $this->houseSub);
    expect($desk->instance()->pricingForm->getComponent('comp_approver_id')->getOptions())->toBe([]);

    $desk->set('pricingData.comp_approver_id', $this->showrunner->id)
        ->set('pricingData.comp_approval_pin', '2580')
        ->callAction('checkIn', data: ['payment_method' => 'comp', 'checked_in_at' => now()]);

    expect(Attendance::where('member_id', $this->member->id)->exists())->toBeFalse();
});

test('a showrunner\'s PIN never approves a Desk Undo', function () {
    $approvals = app(DeskApprovalService::class);

    expect($approvals->approve($this->showrunner->id, '2580', compEvent: $this->event)->id)->toBe($this->showrunner->id)
        ->and(fn () => $approvals->approve($this->showrunner->id, '2580', __('nothing undone')))
        ->toThrow(CheckInRefused::class);
});

test('a showrunner of an upcoming event sets a desk PIN on My account only while the flag is on', function () {
    $showrunner = User::factory()->create([
        'active' => true, 'role' => Role::Showrunner, 'member_id' => $this->event->showrunner_id, 'password' => 'Current-password-1!',
    ]);
    $this->actingAs($showrunner);

    Livewire::test(MyAccount::class)
        ->fillForm(['desk_pin' => '1357', 'desk_pin_confirmation' => '1357', 'current_password' => 'Current-password-1!'])
        ->callAction('save')
        ->assertHasNoFormErrors();

    expect(Hash::check('1357', $showrunner->fresh()->desk_pin))->toBeTrue();

    MembershipSetting::current()->update(['showrunner_comp_approval_enabled' => false]);
    Livewire::test(MyAccount::class)->assertFormFieldHidden('desk_pin');

    MembershipSetting::current()->update(['showrunner_comp_approval_enabled' => true]);
    $this->actingAs(User::factory()->create(['active' => true, 'role' => Role::Showrunner]));
    Livewire::test(MyAccount::class)->assertFormFieldHidden('desk_pin');
});
