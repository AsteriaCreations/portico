<?php

use App\Enums\AddOnCoverageSource;
use App\Enums\AddOnKind;
use App\Enums\EntryCoverageSource;
use App\Models\AddOn;
use App\Models\Category;
use App\Models\Event;
use App\Models\Member;
use App\Models\Plan;
use App\Models\User;
use App\Services\AddOnPriceLine;
use App\Services\PriceBreakdown;
use App\Services\PricingService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->entry = AddOn::create(['name' => AddOn::ENTRY_NAME, 'kind' => AddOnKind::Entry, 'subscribable' => true]);
    $this->pool = AddOn::create(['name' => AddOn::POOL_NAME, 'subscribable' => true, 'priced_per_event' => true]);

    Plan::create([
        'add_on_id' => $this->entry->id,
        'price' => 60.00,
        'credit' => 25.00,
        'effective_from' => '2026-01-01',
    ]);

    Plan::create([
        'add_on_id' => $this->pool->id,
        'price' => 15.00,
        'credit' => null,
        'effective_from' => '2026-01-01',
    ]);

    $this->pricing = new PricingService;
});

function subscribe(Member $member, AddOn $addOn, string $eventDate): void
{
    $member->subscriptions()->create([
        'add_on_id' => $addOn->id,
        'covered_month' => Carbon::parse($eventDate)->startOfMonth()->toDateString(),
        'amount_paid' => 0,
    ]);
}

/**
 * Pool is the only subscribable add-on in these tests, so its line (if any)
 * is the whole addOnLines array.
 */
function poolLine(PriceBreakdown $breakdown): ?AddOnPriceLine
{
    return $breakdown->addOnLines[0] ?? null;
}

test('a comped category owes nothing on any event', function () {
    $category = Category::factory()->create(['is_comped' => true]);
    $member = Member::factory()->create(['category_id' => $category->id]);
    $event = Event::factory()->create(['event_date' => '2026-07-19', 'entry_fee' => 8, 'pool_fee' => 5]);

    $breakdown = $this->pricing->price($member, $event);

    expect($breakdown->amountPaidCents)->toBe(0)
        ->and($breakdown->entryCoveredBy)->toBe(EntryCoverageSource::Comp)
        ->and($breakdown->entryCoverageCents)->toBe(800)
        ->and(poolLine($breakdown)->coveredBy)->toBe(AddOnCoverageSource::Comp)
        ->and(poolLine($breakdown)->coverageCents)->toBe(500);
});

test('a comped category pays the event comped_entry_fee for entry, add-ons stay comped', function () {
    $category = Category::factory()->create(['is_comped' => true]);
    $member = Member::factory()->create(['category_id' => $category->id]);
    $event = Event::factory()->create(['event_date' => '2026-07-19', 'entry_fee' => 20, 'comped_entry_fee' => 5, 'pool_fee' => 5]);

    $breakdown = $this->pricing->price($member, $event);

    expect($breakdown->amountPaidCents)->toBe(500)
        ->and($breakdown->entryCoveredBy)->toBe(EntryCoverageSource::Comp)
        ->and($breakdown->entryCoverageCents)->toBe(1500)
        ->and(poolLine($breakdown)->coveredBy)->toBe(AddOnCoverageSource::Comp)
        ->and(poolLine($breakdown)->coverageCents)->toBe(500);
});

test('a comped_entry_fee above the entry fee is capped at the entry fee', function () {
    $category = Category::factory()->create(['is_comped' => true]);
    $member = Member::factory()->create(['category_id' => $category->id]);
    $event = Event::factory()->create(['event_date' => '2026-07-19', 'entry_fee' => 8, 'comped_entry_fee' => 12]);

    $breakdown = $this->pricing->price($member, $event);

    expect($breakdown->amountPaidCents)->toBe(800)
        ->and($breakdown->entryCoverageCents)->toBe(0);
});

test('comped_entry_fee does not change what a non-comped member owes', function () {
    $category = Category::factory()->create(['is_comped' => false]);
    $member = Member::factory()->create(['category_id' => $category->id]);
    $event = Event::factory()->create(['event_date' => '2026-07-19', 'entry_fee' => 20, 'comped_entry_fee' => 5]);

    expect($this->pricing->price($member, $event)->amountPaidCents)->toBe(2000);
});

