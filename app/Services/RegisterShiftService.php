<?php

namespace App\Services;

use App\Models\AddOnDayPass;
use App\Models\Attendance;
use App\Models\AuctionPayment;
use App\Models\CashExchange;
use App\Models\Event;
use App\Models\InstructorPayout;
use App\Models\MiscellaneousPayment;
use App\Models\PaymentMethod;
use App\Models\PrivateRental;
use App\Models\PrivateRentalPayment;
use App\Models\Register;
use App\Models\RegisterDrop;
use App\Models\RegisterShift;
use App\Models\Subscription;
use App\Models\User;
use App\Models\VisitRemoval;
use App\Support\Cents;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Cash drawer accountability for a register — opening/closing a shift and
 * reconciling what the box should hold. Expected cash is always derived from
 * the shift's own opening count plus every cash-flagged (PaymentMethod::
 * cashCodes()) row attributed to it (attendance, subscriptions,
 * miscellaneous_payments, private_rental_payments (refunds are negative rows),
 * and add_on_day_passes -- misc payments and day passes for cash
 * taken outside the normal event/subscription flow, e.g. a vendor payment,
 * donation, or a one-time add-on day pass) minus the append-only
 * register_drops, instructor_payouts and cash_exchanges ledgers, the same "derived, never
 * stored" shape as CapacityService::occupancy(). Cash for a visit paid ahead
 * of its event's night (attendance.prepaid_ahead) is received here but comes
 * back out at close -- it's held for that event, not kept in the box -- see
 * heldPrepayCashCents(). One open shift per register
 * at a time is enforced here, not by a DB constraint — two concurrent
 * "open"/"close"/"drop" submissions for the same register or shift are
 * serialized with lockForUpdate() rather than trusting a check-then-act read,
 * the same mutex-row pattern used for the voucher balance in
 * CheckIn::checkInAction().
 */
class RegisterShiftService
{
    public function currentOpenShift(Register $register): ?RegisterShift
    {
        return RegisterShift::where('register_id', $register->id)->whereNull('closed_at')->first();
    }

    public function openShift(Register $register, User $user, float $openingCount, ?string $notes = null): RegisterShift
    {
        return DB::transaction(function () use ($register, $user, $openingCount, $notes) {
            // There's no shift row to lock yet when none is open — lock the
            // register itself as the mutex, so two concurrent "open shift"
            // submissions for the same register serialize instead of both
            // passing the check and creating two live shifts.
            Register::where('id', $register->id)->lockForUpdate()->first();

            abort_if($this->currentOpenShift($register), 409, 'This register already has an open shift.');

            return RegisterShift::create([
                'register_id' => $register->id,
                'opened_by' => $user->id,
                'opening_count' => Cents::toDecimal(Cents::of($openingCount)),
                'notes' => $notes,
            ]);
        });
    }

    public function recordDrop(RegisterShift $shift, User $user, float $amount, ?string $reason = null): RegisterDrop
    {
        return DB::transaction(function () use ($shift, $user, $amount, $reason) {
            $locked = $this->lockShift($shift);

            return RegisterDrop::create([
                'register_shift_id' => $locked->id,
                'amount' => Cents::toDecimal(Cents::of($amount)),
                'reason' => $reason,
                'recorded_by' => $user->id,
            ]);
        });
    }

    public function recordMiscPayment(RegisterShift $shift, User $user, float $amount, string $paymentMethod, string $notation): MiscellaneousPayment
    {
        return DB::transaction(function () use ($shift, $user, $amount, $paymentMethod, $notation) {
            $locked = $this->lockShift($shift);

            return MiscellaneousPayment::create([
                'register_shift_id' => $locked->id,
                'payment_method' => $paymentMethod,
                'amount' => Cents::toDecimal(Cents::of($amount)),
                'notation' => $notation,
                'recorded_by' => $user->id,
            ]);
        });
    }

