<?php

use App\Enums\Role;
use App\Filament\Admin\Pages\Auction;
use App\Models\AuctionLot;
use App\Models\AuctionPayment;
use App\Models\Event;
use App\Models\Member;
use App\Models\MembershipSetting;
use App\Models\PaymentMethod;
use App\Models\Register;
use App\Models\User;
use App\Services\AuctionService;
use App\Services\RegisterShiftService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Livewire\Livewire;

uses(RefreshDatabase::class);

beforeEach(function () {
    Carbon::setTestNow('2027-01-09 21:00:00');
    MembershipSetting::current()->update(['auctions_enabled' => true]);

    PaymentMethod::where('code', 'cash')->update(['requires_register_shift' => true, 'available_at_desk' => true, 'active' => true, 'transaction_fee' => 0]);
    PaymentMethod::where('code', 'venmo')->update(['requires_register_shift' => false, 'available_at_desk' => true, 'active' => true, 'transaction_fee' => 1.50]);
    PaymentMethod::forgetCashCodes();

    $this->register = Register::factory()->create(['name' => 'Front desk']);
    $this->door = User::factory()->create(['active' => true, 'role' => Role::Door, 'default_register_id' => $this->register->id]);
    $this->manager = User::factory()->create(['active' => true, 'role' => Role::Manager, 'default_register_id' => $this->register->id]);
    $this->actingAs($this->door);
    $this->shift = app(RegisterShiftService::class)->openShift($this->register, $this->door, 100);

    $this->event = Event::factory()->create([
        'name' => 'Winter Gala',
        'has_auction' => true,
        'event_date' => '2027-01-09',
        'starts_at' => '2027-01-09 20:00:00',
        'ends_at' => '2027-01-10 01:00:00',
    ]);
    $this->bidder = Member::factory()->create(['member_number' => 417]);
    $this->lotA = AuctionLot::factory()->create(['event_id' => $this->event->id, 'lot_number' => 1, 'title' => 'Gift basket']);
    $this->lotB = AuctionLot::factory()->create(['event_id' => $this->event->id, 'lot_number' => 2, 'title' => 'Dinner for two']);
});

afterEach(fn () => Carbon::setTestNow());

test('Door+ reaches the page once the flag is on; Volunteer never', function () {
    $this->actingAs(User::factory()->create(['active' => true, 'role' => Role::Volunteer]));
    expect(Auction::canAccess())->toBeFalse();

    $this->actingAs($this->door);
    expect(Auction::canAccess())->toBeTrue();

    MembershipSetting::current()->update(['auctions_enabled' => false]);
    expect(Auction::canAccess())->toBeFalse();
});

test('the page lists tonight\'s auction lots only', function () {
    $otherNight = Event::factory()->create(['has_auction' => true, 'event_date' => '2027-02-01', 'starts_at' => '2027-02-01 20:00:00', 'ends_at' => '2027-02-01 23:00:00']);
    $elsewhere = AuctionLot::factory()->create(['event_id' => $otherNight->id, 'lot_number' => 9]);

    Livewire::test(Auction::class)
        ->assertSet('eventId', $this->event->id)
        ->assertCanSeeTableRecords([$this->lotA, $this->lotB])
        ->assertCanNotSeeTableRecords([$elsewhere]);
});

test('recording a winner by bidder number, then checking them out with cash', function () {
    Livewire::test(Auction::class)
        ->callTableAction('recordWinner', $this->lotA, data: ['bidder_number' => 417, 'winning_bid' => 85])
        ->assertHasNoTableActionErrors()
        ->callTableAction('recordWinner', $this->lotB, data: ['bidder_number' => 417, 'winning_bid' => 40])
        ->callTableAction('checkout', data: ['bidder_number' => 417, 'payment_method' => 'cash'])
        ->assertHasNoTableActionErrors();

    $payment = AuctionPayment::sole();

    expect($payment->amount)->toBe('125.00')
        ->and($payment->member_id)->toBe($this->bidder->id)
        ->and($payment->register_shift_id)->toBe($this->shift->id)
        ->and($this->lotA->fresh()->isPaid())->toBeTrue()
        ->and($this->lotB->fresh()->isPaid())->toBeTrue()
        ->and(app(RegisterShiftService::class)->cashReceivedCents($this->shift))->toBe(12500);
});

test('an unknown bidder number saves nothing', function () {
    Livewire::test(Auction::class)
        ->callTableAction('recordWinner', $this->lotA, data: ['bidder_number' => 999, 'winning_bid' => 85]);

    expect($this->lotA->fresh()->winning_member_id)->toBeNull();
});

test('with no box open, cash is not offered and a forged cash checkout takes nothing', function () {
    app(RegisterShiftService::class)->closeShift($this->shift, $this->door, 100);
    app(AuctionService::class)->recordWinner($this->lotA, 417, '85', $this->door);

    $page = Livewire::test(Auction::class);

    expect($page->instance()->paymentMethodOptions())->not->toHaveKey('cash')->toHaveKey('venmo');

    $page->callTableAction('checkout', data: ['bidder_number' => 417, 'payment_method' => 'cash'])
        ->assertHasTableActionErrors(['payment_method']);

    expect(AuctionPayment::count())->toBe(0);

    Livewire::test(Auction::class)->callTableAction('checkout', data: ['bidder_number' => 417, 'payment_method' => 'venmo']);

    expect(AuctionPayment::sole()->amount)->toBe('86.50')
        ->and(AuctionPayment::sole()->register_shift_id)->toBeNull();
});

test('a winner can be cleared before the lot is paid', function () {
    app(AuctionService::class)->recordWinner($this->lotA, 417, '85', $this->door);

    Livewire::test(Auction::class)->callTableAction('clearWinner', $this->lotA);

    expect($this->lotA->fresh()->winning_member_id)->toBeNull();
});

test('a paid lot offers no winner change, and only a Manager can reverse its checkout', function () {
    app(AuctionService::class)->recordWinner($this->lotA, 417, '85', $this->door);
    app(AuctionService::class)->checkout($this->bidder, $this->event, 'cash', $this->shift, $this->door);

    Livewire::test(Auction::class)
        ->assertTableActionHidden('recordWinner', $this->lotA)
        ->assertTableActionHidden('reverseCheckout', $this->lotA);

    $this->actingAs($this->manager);

    Livewire::test(Auction::class)
        ->callTableAction('reverseCheckout', $this->lotA, data: ['payment_method' => 'cash', 'reason' => 'Wrong bidder'])
        ->assertHasNoTableActionErrors();

    expect(AuctionPayment::count())->toBe(2)
        ->and($this->lotA->fresh()->isPaid())->toBeFalse()
        ->and(app(RegisterShiftService::class)->cashReceivedCents($this->shift))->toBe(0);
});

test('training mode saves nothing', function () {
    session(['checkin.training_mode' => true]);

    Livewire::test(Auction::class)
        ->callTableAction('recordWinner', $this->lotA, data: ['bidder_number' => 417, 'winning_bid' => 85]);

    expect($this->lotA->fresh()->winning_member_id)->toBeNull();
});
