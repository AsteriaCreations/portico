<?php

use App\Enums\AddOnKind;
use App\Enums\Role;
use App\Filament\Admin\Pages\CheckIn;
use App\Models\AddOn;
use App\Models\Attendance;
use App\Models\Category;
use App\Models\Event;
use App\Models\EventType;
use App\Models\Member;
use App\Models\Plan;
use App\Models\User;
use App\Services\TrainingExampleEvents;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->irregular = Category::factory()->create(['name' => 'Irregular', 'is_comped' => false]);
    $this->user = User::factory()->create(['active' => true, 'role' => Role::Door]);
    $this->actingAs($this->user);

    $entry = AddOn::create(['name' => AddOn::ENTRY_NAME, 'kind' => AddOnKind::Entry, 'subscribable' => true]);
    Plan::create(['add_on_id' => $entry->id, 'price' => 60, 'credit' => 25, 'effective_from' => '2026-01-01']);
    $this->pool = AddOn::create(['name' => AddOn::POOL_NAME, 'subscribable' => true, 'priced_per_event' => true]);

    $this->social = EventType::factory()->create(['name' => 'Social']);
    $this->party = EventType::factory()->create(['name' => 'Party']);

    // Two Socials: the later one is the one copied.
    Event::factory()->create(['event_type_id' => $this->social->id, 'name' => 'Old Social', 'event_date' => now()->subWeeks(2)->toDateString(), 'entry_fee' => 15]);
    $this->latestSocial = Event::factory()->create(['event_type_id' => $this->social->id, 'name' => 'Friday Social', 'event_date' => now()->subWeek()->toDateString(), 'entry_fee' => 20]);
    $this->latestParty = Event::factory()->create(['event_type_id' => $this->party->id, 'name' => 'Pool Party', 'event_date' => now()->subDays(3)->toDateString(), 'entry_fee' => 40, 'pool_fee' => 10]);
    $this->latestParty->addOns()->sync([$this->pool->id]);
    $this->latestParty->priceBands()->createMany([
        ['name' => 'Early', 'price' => 30, 'sort_order' => 1],
        ['name' => 'Door', 'price' => 40, 'sort_order' => 2],
    ]);

    // Tonight's real event, which training mode must not offer.
    $this->tonight = Event::factory()->create(['event_type_id' => $this->social->id, 'name' => 'Tonight', 'event_date' => now()->toDateString(), 'starts_at' => today(), 'entry_fee' => 20]);
});

function trainingExampleMember(Category $category): Member
{
    return Member::factory()->create([
        'category_id' => $category->id, 'dob' => '1990-01-01', 'is_banned' => false, 'on_watchlist' => false,
        'first_name' => 'Pat', 'last_name' => 'Doe', 'email' => 'pat@example.com',
    ]);
}

/**
 * @return array<int, string>
 */
function deskEventOptions(mixed $desk): array
{
    return $desk->instance()->form->getComponent('event_id')->getOptions();
}

test('entering training mode copies the latest real event of each type, open for check-in now', function () {
    $desk = Livewire::test(CheckIn::class)->callAction('toggleTrainingMode');

    $examples = TrainingExampleEvents::examples()->with(['addOns', 'priceBands'])->orderBy('name')->get();
    expect($examples->pluck('name')->all())->toBe(['Practice: Pool Party', 'Practice: Tonight'])
        ->and($examples->every(fn (Event $event): bool => $event->isCurrentlyActive() && ! $event->isCheckInClosed()))->toBeTrue();

    $party = $examples->first();
    expect((float) $party->entry_fee)->toBe(40.0)
        ->and((float) $party->pool_fee)->toBe(10.0)
        ->and($party->addOns->modelKeys())->toBe([$this->pool->id])
        ->and($party->priceBands->pluck('name')->all())->toBe(['Early', 'Door'])
        ->and($party->host_id)->toBeNull()
        ->and($party->showrunner_id)->toBeNull();

    expect(array_keys(deskEventOptions($desk)))->toEqualCanonicalizing($examples->modelKeys());
});

test('the desk offers tonight\'s real events again after training mode, never the examples', function () {
    $desk = Livewire::test(CheckIn::class)->callAction('toggleTrainingMode')->callAction('toggleTrainingMode');

    expect(array_keys(deskEventOptions($desk)))->toBe([$this->tonight->id]);
});

test('example events are hidden from every query outside the desk in training mode', function () {
    app(TrainingExampleEvents::class)->refresh($this->user);

    expect(TrainingExampleEvents::examples()->count())->toBe(2)
        ->and(Event::where('name', 'like', 'Practice:%')->exists())->toBeFalse()
        ->and(Event::currentQuery()->pluck('id')->all())->toBe([$this->tonight->id])
        ->and(Event::count())->toBe(4);
});

test('a practice check-in on an example event saves nothing', function () {
    $member = trainingExampleMember($this->irregular);
    $desk = Livewire::test(CheckIn::class)->callAction('toggleTrainingMode');
    $social = TrainingExampleEvents::examples()->where('event_type_id', $this->social->id)->first();

    $desk->fillForm(['event_id' => $social->id, 'member_id' => $member->id])
        ->callAction('checkIn', data: ['payment_method' => 'comp', 'checked_in_at' => now()])
        ->assertHasNoActionErrors();

    expect(Attendance::where('member_id', $member->id)->exists())->toBeFalse();
});

test('a refresh updates each example in place and follows the real events', function () {
    $service = app(TrainingExampleEvents::class);
    $before = $service->refresh($this->user)->pluck('id', 'event_type_id');

    Event::factory()->create(['event_type_id' => $this->party->id, 'name' => 'Pool Party II', 'event_date' => now()->subDay()->toDateString(), 'entry_fee' => 45]);
    $this->tonight->delete();
    $this->latestSocial->delete();
    Event::where('event_type_id', $this->social->id)->delete();

    $after = $service->refresh($this->user);

    expect($after->pluck('name')->all())->toBe(['Practice: Pool Party II'])
        ->and($after->first()->id)->toBe($before[$this->party->id])
        ->and((float) $after->first()->entry_fee)->toBe(45.0)
        ->and($after->first()->priceBands()->count())->toBe(0);
});

test('an event type whose only events are examples can still be deleted', function () {
    $lonely = EventType::factory()->create(['name' => 'Lonely']);
    $event = Event::factory()->create(['event_type_id' => $lonely->id, 'event_date' => now()->subDay()->toDateString()]);
    app(TrainingExampleEvents::class)->refresh($this->user);
    $event->delete();

    $lonely->delete();

    expect(EventType::find($lonely->id))->toBeNull()
        ->and(TrainingExampleEvents::examples()->where('event_type_id', $lonely->id)->exists())->toBeFalse();
});
