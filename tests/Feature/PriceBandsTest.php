<?php

use App\Enums\AddOnKind;
use App\Enums\EntryCoverageSource;
use App\Enums\EventRepeat;
use App\Enums\Role;
use App\Exceptions\CheckInRefused;
use App\Filament\Admin\Pages\CheckIn;
use App\Filament\Admin\Resources\Events\Pages\CreateEvent;
use App\Filament\Admin\Resources\Events\Pages\EditEvent;
use App\Filament\Admin\Resources\Events\RelationManagers\CompListRelationManager;
use App\Filament\Admin\Resources\Events\RelationManagers\PrepayListRelationManager;
use App\Filament\Admin\Widgets\EventPriceTierWidget;
use App\Models\AddOn;
use App\Models\Attendance;
use App\Models\Category;
use App\Models\CompReason;
use App\Models\Event;
use App\Models\EventPriceBand;
use App\Models\EventType;
use App\Models\Member;
use App\Models\Plan;
use App\Models\User;
use App\Services\CheckInRequest;
use App\Services\CheckInService;
use App\Services\EventDuplicator;
use App\Services\PrepayListImporter;
use App\Services\PriceBandRequired;
use App\Services\PricingService;
use Filament\Forms\Components\Repeater;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

/*
 * Price tiers: an event with tiers is priced only from the tier the patron
 * picks. Nothing falls back to events.entry_fee, the "door price".
 */

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->admin = User::factory()->create(['active' => true, 'role' => Role::Admin]);
    $this->actingAs($this->admin);

    $this->entry = AddOn::create(['name' => AddOn::ENTRY_NAME, 'kind' => AddOnKind::Entry, 'subscribable' => true]);
    Plan::create(['add_on_id' => $this->entry->id, 'price' => 60, 'credit' => 25, 'effective_from' => '2026-01-01']);

    $this->irregular = Category::factory()->create(['name' => 'Irregular', 'is_comped' => false]);
    $this->member = Member::factory()->create([
        'category_id' => $this->irregular->id,
        'dob' => '1990-01-01',
        'is_banned' => false,
        'on_watchlist' => false,
        'missing_paperwork' => false,
    ]);

    $this->event = Event::factory()->create(['event_date' => today()->toDateString(), 'starts_at' => today(), 'entry_fee' => 99, 'pool_fee' => 0]);
    $this->sliding = $this->event->priceBands()->create(['name' => 'Sliding', 'price' => 20, 'sort_order' => 1]);
    $this->supporter = $this->event->priceBands()->create(['name' => 'Supporter', 'price' => 60, 'sort_order' => 2]);
});

function subscribeToEntry(Member $member, AddOn $entry): void
{
    $member->subscriptions()->create([
        'add_on_id' => $entry->id,
        'covered_month' => today()->startOfMonth()->toDateString(),
        'amount_paid' => 0,
    ]);
}

// --- Pricing

test('a tiered event is priced from the tier picked, never the entry fee', function () {
    $breakdown = app(PricingService::class)->price($this->member, $this->event, $this->supporter);

    expect($breakdown->entryFeeCents)->toBe(6000)
        ->and($breakdown->amountPaidCents)->toBe(6000)
        ->and($breakdown->toAttendanceAttributes())->toMatchArray(['price_band_id' => $this->supporter->id, 'price_band_name' => 'Supporter']);
});

test('pricing a tiered event without a tier, or with another event\'s, throws', function () {
    $other = Event::factory()->create(['event_date' => today()->toDateString()]);
    $foreign = $other->priceBands()->create(['name' => 'Other', 'price' => 1]);

    expect(fn () => app(PricingService::class)->price($this->member, $this->event))->toThrow(PriceBandRequired::class)
        ->and(fn () => app(PricingService::class)->price($this->member, $this->event, $foreign))->toThrow(PriceBandRequired::class);
});

test('a subscription credit comes off whichever tier is picked', function () {
    subscribeToEntry($this->member, $this->entry);

    $sliding = app(PricingService::class)->price($this->member, $this->event, $this->sliding);
    $supporter = app(PricingService::class)->price($this->member, $this->event, $this->supporter);

    expect($sliding->amountPaidCents)->toBe(0)
        ->and($sliding->entryCoveredBy)->toBe(EntryCoverageSource::RegularSubscription)
        ->and($supporter->amountPaidCents)->toBe(3500);
});

