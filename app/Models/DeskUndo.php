<?php

namespace App\Models;

use App\Enums\DeskUndoKind;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * One activity undone on the Desk Undo screen. Written only by
 * App\Services\DeskUndoService; see DeskUndoPolicy.
 */
#[Fillable([
    'member_id', 'event_id', 'register_shift_id', 'kind', 'amount', 'payment_method', 'snapshot', 'reason', 'undone_by', 'approved_by',
])]
class DeskUndo extends Model
{
    // Append-only audit trail: rows are never edited.
    public const UPDATED_AT = null;

    protected function casts(): array
    {
        return [
            'kind' => DeskUndoKind::class,
            'amount' => 'decimal:2',
            'snapshot' => 'array',
        ];
    }

    public function member(): BelongsTo
    {
        return $this->belongsTo(Member::class);
    }

    public function event(): BelongsTo
    {
        return $this->belongsTo(Event::class);
    }

    public function registerShift(): BelongsTo
    {
        return $this->belongsTo(RegisterShift::class);
    }

    public function undoneBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'undone_by');
    }

    /**
     * The Manager whose desk PIN let a Door login undo this; null when none
     * was needed.
     */
    public function approvedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by');
    }

    /**
     * A voided check-in's histories, moved here from the deleted visit.
     */
    public function paymentCorrections(): HasMany
    {
        return $this->hasMany(PaymentCorrection::class);
    }

    public function behaviorNotes(): HasMany
    {
        return $this->hasMany(AttendanceBehaviorNote::class);
    }

    public function paymentMethodCorrections(): HasMany
    {
        return $this->hasMany(PaymentMethodCorrection::class);
    }

    /**
     * What a voided check-in kept, for the member's Desk undos tab, e.g.
     * "2 payment corrections, 1 behavior note". Null when nothing moved.
     */
    public function keptSummary(): ?string
    {
        $parts = collect([
            ':count payment correction|:count payment corrections' => $this->paymentCorrections()->count(),
            ':count behavior note|:count behavior notes' => $this->behaviorNotes()->count(),
            ':count payment method correction|:count payment method corrections' => $this->paymentMethodCorrections()->count(),
        ])->filter()->map(fn (int $count, string $phrase): string => trans_choice($phrase, $count));

        return $parts->isEmpty() ? null : $parts->implode(', ');
    }
}
