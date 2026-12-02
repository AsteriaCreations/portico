<?php

namespace App\Services;

use App\Models\ShowrunnerPayoutTier;

/**
 * One percentage tier's share of a showrunner payout: how many attendees
 * fell inside it and what they earned, in integer cents. feeTotalCents is
 * the entry fees the rate applied to: attendees x the event's fee, or on an
 * event with price tiers the sum of what each of those attendees' tier cost.
 */
final readonly class ShowrunnerPayoutBand
{
    public function __construct(
        public ShowrunnerPayoutTier $tier,
        public int $attendees,
        public int $amountCents,
        public int $feeTotalCents = 0,
    ) {}
}
