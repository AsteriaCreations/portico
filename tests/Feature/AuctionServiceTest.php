<?php

use App\Enums\Role;
use App\Exceptions\AuctionRefused;
use App\Models\AuctionLot;
use App\Models\AuctionPayment;
use App\Models\Event;
use App\Models\Member;
use App\Models\MembershipSetting;
use App\Models\PaymentMethod;
use App\Models\Register;
use App\Models\User;
use App\Policies\AuctionLotPolicy;
use App\Policies\AuctionPaymentPolicy;
use App\Services\AuctionService;
use App\Services\RegisterShiftService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Gate;
use Symfony\Component\HttpKernel\Exception\HttpException;

uses(RefreshDatabase::class);

beforeEach(function () {
    MembershipSetting::current()->update(['auctions_enabled' => true]);

    // Both seeded by the payment_methods migration.
    PaymentMethod::where('code', 'cash')->update(['requires_register_shift' => true, 'available_at_desk' => true, 'active' => true, 'transaction_fee' => 0]);
    PaymentMethod::where('code', 'venmo')->update(['requires_register_shift' => false, 'available_at_desk' => true, 'active' => true, 'transaction_fee' => 1.50]);
    PaymentMethod::forgetCashCodes();

    $this->door = User::factory()->create(['active' => true, 'role' => Role::Door]);
    $this->manager = User::factory()->create(['active' => true, 'role' => Role::Manager]);
    $this->actingAs($this->door);

    $this->shifts = app(RegisterShiftService::class);
    $this->shift = $this->shifts->openShift(Register::factory()->create(), $this->door, 100);

    $this->event = Event::factory()->create(['has_auction' => true]);
    $this->bidder = Member::factory()->create(['member_number' => 417]);
    $this->lotA = AuctionLot::factory()->create(['event_id' => $this->event->id, 'lot_number' => 1]);
    $this->lotB = AuctionLot::factory()->create(['event_id' => $this->event->id, 'lot_number' => 2]);
    $this->service = app(AuctionService::class);
});

test('recording a winner resolves the member by bidder number', function () {
    $lot = $this->service->recordWinner($this->lotA, 417, '85', $this->door);

    expect($lot->winning_member_id)->toBe($this->bidder->id)
        ->and($lot->winning_bid)->toBe('85.00')
        ->and($lot->winner_recorded_by)->toBe($this->door->id);
});

test('an unknown bidder number or a missing bid is refused', function () {
    expect(fn () => $this->service->recordWinner($this->lotA, 999, '85', $this->door))->toThrow(AuctionRefused::class, 'No member has bidder number 999')
        ->and(fn () => $this->service->recordWinner($this->lotA, 417, '0', $this->door))->toThrow(AuctionRefused::class, 'Enter the winning bid');
});

test('re-recording an unpaid lot corrects its winner, and clearing it leaves it unsold', function () {
    $other = Member::factory()->create(['member_number' => 512]);
    $this->service->recordWinner($this->lotA, 417, '85', $this->door);
    $this->service->recordWinner($this->lotA, 512, '90', $this->door);

    expect($this->lotA->fresh()->winning_member_id)->toBe($other->id)
        ->and($this->lotA->fresh()->winning_bid)->toBe('90.00');

    $this->service->clearWinner($this->lotA, $this->door);

    expect($this->lotA->fresh()->winning_member_id)->toBeNull()
        ->and($this->lotA->fresh()->winning_bid)->toBeNull();
});

test('checkout takes every unpaid lot a bidder won as one payment, with the fee once', function () {
    $this->service->recordWinner($this->lotA, 417, '85', $this->door);
    $this->service->recordWinner($this->lotB, 417, '40', $this->door);
    $unrelated = AuctionLot::factory()->create(['event_id' => $this->event->id, 'lot_number' => 3]);
    $this->service->recordWinner($unrelated, Member::factory()->create(['member_number' => 600])->member_number, '10', $this->door);

    expect($this->service->outstandingCents($this->bidder, $this->event))->toBe(12500);

    $payment = $this->service->checkout($this->bidder, $this->event, 'venmo', $this->shift, $this->door);

    expect($payment->amount)->toBe('126.50')
        ->and($payment->transaction_fee)->toBe('1.50')
        ->and($payment->register_shift_id)->toBe($this->shift->id)
        ->and($this->lotA->fresh()->auction_payment_id)->toBe($payment->id)
        ->and($this->lotB->fresh()->auction_payment_id)->toBe($payment->id)
        ->and($unrelated->fresh()->auction_payment_id)->toBeNull()
        ->and($this->service->outstandingLots($this->bidder, $this->event))->toBeEmpty();
});

