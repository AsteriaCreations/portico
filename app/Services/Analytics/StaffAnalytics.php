<?php

namespace App\Services\Analytics;

use App\Enums\DeskPinFailureOutcome;
use App\Enums\DeskUndoKind;
use App\Enums\EntryCoverageSource;
use App\Enums\MemberStatusField;
use App\Enums\Role;
use App\Models\PaymentCorrection;
use App\Models\RegisterShift;
use App\Services\RegisterShiftService;
use App\Support\AnalyticsPeriod;
use App\Support\Cents;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * How the staff side ran, for the Analytics page: the desk's corrections,
 * undos and PIN approvals, how registers balanced by who closed them, shifts and
 * task lists, and conduct records. Counts and amounts only: never a
 * member's name, a reason or a note's text.
 */
class StaffAnalytics
{
    public function __construct(private RegisterShiftService $registerShifts) {}

    /**
     * Each kind of after-the-fact desk change recorded in the period, with
     * the money it moved.
     *
     * @return array{removals: int, removals_cents: int, removals_after_close: int, corrections: int, corrections_cents: int, refunds: int, refunds_cents: int, method_corrections: int, method_corrections_cents: int, exchanges: int, exchanges_cents: int}
     */
    public function deskExceptions(AnalyticsPeriod $period): array
    {
        $removals = $period->constrain(DB::table('visit_removals'), 'created_at');
        // A desk refund is a payment correction with no subscription
        // (DeskRefundService); one with a subscription turned a paid entry
        // into a subscription (EntryCorrectionService). A refund undone on
        // the Desk Undo screen, and the reversal row itself, aren't counted.
        $corrections = $period->constrain(DB::table('payment_corrections'), 'created_at')->whereNotNull('subscription_id');
        $refunds = $period->constrain(PaymentCorrection::query()->standingDeskRefund(), 'created_at');
        // A visit's payment method fixed at the desk; the amount stays, so
        // its money is what moved between methods.
        $methodCorrections = $period->constrain(DB::table('payment_method_corrections'), 'created_at');
        $exchanges = $period->constrain(DB::table('cash_exchanges'), 'created_at');

        return [
            'removals' => (clone $removals)->count(),
            'removals_cents' => Cents::of((clone $removals)->sum('amount_paid')),
            'removals_after_close' => (clone $removals)->where('after_shift_closed', true)->count(),
            'corrections' => (clone $corrections)->count(),
            'corrections_cents' => Cents::of((clone $corrections)->sum('subscription_amount')),
            'refunds' => (clone $refunds)->count(),
            'refunds_cents' => -Cents::of((clone $refunds)->sum('net_amount')),
            'method_corrections' => (clone $methodCorrections)->count(),
            'method_corrections_cents' => Cents::of((clone $methodCorrections)->sum('amount')),
            'exchanges' => (clone $exchanges)->count(),
            'exchanges_cents' => Cents::of((clone $exchanges)->sum('amount')),
        ];
    }

    /**
     * What the Desk Undo screen undid in the period, by kind, and how many
     * of those a Manager approved with their desk PIN. A kind's money is
     * the undo's own amount: what was handed back for a check-in,
     * subscription or day pass, the refund taken back for a refund, and
     * nothing for a departure.
     *
     * @return array{total: int, approved: int, kinds: array<string, array{count: int, cents: int}>}
     */
    public function deskUndos(AnalyticsPeriod $period): array
    {
        $rows = $period->constrain(DB::table('desk_undos'), 'created_at')
            ->groupBy('kind')
            ->selectRaw('kind, COUNT(*) as undos, SUM(amount) as amount, COUNT(approved_by) as approved')
            ->get();

        $kinds = collect(DeskUndoKind::cases())
            ->mapWithKeys(fn (DeskUndoKind $kind): array => [$kind->value => ['count' => 0, 'cents' => 0]])
            ->all();

        foreach ($rows as $row) {
            $kinds[$row->kind] = ['count' => (int) $row->undos, 'cents' => Cents::of($row->amount)];
        }

        return [
            'total' => (int) $rows->sum('undos'),
            'approved' => (int) $rows->sum('approved'),
            'kinds' => $kinds,
        ];
    }