    /**
     * Cash handed to an event's instructor out of this box. The desk allows
     * one payment while one stands (net paid isn't zero -- a fully reversed
     * payout can be paid again); $correction (Manager+, enforced by the
     * caller) adds a further signed row instead, e.g. money the instructor
     * handed back. The event row is locked too, so two terminals paying the
     * same instructor at once can't both get through the check.
     */
    public function recordInstructorPayout(RegisterShift $shift, Event $event, User $user, float $amount, ?string $notes = null, bool $correction = false): InstructorPayout
    {
        return DB::transaction(function () use ($shift, $event, $user, $amount, $notes, $correction) {
            $locked = $this->lockShift($shift);
            Event::where('id', $event->id)->lockForUpdate()->first();

            abort_if(! $correction && app(InstructorPayoutService::class)->netPaidCents($event) !== 0, 409, 'This instructor has already been paid.');

            return InstructorPayout::create([
                'event_id' => $event->id,
                'register_shift_id' => $locked->id,
                'amount' => Cents::toDecimal(Cents::of($amount)),
                'calculated_amount' => Cents::toDecimal(app(InstructorPayoutService::class)->calculate($event)->totalCents),
                'notes' => $notes,
                'recorded_by' => $user->id,
            ]);
        });
    }

    /**
     * Cash handed out of this box to someone who paid the same amount
     * electronically (e.g. Venmo for change). The method's transaction fee
     * is snapshotted and paid on top, so the club isn't out the fee. Not
     * revenue. $correction (Manager+, enforced by the caller) allows a
     * negative row with no fee, e.g. a swap recorded by mistake;
     * $reverseFee also takes back the fee of that method's latest swap on
     * this shift (reversibleCashExchangeFeeCents()), for a duplicate.
     */
    public function recordCashExchange(RegisterShift $shift, User $user, float $amount, string $paymentMethod, ?string $notes = null, bool $correction = false, bool $reverseFee = false): CashExchange
    {
        abort_if(PaymentMethod::cashCodes()->contains($paymentMethod), 422, 'Cash can\'t be swapped for cash.');
        abort_unless(PaymentMethod::where('code', $paymentMethod)->exists(), 422);
        abort_if(! $correction && Cents::of($amount) <= 0, 422);
        abort_if($reverseFee && ! $correction, 422);

        return DB::transaction(function () use ($shift, $user, $amount, $paymentMethod, $notes, $correction, $reverseFee) {
            $locked = $this->lockShift($shift);

            $feeCents = match (true) {
                $reverseFee => -$this->reversibleCashExchangeFeeCents($locked, $paymentMethod),
                $correction => 0,
                default => Cents::of(PaymentMethod::feeFor($paymentMethod)),
            };

            return CashExchange::create([
                'register_shift_id' => $locked->id,
                'payment_method' => $paymentMethod,
                'amount' => Cents::toDecimal(Cents::of($amount)),
                'fee' => Cents::toDecimal($feeCents),
                'notes' => $notes,
                'recorded_by' => $user->id,
            ]);
        });
    }

    /**
     * The fee a correction can take back for $paymentMethod: the one
     * snapshotted on that method's latest swap on this shift, capped at the
     * fees still standing so the fee received never goes below zero.
     */
    public function reversibleCashExchangeFeeCents(RegisterShift $shift, string $paymentMethod): int
    {
        $exchanges = CashExchange::where('register_shift_id', $shift->id)
            ->where('payment_method', $paymentMethod)
            ->orderBy('id')
            ->get(['amount', 'fee']);

        $latest = $exchanges->last(fn (CashExchange $exchange): bool => Cents::of($exchange->amount) > 0);
        $standing = $exchanges->sum(fn (CashExchange $exchange): int => Cents::of($exchange->fee));

        return max(0, min($latest ? Cents::of($latest->fee) : 0, $standing));
    }

    public function totalCashExchangedCents(RegisterShift $shift): int
    {
        return Cents::of(CashExchange::where('register_shift_id', $shift->id)->sum('amount'));
    }

