<?php

use App\Enums\AddOnCoverageSource;
use App\Enums\AddOnKind;
use App\Enums\EntryCoverageSource;
use App\Enums\Role;
use App\Filament\Admin\Pages\CheckIn;
use App\Filament\Admin\Widgets\RecordDeparturesWidget;
use App\Models\AddOn;
use App\Models\AddOnDayPass;
use App\Models\Attendance;
use App\Models\AttendanceAddOn;
use App\Models\BanException;
use App\Models\Category;
use App\Models\CompReason;
use App\Models\Event;
use App\Models\Member;
use App\Models\MembershipSetting;
use App\Models\PaymentMethod;
use App\Models\Plan;
use App\Models\Register;
use App\Models\Subscription;
use App\Models\User;
use App\Models\Voucher;
use App\Services\PricingService;
use App\Services\RegisterShiftService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->irregular = Category::factory()->create(['name' => 'Irregular', 'is_comped' => false]);
    $this->prospective = Category::factory()->create(['name' => 'Prospective', 'is_comped' => false]);
    $this->guest = Category::factory()->create(['name' => 'Guest', 'is_comped' => false]);
    $this->user = User::factory()->create(['active' => true, 'role' => Role::Manager]);
    $this->actingAs($this->user);

    $this->entry = AddOn::create(['name' => AddOn::ENTRY_NAME, 'kind' => AddOnKind::Entry, 'subscribable' => true]);
    $this->pool = AddOn::create(['name' => AddOn::POOL_NAME, 'subscribable' => true, 'priced_per_event' => true]);

    Plan::create(['add_on_id' => $this->entry->id, 'price' => 60, 'credit' => 25, 'effective_from' => '2026-01-01']);
    Plan::create(['add_on_id' => $this->pool->id, 'price' => 15, 'credit' => null, 'effective_from' => '2026-01-01']);
});

/**
 * Pool is the only subscribable add-on in these tests, so its
 * attendance_add_ons row (if any) is the whole relation.
 */
function poolAddOnRow(Attendance $attendance): ?AttendanceAddOn
{
    return $attendance->addOns()->first();
}

function clearMember(Category $category, array $overrides = []): Member
{
    return Member::factory()->create(array_merge([
        'category_id' => $category->id,
        'dob' => '1990-01-01',
        'is_banned' => false,
        'on_watchlist' => false,
        'first_name' => 'Pat',
        'last_name' => 'Doe',
        'email' => 'pat@example.com',
    ], $overrides));
}

/**
 * A clear member whose first entry was a year ago, so tonight's check-in
 * doesn't start their probation (Member::probationStart()) — for tests
 * about a host who's already past it.
 */
function returningMember(Category $category, array $overrides = []): Member
{
    $member = clearMember($category, $overrides);
    Attendance::factory()->for($member)->for(Event::factory()->create(['event_date' => now()->subYear()->toDateString()]))
        ->create(['checked_in_at' => now()->subYear()]);

    return $member;
}

test('the check-in page renders for an active user', function () {
    Livewire::test(CheckIn::class)->assertSuccessful();
});

test('the member field renders before the event field', function () {
    $html = Livewire::test(CheckIn::class)->html();

    $memberPos = strpos($html, 'data.member_id');
    $eventPos = strpos($html, 'data.event_id');

    expect($memberPos)->not->toBeFalse()
        ->and($eventPos)->not->toBeFalse()
        ->and($memberPos)->toBeLessThan($eventPos);
});

test('the live price breakdown updates as a subscription is selected, without checking in or purchasing anything', function () {
    $member = clearMember($this->irregular, ['subscription_eligible' => true]);
    $event = Event::factory()->create(['event_date' => now()->toDateString(), 'entry_fee' => 40, 'pool_fee' => 0]);

    $component = Livewire::test(CheckIn::class)
        ->fillForm(['event_id' => $event->id, 'member_id' => $member->id]);

    expect($component->instance()->getLivePriceBreakdown()->amountPaidCents)->toBe(4000);

    $component->fillForm(['subscription_regular_duration' => '1'], 'pricingForm');

    expect($component->instance()->getLivePriceBreakdown()->amountPaidCents)->toBe(1500);

    expect(Attendance::where('member_id', $member->id)->exists())->toBeFalse()
        ->and(Subscription::where('member_id', $member->id)->exists())->toBeFalse();
});

test('the Due line includes the price of a subscription bought in this check-in, matching what is charged', function () {
    $member = clearMember($this->irregular, ['subscription_eligible' => true]);
    $event = Event::factory()->create(['event_date' => now()->toDateString(), 'entry_fee' => 40, 'pool_fee' => 0]);

    $component = Livewire::test(CheckIn::class)
        ->fillForm(['event_id' => $event->id, 'member_id' => $member->id])
        ->assertSee('Due: $40.00')
        ->fillForm(['subscription_regular_duration' => '1'], 'pricingForm');

    // $15 entry left after the $25 credit, plus the $60 subscription itself.
    expect($component->instance()->getLiveSubscriptionTotalCents())->toBe(6000)
        ->and($component->instance()->getLiveDueTotal())->toBe(75.0);
    $component->assertSee('Due: $75.00');

    $component->callAction('checkIn', data: ['payment_method' => 'comp', 'checked_in_at' => now()])->assertHasNoActionErrors();

    $charged = Attendance::where('member_id', $member->id)->sum('amount_paid')
        + Subscription::where('member_id', $member->id)->sum('amount_paid');
    expect((float) $charged)->toBe(75.0);
});

test('the Due line adds nothing for a month the member already has covered', function () {
    $member = clearMember($this->irregular, ['subscription_eligible' => true]);
    $event = Event::factory()->create(['event_date' => now()->toDateString(), 'entry_fee' => 40, 'pool_fee' => 0]);

    $component = Livewire::test(CheckIn::class)
        ->fillForm(['event_id' => $event->id, 'member_id' => $member->id])
        ->set('pricingData.subscription_regular_duration', '1');

    Subscription::create([
        'member_id' => $member->id,
        'add_on_id' => AddOn::entry()->id,
        'covered_month' => now()->startOfMonth()->toDateString(),
        'amount_paid' => 60,
        'paid_on' => now(),
    ]);

    expect($component->instance()->getLiveSubscriptionTotalCents())->toBe(0);
});

test('a subscriber with nothing due is checked in on the click, with no dialog', function () {
    $member = clearMember($this->irregular, ['subscription_eligible' => true]);
    $event = Event::factory()->create(['event_date' => now()->toDateString(), 'entry_fee' => 20, 'pool_fee' => 0]);
    Subscription::create([
        'member_id' => $member->id,
        'add_on_id' => AddOn::entry()->id,
        'covered_month' => now()->startOfMonth()->toDateString(),
        'amount_paid' => 60,
        'paid_on' => now(),
    ]);

    Livewire::test(CheckIn::class)
        ->fillForm(['event_id' => $event->id, 'member_id' => $member->id])
        ->mountAction('checkIn');

    $attendance = Attendance::where('member_id', $member->id)->where('event_id', $event->id)->firstOrFail();
    expect($attendance->entry_covered_by)->toBe(EntryCoverageSource::RegularSubscription)
        ->and($attendance->amount_paid)->toEqual(0)
        ->and($attendance->payment_method)->toBeNull()
        ->and($attendance->checked_in_at)->not->toBeNull();
});

test('a subscriber who still owes something gets the dialog', function () {
    $member = clearMember($this->irregular, ['subscription_eligible' => true]);
    $event = Event::factory()->create(['event_date' => now()->toDateString(), 'entry_fee' => 40, 'pool_fee' => 0]);
    Subscription::create([
        'member_id' => $member->id,
        'add_on_id' => AddOn::entry()->id,
        'covered_month' => now()->startOfMonth()->toDateString(),
        'amount_paid' => 60,
        'paid_on' => now(),
    ]);

    Livewire::test(CheckIn::class)
        ->fillForm(['event_id' => $event->id, 'member_id' => $member->id])
        ->mountAction('checkIn')
        ->assertActionMounted('checkIn');

    expect(Attendance::where('member_id', $member->id)->exists())->toBeFalse();
});

test('a $0 visit that is not a subscription still gets the dialog', function () {
    $member = clearMember($this->irregular);
    $event = Event::factory()->create(['event_date' => now()->toDateString(), 'entry_fee' => 0, 'pool_fee' => 0]);

    Livewire::test(CheckIn::class)
        ->fillForm(['event_id' => $event->id, 'member_id' => $member->id])
        ->mountAction('checkIn')
        ->assertActionMounted('checkIn');

    expect(Attendance::where('member_id', $member->id)->exists())->toBeFalse();
});

test('an eligible member gets one Regular subscription picker, not a duplicate Entry one', function () {
    $member = clearMember($this->irregular, ['subscription_eligible' => true]);
    $event = Event::factory()->create(['event_date' => now()->toDateString(), 'entry_fee' => 40, 'pool_fee' => 10]);

    Livewire::test(CheckIn::class)
        ->fillForm(['event_id' => $event->id, 'member_id' => $member->id])
        ->assertSee('Regular Subscription (covers tonight)')
        ->assertSee('Pool Subscription (covers tonight)')
        ->assertDontSee('Entry Subscription (covers tonight)');
});

test('the live Due total reflects a club-configured currency, not a hardcoded dollar sign', function () {
    MembershipSetting::current()->update(['currency' => 'JPY']);
    $member = clearMember($this->irregular);
    $event = Event::factory()->create(['event_date' => now()->toDateString(), 'entry_fee' => 40, 'pool_fee' => 0]);

    Livewire::test(CheckIn::class)
        ->fillForm(['event_id' => $event->id, 'member_id' => $member->id])
        ->assertDontSee('$40.00');
});

test('add_on_ids is always seeded as a real array, never an absent key', function () {
    // Regression guard for a live bug: Alpine/Livewire's checkbox-group
    // binding (getInputValue() in livewire.js) only concats into an array
    // on the *first* click when the current bound value already
    // Array.isArray()'s true -- if add_on_ids is absent/null at that point,
    // it instead writes the click's own boolean `checked` state as the
    // whole property, which then forces every sibling checkbox sharing that
    // wire:model to render checked too. Pest's fillForm()/set() can't
    // reproduce the browser-side mechanism itself, but this at least locks
    // in the one thing that prevents it: the property must never start (or
    // reset to) a bare [].
    //
    // apply_voucher likewise: while it's absent, the browser sends the first
    // tick as an update to the whole pricingData, which skips the checkbox's
    // afterStateUpdated() and left the suggested voucher amount empty.
    // voucher_payer_id too: unseeded, picking another member's balance never
    // re-suggested the amount, so the visit still asked for a payment method.
    $freshComponent = Livewire::test(CheckIn::class);
    expect($freshComponent->instance()->pricingData)->toBe(['add_on_ids' => [], 'apply_voucher' => false, 'voucher_payer_id' => null, 'own_voucher_amount' => null]);

    $member = clearMember($this->irregular);
    $event = Event::factory()->create(['event_date' => now()->toDateString(), 'entry_fee' => 20, 'pool_fee' => 0]);

    $component = Livewire::test(CheckIn::class)
        ->fillForm(['event_id' => $event->id, 'member_id' => $member->id]);

    expect($component->instance()->pricingData)->toBe(['add_on_ids' => [], 'apply_voucher' => false, 'voucher_payer_id' => null, 'own_voucher_amount' => null]);
});

test('pricingData resets when the member changes', function () {
    $member = clearMember($this->irregular, ['subscription_eligible' => true]);
    $otherMember = clearMember($this->irregular, ['username' => 'someone-else']);
    $event = Event::factory()->create(['event_date' => now()->toDateString(), 'entry_fee' => 40, 'pool_fee' => 0]);

    $component = Livewire::test(CheckIn::class)
        ->fillForm(['event_id' => $event->id, 'member_id' => $member->id])
        ->fillForm(['subscription_regular_duration' => '1'], 'pricingForm');

    expect($component->instance()->pricingData['subscription_regular_duration'] ?? null)->toBe('1');

    $component->set('data.member_id', $otherMember->id);

    // Not a bare [] -- add_on_ids must always reset as a real array, never
    // an absent key, or the very next add-on click corrupts it to a scalar
    // via Alpine/Livewire's checkbox-group binding (see the property's own
    // comment in CheckIn.php).
    expect($component->instance()->pricingData)->toBe(['add_on_ids' => [], 'apply_voucher' => false, 'voucher_payer_id' => null, 'own_voucher_amount' => null]);
});

test('pricingData resets when the event changes', function () {
    $member = clearMember($this->irregular, ['subscription_eligible' => true]);
    $event = Event::factory()->create(['event_date' => now()->toDateString(), 'entry_fee' => 40, 'pool_fee' => 0]);
    $otherEvent = Event::factory()->create(['event_date' => now()->toDateString(), 'entry_fee' => 20, 'pool_fee' => 0]);

    $component = Livewire::test(CheckIn::class)
        ->fillForm(['event_id' => $event->id, 'member_id' => $member->id])
        ->fillForm(['subscription_regular_duration' => '1'], 'pricingForm');

    expect($component->instance()->pricingData['subscription_regular_duration'] ?? null)->toBe('1');

    $component->set('data.event_id', $otherEvent->id);

    // Not a bare [] -- add_on_ids must always reset as a real array, never
    // an absent key, or the very next add-on click corrupts it to a scalar
    // via Alpine/Livewire's checkbox-group binding (see the property's own
    // comment in CheckIn.php).
    expect($component->instance()->pricingData)->toBe(['add_on_ids' => [], 'apply_voucher' => false, 'voucher_payer_id' => null, 'own_voucher_amount' => null]);
});

test('pricingData resets after a successful check-in', function () {
    $member = clearMember($this->irregular);
    $event = Event::factory()->create(['event_date' => now()->toDateString(), 'entry_fee' => 40, 'pool_fee' => 0]);
    Voucher::factory()->for($member)->create(['amount' => 10, 'recorded_by' => $this->user->id]);

    $component = Livewire::test(CheckIn::class)
        ->fillForm(['event_id' => $event->id, 'member_id' => $member->id])
        ->fillForm(['apply_voucher' => true, 'voucher_amount' => 10, 'voucher_reason' => 'test'], 'pricingForm')
        ->callAction('checkIn', data: ['payment_method' => 'comp', 'checked_in_at' => now()])
        ->assertHasNoActionErrors();

    // Not a bare [] -- add_on_ids must always reset as a real array, never
    // an absent key, or the very next add-on click corrupts it to a scalar
    // via Alpine/Livewire's checkbox-group binding (see the property's own
    // comment in CheckIn.php).
    expect($component->instance()->pricingData)->toBe(['add_on_ids' => [], 'apply_voucher' => false, 'voucher_payer_id' => null, 'own_voucher_amount' => null]);
});

test('the action-modals placeholder renders even with no event selected, so action clicks actually show a modal', function () {
    // Regression test: Filament's own page layout skips <x-filament-actions::modals />
    // for any HasTable page, assuming the table's own view provides it instead. This
    // page's table only renders inside "@if ($event)", so with no event selected,
    // neither copy existed anywhere in the HTML -- every action (Open Box, checkIn, ...)
    // would mount successfully server-side but never visibly show a modal, since nothing
    // was listening for the open-modal event client-side. See check-in.blade.php's own
    // unconditional <x-filament-actions::modals /> near the top for the fix.
    $html = Livewire::test(CheckIn::class)->html();

    expect($html)->toContain('wire:partial="action-modals"');
});

test('member status shows immediately once a member is selected, with no event picked', function () {
    $member = clearMember($this->irregular, [
        'is_banned' => true,
        'ban_reason' => 'Banned reason',
        'on_watchlist' => true,
        'watchlist_reason' => 'Watchlist reason',
    ]);

    Livewire::test(CheckIn::class)
        ->fillForm(['member_id' => $member->id])
        ->assertSee($member->displayName())
        ->assertSee('Banned')
        ->assertSee('On watchlist')
        ->assertSee('Watchlist reason')
        ->assertSee('Not yet subscription-eligible');
});

test('the check-in desk display name setting controls what the member header shows', function () {
    MembershipSetting::current()->update(['checkin_display_name_field' => 'username']);
    $member = clearMember($this->irregular, ['username' => 'jsmith99', 'preferred_name' => 'Johnny']);

    Livewire::test(CheckIn::class)
        ->fillForm(['member_id' => $member->id])
        ->assertSee('jsmith99')
        ->assertDontSee('Johnny');
});

test('a deceased member shows a status flag with no event picked', function () {
    $member = clearMember($this->irregular, ['is_deceased' => true]);

    Livewire::test(CheckIn::class)
        ->fillForm(['member_id' => $member->id])
        ->assertSee('Deceased');
});

test('the watchlist reason on the member status card is hidden from a door volunteer', function () {
    $member = clearMember($this->irregular, ['on_watchlist' => true, 'watchlist_reason' => 'See manager first']);
    $door = User::factory()->create(['active' => true, 'role' => Role::Door]);
    $this->actingAs($door);

    Livewire::test(CheckIn::class)
        ->fillForm(['member_id' => $member->id])
        ->assertSee('On watchlist')
        ->assertDontSee('See manager first');
});

test('a member on watchlist probation is flagged at the desk without changing the admit decision', function () {
    MembershipSetting::current()->update(['watchlist_probation_days' => 30]);
    $member = clearMember($this->irregular, ['watchlist_probation_start' => today()]);
    $this->actingAs(User::factory()->create(['active' => true, 'role' => Role::Door]));

    Livewire::test(CheckIn::class)
        ->fillForm(['member_id' => $member->id])
        ->assertSee('Recently off watchlist')
        ->assertDontSee('Acknowledge before admitting');
});

test('the status line reads "Ready to admit" for a clear member at an event', function () {
    $member = clearMember($this->irregular);
    $event = Event::factory()->create(['event_date' => now()->toDateString(), 'entry_fee' => 20, 'pool_fee' => 0]);

    Livewire::test(CheckIn::class)
        ->fillForm(['member_id' => $member->id, 'event_id' => $event->id])
        ->assertSee('Ready to admit');
});

test('the status line reads "Under 21 — mark hand, no alcohol" for an under-21 member at an event', function () {
    $member = clearMember($this->irregular, ['dob' => now()->subYears(19)->toDateString()]);
    $event = Event::factory()->create(['event_date' => now()->toDateString(), 'entry_fee' => 20, 'pool_fee' => 0]);

    Livewire::test(CheckIn::class)
        ->fillForm(['member_id' => $member->id, 'event_id' => $event->id])
        ->assertSee('Under 21 — mark hand, no alcohol')
        ->assertDontSee('Check ID');
});

test('the status line reflects a club-configured alcohol flag age, not a hardcoded 21', function () {
    MembershipSetting::current()->update(['alcohol_flag_age' => 25]);
    $member = clearMember($this->irregular, ['dob' => now()->subYears(23)->toDateString()]);
    $event = Event::factory()->create(['event_date' => now()->toDateString(), 'entry_fee' => 20, 'pool_fee' => 0]);

    Livewire::test(CheckIn::class)
        ->fillForm(['member_id' => $member->id, 'event_id' => $event->id])
        ->assertSee('Under 25 — mark hand, no alcohol');
});