    /**
     * Approvals typed in with a desk PIN in the period, by approver: comps
     * (attendance.comp_approved_by, dated when the visit was recorded, as a
     * prepay has no arrival yet) with the entry they waived, and Desk Undos
     * (desk_undos.approved_by). An approver below Manager can only have
     * approved as the event's own showrunner (User::canApproveCompAt()); that
     * goes by their role today. Most approvals first.
     *
     * @return Collection<int, array{name: string, as_showrunner: bool, comps: int, comp_cents: int, undos: int}>
     */
    public function deskApprovals(AnalyticsPeriod $period): Collection
    {
        $comps = $period->constrain(DB::table('attendance'), 'attendance.created_at')
            ->where('attendance.is_training_example', false)
            ->whereNotNull('attendance.comp_approved_by')
            ->groupBy('attendance.comp_approved_by')
            ->selectRaw(
                'attendance.comp_approved_by as user_id, COUNT(*) as comps, SUM(CASE WHEN attendance.entry_covered_by = ? THEN attendance.entry_coverage ELSE 0 END) as waived',
                [EntryCoverageSource::EventComp->value],
            )
            ->get()
            ->keyBy('user_id');

        $undos = $period->constrain(DB::table('desk_undos'), 'created_at')
            ->whereNotNull('approved_by')
            ->groupBy('approved_by')
            ->selectRaw('approved_by as user_id, COUNT(*) as undos')
            ->pluck('undos', 'user_id');

        return DB::table('users')
            ->whereIn('id', $comps->keys()->merge($undos->keys())->unique()->all())
            ->get(['id', 'name', 'role'])
            ->map(fn (object $user): array => [
                'name' => $user->name,
                'as_showrunner' => ! Role::from($user->role)->atLeast(Role::Manager),
                'comps' => (int) ($comps[$user->id]->comps ?? 0),
                'comp_cents' => Cents::of($comps[$user->id]->waived ?? 0),
                'undos' => (int) ($undos[$user->id] ?? 0),
            ])
            ->sortBy([
                fn (array $a, array $b): int => ($b['comps'] + $b['undos']) <=> ($a['comps'] + $a['undos']),
                fn (array $a, array $b): int => strcmp($a['name'], $b['name']),
            ])
            ->values();
    }

    /**
     * Desk PIN approvals refused in the period, by the approver whose PIN
     * was tried: wrong PINs (including the one that locked them out), how
     * many times they were locked out, tries refused while locked, and from
     * how many desk logins. Most wrong PINs first.
     *
     * @return Collection<int, array{name: string, wrong: int, lockouts: int, while_locked: int, logins: int}>
     */
    public function deskPinFailures(AnalyticsPeriod $period): Collection
    {
        return $period->constrain(DB::table('desk_pin_failures'), 'desk_pin_failures.created_at')
            ->join('users', 'users.id', '=', 'desk_pin_failures.approver_id')
            ->groupBy('users.id', 'users.name')
            ->selectRaw(
                'users.name as name, SUM(CASE WHEN outcome <> ? THEN 1 ELSE 0 END) as wrong, SUM(CASE WHEN outcome = ? THEN 1 ELSE 0 END) as lockouts, SUM(CASE WHEN outcome = ? THEN 1 ELSE 0 END) as while_locked, COUNT(DISTINCT attempted_by) as logins',
                [DeskPinFailureOutcome::WhileLocked->value, DeskPinFailureOutcome::Lockout->value, DeskPinFailureOutcome::WhileLocked->value],
            )
            ->get()
            ->map(fn (object $row): array => [
                'name' => $row->name,
                'wrong' => (int) $row->wrong,
                'lockouts' => (int) $row->lockouts,
                'while_locked' => (int) $row->while_locked,
                'logins' => (int) $row->logins,
            ])
            ->sortBy([
                fn (array $a, array $b): int => $b['wrong'] <=> $a['wrong'],
                fn (array $a, array $b): int => strcmp($a['name'], $b['name']),
            ])
            ->values();
    }

