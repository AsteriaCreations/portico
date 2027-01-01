<?php

use App\Enums\AuctionLotKind;
use App\Models\Event;
use App\Models\Member;
use App\Models\MembershipSetting;
use App\Services\AuctionService;
use App\Services\KioskQrCode;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;

// Everything lives in the admin panel; the bare address just sends people
// there (to the sign-in page if they aren't signed in).
Route::redirect('/', '/admin');

// The setup catalogs moved under Club setup (ClubSetupCluster), so an old
// bookmark or printed instruction such as /admin/plans still lands on the
// same screen. Constrained to those slugs only, never a live panel path.
Route::get('/admin/{catalog}/{rest?}', fn (string $catalog, ?string $rest = null) => redirect('/admin/club-setup/'.$catalog.($rest === null ? '' : '/'.$rest)))
    ->where('catalog', 'plans|payment-methods|add-ons|comp-reasons|door-discounts|registers|rooms|categories|paperwork-types|skills|event-types|event-timeline-categories|showrunner-payout-tiers')
    ->where('rest', '.*');

// Printable desk-reference cards (Check-In / Active Patrons / Record
// Departures) -- a standalone document with its own print layout, so it's
// served raw rather than wrapped in Filament's panel chrome. Linked from
// each of those screens' "How to use this screen" panel.
Route::get('/admin/desk-reference-cards', function () {
    return response()->file(storage_path('desk-reference-cards.html'));
})->middleware('auth')->name('desk-reference-cards');

// Printable kiosk QR card for one member, opened from the "Kiosk QR code"
// action (App\Filament\Concerns\ShowsKioskQrCode). Read-only: that action
// creates the code, so a member without one gets a 404 here.
Route::get('/admin/members/{member}/kiosk-card', function (Member $member) {
    abort_unless(Gate::allows('manage-kiosk-token'), 403);
    abort_if($member->kiosk_token === null, 404);

    return view('kiosk.qr-card', [
        'member' => $member,
        'orgName' => MembershipSetting::current()->org_name,
        'qrDataUri' => app(KioskQrCode::class)->pngDataUri($member->kiosk_token),
    ]);
})->middleware('auth')->name('kiosk-qr-card');

// Printable bidder signs for an auction event, opened from the Auction page's
// "Print bidder signs" (run-auction). One per member with a visit at it; the
// number is their member number (AuctionService::bidderSignMembers()).
Route::get('/admin/events/{event}/bidder-signs', function (Event $event) {
    abort_unless(Gate::allows('run-auction'), 403);
    abort_unless($event->has_auction, 404);

    return view('print.bidder-signs', [
        'event' => $event,
        'members' => app(AuctionService::class)->bidderSignMembers($event),
        'orgName' => MembershipSetting::current()->org_name,
    ]);
})->middleware('auth')->name('auction-bidder-signs');

// Printable silent auction bid sheets, opened from the Auction page and the
// event's Auction lots tab (run-auction): one page per silent lot, plus a
// blank sheet for anything added on the night.
Route::get('/admin/events/{event}/bid-sheets', function (Event $event) {
    abort_unless(Gate::allows('run-auction'), 403);
    abort_unless($event->has_auction, 404);

    return view('print.bid-sheets', [
        'event' => $event,
        'lots' => $event->auctionLots()->where('kind', AuctionLotKind::Silent)->get()->values(),
        'orgName' => MembershipSetting::current()->org_name,
    ]);
})->middleware('auth')->name('auction-bid-sheets');
