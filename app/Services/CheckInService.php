<?php

namespace App\Services;

use App\Exceptions\CheckInRefused;
use App\Models\AddOn;
use App\Models\Attendance;
use App\Models\AttendanceAddOn;
use App\Models\AttendanceDiscount;
use App\Models\CompReason;
use App\Models\DoorDiscount;
use App\Models\Event;
use App\Models\Member;
use App\Models\MembershipSetting;
use App\Models\PaymentMethod;
use App\Models\Plan;
use App\Models\RegisterShift;
use App\Models\Subscription;
use App\Models\User;
use App\Models\Voucher;
use App\Support\Cents;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

/**
 * Records one door check-in: any subscriptions bought with it, the priced
 * attendance row, its add-ons, and any voucher draw, all in one transaction
 * serialized by CapacityService::lockForAdmission().
 *
 * The caller has already decided the member may be admitted --
 * AdmissionPolicy, the prepay flag for a not-yet-active event, and any
 * existing attendance row are all checked before this, where a refusal is
 * an HTTP concern. What only the transaction can know is refused here
 * instead: CheckInRefused when the building or a capped add-on filled up
 * after the desk's screen loaded, or a QueryException (SQLSTATE 23000) when
 * another register wrote a conflicting row at the same moment. Either way
 * nothing is written.
 */
