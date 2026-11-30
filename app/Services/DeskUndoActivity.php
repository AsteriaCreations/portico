<?php

namespace App\Services;

use App\Enums\DeskUndoKind;
use App\Models\Attendance;
use App\Models\PaymentCorrection;

/**
 * One thing the Desk Undo screen offers to take back for a member tonight.
 * `key` identifies it in the form (kind plus visit); `refusal` is why it
 * can't be undone right now, or null when it can.
 */
final readonly class DeskUndoActivity
{
    public function __construct(
        public string $key,
        public DeskUndoKind $kind,
        public Attendance $visit,
        public string $label,
        public string $detail,
        public ?string $refusal,
        public ?PaymentCorrection $refund = null,
    ) {}
}
