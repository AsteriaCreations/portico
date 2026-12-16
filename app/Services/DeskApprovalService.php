<?php

namespace App\Services;

use App\Enums\DeskApprovalPurpose;
use App\Enums\DeskPinFailureOutcome;
use App\Exceptions\CheckInRefused;
use App\Models\DeskPinFailure;
use App\Models\Event;
use App\Models\User;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;

/**
 * A Manager approving, on the desk's own screen, something the signed-in
 * login may do only with a Manager's say-so -- for now a comp under "Any
 * reason, with a Manager's PIN" (App\Enums\DeskCompAccess), or a Desk Undo
 * beyond a Door login's own reach under "With a Manager's PIN"
 * (User::deskUndoAccess()). The Manager picks
 * their name and types the short desk PIN they set on My account; their
 * sign-in password is never typed at a shared screen. Five wrong PINs lock
 * that Manager's approvals for 15 minutes, so a PIN can't be guessed at the
 * desk.
 *
 * A comp at an event can also be approved by that event's own showrunner
 * (User::canApproveCompAt()); pass the event as $compEvent. Without it only
 * a Manager+ approves, as for every Desk Undo.
 *
 * Call it before any DB transaction, never inside one: a wrong try is
 * counted in the cache, a database table by default, and a refusal's
 * rollback would erase the count -- and the desk_pin_failures row each
 * wrong PIN or locked-out try writes, for Analytics.
 */
class DeskApprovalService
{
    private const MAX_ATTEMPTS = 5;

    private const LOCKOUT_SECONDS = 900;

    /**
     * The approving Manager, once their PIN checks out. $notSaved ends each
     * refusal's title, e.g. "check-in not saved". $attemptedBy is the login
     * at the desk, recorded with a refusal. A call with $compEvent approves a
     * comp; one without, a Desk Undo.
     *
     * @throws CheckInRefused
     */
    public function approve(int|string|null $approverId, ?string $pin, ?string $notSaved = null, ?Event $compEvent = null, ?User $attemptedBy = null): User
    {
        $notSaved ??= __('check-in not saved');

        $approver = filled($approverId) ? User::find($approverId) : null;

        $mayApprove = $compEvent !== null ? $approver?->canApproveCompAt($compEvent) : $approver?->canApproveAtDesk();

        if (! $mayApprove) {
            throw new CheckInRefused(
                __('Pick the approving Manager — :not_saved.', ['not_saved' => $notSaved]),
                __('Only an active Manager or above who has set a desk PIN on My account can approve this. Nothing was recorded or charged.'),
            );
        }

        $key = 'desk-pin:'.$approver->id;

        $recordFailure = fn (DeskPinFailureOutcome $outcome): DeskPinFailure => DeskPinFailure::create([
            'approver_id' => $approver->id,
            'attempted_by' => $attemptedBy?->id,
            'purpose' => $compEvent !== null ? DeskApprovalPurpose::Comp : DeskApprovalPurpose::DeskUndo,
            'event_id' => $compEvent?->id,
            'outcome' => $outcome,
        ]);

        if (RateLimiter::tooManyAttempts($key, self::MAX_ATTEMPTS)) {
            $recordFailure(DeskPinFailureOutcome::WhileLocked);

            throw new CheckInRefused(
                __('Too many wrong PINs for :name — :not_saved.', ['name' => $approver->name, 'not_saved' => $notSaved]),
                __('Try again in :minutes min, or ask another Manager to approve. Nothing was recorded or charged.', ['minutes' => (int) ceil(RateLimiter::availableIn($key) / 60)]),
            );
        }

        if (! filled($pin) || ! Hash::check($pin, $approver->desk_pin)) {
            RateLimiter::hit($key, self::LOCKOUT_SECONDS);
            $recordFailure(RateLimiter::tooManyAttempts($key, self::MAX_ATTEMPTS) ? DeskPinFailureOutcome::Lockout : DeskPinFailureOutcome::WrongPin);

            throw new CheckInRefused(
                __('That PIN doesn’t match :name’s — :not_saved.', ['name' => $approver->name, 'not_saved' => $notSaved]),
                __('Nothing was recorded or charged. Check the PIN and try again.'),
            );
        }

        RateLimiter::clear($key);

        return $approver;
    }
}