test('the under-21 headline says it once, without the same flag listed under it', function () {
    $member = clearMember($this->irregular, ['dob' => now()->subYears(19)->toDateString()]);
    $event = Event::factory()->create(['event_date' => now()->toDateString(), 'entry_fee' => 20, 'pool_fee' => 0]);

    expect(Livewire::test(CheckIn::class)
        ->fillForm(['member_id' => $member->id, 'event_id' => $event->id])
        ->instance()->statusStrip())
        ->headline->toBe('Under 21 — mark hand, no alcohol')
        ->flags->toBe([]);
});

test('the under-21 flag is listed even when a watchlist outcome outranks it', function () {
    $member = clearMember($this->irregular, ['dob' => now()->subYears(19)->toDateString(), 'on_watchlist' => true, 'watchlist_reason' => 'x']);
    $event = Event::factory()->create(['event_date' => now()->toDateString(), 'entry_fee' => 20, 'pool_fee' => 0]);

    Livewire::test(CheckIn::class)
        ->fillForm(['member_id' => $member->id, 'event_id' => $event->id])
        ->assertSee('Acknowledge before admitting')
        ->assertSee('Under 21 — mark hand, no alcohol');
});

test('before an event is picked, an under-21 member gets the amber under-21 bar, not "No flags yet"', function () {
    $member = clearMember($this->irregular, ['dob' => now()->subYears(19)->toDateString()]);

    expect(Livewire::test(CheckIn::class)
        ->fillForm(['member_id' => $member->id])
        ->instance()->statusStrip())
        ->tone->toBe('check')
        ->headline->toBe('Under 21 — mark hand, no alcohol')
        ->flags->toBe([]);
});

test('before an event is picked, a member under the age of majority gets the red bar', function () {
    $member = clearMember($this->irregular, ['dob' => now()->subYears(16)->toDateString()]);

    expect(Livewire::test(CheckIn::class)
        ->fillForm(['member_id' => $member->id])
        ->instance()->statusStrip())
        ->tone->toBe('stop')
        ->headline->toBe('Do not admit');
});

test('the under-21 flag is absent for a member over 21 or with no dob on file', function (?int $years) {
    $member = clearMember($this->irregular, ['dob' => $years ? now()->subYears($years)->toDateString() : null]);

    Livewire::test(CheckIn::class)
        ->fillForm(['member_id' => $member->id])
        ->assertDontSee('mark hand, no alcohol');
})->with([30, null]);

test('the status line refreshes when the selected member changes, without any other action', function () {
    $clear = clearMember($this->irregular);
    $banned = clearMember($this->irregular, ['username' => 'banned-one', 'is_banned' => true, 'ban_reason' => 'x']);

    $component = Livewire::test(CheckIn::class)->set('data.member_id', $clear->id);
    $component->assertSee('No flags yet')->assertDontSee('Do not admit');

    // Just the member select changing -- no event picked, no check-in.
    $component->set('data.member_id', $banned->id);
    $component->assertSee('Do not admit')->assertDontSee('No flags yet');

    // The strip's wire:key must move with the member, or morphdom leaves the
    // previous verdict on screen (the bug this guards).
    expect($component->html())->toContain('status-strip-'.$banned->id.'-');
});

test('picking a member looks up the selected member and event once per request, not once per call', function () {
    $member = clearMember($this->irregular);
    $event = Event::factory()->create(['event_date' => today()->toDateString(), 'entry_fee' => 20]);
    $component = Livewire::test(CheckIn::class)->set('data.event_id', $event->id);

    $lookups = ['members' => 0, 'events' => 0];
    DB::listen(function ($query) use (&$lookups): void {
        foreach (array_keys($lookups) as $table) {
            if (str_starts_with($query->sql, "select * from \"{$table}\" where \"{$table}\".\"id\" = ?")) {
                $lookups[$table]++;
            }
        }
    });

    $component->set('data.member_id', $member->id)->assertSee($member->displayName());

    // Was ~25 member and ~23 event lookups per pick before the per-request cache.
    expect($lookups['members'])->toBeLessThanOrEqual(2)
        ->and($lookups['events'])->toBeLessThanOrEqual(2);
});

test('the status line headline uses the contrast-safe text colour for its tone, not the -600 border shade', function () {
    $clear = clearMember($this->irregular);
    $banned = clearMember($this->irregular, ['username' => 'banned-one', 'is_banned' => true, 'ban_reason' => 'x']);

    $component = Livewire::test(CheckIn::class)->set('data.member_id', $clear->id);
    expect($component->html())->toContain('class="desk-text-go text-base"')
        ->not->toContain('color: var(--success-600');

    $component->set('data.member_id', $banned->id);
    expect($component->html())->toContain('class="desk-text-stop text-base"')
        ->not->toContain('color: var(--danger-600');
});

test('the status line headline starts with an icon, so the verdict never rests on colour alone', function () {
    $clear = clearMember($this->irregular);
    $banned = clearMember($this->irregular, ['username' => 'banned-one', 'is_banned' => true, 'ban_reason' => 'x']);
    $headlineIcon = fn (string $tone): string => '/<p class="desk-text-'.$tone.' text-base"[^>]*>\s*<svg/';

    $component = Livewire::test(CheckIn::class)->set('data.member_id', $clear->id);
    expect($component->html())->toMatch($headlineIcon('go'));

    $component->set('data.member_id', $banned->id);
    expect($component->html())->toMatch($headlineIcon('stop'));
});

test('the save and promote action is visible for an incomplete Prospective member, with no event picked', function () {
    $member = clearMember($this->prospective, ['first_name' => null, 'last_name' => null, 'email' => null]);

    Livewire::test(CheckIn::class)
        ->fillForm(['member_id' => $member->id])
        ->assertActionVisible('saveAndPromote');
});

test('the buy subscription action is visible once a member is subscription-eligible, with no event picked', function () {
    $member = clearMember($this->irregular, ['subscription_eligible' => true]);

    Livewire::test(CheckIn::class)
        ->fillForm(['member_id' => $member->id])
        ->assertActionVisible('purchaseSubscription');
});

test('the buy subscription action is hidden for a member who is not yet subscription-eligible', function () {
    $member = clearMember($this->irregular, ['subscription_eligible' => false]);

    Livewire::test(CheckIn::class)
        ->fillForm(['member_id' => $member->id])
        ->assertActionHidden('purchaseSubscription');
});

test('buying a subscription standalone creates a real subscription immediately, independent of any event', function () {
    $member = clearMember($this->irregular, ['subscription_eligible' => true]);

    Livewire::test(CheckIn::class)
        ->fillForm(['member_id' => $member->id])
        ->callAction('purchaseSubscription', data: [
            'add_on_id' => $this->entry->id,
            'desired_start' => now()->startOfMonth(),
            'duration_months' => '1',
            'payment_method' => 'comp',
        ])
        ->assertHasNoActionErrors();

    $subscription = Subscription::where('member_id', $member->id)->where('add_on_id', $this->entry->id)->firstOrFail();
    expect($subscription->amount_paid)->toEqual(60)
        ->and($subscription->recorded_by)->toBe($this->user->id)
        ->and($subscription->payment_method)->toBe('comp');
});

test('the Due line reflects a standalone subscription sold in the same request', function () {
    // The live price is cached per render; this guards the reset that keeps
    // an action which changes what's owed (without touching the payment
    // options) from leaving a stale Due line behind.
    $member = clearMember($this->irregular, ['subscription_eligible' => true]);
    $event = Event::factory()->create(['event_date' => today()->toDateString(), 'entry_fee' => 40]);

    Livewire::test(CheckIn::class)
        ->fillForm(['member_id' => $member->id, 'event_id' => $event->id])
        ->assertSee('Due: $40.00')
        ->callAction('purchaseSubscription', data: [
            'add_on_id' => $this->entry->id,
            'desired_start' => now()->startOfMonth(),
            'duration_months' => '1',
            'payment_method' => 'comp',
        ])
        ->assertHasNoActionErrors()
        ->assertSee('Due: $15.00');
});

test('a render prices the selection once, not once per field that shows it', function () {
    $member = clearMember($this->irregular);
    $event = Event::factory()->create(['event_date' => today()->toDateString(), 'entry_fee' => 20]);
    $component = Livewire::test(CheckIn::class)->set('data.event_id', $event->id);

    // Was 3 per render: the Due line, the voucher toggle, the voucher amount.
    $this->partialMock(PricingService::class, fn ($mock) => $mock->shouldReceive('previewWithSelections')->once()->passthru());

    $component->set('data.member_id', $member->id)->assertSee('Due: $20.00');
});

test('a door volunteer can also buy a subscription standalone', function () {
    $door = User::factory()->create(['active' => true, 'role' => Role::Door]);
    $this->actingAs($door);

    $member = clearMember($this->irregular, ['subscription_eligible' => true]);

    Livewire::test(CheckIn::class)
        ->fillForm(['member_id' => $member->id])
        ->callAction('purchaseSubscription', data: [
            'add_on_id' => $this->entry->id,
            'desired_start' => now()->startOfMonth(),
            'duration_months' => '1',
            'payment_method' => 'comp',
        ])
        ->assertHasNoActionErrors();

    expect(Subscription::where('member_id', $member->id)->exists())->toBeTrue();
});

test('buying a pool subscription standalone is rejected once pool_enabled is off, even via a forged plan_type', function () {
    MembershipSetting::current()->update(['pool_enabled' => false]);
    $member = clearMember($this->irregular, ['subscription_eligible' => true]);

    // purchaseSubscriptionAction itself stays visible (a member could still
    // buy Regular) -- only the plan_type Select's own options are filtered.
    // A forged 'pool' value must still be rejected server-side by the
    // closure's own abort_unless(). Livewire's test harness converts the
    // resulting HttpException into a response rather than re-throwing it,
    // so the DB state -- not a caught exception -- is what proves the fix.
    Livewire::test(CheckIn::class)
        ->fillForm(['member_id' => $member->id])
        ->callAction('purchaseSubscription', data: [
            'add_on_id' => $this->pool->id,
            'desired_start' => now()->startOfMonth(),
            'duration_months' => '1',
            'payment_method' => 'comp',
        ]);

    expect(Subscription::where('member_id', $member->id)->where('add_on_id', $this->pool->id)->exists())->toBeFalse();
});

test('buying a pool day pass is rejected once pool_enabled is off, even via a forged action call', function () {
    MembershipSetting::current()->update(['pool_enabled' => false]);
    $member = clearMember($this->irregular);
    $event = Event::factory()->create(['event_date' => now()->toDateString(), 'pool_fee' => 15]);

    // purchaseAddOnDayPassAction is hidden when disabled -- callAction()
    // would refuse to call a hidden action itself (asserts visibility as a
    // test-authoring nicety, not a security boundary), so mountAction()/
    // callMountedAction() skip that assertion, the same way a forged
    // Livewire request would, proving the closure's own abort_unless is
    // what actually stops this.
    Livewire::test(CheckIn::class)
        ->fillForm(['member_id' => $member->id])
        ->mountAction('purchaseAddOnDayPass')
        ->fillForm(['event_id' => $event->id, 'payment_method' => 'comp'])
        ->callMountedAction();

    expect(AddOnDayPass::where('member_id', $member->id)->exists())->toBeFalse();
});

test('a forged pool subscription selection at check-in is silently ignored once pool_enabled is off', function () {
    MembershipSetting::current()->update(['pool_enabled' => false]);
    $member = clearMember($this->irregular, ['subscription_eligible' => true]);
    $event = Event::factory()->create(['event_date' => now()->toDateString(), 'entry_fee' => 20, 'pool_fee' => 15]);

    Livewire::test(CheckIn::class)
        ->fillForm(['event_id' => $event->id, 'member_id' => $member->id])
        ->set("pricingData.subscription_addon_{$this->pool->id}_duration", '1')
        ->callAction('checkIn', data: ['payment_method' => 'comp', 'checked_in_at' => now()])
        ->assertHasNoActionErrors();

    expect(Subscription::where('member_id', $member->id)->where('add_on_id', $this->pool->id)->exists())->toBeFalse();

    $attendance = Attendance::where('member_id', $member->id)->where('event_id', $event->id)->firstOrFail();
    // pool_enabled only stops NEW Pool commitments -- the event still has a
    // nonzero pool_fee, so it's still priced (and uncovered, since no
    // subscription/day-pass exists) exactly as before Pool was an add-on.
    expect(poolAddOnRow($attendance)->coverage)->toEqual(0)
        ->and($attendance->amount_paid)->toEqual(35); // 20 entry + 15 pool, unbought
});

test('a member with a real, pre-existing pool subscription still gets pool coverage after pool_enabled is turned off', function () {
    $member = clearMember($this->irregular);
    $event = Event::factory()->create(['event_date' => now()->toDateString(), 'entry_fee' => 0, 'pool_fee' => 15]);
    $member->subscriptions()->create([
        'add_on_id' => $this->pool->id,
        'covered_month' => now()->startOfMonth(),
        'amount_paid' => 15,
    ]);

    MembershipSetting::current()->update(['pool_enabled' => false]);

    Livewire::test(CheckIn::class)
        ->fillForm(['event_id' => $event->id, 'member_id' => $member->id])
        ->callAction('checkIn', data: ['payment_method' => 'comp', 'checked_in_at' => now()])
        ->assertHasNoActionErrors();

    $attendance = Attendance::where('member_id', $member->id)->where('event_id', $event->id)->firstOrFail();
    expect(poolAddOnRow($attendance)->covered_by)->toBe(AddOnCoverageSource::Subscription)
        ->and($attendance->amount_paid)->toEqual(0);
});

test('buying a subscription standalone, then checking in that night, shows the entry as already covered', function () {
    $member = clearMember($this->irregular, ['subscription_eligible' => true]);
    $event = Event::factory()->create(['event_date' => now()->toDateString(), 'entry_fee' => 40, 'pool_fee' => 0]);

    $component = Livewire::test(CheckIn::class)
        ->fillForm(['member_id' => $member->id])
        ->callAction('purchaseSubscription', data: [
            'add_on_id' => $this->entry->id,
            'desired_start' => now()->startOfMonth(),
            'duration_months' => '1',
            'payment_method' => 'comp',
        ])
        ->assertHasNoActionErrors();

    $component->fillForm(['event_id' => $event->id]);

    expect($component->instance()->getPriceBreakdown()->amountPaidCents)->toBe(1500);

    $component->callAction('checkIn', data: ['payment_method' => 'comp', 'checked_in_at' => now()])
        ->assertHasNoActionErrors();

    expect(Subscription::where('member_id', $member->id)->count())->toBe(1);

    $attendance = Attendance::where('member_id', $member->id)->where('event_id', $event->id)->firstOrFail();
    expect($attendance->entry_covered_by)->toBe(EntryCoverageSource::RegularSubscription)
        ->and($attendance->amount_paid)->toEqual(15.0);
});

test('a 1-month subscription purchase at check-in is priced as of today, not the event\'s date', function () {
    // Regression: checkInAction's subscription loop used to price the 1-month case
    // off the event's date (Plan::currentFor($planType, $event->event_date))
    // instead of today, unlike SubscriptionBundleService::purchase(), which
    // is explicitly always priced as of today since it's a payment happening
    // now regardless of which (possibly future, door-prepay) event is
    // selected.
    // A later price takes effect before the event, so pricing off the
    // event's date would charge 90, not today's 75.
    Plan::create(['add_on_id' => $this->entry->id, 'price' => 75, 'credit' => 25, 'effective_from' => now()->toDateString()]);
    Plan::create(['add_on_id' => $this->entry->id, 'price' => 90, 'credit' => 25, 'effective_from' => now()->addMonth()->toDateString()]);

    $member = clearMember($this->irregular, ['subscription_eligible' => true]);
    $event = Event::factory()->create(['event_date' => now()->addMonths(2)->toDateString(), 'entry_fee' => 40, 'pool_fee' => 0, 'door_prepay_enabled' => true]);

    Livewire::test(CheckIn::class)
        ->fillForm(['event_id' => $event->id, 'member_id' => $member->id])
        ->fillForm(['subscription_regular_duration' => '1'], 'pricingForm')
        ->callAction('checkIn', data: ['payment_method' => 'comp', 'checked_in_at' => now()])
        ->assertHasNoActionErrors();

    $subscription = Subscription::where('member_id', $member->id)->where('add_on_id', $this->entry->id)->firstOrFail();
    expect($subscription->amount_paid)->toEqual(75.0);
});

test('checking in a clear member creates a priced attendance row', function () {
    $member = clearMember($this->irregular);
    $event = Event::factory()->create(['event_date' => now()->toDateString(), 'entry_fee' => 40, 'pool_fee' => 0]);
    $register = Register::factory()->create();
    app(RegisterShiftService::class)->openShift($register, $this->user, 0);

    Livewire::test(CheckIn::class)
        ->set('registerId', $register->id)
        ->fillForm(['event_id' => $event->id, 'member_id' => $member->id])
        ->callAction('checkIn', data: [
            'checked_in_at' => now(),
            'payment_method' => 'cash',
        ])
        ->assertHasNoActionErrors();

    $attendance = Attendance::where('member_id', $member->id)->where('event_id', $event->id)->firstOrFail();

    expect($attendance->entry_fee)->toEqual(40)
        ->and($attendance->amount_paid)->toEqual(40)
        ->and($attendance->payment_method)->toBe('cash')
        ->and($attendance->checked_in_by)->toBe($this->user->id)
        ->and($attendance->checked_in_at)->not->toBeNull();
});

test('a banned member cannot be checked in', function () {
    $member = clearMember($this->irregular, ['is_banned' => true, 'ban_reason' => 'Banned reason']);
    $event = Event::factory()->create(['event_date' => now()->toDateString()]);

    Livewire::test(CheckIn::class)
        ->fillForm(['event_id' => $event->id, 'member_id' => $member->id])
        ->assertActionHidden('checkIn');

    expect(Attendance::where('member_id', $member->id)->where('event_id', $event->id)->exists())->toBeFalse();
});

test('a deceased member cannot be checked in', function () {
    $member = clearMember($this->irregular, ['is_deceased' => true]);
    $event = Event::factory()->create(['event_date' => now()->toDateString()]);

    Livewire::test(CheckIn::class)
        ->fillForm(['event_id' => $event->id, 'member_id' => $member->id])
        ->assertActionHidden('checkIn');

    expect(Attendance::where('member_id', $member->id)->where('event_id', $event->id)->exists())->toBeFalse();
});

test('a banned member with a granted exception can check in after acknowledging the warning', function () {
    $member = clearMember($this->irregular, ['is_banned' => true, 'ban_reason' => 'Banned reason']);
    $event = Event::factory()->create(['event_date' => now()->toDateString(), 'entry_fee' => 20]);
    BanException::factory()->create(['member_id' => $member->id, 'event_id' => $event->id]);

    Livewire::test(CheckIn::class)
        ->fillForm(['event_id' => $event->id, 'member_id' => $member->id])
        ->callAction('checkIn', data: [
            'payment_method' => 'comp',
            'checked_in_at' => now(),
        ])
        ->assertHasActionErrors(['acknowledged']);

    expect(Attendance::where('member_id', $member->id)->exists())->toBeFalse();

    Livewire::test(CheckIn::class)
        ->fillForm(['event_id' => $event->id, 'member_id' => $member->id])
        ->callAction('checkIn', data: [
            'payment_method' => 'comp',
            'acknowledged' => true,
            'checked_in_at' => now(),
        ])
        ->assertHasNoActionErrors();

    expect(Attendance::where('member_id', $member->id)->where('event_id', $event->id)->exists())->toBeTrue();
});

