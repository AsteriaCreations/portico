<?php

namespace App\Services;

use Carbon\CarbonInterface;

/**
 * What the desk submitted for one check-in, already pulled out of the
 * Check-In page's form state. Everything here is client-supplied: the
 * service re-derives prices, coverage and eligibility from the database and
 * treats these only as the staff member's choices.
 */
final readonly class CheckInRequest
{
    /**
     * @param  array<int, int>  $subscriptionMonths  add-on id (Entry included) => months to buy; an add-on absent here buys nothing
     * @param  array<int, int|string>  $addOnIds  flat add-ons selected
     */
    public function __construct(
        public CarbonInterface|string|null $checkedInAt = null,
        public ?string $paymentMethod = null,
        public ?string $onBehalfNote = null,
        public ?string $notes = null,
        public array $subscriptionMonths = [],
        public array $addOnIds = [],
        public bool $compEntry = false,
        public int|string|null $compReasonId = null,
        // Under "Any reason, with a Manager's PIN": who approves, and their desk
        // PIN, checked by DeskApprovalService. Ignored when no approval is needed.
        public int|string|null $compApproverId = null,
        public ?string $compApprovalPin = null,
        public bool $applyVoucher = false,
        public int|string|null $voucherPayerId = null,
        public int $voucherAmountCents = 0,
        public string $voucherReason = '',
        // With another member's balance picked above: how much of the
        // attendee's own balance to spend first. 0 = none, as before.
        public int $ownVoucherAmountCents = 0,
        // A DoorDiscount to take off entry (e.g. a food donation); null = none.
        public int|string|null $doorDiscountId = null,
        // The price tier picked, on an event with tiers; ignored otherwise.
        public int|string|null $priceBandId = null,
    ) {}
}
