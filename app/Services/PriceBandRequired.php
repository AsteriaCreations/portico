<?php

namespace App\Services;

use LogicException;

/**
 * Thrown when an event with price tiers is priced without one (or with
 * another event's). A programming error, not a desk condition: every path
 * that writes a visit must pick a tier first, or turn the member away, so
 * a tiered event can never quietly fall back to events.entry_fee.
 */
final class PriceBandRequired extends LogicException {}
