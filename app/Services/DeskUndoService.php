<?php

namespace App\Services;

use App\Enums\AddOnCoverageSource;
use App\Enums\DeskUndoKind;
use App\Enums\EntryCoverageSource;
use App\Enums\Role;
use App\Filament\Admin\Resources\Members\MemberResource;
use App\Models\AddOn;
use App\Models\AddOnDayPass;
use App\Models\Attendance;
use App\Models\AttendanceBehaviorNote;
use App\Models\CompRequest;
use App\Models\DeskUndo;
use App\Models\Event;
use App\Models\Member;
use App\Models\MembershipSetting;
use App\Models\PaymentCorrection;
use App\Models\PaymentMethod;
use App\Models\PaymentMethodCorrection;
use App\Models\Subscription;
use App\Models\User;
use App\Models\Voucher;
use App\Support\Cents;
use Carbon\CarbonInterface;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification as LaravelNotification;

/**
 * The Desk Undo screen: takes back a desk activity done by mistake, for the
 * last member a staffer served (Door+) or any member checked in tonight
 * (Manager+), behind the desk_undo_enabled flag.
 *
 * Nothing is edited away. Undoing a desk refund writes a reversing
 * payment_corrections row (reverses_payment_correction_id), puts the visit's
 * amount back and clears its departure, and retracts the refund's behavior
 * note. Undoing a departure clears departed_at. Undoing a subscription sale
 * (every month of a bundle) or a day pass deletes those rows -- the one
 * sanctioned removal of a day pass -- refused while a visit still relies on
 * its coverage, unless the check-in that used it is undone in the same go.
 * Undoing a check-in voids the visit so they can check in fresh: the visit
 * is deleted (its add-on lines and discount with it), and the histories
 * that pointed at it -- a refund and its reversal, the refund's behavior
 * note, a payment method correction -- move to the desk_undos row instead
 * (desk_undo_id), so nothing is lost. Each undo also leaves a desk_undos
 * row (what, how much, a full snapshot, who and why), and the Owners are
 * notified.
 *
 * Door works within membership_settings.desk_refund_window_minutes of the
 * activity; Manager+ any time tonight. Money is only ever moved back while
 * the register shift is open, so the shift's ordinary SUMs pick it up.
 * Re-admitting someone is capacity-checked like a check-in.
 */
class DeskUndoService
{
    /**
     * How far back "the last member you served" looks.
     */
    public const LAST_MEMBER_LOOKBACK_HOURS = 12;

    public function __construct(private CapacityService $capacity, private DeskApprovalService $approvals) {}

    public function windowMinutes(): int
    {
        return MembershipSetting::current()->desk_refund_window_minutes;
    }

    /**
     * The member on this staffer's most recent desk write: a check-in, a
     * refund or correction, a subscription or a day pass.
     */
    public function lastMemberFor(User $staff): ?Member
    {
        $since = now()->subHours(self::LAST_MEMBER_LOOKBACK_HOURS);

        $candidates = collect([
            Attendance::query()
                ->where('checked_in_by', $staff->id)
                ->where('checked_in_at', '>=', $since)
                ->orderByDesc('checked_in_at')->orderByDesc('id')
                ->first(['member_id', 'checked_in_at as at']),
            PaymentCorrection::query()
                ->join('attendance', 'attendance.id', '=', 'payment_corrections.attendance_id')
                ->where('payment_corrections.corrected_by', $staff->id)
                ->where('payment_corrections.created_at', '>=', $since)
                ->orderByDesc('payment_corrections.created_at')->orderByDesc('payment_corrections.id')
                ->first(['attendance.member_id', 'payment_corrections.created_at as at']),
            Subscription::query()
                ->where('recorded_by', $staff->id)
                ->where('created_at', '>=', $since)
                ->orderByDesc('created_at')->orderByDesc('id')
                ->first(['member_id', 'created_at as at']),
            AddOnDayPass::query()
                ->where('recorded_by', $staff->id)
                ->where('created_at', '>=', $since)
                ->orderByDesc('created_at')->orderByDesc('id')
                ->first(['member_id', 'created_at as at']),
            // An undo keeps that member as the last one served, even after
            // voiding the check-in that made them so.
            DeskUndo::query()
                ->where('undone_by', $staff->id)
                ->where('created_at', '>=', $since)
                ->orderByDesc('created_at')->orderByDesc('id')
                ->first(['member_id', 'created_at as at']),
        ])->filter();

        $latest = $candidates->sortByDesc(fn ($row): string => (string) $row->getRawOriginal('at'))->first();

        return $latest ? Member::find($latest->member_id) : null;
    }

