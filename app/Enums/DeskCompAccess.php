<?php

namespace App\Enums;

use Filament\Support\Contracts\HasLabel;

/**
 * Which comp reasons Door logins below Manager may use at the Check-In Desk
 * (membership_settings.desk_comp_access, one setting for the whole club on
 * Membership Settings). Manager+ may always use every active reason, and so
 * may a Door login trusted with users.desk_comp_without_pin; a reason an
 * Admin marked door_allowed is open to all Door staff whatever this says.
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