test('a comped category\'s reduced fee is capped at the tier picked', function () {
    $comped = Member::factory()->create(['category_id' => Category::factory()->create(['is_comped' => true])->id]);
    $this->event->update(['comped_entry_fee' => 30]);

    expect(app(PricingService::class)->price($comped, $this->event, $this->sliding)->amountPaidCents)->toBe(2000)
        ->and(app(PricingService::class)->price($comped, $this->event, $this->supporter)->amountPaidCents)->toBe(3000);
});

// --- Check-In Desk

test('the desk shows no Due and no Check in until a tier is picked', function () {
    Livewire::test(CheckIn::class)
        ->fillForm(['event_id' => $this->event->id, 'member_id' => $this->member->id])
        ->assertSee('Due: pick a price tier first')
        ->assertActionHidden('checkIn')
        ->set('data.price_band_id', $this->supporter->id)
        ->assertDontSee('Due: pick a price tier first')
        ->assertActionVisible('checkIn');
});

test('checking in at the desk records the tier picked and its price', function () {
    Livewire::test(CheckIn::class)
        ->fillForm(['event_id' => $this->event->id, 'member_id' => $this->member->id])
        ->set('data.price_band_id', $this->supporter->id)
        ->callAction('checkIn', data: ['payment_method' => 'comp'])
        ->assertHasNoActionErrors();

    $visit = Attendance::where('member_id', $this->member->id)->sole();
    expect($visit->price_band_id)->toBe($this->supporter->id)
        ->and($visit->price_band_name)->toBe('Supporter')
        ->and($visit->entry_fee)->toEqual(60)
        ->and($visit->amount_paid)->toEqual(60);
});

test('the tier is cleared for the next member', function () {
    $next = Member::factory()->create(['category_id' => $this->irregular->id, 'dob' => '1990-01-01']);

    Livewire::test(CheckIn::class)
        ->fillForm(['event_id' => $this->event->id, 'member_id' => $this->member->id])
        ->set('data.price_band_id', $this->supporter->id)
        ->set('data.member_id', $next->id)
        ->assertSet('data.price_band_id', null);
});

test('CheckInService refuses a tiered check-in with no tier or another event\'s tier', function () {
    $other = Event::factory()->create(['event_date' => today()->toDateString()]);
    $foreign = $other->priceBands()->create(['name' => 'Other', 'price' => 1]);
    $service = app(CheckInService::class);

    expect(fn () => $service->record($this->member, $this->event, $this->admin, new CheckInRequest(paymentMethod: 'comp'), null))
        ->toThrow(CheckInRefused::class)
        ->and(fn () => $service->record($this->member, $this->event, $this->admin, new CheckInRequest(paymentMethod: 'comp', priceBandId: $foreign->id), null))
        ->toThrow(CheckInRefused::class);

    expect(Attendance::count())->toBe(0);
});

test('an event without tiers is priced and checked in exactly as before', function () {
    $plain = Event::factory()->create(['event_date' => today()->toDateString(), 'starts_at' => today(), 'entry_fee' => 15, 'pool_fee' => 0]);

    Livewire::test(CheckIn::class)
        ->fillForm(['event_id' => $plain->id, 'member_id' => $this->member->id])
        ->callAction('checkIn', data: ['payment_method' => 'comp'])
        ->assertHasNoActionErrors();

    $visit = Attendance::where('member_id', $this->member->id)->sole();
    expect($visit->entry_fee)->toEqual(15)
        ->and($visit->price_band_id)->toBeNull();
});

// --- Admin paths

test('the Prepay List requires a tier on a tiered event and records it', function () {
    $component = fn () => Livewire::test(PrepayListRelationManager::class, ['ownerRecord' => $this->event, 'pageClass' => EditEvent::class]);

    $component()->callTableAction('create', data: ['member_id' => $this->member->id])
        ->assertHasTableActionErrors(['price_band_id' => 'required']);

    $component()->callTableAction('create', data: ['member_id' => $this->member->id, 'price_band_id' => $this->sliding->id])
        ->assertHasNoTableActionErrors();

    expect(Attendance::where('member_id', $this->member->id)->sole()->price_band_name)->toBe('Sliding');
});