    /**
     * What came in electronically for this shift's cash exchanges, per
     * method: the cash handed out plus the fees paid on top. Kept apart
     * from electronicByMethodCents(), which is takings.
     *
     * @return array<string, int> method label => cents, in sort order
     */
    public function cashExchangesByMethodCents(RegisterShift $shift): array
    {
        $totals = [];

        foreach (CashExchange::where('register_shift_id', $shift->id)->get(['payment_method', 'amount', 'fee']) as $exchange) {
            $totals[$exchange->payment_method] = ($totals[$exchange->payment_method] ?? 0) + Cents::of($exchange->amount) + Cents::of($exchange->fee);
        }

        if ($totals === []) {
            return [];
        }

        return PaymentMethod::whereIn('code', array_keys($totals))
            ->orderBy('sort_order')
            ->orderBy('label')
            ->get(['code', 'label'])
            ->mapWithKeys(fn (PaymentMethod $method) => [$method->label => $totals[$method->code]])
            ->filter(fn (int $cents) => $cents !== 0)
            ->all();
    }

    public function totalInstructorPayoutsCents(RegisterShift $shift): int
    {
        return Cents::of(InstructorPayout::where('register_shift_id', $shift->id)->sum('amount'));
    }

    public function cashReceived(RegisterShift $shift): float
    {
        return Cents::toFloat($this->cashReceivedCents($shift));
    }

    /**
     * Every sum here is taken in cents -- see App\Support\Cents. A drawer
     * that balances to the cent must come out at exactly zero variance,
     * which float sums of these four tables didn't reliably do.
     */
    public function cashReceivedCents(RegisterShift $shift): int
    {
        $cashCodes = PaymentMethod::cashCodes();

        $attendanceCash = Attendance::where('register_shift_id', $shift->id)
            ->whereIn('payment_method', $cashCodes)
            ->sum('amount_paid');

        $subscriptionCash = Subscription::where('register_shift_id', $shift->id)
            ->whereIn('payment_method', $cashCodes)
            ->sum('amount_paid');

        $miscCash = MiscellaneousPayment::where('register_shift_id', $shift->id)
            ->whereIn('payment_method', $cashCodes)
            ->sum('amount');

        $addOnDayPassCash = AddOnDayPass::where('register_shift_id', $shift->id)
            ->whereIn('payment_method', $cashCodes)
            ->sum('amount_paid');

        return Cents::of($attendanceCash) + Cents::of($subscriptionCash) + Cents::of($miscCash) + Cents::of($addOnDayPassCash)
            + $this->rentalPaymentCents($shift, $cashCodes->all())
            + $this->auctionCents($shift, $cashCodes->all())
            + $this->removedAfterCloseCents($shift, $cashCodes->all());
    }

    /**
     * Paid visits an Owner removed after this shift had already closed. Their
     * attendance rows are gone, so the SUMs above no longer see them; adding
     * them back keeps a closed shift's expected cash and variance exactly as
     * they were at close. A removal while the shift is open isn't added back:
     * that money really was handed back from this drawer. See
     * VisitRemovalService.
     *
     * @param  string[]|null  $paymentMethods  null for every method
     * @param  bool|null  $prepaidAhead  null for both prepays and same-night visits
     * @param  bool|null  $atRentals  true for visits to a private rental only, false for every other visit, null for both
     */
    private function removedAfterCloseCents(RegisterShift $shift, ?array $paymentMethods = null, ?bool $prepaidAhead = null, ?bool $atRentals = null): int
    {
        return Cents::of(VisitRemoval::where('register_shift_id', $shift->id)
            ->where('after_shift_closed', true)
            ->when($paymentMethods !== null, fn ($query) => $query->whereIn('payment_method', $paymentMethods))
            ->when($prepaidAhead !== null, fn ($query) => $query->where('prepaid_ahead', $prepaidAhead))
            ->when($atRentals !== null, fn ($query) => $this->scopeToRentals($query, $atRentals))
            ->sum('amount_paid'));
    }

