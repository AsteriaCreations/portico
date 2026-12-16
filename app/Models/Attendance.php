<?php

namespace App\Models;

use App\Enums\EntryCoverageSource;
use App\Models\Scopes\TrainingExampleScope;
use Carbon\Carbon;
use Database\Factories\AttendanceFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Attributes\ScopedBy;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

#[ScopedBy([TrainingExampleScope::class])]
#[Fillable([
    'member_id', 'event_id', 'checked_in_by', 'checked_in_at', 'departed_at', 'departed_automatically',
    'entry_fee', 'price_band_id', 'price_band_name', 'entry_coverage', 'entry_covered_by', 'comp_reason_id', 'comp_approved_by',
    'voucher_coverage',
    'amount_paid', 'payment_method', 'register_shift_id', 'prepaid_ahead', 'on_behalf_note', 'notes', 'visit_note',
])]
class Attendance extends Model
{
    /** @use HasFactory<AttendanceFactory> */
    use HasFactory;

    protected $table = 'attendance';

    /**
     * Only events:depart-ended marks a departure as automatic, and it sets
     * departed_automatically itself; any other change to departed_at (staff
     * recording a departure, a refund, Desk Undo, marking someone back on
     * site) clears it.
     */
    protected static function booted(): void
    {
        static::saving(function (Attendance $attendance): void {
            if ($attendance->isDirty('departed_at') && ! $attendance->isDirty('departed_automatically')) {
                $attendance->departed_automatically = false;
            }
        });
    }

    protected function casts(): array
    {
        return [
            'checked_in_at' => 'datetime',
            'departed_at' => 'datetime',
            'departed_automatically' => 'boolean',
            'entry_fee' => 'decimal:2',
            'entry_coverage' => 'decimal:2',
            'entry_covered_by' => EntryCoverageSource::class,
            'voucher_coverage' => 'decimal:2',
            'amount_paid' => 'decimal:2',
            'prepaid_ahead' => 'boolean',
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

    public function checkedInBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'checked_in_by');
    }

    public function compReason(): BelongsTo
    {
        return $this->belongsTo(CompReason::class);
    }