test('a second checkout finds nothing owed, and a paid lot is locked', function () {
    $this->service->recordWinner($this->lotA, 417, '85', $this->door);
    $this->service->checkout($this->bidder, $this->event, 'cash', $this->shift, $this->door);

    expect(fn () => $this->service->checkout($this->bidder, $this->event, 'cash', $this->shift, $this->door))->toThrow(AuctionRefused::class, 'nothing to pay')
        ->and(fn () => $this->service->recordWinner($this->lotA, 417, '100', $this->door))->toThrow(AuctionRefused::class, 'already paid')
        ->and(fn () => $this->service->clearWinner($this->lotA, $this->door))->toThrow(AuctionRefused::class, 'already paid')
        ->and(AuctionPayment::count())->toBe(1);
});

test('cash needs an open box, and a closed box takes nothing', function () {
    $this->service->recordWinner($this->lotA, 417, '85', $this->door);

    expect(fn () => $this->service->checkout($this->bidder, $this->event, 'cash', null, $this->door))->toThrow(HttpException::class);

    $this->shifts->closeShift($this->shift, $this->door, 100);

    expect(fn () => $this->service->checkout($this->bidder, $this->event, 'venmo', $this->shift->fresh(), $this->door))->toThrow(HttpException::class)
        ->and(AuctionPayment::count())->toBe(0);
});

test('auction cash counts toward the box and shows as its own Auction line', function () {
    $this->service->recordWinner($this->lotA, 417, '85', $this->door);
    $this->service->checkout($this->bidder, $this->event, 'cash', $this->shift, $this->door);

    expect($this->shifts->cashReceivedCents($this->shift))->toBe(8500)
        ->and($this->shifts->expectedClosingCountCents($this->shift))->toBe(18500)
        ->and($this->shifts->revenueBreakdown($this->shift)['auction'])->toBe(85.0)
        ->and($this->shifts->revenueBreakdown($this->shift)['other'])->toBe(0.0)
        ->and($this->shifts->cashRevenueBreakdownCents($this->shift)['auction'])->toBe(8500)
        ->and($this->shifts->varianceMathCents($this->shift)['auction'])->toBe(8500);
});

test('electronic auction money is listed by method and stays out of the box', function () {
    $this->service->recordWinner($this->lotA, 417, '85', $this->door);
    $this->service->checkout($this->bidder, $this->event, 'venmo', $this->shift, $this->door);

    expect($this->shifts->cashReceivedCents($this->shift))->toBe(0)
        ->and(array_values($this->shifts->electronicByMethodCents($this->shift)))->toBe([8650]);
});

test('reversing a checkout writes a negative row on the current box and leaves the lots unpaid', function () {
    $this->service->recordWinner($this->lotA, 417, '85', $this->door);
    $payment = $this->service->checkout($this->bidder, $this->event, 'cash', $this->shift, $this->door);
    $this->shifts->closeShift($this->shift, $this->door, 185);
    $closedShiftCash = $this->shifts->cashReceivedCents($this->shift->fresh());

    $laterShift = $this->shifts->openShift(Register::factory()->create(), $this->manager, 100);
    $reversal = $this->service->reverseCheckout($payment, 'cash', $laterShift, 'Wrong bidder', $this->manager);

    expect($reversal->amount)->toBe('-85.00')
        ->and($reversal->reverses_auction_payment_id)->toBe($payment->id)
        ->and($reversal->register_shift_id)->toBe($laterShift->id)
        ->and($payment->fresh()->amount)->toBe('85.00')
        ->and($this->shifts->cashReceivedCents($this->shift->fresh()))->toBe($closedShiftCash)
        ->and($this->shifts->revenueBreakdown($laterShift)['auction'])->toBe(-85.0)
        ->and($this->lotA->fresh()->auction_payment_id)->toBeNull()
        ->and($this->service->outstandingCents($this->bidder, $this->event))->toBe(8500);
});

