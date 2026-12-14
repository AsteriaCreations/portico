<?php

namespace App\Filament\Admin\Resources\Members\RelationManagers;

use App\Enums\DeskUndoKind;
use App\Filament\Concerns\TranslatesRelationManagerTitle;
use App\Models\DeskUndo;
use App\Models\PaymentMethod;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;

/**
 * Read-only -- rows are written only by DeskUndoService (see DeskUndoPolicy,
 * which forbids create/update/delete here).
 */
class DeskUndosRelationManager extends RelationManager
{
    use TranslatesRelationManagerTitle;

    protected static string $relationship = 'deskUndos';

    protected static ?string $title = 'Desk undos';

    public function table(Table $table): Table
    {
        $methods = PaymentMethod::query()->pluck('label', 'code')->all();

        return $table
            ->defaultSort('created_at', 'desc')
            ->columns([
                TextColumn::make('created_at')
                    ->label('When')
                    ->dateTime()
                    ->sortable(),
                TextColumn::make('kind')
                    ->label('Undid')
                    ->badge(),
                TextColumn::make('event.name')
                    ->label('Event')
                    ->placeholder(__('—')),
                TextColumn::make('amount')
                    ->label('Amount')
                    ->money(),
                TextColumn::make('payment_method')
                    ->label('Payment method')
                    ->formatStateUsing(fn (?string $state): string => $methods[$state] ?? $state ?? '')
                    ->placeholder(__('—')),
                TextColumn::make('reason')
                    ->wrap(),
                // A voided check-in's refund, notes and method fixes move
                // here from the deleted visit (they leave this member's
                // other tabs, which list them by visit).
                TextColumn::make('kept')
                    ->label('Kept with it')
                    ->state(fn (DeskUndo $record): ?string => $record->kind === DeskUndoKind::CheckIn ? $record->keptSummary() : null)
                    ->placeholder(__('—'))
                    ->wrap(),
                TextColumn::make('undoneBy.name')
                    ->label('Undone by'),
                TextColumn::make('approvedBy.name')
                    ->label('Approved by')
                    ->placeholder(__('—')),
            ])
            ->headerActions([])
            ->recordActions([])
            ->toolbarActions([]);
    }
}
