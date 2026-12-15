<?php

use App\Enums\AddOnKind;
use App\Enums\AdmissionOutcome;
use App\Enums\EntryCoverageSource;
use App\Enums\Role;
use App\Filament\Admin\Pages\CheckIn;
use App\Models\AddOn;
use App\Models\Attendance;
use App\Models\Category;
use App\Models\Event;
use App\Models\EventType;
use App\Models\Member;
use App\Models\MembershipSetting;
use App\Models\PaymentMethod;
use App\Models\Plan;
use App\Models\Subscription;
use App\Models\User;
use App\Services\AdmissionPolicy;
use App\Services\Analytics\MembershipAnalytics;
use App\Services\Analytics\RevenueAnalytics;
use App\Services\Analytics\SubscriptionAnalytics;
use App\Services\CapacityService;
use App\Services\PricingService;
use App\Services\TrainingExampleEvents;
use App\Services\TrainingExampleMembers;
use App\Support\AnalyticsPeriod;
use App\Support\TrainingMode;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;

uses(RefreshDatabase::class);

beforeEach(function () {
    foreach (['Irregular', 'Guest', 'Prospective'] as $name) {
        Category::factory()->create(['name' => $name, 'is_comped' => false]);
    }
    Category::factory()->create(['name' => 'Staff', 'is_comped' => true]);

    $entry = AddOn::create(['name' => AddOn::ENTRY_NAME, 'kind' => AddOnKind::Entry, 'subscribable' => true]);
    Plan::create(['add_on_id' => $entry->id, 'price' => 60, 'credit' => 25, 'effective_from' => '2026-01-01']);
    PaymentMethod::firstOrCreate(['code' => 'cash'], ['label' => 'Cash', 'requires_register_shift' => true, 'active' => true, 'icon' => 'banknotes']);
    PaymentMethod::firstOrCreate(['code' => 'card'], ['label' => 'Card', 'active' => true, 'icon' => 'credit-card']);
    PaymentMethod::forgetCashCodes();

    $this->user = User::factory()->create(['active' => true, 'role' => Role::Door]);
    $this->actingAs($this->user);

    $type = EventType::factory()->create(['name' => 'Social']);
    $this->real = Event::factory()->create(['event_type_id' => $type->id, 'name' => 'Friday Social', 'event_date' => now()->subWeek()->toDateString(), 'entry_fee' => 20]);
});

function enterTraining(): array
{
    app(TrainingExampleEvents::class)->refresh(auth()->user());

    return TrainingExampleMembers::examples()->get()->keyBy('username')->all();
}

/**
 * Runs $callback as the desk in training mode does.
 */
function asTrainingDesk(Closure $callback): mixed
{
    app(TrainingMode::class)->showsExamples = true;

    try {
        return $callback();
    } finally {
        app(TrainingMode::class)->showsExamples = false;
    }
}

test('entering training mode makes a practice member for every situation, quietly', function () {
    $members = enterTraining();

    expect(array_keys($members))->toContain(
        'practice.subscriber', 'practice.bought-subscription', 'practice.first-visit', 'practice.guest',
        'practice.watchlist-in', 'practice.off-watchlist', 'practice.regular', 'practice.eligible',
        'practice.subscriber-waiting', 'practice.under-alcohol-age', 'practice.under-age', 'practice.watchlist',
        'practice.banned', 'practice.suspended', 'practice.deceased', 'practice.prospective',
        'practice.missing-paperwork', 'practice.comped', 'practice.prepaid', 'practice.host',
    )
        ->and(collect($members)->every(fn (Member $member): bool => $member->member_number === null))->toBeTrue()
        ->and($members['practice.guest']->sponsor_id)->toBe($members['practice.subscriber']->id)
        ->and(DB::table('member_status_changes')->count())->toBe(0);
});

test('the practice event\'s roster shows every icon to a desk in training mode', function () {
    enterTraining();
    $event = TrainingExampleEvents::main();
    session(['checkin.training_mode' => true]);

    $roster = Livewire::test('checked-in-roster', ['eventId' => $event->id]);
    $labels = collect($roster->instance()->attendances)->flatMap(fn (Attendance $visit): array => array_column($roster->instance()->markers($visit), 'label'));

    expect($roster->instance()->attendances)->toHaveCount(6)
        ->and($labels->unique()->values()->all())->toEqualCanonicalizing(['Watchlist', 'Recently off watchlist', 'Guest of Practice: Subscriber', 'New member — first visit', 'Bought a subscription'])
        ->and($roster->instance()->attendances->pluck('payment_method')->filter()->unique()->values()->all())->toEqualCanonicalizing(['cash', 'card']);
});

