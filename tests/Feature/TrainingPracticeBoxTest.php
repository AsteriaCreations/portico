<?php

use App\Enums\AddOnKind;
use App\Enums\Role;
use App\Filament\Admin\Pages\CheckIn;
use App\Models\AddOn;
use App\Models\Category;
use App\Models\Event;
use App\Models\Member;
use App\Models\MembershipSetting;
use App\Models\PaymentMethod;
use App\Models\Register;
use App\Models\RegisterShift;
use App\Models\User;
use App\Services\RegisterShiftService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

uses(RefreshDatabase::class);

beforeEach(function () {
    MembershipSetting::current()->update(['register_shifts_enabled' => true]);
    PaymentMethod::forgetCashCodes();

    $this->irregular = Category::factory()->create(['name' => 'Irregular', 'is_comped' => false]);
    $this->user = User::factory()->create(['active' => true, 'role' => Role::Door]);
    $this->actingAs($this->user);

    AddOn::create(['name' => AddOn::ENTRY_NAME, 'kind' => AddOnKind::Entry, 'subscribable' => true]);

    $this->register = Register::factory()->create();
    $this->member = Member::factory()->create([
        'category_id' => $this->irregular->id,
        'dob' => '1990-01-01',
        'is_banned' => false,
        'on_watchlist' => false,
        'first_name' => 'Pat',
        'last_name' => 'Doe',
        'email' => 'pat@example.com',
    ]);
    $this->event = Event::factory()->create(['event_date' => now()->toDateString(), 'entry_fee' => 20, 'pool_fee' => 0]);
});

function practiceDesk(): Testable
{
    session(['checkin.training_mode' => true]);

    return Livewire::test(CheckIn::class)->set('registerId', test()->register->id);
}

function cashOffered(Testable $desk): bool
{
    $options = (fn (): array => $this->paymentMethodOptions($this->getOpenShift()))->call($desk->instance());

    return array_key_exists('cash', $options);
}

test('training mode offers no cash until the practice box is opened, and then does', function () {
    $desk = practiceDesk()
        ->assertActionHidden('openShift')
        ->assertActionVisible('openPracticeBox');

    expect(cashOffered($desk))->toBeFalse();

    $desk->callAction('openPracticeBox', data: ['opening_count' => 100])
        ->assertActionHidden('openPracticeBox')
        ->assertSee('Practice box open since')
        ->assertSee('expected now $100.00');

    expect(cashOffered($desk))->toBeTrue()
        ->and(RegisterShift::count())->toBe(0);
});

test('training mode ignores the real box: it is neither shown nor counted', function () {
    $shift = app(RegisterShiftService::class)->openShift($this->register, $this->user, 50);

    $desk = practiceDesk()
        ->assertActionVisible('openPracticeBox')
        ->assertActionHidden('recordDrop')
        ->assertActionHidden('closeShift');

    expect($desk->instance()->getOpenShift())->toBeNull()
        ->and(cashOffered($desk))->toBeFalse();

    $desk->callAction('openPracticeBox', data: ['opening_count' => 100])
        ->fillForm(['event_id' => $this->event->id, 'member_id' => $this->member->id])
        ->callAction('checkIn', data: ['payment_method' => 'cash', 'checked_in_at' => now()])
        ->assertHasNoActionErrors();

    expect(app(RegisterShiftService::class)->expectedClosingCountCents($shift->fresh()))->toBe(5000)
        ->and($shift->fresh()->closed_at)->toBeNull();
});

test('a practice cash check-in, drop and other payment move the expected count', function () {
    $desk = practiceDesk()
        ->callAction('openPracticeBox', data: ['opening_count' => 100])
        ->fillForm(['event_id' => $this->event->id, 'member_id' => $this->member->id])
        ->callAction('checkIn', data: ['payment_method' => 'cash', 'checked_in_at' => now()])
        ->assertHasNoActionErrors()
        ->assertSee('expected now $120.00');

    $desk->callAction('recordPracticeOtherPayment', data: ['payment_method' => 'cash', 'amount' => 5, 'notation' => 'Raffle'])
        ->callAction('recordPracticeOtherPayment', data: ['payment_method' => 'venmo', 'amount' => 7, 'notation' => 'Raffle'])
        ->callAction('recordPracticeDrop', data: ['amount' => 25])
        ->assertSee('expected now $100.00');

    $box = $desk->instance()->practiceBox();

    expect($box['cash'])->toBe(2000)
        ->and($box['other'])->toBe(500)
        ->and($box['drops'])->toBe(2500);
});

test('a practice check-in paid electronically leaves the practice box alone', function () {
    $desk = practiceDesk()
        ->callAction('openPracticeBox', data: ['opening_count' => 100])
        ->fillForm(['event_id' => $this->event->id, 'member_id' => $this->member->id])
        ->callAction('checkIn', data: ['payment_method' => 'venmo', 'checked_in_at' => now()]);

    expect($desk->instance()->practiceBox()['cash'])->toBe(0);
});

test('closing the practice box reports over or short against the expected count and clears it', function () {
    $desk = practiceDesk()
        ->callAction('openPracticeBox', data: ['opening_count' => 100])
        ->fillForm(['event_id' => $this->event->id, 'member_id' => $this->member->id])
        ->callAction('checkIn', data: ['payment_method' => 'cash', 'checked_in_at' => now()])
        ->callAction('closePracticeBox', data: ['closing_count' => 115])
        ->assertNotified('Practice box closed — $5.00 short')
        ->assertActionVisible('openPracticeBox');

    expect($desk->instance()->practiceBox())->toBeNull()
        ->and(RegisterShift::count())->toBe(0);
});

test('the practice box follows the drop-before-close rule', function () {
    MembershipSetting::current()->update(['require_drop_before_close' => true]);

    practiceDesk()
        ->callAction('openPracticeBox', data: ['opening_count' => 100])
        ->assertActionVisible('closePracticeBox')
        ->fillForm(['event_id' => $this->event->id, 'member_id' => $this->member->id])
        ->callAction('checkIn', data: ['payment_method' => 'cash', 'checked_in_at' => now()])
        ->assertActionHidden('closePracticeBox')
        ->assertSee('record a drop before closing it')
        ->callAction('recordPracticeDrop', data: ['amount' => 20])
        ->assertActionVisible('closePracticeBox');
});

test('leaving training mode throws the practice box away', function () {
    $desk = practiceDesk()->callAction('openPracticeBox', data: ['opening_count' => 100]);

    expect(session('checkin.practice_box'))->not->toBeEmpty();

    $desk->callAction('toggleTrainingMode');

    expect(session('checkin.practice_box'))->toBeNull()
        ->and($desk->instance()->practiceBox())->toBeNull()
        ->and($desk->instance()->trainingMode)->toBeFalse();

    $desk->assertActionHidden('openPracticeBox')
        ->assertActionVisible('openShift');
});

test('practice box actions do nothing outside training mode', function () {
    Livewire::test(CheckIn::class)
        ->set('registerId', $this->register->id)
        ->assertActionHidden('openPracticeBox')
        ->assertActionHidden('recordPracticeDrop')
        ->assertActionHidden('closePracticeBox');

    expect(session('checkin.practice_box'))->toBeNull();
});