test('the Comp List records the cheapest tier', function () {
    $reason = CompReason::factory()->create(['active' => true]);

    Livewire::test(CompListRelationManager::class, ['ownerRecord' => $this->event, 'pageClass' => EditEvent::class])
        ->callTableAction('create', data: ['member_id' => $this->member->id, 'comp_reason_id' => $reason->id])
        ->assertHasNoTableActionErrors();

    $visit = Attendance::where('member_id', $this->member->id)->sole();
    expect($visit->price_band_id)->toBe($this->sliding->id)
        ->and($visit->amount_paid)->toEqual(0);
});

test('the prepay bulk upload takes the tier by name from column C, and skips a row without one', function () {
    $second = Member::factory()->create(['category_id' => $this->irregular->id, 'dob' => '1990-01-01']);
    $third = Member::factory()->create(['category_id' => $this->irregular->id, 'dob' => '1990-01-01']);

    $spreadsheet = new Spreadsheet;
    $sheet = $spreadsheet->getActiveSheet();
    $sheet->fromArray([
        [$this->member->username, '', 'supporter'],
        [$second->username, '', ''],
        [$third->username, '', 'VIP'],
    ]);
    $path = tempnam(sys_get_temp_dir(), 'tiers-').'.xlsx';
    (new Xlsx($spreadsheet))->save($path);

    try {
        $result = app(PrepayListImporter::class)->import($this->event, $path, $this->admin);
    } finally {
        @unlink($path);
    }

    expect($result['created'])->toBe(1)
        ->and(Attendance::where('member_id', $this->member->id)->sole()->price_band_id)->toBe($this->supporter->id)
        ->and(implode("\n", $result['log']))->toContain('no price tier in column C')->toContain("no price tier named 'VIP'");
});

// --- Event form and duplicates

test('an Admin can add price tiers on the event form', function () {
    Repeater::fake();
    $type = EventType::factory()->create();

    Livewire::test(CreateEvent::class)
        ->fillForm([
            'event_date' => '2026-08-01',
            'starts_at' => '2026-08-01 20:00:00',
            'ends_at' => '2026-08-01 23:00:00',
            'name' => 'Tiered Social',
            'event_type_id' => $type->id,
            'entry_fee' => 0,
            'pool_fee' => 0,
            'priceBands' => [
                ['name' => 'Low', 'price' => 10],
                ['name' => 'High', 'price' => 40],
            ],
        ])
        ->call('create')
        ->assertHasNoFormErrors();

    expect(Event::where('name', 'Tiered Social')->sole()->priceBands->pluck('price', 'name')->map(fn ($price) => (float) $price)->all())
        ->toBe(['Low' => 10.0, 'High' => 40.0]);
});

test('duplicating an event copies its price tiers', function () {
    $data = [
        ...$this->event->only(['name', 'event_type_id', 'entry_fee', 'pool_fee']),
        'event_date' => today()->addWeek()->toDateString(),
        'starts_at' => today()->addWeek()->setTime(20, 0)->toDateTimeString(),
        'ends_at' => today()->addWeek()->setTime(23, 0)->toDateTimeString(),
        'created_by' => $this->admin->id,
    ];

    app(EventDuplicator::class)->duplicate($this->event, $data, EventRepeat::Once, 1);

    $copy = Event::whereKeyNot($this->event->id)->sole();
    expect($copy->priceBands->pluck('name')->all())->toBe(['Sliding', 'Supporter'])
        ->and(EventPriceBand::count())->toBe(4);
});

test('deleting a tier keeps its name on visits already sold at it', function () {
    $visit = Attendance::factory()->for($this->member)->for($this->event)->create([
        'price_band_id' => $this->supporter->id,
        'price_band_name' => 'Supporter',
    ]);

    $this->supporter->delete();

    expect($visit->fresh()->price_band_id)->toBeNull()
        ->and($visit->fresh()->price_band_name)->toBe('Supporter');
});

// --- Tiers unlocked by attending another event

function trainingUnlocksSliding(): Event
{
    $training = Event::factory()->create(['event_date' => today()->subWeek()->toDateString(), 'starts_at' => today()->subWeek(), 'name' => 'Training']);
    test()->sliding->qualifyingEvents()->attach($training);

    return $training;
}