class CheckInService
{
    public function record(Member $member, Event $event, User $staff, CheckInRequest $request, ?RegisterShift $openShift): CheckInResult
    {
        // Ensures the settings row exists before lockForAdmission() needs it.
        MembershipSetting::current();
        $capacity = app(CapacityService::class);
        $paymentMethod = $request->paymentMethod;

        // Wrapped in a transaction so a race that slips past the caller's
        // existing-attendance check — two submissions landing close enough
        // that both saw no existing row — fails atomically on the database's
        // own unique constraint rather than leaving a half-written
        // subscription purchase with no attendance row behind.
        // A Manager's PIN is checked before the transaction, never inside it:
        // the rate limiter's wrong-try count lives in the cache, which is a
        // database table by default, and the refusal's rollback would erase
        // it -- so the lockout would never engage.
        $compReason = $request->compEntry && $request->compReasonId ? CompReason::find($request->compReasonId) : null;
        $compApprover = $request->compEntry && $staff->needsApprovalToCompWith($compReason)
            ? app(DeskApprovalService::class)->approve($request->compApproverId, $request->compApprovalPin, compEvent: $event, attemptedBy: $staff)
            : null;

        return DB::transaction(function () use ($member, $event, $staff, $request, $openShift, $paymentMethod, $capacity, $compReason, $compApprover): CheckInResult {
            // First statement in the transaction, before any
            // other read -- see lockForAdmission(). Every
            // capped thing sold here (building spots, add-ons
            // with max_per_night) is re-checked under it, since
            // another register may have taken the last one
            // after this page was loaded.
            $capacity->lockForAdmission();
            if (! $capacity->hasRoom($event->event_date)) {
                throw new CheckInRefused(
                    __('Building at capacity — check-in not saved.'),
                    __('The building filled up after this screen loaded. Nothing was recorded or charged.'),
                );
            }

            // Read fresh rather than trusting $event: an Admin may have
            // archived it after this screen loaded.
            if (Event::whereKey($event->id)->whereNotNull('archived_at')->exists()) {
                throw new CheckInRefused(
                    __('Event archived — check-in not saved.'),
                    __('This event was archived after this screen loaded. Nothing was recorded or charged.'),
                );
            }

            // Fresh for the same reason: an Admin may have moved the close
            // time. Only a live arrival is refused; a prepay for a later
            // event is not a check-in tonight, and a first visit is let
            // through (Event::isCheckInClosedFor()).
            if ($event->isCurrentlyActive() && $event->fresh()->isCheckInClosedFor($member)) {
                throw new CheckInRefused(
                    __('Check-in closed — check-in not saved.'),
                    __('Check-in for this event has closed. Nothing was recorded or charged.'),
                );
            }

            // A tiered event is priced only from the tier the desk picked, and
            // only one of this event's own: a missing or forged id refuses
            // the check-in rather than falling back to the entry fee.
            $band = null;
            if ($event->hasPriceBands()) {
                $band = filled($request->priceBandId) ? $event->priceBands()->whereKey($request->priceBandId)->first() : null;
                if ($band === null) {
                    throw new CheckInRefused(
                        __('Pick a price tier — check-in not saved.'),
                        __("This event has more than one price. Ask which one they're paying, pick it, and check in again. Nothing was recorded or charged."),
                    );
                }

                // A tier unlocked by other events (e.g. a training night) is
                // only for members who arrived at one of them.
                if (! $band->isAvailableTo($member)) {
                    throw new CheckInRefused(
                        __('Price tier not available — check-in not saved.'),
                        __(':requirement. Pick another tier. Nothing was recorded or charged.', ['requirement' => $band->requirementLabel()]),
                    );
                }
            }

            $month = $event->event_date->clone()->startOfMonth();
            // All money in cents -- see App\Support\Cents.
            $subscriptionTotal = 0;
            $boughtSubscriptions = collect();

            // Filtered to currently-purchasable add-ons (Pool
            // excluded while pool_enabled is off) -- looping
            // only over what remains is itself the defense-in-
            // depth against a forged subscription_addon_{id}_
            // duration field for a now-disabled add-on, same as
            // the day-pass/subscription actions on the Check-In
            // page re-checking the same fresh query. Pricing itself
            // (below, via PricingService::price()) is
            // unaffected by this filter -- an event that
            // already has a pool fee still charges for it,
            // and an existing subscription still covers it,
            // regardless of whether new ones can be bought.
            $targets = collect([AddOn::entry()])
                ->merge(AddOn::subscribable()->get()
                    ->filter(fn (AddOn $addOn) => $addOn->isCurrentlyPurchasable()));

            foreach ($targets as $addOn) {
                if (! isset($request->subscriptionMonths[$addOn->id]) || ! $member->isSubscriptionEligible()) {
                    continue;
                }

                $months = $request->subscriptionMonths[$addOn->id];

                if ($months <= 1) {
                    // Unchanged from before bundles existed: a single-month
                    // purchase never shifts to a different month — if
                    // this exact month is already covered, it's just skipped.
                    // (Deliberately NOT routed through
                    // SubscriptionBundleService::purchase() even though it
                    // now handles months=1 correctly price-wise: purchase()
                    // always calls resolveStart(), which SHIFTS forward to
                    // the next free month on a conflict rather than skipping
                    // -- fine for an explicit multi-month bundle purchase,
                    // wrong here, where a stale/forged '1' selection for an
                    // already-covered month must silently no-op, not buy a
                    // different month than what was on screen.)
                    if ($member->hasActiveSubscriptionFor($addOn, $month)) {
                        continue;
                    }
                    // Priced as of today, not the event's date -- matches
                    // SubscriptionBundleService::purchase()'s own "always
                    // priced as of today" rule, since this is a payment
                    // happening now regardless of which (possibly future,
                    // door-prepay) event is selected.
                    $plan = Plan::currentFor($addOn, now());
                    if (! $plan) {
                        continue;
                    }
                    $boughtSubscriptions->push(Subscription::create([
                        'member_id' => $member->id,
                        'add_on_id' => $addOn->id,
                        'covered_month' => $month->toDateString(),
                        'amount_paid' => $plan->price,
                        'paid_on' => now(),
                        'recorded_by' => $staff->id,
                        'payment_method' => $paymentMethod,
                        'register_shift_id' => $openShift?->id,
                    ]));
                    $subscriptionTotal += Cents::of($plan->price);

                    continue;
                }

                $bundleRows = app(SubscriptionBundleService::class)->purchase(
                    $member,
                    $addOn,
                    $months,
                    $month,
                    $staff,
                    $paymentMethod,
                    $openShift,
                );
                $boughtSubscriptions = $boughtSubscriptions->merge($bundleRows);
                $subscriptionTotal += $bundleRows->sum(fn (Subscription $row) => Cents::of($row->amount_paid));
            }

            $breakdown = app(PricingService::class)->price($member, $event, $band);

            // Re-fetched server-side, never trusted from the
            // submitted names/prices — same defense-in-depth as
            // everywhere else in this closure. A flat add-on
            // never goes through PricingService: it's a plain
            // addition to amount_paid, not comped or voucher-
            // covered. Also re-checked against add_ons_enabled
            // and this event's own add_on_event bindings -- a
            // forged selection from a session where the field
            // was hidden, or for an add-on this event doesn't
            // even offer, must be silently ignored, not honored.
            $selectedAddOns = MembershipSetting::current()->add_ons_enabled
                ? AddOn::offeredAt($event)->whereIn('id', $request->addOnIds)->get()
                : collect();
            $addOnTotal = $selectedAddOns->sum(fn (AddOn $addOn) => Cents::of($addOn->price));

            // The picker's disableOptionWhen() only knows the
            // sales committed when it last rendered. The whole
            // check-in is refused rather than quietly dropping
            // the add-on, so the desk never charges for less
            // than the member was told they're getting.
            $soldOut = $selectedAddOns->first(fn (AddOn $addOn): bool => ! $addOn->hasRoomOn($event->event_date));
            if ($soldOut) {
                throw new CheckInRefused(
                    __(':add_on sold out for tonight — check-in not saved.', ['add_on' => $soldOut->name]),
                    __('Another register sold the last one after this screen loaded. Nothing was recorded or charged. Remove it and check in again.'),
                );
            }

            // The gate needs the reason itself: Door may comp only with a
            // door-allowed one, so a forged id for any other is ignored.
            // A login that may use this reason only with a Manager's PIN gets
            // the whole check-in refused on a wrong or missing PIN, rather
            // than silently charged in full for a comp the patron was told
            // they'd get.
            $compReasonId = null;
            $compApprovedBy = null;
            if ($request->compEntry && Gate::forUser($staff)->allows('grant-event-comp', [$compReason, $compApprover, $event])) {
                $breakdown = app(PricingService::class)->applyEventComp($breakdown);
                $compReasonId = $compReason?->id;
                $compApprovedBy = $compApprover?->id;
            }

            // A door discount (e.g. a food donation), re-read here: a forged
            // or since-deactivated id, or a role that may not apply one, is
            // ignored. Off entry still owed only, before vouchers.
            $doorDiscount = $request->doorDiscountId && Gate::forUser($staff)->allows('apply-door-discount')
                ? DoorDiscount::active()->find($request->doorDiscountId)
                : null;
            $discountApplied = $doorDiscount
                ? app(PricingService::class)->entryDiscountCents($breakdown, Cents::of($doorDiscount->amount))
                : 0;
            if ($discountApplied > 0) {
                $breakdown = app(PricingService::class)->applyDiscount($breakdown, $discountApplied);
            }

            // Voucher credit: one balance (the attendee's own, or another
            // member's), or the attendee's own first and then another
            // member's. PricingService::planVoucherDraws() splits it,
            // entry/pool first and the rest toward the subscriptions bought
            // above, which is spent once the attendance row exists so its
            // ledger rows can link to it.
            $voucherDraws = [];
            if ($request->applyVoucher && MembershipSetting::current()->vouchers_enabled) {
                $otherPayerId = ! empty($request->voucherPayerId) && (int) $request->voucherPayerId !== $member->id
                    ? (int) $request->voucherPayerId
                    : null;

                // [payer id, cents asked for, ledger reason]
                $sources = $otherPayerId === null
                    ? [[$member->id, $request->voucherAmountCents, $request->voucherReason]]
                    : array_values(array_filter([
                        $request->ownVoucherAmountCents > 0 ? [$member->id, $request->ownVoucherAmountCents, ''] : null,
                        [$otherPayerId, $request->voucherAmountCents, $request->voucherReason],
                    ]));

                // Locked for the rest of this transaction, in id order: two
                // check-ins drawing from the same balance at once must not
                // both read the pre-spend balance before either commits, or
                // the ledger can go negative with no error raised
                // (voucherBalance() is a live SUM with no DB constraint
                // against it going negative).
                $payers = Member::whereIn('id', array_column($sources, 0))->orderBy('id')->lockForUpdate()->get()->keyBy('id');
                $sources = array_values(array_filter($sources, fn (array $source): bool => $payers->has($source[0])));

                $plan = app(PricingService::class)->planVoucherDraws(
                    $breakdown->amountPaidCents,
                    $subscriptionTotal,
                    array_map(fn (array $source): array => ['requested' => $source[1], 'balance' => Cents::of($payers[$source[0]]->voucherBalance())], $sources),
                );

                foreach ($sources as $i => [$payerId, , $reason]) {
                    $voucherDraws[] = ['payer' => $payers[$payerId], 'reason' => $reason, ...$plan[$i]];
                }
            }

            $voucherApplied = array_sum(array_column($voucherDraws, 'entry'));
            if ($voucherApplied > 0) {
                $breakdown = app(PricingService::class)->applyVoucher($breakdown, $voucherApplied, $voucherApplied);
            }

            $subscriptionVoucher = array_sum(array_column($voucherDraws, 'subscription'));
            $subscriptionTotal -= $subscriptionVoucher;

            // Voucher credit covered the whole visit, so nothing changed
            // hands: recorded as Voucher whatever the desk picked, or a
            // stray Cash pick reads as cash taken. A partial draw keeps the
            // desk's method, which is how the rest was paid.
            if ($voucherApplied + $subscriptionVoucher > 0 && ($breakdown->amountPaidCents + $addOnTotal + $subscriptionTotal) <= 0) {
                $paymentMethod = PaymentMethod::VOUCHER;
            } elseif (($breakdown->amountPaidCents + $addOnTotal + $subscriptionTotal) <= 0 && $paymentMethod !== PaymentMethod::KIOSK) {
                // A $0 visit took no payment: the desk doesn't ask for a
                // method, and a stale or forged one mustn't read as cash
                // taken or spend a one-time method. The kiosk's own code
                // stays, since it records where the visit came from.
                $paymentMethod = null;
            }

            // Folded onto the attendance row rather than tracked
            // separately, same as add-ons above -- one flat fee
            // for the whole transaction (entry plus whatever
            // subscription was bundled in via the same payment_
            // method), zero when nothing is actually changing
            // hands (e.g. a fully comped/vouchered entry with no
            // bundled subscription).
            $transactionFee = ($breakdown->amountPaidCents + $addOnTotal + $subscriptionTotal) > 0
                ? Cents::of(PaymentMethod::feeFor($paymentMethod))
                : 0;

            $attendance = Attendance::create([
                'member_id' => $member->id,
                'event_id' => $event->id,
                'checked_in_by' => $staff->id,
                // Re-derived from the event, not trusted from the
                // submission -- a forged checked_in_at for a
                // future prepay-only event is silently ignored
                // server-side, the same defense-in-depth as the
                // payment_method re-check on the Check-In page.
                'checked_in_at' => $event->isCurrentlyActive() ? ($request->checkedInAt ?? now()) : null,
                'payment_method' => $paymentMethod,
                'register_shift_id' => $openShift?->id,
                // Paid ahead of the event's night: its cash comes out of
                // this box at close and is held for the event instead (see
                // RegisterShiftService::heldPrepayCashCents()). A past
                // event still flagged for door prepay isn't "ahead" -- that
                // money stays in the box, as it always did. With
                // hold_desk_prepay_cash off it stays in the box too.
                'prepaid_ahead' => MembershipSetting::current()->hold_desk_prepay_cash
                    && ! $event->isCurrentlyActive() && $event->event_date->isAfter(today()),
                'on_behalf_note' => $request->onBehalfNote,
                'notes' => $request->notes,
                'comp_reason_id' => $compReasonId,
                'comp_approved_by' => $compApprovedBy,
                ...$breakdown->toAttendanceAttributes(),
                // Overrides the breakdown's own amount_paid so
                // add-ons and the transaction fee land in the
                // same column the register reconciliation
                // already sums (RegisterShiftService::
                // cashReceived()/revenueBreakdown()) — no
                // changes needed there.
                'amount_paid' => Cents::toDecimal($breakdown->amountPaidCents + $addOnTotal + $transactionFee),
            ]);

            if ($discountApplied > 0) {
                AttendanceDiscount::create([
                    'attendance_id' => $attendance->id,
                    'door_discount_id' => $doorDiscount->id,
                    'name' => $doorDiscount->name,
                    'amount' => Cents::toDecimal($discountApplied),
                ]);
            }

            foreach ($selectedAddOns as $addOn) {
                AttendanceAddOn::create([
                    'attendance_id' => $attendance->id,
                    'add_on_id' => $addOn->id,
                    'name' => $addOn->name,
                    'price' => $addOn->price,
                    'is_overnight' => $addOn->is_overnight,
                ]);
            }

            // One row per subscribable add-on priced for this
            // event (Pool, at launch) -- coverage already
            // resolved by PricingService::build() above.
            foreach ($breakdown->addOnAttendanceRows() as $row) {
                AttendanceAddOn::create(['attendance_id' => $attendance->id, ...$row]);
            }

            if (in_array($paymentMethod, PaymentMethod::oneTimeCodes()->all(), true) && ! $member->isOneTimeMethodExempt()) {
                $member->recordOneTimeMethodUsage(PaymentMethod::where('code', $paymentMethod)->value('label'));
            }

            foreach ($voucherDraws as $draw) {
                if ($draw['entry'] > 0) {
                    Voucher::create([
                        'member_id' => $draw['payer']->id,
                        'amount' => Cents::toDecimal(-$draw['entry']),
                        'reason' => Voucher::redemptionReason($draw['reason']),
                        'attendance_id' => $attendance->id,
                        'recorded_by' => $staff->id,
                    ]);
                }

                if ($draw['subscription'] > 0) {
                    app(SubscriptionBundleService::class)->applyVoucher(
                        $boughtSubscriptions,
                        $draw['payer'],
                        $draw['subscription'],
                        $draw['reason'],
                        $staff,
                        $attendance,
                    );
                }
            }

            return new CheckInResult($attendance, $breakdown, $subscriptionTotal, $voucherApplied + $subscriptionVoucher, $addOnTotal);
        });
    }
}
