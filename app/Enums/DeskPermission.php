<?php

namespace App\Enums;

use Filament\Support\Contracts\HasLabel;

/**
 * Whether Door logins below Manager may do a Manager-only desk fix, set
 * once for the club on Membership Settings: not at all, only once a Manager
 * types their desk PIN on the spot (App\Services\DeskApprovalService), or on
 * their own. Manager+ may always, and so may a login with
 * users.desk_undo_without_pin. Used by membership_settings.desk_undo_access;
 * comps have their own three options (DeskCompAccess), since Door already
 * has door-allowed reasons there.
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
