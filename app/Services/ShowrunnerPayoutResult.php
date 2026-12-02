<?php

namespace App\Services;

use App\Models\ShowrunnerPayoutTier;

/**
 * Amounts are integer cents -- see App\Support\Cents. Convert with
 * Cents::toFloat() only to display them.
 */
final readonly class ShowrunnerPayoutResult
{
    /**
     * @param  list<ShowrunnerPayoutBand>  $bands  the percentage tiers that paid something, lowest first
     * @param  ?ShowrunnerPayoutTier  $voucherTier  the flat voucher tier the headcount falls in, if any
     * @param  ?int  $payoutAmountCents  null only when no tiers are configured at all
     * @param  bool  $byPriceTier  the event has price tiers: each band's rate applied to its attendees' own tier prices, not entryFeeCents
     * @param  int  $shCounted  subscription-covered attendees in the headcount (all or none of shCount, except on a tiered event)
     */
    public function __construct(
        public int $headcount,
        public bool $includeSh,
        public int $cashCount,
        public int $shCount,
        public int $entryFeeCents,
        public array $bands,
        public ?ShowrunnerPayoutTier $voucherTier,
        public ?int $payoutAmountCents,
        public bool $byPriceTier = false,
        public int $shCounted = 0,
    ) {}
}
