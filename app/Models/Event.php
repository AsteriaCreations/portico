<?php

namespace App\Models;

use App\Models\Scopes\TrainingExampleScope;
use App\Support\Cents;
use Carbon\CarbonInterface;
use Database\Factories\EventFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Attributes\ScopedBy;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Carbon;

#[ScopedBy([TrainingExampleScope::class])]
#[Fillable(['event_date', 'starts_at', 'ends_at', 'checkin_closes_at', 'ended_notification_sent_at', 'comp_list_due_at', 'name', 'event_type_id', 'entry_fee', 'comped_entry_fee', 'pool_fee', 'workday_voucher_amount', 'workday_min_hours', 'door_prepay_enabled', 'has_auction', 'subscriptions_apply', 'showrunner_id', 'host_id', 'notes', 'created_by'])]
class Event extends Model
{
    /** @use HasFactory<EventFactory> */
    use HasFactory;

    /**
     * Mirrors the column default, so a just-created event (which doesn't
     * reload its row) is covered by subscriptions unless told otherwise.
     *
     * @var array<string, mixed>
     */
    protected $attributes = [
        'subscriptions_apply' => true,
    ];

    protected function casts(): array
    {
        return [
            'event_date' => 'date',
            'starts_at' => 'datetime',
            'ends_at' => 'datetime',
            'checkin_closes_at' => 'datetime',
            'ended_notification_sent_at' => 'datetime',
            'comp_list_due_at' => 'date',
            'entry_fee' => 'decimal:2',
            'comped_entry_fee' => 'decimal:2',
            'pool_fee' => 'decimal:2',
            'workday_voucher_amount' => 'decimal:2',
            'workday_min_hours' => 'decimal:2',
            'door_prepay_enabled' => 'boolean',
            'has_auction' => 'boolean',
            'subscriptions_apply' => 'boolean',
            'is_training_example' => 'boolean',
            'archived_at' => 'datetime',
        ];
    }

    /**
     * Every save path (form, duplicate, bulk upload, factory) gets a check-in
     * close time once the event has an end: blank means "use the default",
     * not "never close". A club wanting check-in open to the end sets it to
     * ends_at.
     */
    protected static function booted(): void
    {
        static::saving(function (Event $event): void {
            if ($event->checkin_closes_at === null && $event->starts_at && $event->ends_at) {
                $event->checkin_closes_at = static::defaultCheckInClose($event->starts_at, $event->ends_at);
            }
        });
    }

    /**
     * An event that runs past midnight closes check-in
     * checkin_close_minutes_overnight before its end; any other closes
     * checkin_close_minutes_same_day before (Membership Settings). Never
     * before the event starts.
     */
    public static function defaultCheckInClose(CarbonInterface $startsAt, CarbonInterface $endsAt): Carbon
    {
        $settings = MembershipSetting::current();
        $minutes = $endsAt->isSameDay($startsAt)
            ? $settings->checkin_close_minutes_same_day
            : $settings->checkin_close_minutes_overnight;

        return Carbon::instance(Carbon::instance($endsAt)->subMinutes($minutes)->max($startsAt));
    }

    /**
     * Whether the desk and kiosk have stopped taking new check-ins for this
     * event. Arrivals already on the Prepay/Comp List (markArrivedAction),
     * departures and future-event prepays are unaffected.
     */
    public function isCheckInClosed(): bool
    {
        return $this->checkin_closes_at !== null && $this->checkin_closes_at->lte(now());
    }

    /**
     * isCheckInClosed(), except for someone on their first visit: a
     * Prospective still doing paperwork at the close can be checked in
     * while the event stays on the desk, unless first_visit_after_close_enabled
     * is off. Desk only -- the kiosk reads isCheckInClosed() and stays closed
     * for everyone.
     */
    public function isCheckInClosedFor(Member $member): bool
    {
        if (! $this->isCheckInClosed()) {
            return false;
        }

        return ! MembershipSetting::current()->first_visit_after_close_enabled || ! $member->isFirstVisit();
    }

    public function eventType(): BelongsTo
    {
        return $this->belongsTo(EventType::class);
    }