test('applyEventComp still waives a comped member reduced entry in full', function () {
    $category = Category::factory()->create(['is_comped' => true]);
    $member = Member::factory()->create(['category_id' => $category->id]);
    $event = Event::factory()->create(['event_date' => '2026-07-19', 'entry_fee' => 20, 'comped_entry_fee' => 5]);

    $breakdown = $this->pricing->applyEventComp($this->pricing->price($member, $event));

    expect($breakdown->amountPaidCents)->toBe(0)
        ->and($breakdown->entryCoveredBy)->toBe(EntryCoverageSource::EventComp);
});

test('entry-only event, regular subscription covers up to the credit', function (float $entryFee, int $expectedDue) {
    $category = Category::factory()->create(['is_comped' => false]);
    $member = Member::factory()->create(['category_id' => $category->id]);
    $event = Event::factory()->create(['event_date' => '2026-07-19', 'entry_fee' => $entryFee, 'pool_fee' => 0]);
    subscribe($member, $this->entry, '2026-07-19');

    $breakdown = $this->pricing->price($member, $event);

    expect($breakdown->amountPaidCents)->toBe($expectedDue)
        ->and($breakdown->entryCoveredBy)->toBe(EntryCoverageSource::RegularSubscription);
})->with([
    'on $20' => [20.0, 0],
    'on $40' => [40.0, 1500],
    'on $100' => [100.0, 7500],
]);

test('a member covered by a 3-month regular bundle still only gets the ordinary monthly credit per visit, not full coverage', function () {
    // The bundle row itself: higher price, no credit of its own — present in
    // the DB purely to prove PricingService ignores it and keeps sourcing
    // the per-visit credit from the duration-1 row below.
    Plan::create([
        'add_on_id' => $this->entry->id,
        'duration_months' => 3,
        'price' => 175.00,
        'credit' => null,
        'effective_from' => '2026-01-01',
    ]);

    $category = Category::factory()->create(['is_comped' => false]);
    $member = Member::factory()->create(['category_id' => $category->id]);
    $event = Event::factory()->create(['event_date' => '2026-07-19', 'entry_fee' => 40, 'pool_fee' => 0]);

    // Materializes the same as SubscriptionBundleService::purchase() would
    // leave behind for July, whether the member bought 1 month or 3.
    subscribe($member, $this->entry, '2026-07-19');

    $breakdown = $this->pricing->price($member, $event);

    expect($breakdown->entryCoveredBy)->toBe(EntryCoverageSource::RegularSubscription)
        ->and($breakdown->entryCoverageCents)->toBe(2500)
        ->and($breakdown->amountPaidCents)->toBe(1500);
});

test('entry-only event, no subscription owes the base fee', function () {
    $category = Category::factory()->create(['is_comped' => false]);
    $member = Member::factory()->create(['category_id' => $category->id]);
    $event = Event::factory()->create(['event_date' => '2026-07-19', 'entry_fee' => 40, 'pool_fee' => 0]);

    $breakdown = $this->pricing->price($member, $event);

    expect($breakdown->amountPaidCents)->toBe(4000)
        ->and($breakdown->entryCoveredBy)->toBe(EntryCoverageSource::None);
});

test('entry plus pool event pricing matrix', function (bool $hasRegular, bool $hasPool, int $expectedDue) {
    $category = Category::factory()->create(['is_comped' => false]);
    $member = Member::factory()->create(['category_id' => $category->id]);
    $event = Event::factory()->create(['event_date' => '2026-07-19', 'entry_fee' => 8, 'pool_fee' => 5]);

    if ($hasRegular) {
        subscribe($member, $this->entry, '2026-07-19');
    }
    if ($hasPool) {
        subscribe($member, $this->pool, '2026-07-19');
    }

    $breakdown = $this->pricing->price($member, $event);

    expect($breakdown->amountPaidCents)->toBe($expectedDue);
})->with([
    'both subs' => [true, true, 0],
    'regular only' => [true, false, 500],
    'pool only' => [false, true, 800],
    'nothing' => [false, false, 1300],
]);