    /**
     * Visits to a private rental's event ($atRentals true) or to any other
     * event (false). What an attendee pays at a rental is its extra-person
     * charge, so it's Rental revenue, not Event.
     *
     * @param  Builder<Attendance>|Builder<VisitRemoval>  $query
     * @return Builder<Attendance>|Builder<VisitRemoval>
     */
    private function scopeToRentals(Builder $query, bool $atRentals): Builder
    {
        $rentalEvents = PrivateRental::query()->select('event_id');

        return $atRentals ? $query->whereIn('event_id', $rentalEvents) : $query->whereNotIn('event_id', $rentalEvents);
    }

    /**
     * Cash taken on this shift for visits paid ahead of their event's night.
     * It's counted in cashReceivedCents() -- it did come in here -- and taken
     * straight back off the expected close: at close it goes into that
     * event's prepay envelope, not back into the box, so the box balances
     * without it. Includes prepays an Owner removed after close, for the
     * same reason removedAfterCloseCents() does.
     */
    public function heldPrepayCashCents(RegisterShift $shift): int
    {
        $cashCodes = PaymentMethod::cashCodes()->all();

        return Cents::of(Attendance::where('register_shift_id', $shift->id)
            ->where('prepaid_ahead', true)
            ->whereIn('payment_method', $cashCodes)
            ->sum('amount_paid'))
            + $this->removedAfterCloseCents($shift, $cashCodes, prepaidAhead: true);
    }

    /**
     * heldPrepayCashCents(), per event -- one envelope each.
     *
     * @return array<int, int> event id => cents, earliest event first
     */
    public function heldPrepayCashByEventCents(RegisterShift $shift): array
    {
        $cashCodes = PaymentMethod::cashCodes()->all();
        $totals = [];

        $rows = Attendance::where('register_shift_id', $shift->id)
            ->where('prepaid_ahead', true)
            ->whereIn('payment_method', $cashCodes)
            ->get(['event_id', 'amount_paid'])
            ->concat(VisitRemoval::where('register_shift_id', $shift->id)
                ->where('after_shift_closed', true)
                ->where('prepaid_ahead', true)
                ->whereIn('payment_method', $cashCodes)
                ->get(['event_id', 'amount_paid']));

        foreach ($rows as $row) {
            $totals[$row->event_id] = ($totals[$row->event_id] ?? 0) + Cents::of($row->amount_paid);
        }

        $order = Event::whereIn('id', array_keys($totals))->orderBy('event_date')->orderBy('id')->pluck('id');

        return $order->mapWithKeys(fn (int $id) => [$id => $totals[$id]])
            ->filter(fn (int $cents) => $cents !== 0)
            ->all();
    }

    /**
     * Revenue split by category for this shift, across every payment method
     * (not just cash — this is a desk-facing "what came in tonight" picture,
     * not the box-reconciliation figure cashReceived() computes). Prepays for
     * a later event are their own bucket, kept out of "event".
     *
     * @return array{event: float, prepay: float, subscription: float, rental: float, auction: float, other: float}
     */
    public function revenueBreakdown(RegisterShift $shift): array
    {
        $other = Cents::of(MiscellaneousPayment::where('register_shift_id', $shift->id)->sum('amount'))
            + Cents::of(AddOnDayPass::where('register_shift_id', $shift->id)->sum('amount_paid'));

        return [
            'event' => Cents::toFloat($this->attendanceCents($shift, prepaidAhead: false)),
            'prepay' => Cents::toFloat($this->attendanceCents($shift, prepaidAhead: true)),
            'subscription' => Cents::toFloat(Cents::of(Subscription::where('register_shift_id', $shift->id)->sum('amount_paid'))),
            'rental' => Cents::toFloat($this->rentalCents($shift)),
            'auction' => Cents::toFloat($this->auctionCents($shift)),
            'other' => Cents::toFloat($other),
        ];
    }