    /**
     * How an event is named everywhere a person has to pick or recognise it
     * -- the check-in desk's picker, page titles and breadcrumbs. The name is
     * optional, so an unnamed event falls back to its type, and the date is
     * always there to tell repeat events apart.
     */
    public function label(): string
    {
        return $this->event_date->isoFormat('ll').' — '.($this->name ?? $this->eventType?->name ?? __('Untitled event'));
    }

    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function showrunner(): BelongsTo
    {
        return $this->belongsTo(Member::class, 'showrunner_id');
    }

    public function host(): BelongsTo
    {
        return $this->belongsTo(Member::class, 'host_id');
    }

    public function attendance(): HasMany
    {
        return $this->hasMany(Attendance::class);
    }

    public function compRequests(): HasMany
    {
        return $this->hasMany(CompRequest::class);
    }

    public function addOnDayPasses(): HasMany
    {
        return $this->hasMany(AddOnDayPass::class);
    }

    public function banExceptions(): HasMany
    {
        return $this->hasMany(BanException::class);
    }

    /**
     * Paid visits removed from this event -- see VisitRemovalService.
     */
    public function visitRemovals(): HasMany
    {
        return $this->hasMany(VisitRemoval::class);
    }

    /**
     * Cash paid to this event's instructor at the desk -- see
     * RegisterShiftService::recordInstructorPayout().
     */
    public function instructorPayouts(): HasMany
    {
        return $this->hasMany(InstructorPayout::class);
    }

    /**
     * The staff shifts this event needs -- see ShiftSlotService.
     */
    public function shiftSlots(): HasMany
    {
        return $this->hasMany(ShiftSlot::class);
    }

    /**
     * The event's run of show -- see EventTimelineService.
     */
    public function timelineItems(): HasMany
    {
        return $this->hasMany(EventTimelineItem::class)->orderBy('starts_at');
    }

    /**
     * What this event's auction offers (has_auction), by lot number.
     */
    public function auctionLots(): HasMany
    {
        return $this->hasMany(AuctionLot::class)->orderBy('lot_number');
    }

    /**
     * The private rental this event was created for, if it was one -- see
     * PrivateRentalService::book().
     */
    public function privateRental(): HasOne
    {
        return $this->hasOne(PrivateRental::class);
    }

    /**
     * Named entry prices, cheapest first. With any, the event is priced
     * only from them -- see EventPriceBand.
     *
     * @return HasMany<EventPriceBand, $this>
     */
    public function priceBands(): HasMany
    {
        return $this->hasMany(EventPriceBand::class)->orderBy('sort_order')->orderBy('price')->orderBy('id');
    }

    public function hasPriceBands(): bool
    {
        return $this->relationLoaded('priceBands')
            ? $this->priceBands->isNotEmpty()
            : $this->priceBands()->exists();
    }

    /**
     * The tiers this member may be sold: every open tier, plus each tier
     * whose qualifying events include one they arrived at (see
     * EventPriceBand::isAvailableTo()). One query for the member's visits,
     * however many tiers.
     *
     * @return Collection<int, EventPriceBand>
     */
    public function priceBandsFor(Member $member): Collection
    {
        $bands = $this->priceBands->loadMissing('qualifyingEvents');
        $required = $bands->flatMap(fn (EventPriceBand $band): array => $band->qualifyingEvents->modelKeys())->unique()->values()->all();
        $arrived = $required === [] ? [] : EventPriceBand::arrivedEventIds($member, $required);

        return $bands->filter(fn (EventPriceBand $band): bool => $band->isUnlockedBy($arrived))->values();
    }

    /**
     * The cheapest tier, for a visit whose entry is waived anyway (the Comp
     * List, an approved comp request); null on an event without tiers. With
     * a member, the cheapest tier they may be sold, so a comped visit
     * doesn't record a tier they don't qualify for -- unless every tier is
     * closed to them, when the event's cheapest stands in (entry is waived
     * either way, and a comp must not fail for want of a tier).
     */
    public function cheapestPriceBand(?Member $member = null): ?EventPriceBand
    {
        $theirs = $member === null ? null : $this->priceBandsFor($member)->sortBy(fn (EventPriceBand $band): array => [Cents::of($band->price), $band->id])->first();

        if ($theirs !== null) {
            return $theirs;
        }

        return $this->priceBands()->reorder()->orderBy('price')->orderBy('id')->first();
    }

