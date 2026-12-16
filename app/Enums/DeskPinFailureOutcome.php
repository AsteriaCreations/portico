<?php

namespace App\Enums;

/**
 * Why a desk PIN approval was refused -- desk_pin_failures.outcome. Mirrors
 * the migration's enum; a new case needs a migration widening it (MySQL).
 */
enum DeskPinFailureOutcome: string
{
    /** A wrong PIN, with tries left. */
    case WrongPin = 'wrong_pin';

    /** The wrong PIN that used up the last try and locked the approver out. */
    case Lockout = 'lockout';

    /** Refused without checking the PIN: the approver was already locked out. */
    case WhileLocked = 'while_locked';
}
