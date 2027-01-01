<?php

namespace App\Services;

use App\Exceptions\AuctionRefused;
use App\Models\AuctionLot;
use App\Models\AuctionPayment;
use App\Models\Event;
use App\Models\Member;
use App\Models\MembershipSetting;
use App\Models\PaymentMethod;
use App\Models\RegisterShift;
use App\Models\User;
use App\Support\Cents;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;

/**
 * An event's auction (events.has_auction): who won each lot, what they owe,
 * and the money taken for it. Bidding happens on paper; this records the
 * outcome. A member's bidder number is their member_number, so the desk
 * never hands out or writes down a number of its own.
 *
 * Every write re-checks auctions_enabled; the role checks are the callers'
 * (run-auction, reverse-auction-checkout).
 */
class AuctionService
{
    /**
     * The member's bidder number: their member_number, assigned now if a
     * legacy import left them without one. Needs a signed-in user, like
     * MemberObserver::creating(), so a console run never numbers anyone.
     */
    public function bidderNumberFor(Member $member): ?int
    {
        if ($member->member_number === null && auth()->check()) {
            // members.member_number is unique, so two desks numbering at
            // the same moment fail loudly rather than share a number.
            $member->forceFill(['member_number' => Member::nextMemberNumber()])->save();
        }

        return $member->member_number;
    }

    /**
     * The bidder number to show for $member at $event: only while auctions
     * are on and the event runs one. $assign numbers a member who has none
     * (bidderNumberFor()); a screen that only displays leaves it null.
     */
    public function bidderNumberAt(Member $member, ?Event $event, bool $assign = false): ?int
    {
        if (! $event?->has_auction || ! MembershipSetting::current()->auctions_enabled) {
            return null;
        }

        return $assign ? $this->bidderNumberFor($member) : $member->member_number;
    }

    public function memberForBidderNumber(int $bidderNumber): ?Member
    {
        return Member::where('member_number', $bidderNumber)->first();
    }

    /**
     * Everyone with a visit at $event (checked in, or prepaid and on their
     * way), by bidder number, numbering any who have none: who gets a
     * printed bidder sign.
     *
     * @return Collection<int, Member>
     */
    public function bidderSignMembers(Event $event): Collection
    {
        $this->assertEnabled($event);

        return Member::whereIn('id', $event->attendance()->select('member_id'))
            ->get()
            ->each(fn (Member $member) => $this->bidderNumberFor($member))
            ->sortBy('member_number')
            ->values();
    }

    /**
     * Records (or corrects) who won $lot and for how much. Refused once the
     * lot is paid: a correction after that is reverseCheckout() first.
     *
     * @throws AuctionRefused
     */
    public function recordWinner(AuctionLot $lot, int $bidderNumber, string $amount, User $by): AuctionLot
    {
        $this->assertEnabled($lot->event);

        $amountCents = Cents::of($amount);
        if ($amountCents <= 0) {
            throw new AuctionRefused(__('Enter the winning bid.'));
        }

        $member = $this->memberForBidderNumber($bidderNumber);
        if (! $member) {
            throw new AuctionRefused(__('No member has bidder number :number.', ['number' => $bidderNumber]));
        }

        return DB::transaction(function () use ($lot, $member, $amountCents, $by): AuctionLot {
            $lot = AuctionLot::whereKey($lot->id)->lockForUpdate()->firstOrFail();

            if ($lot->isPaid()) {
                throw new AuctionRefused(__('Lot :number is already paid for.', ['number' => $lot->lot_number]));
            }

            $lot->forceFill([
                'winning_member_id' => $member->id,
                'winning_bid' => Cents::toDecimal($amountCents),
                'winner_recorded_by' => $by->id,
                'winner_recorded_at' => now(),
            ])->save();

            return $lot;
        });
    }

    /**
     * Takes the winner off an unpaid lot (recorded by mistake, or the
     * winner walked away and it goes unsold).
     *
     * @throws AuctionRefused
     */
    public function clearWinner(AuctionLot $lot, User $by): AuctionLot
    {
        $this->assertEnabled($lot->event);

        return DB::transaction(function () use ($lot, $by): AuctionLot {
            $lot = AuctionLot::whereKey($lot->id)->lockForUpdate()->firstOrFail();

            if ($lot->isPaid()) {
                throw new AuctionRefused(__('Lot :number is already paid for.', ['number' => $lot->lot_number]));
            }

            $lot->forceFill([
                'winning_member_id' => null,
                'winning_bid' => null,
                'winner_recorded_by' => $by->id,
                'winner_recorded_at' => now(),
            ])->save();

            return $lot;
        });
    }