    /**
     * Why this person can't undo anything for this member, or null.
     */
    public function memberRefusal(Member $member, User $user): ?string
    {
        return match (true) {
            ! MembershipSetting::current()->desk_undo_enabled => __('The Desk Undo screen is turned off.'),
            ! $user->role->atLeast(Role::Door) => __('Only Door staff or above can undo a desk activity.'),
            ! $this->reaches($user) && $this->lastMemberFor($user)?->id !== $member->id => __('You can only undo for the last member you served. A Manager can undo for anyone.'),
            default => null,
        };
    }

    /**
     * Everything the screen offers to undo for this member tonight, undoable
     * or not (with the reason).
     *
     * @return Collection<int, DeskUndoActivity>
     */
    public function activitiesFor(Member $member, User $user): Collection
    {
        return $this->tonightsVisits($member)
            ->flatMap(fn (Attendance $visit): array => array_filter([
                $this->refundActivity($visit, $user),
                $this->departureActivity($visit, $user),
                $this->checkInActivity($visit, $user),
            ]))
            ->merge($this->subscriptionActivities($member, $user))
            ->merge($this->dayPassActivities($member, $user))
            ->values();
    }

    /**
     * Whether undoing these activities for this member needs a Manager's
     * desk PIN: only for a login under "With a Manager's PIN"
     * (User::deskUndoAccess()), and only when it reaches past a Door login's
     * own limits -- another member than its last one, or something older
     * than the undo window.
     *
     * @param  list<string>  $keys
     */
    public function needsApproval(Member $member, array $keys, User $user): bool
    {
        if (! $user->mayUndoWithApproval()) {
            return false;
        }

        if ($this->lastMemberFor($user)?->id !== $member->id) {
            return true;
        }

        return $this->activitiesFor($member, $user)
            ->whereIn('key', $keys)
            ->contains(fn (DeskUndoActivity $activity): bool => $this->isPastDoorWindow($activity->at));
    }

