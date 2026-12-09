<?php

namespace App\Models;

use App\Enums\IssueReportStatus;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One Manager+ status change on an issue report or suggestion. Written only
 * by IssueReportService::changeStatus(); see IssueReportStatusChangePolicy.
 */
#[Fillable(['issue_report_id', 'status', 'note', 'changed_by'])]
class IssueReportStatusChange extends Model
{
    // Append-only audit trail: rows are never edited.
    public const UPDATED_AT = null;

    protected function casts(): array
    {
        return [
            'status' => IssueReportStatus::class,
        ];
    }

    public function issueReport(): BelongsTo
    {
        return $this->belongsTo(IssueReport::class);
    }

    public function changedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'changed_by');
    }
}
