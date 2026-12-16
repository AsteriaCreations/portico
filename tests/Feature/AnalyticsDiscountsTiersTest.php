<?php

use App\Enums\Role;
use App\Filament\Admin\Widgets\DoorDiscountWidget;
use App\Filament\Admin\Widgets\PriceTierWidget;
use App\Models\Attendance;
use App\Models\AttendanceDiscount;
use App\Models\DoorDiscount;
use App\Models\Event;
use App\Models\EventPriceBand;
use App\Models\User;
use App\Services\Analytics\AttendanceAnalytics;
use App\Support\AnalyticsPeriod;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;

uses(RefreshDatabase::class);

beforeEach(function () {
    // A Wednesday; this week is Mon 16 - Sun 22 Nov.
    $this->travelTo('2026-11-18 12:00:00');
    $this->actingAs(User::factory()->create(['active' => true, 'role' => Role::Manager]));
});

function revenueStats(string $widget): array
{
    $instance = Livewire::test($widget, ['pageFilters' => []])->assertSuccessful()->instance();

    return collect((fn () => $this->getStats())->call($instance))
        ->keyBy(fn ($stat) => $stat->getLabel())
        ->all();
}

function givenDiscount(DoorDiscount $discount, float $off, array $visit = []): AttendanceDiscount
{
    return AttendanceDiscount::create([
        'attendance_id' => Attendance::factory()->create($visit)->id,
        'door_discount_id' => $discount->id,
        'name' => $discount->name,
        'amount' => $off,
    ]);
}

test('door discounts given in the period are counted by name with what came off entry', function () {
    $food = DoorDiscount::factory()->create(['name' => 'Food donation', 'amount' => 5]);

    givenDiscount($food, 5);
    // Less owed than the discount, so less came off.
    givenDiscount($food, 3);
    // Not counted: a training example, and one from last month.
    givenDiscount($food, 5, ['is_training_example' => true]);
    $old = givenDiscount($food, 5);
    DB::table('attendance_discounts')->where('id', $old->id)->update(['created_at' => '2026-10-10 20:00:00']);

    expect(app(AttendanceAnalytics::class)->doorDiscounts(AnalyticsPeriod::forPreset('this_week'))->all())->toBe([
        ['name' => 'Food donation', 'given' => 2, 'off_cents' => 800],
    ]);

    $stats = revenueStats(DoorDiscountWidget::class);

    expect($stats['Food donation']->getValue())->toBe('2 given')
        ->and($stats['Food donation']->getDescription())->toBe('$8.00 off entry');
});

test('the door discount widget shows once a discount is set up', function () {
    expect(DoorDiscountWidget::canView())->toBeFalse();

    DoorDiscount::factory()->create();

    expect(DoorDiscountWidget::canView())->toBeTrue()
        ->and(array_keys(revenueStats(DoorDiscountWidget::class)))->toBe(['Discounts given']);
});

test('visits are counted by the price tier they were sold at, with its average price', function () {
    $event = Event::factory()->create(['event_date' => '2026-11-18']);
    $student = EventPriceBand::create(['event_id' => $event->id, 'name' => 'Student', 'price' => 10]);

    foreach ([10, 10, 13] as $fee) {
        Attendance::factory()->for($event)->create(['price_band_id' => $student->id, 'price_band_name' => 'Student', 'entry_fee' => $fee]);
    }
    Attendance::factory()->for($event)->create(['price_band_name' => 'Standard', 'entry_fee' => 20]);
    // Not counted: no tier, a prepay still on its way, a training example.
    Attendance::factory()->for($event)->create(['entry_fee' => 20]);
    Attendance::factory()->for($event)->create(['price_band_name' => 'Standard', 'checked_in_at' => null]);
    Attendance::factory()->for($event)->create(['price_band_name' => 'Standard', 'is_training_example' => true]);

    expect(app(AttendanceAnalytics::class)->priceTiers(AnalyticsPeriod::forPreset('this_week'))->all())->toBe([
        ['name' => 'Student', 'visits' => 3, 'average_price_cents' => 1100],
        ['name' => 'Standard', 'visits' => 1, 'average_price_cents' => 2000],
    ]);

    $stats = revenueStats(PriceTierWidget::class);

    expect($stats['Student']->getValue())->toBe('3 visits')
        ->and($stats['Student']->getDescription())->toBe('$11.00 on average');
});

test('the price tier widget shows only once an event has tiers', function () {
    expect(PriceTierWidget::canView())->toBeFalse();

    EventPriceBand::create(['event_id' => Event::factory()->create()->id, 'name' => 'Student', 'price' => 10]);

    expect(PriceTierWidget::canView())->toBeTrue();
});

test('the Revenue tab carries the discount and tier widgets once in use', function () {
    DoorDiscount::factory()->create(['name' => 'Food donation']);
    EventPriceBand::create(['event_id' => Event::factory()->create()->id, 'name' => 'Student', 'price' => 10]);

    $this->get('/admin/analytics?tab=revenue')
        ->assertSuccessful()
        ->assertSee('Door discounts — This week')
        ->assertSee('Price tiers — This week');
});