test('the practice people behave like the real thing at the desk', function () {
    $members = enterTraining();
    $event = TrainingExampleEvents::main();

    asTrainingDesk(function () use ($members, $event): void {
        $pricing = app(PricingService::class);
        $admission = app(AdmissionPolicy::class);
        $member = fn (string $key): Member => Member::find($members["practice.{$key}"]->id);

        expect($pricing->price($member('subscriber-waiting'), $event)->entryCoveredBy)->toBe(EntryCoverageSource::RegularSubscription)
            ->and($pricing->price($member('subscriber-waiting'), $event)->amountPaidCents)->toBe(0)
            ->and($pricing->price($member('regular'), $event)->amountPaidCents)->toBe(2000)
            ->and($pricing->price($member('host'), $event)->amountPaidCents)->toBe(0)
            ->and($admission->decide($member('under-age'), $event)->outcome)->toBe(AdmissionOutcome::Block)
            ->and($admission->decide($member('banned'), $event)->outcome)->toBe(AdmissionOutcome::Block)
            ->and($admission->decide($member('suspended'), $event)->outcome)->toBe(AdmissionOutcome::Block)
            ->and($admission->decide($member('deceased'), $event)->outcome)->toBe(AdmissionOutcome::Block)
            ->and($admission->decide($member('watchlist'), $event)->outcome)->toBe(AdmissionOutcome::Warn)
            ->and($admission->decide($member('under-alcohol-age'), $event)->outcome)->toBe(AdmissionOutcome::Flag)
            ->and($admission->decide($member('prospective'), $event)->outcome)->toBe(AdmissionOutcome::Capture)
            ->and($admission->decide($member('regular'), $event)->outcome)->toBe(AdmissionOutcome::Ok)
            ->and($member('first-visit')->isOnProbation())->toBeTrue()
            ->and(Attendance::where('member_id', $members['practice.prepaid']->id)->whereNull('checked_in_at')->exists())->toBeTrue();
    });
});

test('outside training mode the practice people, visits and subscriptions count nowhere', function () {
    $realMember = Member::factory()->create(['category_id' => Category::where('name', 'Irregular')->value('id')]);
    $period = AnalyticsPeriod::between(now()->subMonth(), now()->addDay());
    $revenue = app(RevenueAnalytics::class);
    $before = [
        $revenue->streams($period), $revenue->byPaymentMethod($period)->all(),
        app(MembershipAnalytics::class)->activeByCategory()->all(), app(SubscriptionAnalytics::class)->monthly($period),
        app(CapacityService::class)->occupancy(today()),
    ];

    enterTraining();

    expect(Member::pluck('id')->all())->toBe([$realMember->id])
        ->and(Attendance::count())->toBe(0)
        ->and(Subscription::count())->toBe(0)
        ->and(DB::table('analyst_members')->count())->toBe(1)
        ->and(DB::table('analyst_attendance')->count())->toBe(0)
        ->and([
            $revenue->streams($period), $revenue->byPaymentMethod($period)->all(),
            app(MembershipAnalytics::class)->activeByCategory()->all(), app(SubscriptionAnalytics::class)->monthly($period),
            app(CapacityService::class)->occupancy(today()),
        ])->toEqual($before);
});

test('refreshing again keeps the same members and rebuilds tonight\'s visits without doubling them', function () {
    $first = enterTraining();
    $visits = asTrainingDesk(fn (): int => Attendance::count());
    $subscriptions = asTrainingDesk(fn (): int => Subscription::count());

    $second = enterTraining();

    expect(collect($second)->map->id->all())->toBe(collect($first)->map->id->all())
        ->and(asTrainingDesk(fn (): int => Attendance::count()))->toBe($visits)
        ->and(asTrainingDesk(fn (): int => Subscription::count()))->toBe($subscriptions)
        ->and($visits)->toBe(7)
        ->and($subscriptions)->toBe(3);
});

test('a real member who already has a practice username is left alone', function () {
    $real = Member::factory()->create(['username' => 'practice.banned', 'is_banned' => false]);

    $members = enterTraining();

    expect($members)->not->toHaveKey('practice.banned')
        ->and($real->fresh()->is_banned)->toBeFalse();
});

test('the desk in training mode finds the practice people; outside it, it does not', function () {
    enterTraining();

    expect(asTrainingDesk(fn () => CheckIn::searchMembers('Practice')))->not->toBeEmpty()
        ->and(CheckIn::searchMembers('Practice'))->toBeEmpty();
});

test('watchlist probation off leaves the off-watchlist practice member without an icon but nothing breaks', function () {
    MembershipSetting::current()->update(['watchlist_probation_mode' => 'off']);

    expect(fn () => enterTraining())->not->toThrow(Throwable::class);
});
