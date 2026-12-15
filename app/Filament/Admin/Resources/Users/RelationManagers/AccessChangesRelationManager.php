<?php

namespace App\Filament\Admin\Resources\Users\RelationManagers;

use App\Filament\Concerns\TranslatesRelationManagerTitle;
use App\Models\UserAccessChange;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;

/**
 * Read-only audit trail of who changed this login's role, desk access or
 * Active switch -- rows are written only by UserObserver (see
 * UserAccessChangePolicy, which forbids create/update/delete here).
 * Admin+, via UserResource.
 */
class AccessChangesRelationManager extends RelationManager
{
    use TranslatesRelationManagerTitle;

    protected static string $relationship = 'accessChanges';

    protected static ?string $title = 'Access change log';

    public function table(Table $table): Table
    {
        return $table
            ->defaultSort('created_at', 'desc')
            ->columns([
                TextColumn::make('field'),
                TextColumn::make('old_value')->label('From')
                    ->state(fn (UserAccessChange $record): ?string => $record->field->displayValue($record->old_value))
                    ->placeholder(__('(new account)')),
                TextColumn::make('new_value')->label('To')
                    ->state(fn (UserAccessChange $record): ?string => $record->field->displayValue($record->new_value)),
                TextColumn::make('changedBy.name')->label('Changed by'),
                TextColumn::make('created_at')->label('When')->dateTime()->sortable(),
            ])
            ->headerActions([])
            ->recordActions([])
            ->toolbarActions([]);
    }
}
