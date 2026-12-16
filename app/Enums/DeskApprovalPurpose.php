<?php

namespace App\Enums;

use Filament\Support\Contracts\HasLabel;

/**
 * What a desk PIN was typed in to approve -- desk_pin_failures.purpose.
 * Mirrors the migration's enum; a new case needs a migration widening it
 * (MySQL).
 */
enum DeskApprovalPurpose: string implements HasLabel
{
    case Comp = 'comp';
    case DeskUndo = 'desk_undo';

    public function getLabel(): string
    {
        return match ($this) {
            self::Comp => __('Comp'),
            self::DeskUndo => __('Desk Undo'),
        };
    }
}