    /**
     * Register shifts closed in the period, by the person who closed them:
     * how many, how many didn't balance, and the net variance. Largest
     * absolute variance first.
     *
     * @return Collection<int, array{name: string, shifts: int, off: int, variance_cents: int}>
     */
    public function varianceByCloser(AnalyticsPeriod $period): Collection
    {
        return $period->constrain(RegisterShift::query(), 'closed_at')
            ->with('closedBy')
            ->get()
            ->groupBy('closed_by')
            ->map(function (Collection $shifts): array {
                $variances = $shifts->map(fn (RegisterShift $shift): int => $this->registerShifts->varianceCents($shift) ?? 0);

                return [
                    'name' => $shifts->first()->closedBy?->name ?? __('Unknown'),
                    'shifts' => $shifts->count(),
                    'off' => $variances->filter(fn (int $variance): bool => $variance !== 0)->count(),
                    'variance_cents' => (int) $variances->sum(),
                ];
            })
            ->sortByDesc(fn (array $closer): int => abs($closer['variance_cents']))
            ->values();
    }

    /**
     * Staff shifts that started in the period and task-list ticks made in
     * it. A shift counts as worked once it is marked worked (signing in, or
     * a Manager); an off-shift tick is one made on a shift the person
     * wasn't on.
     *
     * @return array{scheduled: int, worked: int, people: int, ticks: int, off_shift_ticks: int}
     */
    public function staffActivity(AnalyticsPeriod $period): array
    {
        $assignments = $period->constrain(
            DB::table('shift_assignments')->join('shift_slots', 'shift_slots.id', '=', 'shift_assignments.shift_slot_id'),
            'shift_slots.starts_at',
        );
        $ticks = $period->constrain(DB::table('role_task_completions'), 'completed_at');

        return [
            'scheduled' => (clone $assignments)->count(),
            'worked' => (clone $assignments)->whereNotNull('shift_assignments.worked_at')->count(),
            'people' => (clone $assignments)->whereNotNull('shift_assignments.worked_at')->distinct('shift_assignments.user_id')->count('shift_assignments.user_id'),
            'ticks' => (clone $ticks)->count(),
            'off_shift_ticks' => (clone $ticks)->where('on_shift', false)->count(),
        ];
    }

    /**
     * Conduct records made in the period: behavior notes written (and how
     * many of those have since been retracted), and members put on or taken
     * off a ban or the watchlist.
     *
     * @return array{notes: int, retracted: int, banned: int, unbanned: int, watchlisted: int, unwatchlisted: int}
     */
    public function conduct(AnalyticsPeriod $period): array
    {
        $notes = $period->constrain(DB::table('attendance_behavior_notes'), 'attendance_behavior_notes.created_at');
        $changes = fn (MemberStatusField $status, bool $value): int => $period->constrain(DB::table('member_status_changes'), 'created_at')
            ->where('status', $status->value)
            ->where('value', $value)
            ->count();

        return [
            'notes' => (clone $notes)->count(),
            'retracted' => (clone $notes)
                ->join('behavior_note_retractions', 'behavior_note_retractions.attendance_behavior_note_id', '=', 'attendance_behavior_notes.id')
                ->count(),
            'banned' => $changes(MemberStatusField::Banned, true),
            'unbanned' => $changes(MemberStatusField::Banned, false),
            'watchlisted' => $changes(MemberStatusField::Watchlist, true),
            'unwatchlisted' => $changes(MemberStatusField::Watchlist, false),
        ];
    }
}