    /**
     * The lots $member won at $event and hasn't paid for yet.
     *
     * @return Collection<int, AuctionLot>
     */
    public function outstandingLots(Member $member, Event $event): Collection
    {
        return $event->auctionLots()
            ->where('winning_member_id', $member->id)
            ->whereNull('auction_payment_id')
            ->get();
    }

    public function outstandingCents(Member $member, Event $event): int
    {
        return $this->outstandingLots($member, $event)
            ->sum(fn (AuctionLot $lot): int => Cents::of($lot->winning_bid));
    }

    /**
     * Takes everything $member owes for $event's auction as one payment on
     * $shift (the desk's open box, if any): the winning bids plus the
     * method's transaction fee, once. Cash needs an open box.
     *
     * @throws AuctionRefused
     */
    public function checkout(Member $member, Event $event, string $paymentMethod, ?RegisterShift $shift, User $by): AuctionPayment
    {
        $this->assertEnabled($event);
        PaymentMethod::assertDeskPayment($paymentMethod, $shift);

        return DB::transaction(function () use ($member, $event, $paymentMethod, $shift, $by): AuctionPayment {
            // Two desks checking out the same bidder at once: the second
            // waits here, then finds nothing left to pay.
            $lots = $event->auctionLots()
                ->where('winning_member_id', $member->id)
                ->whereNull('auction_payment_id')
                ->lockForUpdate()
                ->get();

            if ($lots->isEmpty()) {
                throw new AuctionRefused(__(':name has nothing to pay for this auction.', ['name' => $member->displayName()]));
            }

            $bidsCents = $lots->sum(fn (AuctionLot $lot): int => Cents::of($lot->winning_bid));
            $feeCents = Cents::of(PaymentMethod::feeFor($paymentMethod));

            $payment = AuctionPayment::create([
                'event_id' => $event->id,
                'member_id' => $member->id,
                'amount' => Cents::toDecimal($bidsCents + $feeCents),
                'transaction_fee' => Cents::toDecimal($feeCents),
                'payment_method' => $paymentMethod,
                'register_shift_id' => $shift?->id,
                'recorded_by' => $by->id,
            ]);

            AuctionLot::whereKey($lots->modelKeys())->update(['auction_payment_id' => $payment->id]);

            return $payment;
        });
    }

    /**
     * Manager+ (reverse-auction-checkout, checked by the caller): gives back
     * everything $payment took, as a negative row by $paymentMethod on
     * $shift, and leaves its lots unpaid again so the winner can be
     * corrected or checked out anew. The original row is never touched, so
     * a closed shift's totals never move.
     *
     * @throws AuctionRefused
     */
    public function reverseCheckout(AuctionPayment $payment, string $paymentMethod, ?RegisterShift $shift, string $reason, User $by): AuctionPayment
    {
        $this->assertEnabled($payment->event);
        PaymentMethod::assertDeskPayment($paymentMethod, $shift);

        if (blank($reason)) {
            throw new AuctionRefused(__('Give a reason for the reversal.'));
        }

        return DB::transaction(function () use ($payment, $paymentMethod, $shift, $reason, $by): AuctionPayment {
            $payment = AuctionPayment::whereKey($payment->id)->lockForUpdate()->firstOrFail();

            if ($payment->reverses_auction_payment_id !== null || $payment->reversal()->exists()) {
                throw new AuctionRefused(__('This checkout has already been reversed.'));
            }

            $reversal = AuctionPayment::create([
                'event_id' => $payment->event_id,
                'member_id' => $payment->member_id,
                'amount' => Cents::toDecimal(-Cents::of($payment->amount)),
                'transaction_fee' => '0.00',
                'payment_method' => $paymentMethod,
                'register_shift_id' => $shift?->id,
                'reverses_auction_payment_id' => $payment->id,
                'reason' => trim($reason),
                'recorded_by' => $by->id,
            ]);

            AuctionLot::where('auction_payment_id', $payment->id)->update(['auction_payment_id' => null]);

            return $reversal;
        });
    }

    private function assertEnabled(Event $event): void
    {
        abort_unless(MembershipSetting::current()->auctions_enabled && $event->has_auction, 403);
    }
}
