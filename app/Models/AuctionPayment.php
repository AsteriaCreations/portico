<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

/**
 * Money taken at an auction checkout (positive), or a reversal of one
 * (negative, reverses_auction_payment_id set). Append-only
 * (AuctionPaymentPolicy); written only by AuctionService.
 */
#[Fillable(['event_id', 'member_id', 'amount', 'transaction_fee', 'payment_method', 'register_shift_id', 'reverses_auction_payment_id', 'reason', 'recorded_by'])]
class AuctionPayment extends Model
{
    public const UPDATED_AT = null;

    protected function casts(): array
    {
        return [
            'amount' => 'decimal:2',
            'transaction_fee' => 'decimal:2',
        ];
    }

    public function event(): BelongsTo
    {
        return $this->belongsTo(Event::class);
    }

    public function member(): BelongsTo
    {
        return $this->belongsTo(Member::class);
    }

    public function registerShift(): BelongsTo
    {
        return $this->belongsTo(RegisterShift::class);
    }

    public function recordedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'recorded_by');
    }

    /**
     * The lots this payment paid, while it stands.
     */
    public function lots(): HasMany
    {
        return $this->hasMany(AuctionLot::class);
    }

    public function reverses(): BelongsTo
    {
        return $this->belongsTo(self::class, 'reverses_auction_payment_id');
    }

    public function reversal(): HasOne
    {
        return $this->hasOne(self::class, 'reverses_auction_payment_id');
    }
}