    /**
     * Undoes the chosen activities (by DeskUndoActivity::$key) in one go.
     *
     * A login that needs a Manager's PIN for this (needsApproval()) gets the
     * whole undo refused, by App\Exceptions\CheckInRefused, on a wrong or
     * missing one; the approver is kept on each desk_undos row.
     *
     * @param  list<string>  $keys
     * @return Collection<int, DeskUndo>
     */
    public function undo(Member $member, array $keys, User $by, string $reason, int|string|null $approverId = null, ?string $approvalPin = null): Collection
    {
        abort_if(blank($reason), 422, __('A reason is required to undo a desk activity.'));
        abort_if($keys === [], 422, __('Pick at least one thing to undo.'));

        $refusal = $this->memberRefusal($member, $by);
        abort_if($refusal !== null, 403, $refusal ?? '');

        // Check-ins go first, so a subscription or day pass that only their
        // visit used is free to undo by the time its turn comes.
        $isCheckIn = fn (string $key): bool => str_starts_with($key, DeskUndoKind::CheckIn->value.':');
        $keys = collect($keys)->unique()->sortBy(fn (string $key): int => $isCheckIn($key) ? 0 : 1)->values()->all();

        foreach (array_filter($keys, $isCheckIn) as $key) {
            $visitId = substr($key, strlen(DeskUndoKind::CheckIn->value) + 1);

            abort_if(
                in_array(DeskUndoKind::Refund->value.':'.$visitId, $keys, true) || in_array(DeskUndoKind::Departure->value.':'.$visitId, $keys, true),
                422,
                __('Undoing the check-in already takes care of its refund and departure. Untick those.'),
            );
        }

        // Before the transaction, like the settings read below: a wrong PIN
        // is counted in the cache, which a rollback would erase.
        $approver = $this->needsApproval($member, $keys, $by)
            ? $this->approvals->approve($approverId, $approvalPin, __('nothing undone'), attemptedBy: $by)
            : null;

        // Read before the transaction: lockForAdmission() has to be its
        // first read (see CapacityService).
        MembershipSetting::current();

        $undos = DB::transaction(function () use ($member, $keys, $by, $reason, $approver): Collection {
            $this->capacity->lockForAdmission();

            $undos = collect();

            foreach ($keys as $key) {
                // Re-read every time: an earlier undo in this same batch may
                // have changed the visit (and occupancy) this one depends on.
                $activity = $this->activitiesFor($member, $by)->firstWhere('key', $key);

                abort_if($activity === null, 422, __('That can no longer be undone. Reload and try again.'));
                abort_if($activity->refusal !== null, 422, $activity->refusal ?? '');
                // Still set only when the check-in it covered wasn't ticked
                // (a ticked one has already been undone above).
                abort_if($activity->requiresKey !== null, 422, __('Tick the check-in it covered too, and undo them together.'));

                $undos->push(match ($activity->kind) {
                    DeskUndoKind::Refund => $this->undoRefund($this->lockVisit($activity), $activity->refund, $by, $reason),
                    DeskUndoKind::Departure => $this->undoDeparture($this->lockVisit($activity), $by, $reason),
                    DeskUndoKind::CheckIn => $this->undoCheckIn($this->lockVisit($activity), $by, $reason),
                    DeskUndoKind::Subscription => $this->undoSubscriptionSale($member, $activity->subscriptions, $by, $reason),
                    DeskUndoKind::DayPass => $this->undoDayPass($activity->dayPass, $by, $reason),
                });
            }

            if ($approver) {
                // Set as each row is written, in the same transaction.
                $undos->each(fn (DeskUndo $undo) => $undo->forceFill(['approved_by' => $approver->id])->save());
            }

            return $undos;
        });

        $this->notifyOwners($member, $undos, $by, $reason, $approver);

        return $undos;
    }

    /**
     * What staff hand over (or take) for these undos, for the success toast.
     *
     * @param  Collection<int, DeskUndo>  $undos
     */
    public function moneyInstruction(Collection $undos): string
    {
        $lines = $undos
            ->filter(fn (DeskUndo $undo): bool => Cents::of($undo->amount) > 0)
            ->map(function (DeskUndo $undo): string {
                $money = [
                    'amount' => MembershipSetting::formatMoney(Cents::toFloat(Cents::of($undo->amount))),
                    'method' => $this->methodLabel($undo->payment_method),
                ];

                // An undone refund is money coming back in; an undone sale
                // is money going back out.
                return $undo->kind === DeskUndoKind::Refund
                    ? __('Collect :amount (:method) again.', $money)
                    : __('Hand back :amount (:method).', $money);
            });

        return $lines->isEmpty() ? __('No money changes hands.') : $lines->implode(' ');
    }

    private function lockVisit(DeskUndoActivity $activity): Attendance
    {
        return Attendance::whereKey($activity->visit?->id)->lockForUpdate()->firstOrFail();
    }

    /**
     * Subscriptions sold to this member at the desk recently, one activity
     * per sale: a bundle's months (its "i of N" rows) undo together. A row
     * granted rather than sold (the Manager & Owner perk) isn't offered.
     *
     * @return Collection<int, DeskUndoActivity>
     */
    private function subscriptionActivities(Member $member, User $user): Collection
    {
        return Subscription::query()
            ->with(['addOn', 'registerShift'])
            ->where('member_id', $member->id)
            ->whereNotNull('recorded_by')
            ->whereNull('comp_source')
            ->where('created_at', '>=', now()->subHours(self::LAST_MEMBER_LOOKBACK_HOURS))
            ->orderBy('id')
            ->get()
            ->groupBy(fn (Subscription $row): string => $this->saleKey($row))
            ->map(fn (Collection $rows): DeskUndoActivity => $this->subscriptionActivity($member, $rows->values(), $user))
            ->values();
    }

