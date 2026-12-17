<?php

namespace App\Services;

use App\Models\AddOn;
use App\Models\Attendance;
use App\Models\Category;
use App\Models\Event;
use App\Models\Member;
use App\Models\PaymentMethod;
use App\Models\Plan;
use App\Models\Scopes\TrainingExampleScope;
use App\Models\Subscription;
use App\Models\User;
use App\Support\Cents;
use App\Support\TrainingMode;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * The made-up members the Check-In Desk's training mode practises on: one
 * for each situation the desk handles. Some are already checked in to the
 * main practice event (TrainingExampleEvents::main()) so the checked-in
 * roster shows every icon: a subscriber, someone who bought a subscription
 * tonight, a first visit, a guest with their sponsor, someone on the
 * watchlist, someone recently off it, and cash and card payments. The rest
 * wait at the door: owing full price, subscription-eligible, a subscriber
 * with nothing to pay, under the alcohol age, under age, on the watchlist,
 * banned, suspended, deceased, a Prospective missing details, missing
 * paperwork, a comped category, prepaid, and the event's host.
 *
 * Every row here (members, their visits, the subscriptions) is marked
 * is_training_example and hidden everywhere but the desk in training mode
 * (TrainingExampleScope), and the raw report queries and analyst views
 * leave them out. Rebuilt each time the examples are refreshed, so the
 * visits are always tonight's; the members are updated in place by
 * username. Written quietly: no audit rows, no notifications, no member
 * numbers.
 */
class TrainingExampleMembers
{
    public const USERNAME_PREFIX = 'practice.';

    public function __construct(private PricingService $pricing) {}

    /**
     * @return array<string, Member> keyed by scenario
     */
    public function refresh(User $by): array
    {
        $mode = app(TrainingMode::class);
        $wasShowing = $mode->showsExamples;
        $mode->showsExamples = true;

        try {
            return DB::transaction(fn (): array => $this->rebuild($by));
        } finally {
            $mode->showsExamples = $wasShowing;
        }
    }

    /**
     * Every example member, past the scope that hides them.
     *
     * @return Builder<Member>
     */
    public static function examples(): Builder
    {
        return Member::withoutGlobalScope(TrainingExampleScope::class)->where('is_training_example', true);
    }

    /**
     * @return array<string, Member>
     */
    private function rebuild(User $by): array
    {
        Attendance::withoutGlobalScope(TrainingExampleScope::class)->where('is_training_example', true)->delete();
        Subscription::withoutGlobalScope(TrainingExampleScope::class)->where('is_training_example', true)->delete();

        $members = [];

        foreach ($this->scenarios() as $key => $attributes) {
            if ($member = $this->upsertMember($key, $attributes)) {
                $members[$key] = $member;
            }
        }

        static::examples()->whereNotIn('id', collect($members)->map->id->values()->all())->get()->each(function (Member $stale): void {
            static::examples()->where('sponsor_id', $stale->id)->update(['sponsor_id' => null]);
            $stale->deleteQuietly();
        });

        $event = TrainingExampleEvents::main();

        if ($event === null) {
            return $members;
        }

        if (isset($members['host'])) {
            $event->forceFill(['host_id' => $members['host']->id])->saveQuietly();
        }

        $this->subscribe($members['subscriber'] ?? null, $by, now()->subDays(10));
        $this->subscribe($members['subscriber_waiting'] ?? null, $by, now()->subDays(3));

        $cash = PaymentMethod::cashCodes()->first();
        $card = PaymentMethod::query()->where('active', true)->whereNotIn('code', PaymentMethod::cashCodes())->whereNotIn('code', ['comp', 'kiosk'])->orderBy('sort_order')->value('code');

        // Tonight's roster, newest last, each a few minutes apart.
        $roster = [
            'subscriber' => null,
            'first_visit' => $cash,
            'guest' => $card,
            'watchlist_in' => $cash,
            'off_watchlist' => $card,
            'bought_subscription' => null,
        ];
        $minutesAgo = count($roster) * 6;

        foreach ($roster as $key => $method) {
            if (! isset($members[$key])) {
                continue;
            }

            $visit = $this->visit($members[$key], $event, $by, now()->subMinutes($minutesAgo), $method);
            $minutesAgo -= 6;

            // Bought tonight, just after arriving: the roster's ticket icon.
            if ($key === 'bought_subscription') {
                $this->subscribe($members[$key], $by, $visit->created_at->clone()->addSeconds(5), $card);
                $this->reprice($visit, $members[$key], $event);
            }
        }

        // Paid ahead, not here yet: Mark arrived.
        if (isset($members['prepaid'])) {
            $this->visit($members['prepaid'], $event, $by, null, $card, prepaid: true);
        }

        return $members;
    }

