<?php

namespace App\Models;

use Database\Factories\PaymentCorrectionFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;

/**
 * One correction to a paid visit: a same-night conversion of a paid door
 * entry into a subscription (EntryCorrectionService), or a refund at the desk
 * soon after check-in, with no subscription (DeskRefundService), or the
 * reversal of such a refund from the Desk Undo screen (DeskUndoService),
 * which points at the refund through reverses_payment_correction_id. Written
 * only by those services; see PaymentCorrectionPolicy.
 */
#[Fillable([
    'attendance_id', 'subscription_id', 'reverses_payment_correction_id', 'register_shift_id', 'payment_method',
    'old_amount_paid', 'new_amount_paid', 'subscription_amount', 'net_amount', 'reason', 'corrected_by',
])]
class PaymentCorrection extends Model
{
    /** @use HasFactory<PaymentCorrectionFactory> */
    use HasFactory;

    // Append-only audit trail: rows are never edited.
    public const UPDATED_AT = null;

    protected function casts(): array
    {
        return [
            'old_amount_paid' => 'decimal:2',
            'new_amount_paid' => 'decimal:2',
            'subscription_amount' => 'decimal:2',
            'net_amount' => 'decimal:2',
        ];
    }

    public function attendance(): BelongsTo
    {
        return $this->belongsTo(Attendance::class);
    }

    /**
     * Set (with attendance_id cleared) when the Desk Undo screen voided the
     * visit this correction was on.
     */
    public function deskUndo(): BelongsTo
    {
        return $this->belongsTo(DeskUndo::class);
    }

    public function subscription(): BelongsTo
    {
        return $this->belongsTo(Subscription::class);
    }

    /**
     * The desk refund this row undoes, when it's a reversal.
     */
    public function reverses(): BelongsTo
    {
        return $this->belongsTo(PaymentCorrection::class, 'reverses_payment_correction_id');
    }

    /**
     * The reversal of this desk refund, once it's been undone.
     */
    public function reversal(): HasOne
    {
        return $this->hasOne(PaymentCorrection::class, 'reverses_payment_correction_id');
    }

    /**
     * Desk refunds that still stand: no subscription, not themselves a
     * reversal, and not undone by one.
     *
     * @param  Builder<PaymentCorrection>  $query
     */
    #[Scope]
    protected function standingDeskRefund(Builder $query): void
    {
        $query->whereNull('subscription_id')
            ->whereNull('reverses_payment_correction_id')
            ->whereDoesntHave('reversal');
    }

    public function registerShift(): BelongsTo
    {
        return $this->belongsTo(RegisterShift::class);
    }

    public function correctedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'corrected_by');
    }
}