test('pool-only event pricing matrix', function (bool $hasRegular, bool $hasPool, int $expectedDue) {
    $category = Category::factory()->create(['is_comped' => false]);
    $member = Member::factory()->create(['category_id' => $category->id]);
    $event = Event::factory()->create(['event_date' => '2026-07-19', 'entry_fee' => 0, 'pool_fee' => 5]);

    if ($hasRegular) {
        subscribe($member, $this->entry, '2026-07-19');
    }
    if ($hasPool) {
        subscribe($member, $this->pool, '2026-07-19');
    }

    $breakdown = $this->pricing->price($member, $event);

    expect($breakdown->amountPaidCents)->toBe($expectedDue)
        ->and($breakdown->entryCoveredBy)->toBe(EntryCoverageSource::None);
})->with([
    'pool subscription' => [false, true, 0],
    'no sub' => [false, false, 500],
    'regular subscription only does nothing' => [true, false, 500],
]);

test('a pool day pass fully covers pool at the event it was bought for, leaving entry priced independently', function () {
    $category = Category::factory()->create(['is_comped' => false]);
    $member = Member::factory()->create(['category_id' => $category->id]);
    $event = Event::factory()->create(['event_date' => '2026-07-19', 'entry_fee' => 8, 'pool_fee' => 5]);
    $member->addOnDayPasses()->create(['event_id' => $event->id, 'add_on_id' => $this->pool->id, 'amount_paid' => 5, 'payment_method' => 'cash', 'recorded_by' => User::factory()->create()->id]);

    $breakdown = $this->pricing->price($member, $event);

    expect(poolLine($breakdown)->coveredBy)->toBe(AddOnCoverageSource::DayPass)
        ->and(poolLine($breakdown)->coverageCents)->toBe(500)
        ->and($breakdown->entryCoveredBy)->toBe(EntryCoverageSource::None)
        ->and($breakdown->amountPaidCents)->toBe(800);
});

test('a pool day pass does not cover a different event for the same member', function () {
    $category = Category::factory()->create(['is_comped' => false]);
    $member = Member::factory()->create(['category_id' => $category->id]);
    $paidForEvent = Event::factory()->create(['event_date' => '2026-07-19', 'entry_fee' => 0, 'pool_fee' => 5]);
    $otherEvent = Event::factory()->create(['event_date' => '2026-07-20', 'entry_fee' => 0, 'pool_fee' => 5]);
    $member->addOnDayPasses()->create(['event_id' => $paidForEvent->id, 'add_on_id' => $this->pool->id, 'amount_paid' => 5, 'payment_method' => 'cash', 'recorded_by' => User::factory()->create()->id]);

    $breakdown = $this->pricing->price($member, $otherEvent);

    expect(poolLine($breakdown)->coveredBy)->toBe(AddOnCoverageSource::None)
        ->and($breakdown->amountPaidCents)->toBe(500);
});

test('a pool day pass takes precedence over an active pool subscription in the reported coverage source', function () {
    $category = Category::factory()->create(['is_comped' => false]);
    $member = Member::factory()->create(['category_id' => $category->id]);
    $event = Event::factory()->create(['event_date' => '2026-07-19', 'entry_fee' => 0, 'pool_fee' => 5]);
    subscribe($member, $this->pool, '2026-07-19');
    $member->addOnDayPasses()->create(['event_id' => $event->id, 'add_on_id' => $this->pool->id, 'amount_paid' => 5, 'payment_method' => 'cash', 'recorded_by' => User::factory()->create()->id]);

    $breakdown = $this->pricing->price($member, $event);

    expect(poolLine($breakdown)->coveredBy)->toBe(AddOnCoverageSource::DayPass)
        ->and($breakdown->amountPaidCents)->toBe(0);
});

