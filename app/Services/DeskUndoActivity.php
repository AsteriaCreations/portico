<?php

namespace App\Services;

use App\Enums\DeskUndoKind;
use App\Models\AddOnDayPass;
use App\Models\Attendance;
use App\Models\PaymentCorrection;
use App\Models\Subscription;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;

/**
 * One thing the Desk Undo screen offers to take back for a member tonight.
 * `key` identifies it in the form (kind plus the row it starts from);
 * `refusal` is why it can't be undone right now, or null when it can. A
 * refund or departure has its visit; a subscription sale its rows (one per
 * month of a bundle); a day pass its pass. `requiresKey` names another
 * activity that has to be undone in the same go -- the check-in that a
 * subscription or day pass covered. `at` is when it was done, for Door's
 * undo window.
 */
final readonly class DeskUndoActivity
{
    /**
     * @param  Collection<int, Subscription>|null  $subscriptions
     */
    public function __construct(
        public string $key,
        public DeskUndoKind $kind,
        public string $label,
        public string $detail,
        public ?string $refusal,
        public ?Attendance $visit = null,
        public ?PaymentCorrection $refund = null,
        public ?Collection $subscriptions = null,
        public ?AddOnDayPass $dayPass = null,
        public ?string $requiresKey = null,
        public ?CarbonInterface $at = null,
    ) {}
}
