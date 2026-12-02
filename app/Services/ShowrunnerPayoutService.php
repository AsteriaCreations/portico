<?php

namespace App\Services;

use App\Enums\EntryCoverageSource;
use App\Enums\PayoutType;
use App\Models\AddOn;
use App\Models\Attendance;
use App\Models\Event;
use App\Models\Plan;
use App\Models\ShowrunnerPayoutTier;
use App\Support\Cents;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * Computes the showrunner's commission for an event from how many paying
 * attendees came through the door. Reporting/liability only: never stored,
 * never auto-issues the small-event Voucher.
 *
 * Headcount: attendees who paid entry at the door, plus subscription-covered
 * ("SH") attendees -- live or imported from the old spreadsheet -- once the
 * event's entry fee exceeds the current Regular plan's credit -- read from Plan::currentFor(), never hardcoded, the same
 * rule PricingService::build() uses to cap subscription coverage. Comped
 * entries (a comped category such as staff, a per-event comp, the host) never
 * count.
 *
 * Tiers work like tax brackets over attendee numbers. A Percentage tier
 * covering attendees min..max pays its rate on the event's listed entry fee
 * for each attendee numbered inside it, so with 36-100 at 10% and 101+ at
 * 15%, 150 attendees pay 65 x fee x 10% plus 50 x fee x 15%. A Voucher tier
 * is flat: it applies only when the whole headcount falls inside it. Amounts
 * are integer cents (see App\Support\Cents); each tier's share is rounded
 * once, to the cent, half-up.
 *
 * An event with price tiers has no one entry fee: attendees are numbered in
 * arrival order, and each band's rate applies to the tier prices its own
 * attendees paid (attendance.entry_fee). A subscription-covered attendee
 * counts when their own tier's price exceeds the credit -- the same rule,
 * visit by visit.
 */
class ShowrunnerPayoutService
{
    /**
     * Entry coverage that means "came in on a subscription". A legacy-import
     * row is the old spreadsheet's SH cell (or an SH member paying the
     * difference), so it counts the same way as a live subscription visit.
     */
    public const SUBSCRIPTION_SOURCES = [EntryCoverageSource::RegularSubscription, EntryCoverageSource::LegacyImport];

    public function calculate(Event $event): ShowrunnerPayoutResult
    {
        $creditCents = Cents::of(Plan::currentFor(AddOn::entry(), $event->event_date)?->credit);

        return $this->fromCounts(
            $event,
            cashCount: $this->arrivedQuery($event)->where('entry_covered_by', EntryCoverageSource::None)->count(),
            shCount: $this->arrivedQuery($event)->whereIn('entry_covered_by', self::SUBSCRIPTION_SOURCES)->count(),
            creditCents: $creditCents,
            tiers: ShowrunnerPayoutTier::orderBy('min_headcount')->get(),
            attendeeFeeCents: $event->hasPriceBands() ? $this->tieredAttendeeFeeCents($event, $creditCents) : null,
        );
    }

    /**
     * On an event with price tiers: the entry fee each counted attendee
     * paid, in arrival order -- everyone who paid at the door, plus each
     * subscription-covered attendee whose tier's price exceeds the credit.
     *
     * @return list<int> cents
     */
    public function tieredAttendeeFeeCents(Event $event, int $creditCents): array
    {
        return $this->arrivedQuery($event)
            ->whereIn('entry_covered_by', [EntryCoverageSource::None, ...self::SUBSCRIPTION_SOURCES])
            ->orderBy('checked_in_at')
            ->orderBy('id')
            ->get(['entry_fee', 'entry_covered_by'])
            ->filter(fn (Attendance $visit): bool => $visit->entry_covered_by === EntryCoverageSource::None || Cents::of($visit->entry_fee) > $creditCents)
            ->map(fn (Attendance $visit): int => Cents::of($visit->entry_fee))
            ->values()
            ->all();
    }

    /**
     * The same calculation from counts the caller already has -- the payout
     * report loads them for a whole page of events at once (withCount) rather
     * than querying per event.
     *
     * @param  Collection<int, ShowrunnerPayoutTier>  $tiers  ordered by min_headcount
     * @param  list<int>|null  $attendeeFeeCents  tieredAttendeeFeeCents() on an event with price tiers; null otherwise
     */
    public function fromCounts(Event $event, int $cashCount, int $shCount, int $creditCents, Collection $tiers, ?array $attendeeFeeCents = null): ShowrunnerPayoutResult
    {
        $entryFeeCents = Cents::of($event->entry_fee);
        $byPriceTier = $attendeeFeeCents !== null;

        if ($byPriceTier) {
            $headcount = count($attendeeFeeCents);
            $shCounted = $headcount - $cashCount;
            $includeSh = $shCounted > 0;
        } else {
            $includeSh = $entryFeeCents > $creditCents;
            $shCounted = $includeSh ? $shCount : 0;
            $headcount = $cashCount + $shCounted;
        }

        $bands = [];
        $voucherTier = null;

        foreach ($tiers as $tier) {
            if ($tier->payout_type === PayoutType::Voucher) {
                if ($tier->min_headcount <= $headcount && ($tier->max_headcount === null || $headcount <= $tier->max_headcount)) {
                    $voucherTier ??= $tier;
                }

                continue;
            }

            $attendees = $this->attendeesInBand($tier, $headcount);

            if ($attendees > 0) {
                // Attendees are numbered from 1; this tier's are those from
                // its min (at least 1) onward.
                $feeTotalCents = $byPriceTier
                    ? array_sum(array_slice($attendeeFeeCents, max(1, $tier->min_headcount) - 1, $attendees))
                    : $attendees * $entryFeeCents;

                $bands[] = new ShowrunnerPayoutBand(
                    tier: $tier,
                    attendees: $attendees,
                    amountCents: Cents::percentOf($feeTotalCents, $tier->payout_value),
                    feeTotalCents: $feeTotalCents,
                );
            }
        }

        $payoutAmountCents = match (true) {
            $voucherTier !== null => Cents::of($voucherTier->payout_value),
            $bands !== [] => array_sum(array_map(fn (ShowrunnerPayoutBand $band): int => $band->amountCents, $bands)),
            // Tiers exist but the headcount doesn't reach a paying one: a
            // real $0. No tiers at all: unknown, so null.
            $tiers->isNotEmpty() => 0,
            default => null,
        };

        return new ShowrunnerPayoutResult(
            headcount: $headcount,
            includeSh: $includeSh,
            cashCount: $cashCount,
            shCount: $shCount,
            entryFeeCents: $entryFeeCents,
            bands: $bands,
            voucherTier: $voucherTier,
            payoutAmountCents: $payoutAmountCents,
            byPriceTier: $byPriceTier,
            shCounted: $shCounted,
        );
    }

    /**
     * How many of the headcount's attendees are numbered inside the tier's
     * min..max range (both ends inclusive; no max = no upper limit).
     */
    private function attendeesInBand(ShowrunnerPayoutTier $tier, int $headcount): int
    {
        $top = $tier->max_headcount === null ? $headcount : min($headcount, $tier->max_headcount);
        $bottom = max(1, $tier->min_headcount);

        return max(0, $top - $bottom + 1);
    }

    private function arrivedQuery(Event $event): Builder
    {
        return Attendance::query()
            ->where('event_id', $event->id)
            ->whereNotNull('checked_in_at')
            ->notDeskRefunded();
    }
}