test('breakdown maps cleanly onto attendance snapshot columns, entry and add-on lines separately', function () {
    $category = Category::factory()->create(['is_comped' => false]);
    $member = Member::factory()->create(['category_id' => $category->id]);
    $event = Event::factory()->create(['event_date' => '2026-07-19', 'entry_fee' => 8, 'pool_fee' => 5]);
    subscribe($member, $this->entry, '2026-07-19');

    $breakdown = $this->pricing->price($member, $event);

    expect($breakdown->toAttendanceAttributes())->toBe([
        'entry_fee' => '8.00',
        'price_band_id' => null,
        'price_band_name' => null,
        'entry_coverage' => '8.00',
        'entry_covered_by' => EntryCoverageSource::RegularSubscription,
        'voucher_coverage' => '0.00',
        'amount_paid' => '5.00',
    ]);

    expect($breakdown->addOnAttendanceRows())->toBe([
        [
            'add_on_id' => $this->pool->id,
            'name' => AddOn::POOL_NAME,
            'price' => '5.00',
            'fee' => '5.00',
            'coverage' => '0.00',
            'covered_by' => AddOnCoverageSource::None,
            'is_overnight' => false,
        ],
    ]);
});

test('an event with no pool fee produces no add-on line at all', function () {
    $category = Category::factory()->create(['is_comped' => false]);
    $member = Member::factory()->create(['category_id' => $category->id]);
    $event = Event::factory()->create(['event_date' => '2026-07-19', 'entry_fee' => 8, 'pool_fee' => 0]);

    $breakdown = $this->pricing->price($member, $event);

    expect($breakdown->addOnLines)->toBe([]);
});

test('the event host owes nothing on entry, pool priced independently', function () {
    $category = Category::factory()->create(['is_comped' => false]);
    $host = Member::factory()->create(['category_id' => $category->id]);
    $event = Event::factory()->create(['event_date' => '2026-07-19', 'entry_fee' => 40, 'pool_fee' => 5, 'host_id' => $host->id]);

    $breakdown = $this->pricing->price($host, $event);

    expect($breakdown->entryCoverageCents)->toBe(4000)
        ->and($breakdown->entryCoveredBy)->toBe(EntryCoverageSource::Host)
        ->and(poolLine($breakdown)->coverageCents)->toBe(0)
        ->and(poolLine($breakdown)->coveredBy)->toBe(AddOnCoverageSource::None)
        ->and($breakdown->amountPaidCents)->toBe(500);
});

test('being hosted for one event does not comp entry at a different event', function () {
    $category = Category::factory()->create(['is_comped' => false]);
    $host = Member::factory()->create(['category_id' => $category->id]);
    Event::factory()->create(['event_date' => '2026-07-19', 'entry_fee' => 40, 'host_id' => $host->id]);
    $otherEvent = Event::factory()->create(['event_date' => '2026-07-20', 'entry_fee' => 40]);

    $breakdown = $this->pricing->price($host, $otherEvent);

    expect($breakdown->entryCoveredBy)->toBe(EntryCoverageSource::None)
        ->and($breakdown->amountPaidCents)->toBe(4000);
});

test('host coverage is reported even when the host also has an active regular subscription', function () {
    $category = Category::factory()->create(['is_comped' => false]);
    $host = Member::factory()->create(['category_id' => $category->id]);
    $event = Event::factory()->create(['event_date' => '2026-07-19', 'entry_fee' => 40, 'host_id' => $host->id]);
    subscribe($host, $this->entry, '2026-07-19');

    $breakdown = $this->pricing->price($host, $event);

    expect($breakdown->entryCoveredBy)->toBe(EntryCoverageSource::Host)
        ->and($breakdown->amountPaidCents)->toBe(0);
});

test('applyVoucher covers the remainder up to what is still due', function () {
    $category = Category::factory()->create(['is_comped' => false]);
    $member = Member::factory()->create(['category_id' => $category->id]);
    $event = Event::factory()->create(['event_date' => '2026-07-19', 'entry_fee' => 40, 'pool_fee' => 0]);
    subscribe($member, $this->entry, '2026-07-19');

    $breakdown = $this->pricing->price($member, $event); // $15 due after the $25 subscription credit
    $result = $this->pricing->applyVoucher($breakdown, availableBalanceCents: 10000, requestedCents: 1500);

    expect($result->voucherCoverageCents)->toBe(1500)
        ->and($result->amountPaidCents)->toBe(0);
});