    /**
     * Rows bought in one sale share their add-on, seller, shift and method;
     * a bundle's rows also share the text after "i of N — " in their notes.
     * Anything else (a single month bought at check-in) is its own sale.
     */
    private function saleKey(Subscription $row): string
    {
        $bundle = preg_match('/^\d+ of \d+ — (.+)$/u', (string) $row->notes, $matches) === 1 ? $matches[1] : 'row:'.$row->id;

        return implode('|', [$row->add_on_id, $row->recorded_by, $row->register_shift_id, $row->payment_method, $bundle]);
    }

    /**
     * @param  Collection<int, Subscription>  $rows
     */
    private function subscriptionActivity(Member $member, Collection $rows, User $user): DeskUndoActivity
    {
        $first = $rows->first();
        $ids = $rows->pluck('id');
        $cents = $rows->sum(fn (Subscription $row): int => Cents::of($row->amount_paid));
        $months = $rows->map(fn (Subscription $row): string => $row->covered_month->isoFormat('MMM YYYY'))->implode(', ');

        $usedBy = Attendance::query()
            ->with(['event', 'registerShift'])
            ->where('member_id', $member->id)
            ->whereHas('event', fn ($event) => $event->where(fn ($inMonths) => $rows->each(
                fn (Subscription $row) => $inMonths->orWhere(fn ($month) => $month
                    ->whereYear('event_date', $row->covered_month->year)
                    ->whereMonth('event_date', $row->covered_month->month)),
            )))
            ->where(fn ($covered) => $first->add_on_id === AddOn::entry()->id
                ? $covered->where('entry_covered_by', EntryCoverageSource::RegularSubscription)
                : $covered->whereHas('addOns', fn ($line) => $line
                    ->where('add_on_id', $first->add_on_id)
                    ->where('covered_by', AddOnCoverageSource::Subscription)))
            ->get();

        $checkIn = $this->coveringCheckIn($usedBy, $user);

        return new DeskUndoActivity(
            key: DeskUndoKind::Subscription->value.':'.$first->id,
            kind: DeskUndoKind::Subscription,
            label: __('Undo the :addon subscription sold for :months', ['addon' => $first->addOn->name, 'months' => $months]),
            detail: $this->withCheckIn(__('Hand back :amount (:method). Those months are no longer paid for.', [
                'amount' => MembershipSetting::formatMoney(Cents::toFloat($cents)),
                'method' => $this->methodLabel($first->payment_method),
            ]), $checkIn),
            refusal: match (true) {
                $rows->contains(fn (Subscription $row): bool => Cents::of($row->voucher_coverage) > 0)
                    || Voucher::whereIn('subscription_id', $ids)->exists() => __('This subscription used voucher credit, so a Manager has to fix it.'),
                PaymentCorrection::whereIn('subscription_id', $ids)->exists() => __('This subscription came from converting a paid entry, so a Manager has to fix it.'),
                $rows->contains(fn (Subscription $row): bool => (bool) $row->registerShift?->closed_at) => __('The register shift it was sold on has closed, so it can\'t be undone here.'),
                $usedBy->isNotEmpty() && $checkIn === null => __('The visit to :event used this subscription, so it can\'t be undone on its own.', ['event' => $usedBy->first()->event->label()]),
                $this->isPastWindow($first->created_at, $user) => $this->pastWindowMessage(),
                default => null,
            },
            subscriptions: $rows,
            requiresKey: $checkIn?->key,
            at: $first->created_at,
        );
    }

    /**
     * The check-in to undo along with a sale, when exactly one visit used
     * the sale and that visit can itself be voided right now; else null.
     *
     * @param  Collection<int, Attendance>  $usedBy
     */
    private function coveringCheckIn(Collection $usedBy, User $user): ?DeskUndoActivity
    {
        if ($usedBy->count() !== 1) {
            return null;
        }

        $visit = $usedBy->sole();

        $isTonight = $visit->checked_in_at !== null
            && Event::currentQuery()->whereKey($visit->event_id)->exists();

        $checkIn = $isTonight ? $this->checkInActivity($visit, $user) : null;

        return $checkIn?->refusal === null ? $checkIn : null;
    }