    /**
     * Private rental payments on this shift, less refunds given from it,
     * plus what attendees paid at the door of a rental (its extra-person
     * charge) and any of those visits removed after close.
     *
     * @param  string[]|null  $paymentMethods  null for every method
     */
    private function rentalCents(RegisterShift $shift, ?array $paymentMethods = null): int
    {
        return $this->rentalPaymentCents($shift, $paymentMethods)
            + Cents::of($this->scopeToRentals(Attendance::where('register_shift_id', $shift->id), true)
                ->when($paymentMethods !== null, fn ($query) => $query->whereIn('payment_method', $paymentMethods))
                ->sum('amount_paid'))
            + $this->removedAfterCloseCents($shift, $paymentMethods, atRentals: true);
    }

    /**
     * Auction checkouts on this shift, less reversals given from it.
     *
     * @param  string[]|null  $paymentMethods  null for every method
     */
    private function auctionCents(RegisterShift $shift, ?array $paymentMethods = null): int
    {
        return Cents::of(AuctionPayment::where('register_shift_id', $shift->id)
            ->when($paymentMethods !== null, fn ($query) => $query->whereIn('payment_method', $paymentMethods))
            ->sum('amount'));
    }

    /**
     * Private rental payments on this shift, less refunds given from it.
     *
     * @param  string[]|null  $paymentMethods  null for every method
     */
    private function rentalPaymentCents(RegisterShift $shift, ?array $paymentMethods = null): int
    {
        return Cents::of(PrivateRentalPayment::where('register_shift_id', $shift->id)
            ->when($paymentMethods !== null, fn ($query) => $query->whereIn('payment_method', $paymentMethods))
            ->sum('amount'));
    }

    /**
     * Attendance on this shift plus paid visits removed after it closed, for
     * either prepays or same-night visits. Visits to a private rental are
     * in rentalCents() instead.
     *
     * @param  string[]|null  $paymentMethods  null for every method
     */
    private function attendanceCents(RegisterShift $shift, bool $prepaidAhead, ?array $paymentMethods = null): int
    {
        return Cents::of($this->scopeToRentals(Attendance::where('register_shift_id', $shift->id), false)
            ->where('prepaid_ahead', $prepaidAhead)
            ->when($paymentMethods !== null, fn ($query) => $query->whereIn('payment_method', $paymentMethods))
            ->sum('amount_paid'))
            + $this->removedAfterCloseCents($shift, $paymentMethods, $prepaidAhead, atRentals: false);
    }

    /**
     * The same category split as revenueBreakdown(), scoped to cash-flagged
     * payment methods only -- what a desk person is actually holding as
     * physical cash at close, broken down the same way. Backs the
     * close-box envelope reminder (CheckIn::closeShiftAction(), behind
     * cash_envelope_reminder_enabled): the house procedure is to seal any cash collected in an envelope labelled with
     * this breakdown plus the event/date. In integer cents, so it always
     * sums to exactly cashReceivedCents($shift) -- same underlying rows,
     * just split by category.
     *
     * "prepay" is heldPrepayCashCents($shift), which goes in its own
     * envelope per event rather than this one.
     *
     * @return array{event: int, prepay: int, subscription: int, rental: int, auction: int, other: int}
     */
    public function cashRevenueBreakdownCents(RegisterShift $shift): array
    {
        $cashCodes = PaymentMethod::cashCodes();

        $other = Cents::of(MiscellaneousPayment::where('register_shift_id', $shift->id)->whereIn('payment_method', $cashCodes)->sum('amount'))
            + Cents::of(AddOnDayPass::where('register_shift_id', $shift->id)->whereIn('payment_method', $cashCodes)->sum('amount_paid'));

        return [
            // Plus paid visits an Owner removed after close, same as
            // cashReceivedCents() -- keeps the envelope breakdown summing to it.
            'event' => $this->attendanceCents($shift, prepaidAhead: false, paymentMethods: $cashCodes->all()),
            'prepay' => $this->heldPrepayCashCents($shift),
            'subscription' => Cents::of(Subscription::where('register_shift_id', $shift->id)->whereIn('payment_method', $cashCodes)->sum('amount_paid')),
            'rental' => $this->rentalCents($shift, $cashCodes->all()),
            'auction' => $this->auctionCents($shift, $cashCodes->all()),
            'other' => $other,
        ];
    }