    /**
     * Each scenario's member fields, keyed by scenario.
     *
     * @return array<string, array<string, mixed>>
     */
    private function scenarios(): array
    {
        $irregular = Category::where('name', 'Irregular')->value('id');
        $guest = Category::where('name', 'Guest')->value('id');
        $prospective = Category::where('name', 'Prospective')->value('id');
        $comped = Category::where('is_comped', true)->orderBy('sort_order')->value('id');
        $adult = now()->subYears(30)->toDateString();
        $regular = ['category_id' => $irregular, 'dob' => $adult, 'prior_visits' => 10];

        $scenarios = [
            // Checked in tonight.
            'subscriber' => [...$regular, 'preferred_name' => __('Practice: Subscriber')],
            'bought_subscription' => [...$regular, 'preferred_name' => __('Practice: Bought a subscription tonight'), 'subscription_eligible' => true],
            'first_visit' => [...$regular, 'preferred_name' => __('Practice: First visit'), 'prior_visits' => 0],
            'guest' => ['category_id' => $guest, 'dob' => $adult, 'preferred_name' => __('Practice: Guest'), 'sponsor' => 'subscriber'],
            'watchlist_in' => [...$regular, 'preferred_name' => __('Practice: On the watchlist (checked in)'), 'on_watchlist' => true, 'watchlist_reason' => __('Practice reason: keep an eye out.')],
            'off_watchlist' => [...$regular, 'preferred_name' => __('Practice: Recently off the watchlist'), 'watchlist_probation_start' => today()->subDays(3)->toDateString()],
            // Waiting at the door.
            'regular' => [...$regular, 'preferred_name' => __('Practice: Pays at the door')],
            'eligible' => [...$regular, 'preferred_name' => __('Practice: Can buy a subscription'), 'subscription_eligible' => true],
            'subscriber_waiting' => [...$regular, 'preferred_name' => __('Practice: Subscriber, nothing to pay')],
            'under_alcohol_age' => [...$regular, 'preferred_name' => __('Practice: Under the drinking age'), 'dob' => now()->subYears(19)->toDateString(), 'prior_visits' => 2],
            'under_age' => [...$regular, 'preferred_name' => __('Practice: Under age'), 'dob' => now()->subYears(16)->toDateString(), 'prior_visits' => 0],
            'watchlist' => [...$regular, 'preferred_name' => __('Practice: On the watchlist'), 'on_watchlist' => true, 'watchlist_reason' => __('Practice reason: check with a manager.')],
            'banned' => [...$regular, 'preferred_name' => __('Practice: Banned'), 'is_banned' => true, 'ban_reason' => __('Practice reason.')],
            'suspended' => [...$regular, 'preferred_name' => __('Practice: Suspended'), 'is_banned' => true, 'ban_reason' => __('Practice reason.'), 'banned_until' => today()->addWeeks(2)->toDateString()],
            'deceased' => [...$regular, 'preferred_name' => __('Practice: Deceased'), 'is_deceased' => true],
            'prospective' => ['category_id' => $prospective, 'preferred_name' => __('Practice: New sign-up (Prospective)')],
            'missing_paperwork' => [...$regular, 'preferred_name' => __('Practice: Missing paperwork'), 'missing_paperwork' => true],
            'comped' => ['category_id' => $comped, 'dob' => $adult, 'prior_visits' => 10, 'preferred_name' => __('Practice: Comped category (staff)')],
            'prepaid' => [...$regular, 'preferred_name' => __('Practice: Paid ahead')],
            'host' => [...$regular, 'preferred_name' => __('Practice: Tonight\'s host')],
        ];

        // A club without one of these categories skips that scenario.
        return array_filter($scenarios, fn (array $attributes): bool => $attributes['category_id'] !== null);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function upsertMember(string $key, array $attributes): ?Member
    {
        $username = self::USERNAME_PREFIX.str_replace('_', '-', $key);

        // Never take over a real member who happens to have the username.
        if (Member::withoutGlobalScope(TrainingExampleScope::class)->where('username', $username)->where('is_training_example', false)->exists()) {
            return null;
        }

        $sponsor = $attributes['sponsor'] ?? null;
        unset($attributes['sponsor']);

        $member = static::examples()->firstWhere('username', $username) ?? new Member;
        $hasIdentity = ($attributes['category_id'] ?? null) !== Category::where('name', 'Prospective')->value('id');

        $member->forceFill([
            'username' => $username,
            'first_name' => $hasIdentity ? __('Practice') : null,
            'last_name' => $hasIdentity ? str_replace('_', ' ', ucfirst($key)) : null,
            'email' => $hasIdentity ? $username.'@example.invalid' : null,
            'email_opt_in' => false,
            'dob' => null,
            'is_active' => true,
            'subscription_eligible' => false,
            'on_watchlist' => false,
            'watchlist_reason' => null,
            'watchlist_probation_start' => null,
            'is_banned' => false,
            'ban_reason' => null,
            'banned_until' => null,
            'missing_paperwork' => false,
            'is_deceased' => false,
            'prior_visits' => 0,
            'sponsor_id' => $sponsor !== null ? static::examples()->where('username', self::USERNAME_PREFIX.$sponsor)->value('id') : null,
            'notes' => __('Made up for training mode. Hidden outside the Check-In Desk\'s training mode.'),
            ...$attributes,
            'is_training_example' => true,
        ])->saveQuietly();

        return $member;
    }

    private function subscribe(?Member $member, User $by, Carbon $paidAt, ?string $method = null): void
    {
        if ($member === null) {
            return;
        }

        $entry = AddOn::entry();

        $subscription = new Subscription;
        $subscription->forceFill([
            'member_id' => $member->id,
            'add_on_id' => $entry->id,
            'covered_month' => today()->startOfMonth()->toDateString(),
            'amount_paid' => Plan::currentFor($entry, today())?->price ?? 0,
            'paid_on' => $paidAt->toDateString(),
            'payment_method' => $method,
            'recorded_by' => $by->id,
            'created_at' => $paidAt,
            'updated_at' => $paidAt,
            'is_training_example' => true,
        ])->saveQuietly();

        $member->unsetRelation('subscriptions');
        $member->unsetRelation('paidEntrySubscriptions');
    }

    private function visit(Member $member, Event $event, User $by, ?Carbon $arrivedAt, ?string $method, bool $prepaid = false): Attendance
    {
        $visit = new Attendance;
        $visit->forceFill([
            'member_id' => $member->id,
            'event_id' => $event->id,
            'checked_in_by' => $by->id,
            'checked_in_at' => $arrivedAt,
            'prepaid_ahead' => $prepaid,
            'created_at' => $arrivedAt ?? now()->subDay(),
            'updated_at' => $arrivedAt ?? now()->subDay(),
            'is_training_example' => true,
        ]);
        $this->price($visit, $member, $event);
        $visit->payment_method = Cents::of($visit->amount_paid) > 0 ? $method : null;
        $visit->saveQuietly();

        return $visit;
    }

    private function reprice(Attendance $visit, Member $member, Event $event): void
    {
        $this->price($visit, $member->fresh(), $event);
        $visit->payment_method = Cents::of($visit->amount_paid) > 0 ? $visit->payment_method : null;
        $visit->saveQuietly();
    }

    /**
     * What the desk would have charged, so each visit looks like a real one.
     */
    private function price(Attendance $visit, Member $member, Event $event): void
    {
        try {
            $breakdown = $this->pricing->price($member, $event, $event->hasPriceBands() ? $event->cheapestPriceBand($member) : null);
        } catch (PriceBandRequired) {
            return;
        }

        $visit->forceFill($breakdown->toAttendanceAttributes());
    }
}
