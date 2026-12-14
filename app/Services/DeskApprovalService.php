<?php

namespace App\Services;

use App\Exceptions\CheckInRefused;
use App\Models\User;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;

/**
 * A Manager approving, on the desk's own screen, something the signed-in
 * login may do only with a Manager's say-so -- for now a comp under "Any
 * reason, with a Manager's PIN" (App\Enums\DeskCompAccess). The Manager picks
 * their name and types the short desk PIN they set on My account; their
 * sign-in password is never typed at a shared screen. Five wrong PINs lock
 * that Manager's approvals for 15 minutes, so a PIN can't be guessed at the
 * desk.
 */
class DeskApprovalService
{
    private const MAX_ATTEMPTS = 5;

    private const LOCKOUT_SECONDS = 900;

    /**
     * The approving Manager, once their PIN checks out.
     *
     * @throws CheckInRefused
     */
    public function approve(int|string|null $approverId, ?string $pin): User
    {
        $approver = filled($approverId) ? User::find($approverId) : null;

        if (! $approver?->canApproveDeskComps()) {
            throw new CheckInRefused(
                __('Pick the approving Manager — check-in not saved.'),
                __('Only an active Manager or above who has set a desk PIN on My account can approve this. Nothing was recorded or charged.'),
            );
        }

        $key = 'desk-pin:'.$approver->id;

        if (RateLimiter::tooManyAttempts($key, self::MAX_ATTEMPTS)) {
            throw new CheckInRefused(
                __('Too many wrong PINs for :name — check-in not saved.', ['name' => $approver->name]),
                __('Try again in :minutes min, or ask another Manager to approve. Nothing was recorded or charged.', ['minutes' => (int) ceil(RateLimiter::availableIn($key) / 60)]),
            );
        }

        if (! filled($pin) || ! Hash::check($pin, $approver->desk_pin)) {
            RateLimiter::hit($key, self::LOCKOUT_SECONDS);

            throw new CheckInRefused(
                __('That PIN doesn’t match :name’s — check-in not saved.', ['name' => $approver->name]),
                __('Nothing was recorded or charged. Check the PIN and try again, or untick Comp.'),
            );
        }

        RateLimiter::clear($key);

        return $approver;
    }
}
