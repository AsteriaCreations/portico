<?php

namespace App\Models;

use App\Enums\DeskApprovalPurpose;
use App\Enums\DeskPinFailureOutcome;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A desk PIN approval refused for a wrong PIN or a lockout. Written only by
 * App\Services\DeskApprovalService; see DeskPinFailurePolicy.
 */
#[Fillable(['approver_id', 'attempted_by', 'purpose', 'event_id', 'outcome'])]
class DeskPinFailure extends Model
{
    // Append-only audit trail: rows are never edited.
    public const UPDATED_AT = null;

    protected function casts(): array
    {
        return [
            'purpose' => DeskApprovalPurpose::class,
            'outcome' => DeskPinFailureOutcome::class,
        ];
    }

    /**
     * The Manager (or event showrunner) whose PIN was tried.
     */
    public function approver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approver_id');
    }

    /**
     * The login signed in at the desk when it was tried.
     */
    public function attemptedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'attempted_by');
    }

    public function event(): BelongsTo
    {
        return $this->belongsTo(Event::class);
    }
}
