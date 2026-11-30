<?php

namespace App\Enums;

use Filament\Support\Contracts\HasLabel;

/**
 * What the Desk Undo screen undid -- desk_undos.kind. Mirrors the migration's
 * enum; a new case needs a migration widening it (MySQL).
 */
enum DeskUndoKind: string implements HasLabel
{
    case Refund = 'refund';
    case CheckIn = 'check_in';
    case Subscription = 'subscription';
    case DayPass = 'day_pass';
    case Departure = 'departure';

    public function getLabel(): string
    {
        return match ($this) {
            self::Refund => __('Refund'),
            self::CheckIn => __('Check-in'),
            self::Subscription => __('Subscription'),
            self::DayPass => __('Day Pass'),
            self::Departure => __('Departure'),
        };
    }
}
