<?php

use App\Enums\AuctionLotKind;
use App\Enums\Role;
use App\Filament\Admin\Resources\Events\Pages\EditEvent;
use App\Filament\Admin\Resources\Events\RelationManagers\AuctionLotsRelationManager;
use App\Models\AuctionLot;
use App\Models\Event;
use App\Models\Member;
use App\Models\MembershipSetting;
use App\Models\PaymentMethod;
use App\Models\Register;
use App\Models\User;
use App\Services\AuctionService;
use App\Services\RegisterShiftService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;

uses(RefreshDatabase::class);

beforeEach(function () {
    MembershipSetting::current()->update(['auctions_enabled' => true]);

    $this->manager = User::factory()->create(['active' => true, 'role' => Role::Manager]);
    $this->admin = User::factory()->create(['active' => true, 'role' => Role::Admin]);
    $this->actingAs($this->manager);

    $this->event = Event::factory()->create(['has_auction' => true]);
});

function auctionLotsTab(Event $event)
{
    return Livewire::test(AuctionLotsRelationManager::class, [
        'ownerRecord' => $event,
        'pageClass' => EditEvent::class,
    ]);
}

test('the lots tab shows only on an event with an auction, or one that already has lots', function () {
    $plain = Event::factory()->create(['has_auction' => false]);

    expect(AuctionLotsRelationManager::canViewForRecord($this->event, EditEvent::class))->toBeTrue()
        ->and(AuctionLotsRelationManager::canViewForRecord($plain, EditEvent::class))->toBeFalse();

    // Turned off later, with lots already recorded: the record stays.
    AuctionLot::factory()->create(['event_id' => $this->event->id]);
    $this->event->update(['has_auction' => false]);
    MembershipSetting::current()->update(['auctions_enabled' => false]);

    expect(AuctionLotsRelationManager::canViewForRecord($this->event->fresh(), EditEvent::class))->toBeTrue();
});

test('Door never sees the lots tab', function () {
    $this->actingAs(User::factory()->create(['active' => true, 'role' => Role::Door]));

    expect(AuctionLotsRelationManager::canViewForRecord($this->event, EditEvent::class))->toBeFalse();
});

test('a Manager adds lots, numbered one after another by default', function () {
    AuctionLot::factory()->create(['event_id' => $this->event->id, 'lot_number' => 4]);

    auctionLotsTab($this->event)
        ->mountTableAction('create')
        ->assertTableActionDataSet(['lot_number' => 5, 'kind' => 'silent'])
        ->setTableActionData(['title' => 'Gift basket', 'donor' => 'The bakery', 'kind' => 'live'])
        ->callMountedTableAction()
        ->assertHasNoTableActionErrors();

    $lot = $this->event->auctionLots()->where('lot_number', 5)->first();

    expect($lot->title)->toBe('Gift basket')
        ->and($lot->donor)->toBe('The bakery')
        ->and($lot->kind)->toBe(AuctionLotKind::Live);
});

test('a lot number is unique within its event only', function () {
    AuctionLot::factory()->create(['event_id' => $this->event->id, 'lot_number' => 1]);
    AuctionLot::factory()->create(['lot_number' => 2]);

    auctionLotsTab($this->event)
        ->callTableAction('create', data: ['lot_number' => 1, 'title' => 'Duplicate', 'kind' => 'silent'])
        ->assertHasTableActionErrors(['lot_number' => 'unique']);

    auctionLotsTab($this->event)
        ->callTableAction('create', data: ['lot_number' => 2, 'title' => 'Fine here', 'kind' => 'silent'])
        ->assertHasNoTableActionErrors();
});

test('no new lots once the event no longer has an auction', function () {
    $this->event->update(['has_auction' => false]);
    AuctionLot::factory()->create(['event_id' => $this->event->id]);

    auctionLotsTab($this->event->fresh())->assertTableActionHidden('create');
});

test('a lot with a winner keeps its row, and a paid one is locked', function () {
    PaymentMethod::where('code', 'cash')->update(['requires_register_shift' => true, 'available_at_desk' => true, 'active' => true]);
    PaymentMethod::forgetCashCodes();
    $bidder = Member::factory()->create(['member_number' => 417]);
    $won = AuctionLot::factory()->create(['event_id' => $this->event->id, 'lot_number' => 1]);
    $open = AuctionLot::factory()->create(['event_id' => $this->event->id, 'lot_number' => 2]);
    $service = app(AuctionService::class);
    $service->recordWinner($won, 417, '85', $this->manager);

    auctionLotsTab($this->event)
        ->assertTableActionHidden('delete', $won)
        ->assertTableActionVisible('delete', $open)
        ->assertTableActionVisible('edit', $won);

    $shift = app(RegisterShiftService::class)->openShift(Register::factory()->create(), $this->manager, 100);
    $service->checkout($bidder, $this->event, 'cash', $shift, $this->manager);

    auctionLotsTab($this->event)->assertTableActionHidden('edit', $won->fresh());
});

test('an Admin turns the auction on from the event form; the field waits for the flag', function () {
    $this->actingAs($this->admin);
    $event = Event::factory()->create(['has_auction' => false]);

    Livewire::test(EditEvent::class, ['record' => $event->getRouteKey()])
        ->assertFormFieldVisible('has_auction')
        ->fillForm(['has_auction' => true])
        ->call('save')
        ->assertHasNoFormErrors();

    expect($event->fresh()->has_auction)->toBeTrue();

    MembershipSetting::current()->update(['auctions_enabled' => false]);

    Livewire::test(EditEvent::class, ['record' => Event::factory()->create(['has_auction' => false])->getRouteKey()])
        ->assertFormFieldHidden('has_auction');
});