    private function withCheckIn(string $detail, ?DeskUndoActivity $checkIn): string
    {
        return $checkIn === null
            ? $detail
            : $detail.' '.__('The visit to :event used it, so undo that check-in with it.', ['event' => $checkIn->visit->event->label()]);
    }

    /**
     * Day passes sold to this member at the desk recently.
     *
     * @return Collection<int, DeskUndoActivity>
     */
    private function dayPassActivities(Member $member, User $user): Collection
    {
        return AddOnDayPass::query()
            ->with(['addOn', 'event', 'registerShift'])
            ->where('member_id', $member->id)
            ->where('created_at', '>=', now()->subHours(self::LAST_MEMBER_LOOKBACK_HOURS))
            ->orderBy('id')
            ->get()
            ->map(function (AddOnDayPass $pass) use ($user): DeskUndoActivity {
                $usedBy = $this->dayPassUsedBy($pass);
                $checkIn = $this->coveringCheckIn($usedBy, $user);

                return new DeskUndoActivity(
                    key: DeskUndoKind::DayPass->value.':'.$pass->id,
                    kind: DeskUndoKind::DayPass,
                    label: __('Undo the :addon day pass for :event', ['addon' => $pass->addOn->name, 'event' => $pass->event->label()]),
                    detail: $this->withCheckIn(__('Hand back :amount (:method).', [
                        'amount' => MembershipSetting::formatMoney(Cents::toFloat(Cents::of($pass->amount_paid))),
                        'method' => $this->methodLabel($pass->payment_method),
                    ]), $checkIn),
                    refusal: match (true) {
                        (bool) $pass->registerShift?->closed_at => __('The register shift it was sold on has closed, so it can\'t be undone here.'),
                        $usedBy->isNotEmpty() && $checkIn === null => __('The visit to :event used this day pass, so it can\'t be undone on its own.', ['event' => $pass->event->label()]),
                        $this->isPastWindow($pass->created_at, $user) => $this->pastWindowMessage(),
                        default => null,
                    },
                    dayPass: $pass,
                    requiresKey: $checkIn?->key,
                    at: $pass->created_at,
                );
            });
    }

    /**
     * @return Collection<int, Attendance>
     */
    private function dayPassUsedBy(AddOnDayPass $pass): Collection
    {
        return Attendance::query()
            ->with(['event', 'registerShift'])
            ->where('member_id', $pass->member_id)
            ->where('event_id', $pass->event_id)
            ->whereHas('addOns', fn ($line) => $line
                ->where('add_on_id', $pass->add_on_id)
                ->where('covered_by', AddOnCoverageSource::DayPass))
            ->get();
    }

    /**
     * Subscriptions aren't a ledger (a Manager can edit or delete one on the
     * Subscriptions list), so the sale's rows are deleted, with the whole
     * of each kept in the undo's snapshot. Their shift is open, so its
     * expected cash drops by what's handed back.
     *
     * @param  Collection<int, Subscription>  $rows
     */
    private function undoSubscriptionSale(Member $member, Collection $rows, User $by, string $reason): DeskUndo
    {
        $locked = Subscription::whereIn('id', $rows->pluck('id'))->lockForUpdate()->orderBy('id')->get();
        abort_unless($locked->count() === $rows->count(), 422, __('That can no longer be undone. Reload and try again.'));

        $first = $locked->first();

        $undo = DeskUndo::create([
            'member_id' => $member->id,
            'event_id' => null,
            'register_shift_id' => $first->register_shift_id,
            'kind' => DeskUndoKind::Subscription,
            'amount' => Cents::toDecimal($locked->sum(fn (Subscription $row): int => Cents::of($row->amount_paid))),
            'payment_method' => $first->payment_method,
            'snapshot' => $locked->map(fn (Subscription $row): array => $row->attributesToArray())->all(),
            'reason' => $reason,
            'undone_by' => $by->id,
        ]);

        Subscription::whereIn('id', $locked->pluck('id'))->delete();

        return $undo;
    }

