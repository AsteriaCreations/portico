<?php

namespace App\Enums;

use Filament\Support\Contracts\HasLabel;

enum IssueReportKind: string implements HasLabel
{
    case Problem = 'problem';
    case Suggestion = 'suggestion';

    public function getLabel(): string
    {
        return match ($this) {
            self::Problem => __('Problem'),
            self::Suggestion => __('Suggestion'),
        };
    }
}