test('a banned member without a granted exception for this event is still fully blocked', function () {
    $member = clearMember($this->irregular, ['is_banned' => true, 'ban_reason' => 'Banned reason']);
    $event = Event::factory()->create(['event_date' => now()->toDateString()]);
    $otherEvent = Event::factory()->create(['event_date' => '2026-08-01']);
    BanException::factory()->create(['member_id' => $member->id, 'event_id' => $otherEvent->id]);

    Livewire::test(CheckIn::class)
        ->fillForm(['event_id' => $event->id, 'member_id' => $member->id])
        ->assertActionHidden('checkIn');

    expect(Attendance::where('member_id', $member->id)->where('event_id', $event->id)->exists())->toBeFalse();
});

test('a watchlisted member requires acknowledgement before checking in, and the reason is role-gated', function () {
    $member = clearMember($this->irregular, ['on_watchlist' => true, 'watchlist_reason' => 'See manager first']);
    $event = Event::factory()->create(['event_date' => now()->toDateString(), 'entry_fee' => 20]);

    Livewire::test(CheckIn::class)
        ->fillForm(['event_id' => $event->id, 'member_id' => $member->id])
        ->callAction('checkIn', data: [
            'payment_method' => 'comp',
            'checked_in_at' => now(),
        ])
        ->assertHasActionErrors(['acknowledged']);

    expect(Attendance::where('member_id', $member->id)->exists())->toBeFalse();

    Livewire::test(CheckIn::class)
        ->fillForm(['event_id' => $event->id, 'member_id' => $member->id])
        ->callAction('checkIn', data: [
            'payment_method' => 'comp',
            'acknowledged' => true,
            'checked_in_at' => now(),
        ])
        ->assertHasNoActionErrors();

    expect(Attendance::where('member_id', $member->id)->exists())->toBeTrue();
});

test('the watchlist reason is visible to a manager but hidden from a door volunteer', function () {
    $member = clearMember($this->irregular, ['on_watchlist' => true, 'watchlist_reason' => 'See manager first']);
    $event = Event::factory()->create(['event_date' => now()->toDateString()]);

    $this->actingAs($this->user);
    $managerInstance = Livewire::test(CheckIn::class)
        ->fillForm(['event_id' => $event->id, 'member_id' => $member->id]);
    expect($managerInstance->instance()->canSeeReason())->toBeTrue();

    $door = User::factory()->create(['active' => true, 'role' => Role::Door]);
    $this->actingAs($door);
    $doorInstance = Livewire::test(CheckIn::class)
        ->fillForm(['event_id' => $event->id, 'member_id' => $member->id]);
    expect($doorInstance->instance()->canSeeReason())->toBeFalse();
});

test('a prospective member with incomplete identity must be captured before checking in', function () {
    $member = clearMember($this->prospective, ['first_name' => null, 'last_name' => null, 'email' => null]);
    $event = Event::factory()->create(['event_date' => now()->toDateString(), 'entry_fee' => 20]);

    Livewire::test(CheckIn::class)
        ->fillForm(['event_id' => $event->id, 'member_id' => $member->id])
        ->assertActionHidden('checkIn')
        ->assertActionVisible('saveAndPromote')
        ->callAction('saveAndPromote', data: [
            'preferred_name' => 'Newb',
            'first_name' => 'New',
            'last_name' => 'Member',
            'email' => 'new@example.com',
        ])
        ->assertHasNoActionErrors()
        ->assertActionVisible('checkIn')
        ->callAction('checkIn', data: [
            'payment_method' => 'comp',
            'checked_in_at' => now(),
        ])
        ->assertHasNoActionErrors();

    $member->refresh();
    expect($member->category_id)->toBe($this->irregular->id)
        ->and($member->first_name)->toBe('New')
        ->and($member->preferred_name)->toBe('Newb')
        ->and(Attendance::where('member_id', $member->id)->exists())->toBeTrue();
});

test('a member missing paperwork must be captured before checking in', function () {
    $member = clearMember($this->irregular, ['missing_paperwork' => true]);
    $event = Event::factory()->create(['event_date' => now()->toDateString(), 'entry_fee' => 20]);

    Livewire::test(CheckIn::class)
        ->fillForm(['event_id' => $event->id, 'member_id' => $member->id])
        ->assertActionHidden('checkIn')
        ->assertActionVisible('confirmPaperwork')
        ->callAction('confirmPaperwork', data: ['preferred_name' => 'Pat'])
        ->assertHasNoActionErrors()
        ->assertActionVisible('checkIn')
        ->callAction('checkIn', data: [
            'payment_method' => 'comp',
            'checked_in_at' => now(),
        ])
        ->assertHasNoActionErrors();

    $member->refresh();
    expect($member->missing_paperwork)->toBeFalse()
        ->and(Attendance::where('member_id', $member->id)->exists())->toBeTrue();
});

test('the desk identity forms record bulk-email consent', function () {
    $prospect = clearMember($this->prospective, ['first_name' => null, 'email_opt_in' => false]);
    $paperwork = clearMember($this->irregular, ['missing_paperwork' => true, 'email_opt_in' => true]);
    $sponsor = returningMember($this->irregular);
    $event = Event::factory()->create(['event_date' => now()->toDateString(), 'entry_fee' => 20]);

    Livewire::test(CheckIn::class)
        ->fillForm(['event_id' => $event->id, 'member_id' => $prospect->id])
        ->callAction('saveAndPromote', data: [
            'preferred_name' => 'Newb',
            'first_name' => 'New',
            'last_name' => 'Member',
            'email' => 'new@example.com',
            'email_opt_in' => true,
        ])
        ->assertHasNoActionErrors()
        ->fillForm(['member_id' => $paperwork->id])
        ->mountAction('confirmPaperwork')
        ->assertActionDataSet(['email_opt_in' => true])
        ->setActionData(['preferred_name' => 'Pat', 'email_opt_in' => false])
        ->callMountedAction()
        ->assertHasNoActionErrors()
        ->fillForm(['member_id' => $sponsor->id])
        ->callAction('checkIn', data: ['payment_method' => 'comp', 'checked_in_at' => now()])
        ->callAction('registerGuest', data: [
            'username' => 'optinguest',
            'preferred_name' => 'Opt',
            'first_name' => 'Opt',
            'last_name' => 'In',
            'email' => 'opt.in@example.com',
            'email_opt_in' => true,
        ])
        ->assertHasNoActionErrors();

    expect($prospect->fresh()->email_opt_in)->toBeTrue()
        ->and($paperwork->fresh()->email_opt_in)->toBeFalse()
        ->and(Member::where('username', 'optinguest')->value('email_opt_in'))->toBeTrue();
});

test('the status line names missing paperwork, not sign-up, when that is the only gap', function () {
    $member = clearMember($this->irregular, ['missing_paperwork' => true]);
    $event = Event::factory()->create(['event_date' => now()->toDateString(), 'entry_fee' => 20]);

    Livewire::test(CheckIn::class)
        ->fillForm(['event_id' => $event->id, 'member_id' => $member->id])
        ->assertSee('Record new paperwork to admit')
        ->assertDontSee('Finish sign-up to admit')
        ->assertDontSee('Paperwork not confirmed');
});

test('the status line still asks for sign-up when a Prospective is also missing paperwork', function () {
    $member = clearMember($this->prospective, ['first_name' => null, 'missing_paperwork' => true]);
    $event = Event::factory()->create(['event_date' => now()->toDateString(), 'entry_fee' => 20]);

    Livewire::test(CheckIn::class)
        ->fillForm(['event_id' => $event->id, 'member_id' => $member->id])
        ->assertSee('Finish sign-up to admit')
        ->assertDontSee('Record new paperwork to admit');
});

test('confirmPaperwork is hidden once paperwork is already on file', function () {
    $member = clearMember($this->irregular, ['missing_paperwork' => false]);

    Livewire::test(CheckIn::class)
        ->fillForm(['member_id' => $member->id])
        ->assertActionHidden('confirmPaperwork');
});

test('the "appears to be under" checkbox label reflects a club-configured alcohol flag age', function () {
    MembershipSetting::current()->update(['alcohol_flag_age' => 19]);
    $member = clearMember($this->prospective, ['first_name' => null]);

    Livewire::test(CheckIn::class)
        ->fillForm(['member_id' => $member->id])
        ->mountAction('saveAndPromote')
        ->assertSchemaComponentExists(
            'appears_under_21',
            checkComponentUsing: fn ($component) => $component->getLabel() === 'Appears to be under 19'
        );
});

test('save and promote requires dob once "appears to be under 21" is checked', function () {
    $member = clearMember($this->prospective, ['first_name' => null, 'last_name' => null, 'email' => null]);

    Livewire::test(CheckIn::class)
        ->fillForm(['member_id' => $member->id])
        ->callAction('saveAndPromote', data: [
            'preferred_name' => 'Newb',
            'first_name' => 'New',
            'last_name' => 'Member',
            'email' => 'new@example.com',
            'appears_under_21' => true,
        ])
        ->assertHasActionErrors(['dob']);

    expect($member->fresh()->category_id)->toBe($this->prospective->id);
});

test('save and promote captures dob when "appears to be under 21" is checked and dob provided', function () {
    $member = clearMember($this->prospective, ['first_name' => null, 'last_name' => null, 'email' => null, 'dob' => null]);

    Livewire::test(CheckIn::class)
        ->fillForm(['member_id' => $member->id])
        ->callAction('saveAndPromote', data: [
            'preferred_name' => 'Newb',
            'first_name' => 'New',
            'last_name' => 'Member',
            'email' => 'new@example.com',
            'appears_under_21' => true,
            'dob' => '2010-01-01',
        ])
        ->assertHasNoActionErrors();

    expect($member->fresh()->dob->toDateString())->toBe('2010-01-01');
});

test('save and promote does not require dob when "appears to be under 21" is left unchecked', function () {
    $member = clearMember($this->prospective, ['first_name' => null, 'last_name' => null, 'email' => null]);

    Livewire::test(CheckIn::class)
        ->fillForm(['member_id' => $member->id])
        ->callAction('saveAndPromote', data: [
            'preferred_name' => 'Newb',
            'first_name' => 'New',
            'last_name' => 'Member',
            'email' => 'new@example.com',
        ])
        ->assertHasNoActionErrors();
});

test('after save and promote the member card shows Irregular straight away, without a reload', function () {
    $member = clearMember($this->prospective, ['first_name' => null, 'last_name' => null, 'email' => null]);

    Livewire::test(CheckIn::class)
        ->fillForm(['member_id' => $member->id])
        ->assertSeeHtml('<p class="text-sm text-gray-500">Prospective</p>')
        ->callAction('saveAndPromote', data: [
            'preferred_name' => 'Newb',
            'first_name' => 'New',
            'last_name' => 'Member',
            'email' => 'new@example.com',
        ])
        ->assertHasNoActionErrors()
        ->assertSeeHtml('<p class="text-sm text-gray-500">Irregular</p>')
        ->assertDontSeeHtml('<p class="text-sm text-gray-500">Prospective</p>');
});

test('save and promote requires an email by default, and accepts none when the club turns that off', function () {
    $member = clearMember($this->prospective, ['first_name' => null, 'last_name' => null, 'email' => null]);
    $data = ['preferred_name' => 'Newb', 'first_name' => 'New', 'last_name' => 'Member'];

    Livewire::test(CheckIn::class)
        ->fillForm(['member_id' => $member->id])
        ->callAction('saveAndPromote', data: $data)
        ->assertHasActionErrors(['email' => 'required']);

    MembershipSetting::current()->update(['member_email_required' => false]);

    Livewire::test(CheckIn::class)
        ->fillForm(['member_id' => $member->id])
        ->callAction('saveAndPromote', data: $data)
        ->assertHasNoActionErrors();

    $member->refresh();
    expect($member->category->name)->toBe('Irregular')
        ->and($member->email)->toBeNull();
});

test('registering a guest needs no email when the club turns that off', function () {
    MembershipSetting::current()->update(['member_email_required' => false]);
    $member = returningMember($this->irregular);
    $event = Event::factory()->create(['event_date' => now()->toDateString(), 'entry_fee' => 20]);

    Livewire::test(CheckIn::class)
        ->fillForm(['event_id' => $event->id, 'member_id' => $member->id])
        ->callAction('checkIn', data: ['payment_method' => 'comp', 'checked_in_at' => now()])
        ->callAction('registerGuest', data: [
            'username' => 'noemailguest',
            'preferred_name' => 'Sam',
            'first_name' => 'Sam',
            'last_name' => 'Noemail',
        ])
        ->assertHasNoActionErrors();

    expect(Member::where('username', 'noemailguest')->value('email'))->toBeNull();
});

test('a member already checked in for an event cannot be checked in again', function () {
    $member = clearMember($this->irregular);
    $event = Event::factory()->create(['event_date' => now()->toDateString()]);
    Attendance::factory()->for($member)->for($event)->create(['checked_in_at' => now()]);

    Livewire::test(CheckIn::class)
        ->fillForm(['event_id' => $event->id, 'member_id' => $member->id])
        ->assertActionHidden('checkIn');

    expect(Attendance::where('member_id', $member->id)->where('event_id', $event->id)->count())->toBe(1);
});

test('a check-in raced by another register is rejected without duplicating the row or crashing', function () {
    $member = clearMember($this->irregular);
    $event = Event::factory()->create(['event_date' => now()->toDateString(), 'entry_fee' => 40]);

    // The action was still visible when this register's staff opened it —
    // mountAction() (unlike callAction()) doesn't assert visibility, so this
    // mirrors a real stale-page submission rather than something the test
    // harness would otherwise refuse to send.
    $livewire = Livewire::test(CheckIn::class)
        ->fillForm(['event_id' => $event->id, 'member_id' => $member->id])
        ->mountAction('checkIn');

    Attendance::factory()->for($member)->for($event)->create(['checked_in_at' => now()]);

    $livewire->setActionData(['checked_in_at' => now(), 'payment_method' => 'comp'])
        ->callMountedAction()
        ->assertHasNoActionErrors();

    expect(Attendance::where('member_id', $member->id)->where('event_id', $event->id)->count())->toBe(1);
});