    /**
     * Day passes are append-only everywhere else (AddOnDayPassPolicy); this
     * is the one sanctioned removal, like VisitRemovalService for a visit:
     * only while the pass's shift is open, with the whole row kept in the
     * undo's snapshot. The member's one-time method lock is derived from
     * their rows, so it lifts by itself if this pass was what set it.
     */
    private function undoDayPass(AddOnDayPass $pass, User $by, string $reason): DeskUndo
    {
        $locked = AddOnDayPass::whereKey($pass->id)->lockForUpdate()->firstOrFail();

        $undo = DeskUndo::create([
            'member_id' => $locked->member_id,
            'event_id' => $locked->event_id,
            'register_shift_id' => $locked->register_shift_id,
            'kind' => DeskUndoKind::DayPass,
            'amount' => $locked->amount_paid,
            'payment_method' => $locked->payment_method,
            'snapshot' => $locked->attributesToArray(),
            'reason' => $reason,
            'undone_by' => $by->id,
        ]);

        $locked->delete();

        return $undo;
    }

    /**
     * @return Collection<int, Attendance>
     */
    private function tonightsVisits(Member $member): Collection
    {
        return Attendance::query()
            ->with(['event', 'registerShift'])
            ->where('member_id', $member->id)
            ->whereIn('event_id', Event::currentQuery()->select('id'))
            ->whereNotNull('checked_in_at')
            ->orderBy('checked_in_at')
            ->get();
    }

    private function refundActivity(Attendance $visit, User $user): ?DeskUndoActivity
    {
        $refund = $visit->paymentCorrections()->standingDeskRefund()->latest('id')->first();

        if ($refund === null) {
            return null;
        }

        $amount = MembershipSetting::formatMoney(Cents::toFloat(Cents::of($refund->old_amount_paid)));

        return new DeskUndoActivity(
            key: DeskUndoKind::Refund->value.':'.$visit->id,
            kind: DeskUndoKind::Refund,
            visit: $visit,
            label: __('Undo the refund on :event', ['event' => $visit->event->label()]),
            detail: __('Puts them back in, paid :amount (:method). Collect the money again.', [
                'amount' => $amount,
                'method' => $this->methodLabel($refund->payment_method),
            ]),
            refusal: match (true) {
                (bool) $refund->registerShift?->closed_at => __('The register shift it was refunded from has closed, so it can\'t be undone here.'),
                $this->isPastWindow($refund->created_at, $user) => $this->pastWindowMessage(),
                ! $this->capacity->hasRoom($visit->event->event_date) => __('The venue is at capacity.'),
                default => null,
            },
            refund: $refund,
            at: $refund->created_at,
        );
    }

    private function departureActivity(Attendance $visit, User $user): ?DeskUndoActivity
    {
        // A refunded visit stays departed until the refund itself is undone.
        if ($visit->departed_at === null || $visit->isDeskRefunded()) {
            return null;
        }

        return new DeskUndoActivity(
            key: DeskUndoKind::Departure->value.':'.$visit->id,
            kind: DeskUndoKind::Departure,
            visit: $visit,
            label: __('Undo the departure from :event', ['event' => $visit->event->label()]),
            detail: __('Puts them back in the building. No money changes hands.'),
            refusal: match (true) {
                $this->isPastWindow($visit->departed_at, $user) => $this->pastWindowMessage(),
                ! $this->capacity->hasRoom($visit->event->event_date) => __('The venue is at capacity.'),
                default => null,
            },
            at: $visit->departed_at,
        );
    }