test('applyVoucher is capped at the available balance', function () {
    $category = Category::factory()->create(['is_comped' => false]);
    $member = Member::factory()->create(['category_id' => $category->id]);
    $event = Event::factory()->create(['event_date' => '2026-07-19', 'entry_fee' => 40, 'pool_fee' => 0]);

    $breakdown = $this->pricing->price($member, $event); // $40 due, no subscription
    $result = $this->pricing->applyVoucher($breakdown, availableBalanceCents: 2500, requestedCents: 4000);

    expect($result->voucherCoverageCents)->toBe(2500)
        ->and($result->amountPaidCents)->toBe(1500);
});

test('applyVoucher is capped at what is due, never overpays', function () {
    $category = Category::factory()->create(['is_comped' => false]);
    $member = Member::factory()->create(['category_id' => $category->id]);
    $event = Event::factory()->create(['event_date' => '2026-07-19', 'entry_fee' => 10, 'pool_fee' => 0]);

    $breakdown = $this->pricing->price($member, $event); // $10 due
    $result = $this->pricing->applyVoucher($breakdown, availableBalanceCents: 10000, requestedCents: 5000);

    expect($result->voucherCoverageCents)->toBe(1000)
        ->and($result->amountPaidCents)->toBe(0);
});

test('applyEventComp waives entry regardless of what price() already covered, leaving pool untouched', function () {
    $category = Category::factory()->create(['is_comped' => false]);
    $member = Member::factory()->create(['category_id' => $category->id]);
    $event = Event::factory()->create(['event_date' => '2026-07-19', 'entry_fee' => 40, 'pool_fee' => 5]);

    $breakdown = $this->pricing->price($member, $event); // $45 due, no subscription
    $result = $this->pricing->applyEventComp($breakdown);

    expect($result->entryCoverageCents)->toBe(4000)
        ->and($result->entryCoveredBy)->toBe(EntryCoverageSource::EventComp)
        ->and(poolLine($result)->feeCents)->toBe(500)
        ->and(poolLine($result)->coverageCents)->toBe(0)
        ->and(poolLine($result)->coveredBy)->toBe(AddOnCoverageSource::None)
        ->and($result->amountPaidCents)->toBe(500);
});

test('applyEventComp overrides an existing regular subscription entry coverage', function () {
    $category = Category::factory()->create(['is_comped' => false]);
    $member = Member::factory()->create(['category_id' => $category->id]);
    $event = Event::factory()->create(['event_date' => '2026-07-19', 'entry_fee' => 40, 'pool_fee' => 0]);
    subscribe($member, $this->entry, '2026-07-19');

    $breakdown = $this->pricing->price($member, $event); // $15 due after the $25 subscription credit
    $result = $this->pricing->applyEventComp($breakdown);

    expect($result->entryCoverageCents)->toBe(4000)
        ->and($result->entryCoveredBy)->toBe(EntryCoverageSource::EventComp)
        ->and($result->amountPaidCents)->toBe(0);
});

test('applyEventComp leaves an already fully covered entry with its own coverage', function () {
    $category = Category::factory()->create(['is_comped' => false]);
    $subscriber = Member::factory()->create(['category_id' => $category->id]);
    $staff = Member::factory()->create(['category_id' => Category::factory()->create(['is_comped' => true])->id]);
    $event = Event::factory()->create(['event_date' => '2026-07-19', 'entry_fee' => 20, 'pool_fee' => 0]);
    subscribe($subscriber, $this->entry, '2026-07-19');

    $subscriberResult = $this->pricing->applyEventComp($this->pricing->price($subscriber, $event)); // $20 fee, $25 credit
    $staffResult = $this->pricing->applyEventComp($this->pricing->price($staff, $event));

    expect($subscriberResult->entryCoveredBy)->toBe(EntryCoverageSource::RegularSubscription)
        ->and($subscriberResult->amountPaidCents)->toBe(0)
        ->and($staffResult->entryCoveredBy)->toBe(EntryCoverageSource::Comp)
        ->and($staffResult->amountPaidCents)->toBe(0);
});

test('applyVoucher allows a partial amount, leaving the remainder due', function () {
    $category = Category::factory()->create(['is_comped' => false]);
    $member = Member::factory()->create(['category_id' => $category->id]);
    $event = Event::factory()->create(['event_date' => '2026-07-19', 'entry_fee' => 40, 'pool_fee' => 0]);

    $breakdown = $this->pricing->price($member, $event); // $40 due
    $result = $this->pricing->applyVoucher($breakdown, availableBalanceCents: 10000, requestedCents: 1000);

    expect($result->voucherCoverageCents)->toBe(1000)
        ->and($result->amountPaidCents)->toBe(3000);
});

