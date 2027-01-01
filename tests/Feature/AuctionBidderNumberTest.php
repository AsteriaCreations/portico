<?php

use App\Enums\AddOnKind;
use App\Enums\Role;
use App\Filament\Admin\Pages\CheckIn;
use App\Http\Middleware\VerifyKioskDevice;
use App\Models\AddOn;
use App\Models\Attendance;
use App\Models\Category;
use App\Models\Event;
use App\Models\Member;
use App\Models\MembershipSetting;
use App\Models\Plan;
use App\Models\Subscription;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;

uses(RefreshDatabase::class);

beforeEach(function () {
    MembershipSetting::current()->update(['auctions_enabled' => true]);

    $this->door = User::factory()->create(['active' => true, 'role' => Role::Door]);
    $this->volunteer = User::factory()->create(['active' => true, 'role' => Role::Volunteer]);
    $this->entry = AddOn::create(['name' => AddOn::ENTRY_NAME, 'kind' => AddOnKind::Entry, 'subscribable' => true]);
    Plan::create(['add_on_id' => $this->entry->id, 'price' => 60, 'credit' => 25, 'effective_from' => '2026-01-01']);
    $this->category = Category::factory()->create(['name' => 'Irregular', 'is_comped' => false]);

    $this->event = Event::factory()->create(['event_date' => today()->toDateString(), 'entry_fee' => 0, 'pool_fee' => 0, 'has_auction' => true]);
    $this->member = Member::factory()->create([
        'member_number' => 417,
        'category_id' => $this->category->id,
        'dob' => '1990-01-01',
        'is_banned' => false,
        'on_watchlist' => false,
        'missing_paperwork' => false,
    ]);
});

test('the desk shows the bidder number once an auction event is picked', function () {
    $this->actingAs($this->door);
    $plain = Event::factory()->create(['event_date' => today()->toDateString(), 'has_auction' => false]);

    Livewire::test(CheckIn::class)
        ->set('data.member_id', $this->member->id)
        ->set('data.event_id', $plain->id)
        ->assertDontSee('Bidder #417')
        ->set('data.event_id', $this->event->id)
        ->assertSee('Bidder #417');

    MembershipSetting::current()->update(['auctions_enabled' => false]);

    Livewire::test(CheckIn::class)
        ->set('data.member_id', $this->member->id)
        ->set('data.event_id', $this->event->id)
        ->assertDontSee('Bidder #417');
});

test('checking in at an auction event says the bidder number, numbering a member who has none', function () {
    $this->actingAs($this->door);
    $this->member->forceFill(['member_number' => null])->save();
    Member::factory()->create(['member_number' => 900]);

    Livewire::test(CheckIn::class)
        ->fillForm(['member_id' => $this->member->id, 'event_id' => $this->event->id])
        ->callAction('checkIn', data: ['payment_method' => 'comp', 'checked_in_at' => now()])
        ->assertHasNoActionErrors();

    expect(Attendance::where('member_id', $this->member->id)->exists())->toBeTrue()
        ->and($this->member->fresh()->member_number)->toBe(901)
        ->and(sentNotifications()->map->getTitle()->implode(' '))->toContain('Bidder #901');
});

test('the kiosk tells a member their bidder number, again on a second scan', function () {
    $settings = MembershipSetting::current();
    $settings->update(['kiosk_checkin_enabled' => true]);
    $secret = $settings->regenerateKioskDeviceSecret();
    User::factory()->create(['email' => config('membership.system_user_email'), 'active' => false, 'role' => Role::Admin]);
    Subscription::factory()->create(['member_id' => $this->member->id, 'add_on_id' => $this->entry->id, 'covered_month' => now()->startOfMonth()->toDateString()]);
    $this->member->ensureKioskToken();

    $scan = fn () => $this->withCredentials()->withUnencryptedCookie(VerifyKioskDevice::COOKIE, $secret)
        ->postJson('/kiosk/scan', ['token' => $this->member->kiosk_token]);

    $scan()->assertOk()->assertJsonPath('status', 'admitted')
        ->assertJsonFragment(['message' => __('Welcome, :name! You\'re checked in.', ['name' => $this->member->displayName()]).' Your bidder number is 417.']);
    $scan()->assertOk()->assertJsonFragment(['message' => 'You\'re already checked in. Welcome back! Your bidder number is 417.']);
});

test('the bidder signs list everyone with a visit at the event, by number', function () {
    $this->actingAs($this->door);
    $prepaid = Member::factory()->create(['member_number' => 12, 'preferred_name' => 'Robin']);
    $absent = Member::factory()->create(['member_number' => 13, 'preferred_name' => 'Kim']);
    Attendance::factory()->for($this->event)->for($this->member)->create();
    Attendance::factory()->for($this->event)->for($prepaid)->create(['checked_in_at' => null, 'prepaid_ahead' => true]);

    $this->get(route('auction-bidder-signs', $this->event))
        ->assertOk()
        ->assertSeeInOrder(['12', 'Robin', '417'])
        ->assertDontSee('Kim');
});

test('the bidder signs are Door+ and only for an auction event', function () {
    $this->actingAs($this->volunteer);
    $this->get(route('auction-bidder-signs', $this->event))->assertForbidden();

    $this->actingAs($this->door);
    $this->get(route('auction-bidder-signs', Event::factory()->create(['has_auction' => false])))->assertNotFound();
});
