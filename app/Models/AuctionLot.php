<?php

namespace App\Models;

use App\Enums\AuctionLotKind;
use Database\Factories\AuctionLotFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One thing an event's auction offers. The winner columns are written only
 * by AuctionService (recordWinner / clearWinner), and lock once the lot is
 * paid (auction_payment_id set).
 */
#[Fillable(['event_id', 'lot_number', 'title', 'donor', 'kind'])]
class AuctionLot extends Model
{
    /** @use HasFactory<AuctionLotFactory> */
    use HasFactory;

    protected function casts(): array
    {
        return [
            'lot_number' => 'integer',
            'kind' => AuctionLotKind::class,
            'winning_bid' => 'decimal:2',
            'winner_recorded_at' => 'datetime',
        ];
    }

    public function isPaid(): bool
    {
        return $this->auction_payment_id !== null;
    }

    public function event(): BelongsTo
    {
        return $this->belongsTo(Event::class);
    }

    public function winner(): BelongsTo
    {
        return $this->belongsTo(Member::class, 'winning_member_id');
    }

    public function winnerRecordedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'winner_recorded_by');
    }

    public function payment(): BelongsTo
    {
        return $this->belongsTo(AuctionPayment::class, 'auction_payment_id');
    }
}