test('a non-attendance integrity violation is not reported as "already checked in"', function () {
    $member = clearMember($this->irregular, ['subscription_eligible' => true]);
    $event = Event::factory()->create(['event_date' => now()->toDateString(), 'entry_fee' => 40]);

    $livewire = Livewire::test(CheckIn::class)
        ->fillForm(['event_id' => $event->id, 'member_id' => $member->id])
        ->fillForm(['subscription_regular_duration' => '1'], 'pricingForm')
        ->mountAction('checkIn');

    // Another register sells this member the same month between this
    // register's "already covered?" check and its own insert -- this
    // register's insert then hits the subscriptions unique key and the
    // whole check-in rolls back.
    Subscription::creating(function (Subscription $subscription): void {
        DB::table('subscriptions')->insert([
            'member_id' => $subscription->member_id,
            'add_on_id' => $subscription->add_on_id,
            'covered_month' => $subscription->covered_month,
            'amount_paid' => 60,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    });

    $livewire->setActionData(['checked_in_at' => now(), 'payment_method' => 'comp'])
        ->callMountedAction()
        ->assertNotified(__('Check-in not saved — another register changed this member\'s record at the same moment.'));

    expect(Attendance::where('member_id', $member->id)->exists())->toBeFalse();
});

test('checking in for a future event without a check-in time records a prepayment', function () {
    $member = clearMember($this->irregular);
    $event = Event::factory()->create(['event_date' => now()->addMonth()->toDateString(), 'entry_fee' => 40, 'door_prepay_enabled' => true]);

    Livewire::test(CheckIn::class)
        ->fillForm(['event_id' => $event->id, 'member_id' => $member->id])
        ->callAction('checkIn', data: [
            'payment_method' => 'comp',
            'checked_in_at' => null,
        ])
        ->assertHasNoActionErrors();

    $attendance = Attendance::where('member_id', $member->id)->where('event_id', $event->id)->firstOrFail();

    expect($attendance->checked_in_at)->toBeNull()
        ->and($attendance->entry_fee)->toEqual(40)
        ->and($attendance->amount_paid)->toEqual(40);
});

test('a forged check-in time for a future prepay event is ignored server-side, still recording a prepayment', function () {
    $member = clearMember($this->irregular);
    $event = Event::factory()->create(['event_date' => now()->addMonth()->toDateString(), 'entry_fee' => 40, 'door_prepay_enabled' => true]);

    Livewire::test(CheckIn::class)
        ->fillForm(['event_id' => $event->id, 'member_id' => $member->id])
        ->callAction('checkIn', data: [
            'payment_method' => 'comp',
            // The field itself is hidden for a non-live event -- this forges
            // a value as if it had been submitted anyway.
            'checked_in_at' => now(),
        ])
        ->assertHasNoActionErrors();

    $attendance = Attendance::where('member_id', $member->id)->where('event_id', $event->id)->firstOrFail();

    expect($attendance->checked_in_at)->toBeNull();
});

test('marking a prepaid member arrived sets the check-in time without re-pricing', function () {
    $member = clearMember($this->irregular);
    $event = Event::factory()->create(['event_date' => now()->toDateString(), 'entry_fee' => 40]);
    $attendance = Attendance::factory()->for($member)->for($event)->create([
        'checked_in_at' => null,
        'entry_fee' => 40,
        'amount_paid' => 40,
    ]);

    Livewire::test(CheckIn::class)
        ->fillForm(['event_id' => $event->id, 'member_id' => $member->id])
        ->callAction('markArrived');

    $attendance->refresh();
    expect($attendance->checked_in_at)->not->toBeNull()
        ->and($attendance->amount_paid)->toEqual(40);
});

test('marking arrived refuses if the member became banned after prepaying', function () {
    $member = clearMember($this->irregular, ['is_banned' => true, 'ban_reason' => 'Banned after prepay']);
    $event = Event::factory()->create(['event_date' => now()->toDateString()]);
    $attendance = Attendance::factory()->for($member)->for($event)->create(['checked_in_at' => null]);

    Livewire::test(CheckIn::class)
        ->fillForm(['event_id' => $event->id, 'member_id' => $member->id])
        ->callAction('markArrived');

    $attendance->refresh();
    expect($attendance->checked_in_at)->toBeNull();
});

test('paying regular subscription at check-in creates the subscription and applies the credit to entry', function () {
    $member = clearMember($this->irregular, ['subscription_eligible' => true]);
    $event = Event::factory()->create(['event_date' => now()->toDateString(), 'entry_fee' => 40, 'pool_fee' => 0]);

    Livewire::test(CheckIn::class)
        ->fillForm(['event_id' => $event->id, 'member_id' => $member->id])
        ->fillForm(['subscription_regular_duration' => '1'], 'pricingForm')
        ->callAction('checkIn', data: [
            'payment_method' => 'comp',
            'checked_in_at' => now(),
        ])
        ->assertHasNoActionErrors();

    $subscription = Subscription::where('member_id', $member->id)->where('add_on_id', $this->entry->id)->firstOrFail();
    expect($subscription->covered_month->toDateString())->toBe(now()->startOfMonth()->toDateString())
        ->and($subscription->amount_paid)->toEqual(60)
        ->and($subscription->recorded_by)->toBe($this->user->id);

    $attendance = Attendance::where('member_id', $member->id)->where('event_id', $event->id)->firstOrFail();
    expect($attendance->entry_covered_by)->toBe(EntryCoverageSource::RegularSubscription)
        ->and($attendance->entry_coverage)->toEqual(25)
        ->and($attendance->amount_paid)->toEqual(15);
});

test('paying pool subscription at check-in creates the subscription and covers the pool fee in full', function () {
    $member = clearMember($this->irregular, ['subscription_eligible' => true]);
    $event = Event::factory()->create(['event_date' => now()->toDateString(), 'entry_fee' => 0, 'pool_fee' => 15]);

    Livewire::test(CheckIn::class)
        ->fillForm(['event_id' => $event->id, 'member_id' => $member->id])
        ->fillForm(["subscription_addon_{$this->pool->id}_duration" => '1'], 'pricingForm')
        ->callAction('checkIn', data: [
            'payment_method' => 'comp',
            'checked_in_at' => now(),
        ])
        ->assertHasNoActionErrors();

    $subscription = Subscription::where('member_id', $member->id)->where('add_on_id', $this->pool->id)->firstOrFail();
    expect($subscription->amount_paid)->toEqual(15);

    $attendance = Attendance::where('member_id', $member->id)->where('event_id', $event->id)->firstOrFail();
    expect(poolAddOnRow($attendance)->covered_by)->toBe(AddOnCoverageSource::Subscription)
        ->and(poolAddOnRow($attendance)->coverage)->toEqual(15)
        ->and($attendance->amount_paid)->toEqual(0);
});

test('the subscription checkbox is not offered once the member already has an active subscription for the month', function () {
    $member = clearMember($this->irregular, ['subscription_eligible' => true]);
    $event = Event::factory()->create(['event_date' => now()->toDateString(), 'entry_fee' => 40]);
    Subscription::create([
        'member_id' => $member->id,
        'add_on_id' => $this->entry->id,
        'covered_month' => now()->startOfMonth()->toDateString(),
        'amount_paid' => 60,
    ]);

    Livewire::test(CheckIn::class)
        ->fillForm(['event_id' => $event->id, 'member_id' => $member->id])
        ->fillForm(['subscription_regular_duration' => '1'], 'pricingForm')
        ->callAction('checkIn', data: [
            'payment_method' => 'comp',
            'checked_in_at' => now(),
        ])
        ->assertHasNoActionErrors();

    expect(Subscription::where('member_id', $member->id)->where('add_on_id', $this->entry->id)->count())->toBe(1);
});

test('the subscription checkbox is not offered for a member who is not yet eligible', function () {
    $member = clearMember($this->irregular, ['subscription_eligible' => false]);
    $event = Event::factory()->create(['event_date' => now()->toDateString(), 'entry_fee' => 40]);

    Livewire::test(CheckIn::class)
        ->fillForm(['event_id' => $event->id, 'member_id' => $member->id])
        ->fillForm(['subscription_regular_duration' => '1'], 'pricingForm')
        ->callAction('checkIn', data: [
            'payment_method' => 'comp',
            'checked_in_at' => now(),
        ])
        ->assertHasNoActionErrors();

    expect(Subscription::where('member_id', $member->id)->exists())->toBeFalse();

    $attendance = Attendance::where('member_id', $member->id)->where('event_id', $event->id)->firstOrFail();
    expect($attendance->amount_paid)->toEqual(40);
});

test('a member becomes subscription-eligible purely from live attendance count', function () {
    $member = clearMember($this->irregular, ['subscription_eligible' => false]);
    for ($i = 0; $i < 5; $i++) {
        $priorEvent = Event::factory()->create();
        $member->attendance()->create(['event_id' => $priorEvent->id, 'checked_in_at' => now()]);
    }

    $event = Event::factory()->create(['event_date' => now()->toDateString(), 'entry_fee' => 40]);

    Livewire::test(CheckIn::class)
        ->fillForm(['event_id' => $event->id, 'member_id' => $member->id])
        ->fillForm(['subscription_regular_duration' => '1'], 'pricingForm')
        ->callAction('checkIn', data: [
            'payment_method' => 'comp',
            'checked_in_at' => now(),
        ])
        ->assertHasNoActionErrors();

    expect(Subscription::where('member_id', $member->id)->where('add_on_id', $this->entry->id)->exists())->toBeTrue();
});

test('a door volunteer can also collect a subscription payment at check-in', function () {
    $door = User::factory()->create(['active' => true, 'role' => Role::Door]);
    $this->actingAs($door);

    $member = clearMember($this->irregular, ['subscription_eligible' => true]);
    $event = Event::factory()->create(['event_date' => now()->toDateString(), 'entry_fee' => 40]);

    Livewire::test(CheckIn::class)
        ->fillForm(['event_id' => $event->id, 'member_id' => $member->id])
        ->fillForm(['subscription_regular_duration' => '1'], 'pricingForm')
        ->callAction('checkIn', data: [
            'payment_method' => 'comp',
            'checked_in_at' => now(),
        ])
        ->assertHasNoActionErrors();

    $subscription = Subscription::where('member_id', $member->id)->where('add_on_id', $this->entry->id)->firstOrFail();
    expect($subscription->recorded_by)->toBe($door->id);
});

test('applying voucher credit at check-in reduces amount due and writes a ledger row', function () {
    $member = clearMember($this->irregular);
    $event = Event::factory()->create(['event_date' => now()->toDateString(), 'entry_fee' => 40, 'pool_fee' => 0]);
    Voucher::factory()->for($member)->create(['amount' => 25, 'recorded_by' => $this->user->id]);

    Livewire::test(CheckIn::class)
        ->fillForm(['event_id' => $event->id, 'member_id' => $member->id])
        ->fillForm([
            'apply_voucher' => true,
            'voucher_amount' => 25,
            'voucher_reason' => 'earned voucher redeemed',
        ], 'pricingForm')
        ->callAction('checkIn', data: [
            'payment_method' => 'comp',
            'checked_in_at' => now(),
        ])
        ->assertHasNoActionErrors();

    $attendance = Attendance::where('member_id', $member->id)->where('event_id', $event->id)->firstOrFail();
    expect($attendance->voucher_coverage)->toEqual(25)
        ->and($attendance->amount_paid)->toEqual(15);

    $redemption = Voucher::where('attendance_id', $attendance->id)->firstOrFail();
    expect($redemption->member_id)->toBe($member->id)
        ->and($redemption->amount)->toEqual(-25)
        ->and($redemption->reason)->toBe('earned voucher redeemed')
        ->and($redemption->recorded_by)->toBe($this->user->id)
        ->and($member->voucherBalance())->toEqual(0.0);
});

test('applying voucher credit is capped at the balance available, never overspends', function () {
    $member = clearMember($this->irregular);
    $event = Event::factory()->create(['event_date' => now()->toDateString(), 'entry_fee' => 40, 'pool_fee' => 0]);
    Voucher::factory()->for($member)->create(['amount' => 10, 'recorded_by' => $this->user->id]);

    Livewire::test(CheckIn::class)
        ->fillForm(['event_id' => $event->id, 'member_id' => $member->id])
        ->fillForm([
            'apply_voucher' => true,
            'voucher_amount' => 40,
            'voucher_reason' => 'trying to overspend',
        ], 'pricingForm')
        ->callAction('checkIn', data: [
            'payment_method' => 'comp',
            'checked_in_at' => now(),
        ])
        ->assertHasNoActionErrors();

    $attendance = Attendance::where('member_id', $member->id)->where('event_id', $event->id)->firstOrFail();
    expect($attendance->voucher_coverage)->toEqual(10)
        ->and($attendance->amount_paid)->toEqual(30);

    expect($member->voucherBalance())->toEqual(0.0);
});

test('applying voucher credit does nothing when vouchers are disabled, even via a forged payload', function () {
    MembershipSetting::current()->update(['vouchers_enabled' => false]);

    $member = clearMember($this->irregular);
    $event = Event::factory()->create(['event_date' => now()->toDateString(), 'entry_fee' => 40, 'pool_fee' => 0]);
    Voucher::factory()->for($member)->create(['amount' => 25, 'recorded_by' => $this->user->id]);

    Livewire::test(CheckIn::class)
        ->fillForm(['event_id' => $event->id, 'member_id' => $member->id])
        ->fillForm([
            'apply_voucher' => true,
            'voucher_amount' => 25,
            'voucher_reason' => 'should be ignored',
        ], 'pricingForm')
        ->callAction('checkIn', data: [
            'payment_method' => 'comp',
            'checked_in_at' => now(),
        ])
        ->assertHasNoActionErrors();

    $attendance = Attendance::where('member_id', $member->id)->where('event_id', $event->id)->firstOrFail();
    expect($attendance->voucher_coverage)->toEqual(0)
        ->and($attendance->amount_paid)->toEqual(40);

    expect(Voucher::where('attendance_id', $attendance->id)->exists())->toBeFalse()
        ->and($member->voucherBalance())->toEqual(25.0);
});

test('a voucher can be redeemed on behalf of a different member than the one checking in', function () {
    $payer = clearMember($this->irregular, ['username' => 'payer1']);
    $attendee = clearMember($this->irregular, ['username' => 'attendee1']);
    $event = Event::factory()->create(['event_date' => now()->toDateString(), 'entry_fee' => 20, 'pool_fee' => 0]);
    Voucher::factory()->for($payer)->create(['amount' => 50, 'recorded_by' => $this->user->id]);

    Livewire::test(CheckIn::class)
        ->fillForm(['event_id' => $event->id, 'member_id' => $attendee->id])
        ->fillForm([
            'apply_voucher' => true,
            'voucher_payer_id' => $payer->id,
            'voucher_amount' => 20,
            'voucher_reason' => "covering {$attendee->username}'s entry",
        ], 'pricingForm')
        ->callAction('checkIn', data: [
            'payment_method' => 'comp',
            'checked_in_at' => now(),
        ])
        ->assertHasNoActionErrors();

    $attendance = Attendance::where('member_id', $attendee->id)->where('event_id', $event->id)->firstOrFail();
    expect($attendance->amount_paid)->toEqual(0);

    $redemption = Voucher::where('attendance_id', $attendance->id)->firstOrFail();
    expect($redemption->member_id)->toBe($payer->id)
        ->and($payer->voucherBalance())->toEqual(30.0)
        ->and($attendee->voucherBalance())->toEqual(0.0);
});

test('a member can spend their own voucher balance and another member\'s on the same check-in', function () {
    // $20 entry: $10 of the attendee's own credit first, then $10 of a friend's.
    $attendee = clearMember($this->irregular, ['username' => 'attendee2']);
    $friend = clearMember($this->irregular, ['username' => 'friend2']);
    $event = Event::factory()->create(['event_date' => now()->toDateString(), 'entry_fee' => 20, 'pool_fee' => 0]);
    Voucher::factory()->for($attendee)->create(['amount' => 10, 'recorded_by' => $this->user->id]);
    Voucher::factory()->for($friend)->create(['amount' => 50, 'recorded_by' => $this->user->id]);

    $page = Livewire::test(CheckIn::class)
        ->set('data.event_id', $event->id)
        ->set('data.member_id', $attendee->id)
        ->set('pricingData.apply_voucher', true)
        ->set('pricingData.voucher_payer_id', $friend->id)
        // Picking the friend fills in both: the attendee's own $10 first,
        // then the friend's for the $10 still due.
        ->assertSet('pricingData.own_voucher_amount', 10)
        ->assertSet('pricingData.voucher_amount', 10)
        ->fillForm(['voucher_reason' => 'birthday treat'], 'pricingForm');

    expect($page->instance()->getLiveDueTotal())->toEqual(0.0);

    $page->callAction('checkIn', data: ['payment_method' => 'comp', 'checked_in_at' => now()])->assertHasNoActionErrors();

    $attendance = Attendance::where('member_id', $attendee->id)->where('event_id', $event->id)->firstOrFail();
    expect($attendance->amount_paid)->toEqual(0)
        ->and($attendance->voucher_coverage)->toEqual(20)
        ->and($attendance->payment_method)->toBe(PaymentMethod::VOUCHER)
        ->and($attendee->voucherBalance())->toEqual(0.0)
        ->and($friend->voucherBalance())->toEqual(40.0);

    $own = Voucher::where('attendance_id', $attendance->id)->where('member_id', $attendee->id)->sole();
    $theirs = Voucher::where('attendance_id', $attendance->id)->where('member_id', $friend->id)->sole();
    expect($own->amount)->toEqual(-10)
        ->and($theirs->amount)->toEqual(-10)
        ->and($theirs->reason)->toContain('birthday treat');
});

test('lowering the attendee\'s own share re-suggests the other member\'s, and the Due line follows both', function () {
    $attendee = clearMember($this->irregular, ['username' => 'attendee3']);
    $friend = clearMember($this->irregular, ['username' => 'friend3']);
    $event = Event::factory()->create(['event_date' => now()->toDateString(), 'entry_fee' => 20, 'pool_fee' => 0]);
    Voucher::factory()->for($attendee)->create(['amount' => 15, 'recorded_by' => $this->user->id]);
    Voucher::factory()->for($friend)->create(['amount' => 8, 'recorded_by' => $this->user->id]);

    $page = Livewire::test(CheckIn::class)
        ->set('data.event_id', $event->id)
        ->set('data.member_id', $attendee->id)
        ->set('pricingData.apply_voucher', true)
        ->set('pricingData.voucher_payer_id', $friend->id)
        ->assertSet('pricingData.own_voucher_amount', 15)
        ->assertSet('pricingData.voucher_amount', 5);

    expect($page->instance()->getLiveDueTotal())->toEqual(0.0);

    // Own share down to $5: the friend's $8 is all they have, so $7 is left to pay.
    $page->set('pricingData.own_voucher_amount', 5)
        ->assertSet('pricingData.voucher_amount', 8);

    expect($page->instance()->getLiveDueTotal())->toEqual(7.0);
});

test('two balances pay toward a subscription bought at the same check-in, own credit first', function () {
    // $20 entry is covered by the subscription's credit; $60 subscription:
    // $25 of the attendee's own credit, then $35 of a friend's.
    $attendee = clearMember($this->irregular, ['username' => 'attendee4', 'subscription_eligible' => true]);
    $friend = clearMember($this->irregular, ['username' => 'friend4']);
    $event = Event::factory()->create(['event_date' => now()->toDateString(), 'entry_fee' => 20, 'pool_fee' => 0]);
    Voucher::factory()->for($attendee)->create(['amount' => 25, 'recorded_by' => $this->user->id]);
    Voucher::factory()->for($friend)->create(['amount' => 100, 'recorded_by' => $this->user->id]);

    $page = Livewire::test(CheckIn::class)
        ->set('data.event_id', $event->id)
        ->set('data.member_id', $attendee->id)
        ->set('pricingData.subscription_regular_duration', '1')
        ->set('pricingData.apply_voucher', true)
        ->set('pricingData.voucher_payer_id', $friend->id)
        ->assertSet('pricingData.own_voucher_amount', 25)
        ->assertSet('pricingData.voucher_amount', 35)
        ->fillForm(['voucher_reason' => 'gift'], 'pricingForm');

    expect($page->instance()->getLiveDueTotal())->toEqual(0.0);

    $page->callAction('checkIn', data: ['payment_method' => 'comp', 'checked_in_at' => now()])->assertHasNoActionErrors();

    $subscription = Subscription::where('member_id', $attendee->id)->sole();
    expect($subscription->amount_paid)->toEqual(0)
        ->and($subscription->voucher_coverage)->toEqual(60)
        ->and($attendee->voucherBalance())->toEqual(0.0)
        ->and($friend->voucherBalance())->toEqual(65.0);
});

test('with only the other member\'s balance, a check-in is unchanged and the own-share field stays hidden', function () {
    $attendee = clearMember($this->irregular, ['username' => 'attendee5']);
    $friend = clearMember($this->irregular, ['username' => 'friend5']);
    $event = Event::factory()->create(['event_date' => now()->toDateString(), 'entry_fee' => 20, 'pool_fee' => 0]);
    Voucher::factory()->for($friend)->create(['amount' => 50, 'recorded_by' => $this->user->id]);

    Livewire::test(CheckIn::class)
        ->set('data.event_id', $event->id)
        ->set('data.member_id', $attendee->id)
        ->set('pricingData.apply_voucher', true)
        ->set('pricingData.voucher_payer_id', $friend->id)
        ->assertFormFieldHidden('own_voucher_amount', 'pricingForm')
        ->assertSet('pricingData.voucher_amount', 20);
});

test('spending their own voucher balance needs no reason, and the ledger gets a default one', function () {
    $member = clearMember($this->irregular);
    $event = Event::factory()->create(['event_date' => now()->toDateString(), 'entry_fee' => 20, 'pool_fee' => 0]);
    Voucher::factory()->for($member)->create(['amount' => 20, 'recorded_by' => $this->user->id]);

    Livewire::test(CheckIn::class)
        ->fillForm(['event_id' => $event->id, 'member_id' => $member->id])
        ->fillForm(['apply_voucher' => true, 'voucher_amount' => 20], 'pricingForm')
        ->assertFormFieldHidden('voucher_reason', 'pricingForm')
        ->callAction('checkIn', data: ['checked_in_at' => now()])
        ->assertHasNoActionErrors();

    $attendance = Attendance::where('member_id', $member->id)->where('event_id', $event->id)->firstOrFail();
    expect(Voucher::where('attendance_id', $attendance->id)->value('reason'))->toBe('Redeemed at the desk');
});

test("spending another member's voucher balance still requires a reason", function () {
    $payer = clearMember($this->irregular, ['username' => 'payer1']);
    $attendee = clearMember($this->irregular, ['username' => 'attendee1']);
    $event = Event::factory()->create(['event_date' => now()->toDateString(), 'entry_fee' => 20, 'pool_fee' => 0]);
    Voucher::factory()->for($payer)->create(['amount' => 50, 'recorded_by' => $this->user->id]);

    Livewire::test(CheckIn::class)
        ->fillForm(['event_id' => $event->id, 'member_id' => $attendee->id])
        ->fillForm(['apply_voucher' => true, 'voucher_payer_id' => $payer->id, 'voucher_amount' => 20], 'pricingForm')
        ->assertFormFieldVisible('voucher_reason', 'pricingForm')
        ->callAction('checkIn', data: ['payment_method' => 'comp', 'checked_in_at' => now()]);

    expect(Attendance::where('member_id', $attendee->id)->exists())->toBeFalse()
        ->and($payer->voucherBalance())->toEqual(50.0);
});

test("picking another member's balance suggests the amount from that member's balance, not the attendee's", function () {
    // Regression: the amount was only ever seeded from the attendee's own
    // balance, so with $0 of their own it stayed blank (Check in failed on
    // "amount required") and with a smaller balance only that much was drawn.
    $payer = clearMember($this->irregular, ['username' => 'payer1']);
    $attendee = clearMember($this->irregular, ['username' => 'attendee1']);
    $event = Event::factory()->create(['event_date' => now()->toDateString(), 'entry_fee' => 20, 'pool_fee' => 0]);
    Voucher::factory()->for($payer)->create(['amount' => 50, 'recorded_by' => $this->user->id]);

    $page = Livewire::test(CheckIn::class)
        ->set('data.event_id', $event->id)
        ->set('data.member_id', $attendee->id)
        ->set('pricingData.apply_voucher', true)
        ->set('pricingData.voucher_payer_id', $payer->id)
        ->assertSet('pricingData.voucher_amount', 20.0);

    expect($page->instance()->getLiveDueTotal())->toEqual(0.0);

    $page->set('pricingData.voucher_reason', 'covering attendee1')
        ->callAction('checkIn', data: ['payment_method' => 'comp', 'checked_in_at' => now()])
        ->assertHasNoActionErrors();

    $attendance = Attendance::where('member_id', $attendee->id)->where('event_id', $event->id)->firstOrFail();
    expect((float) $attendance->amount_paid)->toEqual(0.0)
        ->and($payer->voucherBalance())->toEqual(30.0);
});

test("switching from the attendee's small balance to another payer re-suggests the full amount, and clearing it goes back", function () {
    $payer = clearMember($this->irregular, ['username' => 'payer1']);
    $attendee = clearMember($this->irregular, ['username' => 'attendee1']);
    $event = Event::factory()->create(['event_date' => now()->toDateString(), 'entry_fee' => 20, 'pool_fee' => 0]);
    Voucher::factory()->for($payer)->create(['amount' => 12, 'recorded_by' => $this->user->id]);
    Voucher::factory()->for($attendee)->create(['amount' => 5, 'recorded_by' => $this->user->id]);

    Livewire::test(CheckIn::class)
        ->set('data.event_id', $event->id)
        ->set('data.member_id', $attendee->id)
        ->set('pricingData.apply_voucher', true)
        ->assertSet('pricingData.voucher_amount', 5.0)
        // Capped at the payer's balance, which is under what's due.
        ->set('pricingData.voucher_payer_id', $payer->id)
        ->assertSet('pricingData.voucher_amount', 12.0)
        ->set('pricingData.voucher_payer_id', null)
        ->assertSet('pricingData.voucher_amount', 5.0);
});

test('not applying a voucher at check-in leaves the balance untouched', function () {
    $member = clearMember($this->irregular);
    $event = Event::factory()->create(['event_date' => now()->toDateString(), 'entry_fee' => 40, 'pool_fee' => 0]);
    Voucher::factory()->for($member)->create(['amount' => 25, 'recorded_by' => $this->user->id]);

    Livewire::test(CheckIn::class)
        ->fillForm(['event_id' => $event->id, 'member_id' => $member->id])
        ->callAction('checkIn', data: ['payment_method' => 'comp', 'checked_in_at' => now()])
        ->assertHasNoActionErrors();

    $attendance = Attendance::where('member_id', $member->id)->where('event_id', $event->id)->firstOrFail();
    expect($attendance->voucher_coverage)->toEqual(0)
        ->and($attendance->amount_paid)->toEqual(40)
        ->and($member->voucherBalance())->toEqual(25.0);
});

test('not paying a subscription at check-in leaves subscription behavior unaffected', function () {
    $member = clearMember($this->irregular, ['subscription_eligible' => true]);
    $event = Event::factory()->create(['event_date' => now()->toDateString(), 'entry_fee' => 40]);

    Livewire::test(CheckIn::class)
        ->fillForm(['event_id' => $event->id, 'member_id' => $member->id])
        ->callAction('checkIn', data: ['payment_method' => 'comp', 'checked_in_at' => now()])
        ->assertHasNoActionErrors();

    expect(Subscription::where('member_id', $member->id)->exists())->toBeFalse();

    $attendance = Attendance::where('member_id', $member->id)->where('event_id', $event->id)->firstOrFail();
    expect($attendance->amount_paid)->toEqual(40);
});

test('a manager can comp an entry, waiving the fee and recording the reason', function () {
    $reason = CompReason::factory()->create(['name' => 'House Sub']);
    $member = clearMember($this->irregular);
    $event = Event::factory()->create(['event_date' => now()->toDateString(), 'entry_fee' => 40, 'pool_fee' => 5]);

    Livewire::test(CheckIn::class)
        ->fillForm(['event_id' => $event->id, 'member_id' => $member->id])
        ->fillForm([
            'comp_entry' => true,
            'comp_reason_id' => $reason->id,
        ], 'pricingForm')
        ->callAction('checkIn', data: [
            'payment_method' => 'comp',
            'checked_in_at' => now(),
        ])
        ->assertHasNoActionErrors();

    $attendance = Attendance::where('member_id', $member->id)->where('event_id', $event->id)->firstOrFail();
    expect($attendance->entry_covered_by)->toBe(EntryCoverageSource::EventComp)
        ->and($attendance->entry_coverage)->toEqual(40)
        ->and($attendance->comp_reason_id)->toBe($reason->id)
        ->and($attendance->amount_paid)->toEqual(5); // pool fee still owed — entry only
});

test('a door volunteer cannot comp an entry even via a forged payload', function () {
    $door = User::factory()->create(['active' => true, 'role' => Role::Door]);
    $this->actingAs($door);

    $reason = CompReason::factory()->create();
    $member = clearMember($this->irregular);
    $event = Event::factory()->create(['event_date' => now()->toDateString(), 'entry_fee' => 40, 'pool_fee' => 0]);

    Livewire::test(CheckIn::class)
        ->fillForm(['event_id' => $event->id, 'member_id' => $member->id])
        ->fillForm([
            'comp_entry' => true,
            'comp_reason_id' => $reason->id,
        ], 'pricingForm')
        ->callAction('checkIn', data: [
            'payment_method' => 'comp',
            'checked_in_at' => now(),
        ])
        ->assertHasNoActionErrors();

    $attendance = Attendance::where('member_id', $member->id)->where('event_id', $event->id)->firstOrFail();
    expect($attendance->entry_covered_by)->toBe(EntryCoverageSource::None)
        ->and($attendance->comp_reason_id)->toBeNull()
        ->and($attendance->amount_paid)->toEqual(40);
});

test('a door volunteer can comp an entry with a door-allowed reason, and is offered only those reasons', function () {
    $door = User::factory()->create(['active' => true, 'role' => Role::Door]);
    $this->actingAs($door);

    $donation = CompReason::factory()->createQuietly(['name' => 'Brought donation items', 'door_allowed' => true]);
    CompReason::factory()->create(['name' => 'House Sub']);
    $member = clearMember($this->irregular);
    $event = Event::factory()->create(['event_date' => now()->toDateString(), 'entry_fee' => 40, 'pool_fee' => 5]);

    $component = Livewire::test(CheckIn::class)
        ->fillForm(['event_id' => $event->id, 'member_id' => $member->id])
        ->fillForm(['comp_entry' => true], 'pricingForm')
        ->assertFormFieldVisible('comp_reason_id', 'pricingForm');

    expect(array_values($component->instance()->pricingForm->getComponent('comp_reason_id')->getOptions()))->toBe(['Brought donation items']);

    $component->fillForm(['comp_reason_id' => $donation->id], 'pricingForm')
        ->callAction('checkIn', data: ['payment_method' => 'comp', 'checked_in_at' => now()])
        ->assertHasNoActionErrors();

    $attendance = Attendance::where('member_id', $member->id)->where('event_id', $event->id)->firstOrFail();
    expect($attendance->entry_covered_by)->toBe(EntryCoverageSource::EventComp)
        ->and($attendance->comp_reason_id)->toBe($donation->id)
        ->and($attendance->amount_paid)->toEqual(5); // pool fee still owed — entry only
});

test('a door volunteer is not offered a comp at all until some reason is door-allowed', function () {
    $this->actingAs(User::factory()->create(['active' => true, 'role' => Role::Door]));

    CompReason::factory()->create(['name' => 'House Sub']);
    CompReason::factory()->createQuietly(['name' => 'Retired donation drive', 'door_allowed' => true, 'active' => false]);
    $member = clearMember($this->irregular);
    $event = Event::factory()->create(['event_date' => now()->toDateString(), 'entry_fee' => 40, 'pool_fee' => 0]);

    Livewire::test(CheckIn::class)
        ->fillForm(['event_id' => $event->id, 'member_id' => $member->id])
        ->assertFormFieldHidden('comp_entry', 'pricingForm');
});

test('a door volunteer cannot comp with a manager-only reason even via a forged payload', function () {
    $this->actingAs(User::factory()->create(['active' => true, 'role' => Role::Door]));

    CompReason::factory()->createQuietly(['name' => 'Brought donation items', 'door_allowed' => true]);
    $houseSub = CompReason::factory()->create(['name' => 'House Sub']);
    $member = clearMember($this->irregular);
    $event = Event::factory()->create(['event_date' => now()->toDateString(), 'entry_fee' => 40, 'pool_fee' => 0]);

    Livewire::test(CheckIn::class)
        ->fillForm(['event_id' => $event->id, 'member_id' => $member->id])
        ->fillForm(['comp_entry' => true, 'comp_reason_id' => $houseSub->id], 'pricingForm')
        ->callAction('checkIn', data: ['payment_method' => 'comp', 'checked_in_at' => now()]);

    expect(Attendance::where('member_id', $member->id)->where('comp_reason_id', '!=', null)->exists())->toBeFalse();
});

test('comping an entry without picking a reason is rejected', function () {
    $member = clearMember($this->irregular);
    $event = Event::factory()->create(['event_date' => now()->toDateString(), 'entry_fee' => 40, 'pool_fee' => 0]);

    Livewire::test(CheckIn::class)
        ->fillForm(['event_id' => $event->id, 'member_id' => $member->id])
        ->fillForm(['comp_entry' => true], 'pricingForm')
        ->callAction('checkIn', data: [
            'payment_method' => 'comp',
            'checked_in_at' => now(),
        ])
        ->assertHasErrors(['pricingData.comp_reason_id' => 'required']);

    expect(Attendance::where('member_id', $member->id)->where('event_id', $event->id)->exists())->toBeFalse();
});

test('selecting an add-on adds its price to amount_paid and records a snapshotted AttendanceAddOn row', function () {
    $addOn = AddOn::factory()->create(['name' => 'Private room rental', 'price' => 50]);
    $member = clearMember($this->irregular);
    $event = Event::factory()->create(['event_date' => now()->toDateString(), 'entry_fee' => 20, 'pool_fee' => 0]);
    $event->addOns()->attach($addOn->id);

    Livewire::test(CheckIn::class)
        ->fillForm(['event_id' => $event->id, 'member_id' => $member->id])
        ->fillForm(['add_on_ids' => [$addOn->id]], 'pricingForm')
        ->callAction('checkIn', data: [
            'payment_method' => 'comp',
            'checked_in_at' => now(),
        ])
        ->assertHasNoActionErrors();

    $attendance = Attendance::where('member_id', $member->id)->where('event_id', $event->id)->firstOrFail();
    expect($attendance->amount_paid)->toEqual(70); // 20 entry + 50 add-on

    $addOnRow = $attendance->addOns()->firstOrFail();
    expect($addOnRow->add_on_id)->toBe($addOn->id)
        ->and($addOnRow->name)->toBe('Private room rental')
        ->and($addOnRow->price)->toEqual(50);
});

test('an add-on not bound to the selected event is neither offered nor charged, even via a forged payload', function () {
    $addOn = AddOn::factory()->create(['name' => 'Sleepover', 'price' => 25]);
    $member = clearMember($this->irregular);
    $event = Event::factory()->create(['event_date' => now()->toDateString(), 'entry_fee' => 20, 'pool_fee' => 0]);
    // Deliberately never attached to $event.

    Livewire::test(CheckIn::class)
        ->fillForm(['event_id' => $event->id, 'member_id' => $member->id])
        ->assertDontSee('Sleepover')
        ->set('pricingData.add_on_ids', [$addOn->id])
        ->callAction('checkIn', data: [
            'payment_method' => 'comp',
            'checked_in_at' => now(),
        ])
        ->assertHasErrors(['pricingData.add_on_ids.0']);

    expect(Attendance::where('member_id', $member->id)->where('event_id', $event->id)->exists())->toBeFalse();
});

test('an add-on bound to a different event does not carry over once that other event is selected', function () {
    $addOn = AddOn::factory()->create(['name' => 'Sleepover', 'price' => 25]);
    $boundEvent = Event::factory()->create(['event_date' => now()->toDateString()]);
    $boundEvent->addOns()->attach($addOn->id);
    $member = clearMember($this->irregular);
    $unboundEvent = Event::factory()->create(['event_date' => now()->toDateString(), 'entry_fee' => 20, 'pool_fee' => 0]);

    Livewire::test(CheckIn::class)
        ->fillForm(['event_id' => $unboundEvent->id, 'member_id' => $member->id])
        ->assertDontSee('Sleepover');
});

test('selecting an add-on does nothing when add-ons are disabled, even via a forged payload', function () {
    MembershipSetting::current()->update(['add_ons_enabled' => false]);

    $addOn = AddOn::factory()->create(['name' => 'Private room rental', 'price' => 50]);
    $member = clearMember($this->irregular);
    $event = Event::factory()->create(['event_date' => now()->toDateString(), 'entry_fee' => 20, 'pool_fee' => 0]);

    Livewire::test(CheckIn::class)
        ->fillForm(['event_id' => $event->id, 'member_id' => $member->id])
        ->fillForm(['add_on_ids' => [$addOn->id]], 'pricingForm')
        ->callAction('checkIn', data: [
            'payment_method' => 'comp',
            'checked_in_at' => now(),
        ])
        ->assertHasNoActionErrors();

    $attendance = Attendance::where('member_id', $member->id)->where('event_id', $event->id)->firstOrFail();
    expect($attendance->amount_paid)->toEqual(20); // add-on ignored — entry only
    expect($attendance->addOns()->exists())->toBeFalse();
});

test('comping an entry does not comp an add-on charge', function () {
    $reason = CompReason::factory()->create();
    $addOn = AddOn::factory()->create(['price' => 50]);
    $member = clearMember($this->irregular);
    $event = Event::factory()->create(['event_date' => now()->toDateString(), 'entry_fee' => 40, 'pool_fee' => 0]);
    $event->addOns()->attach($addOn->id);

    Livewire::test(CheckIn::class)
        ->fillForm(['event_id' => $event->id, 'member_id' => $member->id])
        ->fillForm([
            'comp_entry' => true,
            'comp_reason_id' => $reason->id,
            'add_on_ids' => [$addOn->id],
        ], 'pricingForm')
        ->callAction('checkIn', data: [
            'payment_method' => 'comp',
            'checked_in_at' => now(),
        ])
        ->assertHasNoActionErrors();

    $attendance = Attendance::where('member_id', $member->id)->where('event_id', $event->id)->firstOrFail();
    expect($attendance->entry_covered_by)->toBe(EntryCoverageSource::EventComp)
        ->and($attendance->entry_coverage)->toEqual(40)
        ->and($attendance->amount_paid)->toEqual(50); // entry fully comped — only the add-on is owed
});

test('a door volunteer can select an add-on at check-in, unlike per-event comp', function () {
    $door = User::factory()->create(['active' => true, 'role' => Role::Door]);
    $this->actingAs($door);

    $addOn = AddOn::factory()->create(['price' => 25]);
    $member = clearMember($this->irregular);
    $event = Event::factory()->create(['event_date' => now()->toDateString(), 'entry_fee' => 20, 'pool_fee' => 0]);
    $event->addOns()->attach($addOn->id);

    Livewire::test(CheckIn::class)
        ->fillForm(['event_id' => $event->id, 'member_id' => $member->id])
        ->fillForm(['add_on_ids' => [$addOn->id]], 'pricingForm')
        ->callAction('checkIn', data: [
            'payment_method' => 'comp',
            'checked_in_at' => now(),
        ])
        ->assertHasNoActionErrors();

    $attendance = Attendance::where('member_id', $member->id)->where('event_id', $event->id)->firstOrFail();
    expect($attendance->amount_paid)->toEqual(45); // 20 entry + 25 add-on
});

test('forcing an inactive add-on id is rejected by pricingForm validation, creating no attendance row', function () {
    $addOn = AddOn::factory()->create(['price' => 50, 'active' => false]);
    $member = clearMember($this->irregular);
    $event = Event::factory()->create(['event_date' => now()->toDateString(), 'entry_fee' => 20, 'pool_fee' => 0]);

    Livewire::test(CheckIn::class)
        ->fillForm(['event_id' => $event->id, 'member_id' => $member->id])
        ->set('pricingData.add_on_ids', [$addOn->id])
        ->callAction('checkIn', data: [
            'payment_method' => 'comp',
            'checked_in_at' => now(),
        ])
        ->assertHasErrors(['pricingData.add_on_ids.0']);

    expect(Attendance::where('member_id', $member->id)->where('event_id', $event->id)->exists())->toBeFalse();
});

test('a non-array add_on_ids state (observed live as a bare true) is treated as no add-ons selected, not a crash', function () {
    $member = clearMember($this->irregular);
    $event = Event::factory()->create(['event_date' => now()->toDateString(), 'entry_fee' => 20, 'pool_fee' => 0]);

    $livewire = Livewire::test(CheckIn::class)
        ->fillForm(['event_id' => $event->id, 'member_id' => $member->id])
        ->set('pricingData.add_on_ids', true);

    expect($livewire->instance()->getLiveAddOnTotal())->toEqual(0.0);

    $livewire->callAction('checkIn', data: ['payment_method' => 'comp', 'checked_in_at' => now()])
        ->assertHasNoActionErrors();

    $attendance = Attendance::where('member_id', $member->id)->where('event_id', $event->id)->firstOrFail();
    expect($attendance->amount_paid)->toEqual(20)
        ->and($attendance->addOns()->count())->toBe(0);
});

test('forcing an add-on past its nightly cap is rejected by pricingForm validation, creating no attendance row', function () {
    $addOn = AddOn::factory()->create(['name' => 'Private room rental', 'price' => 50, 'max_per_night' => 1]);
    $event = Event::factory()->create(['event_date' => now()->toDateString(), 'entry_fee' => 20, 'pool_fee' => 0]);

    $earlierAttendance = Attendance::factory()->create(['event_id' => $event->id]);
    AttendanceAddOn::factory()->create(['attendance_id' => $earlierAttendance->id, 'add_on_id' => $addOn->id]);

    $member = clearMember($this->irregular);

    Livewire::test(CheckIn::class)
        ->fillForm(['event_id' => $event->id, 'member_id' => $member->id])
        ->set('pricingData.add_on_ids', [$addOn->id])
        ->callAction('checkIn', data: [
            'payment_method' => 'comp',
            'checked_in_at' => now(),
        ])
        ->assertHasErrors(['pricingData.add_on_ids.0']);

    expect(Attendance::where('member_id', $member->id)->where('event_id', $event->id)->exists())->toBeFalse();
});

test('card is no longer offered as a check-in payment method', function () {
    $member = clearMember($this->irregular);
    $event = Event::factory()->create(['event_date' => now()->toDateString(), 'entry_fee' => 20, 'pool_fee' => 0]);

    Livewire::test(CheckIn::class)
        ->fillForm(['event_id' => $event->id, 'member_id' => $member->id])
        ->callAction('checkIn', data: [
            'checked_in_at' => now(),
            'payment_method' => 'card',
        ])
        ->assertHasActionErrors(['payment_method']);

    expect(Attendance::where('member_id', $member->id)->where('event_id', $event->id)->exists())->toBeFalse();
});

test('venmo can be used once per member; a second attempt is rejected and the first is noted on hospitality_note', function () {
    $member = clearMember($this->irregular);
    $eventOne = Event::factory()->create(['event_date' => now()->toDateString(), 'entry_fee' => 20, 'pool_fee' => 0]);
    $eventTwo = Event::factory()->create(['event_date' => now()->addMonth()->toDateString(), 'entry_fee' => 20, 'pool_fee' => 0, 'door_prepay_enabled' => true]);

    Livewire::test(CheckIn::class)
        ->fillForm(['event_id' => $eventOne->id, 'member_id' => $member->id])
        ->callAction('checkIn', data: [
            'checked_in_at' => now(),
            'payment_method' => 'venmo',
        ])
        ->assertHasNoActionErrors();

    $member->refresh();
    expect($member->hasUsedOneTimeMethod())->toBeTrue()
        ->and($member->hospitality_note)->toContain('Venmo used '.now()->toDateString());

    Livewire::test(CheckIn::class)
        ->fillForm(['event_id' => $eventTwo->id, 'member_id' => $member->id])
        ->callAction('checkIn', data: [
            'checked_in_at' => now(),
            'payment_method' => 'venmo',
        ])
        ->assertHasActionErrors(['payment_method']);

    expect(Attendance::where('member_id', $member->id)->where('event_id', $eventTwo->id)->exists())->toBeFalse();
});

test('using one one-time method (venmo) also locks out the others (paypal)', function () {
    $member = clearMember($this->irregular);
    $eventOne = Event::factory()->create(['event_date' => now()->toDateString(), 'entry_fee' => 20, 'pool_fee' => 0]);
    $eventTwo = Event::factory()->create(['event_date' => now()->addMonth()->toDateString(), 'entry_fee' => 20, 'pool_fee' => 0, 'door_prepay_enabled' => true]);

    Livewire::test(CheckIn::class)
        ->fillForm(['event_id' => $eventOne->id, 'member_id' => $member->id])
        ->callAction('checkIn', data: [
            'checked_in_at' => now(),
            'payment_method' => 'venmo',
        ])
        ->assertHasNoActionErrors();

    Livewire::test(CheckIn::class)
        ->fillForm(['event_id' => $eventTwo->id, 'member_id' => $member->id])
        ->callAction('checkIn', data: [
            'checked_in_at' => now(),
            'payment_method' => 'paypal',
        ])
        ->assertHasActionErrors(['payment_method']);

    expect(Attendance::where('member_id', $member->id)->where('event_id', $eventTwo->id)->exists())->toBeFalse();
});

test('a member in a category exempt from the one-time limit can pay entry with venmo on every visit', function () {
    $this->irregular->update(['one_time_payment_exempt' => true]);
    $member = clearMember($this->irregular);
    $eventOne = Event::factory()->create(['event_date' => now()->toDateString(), 'entry_fee' => 20, 'pool_fee' => 0]);
    $eventTwo = Event::factory()->create(['event_date' => now()->addMonth()->toDateString(), 'entry_fee' => 20, 'pool_fee' => 0, 'door_prepay_enabled' => true]);

    foreach ([$eventOne, $eventTwo] as $event) {
        Livewire::test(CheckIn::class)
            ->fillForm(['event_id' => $event->id, 'member_id' => $member->id])
            ->callAction('checkIn', data: [
                'checked_in_at' => now(),
                'payment_method' => 'venmo',
            ])
            ->assertHasNoActionErrors();
    }

    $member->refresh();
    expect(Attendance::where('member_id', $member->id)->where('payment_method', 'venmo')->count())->toBe(2)
        ->and($member->hasUsedOneTimeMethod())->toBeTrue()
        ->and($member->isOneTimeMethodLocked())->toBeFalse()
        ->and((string) $member->hospitality_note)->not->toContain('Venmo used');
});

test('the exemption follows the category: switching it on unlocks a member who already used a one-time method', function () {
    $member = clearMember($this->irregular);
    $event = Event::factory()->create(['event_date' => now()->toDateString(), 'entry_fee' => 20, 'pool_fee' => 0]);

    Livewire::test(CheckIn::class)
        ->fillForm(['event_id' => $event->id, 'member_id' => $member->id])
        ->callAction('checkIn', data: ['checked_in_at' => now(), 'payment_method' => 'venmo'])
        ->assertHasNoActionErrors();

    expect($member->fresh()->isOneTimeMethodLocked())->toBeTrue();

    $this->irregular->update(['one_time_payment_exempt' => true]);
    expect($member->fresh()->isOneTimeMethodLocked())->toBeFalse();
});

test('a non-one-time method never locks anything out', function () {
    $member = clearMember($this->irregular);
    $eventOne = Event::factory()->create(['event_date' => now()->toDateString(), 'entry_fee' => 20, 'pool_fee' => 0]);
    $eventTwo = Event::factory()->create(['event_date' => now()->addMonth()->toDateString(), 'entry_fee' => 20, 'pool_fee' => 0, 'door_prepay_enabled' => true]);

    foreach ([$eventOne, $eventTwo] as $event) {
        Livewire::test(CheckIn::class)
            ->fillForm(['event_id' => $event->id, 'member_id' => $member->id])
            ->callAction('checkIn', data: [
                'checked_in_at' => now(),
                'payment_method' => 'comp',
            ])
            ->assertHasNoActionErrors();
    }

    $member->refresh();
    expect($member->hasUsedOneTimeMethod())->toBeFalse()
        ->and(Attendance::where('member_id', $member->id)->count())->toBe(2);
});

test('a venmo check-in adds the configured transaction fee to amount_paid', function () {
    $member = clearMember($this->irregular);
    $event = Event::factory()->create(['event_date' => now()->toDateString(), 'entry_fee' => 20, 'pool_fee' => 0]);

    Livewire::test(CheckIn::class)
        ->fillForm(['event_id' => $event->id, 'member_id' => $member->id])
        ->callAction('checkIn', data: [
            'checked_in_at' => now(),
            'payment_method' => 'venmo',
        ])
        ->assertHasNoActionErrors();

    $attendance = Attendance::where('member_id', $member->id)->where('event_id', $event->id)->firstOrFail();
    expect((float) $attendance->amount_paid)->toEqual(22.0);
});

test('the one-time lock never applies to a subscription purchase — venmo can be used repeatedly for membership', function () {
    $member = clearMember($this->irregular, ['subscription_eligible' => true]);

    Livewire::test(CheckIn::class)
        ->fillForm(['member_id' => $member->id])
        ->callAction('purchaseSubscription', data: [
            'add_on_id' => $this->entry->id,
            'desired_start' => now()->startOfMonth(),
            'duration_months' => '1',
            'payment_method' => 'venmo',
        ])
        ->assertHasNoActionErrors();

    $member->refresh();
    // Buying membership by Venmo never stamps hospitality_note or locks the
    // method out — that gate is entry-only (see Member::hasUsedOneTimeMethod()).
    expect($member->hasUsedOneTimeMethod())->toBeFalse()
        ->and($member->hospitality_note)->toBeNull();

    // A second month, still by Venmo, is likewise unrestricted.
    Livewire::test(CheckIn::class)
        ->fillForm(['member_id' => $member->id])
        ->callAction('purchaseSubscription', data: [
            'add_on_id' => $this->entry->id,
            'desired_start' => now()->addMonthNoOverflow()->startOfMonth(),
            'duration_months' => '1',
            'payment_method' => 'venmo',
        ])
        ->assertHasNoActionErrors();

    expect(Subscription::where('member_id', $member->id)->count())->toBe(2);

    // But the entry check-in field is still gated by the desk's own
    // one-time history (empty here), and unrelated to the subscription
    // purchases above.
    $event = Event::factory()->create(['event_date' => now()->toDateString(), 'entry_fee' => 20]);
    Livewire::test(CheckIn::class)
        ->fillForm(['event_id' => $event->id, 'member_id' => $member->id])
        ->callAction('checkIn', data: ['checked_in_at' => now(), 'payment_method' => 'venmo'])
        ->assertHasNoActionErrors();
});

test('a standalone venmo subscription purchase adds the transaction fee to the recorded amount', function () {
    $member = clearMember($this->irregular, ['subscription_eligible' => true]);

    Livewire::test(CheckIn::class)
        ->fillForm(['member_id' => $member->id])
        ->callAction('purchaseSubscription', data: [
            'add_on_id' => $this->entry->id,
            'desired_start' => now()->startOfMonth(),
            'duration_months' => '1',
            'payment_method' => 'venmo',
        ])
        ->assertHasNoActionErrors();

    $subscription = Subscription::where('member_id', $member->id)->firstOrFail();
    expect((float) $subscription->amount_paid)->toEqual(62.0);
});

test('a venmo day pass is still one-time-restricted (entry-tier) and includes the transaction fee', function () {
    $member = clearMember($this->irregular);
    $eventOne = Event::factory()->create(['event_date' => now()->toDateString(), 'pool_fee' => 15]);
    $eventTwo = Event::factory()->create(['event_date' => now()->toDateString(), 'pool_fee' => 15]);

    Livewire::test(CheckIn::class)
        ->fillForm(['member_id' => $member->id])
        ->callAction('purchaseAddOnDayPass', data: [
            'add_on_id' => $this->pool->id,
            'event_id' => $eventOne->id,
            'payment_method' => 'venmo',
        ])
        ->assertHasNoActionErrors();

    $pass = AddOnDayPass::where('member_id', $member->id)->where('event_id', $eventOne->id)->firstOrFail();
    expect((float) $pass->amount_paid)->toEqual(17.0);

    $member->refresh();
    expect($member->hasUsedOneTimeMethod())->toBeTrue();

    Livewire::test(CheckIn::class)
        ->fillForm(['member_id' => $member->id])
        ->callAction('purchaseAddOnDayPass', data: [
            'add_on_id' => $this->pool->id,
            'event_id' => $eventTwo->id,
            'payment_method' => 'venmo',
        ])
        ->assertHasActionErrors(['payment_method']);

    expect(AddOnDayPass::where('member_id', $member->id)->where('event_id', $eventTwo->id)->exists())->toBeFalse();
});

test('the register-guest action is hidden until the host has been checked in tonight', function () {
    $member = clearMember($this->irregular);
    $event = Event::factory()->create(['event_date' => now()->toDateString(), 'entry_fee' => 20]);

    Livewire::test(CheckIn::class)
        ->fillForm(['event_id' => $event->id, 'member_id' => $member->id])
        ->assertActionHidden('registerGuest');
});

test('the register-guest action is hidden for a prepaid host who has not yet arrived', function () {
    $member = clearMember($this->irregular);
    $event = Event::factory()->create(['event_date' => now()->addMonth()->toDateString(), 'entry_fee' => 40]);
    Attendance::factory()->for($member)->for($event)->create(['checked_in_at' => null]);

    Livewire::test(CheckIn::class)
        ->fillForm(['event_id' => $event->id, 'member_id' => $member->id])
        ->assertActionHidden('registerGuest');
});

test('the register-guest action becomes visible once the host is checked in', function () {
    $member = returningMember($this->irregular);
    $event = Event::factory()->create(['event_date' => now()->toDateString(), 'entry_fee' => 20]);

    Livewire::test(CheckIn::class)
        ->fillForm(['event_id' => $event->id, 'member_id' => $member->id])
        ->callAction('checkIn', data: ['payment_method' => 'comp', 'checked_in_at' => now()])
        ->assertHasNoActionErrors()
        ->assertActionVisible('registerGuest');
});

test('the register-guest action is hidden when the checked-in host is on probation', function () {
    MembershipSetting::current()->update(['probation_period_days' => 90]);
    $member = clearMember($this->irregular); // first entry is tonight's check-in
    $event = Event::factory()->create(['event_date' => now()->toDateString(), 'entry_fee' => 20]);

    Livewire::test(CheckIn::class)
        ->fillForm(['event_id' => $event->id, 'member_id' => $member->id])
        ->callAction('checkIn', data: ['payment_method' => 'comp', 'checked_in_at' => now()])
        ->assertHasNoActionErrors()
        ->assertActionHidden('registerGuest')
        ->assertSee('On probation — cannot bring a guest yet.');
});

test('a host on probation can register a guest when the club allows guests during probation', function () {
    MembershipSetting::current()->update(['probation_period_days' => 90, 'guests_allowed_during_probation' => true]);
    $member = clearMember($this->irregular); // first entry is tonight's check-in
    $event = Event::factory()->create(['event_date' => now()->toDateString(), 'entry_fee' => 20]);

    Livewire::test(CheckIn::class)
        ->fillForm(['event_id' => $event->id, 'member_id' => $member->id])
        ->callAction('checkIn', data: ['payment_method' => 'comp', 'checked_in_at' => now()])
        ->assertHasNoActionErrors()
        ->assertActionVisible('registerGuest')
        ->assertDontSee('On probation — cannot bring a guest yet.');
});

test('with guests switched off, the register-guest action is hidden with no probation note, and a forged call creates nothing', function () {
    MembershipSetting::current()->update(['guests_enabled' => false]);
    $member = clearMember($this->irregular);
    $event = Event::factory()->create(['event_date' => now()->toDateString(), 'entry_fee' => 20]);

    Livewire::test(CheckIn::class)
        ->fillForm(['event_id' => $event->id, 'member_id' => $member->id])
        ->callAction('checkIn', data: ['payment_method' => 'comp', 'checked_in_at' => now()])
        ->assertHasNoActionErrors()
        ->assertActionHidden('registerGuest')
        ->assertDontSee('On probation — cannot bring a guest yet.');

    expect($member->fresh()->canSponsorGuests())->toBeFalse()
        ->and(Member::where('sponsor_id', $member->id)->exists())->toBeFalse();
});

test('registering a guest creates a Guest-category member linked to the sponsor', function () {
    $member = returningMember($this->irregular);
    $event = Event::factory()->create(['event_date' => now()->toDateString(), 'entry_fee' => 20]);

    Livewire::test(CheckIn::class)
        ->fillForm(['event_id' => $event->id, 'member_id' => $member->id])
        ->callAction('checkIn', data: ['payment_method' => 'comp', 'checked_in_at' => now()])
        ->assertHasNoActionErrors()
        ->callAction('registerGuest', data: [
            'username' => 'jamieguestly',
            'preferred_name' => 'Jamie',
            'first_name' => 'Jamie',
            'last_name' => 'Guestly',
            'email' => 'jamie.guestly@example.com',
        ])
        ->assertHasNoActionErrors();

    $guest = Member::where('first_name', 'Jamie')->where('last_name', 'Guestly')->firstOrFail();
    expect($guest->category->name)->toBe('Guest')
        ->and($guest->sponsor_id)->toBe($member->id)
        ->and($guest->username)->toBe('jamieguestly')
        ->and($guest->preferred_name)->toBe('Jamie')
        ->and($guest->email)->toBe('jamie.guestly@example.com')
        ->and($guest->notes)->toContain('Guest of');
});

test('registering a guest requires username, preferred name, first/last name, and email', function () {
    $member = returningMember($this->irregular);
    $event = Event::factory()->create(['event_date' => now()->toDateString(), 'entry_fee' => 20]);

    Livewire::test(CheckIn::class)
        ->fillForm(['event_id' => $event->id, 'member_id' => $member->id])
        ->callAction('checkIn', data: ['payment_method' => 'comp', 'checked_in_at' => now()])
        ->assertHasNoActionErrors()
        ->callAction('registerGuest', data: [
            'username' => '',
            'preferred_name' => '',
            'first_name' => '',
            'last_name' => '',
            'email' => '',
        ])
        ->assertHasActionErrors(['username', 'preferred_name', 'first_name', 'last_name', 'email']);
});

test('registering a guest requires dob once "appears to be under 21" is checked', function () {
    $member = returningMember($this->irregular);
    $event = Event::factory()->create(['event_date' => now()->toDateString(), 'entry_fee' => 20]);

    Livewire::test(CheckIn::class)
        ->fillForm(['event_id' => $event->id, 'member_id' => $member->id])
        ->callAction('checkIn', data: ['payment_method' => 'comp', 'checked_in_at' => now()])
        ->assertHasNoActionErrors()
        ->callAction('registerGuest', data: [
            'username' => 'jamieguestly',
            'preferred_name' => 'Jamie',
            'first_name' => 'Jamie',
            'last_name' => 'Guestly',
            'email' => 'jamie.guestly@example.com',
            'appears_under_21' => true,
        ])
        ->assertHasActionErrors(['dob']);

    expect(Member::where('username', 'jamieguestly')->exists())->toBeFalse();
});

test('registering a guest captures dob when "appears to be under 21" is checked and dob provided', function () {
    $member = returningMember($this->irregular);
    $event = Event::factory()->create(['event_date' => now()->toDateString(), 'entry_fee' => 20]);

    Livewire::test(CheckIn::class)
        ->fillForm(['event_id' => $event->id, 'member_id' => $member->id])
        ->callAction('checkIn', data: ['payment_method' => 'comp', 'checked_in_at' => now()])
        ->assertHasNoActionErrors()
        ->callAction('registerGuest', data: [
            'username' => 'jamieguestly',
            'preferred_name' => 'Jamie',
            'first_name' => 'Jamie',
            'last_name' => 'Guestly',
            'email' => 'jamie.guestly@example.com',
            'appears_under_21' => true,
            'dob' => '2010-01-01',
        ])
        ->assertHasNoActionErrors();

    $guest = Member::where('username', 'jamieguestly')->firstOrFail();
    expect($guest->dob->toDateString())->toBe('2010-01-01');
});

test('registering a guest with a username already taken by another member is rejected', function () {
    Member::factory()->create(['username' => 'jamieguestly']);
    $member = returningMember($this->irregular);
    $event = Event::factory()->create(['event_date' => now()->toDateString(), 'entry_fee' => 20]);

    Livewire::test(CheckIn::class)
        ->fillForm(['event_id' => $event->id, 'member_id' => $member->id])
        ->callAction('checkIn', data: ['payment_method' => 'comp', 'checked_in_at' => now()])
        ->assertHasNoActionErrors()
        ->callAction('registerGuest', data: [
            'username' => 'jamieguestly',
            'preferred_name' => 'Jamie',
            'first_name' => 'Jamie',
            'last_name' => 'Guestly',
            'email' => 'jamie.guestly@example.com',
        ])
        ->assertHasActionErrors(['username']);
});

test('a registered guest is auto-assigned the next member_number, same as any other staff-created member', function () {
    $member = returningMember($this->irregular, ['member_number' => 41]);
    $event = Event::factory()->create(['event_date' => now()->toDateString(), 'entry_fee' => 20]);

    Livewire::test(CheckIn::class)
        ->fillForm(['event_id' => $event->id, 'member_id' => $member->id])
        ->callAction('checkIn', data: ['payment_method' => 'comp', 'checked_in_at' => now()])
        ->assertHasNoActionErrors()
        ->callAction('registerGuest', data: [
            'username' => 'jamieguestly',
            'preferred_name' => 'Jamie',
            'first_name' => 'Jamie',
            'last_name' => 'Guestly',
            'email' => 'jamie.guestly@example.com',
        ])
        ->assertHasNoActionErrors();

    $guest = Member::where('first_name', 'Jamie')->where('last_name', 'Guestly')->firstOrFail();
    expect($guest->member_number)->toBe(42);
});

test('the newly registered guest is auto-selected and can be checked in for the event', function () {
    $member = returningMember($this->irregular);
    $event = Event::factory()->create(['event_date' => now()->toDateString(), 'entry_fee' => 20]);

    Livewire::test(CheckIn::class)
        ->fillForm(['event_id' => $event->id, 'member_id' => $member->id])
        ->callAction('checkIn', data: ['payment_method' => 'comp', 'checked_in_at' => now()])
        ->assertHasNoActionErrors()
        ->callAction('registerGuest', data: [
            'username' => 'jamieguestly',
            'preferred_name' => 'Jamie',
            'first_name' => 'Jamie',
            'last_name' => 'Guestly',
            'email' => 'jamie.guestly@example.com',
        ])
        ->assertHasNoActionErrors()
        ->assertActionVisible('checkIn')
        ->callAction('checkIn', data: ['payment_method' => 'comp', 'checked_in_at' => now()])
        ->assertHasNoActionErrors();

    $guest = Member::where('first_name', 'Jamie')->firstOrFail();
    expect(Attendance::where('member_id', $guest->id)->where('event_id', $event->id)->exists())->toBeTrue();
});

test('a door volunteer can register a guest once their host is checked in and not on probation', function () {
    $door = User::factory()->create(['active' => true, 'role' => Role::Door]);
    $this->actingAs($door);

    $member = returningMember($this->irregular);
    $event = Event::factory()->create(['event_date' => now()->toDateString(), 'entry_fee' => 20]);

    Livewire::test(CheckIn::class)
        ->fillForm(['event_id' => $event->id, 'member_id' => $member->id])
        ->callAction('checkIn', data: ['payment_method' => 'comp', 'checked_in_at' => now()])
        ->assertHasNoActionErrors()
        ->callAction('registerGuest', data: [
            'username' => 'jamieguestly',
            'preferred_name' => 'Jamie',
            'first_name' => 'Jamie',
            'last_name' => 'Guestly',
            'email' => 'jamie.guestly@example.com',
        ])
        ->assertHasNoActionErrors();

    expect(Member::where('first_name', 'Jamie')->where('sponsor_id', $member->id)->exists())->toBeTrue();
});

test('the event picker only includes today\'s events and door-prepay-enabled events', function () {
    $today = Event::factory()->create(['event_date' => today()->toDateString(), 'door_prepay_enabled' => false]);
    $futureFlagged = Event::factory()->create(['event_date' => now()->addMonth()->toDateString(), 'door_prepay_enabled' => true]);
    $futureUnflagged = Event::factory()->create(['event_date' => now()->addMonth()->toDateString(), 'door_prepay_enabled' => false]);

    $options = (new ReflectionClass(CheckIn::class))->getMethod('eventSelectQuery');
    $options->setAccessible(true);
    $ids = $options->invoke(null)->pluck('id');

    expect($ids)->toContain($today->id)
        ->toContain($futureFlagged->id)
        ->not->toContain($futureUnflagged->id);
});

test('a door-prepay event that has already ended drops off the event picker', function () {
    $pastFlagged = Event::factory()->create([
        'event_date' => now()->subDays(3)->toDateString(),
        'starts_at' => now()->subDays(3)->setTime(20, 0),
        'ends_at' => now()->subDays(3)->setTime(23, 0),
        'door_prepay_enabled' => true,
    ]);
    $futureFlagged = Event::factory()->create(['event_date' => now()->addMonth()->toDateString(), 'door_prepay_enabled' => true]);

    $options = (new ReflectionClass(CheckIn::class))->getMethod('eventSelectQuery');
    $options->setAccessible(true);
    $ids = $options->invoke(null)->pluck('id');

    expect($ids)->toContain($futureFlagged->id)
        ->not->toContain($pastFlagged->id)
        ->and($pastFlagged->isCurrentOrFuture())->toBeFalse()
        ->and($futureFlagged->isCurrentOrFuture())->toBeTrue();
});

test('a forged event_id for an already-ended door-prepay event is rejected', function () {
    $member = clearMember($this->irregular);
    $pastEvent = Event::factory()->create([
        'event_date' => now()->subDays(3)->toDateString(),
        'starts_at' => now()->subDays(3)->setTime(20, 0)->toDateTimeString(),
        'ends_at' => now()->subDays(3)->setTime(23, 0)->toDateTimeString(),
        'door_prepay_enabled' => true,
        'entry_fee' => 20,
    ]);

    // See the prepay_enabled-off forged-id test below: the abort_unless(403)
    // leaves the harness unable to assert action state, so the DB is the proof.
    Livewire::test(CheckIn::class)
        ->fillForm(['event_id' => $pastEvent->id, 'member_id' => $member->id])
        ->callAction('checkIn', data: ['payment_method' => 'comp', 'checked_in_at' => null]);

    expect(Attendance::where('member_id', $member->id)->where('event_id', $pastEvent->id)->exists())->toBeFalse();
});

test('once prepay_enabled is off, the event picker stops including door-prepay-enabled future events, restores once re-enabled', function () {
    MembershipSetting::current()->update(['prepay_enabled' => false]);
    $today = Event::factory()->create(['event_date' => today()->toDateString(), 'door_prepay_enabled' => false]);
    $futureFlagged = Event::factory()->create(['event_date' => now()->addMonth()->toDateString(), 'door_prepay_enabled' => true]);

    $options = (new ReflectionClass(CheckIn::class))->getMethod('eventSelectQuery');
    $options->setAccessible(true);
    $ids = $options->invoke(null)->pluck('id');

    expect($ids)->toContain($today->id)
        ->not->toContain($futureFlagged->id);

    MembershipSetting::current()->update(['prepay_enabled' => true]);

    $ids = $options->invoke(null)->pluck('id');
    expect($ids)->toContain($futureFlagged->id);
});

test('a forged event_id for a future door-prepay event is rejected once prepay_enabled is off', function () {
    MembershipSetting::current()->update(['prepay_enabled' => false]);
    $member = clearMember($this->irregular);
    $futureEvent = Event::factory()->create([
        'event_date' => now()->addMonth()->toDateString(),
        'starts_at' => now()->addMonth()->setTime(20, 0)->toDateTimeString(),
        'ends_at' => now()->addMonth()->setTime(23, 0)->toDateTimeString(),
        'door_prepay_enabled' => true,
        'entry_fee' => 20,
    ]);

    // event_id is forged directly via fillForm, bypassing the picker's own
    // (already-correct) options entirely -- proves checkInAction's own
    // server-side re-check is what actually stops this. No
    // ->assertHasNoActionErrors() chained here: the abort_unless(...,403)
    // firing leaves Filament's test harness unable to inspect the action's
    // post-call state cleanly, the same Livewire/abort_unless interaction
    // already seen in the Manager-perk and Pool rounds -- the resulting DB
    // state is what actually proves the fix.
    Livewire::test(CheckIn::class)
        ->fillForm(['event_id' => $futureEvent->id, 'member_id' => $member->id])
        ->callAction('checkIn', data: ['payment_method' => 'comp', 'checked_in_at' => now()]);

    expect(Attendance::where('member_id', $member->id)->where('event_id', $futureEvent->id)->exists())->toBeFalse();
});

test('a forged event_id for a future event that never opted into door prepay is rejected even with prepay_enabled on', function () {
    $member = clearMember($this->irregular);
    $futureEvent = Event::factory()->create([
        'event_date' => now()->addMonth()->toDateString(),
        'starts_at' => now()->addMonth()->setTime(20, 0)->toDateTimeString(),
        'ends_at' => now()->addMonth()->setTime(23, 0)->toDateTimeString(),
        'door_prepay_enabled' => false,
        'entry_fee' => 20,
    ]);

    // Same forged-payload shape as the prepay_enabled-off test above; the
    // global setting is on here, so only the event's own opt-in stops it.
    Livewire::test(CheckIn::class)
        ->fillForm(['event_id' => $futureEvent->id, 'member_id' => $member->id])
        ->callAction('checkIn', data: ['payment_method' => 'comp', 'checked_in_at' => now()]);

    expect(Attendance::where('member_id', $member->id)->where('event_id', $futureEvent->id)->exists())->toBeFalse();
});

test('a pre-existing prepay attendance row still works via markArrivedAction after prepay_enabled is turned off', function () {
    $member = clearMember($this->irregular);
    $futureEvent = Event::factory()->create([
        'event_date' => now()->addMonth()->toDateString(),
        'door_prepay_enabled' => true,
        'entry_fee' => 20,
    ]);
    $attendance = Attendance::factory()->for($member)->for($futureEvent)->create(['checked_in_at' => null, 'amount_paid' => 20]);

    MembershipSetting::current()->update(['prepay_enabled' => false]);
    // Arrival waits for the event itself.
    $this->travelTo($futureEvent->event_date->copy()->setTime(21, 0));

    Livewire::test(CheckIn::class)
        ->fillForm(['event_id' => $futureEvent->id, 'member_id' => $member->id])
        ->callAction('markArrived')
        ->assertHasNoActionErrors();

    expect($attendance->refresh()->checked_in_at)->not->toBeNull();
});

test('the event picker includes an event that spans midnight, once event_date alone no longer says "today"', function () {
    // event_date is "yesterday" from the perspective of 1am -- without the
    // starts_at/ends_at window, this event would vanish from the picker the
    // moment the clock passed midnight, even though it's still running.
    $spansMidnight = Event::factory()->create([
        'event_date' => '2026-07-18',
        'starts_at' => '2026-07-18 22:00:00',
        'ends_at' => '2026-07-19 02:00:00',
        'door_prepay_enabled' => false,
    ]);

    $this->travelTo(Carbon::parse('2026-07-19 01:00:00'));

    $options = (new ReflectionClass(CheckIn::class))->getMethod('eventSelectQuery');
    $options->setAccessible(true);
    $ids = $options->invoke(null)->pluck('id');

    expect($ids)->toContain($spansMidnight->id);
});

test('the event picker respects the configured buffer around starts_at/ends_at, and excludes an event outside it', function () {
    $spansMidnight = Event::factory()->create([
        'event_date' => '2026-07-18',
        'starts_at' => '2026-07-18 22:00:00',
        'ends_at' => '2026-07-19 02:00:00',
        'door_prepay_enabled' => false,
    ]);

    // 20 minutes past ends_at -- outside the default 15-minute buffer, and
    // event_date ("2026-07-18") no longer matches "today" either.
    $this->travelTo(Carbon::parse('2026-07-19 02:20:00'));

    $options = (new ReflectionClass(CheckIn::class))->getMethod('eventSelectQuery');
    $options->setAccessible(true);

    expect($options->invoke(null)->pluck('id'))->not->toContain($spansMidnight->id);

    MembershipSetting::current()->update(['event_window_buffer_minutes' => 30]);

    expect($options->invoke(null)->pluck('id'))->toContain($spansMidnight->id);
});

test('defaultEventId auto-selects an event that spans midnight when it\'s the only one running', function () {
    Event::factory()->create([
        'event_date' => '2026-07-18',
        'starts_at' => '2026-07-18 22:00:00',
        'ends_at' => '2026-07-19 02:00:00',
        'door_prepay_enabled' => false,
    ]);

    $this->travelTo(Carbon::parse('2026-07-19 01:00:00'));

    $method = (new ReflectionClass(CheckIn::class))->getMethod('defaultEventId');
    $method->setAccessible(true);

    Livewire::test(CheckIn::class)
        ->assertSet('data.event_id', $method->invoke(null));
});

test('a door-prepay event with a future starts_at/ends_at stays selectable regardless of the window', function () {
    $prepay = Event::factory()->create([
        'event_date' => now()->addMonth()->toDateString(),
        'starts_at' => now()->addMonth()->setTime(20, 0),
        'ends_at' => now()->addMonth()->setTime(23, 0),
        'door_prepay_enabled' => true,
    ]);

    $options = (new ReflectionClass(CheckIn::class))->getMethod('eventSelectQuery');
    $options->setAccessible(true);

    expect($options->invoke(null)->pluck('id'))->toContain($prepay->id);
});

test('Event::isCurrentlyActive is true for a same-day event and false for a future door-prepay event', function () {
    // Times pinned to each event's own date: the factory's are on a random
    // past day, which can be last night and still inside the window buffer.
    $today = Event::factory()->create(['event_date' => today()->toDateString(), 'starts_at' => today(), 'ends_at' => today()->endOfDay()]);
    $nextMonth = now()->addMonth();
    $future = Event::factory()->create(['event_date' => $nextMonth->toDateString(), 'starts_at' => $nextMonth->copy()->setTime(20, 0), 'ends_at' => $nextMonth->copy()->setTime(23, 0), 'door_prepay_enabled' => true]);

    expect($today->isCurrentlyActive())->toBeTrue()
        ->and($future->isCurrentlyActive())->toBeFalse();
});

test('Event::isCurrentlyActive respects the starts_at/ends_at window (and its buffer) for an event spanning midnight', function () {
    $spansMidnight = Event::factory()->create([
        'event_date' => '2026-07-18',
        'starts_at' => '2026-07-18 22:00:00',
        'ends_at' => '2026-07-19 02:00:00',
    ]);

    $this->travelTo(Carbon::parse('2026-07-19 01:00:00'));
    expect($spansMidnight->fresh()->isCurrentlyActive())->toBeTrue();

    $this->travelTo(Carbon::parse('2026-07-19 02:20:00'));
    expect($spansMidnight->fresh()->isCurrentlyActive())->toBeFalse();
});

test('the event picker still works for a legacy event with no starts_at/ends_at set', function () {
    $legacy = Event::factory()->create([
        'event_date' => today()->toDateString(),
        'starts_at' => null,
        'ends_at' => null,
    ]);

    $options = (new ReflectionClass(CheckIn::class))->getMethod('eventSelectQuery');
    $options->setAccessible(true);

    expect($options->invoke(null)->pluck('id'))->toContain($legacy->id);
});

test('a same-day event stays off the picker until starts_at less the buffer, then stays on after it ends', function () {
    $tonight = Event::factory()->create([
        'event_date' => '2026-07-18',
        'starts_at' => '2026-07-18 21:00:00',
        'ends_at' => '2026-07-18 23:00:00',
        'door_prepay_enabled' => false,
    ]);

    $options = (new ReflectionClass(CheckIn::class))->getMethod('eventSelectQuery');
    $options->setAccessible(true);

    $this->travelTo(Carbon::parse('2026-07-18 10:00:00'));
    expect($options->invoke(null)->pluck('id'))->not->toContain($tonight->id)
        ->and($tonight->fresh()->isCurrentlyActive())->toBeFalse();

    // Default 15-minute buffer.
    $this->travelTo(Carbon::parse('2026-07-18 20:45:00'));
    expect($options->invoke(null)->pluck('id'))->toContain($tonight->id)
        ->and($tonight->fresh()->isCurrentlyActive())->toBeTrue();

    $this->travelTo(Carbon::parse('2026-07-18 23:50:00'));
    expect($options->invoke(null)->pluck('id'))->toContain($tonight->id)
        ->and($tonight->fresh()->isCurrentlyActive())->toBeTrue();
});

test('a forged event_id for a same-day event that has not started yet checks nobody in', function () {
    $this->travelTo(Carbon::parse('2026-07-18 10:00:00'));
    $member = clearMember($this->irregular);
    $tonight = Event::factory()->create([
        'event_date' => '2026-07-18',
        'starts_at' => '2026-07-18 21:00:00',
        'ends_at' => '2026-07-18 23:00:00',
        'entry_fee' => 0,
        'door_prepay_enabled' => false,
    ]);

    try {
        Livewire::test(CheckIn::class)
            ->set('data.event_id', $tonight->id)
            ->set('data.member_id', $member->id)
            ->callAction('checkIn', data: ['payment_method' => 'comp']);
    } catch (Throwable) {
        // A hidden or aborted action -- either way, nothing may be written.
    }

    expect(Attendance::where('member_id', $member->id)->exists())->toBeFalse();
});

test('a door-prepay event later today is offered before it starts, as a prepay with no arrival time', function () {
    $this->travelTo(Carbon::parse('2026-07-18 10:00:00'));
    $tonight = Event::factory()->create([
        'event_date' => '2026-07-18',
        'starts_at' => '2026-07-18 21:00:00',
        'ends_at' => '2026-07-18 23:00:00',
        'door_prepay_enabled' => true,
    ]);

    $options = (new ReflectionClass(CheckIn::class))->getMethod('eventSelectQuery');
    $options->setAccessible(true);

    expect($options->invoke(null)->pluck('id'))->toContain($tonight->id)
        ->and($tonight->isCurrentlyActive())->toBeFalse();

    $reason = (new ReflectionMethod(CheckIn::class, 'arrivalBlockedReason'))->invoke(new CheckIn, $tonight);
    expect($reason)->toBe('opens when the event starts');
});

test('a prepay for a future-month event creates a subscription covering that event\'s month, not today\'s', function () {
    $member = clearMember($this->irregular, ['subscription_eligible' => true]);
    $eventDate = now()->addMonths(2)->day(19);
    $event = Event::factory()->create(['event_date' => $eventDate->toDateString(), 'entry_fee' => 40, 'door_prepay_enabled' => true]);

    Livewire::test(CheckIn::class)
        ->fillForm(['event_id' => $event->id, 'member_id' => $member->id])
        ->fillForm(['subscription_regular_duration' => '1'], 'pricingForm')
        ->callAction('checkIn', data: [
            'payment_method' => 'comp',
            'checked_in_at' => null,
        ])
        ->assertHasNoActionErrors();

    $subscription = Subscription::where('member_id', $member->id)->where('add_on_id', $this->entry->id)->firstOrFail();
    expect($subscription->covered_month->toDateString())->toBe($eventDate->copy()->startOfMonth()->toDateString());
});

test('checkIn is hidden once the building is at capacity, and a recorded departure restores it', function () {
    MembershipSetting::current()->update(['venue_capacity' => 1]);
    $existingMember = clearMember($this->irregular, ['username' => 'already-here']);
    $event = Event::factory()->create(['event_date' => today()->toDateString(), 'entry_fee' => 20]);
    Attendance::factory()->for($existingMember)->for($event)->create(['checked_in_at' => now()]);

    $newMember = clearMember($this->irregular, ['username' => 'walk-in']);

    Livewire::test(CheckIn::class)
        ->fillForm(['event_id' => $event->id, 'member_id' => $newMember->id])
        ->assertActionHidden('checkIn');

    // "Record departures" moved to its own Dashboard widget — see
    // tests/Feature/RecordDeparturesWidgetTest.php for its own coverage.
    // This test only needs to confirm checkIn's own capacity gate reacts to
    // a departure recorded elsewhere.
    $this->actingAs($this->user);
    Livewire::test(RecordDeparturesWidget::class)
        ->callAction('recordDepartures', data: ['count' => 1]);

    Livewire::test(CheckIn::class)
        ->fillForm(['event_id' => $event->id, 'member_id' => $newMember->id])
        ->assertActionVisible('checkIn');
});

test('markArrivedAction is never blocked by capacity', function () {
    MembershipSetting::current()->update(['venue_capacity' => 1]);
    $existingMember = clearMember($this->irregular, ['username' => 'already-here']);
    $event = Event::factory()->create(['event_date' => now()->toDateString(), 'entry_fee' => 20]);
    Attendance::factory()->for($existingMember)->for($event)->create(['checked_in_at' => now()]);

    $prepaidMember = clearMember($this->irregular, ['username' => 'prepaid-guest']);
    $attendance = Attendance::factory()->for($prepaidMember)->for($event)->create(['checked_in_at' => null]);

    Livewire::test(CheckIn::class)
        ->fillForm(['event_id' => $event->id, 'member_id' => $prepaidMember->id])
        ->assertActionVisible('markArrived')
        ->callAction('markArrived')
        ->assertHasNoActionErrors();

    expect($attendance->refresh()->checked_in_at)->not->toBeNull();
});

test('markAsReturnedAction is hidden for an ordinary checked-in, non-departed attendance', function () {
    $member = clearMember($this->irregular);
    $event = Event::factory()->create(['event_date' => now()->toDateString(), 'entry_fee' => 20]);
    Attendance::factory()->for($member)->for($event)->create(['checked_in_at' => now(), 'departed_at' => null]);

    Livewire::test(CheckIn::class)
        ->fillForm(['event_id' => $event->id, 'member_id' => $member->id])
        ->assertActionHidden('markAsReturned');
});

test('markAsReturnedAction is visible once departed and clears departed_at without touching checked_in_at or amount_paid', function () {
    $member = clearMember($this->irregular);
    $event = Event::factory()->create(['event_date' => now()->toDateString(), 'entry_fee' => 20]);
    $checkedInAt = now()->subHour();
    $attendance = Attendance::factory()->for($member)->for($event)->create([
        'checked_in_at' => $checkedInAt,
        'departed_at' => now()->subMinutes(10),
        'amount_paid' => 20,
    ]);

    Livewire::test(CheckIn::class)
        ->fillForm(['event_id' => $event->id, 'member_id' => $member->id])
        ->assertActionVisible('markAsReturned')
        ->callAction('markAsReturned')
        ->assertHasNoActionErrors();

    $attendance->refresh();
    expect($attendance->departed_at)->toBeNull()
        ->and($attendance->checked_in_at->timestamp)->toBe($checkedInAt->timestamp)
        ->and((float) $attendance->amount_paid)->toEqual(20.0);
});

test('the back check-in table lists unarrived attendance for the selected event and marks arrived per row', function () {
    $member = clearMember($this->irregular);
    $event = Event::factory()->create(['event_date' => now()->toDateString(), 'entry_fee' => 40]);
    $attendance = Attendance::factory()->for($member)->for($event)->create([
        'checked_in_at' => null,
        'entry_fee' => 40,
        'amount_paid' => 40,
    ]);

    Livewire::test(CheckIn::class)
        ->fillForm(['event_id' => $event->id])
        ->assertCanSeeTableRecords([$attendance])
        ->callTableAction('markArrived', $attendance)
        ->assertHasNoTableActionErrors();

    expect($attendance->refresh()->checked_in_at)->not->toBeNull();
});

test('a prepaid member can\'t be marked arrived at a prepay event before it starts, from the card or the table', function () {
    $member = clearMember($this->irregular);
    $futureEvent = Event::factory()->create([
        'event_date' => now()->addWeek()->toDateString(),
        'door_prepay_enabled' => true,
        'entry_fee' => 20,
    ]);
    $attendance = Attendance::factory()->for($member)->for($futureEvent)->create(['checked_in_at' => null, 'amount_paid' => 20]);

    Livewire::test(CheckIn::class)
        ->fillForm(['event_id' => $futureEvent->id, 'member_id' => $member->id])
        ->assertActionDisabled('markArrived')
        ->assertTableActionDisabled('markArrived', $attendance);

    expect($attendance->refresh()->checked_in_at)->toBeNull();
});

test('a prepaid member can be marked arrived once the prepay event\'s day comes', function () {
    $member = clearMember($this->irregular);
    $futureEvent = Event::factory()->create([
        'event_date' => now()->addWeek()->toDateString(),
        'door_prepay_enabled' => true,
        'entry_fee' => 20,
    ]);
    $attendance = Attendance::factory()->for($member)->for($futureEvent)->create(['checked_in_at' => null, 'amount_paid' => 20]);

    $this->travelTo($futureEvent->event_date->copy()->setTime(21, 0));

    Livewire::test(CheckIn::class)
        ->fillForm(['event_id' => $futureEvent->id])
        ->assertTableActionEnabled('markArrived', $attendance)
        ->callTableAction('markArrived', $attendance)
        ->assertHasNoTableActionErrors();

    expect($attendance->refresh()->checked_in_at)->not->toBeNull();
});

test('the back check-in table renders as a responsive stacked layout, not one wide row of columns', function () {
    $member = clearMember($this->irregular, ['username' => 'layout-check']);
    $event = Event::factory()->create(['event_date' => now()->toDateString(), 'entry_fee' => 40]);
    Attendance::factory()->for($member)->for($event)->create([
        'checked_in_at' => null,
        'entry_fee' => 40,
        'amount_paid' => 40,
    ]);

    // Split::make() emits a `fi-ta-split` wrapper; a plain ->columns([TextColumn, ...])
    // table never does. This is what keeps the phone view off a horizontal scroll.
    expect(Livewire::test(CheckIn::class)->fillForm(['event_id' => $event->id])->html())
        ->toContain('fi-ta-split');
});

test('the back check-in table requires acknowledgement for a watchlisted row and blocks a banned one', function () {
    $watchlisted = clearMember($this->irregular, ['on_watchlist' => true, 'watchlist_reason' => 'See manager first']);
    $banned = clearMember($this->irregular, ['is_banned' => true, 'ban_reason' => 'Banned reason']);
    $event = Event::factory()->create(['event_date' => now()->toDateString()]);
    $watchlistedAttendance = Attendance::factory()->for($watchlisted)->for($event)->create(['checked_in_at' => null]);
    $bannedAttendance = Attendance::factory()->for($banned)->for($event)->create(['checked_in_at' => null]);

    Livewire::test(CheckIn::class)
        ->fillForm(['event_id' => $event->id])
        ->callTableAction('markArrived', $watchlistedAttendance)
        ->assertHasTableActionErrors(['acknowledged']);

    expect($watchlistedAttendance->refresh()->checked_in_at)->toBeNull();

    Livewire::test(CheckIn::class)
        ->fillForm(['event_id' => $event->id])
        ->callTableAction('markArrived', $watchlistedAttendance, data: ['acknowledged' => true])
        ->assertHasNoTableActionErrors();

    expect($watchlistedAttendance->refresh()->checked_in_at)->not->toBeNull();

    Livewire::test(CheckIn::class)
        ->fillForm(['event_id' => $event->id])
        ->callTableAction('markArrived', $bannedAttendance);

    expect($bannedAttendance->refresh()->checked_in_at)->toBeNull();
});

test('two guests registered with the same name but different usernames both register fine', function () {
    $member = returningMember($this->irregular);
    $event = Event::factory()->create(['event_date' => now()->toDateString(), 'entry_fee' => 20]);

    $livewire = Livewire::test(CheckIn::class)
        ->fillForm(['event_id' => $event->id, 'member_id' => $member->id])
        ->callAction('checkIn', data: ['payment_method' => 'comp', 'checked_in_at' => now()])
        ->assertHasNoActionErrors();

    $livewire->callAction('registerGuest', data: [
        'username' => 'jamieguestly1',
        'preferred_name' => 'Jamie',
        'first_name' => 'Jamie',
        'last_name' => 'Guestly',
        'email' => 'jamie1@example.com',
    ])
        ->assertHasNoActionErrors();

    // registerGuest auto-selected the first guest — re-select the host before registering a second one.
    $livewire->fillForm(['event_id' => $event->id, 'member_id' => $member->id])
        ->callAction('registerGuest', data: [
            'username' => 'jamieguestly2',
            'preferred_name' => 'Jamie',
            'first_name' => 'Jamie',
            'last_name' => 'Guestly',
            'email' => 'jamie2@example.com',
        ])
        ->assertHasNoActionErrors();

    $usernames = Member::where('first_name', 'Jamie')->where('last_name', 'Guestly')->pluck('username');
    expect($usernames->sort()->values()->all())->toBe(['jamieguestly1', 'jamieguestly2']);
});

test('once a member reaches the guest limit for the night, the action is replaced by a note', function () {
    MembershipSetting::current()->update(['max_guests_per_night' => 1]);
    $member = returningMember($this->irregular);
    $event = Event::factory()->create(['event_date' => now()->toDateString(), 'entry_fee' => 20]);

    $livewire = Livewire::test(CheckIn::class)
        ->fillForm(['event_id' => $event->id, 'member_id' => $member->id])
        ->callAction('checkIn', data: ['payment_method' => 'comp', 'checked_in_at' => now()->subMinute()])
        ->assertHasNoActionErrors()
        ->assertDontSee('Guest limit reached')
        ->callAction('registerGuest', data: [
            'username' => 'firstguest',
            'preferred_name' => 'First',
            'first_name' => 'First',
            'last_name' => 'Guest',
            'email' => 'first@example.com',
        ])
        ->assertHasNoActionErrors();

    // registerGuest auto-selected the new guest; re-select the host.
    $livewire->fillForm(['event_id' => $event->id, 'member_id' => $member->id])
        ->assertActionHidden('registerGuest')
        ->assertSee('Guest limit reached — 1 per member per night.');

    $attendance = Attendance::where('member_id', $member->id)->where('event_id', $event->id)->firstOrFail();
    expect($member->fresh()->hasGuestAllowanceLeft($attendance))->toBeFalse()
        ->and(Member::where('sponsor_id', $member->id)->count())->toBe(1);
});

test('guests registered on an earlier visit do not count toward tonight\'s guest limit', function () {
    MembershipSetting::current()->update(['max_guests_per_night' => 1]);
    $member = returningMember($this->irregular);
    $guestCategory = Category::firstOrCreate(['name' => 'Guest'], ['is_comped' => false]);
    $returningGuest = Member::factory()->create(['category_id' => $guestCategory->id, 'sponsor_id' => $member->id]);
    $returningGuest->forceFill(['created_at' => now()->subWeek()])->save();
    $event = Event::factory()->create(['event_date' => now()->toDateString(), 'entry_fee' => 20]);

    Livewire::test(CheckIn::class)
        ->fillForm(['event_id' => $event->id, 'member_id' => $member->id])
        ->callAction('checkIn', data: ['payment_method' => 'comp', 'checked_in_at' => now()->subMinute()])
        ->assertHasNoActionErrors()
        ->assertActionVisible('registerGuest')
        ->assertDontSee('Guest limit reached');
});

test('a member short of the visit minimum sees a note instead of Register a guest', function () {
    MembershipSetting::current()->update(['min_visits_before_guests' => 2]);
    $member = returningMember($this->irregular);
    $event = Event::factory()->create(['event_date' => now()->toDateString(), 'entry_fee' => 20]);

    // returningMember() has one visit last year; tonight's doesn't count.
    Livewire::test(CheckIn::class)
        ->fillForm(['event_id' => $event->id, 'member_id' => $member->id])
        ->callAction('checkIn', data: ['payment_method' => 'comp', 'checked_in_at' => now()->subMinute()])
        ->assertHasNoActionErrors()
        ->assertActionHidden('registerGuest')
        ->assertSee('Cannot bring a guest yet — needs 2 visits before tonight (has 1).');

    MembershipSetting::current()->update(['min_visits_before_guests' => 1]);

    Livewire::test(CheckIn::class)
        ->fillForm(['event_id' => $event->id, 'member_id' => $member->id])
        ->assertActionVisible('registerGuest')
        ->assertDontSee('Cannot bring a guest yet');
});

test('member search matches on username before falling back to name', function () {
    // Name search is off by default — enable it so the fallback tier has something to do.
    MembershipSetting::current()->update(['member_search_fields' => ['username', 'name']]);

    $usernameMatch = clearMember($this->irregular, ['username' => 'nightowl', 'first_name' => 'Alex', 'last_name' => 'Fox']);
    $nameMatch = clearMember($this->irregular, ['username' => 'jsmith99', 'first_name' => 'Owlvia', 'last_name' => 'Nightengale']);
    $unrelated = clearMember($this->irregular, ['username' => 'someoneelse', 'first_name' => 'No', 'last_name' => 'Match']);

    $method = (new ReflectionClass(CheckIn::class))->getMethod('searchMembers');
    $method->setAccessible(true);
    $results = $method->invoke(null, 'owl');

    expect($results->pluck('id'))
        ->toContain($usernameMatch->id)
        ->toContain($nameMatch->id)
        ->not->toContain($unrelated->id)
        ->and($results->first()->id)->toBe($usernameMatch->id);
});

test('member search caps total results and still fills remaining slots from name matches', function () {
    MembershipSetting::current()->update(['member_search_fields' => ['username', 'name']]);

    clearMember($this->irregular, ['username' => 'zzzmatch1']);
    clearMember($this->irregular, ['username' => 'someoneelse', 'first_name' => 'Zzz']);

    $method = (new ReflectionClass(CheckIn::class))->getMethod('searchMembers');
    $method->setAccessible(true);

    // Limit 1: the username match alone fills it, the name match is capped out.
    expect($method->invoke(null, 'zzz', 1))->toHaveCount(1);

    // Limit 2: the remaining slot is filled from the name-match tier.
    $both = $method->invoke(null, 'zzz', 2);
    expect($both)->toHaveCount(2)
        ->and($both->first()->username)->toBe('zzzmatch1');
});

test('an ineligible member with nothing to buy sees why up front, with no empty sell fold', function () {
    $member = clearMember($this->irregular);

    Livewire::test(CheckIn::class)
        ->fillForm(['member_id' => $member->id])
        ->assertSee('Not yet subscription-eligible')
        ->assertDontSee('Standalone — no event or check-in needed');
});

test('the sell fold appears once the member can buy a subscription', function () {
    $member = clearMember($this->irregular, ['subscription_eligible' => true]);

    Livewire::test(CheckIn::class)
        ->fillForm(['member_id' => $member->id])
        ->assertSee('Standalone — no event or check-in needed')
        ->assertDontSee('Not yet subscription-eligible');
});

test('the sell fold still appears for an ineligible member when a day pass is on sale', function () {
    $member = clearMember($this->irregular);
    Event::factory()->create(['event_date' => now()->toDateString(), 'entry_fee' => 20, 'pool_fee' => 15]);

    Livewire::test(CheckIn::class)
        ->fillForm(['member_id' => $member->id])
        ->assertSee('Not yet subscription-eligible')
        ->assertSee('Standalone — no event or check-in needed');
});

test('buttons that do not apply are left out rather than shown disabled', function () {
    $door = User::factory()->create(['active' => true, 'role' => Role::Door]);
    $this->actingAs($door);
    $member = clearMember($this->irregular);
    $event = Event::factory()->create(['event_date' => now()->toDateString(), 'entry_fee' => 20, 'pool_fee' => 0]);
    Attendance::factory()->create(['member_id' => $member->id, 'event_id' => $event->id, 'checked_in_at' => now(), 'amount_paid' => 20]);

    Livewire::test(CheckIn::class)
        ->fillForm(['event_id' => $event->id, 'member_id' => $member->id])
        ->assertSee('Checked in at')
        ->assertDontSee('Record a waiver signature')
        ->assertDontSee('Convert entry to subscription')
        ->assertDontSee('Mark as returned');
});

test('voucher credit stays available, and pays toward it, when a subscription covers tonight', function () {
    // $20 entry is fully covered by the $25 subscription credit, so the only
    // thing owed is the $60 subscription itself.
    $member = clearMember($this->irregular, ['subscription_eligible' => true]);
    $event = Event::factory()->create(['event_date' => now()->toDateString(), 'entry_fee' => 20, 'pool_fee' => 0]);
    Voucher::factory()->for($member)->create(['amount' => 100, 'recorded_by' => $this->user->id]);

    $page = Livewire::test(CheckIn::class)
        ->set('data.event_id', $event->id)
        ->set('data.member_id', $member->id)
        // set(), not fillForm(): fillForm() fills the whole form, which
        // applied the field's default and hid that ticking the box in the
        // browser left the amount empty.
        ->set('pricingData.subscription_regular_duration', '1')
        ->set('pricingData.apply_voucher', true)
        ->assertSet('pricingData.voucher_amount', 60)
        ->fillForm(['voucher_reason' => 'reward'], 'pricingForm');

    expect($page->instance()->getLiveDueTotal())->toEqual(0.0);

    $page->callAction('checkIn', data: ['payment_method' => 'comp', 'checked_in_at' => now()])->assertHasNoActionErrors();

    $subscription = Subscription::where('member_id', $member->id)->sole();
    expect($subscription->amount_paid)->toEqual(0)
        ->and($subscription->voucher_coverage)->toEqual(60)
        ->and($subscription->payment_method)->toBe(PaymentMethod::VOUCHER)
        ->and($member->voucherBalance())->toEqual(40.0);
});

test('a standalone subscription purchase can be paid partly with voucher credit', function () {
    $member = clearMember($this->irregular, ['subscription_eligible' => true]);
    Voucher::factory()->for($member)->create(['amount' => 40, 'recorded_by' => $this->user->id]);

    Livewire::test(CheckIn::class)
        ->fillForm(['member_id' => $member->id])
        ->callAction('purchaseSubscription', data: [
            'add_on_id' => $this->entry->id,
            'desired_start' => now()->startOfMonth(),
            'duration_months' => '1',
            'payment_method' => 'comp',
            'apply_voucher' => true,
            'voucher_amount' => 75,
            'voucher_reason' => 'reward',
        ])
        ->assertHasNoActionErrors();

    $subscription = Subscription::where('member_id', $member->id)->sole();
    expect($subscription->amount_paid)->toEqual(20)
        ->and($subscription->voucher_coverage)->toEqual(40)
        ->and($subscription->payment_method)->toBe('comp')
        ->and(Voucher::where('subscription_id', $subscription->id)->sole())
        ->amount->toEqual(-40)
        ->attendance_id->toBeNull()
        ->and($member->voucherBalance())->toEqual(0.0);
});

test('the prepaid list follows the event picker when switching between events', function () {
    // The table used to read the selected event when it was built, before a
    // new pick was applied, so it showed the previously selected event's
    // prepays: tonight listed the future event's, and the future one none.
    $member = clearMember($this->irregular);
    $tonight = Event::factory()->create(['name' => 'Tonight', 'event_date' => today()->toDateString(), 'entry_fee' => 20]);
    $future = Event::factory()->create(['name' => 'Later', 'event_date' => today()->addWeek()->toDateString(), 'entry_fee' => 20, 'door_prepay_enabled' => true]);
    $prepay = Attendance::factory()->create(['event_id' => $future->id, 'checked_in_at' => null]);

    Livewire::test(CheckIn::class)
        ->fillForm(['member_id' => $member->id, 'event_id' => $future->id])
        ->assertCanSeeTableRecords([$prepay])
        // set(), not fillForm(): fillForm() ends with an extra refresh that
        // rebuilds the table and hides the bug. A live picker change in the
        // browser is a single update, like set().
        ->set('data.event_id', $tonight->id)
        ->assertCanNotSeeTableRecords([$prepay])
        ->set('data.event_id', $future->id)
        ->assertCanSeeTableRecords([$prepay]);
});

test('the desk says when subscriptions do not cover the selected event', function () {
    $member = clearMember($this->irregular);
    $covered = Event::factory()->create(['event_date' => today()->toDateString(), 'starts_at' => today(), 'entry_fee' => 20, 'pool_fee' => 0]);
    $notCovered = Event::factory()->create(['event_date' => today()->toDateString(), 'starts_at' => today(), 'entry_fee' => 20, 'pool_fee' => 0, 'subscriptions_apply' => false]);

    Livewire::test(CheckIn::class)
        ->fillForm(['event_id' => $covered->id, 'member_id' => $member->id])
        ->assertDontSee('Subscriptions don&#039;t cover this event', false)
        ->fillForm(['event_id' => $notCovered->id, 'member_id' => $member->id])
        ->assertSee('Subscriptions don&#039;t cover this event', false);
});