test('a checkout is reversed once, a reversal never, and a reason is required', function () {
    $this->service->recordWinner($this->lotA, 417, '85', $this->door);
    $payment = $this->service->checkout($this->bidder, $this->event, 'cash', $this->shift, $this->door);

    expect(fn () => $this->service->reverseCheckout($payment, 'cash', $this->shift, ' ', $this->manager))->toThrow(AuctionRefused::class, 'reason');

    $reversal = $this->service->reverseCheckout($payment, 'cash', $this->shift, 'Wrong bidder', $this->manager);

    expect(fn () => $this->service->reverseCheckout($payment, 'cash', $this->shift, 'Again', $this->manager))->toThrow(AuctionRefused::class, 'already been reversed')
        ->and(fn () => $this->service->reverseCheckout($reversal, 'cash', $this->shift, 'Again', $this->manager))->toThrow(AuctionRefused::class, 'already been reversed');
});

test('with the flag off, or on an event without an auction, every write is forbidden', function () {
    $plain = AuctionLot::factory()->create(['event_id' => Event::factory()->create(['has_auction' => false])->id]);

    expect(fn () => $this->service->recordWinner($plain, 417, '85', $this->door))->toThrow(HttpException::class);

    MembershipSetting::current()->update(['auctions_enabled' => false]);

    expect(fn () => $this->service->recordWinner($this->lotA, 417, '85', $this->door))->toThrow(HttpException::class)
        ->and(fn () => $this->service->checkout($this->bidder, $this->event, 'cash', $this->shift, $this->door))->toThrow(HttpException::class)
        ->and(Gate::forUser($this->door)->allows('run-auction'))->toBeFalse()
        ->and(Gate::forUser($this->manager)->allows('reverse-auction-checkout'))->toBeFalse();
});

test('running an auction is Door+, reversing a checkout and setting up lots Manager+', function () {
    $volunteer = User::factory()->create(['active' => true, 'role' => Role::Volunteer]);
    $lots = new AuctionLotPolicy;

    expect(Gate::forUser($volunteer)->allows('run-auction'))->toBeFalse()
        ->and(Gate::forUser($this->door)->allows('run-auction'))->toBeTrue()
        ->and(Gate::forUser($this->door)->allows('reverse-auction-checkout'))->toBeFalse()
        ->and(Gate::forUser($this->manager)->allows('reverse-auction-checkout'))->toBeTrue()
        ->and($lots->create($this->door))->toBeFalse()
        ->and($lots->create($this->manager))->toBeTrue();
});

test('a lot with a winner can no longer be deleted, and a paid one no longer edited', function () {
    $lots = new AuctionLotPolicy;
    $this->service->recordWinner($this->lotA, 417, '85', $this->door);

    expect($lots->update($this->manager, $this->lotA->fresh()))->toBeTrue()
        ->and($lots->delete($this->manager, $this->lotA->fresh()))->toBeFalse()
        ->and($lots->delete($this->manager, $this->lotB))->toBeTrue();

    $this->service->checkout($this->bidder, $this->event, 'cash', $this->shift, $this->door);

    expect($lots->update($this->manager, $this->lotA->fresh()))->toBeFalse();
});

test('auction payments are append-only for every role', function () {
    $owner = User::factory()->create(['active' => true, 'role' => Role::Owner]);
    $this->service->recordWinner($this->lotA, 417, '85', $this->door);
    $payment = $this->service->checkout($this->bidder, $this->event, 'cash', $this->shift, $this->door);
    $policy = new AuctionPaymentPolicy;

    expect($policy->create($owner))->toBeFalse()
        ->and($policy->update($owner, $payment))->toBeFalse()
        ->and($policy->delete($owner, $payment))->toBeFalse()
        ->and($policy->view($this->door, $payment))->toBeTrue();
});

test('the bidder number is the member number, assigned when a member has none', function () {
    $unnumbered = Member::factory()->create(['member_number' => null]);

    expect($this->service->bidderNumberFor($this->bidder))->toBe(417)
        ->and($this->service->bidderNumberFor($unnumbered))->toBe(418)
        ->and($unnumbered->fresh()->member_number)->toBe(418);
});