    /**
     * Leaves out events made for a private rental. Everything that picks
     * "tonight's event" on its own -- the kiosk, check-in on sign-in, the
     * desk's default -- uses this, so a rental running alongside the night's
     * event never makes it look like two events at once. The desk's event
     * picker and Active Patrons still list rentals.
     *
     * @param  Builder<self>  $query
     */
    #[Scope]
    protected function excludingPrivateRentals(Builder $query): void
    {
        $query->whereDoesntHave('privateRental');
    }

    /**
     * Events the staff schedule still shows: unarchived ones, plus those
     * archived after they started -- the auto-archive (events:archive-ended)
     * puts every past event here a month on, and their shifts, who was
     * scheduled and who worked are history worth keeping in view. An event
     * archived before it began (called off) stays out. Showing is all this
     * allows: an archived event's shifts stay read-only
     * (ReadOnlyWhenEventArchived, ShiftScheduleService::isLocked()).
     */
    #[Scope]
    protected function onStaffSchedule(Builder $query): void
    {
        $query->where(fn (Builder $query) => $query
            ->whereNull('archived_at')
            ->orWhereRaw('archived_at >= COALESCE(starts_at, event_date)'));
    }

    public function archivedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'archived_by');
    }

    public function isArchived(): bool
    {
        return $this->archived_at !== null;
    }

    /**
     * Anything that points at this event and would block (or be lost by) a
     * hard delete: attendance and prepays, comp requests, day passes, ban
     * exceptions, removed paid visits. An event with none of these was created by mistake or never
     * used, and can simply be deleted; otherwise it can only be archived.
     */
    public function hasRecordedActivity(): bool
    {
        return $this->hasAnyAttendance()
            || ($this->comp_requests_exists ?? $this->compRequests()->exists())
            || ($this->add_on_day_passes_exists ?? $this->addOnDayPasses()->exists())
            || ($this->ban_exceptions_exists ?? $this->banExceptions()->exists())
            || ($this->visit_removals_exists ?? $this->visitRemovals()->exists());
    }

    /**
     * Uses a withExists('attendance') flag when the query loaded one (the
     * events table does, so its per-row action checks don't each query).
     */
    private function hasAnyAttendance(): bool
    {
        return (bool) ($this->attendance_exists ?? $this->attendance()->exists());
    }

    /**
     * A past event can always be archived. An upcoming one only while nobody
     * is on it, so no one's prepayment ends up on an event the desk can no
     * longer see.
     */
    public function canBeArchived(): bool
    {
        return ! $this->isArchived()
            && ($this->hasEnded() || ! $this->hasAnyAttendance());
    }

    /**
     * Columns set here rather than through #[Fillable], so a form can never
     * archive an event by posting archived_at.
     */
    public function archive(User $by): void
    {
        $this->forceFill(['archived_at' => now(), 'archived_by' => $by->id])->save();
    }

    public function unarchive(): void
    {
        $this->forceFill(['archived_at' => null, 'archived_by' => null])->save();
    }

    /**
     * Flat, non-subscribable add-ons (Sleepover, Private room rental, …)
     * this event actually offers at check-in -- see AddOn::events().
     *
     * @return BelongsToMany<AddOn, $this>
     */
    public function addOns(): BelongsToMany
    {
        return $this->belongsToMany(AddOn::class);
    }

    /**
     * "Today" per event_date alone breaks for an event that spans midnight —
     * once past 12am its event_date no longer matches "today" even though
     * it's still running. Widened here with the actual starts_at/ends_at
     * window (plus a configurable buffer on each side,
     * MembershipSetting::current()->event_window_buffer_minutes, admin-
     * editable via the Membership Settings page) as an alternative match,
     * not a replacement — event_date keeps its existing "whole calendar day"
     * reach for events that don't cross midnight, this only adds coverage
     * for ones that do. That whole-day reach runs only *from* starts_at
     * (less the buffer): a 9pm event isn't current at 10am, so the desk
     * can't check anyone into it early. It still runs to the end of the
     * day, for refunds and corrections after the event. Events with no
     * starts_at/ends_at (nullable for pre-existing events) fall back to the
     * event_date check alone. An archived event is never current, whatever
     * its dates.
     */
    public static function currentQuery(): Builder
    {
        $buffer = MembershipSetting::current()->event_window_buffer_minutes;
        $now = now();

        return static::query()->whereNull('archived_at')->where(fn ($query) => $query
            ->where(fn ($today) => $today
                ->whereDate('event_date', today())
                ->where(fn ($started) => $started
                    ->whereNull('starts_at')
                    ->orWhere('starts_at', '<=', $now->copy()->addMinutes($buffer))))
            ->orWhere(fn ($withinWindow) => $withinWindow
                ->whereNotNull('starts_at')
                ->whereNotNull('ends_at')
                ->where('starts_at', '<=', $now->copy()->addMinutes($buffer))
                ->where('ends_at', '>=', $now->copy()->subMinutes($buffer))));
    }

    /**
     * "Not yet past" — today or later by event_date, OR (for an event that
     * spans midnight, whose event_date has already ticked into yesterday)
     * still running per ends_at. Deliberately no buffer window here, unlike
     * currentQuery() — that method answers "is this happening right now,
     * within a few minutes' grace" for the check-in desk; this one answers
     * the coarser "hasn't ended" for scoping what a Showrunner can still
     * reach (see ShowrunnerCompRequests::eventOptionsQuery()). Archived
     * events are excluded, as in currentQuery().
     */
    public static function currentOrFutureQuery(): Builder
    {
        return static::query()->whereNull('archived_at')->where(fn ($query) => $query
            ->whereDate('event_date', '>=', today())
            ->orWhere(fn ($stillRunning) => $stillRunning
                ->whereNotNull('ends_at')
                ->where('ends_at', '>=', now())));
    }

    /**
     * Per-instance mirror of currentOrFutureQuery(): today or later by
     * event_date, or still running per ends_at. Archived events are excluded.
     */
    public function isCurrentOrFuture(): bool
    {
        if ($this->isArchived()) {
            return false;
        }

        return $this->event_date->gte(today())
            || ($this->ends_at !== null && $this->ends_at->gte(now()));
    }

    /**
     * Whether any event is running right now: what opens the kiosk
     * (KioskCheckInController::show()), and what "Show on kiosk" checks
     * before telling staff the tablet will show the code.
     */
    public static function anyCurrentlyActive(): bool
    {
        return static::currentQuery()->get()->contains(fn (Event $event): bool => $event->isCurrentlyActive());
    }

    /**
     * Per-instance mirror of currentQuery()'s own today-or-window logic, for
     * deciding whether a single already-loaded Event is happening right now
     * (a live arrival) vs. only selectable because of door_prepay_enabled
     * (a prepayment for later) — see CheckIn::checkInAction().
     */
    public function isCurrentlyActive(): bool
    {
        if ($this->isArchived()) {
            return false;
        }

        return ($this->event_date->isToday() && $this->hasCheckInWindowOpened()) || $this->isWithinTimeWindow();
    }

    /**
     * Whether starts_at, less event_window_buffer_minutes, has come. An
     * event with no start time counts as open all day.
     */
    public function hasCheckInWindowOpened(): bool
    {
        return $this->starts_at === null
            || $this->starts_at->lte(now()->addMinutes(MembershipSetting::current()->event_window_buffer_minutes));
    }

    /**
     * Strictly inside starts_at..ends_at, give or take
     * event_window_buffer_minutes -- unlike isCurrentlyActive(), which keeps
     * a same-day event current after it ends, this stops at ends_at. An event
     * with no start or end time never is. Used where nobody at the desk
     * decides, e.g. StaffLoginCheckInService.
     */
    public function isWithinTimeWindow(): bool
    {
        if ($this->isArchived() || ! $this->starts_at || ! $this->ends_at) {
            return false;
        }

        $buffer = MembershipSetting::current()->event_window_buffer_minutes;
        $now = now();

        return $this->starts_at->lte($now->copy()->addMinutes($buffer))
            && $this->ends_at->gte($now->copy()->subMinutes($buffer));
    }

    /**
     * Reporting-only, same as Member::isOnProbation() — nothing reads this to
     * block or gate the Comp List itself, it's purely a staff reminder.
     */
    public function isCompListOverdue(): bool
    {
        return $this->comp_list_due_at !== null && $this->comp_list_due_at->lt(today());
    }

    /**
     * An event with no ends_at set (nullable, for pre-existing events) is
     * never considered ended by this — matches NotifyEventEnded's own
     * whereNotNull('ends_at') eligibility filter, and gates whether
     * EventForm's read-only summary section has anything to show.
     */
    public function hasEnded(): bool
    {
        return $this->ends_at !== null && $this->ends_at->isPast();
    }
}
