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
use App\Models\DeskUndo;
use App\Models\Event;
use App\Models\Member;
use App\Models\MembershipSetting;
use App\Models\PaymentCorrection;
use App\Models\PaymentMethod;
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
 * its coverage. Each undo also leaves a desk_undos row (what, how much, a
 * full snapshot, who and why), and the Owners are notified.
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

    public function __construct(private CapacityService $capacity) {}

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
            ! $user->role->atLeast(Role::Manager) && $this->lastMemberFor($user)?->id !== $member->id => __('You can only undo for the last member you served. A Manager can undo for anyone.'),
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
            ]))
            ->merge($this->subscriptionActivities($member, $user))
            ->merge($this->dayPassActivities($member, $user))
            ->values();
    }

    /**
     * Undoes the chosen activities (by DeskUndoActivity::$key) in one go.
     *
     * @param  list<string>  $keys
     * @return Collection<int, DeskUndo>
     */
    public function undo(Member $member, array $keys, User $by, string $reason): Collection
    {
        abort_if(blank($reason), 422, __('A reason is required to undo a desk activity.'));
        abort_if($keys === [], 422, __('Pick at least one thing to undo.'));

        $refusal = $this->memberRefusal($member, $by);
        abort_if($refusal !== null, 403, $refusal ?? '');

        // Read before the transaction: lockForAdmission() has to be its
        // first read (see CapacityService).
        MembershipSetting::current();

        $undos = DB::transaction(function () use ($member, $keys, $by, $reason): Collection {
            $this->capacity->lockForAdmission();

            $undos = collect();

            foreach (array_unique($keys) as $key) {
                // Re-read every time: an earlier undo in this same batch may
                // have changed the visit (and occupancy) this one depends on.
                $activity = $this->activitiesFor($member, $by)->firstWhere('key', $key);

                abort_if($activity === null, 422, __('That can no longer be undone. Reload and try again.'));
                abort_if($activity->refusal !== null, 422, $activity->refusal ?? '');

                $undos->push(match ($activity->kind) {
                    DeskUndoKind::Refund => $this->undoRefund($this->lockVisit($activity), $activity->refund, $by, $reason),
                    DeskUndoKind::Departure => $this->undoDeparture($this->lockVisit($activity), $by, $reason),
                    DeskUndoKind::Subscription => $this->undoSubscriptionSale($member, $activity->subscriptions, $by, $reason),
                    DeskUndoKind::DayPass => $this->undoDayPass($activity->dayPass, $by, $reason),
                    default => abort(422, __('That can\'t be undone here yet.')),
                });
            }

            return $undos;
        });

        $this->notifyOwners($member, $undos, $by, $reason);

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
            ->with('event')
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
            ->first();

        return new DeskUndoActivity(
            key: DeskUndoKind::Subscription->value.':'.$first->id,
            kind: DeskUndoKind::Subscription,
            label: __('Undo the :addon subscription sold for :months', ['addon' => $first->addOn->name, 'months' => $months]),
            detail: __('Hand back :amount (:method). Those months are no longer paid for.', [
                'amount' => MembershipSetting::formatMoney(Cents::toFloat($cents)),
                'method' => $this->methodLabel($first->payment_method),
            ]),
            refusal: match (true) {
                $rows->contains(fn (Subscription $row): bool => Cents::of($row->voucher_coverage) > 0)
                    || Voucher::whereIn('subscription_id', $ids)->exists() => __('This subscription used voucher credit, so a Manager has to fix it.'),
                PaymentCorrection::whereIn('subscription_id', $ids)->exists() => __('This subscription came from converting a paid entry, so a Manager has to fix it.'),
                $rows->contains(fn (Subscription $row): bool => (bool) $row->registerShift?->closed_at) => __('The register shift it was sold on has closed, so it can\'t be undone here.'),
                $usedBy !== null => __('The visit to :event used this subscription, so it can\'t be undone on its own.', ['event' => $usedBy->event->label()]),
                $this->isPastWindow($first->created_at, $user) => $this->pastWindowMessage(),
                default => null,
            },
            subscriptions: $rows,
        );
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
            ->map(fn (AddOnDayPass $pass): DeskUndoActivity => new DeskUndoActivity(
                key: DeskUndoKind::DayPass->value.':'.$pass->id,
                kind: DeskUndoKind::DayPass,
                label: __('Undo the :addon day pass for :event', ['addon' => $pass->addOn->name, 'event' => $pass->event->label()]),
                detail: __('Hand back :amount (:method).', [
                    'amount' => MembershipSetting::formatMoney(Cents::toFloat(Cents::of($pass->amount_paid))),
                    'method' => $this->methodLabel($pass->payment_method),
                ]),
                refusal: match (true) {
                    (bool) $pass->registerShift?->closed_at => __('The register shift it was sold on has closed, so it can\'t be undone here.'),
                    $this->dayPassIsUsed($pass) => __('The visit to :event used this day pass, so it can\'t be undone on its own.', ['event' => $pass->event->label()]),
                    $this->isPastWindow($pass->created_at, $user) => $this->pastWindowMessage(),
                    default => null,
                },
                dayPass: $pass,
            ));
    }

    private function dayPassIsUsed(AddOnDayPass $pass): bool
    {
        return Attendance::query()
            ->where('member_id', $pass->member_id)
            ->where('event_id', $pass->event_id)
            ->whereHas('addOns', fn ($line) => $line
                ->where('add_on_id', $pass->add_on_id)
                ->where('covered_by', AddOnCoverageSource::DayPass))
            ->exists();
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
        );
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
        return ! $user->role->atLeast(Role::Manager)
            && ($at === null || $at->copy()->addMinutes($this->windowMinutes())->isPast());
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
    private function notifyOwners(Member $member, Collection $undos, User $by, string $reason): void
    {
        $owners = User::query()->where('active', true)->where('role', Role::Owner)->get();

        if ($owners->isEmpty() || $undos->isEmpty()) {
            return;
        }

        $notification = Notification::make()
            ->title(__('Undone at the desk: :username', ['username' => $member->username]))
            ->body(__(':what, by :name. Reason: :reason', [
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