    /**
     * Money taken on this shift by every non-cash method (Venmo, PayPal,
     * card, ...), per method -- the part of revenueBreakdown() that never
     * goes in the box, so the desk can tell it apart from the cash it
     * counts. Same rows as revenueBreakdown(), prepays included; methods
     * that took nothing (Voucher, Comp, a $0 kiosk check-in) are left out.
     *
     * @return array<string, int> method label => cents, in sort order
     */
    public function electronicByMethodCents(RegisterShift $shift): array
    {
        $cashCodes = PaymentMethod::cashCodes()->all();
        $totals = [];

        $rows = collect()
            ->concat(Attendance::where('register_shift_id', $shift->id)->get(['payment_method', 'amount_paid']))
            ->concat(VisitRemoval::where('register_shift_id', $shift->id)->where('after_shift_closed', true)->get(['payment_method', 'amount_paid']))
            ->concat(Subscription::where('register_shift_id', $shift->id)->get(['payment_method', 'amount_paid']))
            ->concat(AddOnDayPass::where('register_shift_id', $shift->id)->get(['payment_method', 'amount_paid']))
            ->concat(PrivateRentalPayment::where('register_shift_id', $shift->id)->get(['payment_method', 'amount'])
                ->map(fn (PrivateRentalPayment $payment) => (object) ['payment_method' => $payment->payment_method, 'amount_paid' => $payment->amount]))
            ->concat(AuctionPayment::where('register_shift_id', $shift->id)->get(['payment_method', 'amount'])
                ->map(fn (AuctionPayment $payment) => (object) ['payment_method' => $payment->payment_method, 'amount_paid' => $payment->amount]))
            ->concat(MiscellaneousPayment::where('register_shift_id', $shift->id)->get(['payment_method', 'amount'])
                ->map(fn (MiscellaneousPayment $payment) => (object) ['payment_method' => $payment->payment_method, 'amount_paid' => $payment->amount]));

        foreach ($rows as $row) {
            if ($row->payment_method === null || in_array($row->payment_method, $cashCodes, true)) {
                continue;
            }

            $totals[$row->payment_method] = ($totals[$row->payment_method] ?? 0) + Cents::of($row->amount_paid);
        }

        if ($totals === []) {
            return [];
        }

        return PaymentMethod::whereIn('code', array_keys($totals))
            ->orderBy('sort_order')
            ->orderBy('label')
            ->get(['code', 'label'])
            ->mapWithKeys(fn (PaymentMethod $method) => [$method->label => $totals[$method->code]])
            ->filter(fn (int $cents) => $cents !== 0)
            ->all();
    }

    public function totalDrops(RegisterShift $shift): float
    {
        return Cents::toFloat($this->totalDropsCents($shift));
    }

    public function totalDropsCents(RegisterShift $shift): int
    {
        return Cents::of(RegisterDrop::where('register_shift_id', $shift->id)->sum('amount'));
    }

    public function expectedClosingCount(RegisterShift $shift): float
    {
        return Cents::toFloat($this->expectedClosingCountCents($shift));
    }

    public function expectedClosingCountCents(RegisterShift $shift): int
    {
        return $this->closingSummaryCents($shift)['expected'];
    }

