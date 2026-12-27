<?php

namespace App\Models;

use App\Enums\AddOnKind;
use App\Enums\WatchlistReviewDecision;
use App\Models\Scopes\TrainingExampleScope;
use Carbon\CarbonInterface;
use Database\Factories\MemberFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\ScopedBy;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasManyThrough;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;

#[ScopedBy([TrainingExampleScope::class])]
#[Fillable([
    'member_number', 'username', 'preferred_name', 'first_name', 'last_name', 'email', 'email_opt_in',
    'category_id', 'sponsor_id', 'date_vetted', 'prior_visits', 'dob', 'is_active', 'subscription_eligible',
    'on_watchlist', 'watchlist_reason', 'watchlist_review_on', 'is_banned', 'ban_reason', 'banned_until', 'probation_override_start',
    'missing_paperwork', 'is_deceased', 'rentals_blocked', 'rentals_blocked_reason', 'hospitality_note', 'notes',
    'desk_note', 'desk_note_until',
])]
class Member extends Model
{
    /** @use HasFactory<MemberFactory> */
    use HasFactory;

    /**
     * The kiosk code admits whoever presents it, so it never goes out in a
     * serialized member (exports, JSON).
     *
     * @var list<string>
     */
    protected $hidden = ['kiosk_token'];

    protected function casts(): array
    {
        return [
            'date_vetted' => 'date',
            'prior_visits' => 'integer',
            'dob' => 'date',
            'is_active' => 'boolean',
            'email_opt_in' => 'boolean',
            'subscription_eligible' => 'boolean',
            'on_watchlist' => 'boolean',
            'watchlist_review_on' => 'date',
            'watchlist_probation_start' => 'date',
            'is_banned' => 'boolean',
            'banned_until' => 'date',
            'probation_override_start' => 'date',
            'missing_paperwork' => 'boolean',
            'rentals_blocked' => 'boolean',
            'is_deceased' => 'boolean',
            'desk_note_until' => 'date',
            'guest_followup_sent_at' => 'datetime',
            'kiosk_token_generated_at' => 'datetime',
            'kiosk_token_emailed_at' => 'datetime',
        ];
    }

    /**
     * The note the Check-In Desk shows Door for this member, or null when
     * there is none or its last day has passed. Informational only: it never
     * affects admission or pricing.
     */
    public function currentDeskNote(): ?string
    {
        if (blank($this->desk_note) || $this->desk_note_until?->lt(today())) {
            return null;
        }

        return $this->desk_note;
    }

    public function category(): BelongsTo
    {
        return $this->belongsTo(Category::class);
    }

    public function sponsor(): BelongsTo
    {
        return $this->belongsTo(Member::class, 'sponsor_id');
    }

    public function user(): HasOne
    {
        return $this->hasOne(User::class);
    }

    public function sponsoredGuests(): HasMany
    {
        return $this->hasMany(Member::class, 'sponsor_id');
    }

