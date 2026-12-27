<?php

use App\Enums\AddOnKind;
use App\Enums\AdmissionOutcome;
use App\Enums\Role;
use App\Filament\Admin\Pages\CheckIn;
use App\Filament\Admin\Resources\Members\Pages\EditMember;
use App\Models\AddOn;
use App\Models\Event;
use App\Models\Member;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->manager = User::factory()->create(['active' => true, 'role' => Role::Manager]);
    $this->door = User::factory()->create(['active' => true, 'role' => Role::Door]);
});

test('a Manager can set a desk note with a last day', function () {
    $this->actingAs($this->manager);
    $member = Member::factory()->create();

    Livewire::test(EditMember::class, ['record' => $member->getRouteKey()])
        ->fillForm(['desk_note' => 'Needs step-free access', 'desk_note_until' => '2027-03-01'])
        ->call('save')
        ->assertHasNoFormErrors();

    expect($member->refresh()->desk_note)->toBe('Needs step-free access')
        ->and($member->desk_note_until->toDateString())->toBe('2027-03-01');
});

test('a desk note longer than its column is rejected', function () {
    $this->actingAs($this->manager);
    $member = Member::factory()->create();

    Livewire::test(EditMember::class, ['record' => $member->getRouteKey()])
        ->fillForm(['desk_note' => str_repeat('a', 256)])
        ->call('save')
        ->assertHasFormErrors(['desk_note' => 'max']);
});

test('Door cannot reach the form that sets a desk note', function () {
    $this->actingAs($this->door);
    $member = Member::factory()->create();

    Livewire::test(EditMember::class, ['record' => $member->getRouteKey()])->assertForbidden();
});

test('Door sees the desk note as soon as the member is picked, with no event', function () {
    $this->actingAs($this->door);
    $member = Member::factory()->create(['desk_note' => 'Ask for a new email']);

    Livewire::test(CheckIn::class)
        ->assertDontSee('Ask for a new email')
        ->set('data.member_id', $member->id)
        ->assertSee('Desk note')
        ->assertSee('Ask for a new email');
});

test('the desk shows only the desk note, never the manager-only notes', function () {
    $this->actingAs($this->door);
    $member = Member::factory()->create([
        'desk_note' => 'Ask for a new email',
        'hospitality_note' => 'Private hospitality text',
        'notes' => 'Private manager text',
    ]);

    Livewire::test(CheckIn::class)
        ->set('data.member_id', $member->id)
        ->assertSee('Ask for a new email')
        ->assertDontSee('Private hospitality text')
        ->assertDontSee('Private manager text');
});

test('picking another member replaces the desk note', function () {
    $this->actingAs($this->door);
    $noted = Member::factory()->create(['desk_note' => 'Ask for a new email']);
    $plain = Member::factory()->create();

    Livewire::test(CheckIn::class)
        ->set('data.member_id', $noted->id)
        ->assertSee('Ask for a new email')
        ->set('data.member_id', $plain->id)
        ->assertDontSee('Ask for a new email')
        ->assertDontSee('Desk note');
});

test('a desk note shows through its last day and not after', function () {
    $member = Member::factory()->create(['desk_note' => 'Ask for a new email', 'desk_note_until' => '2027-03-01']);

    $this->travelTo('2027-03-01 23:30:00');
    expect($member->currentDeskNote())->toBe('Ask for a new email');

    $this->travelTo('2027-03-02 00:30:00');
    expect($member->currentDeskNote())->toBeNull();

    $this->actingAs($this->door);
    Livewire::test(CheckIn::class)
        ->set('data.member_id', $member->id)
        ->assertDontSee('Ask for a new email');
});

test('a blank desk note shows nothing', function () {
    expect(Member::factory()->create(['desk_note' => ''])->currentDeskNote())->toBeNull()
        ->and(Member::factory()->create()->currentDeskNote())->toBeNull();
});

test('a desk note is escaped', function () {
    $this->actingAs($this->door);
    $member = Member::factory()->create(['desk_note' => '<b>bold</b>']);

    Livewire::test(CheckIn::class)
        ->set('data.member_id', $member->id)
        ->assertSeeHtml('&lt;b&gt;bold&lt;/b&gt;')
        ->assertDontSeeHtml('<b>bold</b>');
});

test('a desk note never blocks check-in', function () {
    $this->actingAs($this->door);
    // The desk prices the visit once an event is picked, which needs the
    // Entry and Pool add-ons a real install always has.
    AddOn::create(['name' => AddOn::ENTRY_NAME, 'kind' => AddOnKind::Entry, 'subscribable' => true]);
    AddOn::create(['name' => AddOn::POOL_NAME, 'subscribable' => true, 'priced_per_event' => true]);
    $event = Event::factory()->create(['event_date' => today(), 'starts_at' => today(), 'ends_at' => today()->endOfDay()]);
    $member = Member::factory()->create([
        'dob' => '1990-01-01',
        'is_banned' => false,
        'on_watchlist' => false,
        'desk_note' => 'Ask for a new email',
    ]);

    $component = Livewire::test(CheckIn::class)
        ->fillForm(['event_id' => $event->id, 'member_id' => $member->id])
        ->assertSee('Ask for a new email')
        ->assertActionVisible('checkIn');

    expect($component->instance()->getDecision()->outcome)->toBe(AdmissionOutcome::Ok);
});