    private function checkInActivity(Attendance $visit, User $user): DeskUndoActivity
    {
        $paidCents = Cents::of($visit->amount_paid);
        $money = $paidCents > 0
            ? __('Hand back :amount (:method).', [
                'amount' => MembershipSetting::formatMoney(Cents::toFloat($paidCents)),
                'method' => $this->methodLabel($visit->payment_method),
            ])
            : __('No money changes hands.');

        return new DeskUndoActivity(
            key: DeskUndoKind::CheckIn->value.':'.$visit->id,
            kind: DeskUndoKind::CheckIn,
            visit: $visit,
            label: __('Undo the check-in to :event', ['event' => $visit->event->label()]),
            detail: __('Voids the visit so they can check in fresh.').' '.$money,
            refusal: match (true) {
                $visit->prepaid_ahead => __('This visit was paid ahead, so a Manager has to remove it.'),
                // A Prepay or Comp List row exists before they arrive; a
                // desk check-in creates the row as they're checked in.
                $visit->created_at !== null && $visit->created_at->lt($visit->checked_in_at->copy()->subMinute()) => __('They were on the Prepay or Comp List, so a Manager has to remove this visit.'),
                Cents::of($visit->voucher_coverage) > 0,
                $visit->vouchers()->exists() => __('This visit used voucher credit, so a Manager has to fix it.'),
                CompRequest::where('attendance_id', $visit->id)->exists() => __('This visit came from a comp request, so a Manager has to fix it.'),
                $visit->paymentCorrections()->whereNotNull('subscription_id')->exists() => __('This visit\'s entry was converted into a subscription, so a Manager has to fix it.'),
                $this->hasOwnBehaviorNote($visit) => __('This visit has a behavior note, so it can\'t be voided. Undo the refund or departure instead.'),
                $paidCents > 0 && (bool) $visit->registerShift?->closed_at => __('Its register shift has closed, so it can\'t be undone here.'),
                $this->isPastWindow($visit->checked_in_at, $user) => $this->pastWindowMessage(),
                default => null,
            },
            at: $visit->checked_in_at,
        );
    }

    /**
     * A standing behavior note on the visit other than a desk refund's own
     * note -- something staff wrote about the person, which voiding the
     * visit would take off their record.
     */
    private function hasOwnBehaviorNote(Attendance $visit): bool
    {
        $refundNotes = $visit->paymentCorrections()
            ->whereNull('subscription_id')
            ->whereNull('reverses_payment_correction_id')
            ->pluck('reason')
            ->map(fn (string $reason): string => __('Refunded at the desk: :reason', ['reason' => $reason]))
            ->all();

        return $visit->activeBehaviorNotes()->whereNotIn('note', $refundNotes)->exists();
    }

    /**
     * Deletes the visit (its add-on lines and discount cascade with it) and
     * moves every history that pointed at it to the undo. Its shift is open
     * (or nothing was paid), so the shift's expected takings drop by what's
     * handed back.
     */
    private function undoCheckIn(Attendance $visit, User $by, string $reason): DeskUndo
    {
        $visit->load(['addOns', 'discount']);

        $undo = DeskUndo::create([
            'member_id' => $visit->member_id,
            'event_id' => $visit->event_id,
            'register_shift_id' => $visit->register_shift_id,
            'kind' => DeskUndoKind::CheckIn,
            'amount' => $visit->amount_paid,
            'payment_method' => $visit->payment_method,
            'snapshot' => [
                ...$visit->attributesToArray(),
                'add_ons' => $visit->addOns->map(fn ($line): array => $line->attributesToArray())->all(),
                'discount' => $visit->discount?->attributesToArray(),
            ],
            'reason' => $reason,
            'undone_by' => $by->id,
        ]);

        foreach ([PaymentCorrection::class, AttendanceBehaviorNote::class, PaymentMethodCorrection::class] as $history) {
            $history::query()
                ->where('attendance_id', $visit->id)
                ->update(['attendance_id' => null, 'desk_undo_id' => $undo->id]);
        }

        $visit->delete();

        return $undo;
    }

