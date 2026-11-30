<?php

namespace App\Models;

use App\Enums\DeskUndoKind;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One activity undone on the Desk Undo screen. Written only by
 * App\Services\DeskUndoService; see DeskUndoPolicy.
 */
#[Fillable([
    'member_id', 'event_id', 'register_shift_id', 'kind', 'amount', 'payment_method', 'snapshot', 'reason', 'undone_by',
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
}
