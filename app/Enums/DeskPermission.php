<?php

namespace App\Enums;

use Filament\Support\Contracts\HasLabel;

/**
 * Whether one Door-or-above login below Manager may do a Manager-only desk
 * fix, set per person on the Users page: not at all, only once a Manager
 * types their desk PIN on the spot (App\Services\DeskApprovalService), or on
 * their own. Manager+ may always. Used by users.desk_undo_access; comps have
 * their own three options (DeskCompAccess), since Door already has
 * door-allowed reasons there.
 */
enum DeskPermission: string implements HasLabel
{
    case NotAllowed = 'not_allowed';
    case WithApproval = 'with_approval';
    case Allowed = 'allowed';

    public function getLabel(): string
    {
        return match ($this) {
            self::NotAllowed => __('Not allowed'),
            self::WithApproval => __("With a Manager's PIN"),
            self::Allowed => __('Allowed'),
        };
    }
}
