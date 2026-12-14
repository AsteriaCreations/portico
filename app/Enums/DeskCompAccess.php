<?php

namespace App\Enums;

use Filament\Support\Contracts\HasLabel;

/**
 * Which comp reasons one Door-or-above login below Manager may use at the
 * Check-In Desk (users.desk_comp_access). Manager+ may always use every
 * active reason; a reason an Admin marked door_allowed is open to all Door
 * staff whatever this says. Set per person on the Users page, so a club can
 * trust its strongest desk staff without making them Managers.
 */
enum DeskCompAccess: string implements HasLabel
{
    case DoorAllowedOnly = 'door_allowed_only';
    case AnyReasonWithApproval = 'with_approval';
    case AnyReason = 'any_reason';

    public function getLabel(): string
    {
        return match ($this) {
            self::DoorAllowedOnly => __('Door-allowed reasons only'),
            self::AnyReasonWithApproval => __("Any reason, with a Manager's PIN"),
            self::AnyReason => __('Any reason'),
        };
    }
}