test('a tier with qualifying events is offered only to a member who arrived at one of them', function () {
    $training = trainingUnlocksSliding();
    $otherTraining = Event::factory()->create(['event_date' => today()->subDays(3)->toDateString(), 'name' => 'Training 2']);
    $this->sliding->qualifyingEvents()->attach($otherTraining);

    expect($this->sliding->fresh()->isAvailableTo($this->member))->toBeFalse()
        ->and($this->event->fresh()->priceBandsFor($this->member)->modelKeys())->toBe([$this->supporter->id]);

    // Arriving at any one of them is enough.
    Attendance::factory()->for($this->member)->for($otherTraining)->create(['checked_in_at' => now()->subDays(3)]);

    expect($this->sliding->fresh()->isAvailableTo($this->member))->toBeTrue()
        ->and($this->event->fresh()->priceBandsFor($this->member)->modelKeys())->toBe([$this->sliding->id, $this->supporter->id]);
});

test('a prepay for the qualifying event that was never arrived does not unlock the tier', function () {
    $training = trainingUnlocksSliding();
    Attendance::factory()->for($this->member)->for($training)->create(['checked_in_at' => null, 'prepaid_ahead' => true]);

    expect($this->sliding->fresh()->isAvailableTo($this->member))->toBeFalse();
});

test('the desk offers a locked tier only once the member has been to a qualifying event, and says why', function () {
    $training = trainingUnlocksSliding();

    Livewire::test(CheckIn::class)
        ->fillForm(['event_id' => $this->event->id, 'member_id' => $this->member->id])
        ->assertSee('needs a visit to')
        ->assertSee($training->label())
        ->set('data.price_band_id', $this->sliding->id)
        ->assertSee('Due: pick a price tier first')
        ->assertActionHidden('checkIn');

    Attendance::factory()->for($this->member)->for($training)->create(['checked_in_at' => now()->subWeek()]);

    Livewire::test(CheckIn::class)
        ->fillForm(['event_id' => $this->event->id, 'member_id' => $this->member->id])
        ->assertDontSee('needs a visit to')
        ->set('data.price_band_id', $this->sliding->id)
        ->callAction('checkIn', data: ['payment_method' => 'comp'])
        ->assertHasNoActionErrors();

    expect(Attendance::where('member_id', $this->member->id)->where('event_id', $this->event->id)->sole()->price_band_name)->toBe('Sliding');
});

test('CheckInService refuses a locked tier, even from a forged payload', function () {
    trainingUnlocksSliding();

    expect(fn () => app(CheckInService::class)->record($this->member, $this->event, $this->admin, new CheckInRequest(paymentMethod: 'comp', priceBandId: $this->sliding->id), null))
        ->toThrow(CheckInRefused::class);

    expect(Attendance::count())->toBe(0);
});

test('the Prepay List refuses a locked tier for a member who has not qualified', function () {
    trainingUnlocksSliding();

    Livewire::test(PrepayListRelationManager::class, ['ownerRecord' => $this->event, 'pageClass' => EditEvent::class])
        ->callTableAction('create', data: ['member_id' => $this->member->id, 'price_band_id' => $this->sliding->id])
        ->assertHasTableActionErrors(['price_band_id']);

    expect(Attendance::count())->toBe(0);
});

test('the prepay bulk upload skips a row naming a tier the member has not unlocked', function () {
    $training = trainingUnlocksSliding();
    $trained = Member::factory()->create(['category_id' => $this->irregular->id, 'dob' => '1990-01-01']);
    Attendance::factory()->for($trained)->for($training)->create(['checked_in_at' => now()->subWeek()]);

    $spreadsheet = new Spreadsheet;
    $spreadsheet->getActiveSheet()->fromArray([
        [$this->member->username, '', 'Sliding'],
        [$trained->username, '', 'Sliding'],
    ]);
    $path = tempnam(sys_get_temp_dir(), 'tiers-').'.xlsx';
    (new Xlsx($spreadsheet))->save($path);

    try {
        $result = app(PrepayListImporter::class)->import($this->event, $path, $this->admin);
    } finally {
        @unlink($path);
    }

    expect($result['created'])->toBe(1)
        ->and(Attendance::where('event_id', $this->event->id)->sole()->member_id)->toBe($trained->id)
        ->and(implode("\n", $result['log']))->toContain("hasn't been to an event that unlocks the 'Sliding' tier");
});

