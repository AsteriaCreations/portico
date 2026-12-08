<?php

use App\Enums\Role;
use App\Filament\Admin\Pages\CheckIn;
use App\Models\Attendance;
use App\Models\Event;
use App\Models\MembershipSetting;
use App\Models\Register;
use App\Models\User;
use App\Services\RegisterShiftService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->user = User::factory()->create(['active' => true, 'role' => Role::Door]);
    $this->actingAs($this->user);
    $this->register = Register::factory()->create();
    $this->shift = app(RegisterShiftService::class)->openShift($this->register, $this->user, 100);
    $this->event = Event::factory()->create(['event_date' => today()]);
});

function takeCashOnShift(object $test, string $method = 'cash'): void
{
    Attendance::factory()->create([
        'event_id' => $test->event->id,
        'register_shift_id' => $test->shift->id,
        'payment_method' => $method,
        'amount_paid' => 20,
    ]);
}

test('require_drop_before_close is off by default', function () {
    expect(MembershipSetting::current()->require_drop_before_close)->toBeFalse();
});

test('with the flag off, Close Box shows after a cash payment with no drop', function () {
    takeCashOnShift($this);

    Livewire::test(CheckIn::class)
        ->set('registerId', $this->register->id)
        ->assertActionVisible('closeShift');
});

test('with the flag on, Close Box hides after a cash payment until a drop is recorded', function () {
    MembershipSetting::current()->update(['require_drop_before_close' => true]);
    takeCashOnShift($this);

    $page = Livewire::test(CheckIn::class)
        ->set('registerId', $this->register->id)
        ->assertActionHidden('closeShift')
        ->assertSee('record a drop before closing it');

    app(RegisterShiftService::class)->recordDrop($this->shift, $this->user, 20, null);

    $page->call('$refresh')
        ->assertActionVisible('closeShift')
        ->assertDontSee('record a drop before closing it');
});

test('with the flag on, a box that took no cash closes as usual', function () {
    MembershipSetting::current()->update(['require_drop_before_close' => true]);
    takeCashOnShift($this, 'venmo');

    Livewire::test(CheckIn::class)
        ->set('registerId', $this->register->id)
        ->assertActionVisible('closeShift')
        ->callAction('closeShift', data: ['closing_count' => 100])
        ->assertHasNoActionErrors();

    expect($this->shift->fresh()->closed_at)->not->toBeNull();
});

test('the closing guard refuses a close that still needs a drop', function () {
    MembershipSetting::current()->update(['require_drop_before_close' => true]);
    takeCashOnShift($this);

    $page = Livewire::test(CheckIn::class)->set('registerId', $this->register->id);

    expect($page->instance()->closeNeedsDropFirst())->toBeTrue()
        ->and($this->shift->fresh()->closed_at)->toBeNull();
});