    private function undoRefund(Attendance $visit, PaymentCorrection $refund, User $by, string $reason): DeskUndo
    {
        $refundCents = Cents::of($refund->old_amount_paid) - Cents::of($refund->new_amount_paid);
        $paidCents = Cents::of($visit->amount_paid);

        PaymentCorrection::create([
            'attendance_id' => $visit->id,
            'subscription_id' => null,
            'reverses_payment_correction_id' => $refund->id,
            'register_shift_id' => $refund->register_shift_id,
            'payment_method' => $refund->payment_method,
            'old_amount_paid' => Cents::toDecimal($paidCents),
            'new_amount_paid' => Cents::toDecimal($paidCents + $refundCents),
            'subscription_amount' => Cents::toDecimal(0),
            'net_amount' => Cents::toDecimal($refundCents),
            'reason' => __('Refund undone: :reason', ['reason' => $reason]),
            'corrected_by' => $by->id,
        ]);

        $visit->update([
            'amount_paid' => Cents::toDecimal($paidCents + $refundCents),
            'departed_at' => null,
        ]);

        $note = $visit->behaviorNotes()
            ->where('created_by', $refund->corrected_by)
            ->where('note', __('Refunded at the desk: :reason', ['reason' => $refund->reason]))
            ->whereDoesntHave('retraction')
            ->latest('id')
            ->first();

        if ($note) {
            app(BehaviorNoteRetractionService::class)->retractForDeskUndo($note, $by, __('Refund undone: :reason', ['reason' => $reason]));
        }

        return DeskUndo::create([
            'member_id' => $visit->member_id,
            'event_id' => $visit->event_id,
            'register_shift_id' => $refund->register_shift_id,
            'kind' => DeskUndoKind::Refund,
            'amount' => Cents::toDecimal($refundCents),
            'payment_method' => $refund->payment_method,
            'snapshot' => $refund->attributesToArray(),
            'reason' => $reason,
            'undone_by' => $by->id,
        ]);
    }

    private function undoDeparture(Attendance $visit, User $by, string $reason): DeskUndo
    {
        $departedAt = $visit->departed_at;

        $visit->update(['departed_at' => null]);

        return DeskUndo::create([
            'member_id' => $visit->member_id,
            'event_id' => $visit->event_id,
            'register_shift_id' => null,
            'kind' => DeskUndoKind::Departure,
            'amount' => Cents::toDecimal(0),
            'payment_method' => null,
            'snapshot' => ['attendance_id' => $visit->id, 'departed_at' => $departedAt?->toIso8601String()],
            'reason' => $reason,
            'undone_by' => $by->id,
        ]);
    }

    private function isPastWindow(?CarbonInterface $at, User $user): bool
    {
        return ! $this->reaches($user) && $this->isPastDoorWindow($at);
    }

    private function isPastDoorWindow(?CarbonInterface $at): bool
    {
        return $at === null || $at->copy()->addMinutes($this->windowMinutes())->isPast();
    }

    /**
     * Whether this login undoes like a Manager -- any member, any time
     * tonight: Manager+, a Door login set to "Allowed", or one set to "With a
     * Manager's PIN" (the PIN is asked for in undo(), via needsApproval()).
     */
    private function reaches(User $user): bool
    {
        return $user->hasManagerUndoReach() || $user->mayUndoWithApproval();
    }

    private function pastWindowMessage(): string
    {
        return __('It\'s more than :minutes minutes ago, so a Manager has to undo it.', ['minutes' => $this->windowMinutes()]);
    }

    private function methodLabel(?string $code): string
    {
        return PaymentMethod::where('code', $code)->value('label') ?? $code ?? __('no payment method');
    }

    /**
     * sendNow(), not ->sendToDatabase(): this app runs no queue worker (see
     * ShowrunnerCompRequests::notifyAdminsOfNewRequest()).
     *
     * @param  Collection<int, DeskUndo>  $undos
     */
    private function notifyOwners(Member $member, Collection $undos, User $by, string $reason, ?User $approver = null): void
    {
        $owners = User::query()->where('active', true)->where('role', Role::Owner)->get();

        if ($owners->isEmpty() || $undos->isEmpty()) {
            return;
        }

        $notification = Notification::make()
            ->title(__('Undone at the desk: :username', ['username' => $member->username]))
            ->body($approver
                ? __(':what, by :name, approved by :approver. Reason: :reason', [
                    'what' => $undos->map(fn (DeskUndo $undo): string => $undo->kind->getLabel())->implode(', '),
                    'name' => $by->name,
                    'approver' => $approver->name,
                    'reason' => $reason,
                ])
                : __(':what, by :name. Reason: :reason', [
                    'what' => $undos->map(fn (DeskUndo $undo): string => $undo->kind->getLabel())->implode(', '),
                    'name' => $by->name,
                    'reason' => $reason,
                ]))
            ->actions([
                Action::make('view')
                    ->label('View member')
                    ->url(MemberResource::getUrl('edit', ['record' => $member]))
                    ->markAsRead(),
            ]);

        LaravelNotification::sendNow($owners, $notification->toDatabase());
    }
}
