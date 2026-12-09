<?php

namespace App\Models;

use App\Enums\IssueReportKind;
use App\Enums\IssueReportStatus;
use Database\Factories\IssueReportFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

/**
 * A "Report a problem" snapshot from the desk, or a "Suggest an improvement"
 * from the user menu (kind), with personal details left out. Written only by
 * App\Services\IssueReportService; see IssueReportPolicy.
 */
#[Fillable(['page', 'kind', 'note', 'snapshot', 'reported_by', 'posted_url', 'posted_at', 'posted_by'])]
class IssueReport extends Model
{
    /** @use HasFactory<IssueReportFactory> */
    use HasFactory;

    // Append-only audit trail: rows are never edited.
    public const UPDATED_AT = null;

    protected $attributes = [
        'kind' => 'problem',
    ];

    protected function casts(): array
    {
        return [
            'kind' => IssueReportKind::class,
            'snapshot' => 'array',
            'posted_at' => 'datetime',
        ];
    }

    public function reportedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reported_by');
    }

    public function postedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'posted_by');
    }

    public function statusChanges(): HasMany
    {
        return $this->hasMany(IssueReportStatusChange::class);
    }

    public function votes(): HasMany
    {
        return $this->hasMany(IssueReportVote::class);
    }

    public function latestStatusChange(): HasOne
    {
        return $this->hasOne(IssueReportStatusChange::class)->latestOfMany();
    }

    /**
     * The latest status change, or New when nobody has set one. Computed,
     * never stored.
     */
    public function status(): IssueReportStatus
    {
        return $this->latestStatusChange?->status ?? IssueReportStatus::New;
    }
}