test('the Comp List records the cheapest tier the member may have', function () {
    trainingUnlocksSliding();
    $reason = CompReason::factory()->create(['active' => true]);

    Livewire::test(CompListRelationManager::class, ['ownerRecord' => $this->event, 'pageClass' => EditEvent::class])
        ->callTableAction('create', data: ['member_id' => $this->member->id, 'comp_reason_id' => $reason->id])
        ->assertHasNoTableActionErrors();

    expect(Attendance::where('member_id', $this->member->id)->sole()->price_band_id)->toBe($this->supporter->id);
});

test('an Admin can set the events that unlock a tier on the event form', function () {
    $training = trainingUnlocksSliding();
    $this->sliding->qualifyingEvents()->detach();
    $this->event->update(['ends_at' => today()->setTime(23, 0)]);
    Repeater::fake();

    $bands = Livewire::test(EditEvent::class, ['record' => $this->event->getRouteKey()])->get('data.priceBands');
    $key = collect($bands)->search(fn (array $band): bool => $band['name'] === 'Sliding');
    $bands[$key]['qualifyingEvents'] = [$training->id];

    Livewire::test(EditEvent::class, ['record' => $this->event->getRouteKey()])
        ->fillForm(['priceBands' => $bands])
        ->call('save')
        ->assertHasNoFormErrors();

    expect($this->sliding->fresh()->qualifyingEvents->modelKeys())->toBe([$training->id])
        ->and($this->supporter->fresh()->qualifyingEvents)->toBeEmpty();
});

test('duplicating an event keeps the events that unlock each tier', function () {
    $training = trainingUnlocksSliding();
    $data = [
        ...$this->event->only(['name', 'event_type_id', 'entry_fee', 'pool_fee']),
        'event_date' => today()->addWeek()->toDateString(),
        'starts_at' => today()->addWeek()->setTime(20, 0)->toDateTimeString(),
        'ends_at' => today()->addWeek()->setTime(23, 0)->toDateTimeString(),
        'created_by' => $this->admin->id,
    ];

    app(EventDuplicator::class)->duplicate($this->event, $data, EventRepeat::Once, 1);

    $copy = Event::whereKeyNot([$this->event->id, $training->id])->sole();
    expect($copy->priceBands->firstWhere('name', 'Sliding')->qualifyingEvents->modelKeys())->toBe([$training->id])
        ->and($copy->priceBands->firstWhere('name', 'Supporter')->qualifyingEvents)->toBeEmpty();
});

// --- Event page: counts by tier

test('the event page counts visits by tier: prepaid, arrived, and visits at a deleted tier', function () {
    $training = trainingUnlocksSliding();
    $vip = $this->event->priceBands()->create(['name' => 'VIP', 'price' => 100, 'sort_order' => 3]);

    $visit = fn (EventPriceBand $band, bool $arrived) => Attendance::factory()->for($this->event)->create([
        'price_band_id' => $band->id,
        'price_band_name' => $band->name,
        'checked_in_at' => $arrived ? now() : null,
    ]);
    $visit($this->sliding, true);
    $visit($this->supporter, true);
    $visit($this->supporter, false);
    $visit($vip, true);
    $vip->delete();
    Attendance::factory()->for($this->event)->create(['price_band_id' => null, 'price_band_name' => null, 'checked_in_at' => now()]);

    $component = Livewire::test(EventPriceTierWidget::class, ['record' => $this->event]);
    $items = $component->instance()->getLineItems()->keyBy('name');

    expect($items->keys()->all())->toBe(['Sliding', 'Supporter', 'VIP'])
        ->and($items['Sliding'])->toMatchArray(['expected' => 0, 'arrived' => 1, 'total' => 1, 'who' => 'Attended '.$training->label()])
        ->and($items['Supporter'])->toMatchArray(['expected' => 1, 'arrived' => 1, 'total' => 2, 'who' => 'Anyone'])
        ->and($items['VIP'])->toMatchArray(['arrived' => 1, 'price' => '—', 'who' => 'Tier deleted']);

    $component->assertSee('Price tiers')->assertSee('Prepaid, not yet arrived');
});

test('the event page shows no tier table on an event without tiers, and only to Manager+', function () {
    $plain = Event::factory()->create(['event_date' => today()->toDateString()]);

    expect(Livewire::test(EventPriceTierWidget::class, ['record' => $plain])->instance()->getLineItems())->toBeNull();

    $this->actingAs(User::factory()->create(['active' => true, 'role' => Role::Door]));
    expect(EventPriceTierWidget::canView())->toBeFalse();
});