    /**
     * expectedClosingCountCents() together with three of the figures it
     * takes off, so a caller that also shows them (the desk's register box
     * summary, polled every 10s) doesn't sum them a second time.
     *
     * @return array{expected: int, payouts: int, prepaidAhead: int, exchanged: int}
     */
    public function closingSummaryCents(RegisterShift $shift): array
    {
        $payouts = $this->totalInstructorPayoutsCents($shift);
        $prepaidAhead = $this->heldPrepayCashCents($shift);
        $exchanged = $this->totalCashExchangedCents($shift);

        return [
            'expected' => Cents::of($shift->opening_count) + $this->cashReceivedCents($shift) - $this->totalDropsCents($shift)
                - $payouts - $prepaidAhead - $exchanged,
            'payouts' => $payouts,
            'prepaidAhead' => $prepaidAhead,
            'exchanged' => $exchanged,
        ];
    }

    /**
     * expectedClosingCountCents() and varianceCents() laid out line by line,
     * for showing how a variance was reached. Prepaid cash for later events
     * is received and held back out in the same breath, so it nets to zero
     * and is listed beside the math, as is electronic money, which never
     * enters the box -- takings and cash exchanges each on their own. counted
     * and variance are null while the shift is open.
     *
     * @return array{opening: int, event: int, subscription: int, rental: int, auction: int, other: int, drops: int, payouts: int, exchanged: int, expected: int, counted: ?int, variance: ?int, prepay: int, electronic: array<string, int>, exchangeReceived: array<string, int>}
     */
    public function varianceMathCents(RegisterShift $shift): array
    {
        $cash = $this->cashRevenueBreakdownCents($shift);

        return [
            'opening' => Cents::of($shift->opening_count),
            'event' => $cash['event'],
            'subscription' => $cash['subscription'],
            'rental' => $cash['rental'],
            'auction' => $cash['auction'],
            'other' => $cash['other'],
            'drops' => $this->totalDropsCents($shift),
            'payouts' => $this->totalInstructorPayoutsCents($shift),
            'exchanged' => $this->totalCashExchangedCents($shift),
            'expected' => $this->expectedClosingCountCents($shift),
            'counted' => is_null($shift->closing_count) ? null : Cents::of($shift->closing_count),
            'variance' => $this->varianceCents($shift),
            'prepay' => $cash['prepay'],
            'electronic' => $this->electronicByMethodCents($shift),
            'exchangeReceived' => $this->cashExchangesByMethodCents($shift),
        ];
    }

    public function closeShift(RegisterShift $shift, User $user, float $closingCount, ?string $notes = null): RegisterShift
    {
        return DB::transaction(function () use ($shift, $user, $closingCount, $notes) {
            $locked = $this->lockShift($shift);

            $locked->update([
                'closed_by' => $user->id,
                'closed_at' => now(),
                'closing_count' => Cents::toDecimal(Cents::of($closingCount)),
                'notes' => $notes ?? $locked->notes,
            ]);

            return $locked->fresh();
        });
    }

    public function variance(RegisterShift $shift): ?float
    {
        $cents = $this->varianceCents($shift);

        return $cents === null ? null : Cents::toFloat($cents);
    }

    /**
     * Counted minus expected, in cents: 0 when the box balances, positive
     * when it's over, negative when short. Compare this, not variance(),
     * when deciding which of those it is.
     */
    public function varianceCents(RegisterShift $shift): ?int
    {
        if (is_null($shift->closing_count)) {
            return null;
        }

        return Cents::of($shift->closing_count) - $this->expectedClosingCountCents($shift);
    }

    /**
     * Re-fetches and locks the shift row for the rest of the current
     * transaction — never trust closed_at on the instance the caller passed
     * in, since a concurrent close could have committed after it was loaded.
     */
    private function lockShift(RegisterShift $shift): RegisterShift
    {
        $locked = RegisterShift::where('id', $shift->id)->lockForUpdate()->first();

        abort_if(! $locked || $locked->closed_at, 409, 'This shift is already closed.');

        return $locked;
    }
}
