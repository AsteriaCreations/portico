<?php

namespace App\Models;

use App\Enums\UserAccessField;
use Database\Factories\UserAccessChangeFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One change to what a staff login may do (see UserAccessField), written by
 * UserObserver.
 */
#[Fillable(['user_id', 'field', 'old_value', 'new_value', 'changed_by'])]
class UserAccessChange extends Model
{
    /** @use HasFactory<UserAccessChangeFactory> */
    use HasFactory;

    // Append-only audit trail: rows are never edited.
    public const UPDATED_AT = null;

    protected function casts(): array
    {
        return [
            'field' => UserAccessField::class,
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function changedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'changed_by');
    }
}
