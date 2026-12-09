<?php

namespace App\Enums;

use Filament\Support\Contracts\HasColor;
use Filament\Support\Contracts\HasLabel;

enum IssueReportStatus: string implements HasColor, HasLabel
{
    case New = 'new';
    case Considering = 'considering';
    case Planned = 'planned';
    case Done = 'done';
    case NotDoing = 'not_doing';

    public function getLabel(): string
    {
        return match ($this) {
            self::New => __('New'),
            self::Considering => __('Considering'),
            self::Planned => __('Planned'),
            self::Done => __('Done'),
            self::NotDoing => __('Not doing'),
        };
    }

    public function getColor(): string
    {
        return match ($this) {
            self::New => 'info',
            self::Considering, self::Planned => 'warning',
            self::Done => 'success',
            self::NotDoing => 'gray',
        };
    }

    /**
     * Whether a report with this status still needs looking at. The inbox
     * shows only these by default.
     */
    public function isOpen(): bool
    {
        return ! in_array($this, [self::Done, self::NotDoing], true);
    }

    /**
     * @return array<int, string>
     */
    public static function closedValues(): array
    {
        return [self::Done->value, self::NotDoing->value];
    }
}
