<?php

use App\Enums\AuctionLotKind;
use App\Enums\Role;
use App\Filament\Admin\Resources\Events\Pages\EditEvent;
use App\Filament\Admin\Resources\Events\RelationManagers\AuctionLotsRelationManager;
use App\Models\AuctionLot;
use App\Models\Event;
use App\Models\MembershipSetting;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;

uses(RefreshDatabase::class);

beforeEach(function () {
    MembershipSetting::current()->update(['auctions_enabled' => true]);
    $this->event = Event::factory()->create(['has_auction' => true]);
});

test('the bid sheets print one sheet per silent lot, in lot order, plus a blank one', function () {
    $this->actingAs(User::factory()->create(['active' => true, 'role' => Role::Door]));
    AuctionLot::factory()->create(['event_id' => $this->event->id, 'lot_number' => 7, 'title' => 'Spa weekend', 'donor' => 'Pat']);
    AuctionLot::factory()->create(['event_id' => $this->event->id, 'lot_number' => 3, 'title' => 'Signed print']);
    AuctionLot::factory()->create(['event_id' => $this->event->id, 'lot_number' => 1, 'title' => 'Dinner for two', 'kind' => AuctionLotKind::Live]);

    $response = $this->get(route('auction-bid-sheets', $this->event))
        ->assertOk()
        ->assertSeeInOrder(['Signed print', 'Spa weekend', 'Pat'])
        ->assertDontSee('Dinner for two');

    expect(substr_count($response->getContent(), 'class="sheet"'))->toBe(3);
});

test('the bid sheets are Door+, need the auctions flag, and only exist for an auction event', function () {
    $this->actingAs(User::factory()->create(['active' => true, 'role' => Role::Volunteer]));
    $this->get(route('auction-bid-sheets', $this->event))->assertForbidden();

    $this->actingAs(User::factory()->create(['active' => true, 'role' => Role::Door]));
    $this->get(route('auction-bid-sheets', Event::factory()->create(['has_auction' => false])))->assertNotFound();

    MembershipSetting::current()->update(['auctions_enabled' => false]);
    $this->get(route('auction-bid-sheets', $this->event))->assertForbidden();
});

test('the Auction lots tab links to the bid sheets', function () {
    $this->actingAs(User::factory()->create(['active' => true, 'role' => Role::Manager]));

    Livewire::test(AuctionLotsRelationManager::class, ['ownerRecord' => $this->event, 'pageClass' => EditEvent::class])
        ->assertTableActionVisible('bidSheets')
        ->assertSee(route('auction-bid-sheets', $this->event), escape: false);
});