test('credit and a voucher that cover a cents remainder leave exactly nothing due', function () {
    // As floats, $25.30 - $25.00 credit was 0.30000000000000071, and a $0.30
    // voucher left 7.1e-16 "due" -- enough to draw a transaction fee.
    $member = Member::factory()->create(['category_id' => Category::factory()->create(['is_comped' => false])->id]);
    $event = Event::factory()->create(['event_date' => '2026-07-19', 'entry_fee' => 25.30, 'pool_fee' => 0]);
    subscribe($member, $this->entry, '2026-07-19');

    $breakdown = $this->pricing->price($member, $event);
    $result = $this->pricing->applyVoucher($breakdown, availableBalanceCents: 30, requestedCents: 30);

    expect($breakdown->amountPaidCents)->toBe(30)
        ->and($result->voucherCoverageCents)->toBe(30)
        ->and($result->amountPaidCents)->toBe(0)
        ->and($result->toAttendanceAttributes())->toMatchArray([
            'entry_fee' => '25.30',
            'entry_coverage' => '25.00',
            'voucher_coverage' => '0.30',
            'amount_paid' => '0.00',
        ]);
});

test('a Regular subscriber pays full entry at an event subscriptions do not cover', function () {
    $member = Member::factory()->create(['category_id' => Category::factory()->create(['is_comped' => false])->id]);
    $event = Event::factory()->create(['event_date' => '2026-07-19', 'entry_fee' => 20, 'pool_fee' => 0, 'subscriptions_apply' => false]);
    subscribe($member, $this->entry, '2026-07-19');

    $breakdown = $this->pricing->price($member, $event);

    expect($breakdown->amountPaidCents)->toBe(2000)
        ->and($breakdown->entryCoverageCents)->toBe(0)
        ->and($breakdown->entryCoveredBy)->toBe(EntryCoverageSource::None);
});

test('an add-on subscription does not cover its line at an event subscriptions do not cover', function () {
    $member = Member::factory()->create(['category_id' => Category::factory()->create(['is_comped' => false])->id]);
    $event = Event::factory()->create(['event_date' => '2026-07-19', 'entry_fee' => 0, 'pool_fee' => 5, 'subscriptions_apply' => false]);
    subscribe($member, $this->pool, '2026-07-19');

    $breakdown = $this->pricing->price($member, $event);

    expect($breakdown->amountPaidCents)->toBe(500)
        ->and(poolLine($breakdown)->coveredBy)->toBe(AddOnCoverageSource::None);
});

test('a subscription selected at the desk does not cover an event subscriptions do not cover', function () {
    $member = Member::factory()->create(['category_id' => Category::factory()->create(['is_comped' => false])->id]);
    $event = Event::factory()->create(['event_date' => '2026-07-19', 'entry_fee' => 20, 'pool_fee' => 5, 'subscriptions_apply' => false]);

    $breakdown = $this->pricing->previewWithSelections($member, $event, regularSelected: true, addOnSubscriptionIdsSelected: [$this->pool->id]);

    expect($breakdown->amountPaidCents)->toBe(2500);
});

test('comped categories and the host keep their coverage at an event subscriptions do not cover', function () {
    $comped = Member::factory()->create(['category_id' => Category::factory()->create(['is_comped' => true])->id]);
    $host = Member::factory()->create(['category_id' => Category::factory()->create(['is_comped' => false])->id]);
    $event = Event::factory()->create(['event_date' => '2026-07-19', 'entry_fee' => 20, 'pool_fee' => 0, 'subscriptions_apply' => false, 'host_id' => $host->id]);

    expect($this->pricing->price($comped, $event)->amountPaidCents)->toBe(0)
        ->and($this->pricing->price($host, $event)->entryCoveredBy)->toBe(EntryCoverageSource::Host)
        ->and($this->pricing->price($host, $event)->amountPaidCents)->toBe(0);
});