    public function guestFollowupSentBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'guest_followup_sent_by');
    }

    public function subscriptions(): HasMany
    {
        return $this->hasMany(Subscription::class);
    }

    /**
     * Entry subscriptions paid in money or voucher credit; a $0 perk row is
     * neither. Backs Attendance::isSubscriptionPurchaseVisit().
     */
    public function paidEntrySubscriptions(): HasMany
    {
        return $this->subscriptions()
            ->whereRelation('addOn', 'kind', AddOnKind::Entry)
            ->where(fn ($query) => $query->where('amount_paid', '>', 0)->orWhere('voucher_coverage', '>', 0));
    }

    public function attendance(): HasMany
    {
        return $this->hasMany(Attendance::class);
    }

    public function vouchers(): HasMany
    {
        return $this->hasMany(Voucher::class);
    }

    public function addOnDayPasses(): HasMany
    {
        return $this->hasMany(AddOnDayPass::class);
    }

    public function banExceptions(): HasMany
    {
        return $this->hasMany(BanException::class);
    }

    public function statusChanges(): HasMany
    {
        return $this->hasMany(MemberStatusChange::class);
    }

    public function usernameChanges(): HasMany
    {
        return $this->hasMany(MemberUsernameChange::class);
    }

    public function watchlistReviews(): HasMany
    {
        return $this->hasMany(WatchlistReview::class);
    }

    /**
     * Append-only log of every paperwork/waiver signing -- see
     * hasValidPaperwork() for the read side and PaperworkType.
     */
    public function paperwork(): HasMany
    {
        return $this->hasMany(MemberPaperwork::class);
    }

    /**
     * Assigned via MemberForm's skills field, gated Admin+ by the
     * assign-member-skills gate (stronger than MemberResource's own
     * Manager+ floor) -- see App\Models\Skill.
     */
    public function skills(): BelongsToMany
    {
        return $this->belongsToMany(Skill::class);
    }

    /**
     * Reachable indefinitely, across every visit -- unlike Attendance's own
     * visit_note, which nothing ever surfaces once the visit is over. See
     * ActivePatrons::addBehaviorNoteAction() (the only write path) and
     * AttendanceBehaviorNotePolicy (Manager+ read, no write path at all).
     */
    public function behaviorNotes(): HasManyThrough
    {
        return $this->hasManyThrough(AttendanceBehaviorNote::class, Attendance::class);
    }

    /**
     * Every same-night entry→subscription correction on any of this
     * member's visits -- see App\Services\EntryCorrectionService.
     */
    public function paymentCorrections(): HasManyThrough
    {
        return $this->hasManyThrough(PaymentCorrection::class, Attendance::class);
    }

    /**
     * Every desk fix of a visit's payment method on this member's visits --
     * see App\Services\PaymentMethodCorrectionService.
     */
    public function paymentMethodCorrections(): HasManyThrough
    {
        return $this->hasManyThrough(PaymentMethodCorrection::class, Attendance::class);
    }

    /**
     * Everything taken back for this member on the Desk Undo screen -- see
     * App\Services\DeskUndoService.
     */
    public function deskUndos(): HasMany
    {
        return $this->hasMany(DeskUndo::class);
    }

    /**
     * Available account credit, always summed live from the ledger — never
     * stored, so it can't drift the way the old spreadsheet balance did.
     */
    public function voucherBalance(): float
    {
        return (float) $this->vouchers()->sum('amount');
    }

    public function isProspective(): bool
    {
        return $this->category->name === 'Prospective';
    }

    public function isGuest(): bool
    {
        return $this->category?->name === 'Guest';
    }

    /**
     * Records that the club has sent this guest its follow-up (welcome email,
     * waiver, membership info -- whatever it sends), and who marked it, and
     * moves the guest to the club's chosen category (Irregular by default:
     * once welcomed they're a standard member), or leaves them a Guest if
     * the club chose that. See MembershipSetting::guestFollowupTargetCategory().
     * Set only through here, not mass assignment, so the plain edit form
     * can't change it. Returns false for a non-guest, which is left untouched.
     */
    public function markGuestFollowupSent(User $by): bool
    {
        if (! $this->isGuest()) {
            return false;
        }

        $target = MembershipSetting::guestFollowupTargetCategory();

        $this->forceFill(array_merge(
            ['guest_followup_sent_at' => now(), 'guest_followup_sent_by' => $by->id],
            $target ? ['category_id' => $target->id] : [],
        ))->save();
        $this->unsetRelation('category');

        return true;
    }

    /**
     * Undoes markGuestFollowupSent(), e.g. after marking the wrong guest:
     * clears the mark and, if they're still in the category it moved them
     * to, moves them back to Guest. A member recategorized since is left in
     * their category.
     */
    public function clearGuestFollowup(): void
    {
        $target = MembershipSetting::guestFollowupTargetCategory();
        $revertToGuest = $this->guest_followup_sent_at !== null && $target !== null && $this->category_id === $target->id;

        $this->forceFill(array_merge(
            ['guest_followup_sent_at' => null, 'guest_followup_sent_by' => null],
            $revertToGuest ? ['category_id' => Category::where('name', 'Guest')->firstOrFail()->id] : [],
        ))->save();
        $this->unsetRelation('category');
    }

    /**
     * The code this member's kiosk QR carries, created on first use. Showing
     * or emailing the code again reuses it, so a printed card keeps working;
     * only regenerateKioskToken() replaces it. Not fillable: these two are
     * the only write paths.
     */
    public function ensureKioskToken(): string
    {
        return $this->kiosk_token ?? $this->regenerateKioskToken();
    }

    /**
     * Issues a new kiosk code; the old one stops working at once (a lost
     * card). The code only identifies the member -- the kiosk re-checks
     * admission, subscription and capacity on every scan.
     */
    public function regenerateKioskToken(): string
    {
        $this->forceFill([
            'kiosk_token' => Str::random(48),
            'kiosk_token_generated_at' => now(),
            // The emailed code no longer works, so a bulk send includes them again.
            'kiosk_token_emailed_at' => null,
        ])->save();

        return $this->kiosk_token;
    }

    public function hasActiveSubscriptionFor(AddOn $addOn, CarbonInterface $coveredMonth): bool
    {
        return $this->subscriptions()
            ->where('add_on_id', $addOn->id)
            ->whereDate('covered_month', $coveredMonth->toDateString())
            ->exists();
    }

    /**
     * A one-time purchase covering a subscribable add-on for exactly this
     * event -- distinct from a subscription, which covers a whole calendar
     * month. See docs/BLUEPRINT.md "Fee pipeline".
     */
    public function hasDayPassFor(AddOn $addOn, Event $event): bool
    {
        return $this->addOnDayPasses()->where('event_id', $event->id)->where('add_on_id', $addOn->id)->exists();
    }

    /**
     * Eligible once attended events reach the configured threshold, or a
     * manager has manually flagged the member — the latter exists to
     * grandfather in members whose pre-system attendance history isn't in the
     * attendance table.
     */
    public function isSubscriptionEligible(): bool
    {
        return $this->subscription_eligible
            || $this->eligibilityAttendanceCount() >= MembershipSetting::current()->subscription_eligibility_threshold;
    }

    /**
     * Attended events that count toward subscription eligibility: all-time,
     * or only those in the last N months when Membership Settings sets a
     * window. Also what the Check-In Desk shows as "(3/5 events attended)".
     * All-time includes prior_visits (visits from before these records);
     * a window can't, since those have no dates.
     */
    public function eligibilityAttendanceCount(): int
    {
        $windowMonths = MembershipSetting::current()->subscription_eligibility_window_months;

        return $this->attendance()
            ->whereNotNull('checked_in_at')
            ->when($windowMonths, fn ($query) => $query->where('checked_in_at', '>=', now()->subMonthsNoOverflow($windowMonths)))
            ->count()
            + ($windowMonths ? 0 : (int) $this->prior_visits);
    }

    /**
     * Never marked arrived at any event, and no visits from before these
     * records (prior_visits): an unarrived prepay doesn't count as a visit.
     * Lets a new member through after check-in closes
     * (Event::isCheckInClosedFor()).
     */
    public function isFirstVisit(): bool
    {
        return ! $this->hasPriorVisits()
            && ! $this->attendance()->whereNotNull('checked_in_at')->exists();
    }

    /**
     * Visits from before the club's records in this app start, e.g. an
     * import's per-year totals. Such a member has been before.
     */
    public function hasPriorVisits(): bool
    {
        return (int) $this->prior_visits > 0;
    }

    public function hasBanExceptionFor(Event $event): bool
    {
        return $this->banExceptions()->where('event_id', $event->id)->exists();
    }

    /**
     * True when the member has signed this paperwork type and, if the type
     * renews (renewal_months set), the latest signing is still within that
     * window. Same "derived, never stored" shape as isSubscriptionEligible().
     */
    public function hasValidPaperwork(PaperworkType $type): bool
    {
        $latest = $this->paperwork()
            ->where('paperwork_type_id', $type->id)
            ->max('signed_on');

        if (! $latest) {
            return false;
        }

        if ($type->renewal_months === null) {
            return true;
        }

        return Carbon::parse($latest)
            ->addMonths($type->renewal_months)
            ->isFuture();
    }

    /**
     * Whether the member may use a given add-on -- false only when an active
     * PaperworkType gates that add-on (gates_add_on_id) and the member lacks
     * valid paperwork for it (e.g. an expired Pool Waiver blocks Pool).
     * PricingService drops a gated add-on's line for a member this returns
     * false for; CheckIn blocks a day-pass purchase.
     */
    public function canUseAddOn(AddOn $addOn): bool
    {
        return PaperworkType::query()
            ->where('active', true)
            ->where('gates_add_on_id', $addOn->id)
            ->get()
            ->every(fn (PaperworkType $type) => $this->hasValidPaperwork($type));
    }

    /**
     * is_banned alone means "was placed in a banned state" -- the historical
     * record, never auto-flipped back (no cron: an automated change would
     * need a changed_by on the audit row with no authenticated user to
     * attribute it to). This is what every actual admission/eligibility
     * decision should read instead: banned_until null means a permanent
     * ban (unchanged from before this existed); a past date means the
     * suspension has run its course. Same "derived, never stored" shape as
     * isOnProbation().
     */
    public function isCurrentlyBanned(): bool
    {
        return $this->is_banned && (! $this->banned_until || ! $this->banned_until->isPast());
    }

    /**
     * A one-time-only payment method (Venmo, PayPal — any row flagged
     * payment_methods.one_time_only) may be used once per member, ever, but
     * only for entry-tier payments — check-in itself and a per-event add-on
     * day pass. It is deliberately NOT restricted for a subscription/
     * membership purchase (purchaseSubscriptionAction, the Subscriptions
     * resource's bulk purchase, or the Manager/Owner perk): a member can pay
     * their membership by Venmo/PayPal as many times as they like, it's only
     * a gate on using it for entry. Computed from actual payment history
     * rather than a stored flag, the same "derived, never stored" shape as
     * subscription eligibility. Using any one of them locks out all of them
     * (house rule: one electronic entry payment per member, not one per
     * brand).
     */
    public function hasUsedOneTimeMethod(): bool
    {
        $codes = PaymentMethod::oneTimeCodes();

        return $this->attendance()->whereIn('payment_method', $codes)->exists()
            || $this->addOnDayPasses()->whereIn('payment_method', $codes)->exists();
    }

    /**
     * Whether the one-time limit stops this member paying entry with a
     * one-time method now: they've used one, and their category isn't
     * exempt (categories.one_time_payment_exempt). Every gate on the limit
     * reads this, not hasUsedOneTimeMethod().
     */
    public function isOneTimeMethodLocked(): bool
    {
        return ! $this->isOneTimeMethodExempt() && $this->hasUsedOneTimeMethod();
    }

    /**
     * Whether this member's category lets them use one-time methods freely.
     */
    public function isOneTimeMethodExempt(): bool
    {
        return (bool) $this->category?->one_time_payment_exempt;
    }

    /**
     * Appends a dated marker to hospitality_note when a member's one-time
     * payment method is spent, so staff glancing at the member record see
     * it without digging through payment history. Prior content is kept,
     * not overwritten — the column is a short VARCHAR, so it's trimmed from
     * the front (oldest first) to fit rather than dropping the new note.
     */
    public function recordOneTimeMethodUsage(string $label): void
    {
        $note = "{$label} used ".now()->toDateString();
        $combined = $this->hospitality_note ? "{$this->hospitality_note}; {$note}" : $note;

        $this->update(['hospitality_note' => mb_substr($combined, -120)]);
    }

    /**
     * Reporting-only — never affects admission or pricing (see
     * AdmissionPolicy). Computed from probationStart(), same "derived, never
     * stored" pattern as subscription eligibility and the under-21 flag,
     * rather than a manually-toggled boolean.
     */
    public function isOnProbation(): bool
    {
        $start = $this->probationStart();

        if ($start === null) {
            return false;
        }

        return now()->lt($start->clone()->addDays(MembershipSetting::current()->probation_period_days));
    }

    /**
     * When the probation clock started: the date of the member's first entry
     * (first arrived attendance — a prepaid-but-not-arrived row doesn't
     * count), which is also when a new member first does paperwork at the
     * desk. date_vetted plays no part. probation_override_start lets a
     * manager set when the clock actually started for an edge case — it
     * replaces the first entry as the basis, it isn't an on/off flag like
     * subscription_eligible's manual override. Null = never been in, or
     * a member with visits from before these records (prior_visits): their
     * probation was over long before, so it never starts again.
     *
     * A list can preload the first entry with withMin('attendance',
     * 'checked_in_at') (MIN skips the null checked_in_at of an unarrived
     * prepay, so it's the same value) to avoid a query per member.
     */
    public function probationStart(): ?CarbonInterface
    {
        if ($this->probation_override_start !== null) {
            return $this->probation_override_start;
        }

        if ($this->hasPriorVisits()) {
            return null;
        }

        $firstEntry = array_key_exists('attendance_min_checked_in_at', $this->attributes)
            ? $this->attributes['attendance_min_checked_in_at']
            : $this->attendance()->whereNotNull('checked_in_at')->min('checked_in_at');

        return $firstEntry === null ? null : Carbon::parse($firstEntry)->startOfDay();
    }

    /**
     * Whether this member may register a guest, as far as club policy goes:
     * guests are switched on (Feature Flags), and the member isn't on
     * probation unless the club allows guests during it (Membership
     * Settings). The Check-In Desk separately requires the sponsor to be
     * checked in tonight.
     */
    public function canSponsorGuests(): bool
    {
        $settings = MembershipSetting::current();

        return $settings->guests_enabled
            && ($settings->guests_allowed_during_probation || ! $this->isOnProbation())
            && (! MembershipSetting::watchlistProbationBlocksGuests() || ! $this->isOnWatchlistProbation());
    }

    /**
     * A watchlist entry whose review date has arrived, waiting on an Owner's
     * decision. No date means the member stays on indefinitely and is never
     * due. Computed, never stored -- nothing flips on its own.
     */
    public function isWatchlistReviewDue(): bool
    {
        return $this->on_watchlist
            && $this->watchlist_review_on !== null
            && ! $this->watchlist_review_on->isFuture();
    }

    /**
     * Same condition as isWatchlistReviewDue(), for the Members nav badge and
     * table filter.
     */
    public function scopeWatchlistReviewDue(Builder $query): void
    {
        $query->where('on_watchlist', true)->whereDate('watchlist_review_on', '<=', today());
    }

    /**
     * Members whose very first visit fell on or after $from and before
     * $untilExclusive: an arrival in that span, none recorded earlier, and no
     * visits from before these records (the isFirstVisit() rule, applied to
     * a past span). Deliberately not created_at, which is the day the record
     * was made: a bulk import puts every member on one day.
     */
    public function scopeFirstVisitedBetween(Builder $query, CarbonInterface $from, CarbonInterface $untilExclusive): void
    {
        $query->where('prior_visits', 0)
            ->whereHas('attendance', fn (Builder $attendance) => $attendance
                ->where('checked_in_at', '>=', $from)
                ->where('checked_in_at', '<', $untilExclusive))
            ->whereDoesntHave('attendance', fn (Builder $attendance) => $attendance->where('checked_in_at', '<', $from));
    }

    /**
     * isSubscriptionEligible() as a query, for counting and listing: the
     * manual flag, or enough attended events (eligibilityAttendanceCount()'s
     * rule: within the settings' window if one is set, otherwise all-time
     * plus prior_visits).
     */
    public function scopeSubscriptionEligible(Builder $query): void
    {
        $settings = MembershipSetting::current();
        $windowMonths = $settings->subscription_eligibility_window_months;

        $attended = Attendance::query()
            ->selectRaw('count(*)')
            ->whereColumn('attendance.member_id', 'members.id')
            ->whereNotNull('checked_in_at')
            ->when($windowMonths, fn (Builder $attendance) => $attendance->where('checked_in_at', '>=', now()->subMonthsNoOverflow($windowMonths)));

        $query->where(fn (Builder $eligible) => $eligible
            ->where('subscription_eligible', true)
            ->orWhereRaw(
                '('.$attended->toSql().')'.($windowMonths ? '' : ' + members.prior_visits').' >= ?',
                [...$attended->getBindings(), $settings->subscription_eligibility_threshold],
            ));
    }

    /**
     * Probation after an Owner took the member off the watchlist -- separate
     * from new-member probation (isOnProbation()), though by default the same
     * length (MembershipSetting::watchlistProbationDays()), read live, so
     * changing the setting moves every current probation's end.
     * Informational at the desk; it only blocks guest sponsoring when
     * watchlistProbationBlocksGuests() says so.
     */
    public function isOnWatchlistProbation(): bool
    {
        $end = $this->watchlistProbationEndsOn();

        return $end !== null && today()->lt($end);
    }

    /**
     * The first day the member is no longer on watchlist probation, or null
     * when they aren't on it at all (never started, back on the watchlist, or
     * the club has no probation length set).
     */
    public function watchlistProbationEndsOn(): ?CarbonInterface
    {
        $days = MembershipSetting::watchlistProbationDays();

        if ($this->on_watchlist || $this->watchlist_probation_start === null || ! $days) {
            return null;
        }

        return $this->watchlist_probation_start->clone()->addDays($days);
    }

    /**
     * Records an Owner's decision on this member's watchlist entry, in one
     * transaction: the member update (which MemberObserver logs and guards)
     * plus the append-only watchlist_reviews row. Callers check the
     * resolve-watchlist gate first; the observer re-checks a removal.
     */
    public function resolveWatchlistReview(
        User $by,
        WatchlistReviewDecision $decision,
        ?CarbonInterface $newReviewOn = null,
        bool $startProbation = false,
        ?string $notes = null,
    ): WatchlistReview {
        abort_unless($this->on_watchlist, 422, 'This member is not on the watchlist.');

        $startProbation = $decision === WatchlistReviewDecision::Removed
            && $startProbation
            && MembershipSetting::watchlistProbationDays() !== null;

        if ($decision === WatchlistReviewDecision::Extended) {
            abort_unless($newReviewOn && $newReviewOn->isFuture(), 422, 'An extended review date must be after today.');
        } else {
            $newReviewOn = null;
        }

        return DB::transaction(function () use ($by, $decision, $newReviewOn, $startProbation, $notes): WatchlistReview {
            $previousReviewOn = $this->watchlist_review_on;

            match ($decision) {
                WatchlistReviewDecision::Removed => $this->forceFill([
                    'on_watchlist' => false,
                    'watchlist_probation_start' => $startProbation ? today() : $this->watchlist_probation_start,
                ]),
                WatchlistReviewDecision::Extended => $this->forceFill(['watchlist_review_on' => $newReviewOn]),
                WatchlistReviewDecision::KeptIndefinitely => $this->forceFill(['watchlist_review_on' => null]),
            };

            $this->save();

            return $this->watchlistReviews()->create([
                'decision' => $decision,
                'previous_review_on' => $previousReviewOn,
                'new_review_on' => $newReviewOn,
                'probation_started' => $startProbation,
                'notes' => $notes,
                'decided_by' => $by->id,
            ]);
        });
    }

    /**
     * Whether this member may register another guest on the visit
     * $attendance records, under Membership Settings' "Max guests per member
     * per night" (blank = no limit). Only guests they registered since
     * checking in on that visit count -- not returning guests who check in
     * under them, and not a calendar day, so a late event running past
     * midnight doesn't reset the count.
     */
    public function hasGuestAllowanceLeft(Attendance $attendance): bool
    {
        $max = MembershipSetting::current()->max_guests_per_night;

        if ($max === null) {
            return true;
        }

        if (! $attendance->checked_in_at) {
            return false;
        }

        return $this->sponsoredGuests()->where('created_at', '>=', $attendance->checked_in_at)->count() < $max;
    }

    /**
     * Whether this member has visited enough times before the visit
     * $attendance records to register a guest on it, under Membership
     * Settings' "Visits needed before bringing a guest" (blank = no
     * minimum). Counts arrived visits before this one plus prior_visits;
     * tonight's own visit never counts.
     */
    public function hasVisitsToSponsorGuests(Attendance $attendance): bool
    {
        $min = MembershipSetting::current()->min_visits_before_guests;

        if (! $min) {
            return true;
        }

        if (! $attendance->checked_in_at) {
            return false;
        }

        return $this->visitsBefore($attendance) >= $min;
    }

    /**
     * Arrived visits before the one $attendance records, plus visits from
     * before these records (prior_visits).
     */
    public function visitsBefore(Attendance $attendance): int
    {
        return $this->prior_visits + $this->attendance()
            ->whereNotNull('checked_in_at')
            ->where('checked_in_at', '<', $attendance->checked_in_at)
            ->count();
    }

    /**
     * Next available member_number, for MemberObserver to assign on create.
     * A plain MAX+1 rather than a counter table — a collision under
     * concurrent creates surfaces as a unique-constraint violation on
     * insert, which callers that need to be race-safe (e.g.
     * CheckIn::createGuest()) already retry the same way they retry a
     * username collision.
     */
    public static function nextMemberNumber(): int
    {
        return (int) (static::max('member_number') ?? 0) + 1;
    }

    /**
     * The field keys a club can enable for member search, mapped to the real
     * DB columns each one covers. "name" is one user-facing choice covering
     * both name columns. Drives every member picker in the app -- see
     * searchableColumns() / scopeMatchingSearch().
     *
     * @var array<string, string[]>
     */
    public const SEARCH_FIELD_COLUMNS = [
        'username' => ['username'],
        'name' => ['first_name', 'last_name'],
        'member_number' => ['member_number'],
        'preferred_name' => ['preferred_name'],
        'email' => ['email'],
    ];

    /**
     * The real DB columns member search should match on, per the club's
     * MembershipSetting::member_search_fields. Falls back to username-only
     * for a null/empty/all-unknown setting, so a picker is never left with
     * nothing to search.
     *
     * @return string[]
     */
    public static function searchableColumns(): array
    {
        $selected = MembershipSetting::current()->member_search_fields ?: ['username'];

        $columns = collect($selected)
            ->flatMap(fn (string $key): array => static::SEARCH_FIELD_COLUMNS[$key] ?? [])
            ->unique()
            ->values()
            ->all();

        return $columns ?: ['username'];
    }

    /**
     * A "%search%"-across-every-configured-column OR group, for pickers that
     * build their own where clause (e.g. ShowrunnerCompRequests, which ANDs
     * this with a not-banned filter). Filament relationship selects use
     * ->searchable(Member::searchableColumns()) directly instead.
     */
    /**
     * Members a user may link to their own login from My account: not
     * already linked to another login, and not any event's showrunner --
     * ShowrunnerCompRequests scopes by users.member_id, so a self-link must
     * never hand someone an event to request comps for.
     */
    public function scopeSelfLinkable(Builder $query): void
    {
        $query->whereDoesntHave('user')
            ->whereNotIn('id', Event::query()->whereNotNull('showrunner_id')->select('showrunner_id'));
    }

    public function scopeMatchingSearch(Builder $query, string $search): void
    {
        $columns = static::searchableColumns();

        $query->where(function (Builder $query) use ($columns, $search): void {
            foreach ($columns as $column) {
                $query->orWhere($column, 'like', "%{$search}%");
            }
        });
    }

    /**
     * A human "username, name, or member number"-style list of the enabled
     * search fields, for the check-in help text.
     */
    public static function searchableFieldsLabel(): string
    {
        $labels = [
            'username' => __('username'),
            'name' => __('name'),
            'member_number' => __('member number'),
            'preferred_name' => __('preferred name'),
            'email' => __('email'),
        ];

        $parts = collect(MembershipSetting::current()->member_search_fields ?: ['username'])
            ->map(fn (string $key): string => $labels[$key] ?? $key)
            ->values()
            ->all();

        if (count($parts) <= 1) {
            return $parts[0] ?? __('username');
        }

        if (count($parts) === 2) {
            return __(':first or :second', ['first' => $parts[0], 'second' => $parts[1]]);
        }

        $last = array_pop($parts);

        return implode(', ', $parts).__(', or :last', ['last' => $last]);
    }

    /**
     * A member picker's display label: one compact identifier -- the first
     * of username, name, preferred name, member number, email that the club
     * has enabled for search (MembershipSetting::member_search_fields,
     * default username-only) and the member has. Searching on more fields
     * doesn't lengthen every label; a field outside the enabled set never
     * appears, so PII shows only where the club opted in.
     *
     * Given the $search a dropdown result was found by, it also shows the
     * enabled field(s) that matched, so staff can see why a row came up
     * (e.g. "jdoe · jane@example.com" for a search on "jane@"). Email only
     * ever shows to Manager+ (view-sensitive-member-fields), matched or not.
     * Falls back to the username (or the id) so a row is never blank.
     */
    public static function pickerLabel(self $member, ?string $search = null): string
    {
        $fields = MembershipSetting::current()->member_search_fields ?: ['username'];
        $showEmail = Gate::allows('view-sensitive-member-fields');

        $name = trim(implode(', ', array_filter([$member->last_name, $member->first_name])), ', ');
        $display = [
            'username' => $member->username,
            'name' => $name,
            'preferred_name' => $member->preferred_name ? "\"{$member->preferred_name}\"" : null,
            'member_number' => $member->member_number ? "#{$member->member_number}" : null,
            'email' => $showEmail ? $member->email : null,
        ];
        $matches = [
            'username' => [$member->username],
            'name' => [$member->first_name, $member->last_name],
            'preferred_name' => [$member->preferred_name],
            'member_number' => [(string) $member->member_number],
            'email' => [$member->email],
        ];

        $available = array_values(array_filter(
            array_keys($display),
            fn (string $field): bool => in_array($field, $fields, true) && filled($display[$field]),
        ));

        if ($available === []) {
            return $member->username ?: "#{$member->id}";
        }

        $parts = [$display[$available[0]]];

        if (filled($search)) {
            foreach (array_slice($available, 1) as $field) {
                if (collect($matches[$field])->contains(fn (?string $value): bool => filled($value) && Str::contains($value, $search, ignoreCase: true))) {
                    $parts[] = $display[$field];
                }
            }
        }

        return implode(' · ', $parts);
    }

    /**
     * What the Check-In Desk shows for THIS member once they're selected --
     * the greeting line, the checked-in roster, voucher labels, the guest
     * sponsor note. Unlike pickerLabel() (a static helper for rendering many
     * candidates in a search dropdown, deliberately gated by
     * member_search_fields so PII is only exposed where staff actually
     * search for it), this is an instance method for an already-selected
     * member -- there's no picker/PII concern once the desk already knows
     * exactly who this is. MembershipSetting::checkin_display_name_field
     * picks the field; "full_name" is First Last (a natural greeting), not
     * pickerLabel()'s "Last, First" (built for a sortable list). Never
     * blank -- falls back to username if the chosen field has no value for
     * this member.
     */
    public function displayName(): string
    {
        $value = match (MembershipSetting::current()->checkin_display_name_field ?: 'preferred_name') {
            'full_name' => trim("{$this->first_name} {$this->last_name}"),
            'username' => $this->username,
            default => $this->preferred_name,
        };

        return filled($value) ? $value : $this->username;
    }
}