    /**
     * The Manager whose desk PIN approved this visit's comp, when the login
     * that checked it in needed one (App\Services\DeskApprovalService).
     */
    public function compApprovedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'comp_approved_by');
    }

    /**
     * The price tier this visit was sold at; null when the event had none,
     * or the tier was since deleted (price_band_name still says which).
     *
     * @return BelongsTo<EventPriceBand, $this>
     */
    public function priceBand(): BelongsTo
    {
        return $this->belongsTo(EventPriceBand::class);
    }

    public function vouchers(): HasMany
    {
        return $this->hasMany(Voucher::class);
    }

    public function addOns(): HasMany
    {
        return $this->hasMany(AttendanceAddOn::class);
    }

    /**
     * The door discount this visit got, if any (e.g. a food donation).
     */
    public function discount(): HasOne
    {
        return $this->hasOne(AttendanceDiscount::class);
    }

    public function behaviorNotes(): HasMany
    {
        return $this->hasMany(AttendanceBehaviorNote::class);
    }

    /**
     * Behavior notes nobody has retracted: what Active Patrons shows.
     * behaviorNotes() keeps every note for the audit trails.
     */
    public function activeBehaviorNotes(): HasMany
    {
        return $this->hasMany(AttendanceBehaviorNote::class)->whereDoesntHave('retraction');
    }

    /**
     * Append-only -- see App\Services\EntryCorrectionService.
     */
    public function paymentCorrections(): HasMany
    {
        return $this->hasMany(PaymentCorrection::class);
    }

    /**
     * Append-only -- see App\Services\PaymentMethodCorrectionService.
     */
    public function paymentMethodCorrections(): HasMany
    {
        return $this->hasMany(PaymentMethodCorrection::class);
    }

    /**
     * Refunded at the desk (DeskRefundService) and not since undone on the
     * Desk Undo screen: see PaymentCorrection::standingDeskRefund().
     */
    public function isDeskRefunded(): bool
    {
        return $this->paymentCorrections()->standingDeskRefund()->exists();
    }

    /**
     * Leaves out visits refunded at the desk, which don't count toward the
     * showrunner's or instructor's pay. A refund that was undone counts
     * again.
     *
     * @param  Builder<Attendance>  $query
     */
    #[Scope]
    protected function notDeskRefunded(Builder $query): void
    {
        $query->whereDoesntHave('paymentCorrections', fn (Builder $correction) => $correction->standingDeskRefund());
    }

    /**
     * Per-visit, not per-member -- a guest can be overnight on one attendance
     * row and not another. Driven by the club's existing Private room
     * rental/Sleepover add-ons rather than a separate flag; see
     * docs/BLUEPRINT.md "Still open" (overnight guest handling).
     */
    public function isOvernightStay(): bool
    {
        if ($this->relationLoaded('addOns')) {
            return $this->addOns->contains('is_overnight', true);
        }

        return $this->addOns()->where('is_overnight', true)->exists();
    }

    /**
     * Adds first_arrived_at: the member's earliest arrival on any visit, so
     * isNewMemberVisit() can be read for a whole list without a query per
     * row.
     *
     * @param  Builder<Attendance>  $query
     */
    #[Scope]
    protected function withFirstArrival(Builder $query): void
    {
        $query->addSelect([
            'first_arrived_at' => static::query()
                ->from('attendance', 'earliest')
                ->selectRaw('min(earliest.checked_in_at)')
                ->whereColumn('earliest.member_id', 'attendance.member_id')
                ->whereNotNull('earliest.checked_in_at'),
        ]);
    }

    /**
     * A Prospective promoted to Irregular at the desk on this visit: an
     * Irregular member arriving for the first time. Derived, since the
     * promotion itself isn't logged -- a Prospective can't check in until
     * the desk records their details, so their first arrival is the night
     * they were promoted. Never for a member with visits from before these
     * records (Member::hasPriorVisits()).
     */
    public function isNewMemberVisit(): bool
    {
        return $this->member?->category?->name === 'Irregular' && $this->isFirstArrival();
    }

    /**
     * A guest on the night they first came: the Guest flag is for the desk
     * and Active Patrons to notice a new face and their sponsor, so it isn't
     * repeated on every later visit while the guest is still in the Guest
     * category (awaiting follow-up).
     */
    public function isGuestFirstVisit(): bool
    {
        return (bool) $this->member?->isGuest() && $this->isFirstArrival();
    }

    /**
     * This visit is the member's first arrival ever, with no visits from
     * before these records (Member::hasPriorVisits()). Reads
     * first_arrived_at from withFirstArrival() when loaded.
     */
    private function isFirstArrival(): bool
    {
        if ($this->checked_in_at === null || $this->member === null || $this->member->hasPriorVisits()) {
            return false;
        }

        $firstArrival = array_key_exists('first_arrived_at', $this->attributes)
            ? $this->attributes['first_arrived_at']
            : static::query()->where('member_id', $this->member_id)->whereNotNull('checked_in_at')->min('checked_in_at');

        return $firstArrival !== null && $this->checked_in_at->equalTo(Carbon::parse($firstArrival));
    }

    /**
     * The member paid for an entry subscription at or after this visit's
     * check-in -- bought with the check-in itself, or by a later "Convert
     * entry to subscription". Derived from timestamps: nothing links a
     * subscriptions row to the attendance it was sold with. Eager-load
     * member.paidEntrySubscriptions to read it for a list without a query
     * per row.
     */
    public function isSubscriptionPurchaseVisit(): bool
    {
        return (bool) $this->member?->paidEntrySubscriptions
            ->contains(fn (Subscription $subscription): bool => $subscription->created_at->gte($this->created_at->clone()->subMinute()));
    }

    public function registerShift(): BelongsTo
    {
        return $this->belongsTo(RegisterShift::class);
    }
}
